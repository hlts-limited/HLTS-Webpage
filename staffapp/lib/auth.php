<?php
/**
 * Sign-in for the staff app.
 *
 * Works with the accounts copied from the current app exactly as they are: email or staff code,
 * the same argon2id passwords, the same 2-step secrets and backup codes, the same roles and rules (CEO, Finance and Welfare/HR must use 2-step codes), the same 30-minute
 * idle sign-out.
 */

declare(strict_types=1);

require_once APP_ROOT . '/lib/totp.php';

const STAFF_IDLE_MINUTES = 30;
const STAFF_TOUCH_MINUTES = 5;
const STAFF_PASSWORD_MIN = 10;
const STAFF_PASSWORD_MAX = 128;
const STAFF_FLOW_MINUTES = 10;
const STAFF_HANDOFF_SECONDS = 60;

/** Used when no account matches, so a wrong email takes as long as a wrong password. */
const STAFF_DUMMY_HASH = '$argon2id$v=19$m=19456,t=2,p=1$9t00g7UxKVgiZ1aVK1oyug$K6rYaIt63D/uhms4xrwOjQFI/8559W0yxkWy4Y4eojo';

// ---- Cookies ---------------------------------------------------------------------------------

function staff_cookie_name(string $base): string
{
    // __Host- cookies only work over HTTPS; local preview uses plain names.
    return staff_is_https() ? '__Host-' . $base : $base . '_dev';
}

function staff_set_cookie(string $base, string $value, int $expires): void
{
    if (PHP_SAPI === 'cli') {
        $_COOKIE[staff_cookie_name($base)] = $value;
        return;
    }
    setcookie(staff_cookie_name($base), $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => staff_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[staff_cookie_name($base)] = $value;
}

function staff_get_cookie(string $base): ?string
{
    $value = $_COOKIE[staff_cookie_name($base)] ?? null;
    return is_string($value) && $value !== '' ? $value : null;
}

function staff_clear_cookie(string $base): void
{
    staff_set_cookie($base, '', time() - 3600);
    unset($_COOKIE[staff_cookie_name($base)]);
}

// ---- Accounts --------------------------------------------------------------------------------

/** Find an account by email or staff code (case doesn't matter). */
function staff_find_user_by_login(string $login): ?array
{
    $login = strtolower(trim($login));
    if ($login === '' || strlen($login) > 191) {
        return null;
    }
    $column = str_contains($login, '@') ? 'email' : 'username';
    return staff_one("SELECT * FROM users WHERE LOWER($column) = ?", [$login]);
}

function staff_find_user(string $id): ?array
{
    return staff_one('SELECT * FROM users WHERE id = ?', [$id]);
}

function staff_user_roles(array $user): array
{
    return staff_roles((string) $user['role'], $user['extra_roles'] ?? null);
}

/** Check a password against an account (or a dummy, so timing doesn't reveal unknown accounts). */
function staff_check_password(?array $user, string $password): bool
{
    $hash = $user['password_hash'] ?? null;
    if (!is_string($hash) || $hash === '') {
        password_verify($password, STAFF_DUMMY_HASH);
        return false;
    }
    return password_verify($password, $hash);
}

function staff_hash_password(string $password): string
{
    // The current app's settings, so hashes stay interchangeable during the move.
    return password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1]);
}

/** A problem with a new password, or null if it's fine. */
function staff_password_problem(string $password, ?array $user = null): ?string
{
    $length = mb_strlen($password);
    if ($length < STAFF_PASSWORD_MIN) {
        return 'Use at least ' . STAFF_PASSWORD_MIN . ' characters.';
    }
    if ($length > STAFF_PASSWORD_MAX) {
        return 'Use at most ' . STAFF_PASSWORD_MAX . ' characters.';
    }
    if ($user) {
        $lower = mb_strtolower($password);
        foreach ([$user['email'] ?? '', $user['username'] ?? ''] as $personal) {
            if ($personal !== '' && str_contains($lower, mb_strtolower((string) $personal))) {
                return 'Don’t use your email or staff code in your password.';
            }
        }
    }
    if (staff_password_breached($password)) {
        return 'This password has appeared in a known data breach. Please choose a different one.';
    }
    return null;
}

/**
 * Have I Been Pwned check (as the current app does). Only the first 5 characters of the
 * password's SHA-1 leave the server. If the service can't be reached, the password is allowed.
 */
