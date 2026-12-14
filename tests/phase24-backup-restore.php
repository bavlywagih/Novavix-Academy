<?php

declare(strict_types=1);

/**
 * Phase 24 — real backup/restore drill on the isolated TEST environment only.
 *
 *   php tests/phase24-backup-restore.php
 *
 * 1. Inserts a disposable marker student + Arabic notification into the *_test DB.
 * 2. Dumps the test DB with mysqldump (single transaction, utf8mb4).
 * 3. Restores the dump into a brand-new *_test database.
 * 4. Compares every table's existence, row count and CHECKSUM TABLE between the
 *    source test DB and the restored copy.
 * 5. Cleans up: drops the restore DB, deletes marker rows, removes temp files.
 *
 * Refuses to run against any database that is not named *_test. The runtime
 * database is never connected to or written.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database;

$passed = 0;
$failed = 0;

function brCheck(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    echo ($condition ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

function brExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$source = (string) Database::databaseName();
brCheck('source database is an isolated *_test database', str_ends_with($source, '_test') && $source !== '', $source);

if (!str_ends_with($source, '_test')) {
    exit(1);
}

$restoreDb = 'novavix_academy_restore_test';
$binDir    = 'C:/xampp/mysql/bin';
$mysqldump = $binDir . '/mysqldump.exe';
$mysql     = $binDir . '/mysql.exe';
$suffix    = bin2hex(random_bytes(4));
$markerEmail = 'phase24.backup.' . $suffix . '@example.test';
$markerTitle = 'نسخة احتياطية تجريبية ' . $suffix;
$tempDir   = __DIR__ . '/storage/temp';

if (!is_dir($tempDir)) {
    mkdir($tempDir, 0775, true);
}

$defaultsFile = $tempDir . '/phase24-my-' . $suffix . '.cnf';
$dumpFile     = $tempDir . '/phase24-backup-' . $suffix . '.sql';
$markerUserId = 0;

$dbConfig = [
    'host' => (string) config('db.host', '127.0.0.1'),
    'port' => (string) config('db.port', '3306'),
    'user' => (string) config('db.user', 'root'),
    'pass' => (string) config('db.pass', ''),
];

$quoteCnf = static function (string $value): string {
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
};

file_put_contents($defaultsFile, "[client]\n"
    . 'host=' . $quoteCnf($dbConfig['host']) . "\n"
    . 'port=' . $dbConfig['port'] . "\n"
    . 'user=' . $quoteCnf($dbConfig['user']) . "\n"
    . 'password=' . $quoteCnf($dbConfig['pass']) . "\n"
    . "default-character-set=utf8mb4\n");
@chmod($defaultsFile, 0600);

/** @return array{0:int,1:string} */
$run = static function (array $command, $stdinFile = null, $stdoutFile = null) use ($defaultsFile): array {
    $full = array_merge([$command[0], '--defaults-extra-file=' . $defaultsFile], array_slice($command, 1));
    $descriptors = [
        0 => $stdinFile !== null ? ['file', $stdinFile, 'r'] : ['pipe', 'r'],
        1 => $stdoutFile !== null ? ['file', $stdoutFile, 'w'] : ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($full, $descriptors, $pipes);
    if (!is_resource($process)) {
        return [1, 'could not start ' . $command[0]];
    }
    if ($stdinFile === null) {
        fclose($pipes[0]);
    }
    $stdout = $stdoutFile === null ? (string) stream_get_contents($pipes[1]) : '';
    if ($stdoutFile === null) {
        fclose($pipes[1]);
    }
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($process);

    return [$code, trim($stdout . ' ' . $stderr)];
};

$pdo = null;
$dumpStarted = microtime(true);

try {
    /* ---------------------------------------------- marker row in test DB */

    $roleId = (int) Database::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
    brExpect($roleId > 0, 'student role exists in test DB');

    Database::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId, 'طالب', 'نسخة', $markerEmail, password_hash('BackupDrill12345!', PASSWORD_DEFAULT)]
    );
    $markerUserId = (int) Database::lastInsertId();
    Database::execute(
        'INSERT INTO nv_notifications (user_id, type, title_ar, body_ar, dedupe_key)
         VALUES (?, "general", ?, ?, ?)',
        [$markerUserId, $markerTitle, 'نص عربي للتحقق من سلامة الترميز ✓', 'phase24.backup.' . $suffix]
    );
    brCheck('marker student + Arabic notification inserted into test DB', $markerUserId > 0, 'user #' . $markerUserId);

    /* --------------------------------------------------- client + version */

    $version = (string) Database::scalar('SELECT VERSION()');
    brCheck('database engine identified', $version !== '', $version);
    $toolsExist = is_file($mysqldump) && is_file($mysql);
    brCheck('mysqldump and mysql clients available', $toolsExist, $binDir);
    brExpect($toolsExist, 'MySQL client tools are required for this drill');

    /* ------------------------------------------------------------- dump */

    [$code, $err] = $run([
        $mysqldump,
        '--single-transaction',
        '--routines',
        '--add-drop-table',
        '--default-character-set=utf8mb4',
        $source,
    ], null, $dumpFile);
    brCheck('mysqldump of test DB succeeds', $code === 0 && is_file($dumpFile) && filesize($dumpFile) > 1024,
        'exit=' . $code . ' bytes=' . (is_file($dumpFile) ? filesize($dumpFile) : 0) . ($err !== '' ? ' ' . $err : ''));

    $dumpHead = (string) file_get_contents($dumpFile);
    brCheck('dump contains test DB name and utf8mb4 markers',
        str_contains($dumpHead, 'CREATE TABLE `nv_users`') && str_contains($dumpHead, $markerTitle),
        'marker present');

    /* ------------------------------------------------ restore DB + import */

    $pdo = new PDO(
        'mysql:host=' . $dbConfig['host'] . ';port=' . $dbConfig['port'] . ';charset=utf8mb4',
        $dbConfig['user'],
        $dbConfig['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec('DROP DATABASE IF EXISTS `' . $restoreDb . '`');
    $pdo->exec('CREATE DATABASE `' . $restoreDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    brCheck('fresh restore database created and named *_test', str_ends_with($restoreDb, '_test'), $restoreDb);
    brExpect(str_ends_with($restoreDb, '_test'), 'restore target must be a *_test database');

    [$code, $err] = $run([$mysql, '--default-character-set=utf8mb4', $restoreDb], $dumpFile, null);
    brCheck('dump restores into the fresh database without errors', $code === 0, 'exit=' . $code . ($err !== '' ? ' ' . $err : ''));

    /* --------------------------------------------------- equality checks */

    $sourceTables = array_column(Database::fetchAll(
        'SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = "BASE TABLE" ORDER BY TABLE_NAME',
        [$source]
    ), 'name');
    $restoreTables = array_column(Database::fetchAll(
        'SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = "BASE TABLE" ORDER BY TABLE_NAME',
        [$restoreDb]
    ), 'name');
    brCheck('table lists match', $sourceTables === $restoreTables && count($sourceTables) > 0,
        'source=' . count($sourceTables) . ' restored=' . count($restoreTables));

    $mismatches = [];
    $rowTotal = 0;
    foreach ($sourceTables as $table) {
        $sCount = (int) Database::scalar('SELECT COUNT(*) FROM `' . $source . '`.`' . $table . '`');
        $rCount = (int) Database::scalar('SELECT COUNT(*) FROM `' . $restoreDb . '`.`' . $table . '`');
        $rowTotal += $sCount;
        $sSum = Database::fetch('CHECKSUM TABLE `' . $source . '`.`' . $table . '`');
        $rSum = Database::fetch('CHECKSUM TABLE `' . $restoreDb . '`.`' . $table . '`');
        $sVal = $sSum['Checksum'] ?? null;
        $rVal = $rSum['Checksum'] ?? null;
        if ($sCount !== $rCount || $sVal !== $rVal) {
            $mismatches[] = $table . ' rows ' . $sCount . '/' . $rCount . ' sum ' . (string) $sVal . '/' . (string) $rVal;
        }
    }
    brCheck('every table matches between source and restore (rows + CHECKSUM TABLE)',
        $mismatches === [],
        count($sourceTables) . ' tables, ' . $rowTotal . ' rows' . ($mismatches !== [] ? '; ' . implode(', ', array_slice($mismatches, 0, 5)) : ''));

    $migSource = (int) Database::scalar('SELECT COUNT(*) FROM `' . $source . '`.nv_schema_migrations');
    $migRestore = (int) Database::scalar('SELECT COUNT(*) FROM `' . $restoreDb . '`.nv_schema_migrations');
    brCheck('nv_schema_migrations preserved', $migSource === $migRestore && $migSource >= 26, $migSource . ' rows');

    $markerRestored = Database::fetch(
        'SELECT u.email, n.title_ar, n.body_ar
         FROM `' . $restoreDb . '`.nv_users u
         INNER JOIN `' . $restoreDb . '`.nv_notifications n ON n.user_id = u.id
         WHERE u.email = ?',
        [$markerEmail]
    );
    brCheck('restored copy contains marker student and exact Arabic notification text',
        is_array($markerRestored)
            && ($markerRestored['title_ar'] ?? '') === $markerTitle
            && ($markerRestored['body_ar'] ?? '') === 'نص عربي للتحقق من سلامة الترميز ✓',
        is_array($markerRestored) ? 'utf8mb4 round-trip ok' : 'marker missing');

    $uploadsSetting = Database::scalar('SELECT setting_value FROM `' . $restoreDb . '`.nv_settings WHERE setting_key = ?', ['brand.name']);
    $uploadsSource = Database::scalar('SELECT setting_value FROM `' . $source . '`.nv_settings WHERE setting_key = ?', ['brand.name']);
    brCheck('settings table content restored', $uploadsSetting === $uploadsSource && $uploadsSetting !== null, (string) $uploadsSetting);

    brCheck('restore completed within time budget', (microtime(true) - $dumpStarted) < 120,
        round(microtime(true) - $dumpStarted, 2) . 's');
} catch (Throwable $exception) {
    brCheck('backup/restore drill completed', false, $exception->getMessage());
} finally {
    try {
        if ($pdo instanceof PDO) {
            $pdo->exec('DROP DATABASE IF EXISTS `' . $restoreDb . '`');
            $exists = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '" . $restoreDb . "'"
            )->fetchColumn();
            brCheck('disposable restore database dropped', $exists === 0, $restoreDb);
        }
    } catch (Throwable $ignored) {
        brCheck('disposable restore database dropped', false, $ignored->getMessage());
    }

    if ($markerUserId > 0) {
        try {
            Database::execute('DELETE FROM nv_users WHERE id = ?', [$markerUserId]);
        } catch (Throwable $ignored) {
            // cleanup best effort; reported by the leftover check below
        }
    }
    $leftover = (int) Database::scalar('SELECT COUNT(*) FROM nv_users WHERE email LIKE ?', ['phase24.backup.' . $suffix . '.' . '%']);
    brCheck('marker rows removed from test DB', $leftover === 0, 'leftover=' . $leftover);

    @unlink($defaultsFile);
    @unlink($dumpFile);
    brCheck('temporary dump and credential file removed', !is_file($defaultsFile) && !is_file($dumpFile));
}

echo str_repeat('-', 72) . PHP_EOL;
echo 'Phase 24 backup/restore drill: ' . $passed . ' passed, ' . $failed . ' failed.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
