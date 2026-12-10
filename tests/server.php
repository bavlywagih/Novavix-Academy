<?php

declare(strict_types=1);

/**
 * Router for PHP's built-in server during isolated HTTP tests.
 *
 * Start with:
 *   php -S 127.0.0.1:8099 tests/server.php
 *
 * The server always uses config/config.test.php, which points at the dedicated
 * *_test database. Internal application folders are never served.
 */

$root = dirname(__DIR__);
putenv('NV_CONFIG_FILE=' . $root . '/config/config.test.php');

$uri = rawurldecode((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));

// Null bytes and control characters make realpath() throw a ValueError and
// are never valid request targets. Apache rejects them before PHP runs; the
// built-in test server must do the same.
if (strpos($uri, "\0") !== false || preg_match('/[\x01-\x1F]/', $uri) === 1) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Bad request';
    return;
}

if (preg_match('#(^|/)\.(?!well-known/)#', $uri) === 1
    || preg_match('#^/(app|bin|config|database|lang|storage|tests|node_modules)(/|$)#', $uri) === 1
    || $uri === '/install.php'
    || $uri === '/install.lock'
) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Forbidden';
    return;
}

$target = realpath($root . $uri);

$extension = strtolower((string) pathinfo($uri, PATHINFO_EXTENSION));

if (in_array($extension, ['sql', 'md', 'log', 'lock', 'ini', 'dist', 'bak', 'env', 'sh', 'yml', 'yaml'], true)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Not found';
    return;
}

if ($uri !== '/'
    && $target !== false
    && str_starts_with($target, $root . DIRECTORY_SEPARATOR)
    && is_file($target)
    && $extension !== 'php'
) {
    return false;
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF']    = '/index.php';

require $root . '/index.php';