function staff_password_breached(string $password): bool
{
    if (PHP_SAPI === 'cli' || !function_exists('curl_init')) {
        return false;
    }
    $sha1 = strtoupper(sha1($password));
    $ch = curl_init('https://api.pwnedpasswords.com/range/' . substr($sha1, 0, 5));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_HTTPHEADER => ['Add-Padding: true', 'User-Agent: hlts-staff-app'],
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($body) || $status !== 200) {
        return false;
    }
    foreach (preg_split('/\R/', $body) ?: [] as $line) {
        [$suffix, $count] = array_pad(explode(':', trim($line)), 2, '0');
        if (hash_equals(substr($sha1, 5), $suffix) && (int) $count > 0) {
            return true;
        }
    }
    return false;
}

function staff_set_password(string $userId, string $password): void
{
    staff_run('UPDATE users SET password_hash = ?, must_change_password = 0, updated_at = ? WHERE id = ?', [staff_hash_password($password), staff_now(), $userId]);
}

// ---- Sessions --------------------------------------------------------------------------------

/** Sign a person in on this browser. */
function staff_start_session(array $user, string $method, ?string $expiresAt = null): array
{
    $token = staff_token();
    $now = staff_now();
    $session = [
        'id' => staff_token_hash($token),
        'user_id' => $user['id'],
        'created_at' => $now,
        'last_seen_at' => $now,
        'expires_at' => $expiresAt ?? staff_now(STAFF_IDLE_MINUTES * 60),
        'verified_at' => $now,
        'method' => $method,
        'ip' => PHP_SAPI === 'cli' ? null : staff_client_ip(),
        'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
    ];
    staff_insert('sessions', $session);
    staff_run('UPDATE users SET last_login_at = ? WHERE id = ?', [$now, $user['id']]);
    staff_set_cookie('hlts_staff', $token, 0); // ends when the browser closes, or after 30 idle minutes
    staff_audit('auth.login', $user['id'], 'user', $user['id'], ['method' => $method]);
    staff_current_session(true);
    return $session;
}

/**
 * The signed-in session for this request, with its user, or null. Expired sessions and
 * deactivated accounts are signed out. Activity keeps the session alive.
 */
function staff_current_session(bool $reload = false): ?array
{
    static $cached = false;
    if ($cached !== false && !$reload) {
        return $cached;
    }
    $cached = null;

    $token = staff_get_cookie('hlts_staff');
    if ($token === null) {
        return null;
    }
    $session = staff_one('SELECT * FROM sessions WHERE id = ?', [staff_token_hash($token)]);
    if (!$session || $session['expires_at'] <= staff_now()) {
        if ($session) {
            staff_run('DELETE FROM sessions WHERE id = ?', [$session['id']]);
        }
        staff_clear_cookie('hlts_staff');
        return null;
    }
    $user = staff_find_user($session['user_id']);
    if (!$user || !(int) $user['active']) {
        staff_run('DELETE FROM sessions WHERE id = ?', [$session['id']]);
        staff_clear_cookie('hlts_staff');
        return null;
    }
    if ($session['last_seen_at'] <= staff_now(-STAFF_TOUCH_MINUTES * 60)) {
        $session['last_seen_at'] = staff_now();
        $session['expires_at'] = staff_now(STAFF_IDLE_MINUTES * 60);
        staff_run('UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE id = ?', [$session['last_seen_at'], $session['expires_at'], $session['id']]);
    }
    $session['user'] = $user;
    $session['roles'] = staff_user_roles($user);
    $cached = $session;
    return $cached;
}

function staff_sign_out(): void
{
    $session = staff_current_session();
    if ($session) {
        staff_run('DELETE FROM sessions WHERE id = ?', [$session['id']]);
        staff_audit('auth.logout', $session['user_id'], 'user', $session['user_id']);
    }
    staff_clear_cookie('hlts_staff');
    staff_current_session(true);
}

