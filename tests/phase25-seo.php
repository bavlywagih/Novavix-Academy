<?php

declare(strict_types=1);

/**
 * Phase 25.3 — SEO metadata, JSON-LD, robots/sitemap, noindex headers and
 * admin SEO controls (site defaults + per-course overrides).
 *
 * Run (test server on 127.0.0.1:8099):
 *   C:\xampp\php\php.exe tests\phase25-seo.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Lang;
use App\Core\Settings;

$base = rtrim((string) Config::get('app.url', ''), '');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured.\n");
    exit(1);
}

$results = [];
$jars = [];
$userIds = [];
$courseIds = [];
$suffix = bin2hex(random_bytes(5));
$emailBase = 'phase25.seo.' . $suffix . '.';
$password = 'Phase25Seo12345!';

function p25sCheck(string $name, callable $test): void
{
    global $results;
    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p25sExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{status:int, body:string, headers:array<string,array<int,string>>} */
function p25sHttp(string $base, string $jar, string $method, string $path, ?array $data = null): array
{
    $ch = curl_init($base . $path);
    $raw = [];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_HTTPHEADER => ['Accept: text/html, application/json'],
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$raw): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $raw[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }
            return strlen($line);
        },
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
    }
    curl_setopt_array($ch, $options);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function p25sHeader(array $response, string $name): string
{
    return (string) ($response['headers'][strtolower($name)][0] ?? '');
}

function p25sJar(string $name): string
{
    global $jars;
    $jar = NV_BASE_PATH . '/storage/temp/phase25-seo-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);
    return $jar;
}

function p25sLogin(string $base, string $jar, string $email): void
{
    global $password;
    $form = p25sHttp($base, $jar, 'GET', '/ar/login');
    p25sExpect(preg_match('/name="_token" value="([a-f0-9]{32,})"/', $form['body'], $m) === 1, 'login token missing');
    $login = p25sHttp($base, $jar, 'POST', '/ar/login', [
        '_token' => $m[1],
        'email' => $email,
        'password' => $password,
    ]);
    p25sExpect($login['status'] === 302, 'login ' . $email . ' status ' . $login['status']);
}

function p25sToken(string $base, string $jar, string $path): string
{
    $page = p25sHttp($base, $jar, 'GET', $path);
    p25sExpect($page['status'] === 200, 'token page ' . $path . ' status ' . $page['status']);
    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $page['body'], $m) === 1) {
        return $m[1];
    }
    if (preg_match('/data-csrf="([a-f0-9]{32,})"/', $page['body'], $m) === 1) {
        return $m[1];
    }
    throw new RuntimeException('no CSRF token on ' . $path);
}

function p25sMeta(string $html, string $name): string
{
    if (preg_match('/<meta\s+(?:name|property)="' . preg_quote($name, '/') . '"\s+content="([^"]*)"/i', $html, $m) === 1) {
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return '';
}

/** @return array<int, array<string, mixed>> */
function p25sSchemas(string $html): array
{
    $out = [];
    if (preg_match_all('/<script[^>]*type="application\/ld\+json"[^>]*>(.*?)<\/script>/s', $html, $m) > 0) {
        foreach ($m[1] as $json) {
            $decoded = json_decode(trim($json), true);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }
    }
    return $out;
}

/** @param array<int, array<string, mixed>> $schemas */
function p25sHasSchema(array $schemas, string $type, ?callable $predicate = null): bool
{
    foreach ($schemas as $schema) {
        $types = (array) ($schema['@type'] ?? []);
        if (in_array($type, $types, true) && ($predicate === null || $predicate($schema))) {
            return true;
        }
    }
    return false;
}

function p25sRoleId(string $name): int
{
    return (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
}

function p25sUser(string $role, string $label): int
{
    global $emailBase, $password, $userIds;
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p25sRoleId($role), 'اختبار', $label, $emailBase . $label . '@example.test', password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $userIds[] = $id;
    return $id;
}

function p25sCourse(string $slug, string $title, string $status, int $instructorId, int $adminId): int
{
    global $courseIds;
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "1 hour", "0.00", 1, ?, ?, ?, ?)',
        [$title, $slug, 'ملخص ' . $slug, 'وصف ' . $slug, $status, $instructorId, $adminId, $adminId]
    );
    $id = (int) DB::lastInsertId();
    $courseIds[] = $id;
    return $id;
}

