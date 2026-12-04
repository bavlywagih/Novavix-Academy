<?php

declare(strict_types=1);

/**
 * Create/update the isolated test database.
 *
 * Run: php tests/setup.php
 *
 * Reuses the local database credentials, but only ever creates/migrates a
 * database whose name ends in "_test". It does not copy users or any other
 * production rows.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$root     = dirname(__DIR__);
$testName = getenv('NV_TEST_DB_NAME') ?: 'novavix_academy_test';

if (preg_match('/^[a-z][a-z0-9_]*_test$/', $testName) !== 1) {
    fwrite(STDERR, "Refusing an unsafe test database name.\n");
    exit(1);
}

$local = require $root . '/config/config.local.php';
if (!is_array($local) || !isset($local['db']) || !is_array($local['db'])) {
    fwrite(STDERR, "config.local.php has no database configuration.\n");
    exit(1);
}

$db   = $local['db'];
$host = (string) ($db['host'] ?? '127.0.0.1');
$port = (int) ($db['port'] ?? 3306);
$user = (string) ($db['user'] ?? '');
$pass = (string) ($db['pass'] ?? '');

$dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port);

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    $pdo->exec(
        'CREATE DATABASE IF NOT EXISTS `' . $testName . '`
         CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    );

    $pdo->exec('USE `' . $testName . '`');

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

    $applied = array_map('strval', $pdo->query('SELECT migration FROM nv_schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
    $batch   = (int) $pdo->query('SELECT COALESCE(MAX(batch), 0) FROM nv_schema_migrations')->fetchColumn() + 1;

    $files = glob($root . '/database/migrations/*.sql') ?: [];
    sort($files);
    $ran = 0;

    foreach ($files as $file) {
        $name = basename($file);
        if (in_array($name, $applied, true)) {
            continue;
        }

        $sql = (string) file_get_contents($file);
        $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);

        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $pdo->exec($statement);
        }

        $insert = $pdo->prepare(
            'INSERT INTO nv_schema_migrations (migration, batch, ran_at) VALUES (?, ?, NOW())'
        );
        $insert->execute([$name, $batch]);
        $ran++;
    }

    $seedFile = $root . '/database/seeds/settings.php';
    $seeded   = 0;

    if (is_file($seedFile)) {
        /** @var array<int, array<int, string>> $rows */
        $rows = require $seedFile;
        $insertSeed = $pdo->prepare(
            'INSERT INTO nv_settings (setting_key, setting_value, setting_type, setting_group, label)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_key = setting_key'
        );

        foreach ($rows as $row) {
            $insertSeed->execute([$row[0], $row[1], $row[2], $row[3], $row[4]]);
            $seeded++;
        }
    }

    $settings = (int) $pdo->query('SELECT COUNT(*) FROM nv_settings')->fetchColumn();
    $migrations = (int) $pdo->query('SELECT COUNT(*) FROM nv_schema_migrations')->fetchColumn();

    echo "Test database ready: {$testName}\n";
    echo "Migrations: {$migrations} (applied now: {$ran})\n";
    echo "Settings: {$settings} (seed rows processed: {$seeded})\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Test database setup failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
