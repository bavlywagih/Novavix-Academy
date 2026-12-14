<?php

declare(strict_types=1);

/**
 * Phase 19 — Arabic-only interface regression.
 *
 * Verifies that old /en URLs redirect to their Arabic equivalent, Arabic pages
 * declare lang="ar" dir="rtl", no language switcher / hreflang / English UI
 * text is rendered, and the sitemap exposes Arabic URLs only.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/phase19-arabic-only.php
 *
 * Uses the isolated *_test database only.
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

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

$suffix  = bin2hex(random_bytes(5));
$slug    = 'p19-' . $suffix;
$courseId = 0;

function p19Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p19Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, string>|null $data
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function p19Http(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    array $headers = ['Accept: text/html']
): array {
    $ch  = curl_init($base . $path);
    $raw = [];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$raw): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $raw[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }

            return strlen($line);
        },
    ];

    if ($method === 'POST') {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
    }

    curl_setopt_array($ch, $options);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function p19Header(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

/**
 * Path + query of a Location header, so redirects can be compared
 * independently of scheme/host.
 */
function p19Target(array $response): string
{
    $location = implode(' | ', array_map('strval', (array) ($response['headers']['location'] ?? [])));
    p19Expect($location !== '', 'missing Location header');

    $parts = parse_url($location);
    p19Expect(is_array($parts) && isset($parts['path']), 'invalid Location: ' . $location);

    $target = (string) $parts['path'];
    if (isset($parts['query'])) {
        $target .= '?' . $parts['query'];
    }

    return $target;
}

function p19Rtl(string $body, string $label): void
{
    p19Expect(str_contains($body, 'lang="ar"'), $label . ' is missing lang="ar"');
    p19Expect(str_contains($body, 'dir="rtl"'), $label . ' is missing dir="rtl"');
    p19Expect(!str_contains($body, 'lang="en"'), $label . ' still declares lang="en"');
}

function p19NoEnglishSeo(string $body, string $label): void
{
    p19Expect(stripos($body, 'hreflang=') === false, $label . ' still renders hreflang');
    p19Expect(stripos($body, 'lang-switch') === false, $label . ' still renders a language switch');
    p19Expect(stripos($body, 'locale-switch') === false, $label . ' still renders a locale switch');
}

function p19NoEnglishLinks(string $body, string $label): void
{
    p19Expect(
        preg_match('~(?:href|action|src)="[^"]*/en(?:/|\?|"|\#)~i', $body) === 0,
        $label . ' links to an /en/ URL'
    );
}

function p19NoEnglishUi(string $body, string $label): void
{
    // JSON-LD uses schema.org property names (e.g. inLanguage), not visible UI.
    $ui = (string) preg_replace(
        '~<script\b[^>]*type=["\']application/ld\+json["\'][^>]*>.*?</script>~is',
        '',
        $body
    );
    $phrases = [
        'No results found',
        'Loading...',
        'Sign in',
        'Sign up',
        'Log in',
        'Remember me',
        'Forgot password',
        'Create account',
        'Language',
        'Dashboard',
    ];

    foreach ($phrases as $phrase) {
        p19Expect(stripos($ui, $phrase) === false, $label . ' contains English UI text "' . $phrase . '"');
    }
}

function p19Cleanup(): void
{
    global $courseId;

    if ($courseId > 0) {
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
        $courseId = 0;
    }
}

register_shutdown_function('p19Cleanup');

DB::execute(
    'INSERT INTO nv_courses
        (title_ar, title_en, slug, summary_ar, summary_en, level, duration, is_free, status, sort_order)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    [
        'دورة عربية فقط ' . $suffix,
        'English Only Title ' . $suffix,
        $slug,
        'ملخص عربي',
        'English summary',
        'beginner',
        'ساعة',
        1,
        'published',
        0,
    ]
);
$courseId = (int) DB::lastInsertId();

$guestJar = NV_BASE_PATH . '/storage/temp/phase19-' . getmypid() . '.txt';
@unlink($guestJar);

register_shutdown_function(static function () use ($guestJar): void {
    @unlink($guestJar);
});

p19Check('the bare root and legacy English entry points redirect to Arabic', static function () use ($base, $guestJar): string {
    $root = p19Http($base, $guestJar, 'GET', '/');
    p19Expect($root['status'] === 302, 'root status ' . $root['status']);
    p19Expect(p19Target($root) === '/ar', 'root target ' . p19Target($root));

    foreach (['/en', '/en/'] as $path) {
        $legacy = p19Http($base, $guestJar, 'GET', $path);
        p19Expect($legacy['status'] === 301, $path . ' status ' . $legacy['status']);
        p19Expect(p19Target($legacy) === '/ar', $path . ' target ' . p19Target($legacy));
    }

    return '3 redirects';
});

p19Check('legacy English GET URLs keep their path and query string', static function () use ($base, $guestJar, $slug): string {
    $cases = [
        '/en/courses?x=1'                    => '/ar/courses?x=1',
        '/en/login'                          => '/ar/login',
        '/en/courses/' . $slug . '?lesson=5' => '/ar/courses/' . $slug . '?lesson=5',
        '/en/paths?level=beginner'           => '/ar/paths?level=beginner',
    ];

    foreach ($cases as $from => $expected) {
        $response = p19Http($base, $guestJar, 'GET', $from);
        p19Expect($response['status'] === 301, $from . ' status ' . $response['status']);
        p19Expect(p19Target($response) === $expected, $from . ' target ' . p19Target($response));
    }

    return count($cases) . ' legacy URLs';
});