/** Sign a person out everywhere (password changed, account deactivated). */
function staff_end_all_sessions(string $userId, ?string $exceptSessionId = null): void
{
    staff_run('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$userId, $exceptSessionId ?? '']);
}

/**
 * What a signed-in person must do before using the app, or null: a new password, or 2-step
 * set-up for roles that require it.
 */
function staff_pending_requirement(array $session): ?string
{
    if ((int) $session['user']['must_change_password']) {
        return 'password';
    }
    if (staff_needs_two_factor($session['roles']) && !(int) $session['user']['two_factor_enabled']) {
        return 'two_factor';
    }
    return null;
}

// ---- Half-finished sign-ins (2-step code, 2-step set-up) ----------------------------------

function staff_flow_start(string $kind, ?string $userId, ?string $challenge = null): string
{
    $token = staff_token();
    staff_run('DELETE FROM auth_flows WHERE expires_at < ?', [staff_now()]);
    staff_insert('auth_flows', [
        'id' => staff_token_hash($token),
        'kind' => $kind,
        'user_id' => $userId,
        'challenge' => $challenge,
        'attempts' => 0,
        'expires_at' => staff_now(STAFF_FLOW_MINUTES * 60),
    ]);
    staff_set_cookie('hlts_staff_flow', $token, time() + STAFF_FLOW_MINUTES * 60);
    return $token;
}

function staff_flow_get(string $kind): ?array
{
    $token = staff_get_cookie('hlts_staff_flow');
    if ($token === null) {
        return null;
    }
    $flow = staff_one('SELECT * FROM auth_flows WHERE id = ? AND kind = ? AND expires_at > ?', [staff_token_hash($token), $kind, staff_now()]);
    return $flow ?: null;
}

function staff_flow_end(?array $flow): void
{
    if ($flow) {
        staff_run('DELETE FROM auth_flows WHERE id = ?', [$flow['id']]);
    }
    staff_clear_cookie('hlts_staff_flow');
}

// ---- Password sign-in --------------------------------------------------------------------------

/**
 * Step 1 of signing in. Returns ['ok' => 'signed_in'|'needs_code'] or ['error' => message].
 * Same answer for an unknown account, a wrong password and a deactivated account.
 */
function staff_sign_in_with_password(string $login, string $password): array
{
    $ip = staff_client_ip();
    $loginKey = 'login|' . strtolower(trim($login));
    // As the current app: 5 tries per 5 minutes per account, and a wider limit per address.
    if (!staff_rate_limit($loginKey, 5, 300) || !staff_rate_limit('login-ip|' . $ip, 30, 300)) {
        return ['error' => 'Too many attempts. Wait 5 minutes and try again.'];
    }

    $user = staff_find_user_by_login($login);
    $ok = staff_check_password($user, $password);
    if (!$ok || !$user || !(int) $user['active']) {
        if ($user) {
            staff_audit('auth.login_failed', $user['id'], 'user', $user['id'], ['reason' => $ok ? 'deactivated' : 'password']);
        }
        return ['error' => 'That email or staff code and password don’t match.'];
    }
    staff_rate_limit_clear($loginKey);

    if ((int) $user['two_factor_enabled'] && staff_one('SELECT user_id FROM two_factor WHERE user_id = ?', [$user['id']])) {
        staff_flow_start('two_factor', $user['id']);
        return ['ok' => 'needs_code'];
    }
    staff_start_session($user, 'password');
    return ['ok' => 'signed_in'];
}

/** Step 2: the 6-digit code or a backup code. */
function staff_sign_in_with_code(string $code): array
{
    $flow = staff_flow_get('two_factor');
    if (!$flow) {
        return ['error' => 'Your sign-in timed out. Start again.', 'restart' => true];
    }
    if ((int) $flow['attempts'] >= 5) {
        staff_flow_end($flow);
        return ['error' => 'Too many wrong codes. Start again.', 'restart' => true];
    }
    staff_run('UPDATE auth_flows SET attempts = attempts + 1 WHERE id = ?', [$flow['id']]);

    $user = staff_find_user((string) $flow['user_id']);
    if (!$user || !(int) $user['active'] || !staff_check_two_factor_code($user['id'], $code)) {
        if ($user) {
            staff_audit('auth.code_failed', $user['id'], 'user', $user['id']);
        }
        return ['error' => 'That code didn’t work. Check your authenticator app and try again.'];
    }
    staff_flow_end($flow);
    staff_start_session($user, 'password');
    return ['ok' => 'signed_in'];
}

/** A 6-digit code (each usable once) or an unused backup code (then crossed off). */
function staff_check_two_factor_code(string $userId, string $code): bool
{
    $row = staff_one('SELECT * FROM two_factor WHERE user_id = ?', [$userId]);
    $secret = $row ? staff_decrypt($row['secret_enc']) : null;
    if (!$row || $secret === null) {
        return false;
    }

    $digits = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($digits) === TOTP_DIGITS) {
        $step = totp_verify($secret, $digits, $row['last_step'] !== null ? (int) $row['last_step'] : null);
        if ($step === null) {
            return false;
        }
        // Only the first request to claim this step wins, so the same code can't be used twice at once.
        return staff_run('UPDATE two_factor SET last_step = ? WHERE user_id = ? AND (last_step IS NULL OR last_step < ?)', [$step, $userId, $step]) === 1;
    }

    $normalised = strtolower(preg_replace('/[^a-z0-9]/i', '', $code) ?? '');
    if ($normalised === '') {
        return false;
    }
    $hashes = json_decode((string) $row['backup_codes'], true) ?: [];
    $hash = staff_token_hash('backup|' . $normalised);
    $index = array_search($hash, $hashes, true);
    if ($index === false) {
        return false;
    }
    unset($hashes[$index]);
    staff_run('UPDATE two_factor SET backup_codes = ? WHERE user_id = ? AND backup_codes = ?', [json_encode(array_values($hashes)), $userId, $row['backup_codes']]);
    staff_audit('auth.backup_code_used', $userId, 'user', $userId, ['left' => count($hashes)]);
    return true;
}

