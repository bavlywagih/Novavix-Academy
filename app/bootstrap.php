<?php

declare(strict_types=1);

use App\Core\Config;
use App\Core\Logger;
use App\Core\Request;
use App\Core\View;

/**
 * Novavix Academy bootstrap.
 *
 * Loads configuration, registers the autoloader, prepares the session with
 * hardened cookie flags and installs global error handling. Called by
 * index.php (web) and tests/run.php (CLI).
 */

if (!defined('NV_BASE_PATH')) {
    define('NV_BASE_PATH', dirname(__DIR__));
}

// One tracing id per request/process. Logged with every record and echoed on
// the 500 page so a user can quote it without exposing technical details.
if (!defined('NV_REQUEST_ID')) {
    try {
        $requestId = bin2hex(random_bytes(8));
    } catch (\Throwable $exception) {
        // Entropy source unavailable: fall back to a non-secret unique id.
        $requestId = substr(hash('sha256', uniqid('', true)), 0, 16);
    }

    define('NV_REQUEST_ID', $requestId);
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file     = NV_BASE_PATH . '/app/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($file)) {
        require $file;
    }
});

require NV_BASE_PATH . '/app/helpers.php';

$config = require NV_BASE_PATH . '/config/config.php';

$localConfigPath = NV_BASE_PATH . '/config/config.local.php';
$configOverride  = getenv('NV_CONFIG_FILE');

// CLI test runners and the isolated PHP test server may select the dedicated
// test configuration. No other config file can be selected this way, and web
// SAPIs cannot override configuration at all.
if (in_array(PHP_SAPI, ['cli', 'cli-server'], true)
    && is_string($configOverride)
    && $configOverride !== ''
) {
    $resolved       = realpath($configOverride);
    $testConfigPath = realpath(NV_BASE_PATH . '/config/config.test.php');

    if ($resolved === false
        || $testConfigPath === false
        || $resolved !== $testConfigPath
    ) {
        throw new RuntimeException('NV_CONFIG_FILE may only select config/config.test.php.');
    }

    $localConfigPath = $resolved;
}

if (is_file($localConfigPath)) {
    $localConfig = require $localConfigPath;
    if (is_array($localConfig)) {
        $config = array_replace_recursive($config, $localConfig);
    }
}

Config::load($config);

date_default_timezone_set((string) Config::get('app.timezone', 'UTC'));
mb_internal_encoding('UTF-8');

$isDebug = (bool) Config::get('app.debug', false);

error_reporting(E_ALL);
ini_set('display_errors', $isDebug ? '1' : '0');
ini_set('display_startup_errors', $isDebug ? '1' : '0');
ini_set('log_errors', '0');

// Defense in depth: never capture function arguments inside exception traces.
// Logger::exception() already omits arguments, so this is not the only guard,
// but it also protects traces built by third-party code. PHP_INI_ALL, so it
// can be applied at runtime and should also be set in the server's php.ini.
ini_set('zend.exception_ignore_args', '1');

// Convert PHP warnings/notices into exceptions so nothing is silently ignored.
set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }

    // Deprecations must never break a page on a newer PHP release (shared
    // hosts move 8.0 -> 8.2/8.3 on their own schedule). Log them instead.
    if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
        Logger::warning('php.deprecated', ['message' => $message, 'file' => $file, 'line' => $line]);

        return true;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

// PHP's garbage collector must not delete session files before the application
// idle/absolute policy expires them. Keep the GC lifetime at least as long as
// the longest configured session lifetime.
$sessionIdle     = max(0, (int) Config::get('security.session_idle_minutes', 120));
$sessionAbsolute = max(0, (int) Config::get('security.session_absolute_minutes', 720));
$sessionLifetime = max(1, max($sessionIdle, $sessionAbsolute));
ini_set('session.gc_maxlifetime', (string) ($sessionLifetime * 60));

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_name((string) Config::get('security.session_name', 'nv_session'));

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => Request::isHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_start();
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    $nonce = csp_nonce();

    // Do not advertise the PHP build on every response.
    header_remove('X-Powered-By');

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Request-Id: ' . NV_REQUEST_ID);
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header(
        "Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' 'nonce-" . $nonce . "'; "
        . "style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob: https://i.ytimg.com; font-src 'self'; media-src 'self'; "
        . "connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; "
        . "frame-src 'self' https://www.youtube.com https://www.youtube-nocookie.com; "
        . "frame-ancestors 'self'"
    );

    if (Request::isHttps()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

set_exception_handler(static function (Throwable $exception) use ($isDebug): void {
    Logger::exception($exception);

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . PHP_EOL);
        exit(1);
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
    }

    try {
        echo View::render('errors.500', [
            'exception' => $isDebug ? $exception : null,
        ], 'layouts.app');
    } catch (Throwable $fallback) {
        echo '<!doctype html><meta charset="utf-8"><title>500 — Server error</title>'
            . '<h1>500 — Server error</h1><p>Something went wrong. Please try again later.</p>';
    }

    exit;
});
