<?php
/**
 * The staff app's database: its own MySQL database on Hostinger, separate from the website's.
 *
 * Connection details live under 'staff' => ['db' => [...]] in config/config.local.php.
 * Schema changes are numbered SQL files in staffapp/migrations. Pending ones are applied
 * automatically the first time a request connects (one at a time, under a lock), and can also
 * be applied by hand with: php bin/staff-migrate.php
 */

declare(strict_types=1);

/** Connection details, with the test override applied (tests/staff.php, command line only). */
function staff_db_config(): array
{
    $cfg = (array) config('staff.db', []);
    $cfg += ['driver' => 'mysql', 'host' => 'localhost', 'port' => 3306, 'name' => '', 'user' => '', 'pass' => ''];

    $testDb = PHP_SAPI === 'cli' ? (string) getenv('HLTS_TEST_STAFF_SQLITE') : '';
    if ($testDb !== '') {
        $cfg = ['driver' => 'sqlite', 'sqlite_path' => $testDb] + $cfg;
    } elseif (PHP_SAPI === 'cli-server' && ($cfg['name'] === '' || $cfg['user'] === '')) {
        // Local preview (php -S) without MySQL details: a throwaway SQLite file in storage/.
        // Never used on Hostinger, which doesn't run PHP's built-in server.
        $cfg = ['driver' => 'sqlite', 'sqlite_path' => STORAGE_DIR . '/staff-dev.sqlite'] + $cfg;
    }
    return $cfg;
}

function staff_db_configured(): bool
{
    $cfg = staff_db_config();
    if ($cfg['driver'] === 'sqlite') {
        return !empty($cfg['sqlite_path']);
    }
    return $cfg['name'] !== '' && $cfg['user'] !== '';
}

/** The shared connection. Applies pending migrations on first use unless told not to. */
function staff_db(bool $migrate = true): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if (!staff_db_configured()) {
        throw new RuntimeException('Staff database is not configured (config.local.php: staff.db).');
    }

    $cfg = staff_db_config();
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    if ($cfg['driver'] === 'sqlite') {
        $pdo = new PDO('sqlite:' . $cfg['sqlite_path'], null, null, $options);
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], (int) $cfg['port'], $cfg['name']);
        $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], $options);
        // Times are stored in UTC; pages show them in Lagos time.
        $pdo->exec("SET time_zone = '+00:00'");
    }

    if ($migrate) {
        staff_migrate($pdo);
    }
    return $pdo;
}

/** Migration files in order: ['0001_settings' => '/path/0001_settings.sql', ...] */
function staff_migration_files(): array
{
    $files = [];
    foreach (glob(STAFF_ROOT . '/migrations/*.sql') ?: [] as $file) {
        $files[basename($file, '.sql')] = $file;
    }
    ksort($files, SORT_STRING);
    return $files;
}

function staff_applied_migrations(PDO $pdo): array
{
    staff_ensure_migrations_table($pdo);
    return $pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
}

function staff_pending_migrations(PDO $pdo): array
{
    return array_values(array_diff(array_keys(staff_migration_files()), staff_applied_migrations($pdo)));
}

function staff_ensure_migrations_table(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(100) NOT NULL PRIMARY KEY,
        applied_at DATETIME NOT NULL
    )');
}

/**
 * Apply every pending migration, oldest first. Returns the versions applied.
 *
 * MySQL commits each CREATE/ALTER on its own, so a migration cannot be rolled back halfway:
 * keep each file to one change, and a failure stops the run before later files.
 */
function staff_migrate(PDO $pdo): array
{
    $files = staff_migration_files();
    staff_ensure_migrations_table($pdo);
    if (!array_diff(array_keys($files), staff_applied_migrations($pdo))) {
        return [];
    }

    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql && (int) $pdo->query("SELECT GET_LOCK('hlts_staff_migrate', 30)")->fetchColumn() !== 1) {
        throw new RuntimeException('Another request is applying staff database changes; try again shortly.');
    }

    $applied = [];
    try {
        // Read again under the lock: another request may have finished first.
        foreach (array_diff(array_keys($files), staff_applied_migrations($pdo)) as $version) {
            foreach (staff_split_sql((string) file_get_contents($files[$version])) as $statement) {
                if (!$mysql) {
                    // Tests run on SQLite, where an INTEGER PRIMARY KEY numbers itself.
                    $statement = str_replace(' AUTO_INCREMENT', '', $statement);
                }
                $pdo->exec($statement);
            }
            $stmt = $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');
            $stmt->execute([$version, gmdate('Y-m-d H:i:s')]);
            $applied[] = $version;
        }
    } finally {
        if ($mysql) {
            $pdo->query("SELECT RELEASE_LOCK('hlts_staff_migrate')");
        }
    }
    return $applied;
}

/** Split a migration file into statements: one per ";" at the end of a line. "--" lines are notes. */
function staff_split_sql(string $sql): array
{
    $lines = array_filter(
        preg_split('/\R/', $sql) ?: [],
        fn (string $line) => !str_starts_with(ltrim($line), '--')
    );
    $statements = preg_split('/;\s*(\R|$)/', implode("\n", $lines)) ?: [];
    return array_values(array_filter(array_map('trim', $statements), fn (string $s) => $s !== ''));
}

// ---- Query helpers: prepared statements only -------------------------------------------------

function staff_all(string $sql, array $params = []): array
{
    $stmt = staff_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function staff_one(string $sql, array $params = []): ?array
{
    $stmt = staff_db()->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function staff_value(string $sql, array $params = [])
{
    $stmt = staff_db()->prepare($sql);
    $stmt->execute($params);
    $value = $stmt->fetchColumn();
    return $value === false ? null : $value;
}

function staff_run(string $sql, array $params = []): int
{
    $stmt = staff_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

/** Insert a row. Table and column names come from code, never from input. */
function staff_insert(string $table, array $row): void
{
    $columns = array_keys($row);
    $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $columns), implode(', ', array_fill(0, count($columns), '?')));
    staff_db()->prepare($sql)->execute(array_values($row));
}

/** Now, in UTC, as stored in the database. */
function staff_now(int $offsetSeconds = 0): string
{
    return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
}
