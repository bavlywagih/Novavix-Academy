<?php

declare(strict_types=1);

/**
 * Novavix Academy — read-only host capability audit for Code Lab.
 *
 * Usage: php bin/host-audit.php
 *
 * The script never executes student code, never writes into the application
 * database and never creates databases or tables. It reports what the current
 * host allows so the Code Lab execution policy can be based on facts.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;

function audit_value(string $value): string
{
    return $value === '' ? '(empty)' : $value;
}

$disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

$functions = [];
foreach (['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_fork', 'putenv'] as $function) {
    $functions[$function] = function_exists($function) && !in_array($function, $disabled, true);
}

$tempDir = sys_get_temp_dir();
$tempWrite = false;
$tempFile  = '';
$tempDelete = false;

if (is_dir($tempDir) && is_writable($tempDir)) {
    $tempFile = $tempDir . DIRECTORY_SEPARATOR . 'nv-audit-' . bin2hex(random_bytes(6)) . '.tmp';
    $tempWrite = @file_put_contents($tempFile, 'audit') !== false;

    if (is_file($tempFile)) {
        $tempDelete = @unlink($tempFile);
    }
}

$database = [
    'connected' => Database::ping(),
    'server'    => Database::serverVersion(),
    'name'      => Database::databaseName(),
    'user'      => null,
    'grants'    => [],
    'privileges'=> [],
    'databases' => [],
];

if ($database['connected']) {
    try {
        $database['user'] = (string) Database::scalar('SELECT CURRENT_USER()');
        $grants = Database::fetchAll('SHOW GRANTS');
        foreach ($grants as $row) {
            $line = (string) array_values($row)[0];
            $database['grants'][] = $line;

            if (preg_match('/GRANT (.+?) ON /i', $line, $match) === 1) {
                foreach (array_map('trim', explode(',', $match[1])) as $privilege) {
                    $database['privileges'][] = $privilege;
                }
            }
        }
        $database['privileges'] = array_values(array_unique($database['privileges']));

        foreach (Database::fetchAll('SHOW DATABASES') as $row) {
            $database['databases'][] = (string) array_values($row)[0];
        }
    } catch (Throwable $exception) {
        $database['error'] = $exception->getMessage();
    }
}

$writable = [];
foreach (['storage/logs', 'storage/cache', 'storage/temp', 'storage/private', 'storage/backups'] as $folder) {
    $path = NV_BASE_PATH . '/' . $folder;
    $writable[$folder] = is_dir($path) && is_writable($path);
}

$labDb = (string) Config::get('db.lab_name', '');

$report = [
    'php' => [
        'version'            => PHP_VERSION,
        'sapi'               => PHP_SAPI,
        'os'                 => PHP_OS_FAMILY,
        'disable_functions'  => (string) ini_get('disable_functions'),
        'open_basedir'       => (string) ini_get('open_basedir'),
        'max_execution_time' => (string) ini_get('max_execution_time'),
        'memory_limit'       => (string) ini_get('memory_limit'),
        'post_max_size'      => (string) ini_get('post_max_size'),
        'upload_max_filesize'=> (string) ini_get('upload_max_filesize'),
        'allow_url_fopen'    => (string) ini_get('allow_url_fopen'),
        'allow_url_include'  => (string) ini_get('allow_url_include'),
        'session_save_path'  => (string) ini_get('session.save_path'),
    ],
    'process_functions' => $functions,
    'temp_dir' => [
        'path'        => $tempDir,
        'writable'    => is_dir($tempDir) && is_writable($tempDir),
        'create_file' => $tempWrite,
        'delete_file' => $tempDelete,
    ],
    'storage' => $writable,
    'database' => $database,
    'lab_database' => [
        'configured' => $labDb !== '',
        'name'       => $labDb !== '' ? $labDb : null,
        'separate'   => $labDb !== '' && $labDb !== (string) Database::databaseName(),
    ],
    'policy' => [
        'php_student_execution' => false,
        'reason' => 'Shared hosting has no per-user PHP process, chroot or sandbox. Student PHP would run with the application user, files and session.',
    ],
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