p19Check('legacy English POST requests keep their method with a 308', static function () use ($base, $guestJar): string {
    $response = p19Http($base, $guestJar, 'POST', '/en/login?next=/ar', [
        'email'    => 'someone@example.test',
        'password' => 'Secret12345',
    ]);

    p19Expect($response['status'] === 308, 'legacy POST status ' . $response['status']);
    p19Expect(p19Target($response) === '/ar/login?next=/ar', 'legacy POST target ' . p19Target($response));

    return '308 /ar/login?next=/ar';
});

p19Check('the Arabic home is RTL, switcher-free and Arabic-only', static function () use ($base, $guestJar): string {
    $page = p19Http($base, $guestJar, 'GET', '/ar');
    p19Expect($page['status'] === 200, 'home status ' . $page['status']);

    p19Rtl($page['body'], 'home');
    p19NoEnglishSeo($page['body'], 'home');
    p19NoEnglishLinks($page['body'], 'home');
    p19NoEnglishUi($page['body'], 'home');

    p19Expect(str_contains($page['body'], 'href="' . $base . '/ar"'), 'Arabic nav link missing');
    p19Expect(str_contains($page['body'], 'الكورسات'), 'Arabic navigation is missing');
    p19Expect(str_contains($page['body'], '<link rel="canonical" href="' . $base . '/ar">'), 'Arabic canonical missing');

    return '200 RTL';
});

p19Check('every public guest page is Arabic, RTL and free of /en links', static function () use ($base, $guestJar): string {
    $pages = [
        '/ar',
        '/ar/courses',
        '/ar/paths',
        '/ar/login',
        '/ar/register',
        '/ar/forgot-password',
        '/ar/search?q=test',
        '/ar/skeleton',
    ];

    foreach ($pages as $path) {
        $page = p19Http($base, $guestJar, 'GET', $path);
        p19Expect($page['status'] === 200, $path . ' status ' . $page['status']);
        p19Rtl($page['body'], $path);
        p19NoEnglishSeo($page['body'], $path);
        p19NoEnglishLinks($page['body'], $path);
        p19NoEnglishUi($page['body'], $path);
    }

    return count($pages) . ' pages';
});

p19Check('course pages render Arabic content only', static function () use ($base, $guestJar, $slug, $suffix): string {
    $page = p19Http($base, $guestJar, 'GET', '/ar/courses/' . $slug);
    p19Expect($page['status'] === 200, 'course status ' . $page['status']);
    p19Rtl($page['body'], 'course');
    p19NoEnglishSeo($page['body'], 'course');
    p19NoEnglishLinks($page['body'], 'course');

    p19Expect(str_contains($page['body'], 'دورة عربية فقط ' . $suffix), 'Arabic course title missing');
    p19Expect(str_contains($page['body'], 'English Only Title ' . $suffix) === false, 'English course title leaked');
    p19Expect(str_contains($page['body'], 'English summary') === false, 'English summary leaked');

    $legacy = p19Http($base, $guestJar, 'GET', '/en/courses/' . $slug . '?lesson=5');
    p19Expect($legacy['status'] === 301, 'legacy course status ' . $legacy['status']);
    p19Expect(p19Target($legacy) === '/ar/courses/' . $slug . '?lesson=5', 'legacy course target ' . p19Target($legacy));

    return 'Arabic title only';
});

p19Check('the sitemap exposes Arabic URLs only', static function () use ($base, $guestJar): string {
    $response = p19Http($base, $guestJar, 'GET', '/sitemap.xml', null, ['Accept: application/xml']);
    p19Expect($response['status'] === 200, 'sitemap status ' . $response['status']);
    p19Expect(stripos($response['body'], 'hreflang') === false, 'sitemap still contains hreflang');
    p19Expect(str_contains($response['body'], '/en/') === false, 'sitemap contains an English URL');

    $xml = simplexml_load_string($response['body']);
    p19Expect($xml !== false, 'sitemap is not valid XML');

    $locations = [];
    foreach ($xml->url as $url) {
        $location = (string) $url->loc;
        p19Expect(str_starts_with($location, $base . '/ar'), 'non-Arabic sitemap URL: ' . $location);
        $locations[] = $location;
    }

    p19Expect(count($locations) > 0, 'sitemap is empty');

    return count($locations) . ' Arabic URLs';
});

p19Check('robots.txt points crawlers to the sitemap', static function () use ($base, $guestJar): string {
    $response = p19Http($base, $guestJar, 'GET', '/robots.txt', null, ['Accept: text/plain']);
    p19Expect($response['status'] === 200, 'robots status ' . $response['status']);
    p19Expect(str_contains($response['body'], 'Sitemap: ' . $base . '/sitemap.xml'), 'sitemap directive missing');

    return '200';
});

p19Check('unknown Arabic URLs return the Arabic 404 page in RTL', static function () use ($base, $guestJar, $suffix): string {
    $response = p19Http($base, $guestJar, 'GET', '/ar/p19-missing-' . $suffix);
    p19Expect($response['status'] === 404, '404 status ' . $response['status']);
    p19Rtl($response['body'], '404');
    p19Expect(str_contains($response['body'], 'الصفحة غير موجودة'), 'Arabic 404 title missing');
    p19NoEnglishSeo($response['body'], '404');

    return '404 RTL';
});

$passed = 0;
foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'] . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . "\n";
    } else {
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . "\n";
    }
}

echo "\n" . $passed . '/' . count($results) . " checks passed\n";

exit($passed === count($results) ? 0 : 1);
