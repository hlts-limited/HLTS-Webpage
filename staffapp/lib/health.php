<?php
/**
 * Server checks shown at https://staff.hltsltd.com/health.
 *
 * They prove the Hostinger account can run the staff app before anything is built on it, above
 * all that today's staff passwords will keep working: the current app stores them as argon2id
 * hashes, and PHP must be able to check those as they are.
 *
 * Only pass/fail and a plain note are shown; error details go to the server log, never the page.
 */

declare(strict_types=1);

/**
 * A hash made by the current staff app's own password library (@node-rs/argon2, with the app's
 * settings m=19456, t=2, p=1) for the throwaway text below. It is not anyone's password.
 */
const STAFF_ARGON2_SAMPLE_TEXT = 'hlts-stage0-check';
const STAFF_ARGON2_SAMPLE_HASH = '$argon2id$v=19$m=19456,t=2,p=1$9t00g7UxKVgiZ1aVK1oyug$K6rYaIt63D/uhms4xrwOjQFI/8559W0yxkWy4Y4eojo';

const STAFF_MIN_PHP = '8.2.0';

/** @return list<array{name: string, ok: bool, note: string}> */
function staff_health_checks(): array
{
    $checks = [];
    $add = function (string $name, bool $ok, string $note = '') use (&$checks) {
        $checks[] = ['name' => $name, 'ok' => $ok, 'note' => $note];
    };

    $add('PHP ' . STAFF_MIN_PHP . ' or newer', version_compare(PHP_VERSION, STAFF_MIN_PHP, '>='),
        'hPanel > Advanced > PHP Configuration');

    $argon = defined('PASSWORD_ARGON2ID')
        && password_verify(STAFF_ARGON2_SAMPLE_TEXT, STAFF_ARGON2_SAMPLE_HASH)
        && !password_verify('wrong-' . STAFF_ARGON2_SAMPLE_TEXT, STAFF_ARGON2_SAMPLE_HASH);
    $add('Existing staff passwords can be checked (argon2id)', $argon,
        $argon ? '' : 'PHP needs argon2 support; without it every staff member would need a new password');

    foreach (['pdo_mysql' => 'MySQL access', 'openssl' => 'Encryption for 2-step codes', 'mbstring' => 'Text handling', 'curl' => 'Paystack and notifications'] as $ext => $why) {
        $add($why . " ($ext)", extension_loaded($ext), 'hPanel > Advanced > PHP Configuration > PHP extensions');
    }

    if (PHP_SAPI !== 'cli') {
        $add('Served over HTTPS', staff_is_https(), 'hPanel > Security > SSL: install SSL for staff.hltsltd.com');
    }

    $logs = STORAGE_DIR . '/logs';
    $add('Storage folder writable', is_dir($logs) ? is_writable($logs) : is_writable(STORAGE_DIR));

    if (!staff_db_configured()) {
        $add('Database set up', false, "Add 'staff' => ['db' => [...]] to config/config.local.php");
        return $checks;
    }
    $add('Database set up', true);

    try {
        $pdo = staff_db();
        $add('Database connects', true);
        $pending = staff_pending_migrations($pdo);
        $add('Database tables up to date', !$pending, $pending ? count($pending) . ' change(s) waiting' : '');
    } catch (Throwable $e) {
        error_log('[staff health] database: ' . $e->getMessage());
        $add('Database connects', false, 'Check the name, user and password in config.local.php (details in the server log)');
    }

    return $checks;
}

function staff_health_ok(array $checks): bool
{
    foreach ($checks as $check) {
        if (!$check['ok']) {
            return false;
        }
    }
    return true;
}
