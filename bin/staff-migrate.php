<?php
/**
 * Apply pending changes to the staff app's database (staffapp/migrations).
 *
 *   php bin/staff-migrate.php          apply them
 *   php bin/staff-migrate.php --status list applied and waiting changes, change nothing
 *
 * The app also applies them on its own the first time a page connects, so this is only needed
 * to apply them at a chosen moment or to see where things stand. Command line only.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/staffapp/bootstrap.php';

if (!staff_db_configured()) {
    fwrite(STDERR, "The staff database isn't set up: add 'staff' => ['db' => [...]] to config/config.local.php.\n");
    exit(1);
}

try {
    $pdo = staff_db(false);
    if (in_array('--status', $argv, true)) {
        foreach (staff_applied_migrations($pdo) as $version) {
            echo "applied  $version\n";
        }
        foreach (staff_pending_migrations($pdo) as $version) {
            echo "waiting  $version\n";
        }
        exit(0);
    }

    $applied = staff_migrate($pdo);
    echo $applied ? 'Applied: ' . implode(', ', $applied) . "\n" : "Nothing to apply; the database is up to date.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Failed: ' . $e->getMessage() . "\n");
    exit(1);
}
