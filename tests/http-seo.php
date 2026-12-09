<?php

declare(strict_types=1);

/**
 * Crawler endpoints and HEAD handling (test database only).
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-seo.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$base = rtrim((string) Config::get('app.url', ''), '/');

if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];
$suffix  = bin2hex(random_bytes(4));
$courseId = 0;
$pathId   = 0;

function seoCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function seoExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function seoHttp(string $base, string $method, string $path): array
{
    $ch = curl_init($base . $path);

    $headers = [];

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_NOBODY         => $method === 'HEAD',
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
            $trimmed = trim($line);

            if ($trimmed !== '' && strpos($trimmed, ':') !== false && strpos($trimmed, 'HTTP/') !== 0) {
                [$name, $value] = explode(':', $trimmed, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }

            return strlen($line);
        },
    ]);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'headers' => $headers, 'body' => $method === 'HEAD' ? '' : $body];
}

function seoCleanup(): void
{
    global $courseId, $pathId;

    if ($pathId > 0) {
        DB::execute('DELETE FROM nv_learning_path_courses WHERE path_id = ?', [$pathId]);
        DB::execute('DELETE FROM nv_learning_paths WHERE id = ?', [$pathId]);
        $pathId = 0;
    }

    if ($courseId > 0) {
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
        $courseId = 0;
    }
}

register_shutdown_function('seoCleanup');

$courseSlug = 'seo-fixture-' . $suffix;
$pathSlug   = 'seo-path-' . $suffix;

DB::execute(
    'INSERT INTO nv_courses
        (title_ar, title_en, slug, summary_ar, summary_en, level, duration, is_free, status, sort_order)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    ['دورة فحص', 'SEO fixture', $courseSlug, 'ملخص', 'Summary', 'beginner', '1h', 1, 'published', 0]
);
$courseId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_learning_paths
        (title_ar, title_en, slug, summary_ar, summary_en, level, estimated_duration, status, sort_order)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
    ['مسار فحص', 'SEO path', $pathSlug, 'ملخص', 'Summary', 'beginner', '1h', 'published', 0]
);
$pathId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_learning_path_courses (path_id, course_id, sort_order) VALUES (?, ?, ?)',
    [$pathId, $courseId, 0]
);

seoCheck('robots.txt is served from the site root', static function () use ($base): string {
    $response = seoHttp($base, 'GET', '/robots.txt');

    seoExpect($response['status'] === 200, 'robots status ' . $response['status']);
    seoExpect(strpos((string) ($response['headers']['content-type'] ?? ''), 'text/plain') === 0, 'robots content type');
    seoExpect(strpos($response['body'], 'Sitemap: ' . $base . '/sitemap.xml') !== false, 'sitemap directive missing');
    seoExpect(strpos($response['body'], 'Disallow: /admin') !== false, 'admin directive missing');

    return '200 text/plain';
});

seoCheck('robots.txt and sitemap.xml answer HEAD without a body', static function () use ($base): string {
    foreach (['/robots.txt', '/sitemap.xml'] as $path) {
        $response = seoHttp($base, 'HEAD', $path);
        seoExpect($response['status'] === 200, $path . ' HEAD status ' . $response['status']);
        seoExpect($response['body'] === '', $path . ' HEAD returned a body');
    }

    return '2 endpoints';
});

seoCheck('sitemap.xml lists only public localized pages', static function () use ($base, $courseSlug, $pathSlug): string {
    $response = seoHttp($base, 'GET', '/sitemap.xml');

    seoExpect($response['status'] === 200, 'sitemap status ' . $response['status']);
    seoExpect(strpos((string) ($response['headers']['content-type'] ?? ''), 'application/xml') === 0, 'sitemap content type');

    $xml = simplexml_load_string($response['body']);

    seoExpect($xml !== false, 'sitemap is not valid XML');

    $locations = [];

    foreach ($xml->url as $url) {
        $locations[] = (string) $url->loc;
    }

    foreach (['/ar', '/en', '/ar/courses', '/en/courses', '/ar/paths', '/en/paths'] as $path) {
        seoExpect(in_array($base . $path, $locations, true), 'missing ' . $path);
    }

    seoExpect(in_array($base . '/ar/courses/' . $courseSlug, $locations, true), 'course missing from sitemap');
    seoExpect(in_array($base . '/en/courses/' . $courseSlug, $locations, true), 'EN course missing from sitemap');
    seoExpect(in_array($base . '/ar/paths/' . $pathSlug, $locations, true), 'path missing from sitemap');

    foreach (['/admin', '/login', '/student', '/media/'] as $forbidden) {
        foreach ($locations as $location) {
            seoExpect(strpos($location, $forbidden) === false, 'non-indexable URL leaked: ' . $location);
        }
    }

    return count($locations) . ' URLs';
});

seoCheck('HEAD follows the GET route matrix', static function () use ($base): string {
    foreach (['/ar', '/en/courses', '/ar/paths'] as $path) {
        $response = seoHttp($base, 'HEAD', $path);
        seoExpect($response['status'] === 200, $path . ' HEAD status ' . $response['status']);
    }

    return '3 pages';
});

seoCheck('PHP build is not advertised', static function () use ($base): string {
    $response = seoHttp($base, 'GET', '/ar');
    seoExpect(!isset($response['headers']['x-powered-by']), 'X-Powered-By is still present');

    return 'header removed';
});

seoCleanup();

$failed = 0;

foreach ($results as $result) {
    echo '[' . ($result['ok'] ? 'PASS' : 'FAIL') . '] ' . $result['name'];

    if ($result['detail'] !== '') {
        echo ' — ' . $result['detail'];
    }

    echo PHP_EOL;

    if (!$result['ok']) {
        $failed++;
    }
}

echo 'Result: ' . (count($results) - $failed) . ' passed, ' . $failed . ' failed, ' . count($results) . " total\n";

exit($failed === 0 ? 0 : 1);
