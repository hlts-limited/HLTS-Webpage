<?php
/**
 * Checks for the staff app foundations (staffapp/).
 *
 *   php tests/staff.php
 *
 * Command line only. Uses a throwaway SQLite database (deleted afterwards), never the real
 * staff database. Exit code 0 = all passed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$testDb = $root . '/storage/test-staff-' . bin2hex(random_bytes(4)) . '.sqlite';
foreach (glob($root . '/storage/test-staff-*.sqlite') ?: [] as $old) {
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

// ---- Safety --------------------------------------------------------------------------------
same('uses the throwaway database', staff_db_config()['sqlite_path'] ?? null, $testDb);

// ---- Passwords from the current app ----------------------------------------------------------
check('argon2id is available', defined('PASSWORD_ARGON2ID'));
check('a hash made by the current app verifies', password_verify(STAFF_ARGON2_SAMPLE_TEXT, STAFF_ARGON2_SAMPLE_HASH));
check('the wrong text does not verify', !password_verify('nope', STAFF_ARGON2_SAMPLE_HASH));
check('the app settings need no rehash', !password_needs_rehash(STAFF_ARGON2_SAMPLE_HASH, PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1]));

// ---- Request paths ------------------------------------------------------------------------
same('root path', staff_request_path('/'), '/');
same('query string dropped', staff_request_path('/health?x=1'), '/health');
same('trailing slash dropped', staff_request_path('/health/'), '/health');
same('encoded path decoded', staff_request_path('/a%20b'), '/a b');

// ---- Migrations ---------------------------------------------------------------------------
same('splits statements and skips notes', staff_split_sql("-- note; here\nCREATE TABLE a (x INT);\n\nCREATE TABLE b (y INT);\n"), ['CREATE TABLE a (x INT)', 'CREATE TABLE b (y INT)']);
same('a semicolon inside a line is not a split', staff_split_sql("INSERT INTO t VALUES ('a;b');\n"), ["INSERT INTO t VALUES ('a;b')"]);

$files = array_keys(staff_migration_files());
check('migration files are found', in_array('0001_settings', $files, true), $files);

$pdo = staff_db(false);
same('everything waits before the first run', staff_pending_migrations($pdo), $files);
same('first run applies everything', staff_migrate($pdo), $files);
same('nothing waits afterwards', staff_pending_migrations($pdo), []);
same('a second run applies nothing', staff_migrate($pdo), []);
$pdo->prepare('INSERT INTO settings (name, value, updated_at) VALUES (?, ?, ?)')->execute(['attendance.grace_minutes', '10', gmdate('Y-m-d H:i:s')]);
same('settings table works', $pdo->query("SELECT value FROM settings WHERE name = 'attendance.grace_minutes'")->fetchColumn(), '10');

// ---- Health checks --------------------------------------------------------------------------
$checks = staff_health_checks();
$byName = array_column($checks, 'ok', 'name');
check('health: passwords check passes', $byName['Existing staff passwords can be checked (argon2id)'] ?? false);
check('health: database connects', $byName['Database connects'] ?? false);
check('health: tables up to date', $byName['Database tables up to date'] ?? false);
check('health: no secrets in notes', !preg_match('/pass|secret|u359996569/i', json_encode(array_column($checks, 'note'))));

// ---- Pages ----------------------------------------------------------------------------------
ob_start();
staff_view('holding');
$html = ob_get_clean();
check('holding page links to the current app', str_contains($html, 'https://hlts-hr.vercel.app'));
check('holding page repeats the CSP', str_contains($html, 'http-equiv="Content-Security-Policy"'));
check('holding page has no inline script', !str_contains($html, '<script'));

ob_start();
staff_view('health', ['checks' => [['name' => '<b>x</b>', 'ok' => false, 'note' => 'n']], 'ok' => false]);
$html = ob_get_clean();
check('health page escapes text', str_contains($html, '&lt;b&gt;x&lt;/b&gt;') && !str_contains($html, '<b>x</b>'));

echo PHP_EOL . ($failures ? "$failures failed, $passes passed" : "All $passes checks passed") . PHP_EOL;
exit($failures ? 1 : 0);
