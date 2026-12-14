<?php

declare(strict_types=1);

/**
 * Phase 0 test suite (dependency-free, CLI only).
 * Run: php tests/run.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database as DB;
use App\Core\Lang;
use App\Core\Locale;
use App\Core\Logger;
use App\Core\Response;
use App\Core\Router;
use App\Core\Settings;
use App\Core\View;
use App\Services\MediaTool;

function assert_true($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function check(string $name, callable $test): void
{
    global $results;

    try {
        $outcome = $test();

        if ($outcome === false) {
            throw new RuntimeException('assertion returned false');
        }

        $results[] = [
            'name'   => $name,
            'ok'     => true,
            'detail' => is_string($outcome) ? $outcome : '',
        ];
    } catch (Throwable $exception) {
        $results[] = [
            'name'   => $name,
            'ok'     => false,
            'detail' => $exception->getMessage(),
        ];
    }
}

Lang::load('ar');

check('Configuration loads', static function () {
    assert_true(config('app.name') === 'Novavix Academy', 'app.name mismatch');
    assert_true(
        is_string(config('app.version')) && preg_match('/^\d+\.\d+\.\d+$/', (string) config('app.version')) === 1,
        'app.version is not semver'
    );

    return 'version ' . config('app.version');
});

check('Session GC covers the declared lifetime', static function () {
    $idle     = max(0, (int) Config::get('security.session_idle_minutes', 120));
    $absolute = max(0, (int) Config::get('security.session_absolute_minutes', 720));
    $expected = max(1, max($idle, $absolute)) * 60;
    $actual   = (int) ini_get('session.gc_maxlifetime');

    assert_true($actual >= $expected, 'session.gc_maxlifetime is shorter than the app policy');

    return $actual . 's >= ' . $expected . 's';
});

check('Installation complete', static function () {
    assert_true(is_file(NV_BASE_PATH . '/config/config.local.php'), 'config.local.php missing');
    assert_true(is_file(NV_BASE_PATH . '/install.lock'), 'install.lock missing');
    assert_true((string) config('app.key') !== '', 'app.key is empty');

    return 'locked';
});

check('Secrets are git-ignored', static function () {
    $ignore = (string) @file_get_contents(NV_BASE_PATH . '/.gitignore');
    assert_true(strpos($ignore, '/config/config.local.php') !== false, '.gitignore does not cover config.local.php');
    assert_true(strpos($ignore, '/install.lock') !== false, '.gitignore does not cover install.lock');

    return 'config.local.php + install.lock';
});

check('Database connection', static function () {
    assert_true(DB::ping(), 'PDO connection failed');

    return (string) DB::serverVersion();
});

check('Migrations applied', static function () {
    $count = (int) DB::scalar('SELECT COUNT(*) FROM nv_schema_migrations');
    assert_true($count >= 1, 'no migrations recorded');

    return $count . ' migration(s)';
});

check('Settings seeded', static function () {
    assert_true(Settings::get('brand.name') === 'Novavix Academy', 'brand.name missing');
    assert_true(Settings::get('features.guest_enrollment') === true, 'guest enrollment flag not boolean');
    assert_true(Settings::get('payments.manual_enabled') === false, 'payments should start disabled');

    return count(Settings::all()) . ' settings';
});

check('Arabic translations resolve', static function () {
    $value = Lang::line('footer.tagline', [], 'ar');
    assert_true($value === 'تعلّم. ابنِ. أبدِع.', 'ar footer.tagline mismatch');
    assert_true(Lang::line('nav.home', [], 'ar') === 'الرئيسية', 'ar nav.home mismatch');

    return 'lang/ar.php';
});

check('Only Arabic is a supported interface locale', static function () {
    $supported = Locale::supported();
    assert_true(array_keys($supported) === ['ar'], 'unexpected locales: ' . implode(',', array_keys($supported)));
    assert_true(Locale::default() === 'ar', 'default locale is not Arabic');

    return 'ar only';
});

check('Locale split', static function () {
    assert_true(Locale::split('/ar/courses/php') === ['ar', '/courses/php'], 'ar split failed');
    assert_true(Locale::split('/ar') === ['ar', '/'], 'ar root split failed');
    assert_true(Locale::split('/courses') === [null, '/courses'], 'unprefixed split failed');
    assert_true(Locale::split('/en/courses') === [null, '/en/courses'], 'legacy prefix must not resolve as a locale');

    return '4 cases';
});

check('Direction is RTL for every supported locale', static function () {
    assert_true(Locale::dir('ar') === 'rtl', 'ar must be rtl');
    assert_true(Locale::dir() === 'rtl', 'current direction must be rtl');

    return 'ar=rtl';
});

check('HTML escaping', static function () {
    $escaped = e('<script>alert("x")</script>');
    assert_true(strpos($escaped, '<script>') === false, 'raw script tag survived');
    assert_true(strpos($escaped, '&lt;script&gt;') !== false, 'expected entities missing');

    return 'ENT_QUOTES';
});

check('CSRF token round-trip', static function () {
    $token = Csrf::token();
    assert_true(strlen($token) === 64, 'token length mismatch');
    assert_true(Csrf::validate($token), 'valid token rejected');
    assert_true(!Csrf::validate('deadbeef'), 'invalid token accepted');
    assert_true(!Csrf::validate(null), 'null token accepted');

    return '64 hex chars';
});

check('Password hashing', static function () {
    $hash = password_hash('Novavix-Test-2026', PASSWORD_DEFAULT);
    assert_true(is_string($hash) && $hash !== '', 'hash creation failed');
    assert_true(password_verify('Novavix-Test-2026', $hash), 'password_verify failed');
    assert_true(!password_verify('wrong-password', $hash), 'wrong password accepted');

    return (string) (defined('PASSWORD_ARGON2ID') ? 'argon2id available' : 'bcrypt');
});

check('Router matches parameters', static function () {
    $router = new Router();
    $router->get('/courses/{slug}', static function (array $params) {
        return Response::html((string) ($params['slug'] ?? ''));
    });

    $response = $router->dispatch('GET', '/courses/php-basics');
    assert_true($response instanceof Response, 'handler did not return Response');
    assert_true($response->body() === 'php-basics', 'route parameter mismatch');
    assert_true($response->status() === 200, 'unexpected status');

    return '/courses/{slug}';
});

check('Router 404 fallback', static function () {
    $router = new Router();
    $router->fallback(static fn (): Response => Response::html('missing', 404));

    $response = $router->dispatch('GET', '/does-not-exist');
    assert_true($response->status() === 404, 'fallback status is not 404');

    return '404';
});

check('View rendering', static function () {
    Locale::set('ar');
    $html = View::render('site.home', ['seo' => [], 'bodyClass' => 'page-home'], 'layouts.app');
    assert_true(strpos($html, 'NOVAVIX') !== false, 'brand missing from rendered view');
    assert_true(strpos($html, 'dir="rtl"') !== false, 'rtl direction missing');
    assert_true(strpos($html, 'home-hero') !== false, 'home hero missing');
    assert_true(strpos($html, 'assets/css/app.css') !== false, 'stylesheet missing');

    return strlen($html) . ' bytes';
});

check('Base URL resolved', static function () {
    $url = base_url();
    assert_true(strpos($url, 'http') === 0, 'base_url has no scheme');

    return $url;
});

check('JSON responses survive invalid UTF-8', static function () {
    $response = Response::json(['ok' => true, 'value' => "bad\xB1bytes"]);
    $decoded  = json_decode($response->body(), true);

    assert_true(is_array($decoded) && ($decoded['ok'] ?? false) === true, 'JSON did not decode');
    assert_true(strpos($response->body(), "\xB1") === false, 'raw invalid byte survived');
    assert_true(strpos($response->body(), "\u{FFFD}") !== false, 'replacement character missing');

    return 'substituted';
});

check('Storage paths writable', static function () {
    foreach (['logs', 'cache', 'temp', 'private', 'backups'] as $folder) {
        $path = NV_BASE_PATH . '/storage/' . $folder;
        assert_true(is_dir($path) && is_writable($path), 'storage/' . $folder . ' not writable');
    }

    return '5 folders';
});

check('Request id is generated and logged', static function () {
    assert_true(defined('NV_REQUEST_ID'), 'NV_REQUEST_ID missing');
    assert_true(preg_match('/^[a-f0-9]{16}$/', NV_REQUEST_ID) === 1, 'request id format');

    $marker = 'phase13.request.' . bin2hex(random_bytes(6));
    Logger::info($marker);

    $file  = NV_BASE_PATH . '/storage/logs/app-' . date('Y-m-d') . '.log';
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $found = null;

    foreach (array_reverse($lines) as $candidate) {
        if (strpos($candidate, $marker) !== false) {
            $found = $candidate;
            break;
        }
    }

    assert_true($found !== null, 'log line missing');
    $record = json_decode($found, true);
    assert_true(is_array($record) && ($record['request_id'] ?? null) === NV_REQUEST_ID, 'request id not logged');

    return 'id ' . NV_REQUEST_ID;
});

check('500 page hides traces and shows the reference', static function () {
    Locale::set('ar');
    Lang::load('ar');

    $html = View::render(
        'errors.500',
        ['exception' => new RuntimeException('SECRET-DETAIL-123'), 'seo' => [], 'bodyClass' => 'page-error'],
        'layouts.app'
    );

    assert_true(strpos($html, 'SECRET-DETAIL-123') === false, 'exception message exposed');
    assert_true(strpos($html, (string) NV_REQUEST_ID) !== false, 'request id missing from the 500 page');
    assert_true(strpos($html, '500') !== false, 'status code text missing');

    return 'reference ' . NV_REQUEST_ID;
});

check('Deprecations are logged, not turned into fatals', static function () {
    trigger_error('phase13 deprecated probe', E_USER_DEPRECATED);

    return 'no exception';
});

check('Upload paths writable', static function () {
    foreach (['images', 'videos', 'avatars'] as $folder) {
        $path = NV_BASE_PATH . '/uploads/' . $folder;
        assert_true(is_dir($path) && is_writable($path), 'uploads/' . $folder . ' not writable');
    }

    return '3 folders';
});

check('ffmpeg detection (optional)', static function () {
    $path = MediaTool::ffmpeg();

    return $path !== null ? 'found: ' . basename($path) : 'not found (MP4/YouTube still supported)';
});

check('Media probing survives a restricted open_basedir', static function () {
    $code = 'require ' . var_export(NV_BASE_PATH . '/app/bootstrap.php', true) . ';'
        . 'var_export(App\Services\MediaTool::ffmpeg());';

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open(
        [PHP_BINARY, '-d', 'open_basedir=' . NV_BASE_PATH, '-r', $code],
        $descriptors,
        $pipes
    );

    if (!is_resource($process)) {
        throw new RuntimeException('unable to start probe process');
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    assert_true($exit === 0, 'probe exited ' . $exit . ': ' . trim($stderr));
    assert_true(stripos($stdout . $stderr, 'open_basedir') === false, 'open_basedir warning leaked');

    return 'no warning';
});

// ---------------------------------------------------------------- Report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 0 test suite' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'];
        if ($result['detail'] !== '') {
            echo ' — ' . $result['detail'];
        }
        echo PHP_EOL;
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
