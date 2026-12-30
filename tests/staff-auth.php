<?php
/**
 * Checks for staff app sign-in (Stage 1): passwords, 2-step codes, sessions, roles and the handoff from the current app.
 *
 *   php tests/staff-auth.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards). Exit code 0 = all passed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$testDb = $root . '/storage/test-staffauth-' . bin2hex(random_bytes(4)) . '.sqlite';
foreach (glob($root . '/storage/test-staffauth-*.sqlite') ?: [] as $old) {
    @unlink($old);
}
putenv('HLTS_TEST_STAFF_SQLITE=' . $testDb);
register_shutdown_function(fn () => @unlink($testDb));

require $root . '/staffapp/bootstrap.php';

$failures = 0;
$passes = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        return;
    }
    $failures++;
    echo "FAIL  $what" . ($detail !== null ? '  ->  ' . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '') . PHP_EOL;
}
function same(string $what, $actual, $expected): void
{
    check($what, $actual === $expected, ['got' => $actual, 'expected' => $expected]);
}
function throws(string $what, callable $fn, string $class = Throwable::class): void
{
    try {
        $fn();
        check($what, false, 'no error');
    } catch (Throwable $e) {
        check($what, $e instanceof $class, $e->getMessage());
    }
}

same('uses the throwaway database', staff_db_config()['sqlite_path'] ?? null, $testDb);
staff_db();
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

function make_user(string $id, string $role, string $password, array $extra = []): void
{
    staff_insert('users', $extra + [
        'id' => $id, 'name' => ucfirst($id) . ' Person', 'email' => $id . '@example.test', 'username' => 'hlts-' . $id,
        'display_username' => 'HLTS-' . $id, 'password_hash' => staff_hash_password($password), 'role' => $role,
        'extra_roles' => null, 'active' => 1, 'must_change_password' => 0, 'two_factor_enabled' => 0, 'school_id' => null,
        'last_login_at' => null, 'created_at' => staff_now(), 'updated_at' => staff_now(),
    ]);
}
function fresh_browser(): void
{
    $_COOKIE = [];
    staff_current_session(true);
}

// ---- Roles and permissions ------------------------------------------------------------------
same('extra roles are added, unknown ones dropped', staff_roles('staff', '["community_leader","wizard","staff"]'), ['staff', 'community_leader']);
same('bad extra roles JSON is ignored', staff_roles('ceo', 'not json'), ['ceo']);
check('CEO can read payroll', staff_can(['ceo'], 'payroll.read'));
check('staff cannot read payroll', !staff_can(['staff'], 'payroll.read'));
check('an extra role grants its permissions', staff_can(['staff', 'community_leader'], 'website.community'));
check('unknown permission grants nothing', !staff_can(['ceo'], 'no.such.thing'));
check('CEO, Finance and Welfare need 2-step codes', staff_needs_two_factor(['finance_officer']) && staff_needs_two_factor(['staff', 'welfare_hr']) && !staff_needs_two_factor(['ops_manager']));
same('staff menu', array_column(staff_nav_for(['staff']), 'label'), ['Home', 'Tasks', 'Attendance', 'Staff KPI', 'Teaching', 'Messages']);
check('CEO sees every menu item', count(staff_nav_for(['ceo'])) === count(staff_nav()));
same('school contact sees Home only', array_column(staff_nav_for(['school_contact']), 'label'), ['Home']);
check('Welfare cannot reset the CEO password', !staff_can_reset_password_of(['welfare_hr'], ['ceo'], false));
check('Welfare can reset a teacher password', staff_can_reset_password_of(['welfare_hr'], ['staff'], false));
check('nobody resets their own password this way', !staff_can_reset_password_of(['ceo'], ['ceo'], true));
foreach (staff_nav() as $item) {
    check("menu permission exists: {$item['path']}", $item['permission'] === null || isset(staff_permissions()[$item['permission']]));
}

// ---- Encryption, tokens, redirects ----------------------------------------------------------------
$sealed = staff_encrypt('JBSWY3DPEHPK3PXP');
same('encrypt then decrypt', staff_decrypt($sealed), 'JBSWY3DPEHPK3PXP');
check('ciphertext differs each time', staff_encrypt('x') !== staff_encrypt('x'));
$raw = base64_decode(substr($sealed, 3));
$raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
same('tampered secret is refused', staff_decrypt('s1:' . base64_encode($raw)), null);
same('token length', strlen(staff_token()), 43);
foreach (['//evil.example' => '/', 'https://evil.example' => '/', '/\\evil' => '/', "/a\nb" => '/', '' => '/', '/payroll?period=2026-11' => '/payroll?period=2026-11'] as $in => $out) {
    same('safe return for ' . json_encode($in), staff_safe_return($in), $out);
}
$_SERVER['HTTP_HOST'] = 'staff.hltsltd.com';
$_SERVER['HTTP_ORIGIN'] = 'https://staff.hltsltd.com';
check('same-origin post accepted', staff_same_origin());
$_SERVER['HTTP_ORIGIN'] = 'https://staff.hltsltd.com.evil.example';
check('look-alike origin refused', !staff_same_origin());
unset($_SERVER['HTTP_ORIGIN']);
check('post with no origin or referer refused', !staff_same_origin());

// ---- Password sign-in -------------------------------------------------------------------------
make_user('amina', 'staff', 'correct horse battery');
make_user('gone', 'staff', 'correct horse battery', ['active' => 0]);
fresh_browser();
$wrong = staff_sign_in_with_password('amina@example.test', 'wrong password');
$unknown = staff_sign_in_with_password('nobody@example.test', 'wrong password');
$deactivated = staff_sign_in_with_password('gone@example.test', 'correct horse battery');
check('wrong password refused', isset($wrong['error']));
same('unknown account gets the same message', $unknown['error'] ?? null, $wrong['error'] ?? 'x');
same('deactivated account gets the same message', $deactivated['error'] ?? null, $wrong['error'] ?? 'x');
same('sign in with email', staff_sign_in_with_password('Amina@Example.test', 'correct horse battery'), ['ok' => 'signed_in']);
$session = staff_current_session(true);
same('session belongs to the person', $session['user_id'] ?? null, 'amina');
same('session roles', $session['roles'] ?? null, ['staff']);
check('session stores only a hash of the cookie', ($session['id'] ?? '') === staff_token_hash($_COOKIE['hlts_staff_dev'] ?? ''));
fresh_browser();
same('sign in with staff code, any case', staff_sign_in_with_password('HLTS-AMINA', 'correct horse battery'), ['ok' => 'signed_in']);
staff_sign_out();
same('signed out', staff_current_session(true), null);
fresh_browser();
for ($i = 0; $i < 5; $i++) {
    staff_sign_in_with_password('hlts-amina', 'nope');
}
$limited = staff_sign_in_with_password('hlts-amina', 'correct horse battery');
check('6th try in 5 minutes is blocked, even with the right password', str_contains($limited['error'] ?? '', 'Too many'));
staff_run('DELETE FROM rate_limits');

// ---- Sessions ---------------------------------------------------------------------------------
fresh_browser();
staff_sign_in_with_password('amina@example.test', 'correct horse battery');
$sid = staff_current_session(true)['id'];
staff_run('UPDATE sessions SET expires_at = ? WHERE id = ?', [staff_now(-1), $sid]);
same('idle session expires', staff_current_session(true), null);
same('expired session row removed', staff_value('SELECT COUNT(*) FROM sessions WHERE id = ?', [$sid]), 0);
fresh_browser();
staff_sign_in_with_password('amina@example.test', 'correct horse battery');
staff_run('UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE user_id = ?', [staff_now(-600), staff_now(60), 'amina']);
$touched = staff_current_session(true);
check('activity pushes the idle limit forward', $touched && $touched['expires_at'] >= staff_now(29 * 60));
staff_run('UPDATE users SET active = 0 WHERE id = ?', ['amina']);
same('deactivating signs the person out', staff_current_session(true), null);
staff_run('UPDATE users SET active = 1 WHERE id = ?', ['amina']);

// ---- Required steps -------------------------------------------------------------------------
make_user('boss', 'ceo', 'a long ceo password');
make_user('newbie', 'staff', 'temporary password', ['must_change_password' => 1]);
fresh_browser();
staff_sign_in_with_password('boss@example.test', 'a long ceo password');
same('CEO without 2-step codes must set them up', staff_pending_requirement(staff_current_session(true)), 'two_factor');
fresh_browser();
staff_sign_in_with_password('newbie@example.test', 'temporary password');
same('a reset password must be changed first', staff_pending_requirement(staff_current_session(true)), 'password');
fresh_browser();
staff_sign_in_with_password('amina@example.test', 'correct horse battery');
same('a teacher has nothing pending', staff_pending_requirement(staff_current_session(true)), null);

same('short password refused', staff_password_problem('short'), 'Use at least 10 characters.');
check('password containing the email refused', staff_password_problem('xx amina@example.test xx', ['email' => 'amina@example.test', 'username' => 'hlts-amina']) !== null);
same('good password accepted', staff_password_problem('three good words here'), null);
staff_set_password('newbie', 'my own new password');
check('new password works, flag cleared', password_verify('my own new password', staff_find_user('newbie')['password_hash']) && (int) staff_find_user('newbie')['must_change_password'] === 0);

// ---- 2-step codes -------------------------------------------------------------------------------
$secret = totp_new_secret();
$now = time();
same('wrong set-up code refused', staff_enable_two_factor('boss', $secret, '000000') === null && totp_code($secret, intdiv($now, 30)) !== '000000', true);
$backup = staff_enable_two_factor('boss', $secret, totp_code($secret, intdiv($now, 30)));
check('set-up gives 10 backup codes', is_array($backup) && count($backup) === 10);
check('backup codes stored hashed', !str_contains((string) staff_value('SELECT backup_codes FROM two_factor WHERE user_id = ?', ['boss']), $backup[0]));
check('secret stored encrypted', !str_contains((string) staff_value('SELECT secret_enc FROM two_factor WHERE user_id = ?', ['boss']), $secret));

fresh_browser();
same('password step asks for a code', staff_sign_in_with_password('boss@example.test', 'a long ceo password'), ['ok' => 'needs_code']);
same('no session yet', staff_current_session(true), null);
check('wrong code refused', isset(staff_sign_in_with_code('123456')['error']));
$next = totp_code($secret, intdiv($now, 30) + 1);
same('next code signs in', staff_sign_in_with_code($next), ['ok' => 'signed_in']);
same('the code is not pending after sign-in', staff_pending_requirement(staff_current_session(true)), null);
fresh_browser();
staff_sign_in_with_password('boss@example.test', 'a long ceo password');
check('the same code cannot be used twice', isset(staff_sign_in_with_code($next)['error']));
same('a backup code works', staff_sign_in_with_code(strtoupper($backup[3])), ['ok' => 'signed_in']);
fresh_browser();
staff_sign_in_with_password('boss@example.test', 'a long ceo password');
check('a backup code works only once', isset(staff_sign_in_with_code($backup[3])['error']));
for ($i = 0; $i < 5; $i++) {
    staff_sign_in_with_code('000000');
}
check('after 5 wrong codes, start again', !empty(staff_sign_in_with_code(totp_code($secret, intdiv($now, 30) - 1))['restart']));
staff_run('DELETE FROM rate_limits');

// Codes copied from the current app: backup codes hashed with our scheme still work.
staff_run('UPDATE two_factor SET backup_codes = ? WHERE user_id = ?', [staff_hash_backup_codes(['AbCdE-12345']), 'boss']);
check('copied backup code (any case, any dashes)', staff_check_two_factor_code('boss', 'abcde12345'));

// ---- Handoff from the current app -------------------------------------------------------------
$legacy = 'old-app-session-token';
staff_insert('legacy_sessions', ['token_hash' => staff_token_hash($legacy), 'user_id' => 'amina', 'expires_at' => staff_now(3600)]);
staff_insert('legacy_sessions', ['token_hash' => staff_token_hash('stale'), 'user_id' => 'amina', 'expires_at' => staff_now(-60)]);
same('unknown old session gets no pass', staff_handoff_issue('made-up', '/'), null);
same('expired old session gets no pass', staff_handoff_issue('stale', '/'), null);
$url = staff_handoff_issue($legacy, '//evil.example');
check('pass link points at the staff app', is_string($url) && str_starts_with($url, 'https://staff.hltsltd.com/handoff?pass='));
same('an old session moves only once', staff_handoff_issue($legacy, '/'), null);
parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $q);
fresh_browser();
same('pass signs in, and an outside return address becomes Home', staff_handoff_redeem($q['pass']), '/');
same('handoff session belongs to the person', staff_current_session(true)['user_id'] ?? null, 'amina');
fresh_browser();
same('a pass works only once', staff_handoff_redeem($q['pass']), null);
staff_insert('legacy_sessions', ['token_hash' => staff_token_hash('t2'), 'user_id' => 'amina', 'expires_at' => staff_now(3600)]);
parse_str((string) parse_url((string) staff_handoff_issue('t2', '/tasks'), PHP_URL_QUERY), $q2);
staff_run('UPDATE handoff_passes SET expires_at = ?', [staff_now(-1)]);
same('an expired pass is refused', staff_handoff_redeem($q2['pass']), null);
check('handoff secret: empty config refuses everything', !staff_handoff_secret_ok('') && !staff_handoff_secret_ok('anything'));

// ---- Audit trail ------------------------------------------------------------------------------
check('sign-ins are logged', (int) staff_value("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login'") > 5);
check('failed sign-ins are logged', (int) staff_value("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login_failed'") > 0);
check('no passwords in the log', !str_contains(json_encode(staff_all('SELECT detail FROM audit_log')), 'correct horse'));

echo PHP_EOL . ($failures ? "$failures failed, $passes passed" : "All $passes checks passed") . PHP_EOL;
exit($failures ? 1 : 0);
