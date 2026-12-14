<?php

declare(strict_types=1);

/**
 * Novavix Academy — migration runner with a live-database guard.
 *
 * Usage:
 *   php bin/migrate.php                       # apply pending migrations (confirms unless the target is *_test)
 *   php bin/migrate.php --status              # report only: target database, applied files, pending files
 *   php bin/migrate.php --yes                 # non-interactive deploy (skips the prompt)
 *   NV_CONFIG_FILE="$PWD/config/config.test.php" php bin/migrate.php   # isolated test database
 *
 * Applies every database/migrations/*.sql file that is not yet recorded in
 * nv_schema_migrations, in filename order. Safe to run repeatedly.
 *
 * The guard exists because this tool reads whatever config/config.php points at.
 * Forgetting NV_CONFIG_FILE used to migrate the live site database silently, and
 * two such accidents are on record (Phase 18 batch 15, Phase 21 batches 16-17).
 * A non-test target now needs a typed "yes", --yes, or NV_ALLOW_RUNTIME_WRITE=1.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\RuntimeGuard;

if (!is_installed()) {
    fwrite(STDERR, "Installation is not complete. Run install.php first.\n");
    exit(1);
}

$argv       = (array) ($_SERVER['argv'] ?? []);
$statusOnly = in_array('--status', $argv, true) || in_array('--check', $argv, true) || in_array('--dry-run', $argv, true);
$pdo        = Database::connection();

/**
 * Splits a migration file into executable statements (comment lines removed).
 *
 * @return array<int, string>
 */
function nv_split_sql(string $sql): array
{
    $sql   = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    $parts = array_map('trim', explode(';', $sql));

    return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
}

/**
 * All migration files on disk, filename order.
 *
 * @return array<int, string>
 */
function nv_migration_files(): array
{
    $files = glob(NV_BASE_PATH . '/database/migrations/*.sql') ?: [];
    sort($files);

    return array_values($files);
}

/**
 * Migration log rows, or null when the log table is missing.
 *
 * @return array<int, array<string, mixed>>|null
 */
function nv_recorded_migrations(PDO $pdo): ?array
{
    if ($pdo->query('SHOW TABLES LIKE "nv_schema_migrations"')->fetchAll() === []) {
        return null;
    }

    return $pdo->query(
        'SELECT migration, batch, ran_at FROM nv_schema_migrations ORDER BY id'
    )->fetchAll(PDO::FETCH_ASSOC);
}

fwrite(STDOUT, 'Target database : ' . RuntimeGuard::describeTarget() . "\n");
fwrite(STDOUT, 'Config in use   : ' . (getenv('NV_CONFIG_FILE')
    ? 'NV_CONFIG_FILE=' . (string) getenv('NV_CONFIG_FILE')
    : 'config/config.php (+ config.local.php)') . "\n");
fwrite(STDOUT, "app.env         : " . (string) Config::get('app.env', '') . "\n");
fwrite(STDOUT, "Mode            : " . ($statusOnly ? 'report only (--status)' : 'apply') . "\n\n");

$files = nv_migration_files();
$rows  = nv_recorded_migrations($pdo);
$names = [];

foreach ((array) $rows as $row) {
    $names[] = (string) $row['migration'];
    fwrite(STDOUT, "  [batch {$row['batch']}] {$row['migration']}  at {$row['ran_at']}\n");
}

if ($rows === null) {
    fwrite(STDOUT, "nv_schema_migrations does not exist yet — nothing has been migrated.\n");
    fwrite(STDOUT, 'Pending (' . count($files) . "):\n");

    foreach ($files as $file) {
        fwrite(STDOUT, '  [ ] ' . basename($file) . "\n");
    }
} else {
    $pending = array_values(array_filter(
        array_map('basename', $files),
        static fn (string $name): bool => !in_array($name, $names, true)
    ));

    fwrite(STDOUT, 'Applied (' . count($names) . ") above; Pending (" . count($pending) . "):\n");

    foreach ($pending as $name) {
        fwrite(STDOUT, '  [ ] ' . $name . "\n");
    }
}

if ($statusOnly) {
    exit(0);
}

$pendingCount = $rows === null ? count($files) : count($pending);

if ($pendingCount === 0) {
    fwrite(STDOUT, "\nNothing to migrate. Database is up to date.\n");
    exit(0);
}

if (!RuntimeGuard::authorizeInteractive(
    'apply ' . $pendingCount . ' pending migration file(s) to ' . RuntimeGuard::describeTarget()
)) {
    exit(1);
}

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS nv_schema_migrations (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        migration VARCHAR(191) NOT NULL,
        batch INT UNSIGNED NOT NULL DEFAULT 1,
        ran_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_migration (migration)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

$applied = $pdo->query('SELECT migration FROM nv_schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$applied = array_map('strval', $applied);
$batch   = (int) $pdo->query('SELECT COALESCE(MAX(batch), 0) FROM nv_schema_migrations')->fetchColumn() + 1;

$ran = 0;

foreach ($files as $file) {
    $name = basename($file);

    if (in_array($name, $applied, true)) {
        continue;
    }

    $sql = (string) file_get_contents($file);

    try {
        foreach (nv_split_sql($sql) as $statement) {
            $pdo->exec($statement);
        }

        $insert = $pdo->prepare('INSERT INTO nv_schema_migrations (migration, batch, ran_at) VALUES (?, ?, NOW())');
        $insert->execute([$name, $batch]);

        echo "  [ok] {$name}\n";
        $ran++;
    } catch (Throwable $exception) {
        fwrite(STDERR, "  [fail] {$name}: " . $exception->getMessage() . "\n");
        exit(1);
    }
}

echo $ran === 0
    ? "Nothing to migrate. Database is up to date.\n"
    : 'Applied ' . $ran . ' migration(s) in batch ' . $batch . ' to ' . RuntimeGuard::describeTarget() . ".\n";
