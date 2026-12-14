<?php

declare(strict_types=1);

/**
 * Phase 22 — HTTP + rendering checks for the homepage (B.10).
 *
 * Run (test server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase22-home.php
 *
 * Read-only against the isolated *_test database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Lang;
use App\Core\Locale;
use App\Core\View;
use App\Services\AdminCourses;

Lang::load('ar');
Locale::set('ar');

$base = rtrim((string) Config::get('app.url', ''), '/');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];

function p22homeCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p22homeExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function p22homeGet(string $base, string $path): array
{
    $ch = curl_init($base . $path);
    $raw = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$raw): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $raw[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }

            return strlen($line);
        },
    ]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($status === 0) {
        throw new RuntimeException('HTTP request failed: ' . $path . ' ' . $error);
    }

    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

$home = p22homeGet($base, '/ar');

// ---------------------------------------------------------------- Basics

p22homeCheck('homepage loads 200 with HTML and RTL Arabic document', static function () use ($home) {
    p22homeExpect($home['status'] === 200, 'status ' . $home['status']);
    $type = implode(' ', $home['headers']['content-type'] ?? []);
    p22homeExpect(stripos($type, 'text/html') !== false, 'content-type ' . $type);
    p22homeExpect(strpos($home['body'], 'lang="ar"') !== false && strpos($home['body'], 'dir="rtl"') !== false, 'missing ar/rtl');
    p22homeExpect(stripos($home['body'], 'name="viewport"') !== false, 'viewport meta missing');

    return '200 text/html ar/rtl';
});

p22homeCheck('SEO, canonical and Open Graph meta are present', static function () use ($home) {
    $html = $home['body'];
    p22homeExpect(preg_match('/<title>[^<]+<\/title>/u', $html) === 1, 'title missing');
    p22homeExpect(preg_match('/<meta\s+name="description"\s+content="[^"]+"/u', $html) === 1, 'description missing');
    p22homeExpect(preg_match('/<link\s+rel="canonical"\s+href="http[^"]+\/ar"/u', $html) === 1, 'canonical missing');
    p22homeExpect(preg_match('/<meta\s+property="og:title"\s+content="[^"]+"/u', $html) === 1, 'og:title missing');
    p22homeExpect(preg_match('/<meta\s+property="og:description"\s+content="[^"]+"/u', $html) === 1, 'og:description missing');
    p22homeExpect(preg_match('/<meta\s+property="og:type"\s+content="website"/u', $html) === 1, 'og:type missing');
    p22homeExpect(preg_match('/<meta\s+property="og:url"\s+content="http[^"]+\/ar"/u', $html) === 1, 'og:url missing');

    return 'title + description + canonical + og:*';
});

p22homeCheck('assets are local and links contain no dead anchors', static function () use ($home, $base) {
    $html = $home['body'];
    p22homeExpect(preg_match('/href="#"|href="javascript:/i', $html) !== 1, 'placeholder anchor found');

    preg_match_all('/(?:src|href)="(https?:\/\/[^"]+)"/i', $html, $matches);
    $external = [];
    foreach ($matches[1] as $url) {
        if (strpos($url, $base) !== 0 && strpos($url, $base . '/') !== 0) {
            $external[] = $url;
        }
    }
    p22homeExpect($external === [], 'external asset/link urls: ' . implode(', ', array_slice($external, 0, 5)));
    p22homeExpect(strpos($html, 'assets/css/home.css') !== false, 'home.css not linked');
    p22homeExpect(strpos($html, 'assets/css/app.css') !== false, 'app.css not linked');

    return 'no placeholder anchors, no external assets';
});

// ---------------------------------------------------------------- Real data

p22homeCheck('hero, search, how-it-works, features and CTA are rendered', static function () use ($home) {
    $html = $home['body'];
    foreach (['home-hero', 'home-search', 'id="how-it-works"', 'home-how-step', 'home-feature-card', 'home-cta-panel'] as $needle) {
        p22homeExpect(strpos($html, $needle) !== false, 'missing: ' . $needle);
    }
    p22homeExpect(preg_match('/<form[^>]+class="home-search"[^>]+method="get"[^>]+action="http[^"]+\/ar\/courses"/u', $html) === 1
        || preg_match('/<form[^>]+class="home-search"[^>]+action="http[^"]+\/ar\/courses"[^>]+method="get"/u', $html) === 1, 'search form target');
    p22homeExpect(strpos($html, 'name="q"') !== false && strpos($html, 'name="category"') !== false, 'search fields missing');
    p22homeExpect(preg_match('/href="http[^"]+\/ar\/register"/u', $html) === 1, 'register CTA missing');
    p22homeExpect(preg_match('/href="http[^"]+\/ar\/courses"/u', $html) === 1, 'explore CTA missing');

    return 'hero + search + steps + features + CTA + register link';
});

p22homeCheck('stat strip matches real database counts', static function () use ($home) {
    $expected = [
        (int) DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE status = ?', [AdminCourses::STATUS_PUBLISHED]),
        (int) DB::scalar('SELECT COUNT(*) FROM nv_course_lessons l INNER JOIN nv_courses c ON c.id = l.course_id WHERE c.status = ? AND l.is_visible = 1', [AdminCourses::STATUS_PUBLISHED]),
        (int) DB::scalar("SELECT COUNT(*) FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id WHERE r.name = 'student' AND u.status = 'active'"),
        (int) DB::scalar("SELECT COUNT(*) FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id WHERE r.name = 'instructor' AND u.status = 'active'"),
    ];

    preg_match_all('/class="home-stat-value">([^<]+)</u', $home['body'], $matches);
    p22homeExpect(count($matches[1]) === 4, 'expected 4 stat values, got ' . count($matches[1]));
    $actual = array_map(static fn (string $v): int => (int) str_replace([',', '٬', ' '], '', $v), $matches[1]);
    p22homeExpect($actual === $expected, 'DB ' . implode(',', $expected) . ' vs page ' . implode(',', $actual));

    return implode(' / ', $actual);
});

p22homeCheck('course rails show only published courses in the expected order', static function () use ($home) {
    $html = $home['body'];
    $publishedCount = (int) DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE status = ?', [AdminCourses::STATUS_PUBLISHED]);
    p22homeExpect($publishedCount > 0, 'test database has no published courses');

    $rails = ['newest', 'views', 'free'];
    $renderedRails = 0;
    $slugs = [];

    foreach (['featured', 'newest', 'views', 'free'] as $mode) {
        $pattern = '/<section class="section home-rail home-rail-' . $mode . '".*?<\/section>/s';
        if (!preg_match($pattern, $html, $section)) {
            continue;
        }
        $renderedRails++;
        preg_match_all('/href="http[^"]+\/ar\/courses\/([a-z0-9\-_]+)"/u', $section[0], $links);
        $unique = array_values(array_unique($links[1]));
        p22homeExpect(count($unique) > 0, $mode . ' rail has no course links');
        foreach ($unique as $slug) {
            $slugs[$slug] = true;
            $status = DB::scalar('SELECT status FROM nv_courses WHERE slug = ?', [$slug]);
            p22homeExpect($status === AdminCourses::STATUS_PUBLISHED, $mode . ' rail leaked non-published ' . $slug);
        }
    }

    p22homeExpect($renderedRails >= 1, 'no rails rendered');

    $newest = DB::fetchAll('SELECT slug FROM nv_courses WHERE status = ? ORDER BY created_at DESC, id DESC LIMIT 4', [AdminCourses::STATUS_PUBLISHED]);
    $expectedNewest = array_map(static fn (array $r): string => (string) $r['slug'], $newest);
    p22homeExpect(preg_match('/<section class="section home-rail home-rail-newest".*?<\/section>/s', $html, $newestSection) === 1, 'newest rail missing');
    preg_match_all('/href="http[^"]+\/ar\/courses\/([a-z0-9\-_]+)"/u', $newestSection[0], $newestLinks);
    $seen = [];
    foreach ($newestLinks[1] as $slug) {
        if (!isset($seen[$slug])) {
            $seen[$slug] = true;
        }
    }
    p22homeExpect(array_keys($seen) === $expectedNewest, 'newest order ' . implode(',', array_keys($seen)) . ' vs ' . implode(',', $expectedNewest));

    $draftTitles = DB::fetchAll('SELECT title_ar FROM nv_courses WHERE status <> ?', [AdminCourses::STATUS_PUBLISHED]);
    foreach ($draftTitles as $row) {
        $title = trim((string) $row['title_ar']);
        if ($title !== '' && mb_strlen($title) >= 8) {
            p22homeExpect(mb_strpos($html, $title) === false, 'non-published course title leaked: ' . $title);
        }
    }

    return $renderedRails . ' rails, published-only';
});

p22homeCheck('category cards mirror active categories and link to filtered catalog', static function () use ($home) {
    $html = $home['body'];
    $rows = DB::fetchAll('SELECT slug, title_ar FROM nv_course_categories WHERE is_active = 1 ORDER BY sort_order ASC, id ASC');
    $rendered = [];
    if (preg_match_all('/class="home-category-card" href="http[^"]+\/ar\/courses\?category=([a-z0-9\-_]+)"/u', $html, $links)) {
        $rendered = $links[1];
    }
    $expected = array_map(static fn (array $r): string => (string) $r['slug'], $rows);
    p22homeExpect($rendered === $expected, 'categories ' . implode(',', $rendered) . ' vs ' . implode(',', $expected));
    if ($expected === []) {
        p22homeExpect(strpos($html, 'home-category-grid') === false, 'empty categories grid rendered');
    }
    $inactive = DB::fetchAll('SELECT slug FROM nv_course_categories WHERE is_active = 0');
    foreach ($inactive as $row) {
        p22homeExpect(strpos($html, '?category=' . (string) $row['slug'] . '"') === false, 'inactive category leaked');
    }

    return count($rendered) . ' categories';
});

p22homeCheck('testimonials render only real published reviews', static function () use ($home) {
    $html = $home['body'];

    $expected = DB::fetchAll(
        'SELECT r.body FROM nv_course_reviews r
         INNER JOIN nv_courses c ON c.id = r.course_id
         WHERE r.status = "published" AND c.status = "published" AND CHAR_LENGTH(TRIM(r.body)) > 0
         ORDER BY r.created_at DESC, r.id DESC LIMIT 3'
    );
    $hidden = DB::fetchAll(
        'SELECT r.body FROM nv_course_reviews r
         WHERE r.status <> "published" OR r.course_id IN (SELECT id FROM nv_courses WHERE status <> ?)',
        [AdminCourses::STATUS_PUBLISHED]
    );

    preg_match_all('/class="home-review-card"/u', $html, $cards);
    p22homeExpect(count($cards[0]) === count($expected), 'rendered ' . count($cards[0]) . ', expected ' . count($expected));

    foreach ($expected as $row) {
        $body = trim((string) $row['body']);
        $needle = mb_substr(preg_replace('/\s+/u', ' ', $body) ?? $body, 0, 40);
        p22homeExpect($needle === '' || mb_strpos(preg_replace('/\s+/u', ' ', $html) ?? $html, $needle) !== false, 'published review missing');
    }

    foreach ($hidden as $row) {
        $body = trim((string) $row['body']);
        if (mb_strlen($body) >= 12) {
            p22homeExpect(mb_strpos($html, $body) === false, 'unpublished review body leaked');
        }
    }

    if ($expected === []) {
        p22homeExpect(strpos($html, 'home-reviews') === false, 'empty reviews section rendered');
    }

    return count($expected) . ' published review(s)';
});

p22homeCheck('instructors and paths sections appear only with real data', static function () use ($home) {
    $html = $home['body'];

    $instructorCount = (int) DB::scalar(
        "SELECT COUNT(DISTINCT u.id) FROM nv_users u
         INNER JOIN nv_courses c ON c.instructor_id = u.id AND c.status = 'published'
         WHERE u.status = 'active'"
    );
    preg_match_all('/class="home-instructor-card"/u', $html, $cards);
    p22homeExpect(count($cards[0]) === min(4, $instructorCount), 'instructor cards ' . count($cards[0]) . ' vs expected ' . min(4, $instructorCount));
    p22homeExpect($instructorCount > 0 || strpos($html, 'id="home-instructors"') === false, 'instructors section rendered without eligible instructors');

    preg_match_all('/href="http[^"]+\/ar\/instructors\/(\d+)"/u', $html, $links);
    foreach (array_unique($links[1] ?? []) as $id) {
        $exists = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_users u
             WHERE u.status = 'active' AND u.id = ?
               AND EXISTS (SELECT 1 FROM nv_courses c WHERE c.instructor_id = u.id AND c.status = 'published')",
            [(int) $id]
        );
        p22homeExpect($exists > 0, 'instructor card for ineligible user ' . $id);
    }

    $pathCount = (int) DB::scalar(
        "SELECT COUNT(*) FROM nv_learning_paths p
         WHERE p.status = 'published' AND EXISTS (
             SELECT 1 FROM nv_learning_path_courses pc
             INNER JOIN nv_courses c ON c.id = pc.course_id
             WHERE pc.path_id = p.id AND c.status = 'published'
         )"
    );
    if ($pathCount === 0) {
        p22homeExpect(strpos($html, 'id="home-paths"') === false, 'paths section rendered without published paths');
    } else {
        p22homeExpect(strpos($html, 'id="home-paths"') !== false, 'paths section missing with published paths');
    }

    return 'instructors ' . count($cards[0]) . ', published paths ' . $pathCount;
});

p22homeCheck('all non-course homepage links resolve without server errors', static function () use ($home, $base) {
    preg_match_all('/<a[^>]+href="(https?:\/\/[^"]+)"/u', $home['body'], $matches);
    $paths = [];
    foreach ($matches[1] as $url) {
        if (strpos($url, $base) !== 0) {
            continue;
        }
        $path = substr($url, strlen($base));
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        if (preg_match('#^/ar/courses/[a-z0-9\-_]+#u', $path)) {
            continue; // visiting a course counts a view in the test DB; covered by browser fetch check
        }
        $paths[$path] = true;
    }
    p22homeExpect(count($paths) >= 5, 'too few navigation links: ' . count($paths));

    $broken = [];
    foreach (array_keys($paths) as $path) {
        $response = p22homeGet($base, $path);
        if ($response['status'] >= 400) {
            $broken[] = $response['status'] . ' ' . $path;
        }
    }
    p22homeExpect($broken === [], 'broken links: ' . implode(' | ', array_slice($broken, 0, 5)));

    return count($paths) . ' link(s) resolved';
});

// ---------------------------------------------------------------- States

p22homeCheck('homepage degrades gracefully when there is no data', static function () {
    Lang::load('ar');
    Locale::set('ar');

    $html = View::render('site.home', [
        'seo'         => ['title' => 't', 'description' => 'd', 'canonical' => 'c', 'robots' => 'index,follow'],
        'categories'  => [],
        'stats'       => ['courses' => 0, 'lessons' => 0, 'students' => 0, 'instructors' => 0, 'views' => 0],
        'rails'       => ['featured' => [], 'newest' => [], 'views' => [], 'free' => []],
        'paths'       => [],
        'instructors' => [],
        'reviews'     => [],
        'hasCourses'  => false,
        'bodyClass'   => 'page-home',
    ], 'layouts.app');

    p22homeExpect(strpos($html, 'home-hero') !== false, 'hero missing in empty state');
    p22homeExpect(strpos($html, 'home-rail') === false, 'empty rails rendered');
    p22homeExpect(strpos($html, 'home-empty') !== false, 'empty courses state missing');
    p22homeExpect(strpos($html, 'home-reviews') === false, 'empty reviews rendered');
    p22homeExpect(strpos($html, 'home-category-grid') === false, 'empty category grid rendered');
    p22homeExpect(strpos($html, 'Warning:') === false && strpos($html, 'Notice:') === false, 'PHP warning in empty state');

    return 'empty state renders CTA and no empty sections';
});

p22homeCheck('missing optional view data does not break the view', static function () {
    Lang::load('ar');
    Locale::set('ar');

    $html = View::render('site.home', ['seo' => []], 'layouts.app');
    p22homeExpect(strpos($html, 'home-hero') !== false, 'hero missing when optional vars omitted');
    p22homeExpect(strpos($html, 'Warning:') === false && strpos($html, 'Notice:') === false, 'PHP warning with omitted vars');

    return 'null defaults safe';
});

// ---------------------------------------------------------------- Report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 22 homepage (HTTP)' . PHP_EOL;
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