/** Hash backup codes for storage (also used by the Stage 10 copy of the current app's codes). */
function staff_hash_backup_codes(array $codes): string
{
    return json_encode(array_map(fn ($c) => staff_token_hash('backup|' . strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $c) ?? '')), array_values($codes)));
}

/** Ten new backup codes, shown once. */
function staff_new_backup_codes(): array
{
    $codes = [];
    for ($i = 0; $i < 10; $i++) {
        $raw = strtolower(base32_encode(random_bytes(5)));
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }
    return $codes;
}

/** Turn on 2-step codes after the person proved their app shows the right code. */
function staff_enable_two_factor(string $userId, string $secret, string $code): ?array
{
    $step = totp_verify($secret, $code);
    if ($step === null) {
        return null;
    }
    $codes = staff_new_backup_codes();
    staff_run('DELETE FROM two_factor WHERE user_id = ?', [$userId]);
    staff_insert('two_factor', [
        'user_id' => $userId,
        'secret_enc' => staff_encrypt($secret),
        'backup_codes' => staff_hash_backup_codes($codes),
        'last_step' => $step,
        'created_at' => staff_now(),
    ]);
    staff_run('UPDATE users SET two_factor_enabled = 1, updated_at = ? WHERE id = ?', [staff_now(), $userId]);
    staff_audit('auth.two_factor_enabled', $userId, 'user', $userId);
    return $codes;
}

// ---- Handoff from the old app ------------------------------------------------------------------

/** A safe place to return to: a path on this site, never another site. */
function staff_safe_return(?string $path): string
{
    $path = (string) $path;
    if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || str_contains($path, '\\') || strlen($path) > 255 || preg_match('/[\x00-\x1F]/', $path)) {
        return '/';
    }
    return $path;
}

/**
 * Called server to server by the old address (hlts-hr.vercel.app) with a still-valid old session
 * token. Returns the one-time link to send the browser to, or null.
 */
function staff_handoff_issue(string $legacyToken, string $returnTo): ?string
{
    $row = staff_one('SELECT * FROM legacy_sessions WHERE token_hash = ? AND expires_at > ?', [staff_token_hash($legacyToken), staff_now()]);
    if (!$row) {
        return null;
    }
    $user = staff_find_user($row['user_id']);
    if (!$user || !(int) $user['active']) {
        return null;
    }
    $pass = staff_token();
    staff_run('DELETE FROM handoff_passes WHERE expires_at < ?', [staff_now(-3600)]);
    staff_insert('handoff_passes', [
        'pass_hash' => staff_token_hash($pass),
        'user_id' => $user['id'],
        'return_to' => staff_safe_return($returnTo),
        'expires_at' => staff_now(STAFF_HANDOFF_SECONDS),
        'used_at' => null,
    ]);
    // The old session moves here: it can't be handed off twice.
    staff_run('DELETE FROM legacy_sessions WHERE token_hash = ?', [$row['token_hash']]);
    return rtrim((string) config('staff.url', 'https://staff.hltsltd.com'), '/') . '/handoff?pass=' . $pass;
}

/** The browser arrives with the pass: sign it in. Returns where to go, or null. */
function staff_handoff_redeem(string $pass): ?string
{
    $hash = staff_token_hash($pass);
    // Claim it first, so two tabs racing can't both use it.
    if (staff_run('UPDATE handoff_passes SET used_at = ? WHERE pass_hash = ? AND used_at IS NULL AND expires_at > ?', [staff_now(), $hash, staff_now()]) !== 1) {
        return null;
    }
    $row = staff_one('SELECT * FROM handoff_passes WHERE pass_hash = ?', [$hash]);
    $user = $row ? staff_find_user($row['user_id']) : null;
    if (!$user || !(int) $user['active']) {
        return null;
    }
    staff_start_session($user, 'handoff');
    return staff_safe_return($row['return_to']);
}

function staff_handoff_secret_ok(?string $given): bool
{
    $secret = (string) config('staff.handoff_secret', '');
    return $secret !== '' && is_string($given) && hash_equals($secret, $given);
}
