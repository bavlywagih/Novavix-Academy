<?php

declare(strict_types=1);

/**
 * Phase 13 regression — Code Lab must degrade, never 500, when migration 014
 * has not been applied to the active database (the exact state of the
 * production database before deployment).
 *
 * The test builds a throwaway *_test database with migrations 001–013 only,
 * then drives the real controller against it. It never touches the runtime
 * database and never applies 014 anywhere.
 *
 * Run: php tests/code-lab-missing-schema.php
 */

use App\Controllers\CodeLabController;
use App\Core\Database;
use App\Services\CodeLab;
use App\Services\CodeLabSql;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

// Keep progress lines buffered: app/bootstrap.php tunes session ini values,
// which PHP refuses once any output has been sent.
ob_start();

$root     = dirname(__DIR__);
$tempName = 'novavix_academy_uninstalled_test';
$labName  = 'novavix_academy_uninstalled_lab_test';

$local = require $root . '/config/config.local.php';

$db = $local['db'] ?? [];
$dsn = sprintf(
    'mysql:host=%s;port=%d;charset=utf8mb4',
    (string) ($db['host'] ?? '127.0.0.1'),
    (int) ($db['port'] ?? 3306)
);

$passed = 0;
$failed = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo '[PASS] ' . $name . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;

        return;
    }

    $failed++;
    echo '[FAIL] ' . $name . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
}

function dropDatabase(PDO $pdo, string $name): void
{
    $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`');
}

$server = new PDO($dsn, (string) ($db['user'] ?? ''), (string) ($db['pass'] ?? ''), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

echo 'Novavix Academy — Phase 13 missing-schema regression' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

try {
    dropDatabase($server, $tempName);
    dropDatabase($server, $labName);

    $server->exec('CREATE DATABASE `' . $tempName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $server->exec('USE `' . $tempName . '`');

    $server->exec(
        'CREATE TABLE nv_schema_migrations (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            migration VARCHAR(191) NOT NULL,
            batch INT UNSIGNED NOT NULL DEFAULT 1,
            ran_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_migration (migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $files = glob($root . '/database/migrations/*.sql') ?: [];
    sort($files);
    $applied = 0;

    foreach ($files as $file) {
        $name = basename($file);

        if ($name === '014_code_lab.sql') {
            continue;
        }

        $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($file));

        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $server->exec($statement);
        }

        $server->prepare('INSERT INTO nv_schema_migrations (migration, batch, ran_at) VALUES (?, 1, NOW())')
            ->execute([$name]);
        $applied++;
    }

    $seeds = $root . '/database/seeds/settings.php';

    if (is_file($seeds)) {
        $insert = $server->prepare(
            'INSERT INTO nv_settings (setting_key, setting_value, setting_type, setting_group, label)
             VALUES (?, ?, ?, ?, ?)'
        );

        foreach ((array) require $seeds as $row) {
            $insert->execute([$row[0], $row[1], $row[2], $row[3], $row[4]]);
        }
    }

    $labTables = $server->query("SHOW TABLES LIKE 'nv_lab%'")->fetchAll(PDO::FETCH_COLUMN);
    check('the throwaway database stops before migration 014', $applied >= 13 && $labTables === [], $applied . ' migrations, ' . count($labTables) . ' lab tables');

    putenv('NV_CONFIG_FILE=' . $root . '/config/config.test.php');
    putenv('NV_TEST_DB_NAME=' . $tempName);
    putenv('NV_TEST_LAB_DB_NAME=' . $labName);

    require $root . '/tests/bootstrap.php';

    $roleId = (int) Database::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
    check('the test user role exists', $roleId > 0);

    Database::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Schema', 'Missing', 'phase13.missing.schema@novavix.test', password_hash('Password12345', PASSWORD_DEFAULT), 'active']
    );
    $userId = (int) Database::lastInsertId();

    check('the academy tables exist without the Code Lab tables', Database::scalar('SELECT COUNT(*) FROM nv_users') !== null);

    check('the service reports the workspace as not installed', CodeLab::isInstalled() === false);

    $summary = CodeLab::summary($userId);
    check(
        'the dashboard summary degrades to zeros instead of throwing',
        $summary['available'] === false && $summary['projects'] === 0 && $summary['files'] === 0 && $summary['last_file'] === null
    );

    check('listing projects returns an empty list', CodeLab::projectsFor($userId) === []);
    check('opening a project returns not found', CodeLab::projectFor($userId, 1, true) === null);

    $writeBlocked = false;

    try {
        CodeLab::createProject($userId, 'Missing schema', 'blank');
    } catch (RuntimeException $exception) {
        $writeBlocked = $exception->getMessage() === 'unavailable';
    }

    check('creating a project is refused as unavailable', $writeBlocked);

    check('the SQL playground reports unavailable without a training database', CodeLabSql::isAvailable() === false);

    // Drive the real controller as a signed-in student.
    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = (int) Database::scalar('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();

    $controller = new CodeLabController();
    $page       = $controller->index([]);
    $html       = $page->body();

    check('the Code Lab page renders with 200', $page->status() === 200, 'status ' . $page->status());
    check('the page marks the workspace as not installed', strpos($html, 'data-installed="0"') !== false);
    check('the page explains the temporary state', strpos($html, 'data-lab-install-notice') !== false && strpos($html, 'code-lab-notice') !== false);
    check('new projects cannot be started from the page', preg_match('/data-action="new-project"[^>]*disabled/', $html) === 1);

    $data     = $controller->data([]);
    $payload  = json_decode($data->body(), true);

    check('the data endpoint answers 200', $data->status() === 200);
    check(
        'the data endpoint reports installed=false with no projects',
        is_array($payload)
            && ($payload['data']['installed'] ?? null) === false
            && ($payload['data']['projects'] ?? null) === []
            && ($payload['data']['sql']['available'] ?? null) === false
    );

    $create   = $controller->createProject([]);
    $created  = json_decode($create->body(), true);

    check(
        'creating a project answers 503 instead of 500',
        $create->status() === 503 && ($created['error']['code'] ?? null) === 'unavailable',
        'status ' . $create->status()
    );

    $sql = $controller->sqlExecute([]);
    $sqlPayload = json_decode($sql->body(), true);

    check(
        'SQL execution answers 503 instead of 500',
        $sql->status() === 503 && ($sqlPayload['error']['code'] ?? null) === 'unavailable',
        'status ' . $sql->status()
    );

    $headers = $page->headers();

    check(
        'the page response stays private and unindexed',
        ($headers['Cache-Control'] ?? '') === 'no-store, private' && ($headers['X-Robots-Tag'] ?? '') === 'noindex, nofollow'
    );

    check('no Code Lab tables were created by any read', Database::scalar("SHOW TABLES LIKE 'nv_lab%'") === null);
} catch (Throwable $exception) {
    check('the regression suite ran without an unexpected exception', false, get_class($exception) . ': ' . $exception->getMessage());
} finally {
    try {
        dropDatabase($server, $tempName);
        dropDatabase($server, $labName);
    } catch (Throwable $ignored) {
        echo '[WARN] could not drop the throwaway databases' . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo 'Result: ' . $passed . ' passed, ' . $failed . ' failed, ' . ($passed + $failed) . ' total' . PHP_EOL;

if (ob_get_level() > 0) {
    ob_end_flush();
}

exit($failed === 0 ? 0 : 1);
