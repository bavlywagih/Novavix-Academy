<?php

declare(strict_types=1);

/**
 * Novavix Academy — pending migration runner.
 *
 * Usage: php bin/migrate.php
 *
 * Applies every database/migrations/*.sql file that is not yet recorded in
 * nv_schema_migrations, in filename order. Safe to run repeatedly.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;

if (!is_installed()) {
    fwrite(STDERR, "Installation is not complete. Run install.php first.\n");
    exit(1);
}

function nv_split_sql(string $sql): array
{
    $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
    $parts = array_map('trim', explode(';', $sql));

    return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
}

$pdo = Database::connection();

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

$files = glob(NV_BASE_PATH . '/database/migrations/*.sql') ?: [];
sort($files);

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

        $insert = $pdo->prepare(
            'INSERT INTO nv_schema_migrations (migration, batch, ran_at) VALUES (?, ?, NOW())'
        );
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
    : "Applied {$ran} migration(s) in batch {$batch}.\n";