try {
    Lang::load('ar');

    $adminId = p25sUser('admin', 'admin');
    $instructorId = p25sUser('instructor', 'inst');
    p25sUser('student', 'student');

    $slugA = 'p25-seo-a-' . $suffix;
    $slugB = 'p25-seo-b-' . $suffix;
    $slugDraft = 'p25-seo-draft-' . $suffix;
    $titleA = 'كورس SEO الأول ' . $suffix;
    $titleB = 'كورس SEO الثاني ' . $suffix;
    $courseA = p25sCourse($slugA, $titleA, 'published', $instructorId, $adminId);
    $courseB = p25sCourse($slugB, $titleB, 'published', $instructorId, $adminId);
    p25sCourse($slugDraft, 'مسودة SEO ' . $suffix, 'draft', $instructorId, $adminId);

    $adminJar = p25sJar('admin');
    $instJar = p25sJar('inst');
    $studentJar = p25sJar('student');
    $guestJar = p25sJar('guest');
    p25sLogin($base, $adminJar, $emailBase . 'admin@example.test');
    p25sLogin($base, $instJar, $emailBase . 'inst@example.test');
    p25sLogin($base, $studentJar, $emailBase . 'student@example.test');

    $siteTitle = 'عنوان SEO مخصص ' . $suffix;
    $siteDesc = 'وصف SEO مخصص للموقع ' . $suffix;
    $ogImage = 'https://cdn.example.test/og-' . $suffix . '.png';

    p25sCheck('robots.txt and sitemap.xml are served dynamically and exclude private pages', static function () use (
        $base, $guestJar, $slugA, $slugDraft
    ): string {
        $robots = p25sHttp($base, $guestJar, 'GET', '/robots.txt');
        p25sExpect($robots['status'] === 200, 'robots status ' . $robots['status']);
        p25sExpect(str_contains(p25sHeader($robots, 'content-type'), 'text/plain'), 'robots content-type');
        p25sExpect(str_contains($robots['body'], 'Sitemap: ' . $base . '/sitemap.xml'), 'sitemap line missing');
        p25sExpect(str_contains($robots['body'], 'Disallow: /*/admin'), 'admin disallow missing');
        p25sExpect(str_contains($robots['body'], 'Disallow: /*/student'), 'student disallow missing');

        $sitemap = p25sHttp($base, $guestJar, 'GET', '/sitemap.xml');
        p25sExpect($sitemap['status'] === 200, 'sitemap status ' . $sitemap['status']);
        p25sExpect(str_contains(p25sHeader($sitemap, 'content-type'), 'xml'), 'sitemap content-type');
        $xml = @simplexml_load_string($sitemap['body']);
        p25sExpect($xml !== false, 'sitemap is not valid XML');
        p25sExpect(str_contains($sitemap['body'], '/ar/courses/' . $slugA), 'published course missing from sitemap');
        p25sExpect(!str_contains($sitemap['body'], '/ar/courses/' . $slugDraft), 'draft course leaked into sitemap');
        p25sExpect(!str_contains($sitemap['body'], '/admin'), 'private admin URL in sitemap');
        p25sExpect(!str_contains($sitemap['body'], '/student'), 'private student URL in sitemap');
        p25sExpect(substr_count($sitemap['body'], '<url>') >= 5, 'sitemap too small');
        return 'robots + ' . substr_count($sitemap['body'], '<url>') . ' sitemap URLs';
    });

    p25sCheck('home page exposes Organization and WebSite schema plus Open Graph/Twitter tags', static function () use (
        $base, $guestJar
    ): string {
        $home = p25sHttp($base, $guestJar, 'GET', '/ar');
        p25sExpect($home['status'] === 200, 'home status ' . $home['status']);
        p25sExpect(p25sMeta($home['body'], 'robots') === 'index,follow', 'home robots ' . p25sMeta($home['body'], 'robots'));
        p25sExpect(p25sMeta($home['body'], 'og:title') !== '', 'og:title missing');
        p25sExpect(p25sMeta($home['body'], 'og:description') !== '', 'og:description missing');
        p25sExpect(p25sMeta($home['body'], 'twitter:title') !== '', 'twitter:title missing');
        p25sExpect(p25sMeta($home['body'], 'twitter:description') !== '', 'twitter:description missing');
        p25sExpect(p25sMeta($home['body'], 'twitter:card') === 'summary', 'default twitter card should be summary');
        $canonical = '';
        if (preg_match('/<link rel="canonical" href="([^"]+)"/', $home['body'], $m) === 1) {
            $canonical = $m[1];
        }
        p25sExpect($canonical === $base . '/ar', 'canonical ' . $canonical);
        $schemas = p25sSchemas($home['body']);
        p25sExpect(p25sHasSchema($schemas, 'Organization'), 'Organization schema missing');
        p25sExpect(p25sHasSchema($schemas, 'WebSite', static function (array $s): bool {
            $target = $s['potentialAction']['target']['urlTemplate'] ?? '';
            return is_string($target) && str_contains($target, '/search?q=');
        }), 'WebSite SearchAction missing');
        return count($schemas) . ' JSON-LD blocks';
    });

    p25sCheck('catalog and course pages include BreadcrumbList and Course schema without fake reviews', static function () use (
        $base, $guestJar, $slugA, $titleA
    ): string {
        $catalog = p25sHttp($base, $guestJar, 'GET', '/ar/courses');
        p25sExpect($catalog['status'] === 200, 'catalog status ' . $catalog['status']);
        $schemas = p25sSchemas($catalog['body']);
        p25sExpect(p25sHasSchema($schemas, 'BreadcrumbList'), 'catalog breadcrumb missing');

        $course = p25sHttp($base, $guestJar, 'GET', '/ar/courses/' . $slugA);
        p25sExpect($course['status'] === 200, 'course status ' . $course['status']);
        p25sExpect(str_contains($course['body'], $titleA), 'course title missing');
        $schemas = p25sSchemas($course['body']);
        p25sExpect(p25sHasSchema($schemas, 'Course', static function (array $s) use ($titleA): bool {
            return ($s['name'] ?? '') === $titleA && isset($s['provider']);
        }), 'Course schema missing real course');
        p25sExpect(p25sHasSchema($schemas, 'BreadcrumbList'), 'course breadcrumb missing');
        foreach ($schemas as $schema) {
            p25sExpect(!isset($schema['aggregateRating']), 'fake aggregateRating emitted');
            p25sExpect(!isset($schema['review']), 'fake review emitted');
        }
        return count($schemas) . ' course JSON-LD blocks';
    });

    p25sCheck('private pages are noindex via meta and X-Robots-Tag header', static function () use (
        $base, $adminJar, $studentJar, $guestJar
    ): string {
        $admin = p25sHttp($base, $adminJar, 'GET', '/ar/admin/certificates');
        p25sExpect($admin['status'] === 200, 'admin page ' . $admin['status']);
        p25sExpect(str_contains(p25sMeta($admin['body'], 'robots'), 'noindex'), 'admin meta robots');
        p25sExpect(str_contains(strtolower(p25sHeader($admin, 'x-robots-tag')), 'noindex'), 'admin header robots absent');

        $student = p25sHttp($base, $studentJar, 'GET', '/ar/student/certificates');
        p25sExpect($student['status'] === 200, 'student page ' . $student['status']);
        p25sExpect(str_contains(p25sMeta($student['body'], 'robots'), 'noindex'), 'student meta robots');
        p25sExpect(str_contains(strtolower(p25sHeader($student, 'x-robots-tag')), 'noindex'), 'student header robots absent');

        $login = p25sHttp($base, $guestJar, 'GET', '/ar/login');
        p25sExpect($login['status'] === 200, 'login ' . $login['status']);
        p25sExpect(str_contains(strtolower(p25sHeader($login, 'x-robots-tag')), 'noindex'), 'login header robots absent');
        p25sExpect(str_contains($login['body'], 'rel="canonical"'), 'login canonical missing');

        $home = p25sHttp($base, $guestJar, 'GET', '/ar');
        p25sExpect(p25sHeader($home, 'x-robots-tag') === '', 'home unexpectedly carries X-Robots-Tag');
        return 'admin/student/login noindex in meta+header';
    });

    p25sCheck('admin SEO screen is permission-gated and rejects missing CSRF', static function () use (
        $base, $adminJar, $instJar, $studentJar, $guestJar
    ): string {
        $page = p25sHttp($base, $adminJar, 'GET', '/ar/admin/seo');
        p25sExpect($page['status'] === 200, 'admin seo page ' . $page['status']);
        p25sExpect(str_contains($page['body'], 'name="default_title"'), 'site title field missing');
        p25sExpect(str_contains($page['body'], 'name="course_id"'), 'course field missing');
        p25sExpect(str_contains(p25sMeta($page['body'], 'robots'), 'noindex'), 'admin seo page not noindex');
        p25sExpect(str_contains(strtolower(p25sHeader($page, 'x-robots-tag')), 'noindex'), 'admin seo page header robots');

        foreach (['instructor' => $instJar, 'student' => $studentJar] as $who => $jar) {
            $denied = p25sHttp($base, $jar, 'GET', '/ar/admin/seo');
            p25sExpect($denied['status'] === 403, $who . ' GET status ' . $denied['status']);
            $postDenied = p25sHttp($base, $jar, 'POST', '/ar/admin/seo/site', ['default_title' => 'x']);
            p25sExpect(in_array($postDenied['status'], [403, 419], true), $who . ' POST status ' . $postDenied['status']);
        }

        $noCsrf = p25sHttp($base, $adminJar, 'POST', '/ar/admin/seo/site', [
            'default_title' => 'x',
            'default_description' => 'y',
            'og_image' => '',
        ]);
        p25sExpect($noCsrf['status'] === 419, 'missing CSRF status ' . $noCsrf['status']);
        return 'admin 200, instructor/student 403, CSRF 419';
    });

    p25sCheck('invalid SEO input is rejected with a flash error and nothing saved', static function () use (
        $base, $adminJar
    ): string {
        $token = p25sToken($base, $adminJar, '/ar/admin/seo');
        $bad = p25sHttp($base, $adminJar, 'POST', '/ar/admin/seo/site', [
            '_token' => $token,
            'default_title' => str_repeat('ط', 121),
            'default_description' => '',
            'og_image' => 'javascript:alert(1)',
        ]);
        p25sExpect($bad['status'] === 302, 'bad save status ' . $bad['status']);
        $after = p25sHttp($base, $adminJar, 'GET', '/ar/admin/seo');
        p25sExpect(str_contains($after['body'], 'admin-seo-page'), 'page not rendered');
        p25sExpect(str_contains($after['body'], __('admin.seo.errors.too_long')), 'too_long flash missing');
        Settings::flush();
        p25sExpect((string) setting('seo.default_title', '') === '', 'invalid title was saved');
        p25sExpect((string) setting('seo.og_image', '') === '', 'javascript og image was saved');
        return 'invalid URL + length rejected';
    });

    p25sCheck('admin can save site defaults and they appear on public pages', static function () use (
        $base, $adminJar, $guestJar, $siteTitle, $siteDesc, $ogImage
    ): string {
        $token = p25sToken($base, $adminJar, '/ar/admin/seo');
        $save = p25sHttp($base, $adminJar, 'POST', '/ar/admin/seo/site', [
            '_token' => $token,
            'default_title' => $siteTitle,
            'default_description' => $siteDesc,
            'og_image' => $ogImage,
        ]);
        p25sExpect($save['status'] === 302, 'site save status ' . $save['status']);
        $page = p25sHttp($base, $adminJar, 'GET', '/ar/admin/seo');
        p25sExpect(str_contains($page['body'], __('admin.seo.flash.saved')), 'saved flash missing');

        $home = p25sHttp($base, $guestJar, 'GET', '/ar');
        p25sExpect(str_contains($home['body'], '<title>' . $siteTitle . '</title>'), 'custom title not on home');
        p25sExpect(p25sMeta($home['body'], 'description') === $siteDesc, 'custom description not on home');
        p25sExpect(p25sMeta($home['body'], 'og:title') === $siteTitle, 'og:title not updated');
        p25sExpect(p25sMeta($home['body'], 'og:image') === $ogImage, 'og:image not updated');
        p25sExpect(p25sMeta($home['body'], 'twitter:image') === $ogImage, 'twitter:image not updated');
        p25sExpect(p25sMeta($home['body'], 'twitter:card') === 'summary_large_image', 'twitter card not upgraded');
        return 'site defaults applied';
    });

    p25sCheck('per-course SEO override and noindex apply only to that course', static function () use (
        $base, $adminJar, $guestJar, $courseA, $slugA, $slugB, $titleB, $suffix
    ): string {
        $overrideTitle = 'عنوان مخصص للكورس ' . $suffix;
        $overrideDesc = 'وصف مخصص للكورس ' . $suffix;
        $token = p25sToken($base, $adminJar, '/ar/admin/seo?course_id=' . $courseA);
        $save = p25sHttp($base, $adminJar, 'POST', '/ar/admin/seo/course', [
            '_token' => $token,
            'course_id' => (string) $courseA,
            'title' => $overrideTitle,
            'description' => $overrideDesc,
            'noindex' => '1',
        ]);
        p25sExpect($save['status'] === 302, 'course save status ' . $save['status']);
        $expectLocation = '/ar/admin/seo?course_id=' . $courseA;
        p25sExpect(str_contains(p25sHeader($save, 'location'), (string) $courseA), 'redirect lost course id');

        $page = p25sHttp($base, $adminJar, 'GET', '/ar/admin/seo?course_id=' . $courseA);
        p25sExpect(str_contains($page['body'], __('admin.seo.flash.course_saved')), 'course saved flash missing');
        p25sExpect(str_contains($page['body'], $overrideTitle), 'override title not shown in admin');
        p25sExpect(preg_match('/name="noindex" value="1"[^>]*checked/', $page['body']) === 1, 'noindex checkbox not checked');

        $coursePage = p25sHttp($base, $guestJar, 'GET', '/ar/courses/' . $slugA);
        p25sExpect($coursePage['status'] === 200, 'course page ' . $coursePage['status']);
        p25sExpect(str_contains($coursePage['body'], $overrideTitle), 'override title missing on public page');
        p25sExpect(p25sMeta($coursePage['body'], 'description') === $overrideDesc, 'override description missing');
        p25sExpect(p25sMeta($coursePage['body'], 'robots') === 'noindex,nofollow', 'override robots meta ' . p25sMeta($coursePage['body'], 'robots'));
        p25sExpect(str_contains(strtolower(p25sHeader($coursePage, 'x-robots-tag')), 'noindex'), 'override header robots missing');
        p25sExpect(p25sMeta($coursePage['body'], 'og:title') === $overrideTitle . ' — ' . \App\Services\Seo::brand(), 'og:title not using override');

        $other = p25sHttp($base, $guestJar, 'GET', '/ar/courses/' . $slugB);
        p25sExpect($other['status'] === 200, 'other course status ' . $other['status']);
        p25sExpect(str_contains($other['body'], $titleB), 'other course title missing');
        p25sExpect(!str_contains($other['body'], $overrideTitle), 'override leaked into another course');
        p25sExpect(p25sMeta($other['body'], 'robots') === 'index,follow', 'other course not indexable');
        p25sExpect(p25sHeader($other, 'x-robots-tag') === '', 'other course got X-Robots-Tag');
        return 'override isolated to one course';
    });

    p25sCheck('clearing course override restores indexable real metadata', static function () use (
        $base, $adminJar, $guestJar, $courseA, $slugA, $titleA
    ): string {
        $token = p25sToken($base, $adminJar, '/ar/admin/seo?course_id=' . $courseA);
        $save = p25sHttp($base, $adminJar, 'POST', '/ar/admin/seo/course', [
            '_token' => $token,
            'course_id' => (string) $courseA,
            'title' => '',
            'description' => '',
            'noindex' => '0',
        ]);
        p25sExpect($save['status'] === 302, 'clear status ' . $save['status']);
        $coursePage = p25sHttp($base, $guestJar, 'GET', '/ar/courses/' . $slugA);
        p25sExpect(str_contains($coursePage['body'], $titleA), 'real title not restored');
        p25sExpect(p25sMeta($coursePage['body'], 'robots') === 'index,follow', 'robots not restored');
        p25sExpect(p25sHeader($coursePage, 'x-robots-tag') === '', 'header robots still present');
        return 'restored index,follow';
    });
} finally {
    foreach ($jars as $jar) {
        @unlink($jar);
    }
    try {
        DB::execute("DELETE FROM nv_settings WHERE setting_key LIKE 'seo.%'");
        Settings::flush();
        if ($userIds !== []) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $ph . ')', $userIds);
            DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $ph . ')', $userIds);
        }
        if ($courseIds !== []) {
            $ph = implode(',', array_fill(0, count($courseIds), '?'));
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $ph . ')', $courseIds);
        }
        if ($userIds !== []) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $ph . ') OR target_type = "user" AND target_id IN (' . $ph . ')', array_merge($userIds, $userIds));
            DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $ph . ')', $userIds);
            DB::execute('DELETE FROM nv_users WHERE id IN (' . $ph . ')', $userIds);
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, 'cleanup failed: ' . $exception->getMessage() . "\n");
    }
}

$passed = 0;
foreach ($results as $row) {
    echo ($row['ok'] ? 'PASS' : 'FAIL') . '  ' . $row['name'] . ($row['detail'] !== '' ? '  [' . $row['detail'] . ']' : '') . "\n";
    if ($row['ok']) {
        $passed++;
    }
}
echo "\n" . $passed . '/' . count($results) . " seo checks passed\n";
exit($passed === count($results) ? 0 : 1);
