<?php

declare(strict_types=1);

/**
 * Phase 5 — HTTP tests for the educational homepage, catalogue filters,
 * view counting, course detail metadata and the category admin screens.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase5.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase5.http.* e-mail prefix and p5http- slug prefix and are removed
 * afterwards, including audit rows.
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

/** @var array<int, array{name: string, ok: bool, skip: bool, detail: string}> $results */
$results = [];
/** @var array<int, string> $jars */
$jars = [];

$suffix    = bin2hex(random_bytes(6));
$token     = 'p5h' . $suffix;
$slugBase  = 'p5http-' . $suffix . '-';
$emailBase = 'phase5.http.' . $suffix . '.';
$password  = 'Phase5Http12345';

function p5hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'skip' => false, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'skip' => false, 'detail' => $exception->getMessage()];
    }
}

function p5hExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed>|null $data
 * @param array<int, string> $headers
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function p5hHttp(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    array $headers = ['Accept: application/json']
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

function p5hHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function p5hJson(array $response, string $label): array
{
    $type = p5hHeader($response, 'content-type');
    p5hExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    p5hExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function p5hExpectPrivate(array $response, string $label): void
{
    $cache = strtolower(p5hHeader($response, 'cache-control'));
    p5hExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' is cacheable: ' . $cache);

    $robots = strtolower(p5hHeader($response, 'x-robots-tag'));
    p5hExpect(str_contains($robots, 'noindex') && str_contains($robots, 'nofollow'), $label . ' robots header: ' . $robots);
}

function p5hNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version', 'nv_courses'] as $needle) {
        p5hExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function p5hTokenFromPage(string $body): string
{
    if (preg_match('/id="admin-categories-csrf"\s+name="_token"\s+value="([a-f0-9]{64})"/', $body, $match) !== 1
        && preg_match('/id="admin-courses-csrf"\s+name="_token"\s+value="([a-f0-9]{64})"/', $body, $match) !== 1
        && preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) !== 1
    ) {
        throw new RuntimeException('CSRF token not found on the admin page');
    }

    return $match[1];
}

function p5hLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);

    $form = p5hHttp($base, $jar, 'GET', '/en/login', null, ['Accept: text/html']);
    p5hExpect($form['status'] === 200, 'login page ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = p5hHttp($base, $jar, 'POST', '/en/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $password,
    ], ['Accept: text/html']);

    p5hExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p5hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase5-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p5hRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p5hExpect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function p5hCreateUser(int $roleId, string $first, string $last, string $email, string $password): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash($password, PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

function p5hAudit(int $id, string $type): array
{
    return DB::fetchAll(
        'SELECT * FROM nv_activity_log WHERE target_type = ? AND target_id = ? ORDER BY id ASC',
        [$type, $id]
    );
}

function p5hAddLesson(int $courseId, int $seconds): void
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order) VALUES (?, ?, ?, ?)',
        [$courseId, 'قسم', 'Section', 0]
    );
    $sectionId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, title_en, content_type, duration_seconds, is_visible)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$courseId, $sectionId, 'درس', 'Lesson', 'text', $seconds, 1]
    );
}

function p5hPublishedCount(): int
{
    return (int) DB::scalar("SELECT COUNT(*) FROM nv_courses WHERE status = 'published'");
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function p5hCourseForm(string $slug, array $overrides = []): array
{
    return array_merge([
        'title_ar'       => 'كورس ' . $slug,
        'title_en'       => 'Course ' . $slug,
        'slug'           => $slug,
        'summary_ar'     => 'ملخص',
        'summary_en'     => 'Summary',
        'description_ar' => 'وصف',
        'description_en' => 'Description',
        'level'          => 'beginner',
        'duration'       => '3 hours',
        'price'          => '150',
        'discount_price' => '',
        'is_free'        => '',
        'is_featured'    => '',
        'status'         => 'published',
        'sort_order'     => '0',
        'category_ids'   => [],
    ], $overrides);
}

// --------------------------------------------------------------- homepage empty

$guestJar = p5hJar('guest');

p5hCheck('an empty catalogue still renders the homepage with a browse call to action', function () use ($base, $guestJar) {
    $response = p5hHttp($base, $guestJar, 'GET', '/ar', null, ['Accept: text/html']);
    p5hExpect($response['status'] === 200, 'home status ' . $response['status']);
    p5hExpect(str_contains($response['body'], 'home-hero'), 'hero missing');

    if (p5hPublishedCount() > 0) {
        return 'already has published rows';
    }

    p5hExpect(str_contains($response['body'], 'home-empty'), 'empty state missing');
    p5hExpect(str_contains($response['body'], 'dir="rtl"'), 'rtl missing');

    return 'ok';
});

// ------------------------------------------------------------------ fixtures

$adminRoleId      = p5hRoleId('admin');
$studentRoleId    = p5hRoleId('student');
$instructorRoleId = p5hRoleId('instructor');

$adminId      = p5hCreateUser($adminRoleId, 'Phase5', 'Admin', $emailBase . 'admin@novavix.test', $password);
$studentId    = p5hCreateUser($studentRoleId, 'Phase5', 'Student', $emailBase . 'student@novavix.test', $password);
$instructorId = p5hCreateUser($instructorRoleId, 'Sara', 'Hassan', $emailBase . 'instructor@novavix.test', $password);

$adminJar = $studentJar = $instructorJar = $secondGuestJar = '';
$adminToken = '';
$categoryId = 0;
$courseIds = [];

try {
    $adminJar      = p5hJar('admin');
    $studentJar    = p5hJar('student');
    $instructorJar = p5hJar('instructor');
    $secondGuestJar = p5hJar('guest2');

    p5hLogin($base, $adminJar, $emailBase . 'admin@novavix.test', $password);
    p5hLogin($base, $studentJar, $emailBase . 'student@novavix.test', $password);
    p5hLogin($base, $instructorJar, $emailBase . 'instructor@novavix.test', $password);

    // ------------------------------------------------- category admin access

    p5hCheck('a guest cannot open or query the category screen', function () use ($base, $guestJar) {
        $page = p5hHttp($base, $guestJar, 'GET', '/en/admin/course-categories', null, ['Accept: text/html']);
        p5hExpect($page['status'] === 302, 'guest page status ' . $page['status']);
        p5hExpect(stripos(p5hHeader($page, 'location'), 'login') !== false, 'guest should be sent to login');

        $data = p5hHttp($base, $guestJar, 'GET', '/en/admin/course-categories/data');
        p5hExpect($data['status'] === 401, 'guest data status ' . $data['status']);
        $json = p5hJson($data, 'guest category data');
        p5hExpect(($json['error']['code'] ?? null) === 'unauthenticated', 'guest data error code');

        return 'ok';
    });

    p5hCheck('a student and an instructor are denied the category screen', function () use ($base, $studentJar, $instructorJar) {
        foreach ([$studentJar, $instructorJar] as $jar) {
            $page = p5hHttp($base, $jar, 'GET', '/en/admin/course-categories', null, ['Accept: text/html']);
            p5hExpect($page['status'] === 403, 'denied page status ' . $page['status']);

            $data = p5hHttp($base, $jar, 'GET', '/en/admin/course-categories/data');
            p5hExpect($data['status'] === 403, 'denied data status ' . $data['status']);
        }

        return 'ok';
    });

    p5hCheck('the admin category page renders the table, dialog, nav link and token', function () use ($base, $adminJar, &$adminToken) {
        $response = p5hHttp($base, $adminJar, 'GET', '/en/admin/course-categories', null, ['Accept: text/html']);
        p5hExpect($response['status'] === 200, 'category page status ' . $response['status']);
        p5hExpect(str_contains($response['body'], 'id="admin-category-dialog"'), 'dialog missing');
        p5hExpect(str_contains($response['body'], 'id="admin-category-create-open"'), 'create button missing');
        p5hExpect(str_contains($response['body'], 'data-can-manage="1"'), 'manage flag missing');
        p5hExpect(str_contains($response['body'], 'data-endpoint="' . $base . '/en/admin/course-categories/data"'), 'data endpoint mismatch');
        p5hExpect(str_contains($response['body'], 'href="' . $base . '/en/admin/course-categories"'), 'subnav link missing');
        p5hExpectPrivate($response, 'category page');

        $adminToken = p5hTokenFromPage($response['body']);
        p5hExpect(strlen($adminToken) === 64, 'token length');

        return 'ok';
    });

    p5hCheck('the category list endpoint returns items with private headers', function () use ($base, $adminJar) {
        $response = p5hHttp($base, $adminJar, 'GET', '/en/admin/course-categories/data');
        p5hExpect($response['status'] === 200, 'category data status ' . $response['status']);
        p5hExpectPrivate($response, 'category data');

        $json = p5hJson($response, 'category data');
        p5hExpect(is_array($json['data']['items'] ?? null), 'items array');

        return count($json['data']['items']) . ' items';
    });

    // --------------------------------------------------------- category writes

    p5hCheck('a category write without a CSRF token is rejected', function () use ($base, $adminJar, $slugBase) {
        $response = p5hHttp($base, $adminJar, 'POST', '/en/admin/course-categories', [
            'title_ar' => 'مرفوض',
            'slug'     => $slugBase . 'notoken',
        ]);
        p5hExpect($response['status'] === 419, 'no-token status ' . $response['status']);
        $json = p5hJson($response, 'no-token category');
        p5hExpect(($json['error']['code'] ?? null) === 'csrf', 'csrf error code');
        p5hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_categories WHERE slug = ?', [$slugBase . 'notoken']) === 0, 'no-token row stored');

        return 'ok';
    });

    p5hCheck('category validation returns field errors for a missing title and bad slug', function () use ($base, $adminJar, $adminToken, $slugBase) {
        $missing = p5hHttp($base, $adminJar, 'POST', '/en/admin/course-categories', [
            '_token' => $adminToken,
            'slug'   => $slugBase . 'missing',
            'icon'   => 'code',
        ]);
        p5hExpect($missing['status'] === 422, 'missing title status ' . $missing['status']);
        $json = p5hJson($missing, 'missing title');
        p5hExpect(($json['error']['code'] ?? null) === 'validation', 'missing title error code');
        p5hExpect(isset($json['error']['fields']['title_ar']) && is_string($json['error']['fields']['title_ar']), 'title_ar field error');

        $bad = p5hHttp($base, $adminJar, 'POST', '/en/admin/course-categories', [
            '_token'   => $adminToken,
            'title_ar' => 'تصنيف',
            'slug'     => 'Not A Slug',
            'icon'     => 'code',
        ]);
        p5hExpect($bad['status'] === 422, 'bad slug status ' . $bad['status']);
        $jsonBad = p5hJson($bad, 'bad slug');
        p5hExpect(isset($jsonBad['error']['fields']['slug']) && is_string($jsonBad['error']['fields']['slug']), 'slug format field error');

        return 'ok';
    });

    p5hCheck('an admin creates a category, which is stored and audited', function () use ($base, $adminJar, $adminToken, $slugBase, $token, &$categoryId) {
        $response = p5hHttp($base, $adminJar, 'POST', '/en/admin/course-categories', [
            '_token'         => $adminToken,
            'title_ar'       => 'تصنيف ' . $token,
            'title_en'       => 'Category ' . $token,
            'slug'           => $slugBase . 'main',
            'description_ar' => 'وصف',
            'description_en' => 'Description',
            'icon'           => 'chart',
            'sort_order'     => '15',
            'is_active'      => '1',
        ]);
        p5hExpect($response['status'] === 201, 'create status ' . $response['status']);
        $json = p5hJson($response, 'create category');
        p5hExpect(($json['ok'] ?? null) === true, 'create ok');

        $categoryId = (int) ($json['data']['id'] ?? 0);
        p5hExpect($categoryId > 0, 'created id missing');

        $row = DB::fetch('SELECT * FROM nv_course_categories WHERE id = ?', [$categoryId]);
        p5hExpect($row !== null, 'category row missing');
        p5hExpect($row['slug'] === $slugBase . 'main' && (int) $row['is_active'] === 1, 'row values');

        $audit = p5hAudit($categoryId, 'course_category');
        p5hExpect(count($audit) === 1, 'category audit rows ' . count($audit));
        $meta = json_decode((string) $audit[0]['metadata'], true);
        p5hExpect(in_array('title_ar', $meta['fields'] ?? [], true), 'audit fields');

        return 'id ' . $categoryId;
    });

    p5hCheck('a duplicate category slug is rejected with a field error', function () use ($base, $adminJar, $adminToken, $slugBase) {
        $response = p5hHttp($base, $adminJar, 'POST', '/en/admin/course-categories', [
            '_token'   => $adminToken,
            'title_ar' => 'مكرر',
            'slug'     => $slugBase . 'main',
            'icon'     => 'code',
        ]);
        p5hExpect($response['status'] === 422, 'duplicate status ' . $response['status']);
        $json = p5hJson($response, 'duplicate category');
        p5hExpect(($json['error']['code'] ?? null) === 'validation', 'duplicate error code');
        p5hExpect(isset($json['error']['fields']['slug']) && is_string($json['error']['fields']['slug']), 'duplicate slug field error');

        return 'ok';
    });

    p5hCheck('updating a category reports changes only when values differ', function () use ($base, $adminJar, $adminToken, $slugBase, $token, &$categoryId) {
        $payload = [
            '_token'         => $adminToken,
            'title_ar'       => 'تصنيف ' . $token,
            'title_en'       => 'Category ' . $token,
            'slug'           => $slugBase . 'main',
            'description_ar' => 'وصف',
            'description_en' => 'Description',
            'icon'           => 'chart',
            'sort_order'     => '15',
            'is_active'      => '1',
        ];

        $noop = p5hHttp($base, $adminJar, 'POST', '/en/admin/course-categories/' . $categoryId, $payload);
        p5hExpect($noop['status'] === 200, 'noop status ' . $noop['status']);
        $jsonNoop = p5hJson($noop, 'noop category');
        p5hExpect(($jsonNoop['data']['changed'] ?? null) === false, 'noop must report changed false');
        p5hExpect(count(p5hAudit($categoryId, 'course_category')) === 1, 'noop wrote an audit row');

        $payload['title_en'] = 'Renamed ' . $token;
        $changed = p5hHttp($base, $adminJar, 'POST', '/en/admin/course-categories/' . $categoryId, $payload);
        p5hExpect($changed['status'] === 200, 'update status ' . $changed['status']);
        $jsonChanged = p5hJson($changed, 'update category');
        p5hExpect(($jsonChanged['data']['changed'] ?? null) === true, 'update must report changed true');
        p5hExpect((string) DB::scalar('SELECT title_en FROM nv_course_categories WHERE id = ?', [$categoryId]) === 'Renamed ' . $token, 'title not updated');
        p5hExpect(count(p5hAudit($categoryId, 'course_category')) === 2, 'update audit row missing');

        return 'ok';
    });

    // ------------------------------------------------------------ course form

    p5hCheck('the course form exposes the featured flag and the category multi-select', function () use ($base, $adminJar, $categoryId, $slugBase) {
        $response = p5hHttp($base, $adminJar, 'GET', '/en/admin/courses', null, ['Accept: text/html']);
        p5hExpect($response['status'] === 200, 'course page status ' . $response['status']);
        p5hExpect(str_contains($response['body'], 'name="is_featured"'), 'featured field missing');
        p5hExpect(str_contains($response['body'], 'name="category_ids[]"'), 'category multi-select missing');
        p5hExpect(str_contains($response['body'], 'value="' . $categoryId . '"'), 'created category option missing');

        return 'ok';
    });

    $createCourse = static function (string $slug, array $overrides) use ($base, $adminJar, &$adminToken) {
        $payload = p5hCourseForm($slug, $overrides);
        $response = p5hHttp($base, $adminJar, 'POST', '/en/admin/courses', $payload + ['_token' => $adminToken]);
        p5hExpect($response['status'] === 201, 'course create ' . $slug . ' status ' . $response['status']);
        $json = p5hJson($response, 'create course');
        p5hExpect(($json['ok'] ?? null) === true, 'course create not ok');

        return (int) ($json['data']['id'] ?? 0);
    };

    p5hCheck('an admin creates a featured free course in the new category', function () use ($createCourse, $categoryId, $slugBase, $token, &$courseIds) {
        $id = $createCourse($slugBase . 'alpha', [
            'title_ar'     => 'ألفا ' . $token,
            'title_en'     => 'Alpha ' . $token,
            'summary_ar'   => 'ملخص ألفا',
            'summary_en'   => 'Alpha summary',
            'is_free'      => '1',
            'is_featured'  => '1',
            'sort_order'   => '1',
            'category_ids' => [$categoryId],
        ]);
        p5hExpect($id > 0, 'alpha id');
        $courseIds[] = $id;
        DB::execute('UPDATE nv_courses SET views_count = 10 WHERE id = ?', [$id]);
        p5hAddLesson($id, 3600);

        $row = DB::fetch('SELECT is_featured FROM nv_courses WHERE id = ?', [$id]);
        p5hExpect((int) $row['is_featured'] === 1, 'featured flag not stored');
        p5hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_category WHERE course_id = ? AND category_id = ?', [$id, $categoryId]) === 1, 'category link missing');

        return 'id ' . $id;
    });

    p5hCheck('an admin creates a paid medium course without categories', function () use ($createCourse, $slugBase, $token, &$courseIds) {
        $id = $createCourse($slugBase . 'beta', [
            'title_ar'     => 'بيتا ' . $token,
            'title_en'     => 'Beta ' . $token,
            'level'        => 'intermediate',
            'price'        => '400',
            'sort_order'   => '20',
        ]);
        $courseIds[] = $id;
        DB::execute('UPDATE nv_courses SET views_count = 3 WHERE id = ?', [$id]);
        p5hAddLesson($id, 8000);

        return 'id ' . $id;
    });

    $draftId = 0;
    p5hCheck('a draft fixture stays invisible to the public pages', function () use ($createCourse, $slugBase, $token, &$draftId) {
        $draftId = $createCourse($slugBase . 'draft', [
            'title_ar'    => 'مسودة ' . $token,
            'title_en'    => 'Draft ' . $token,
            'is_featured' => '1',
            'is_free'     => '1',
            'status'      => 'draft',
        ]);

        return 'id ' . $draftId;
    });

    // ------------------------------------------------------------- homepage

    p5hCheck('the homepage shows stats, categories and every rail without drafts', function () use ($base, $guestJar, $token, $slugBase, $draftId) {
        $response = p5hHttp($base, $guestJar, 'GET', '/en', null, ['Accept: text/html']);
        p5hExpect($response['status'] === 200, 'home status ' . $response['status']);
        p5hNoLeak($response['body'], 'home');

        foreach (['home-hero', 'home-search', 'home-stats', 'home-category-grid', 'home-rail-featured', 'home-rail-newest', 'home-rail-views', 'home-rail-free'] as $marker) {
            p5hExpect(str_contains($response['body'], $marker), 'missing ' . $marker);
        }

        p5hExpect(str_contains($response['body'], 'Programming &amp; Web Development'), 'seeded English category missing');
        p5hExpect(str_contains($response['body'], 'Alpha ' . $token), 'featured alpha missing');
        p5hExpect(str_contains($response['body'], 'Beta ' . $token), 'beta missing');
        p5hExpect(!str_contains($response['body'], 'Draft ' . $token), 'draft title leaked');
        p5hExpect(str_contains($response['body'], '?category=' . $slugBase . 'main'), 'category filter link missing');

        $published = p5hPublishedCount();
        p5hExpect(str_contains($response['body'], '<strong class="home-stat-value">' . number_format($published) . '</strong>'), 'course stat value');

        return $published . ' published';
    });

    p5hCheck('the homepage localizes categories and directions in Arabic', function () use ($base, $guestJar) {
        $response = p5hHttp($base, $guestJar, 'GET', '/ar', null, ['Accept: text/html']);
        p5hExpect($response['status'] === 200, 'ar home status ' . $response['status']);
        p5hExpect(str_contains($response['body'], 'dir="rtl"'), 'rtl missing');
        p5hExpect(str_contains($response['body'], 'id="home-q"'), 'search input missing');

        return 'ok';
    });

    // -------------------------------------------------------------- catalogue

    p5hCheck('the catalogue search returns only published matches', function () use ($base, $guestJar, $token) {
        $response = p5hHttp($base, $guestJar, 'GET', '/en/courses?q=' . urlencode($token), null, ['Accept: text/html']);
        p5hExpect($response['status'] === 200, 'catalogue status ' . $response['status']);
        p5hExpect(str_contains($response['body'], 'Alpha ' . $token), 'alpha missing');
        p5hExpect(str_contains($response['body'], 'Beta ' . $token), 'beta missing');
        p5hExpect(!str_contains($response['body'], 'Draft ' . $token), 'draft leaked');
        p5hExpect(str_contains($response['body'], 'value="' . $token . '"'), 'search value not preserved');

        return 'ok';
    });

    p5hCheck('category, price and duration filters narrow the HTML page', function () use ($base, $guestJar, $token, $slugBase) {
        $alpha = 'Alpha ' . $token;
        $beta  = 'Beta ' . $token;

        $category = p5hHttp($base, $guestJar, 'GET', '/en/courses?category=' . urlencode($slugBase . 'main'), null, ['Accept: text/html']);
        p5hExpect(str_contains($category['body'], $alpha), 'category page misses alpha');
        p5hExpect(!str_contains($category['body'], $beta), 'category page leaks beta');
        p5hExpect(str_contains($category['body'], 'value="' . $slugBase . 'main" selected'), 'category select not preserved');

        $free = p5hHttp($base, $guestJar, 'GET', '/en/courses?price=free', null, ['Accept: text/html']);
        p5hExpect(str_contains($free['body'], $alpha), 'free page misses alpha');
        p5hExpect(!str_contains($free['body'], $beta), 'free page leaks beta');

        $medium = p5hHttp($base, $guestJar, 'GET', '/en/courses?duration=medium', null, ['Accept: text/html']);
        p5hExpect(str_contains($medium['body'], $beta), 'medium page misses beta');
        p5hExpect(!str_contains($medium['body'], $alpha), 'medium page leaks alpha');

        return 'ok';
    });

    p5hCheck('sorting by views orders the visible cards by their counter', function () use ($base, $guestJar, $token) {
        $response = p5hHttp($base, $guestJar, 'GET', '/en/courses?sort=views&q=' . urlencode($token), null, ['Accept: text/html']);
        $alpha = strpos($response['body'], 'Alpha ' . $token);
        $beta  = strpos($response['body'], 'Beta ' . $token);

        p5hExpect($alpha !== false && $beta !== false, 'cards missing');
        p5hExpect($alpha < $beta, 'alpha (10 views) must precede beta (3 views)');
        p5hExpect(str_contains($response['body'], 'value="views" selected'), 'sort select not preserved');

        return 'ok';
    });

    p5hCheck('the catalogue JSON mirrors the filters with private headers', function () use ($base, $guestJar, $token) {
        $response = p5hHttp($base, $guestJar, 'GET', '/en/courses/data?q=' . urlencode($token));
        p5hExpect($response['status'] === 200, 'json status ' . $response['status']);
        p5hExpectPrivate($response, 'catalogue json');
        p5hNoLeak($response['body'], 'catalogue json');

        $json = p5hJson($response, 'catalogue json');
        p5hExpect(($json['ok'] ?? null) === true, 'json ok');
        p5hExpect(count($json['data']['items'] ?? []) === 2, 'json item count ' . count($json['data']['items'] ?? []));
        p5hExpect(str_contains((string) ($json['data']['html'] ?? ''), 'Alpha ' . $token), 'json html missing alpha');

        $invalid = p5hHttp($base, $guestJar, 'GET', '/en/courses/data?category=Not_A_Slug');
        $jsonInvalid = p5hJson($invalid, 'invalid category json');
        p5hExpect(($jsonInvalid['data']['items'] ?? null) === [] && (int) ($jsonInvalid['data']['pagination']['total'] ?? -1) === 0, 'invalid category must be empty');

        return 'ok';
    });

    // ---------------------------------------------------------------- detail

    p5hCheck('course details expose lessons, total time, views, featured badge and chips', function () use ($base, $guestJar, $slugBase, $token) {
        $response = p5hHttp($base, $guestJar, 'GET', '/en/courses/' . $slugBase . 'alpha', null, ['Accept: text/html']);
        p5hExpect($response['status'] === 200, 'detail status ' . $response['status']);
        p5hExpect(str_contains($response['body'], 'course-featured-badge'), 'featured badge missing');
        p5hExpect(str_contains($response['body'], 'course-chip'), 'category chip missing');
        p5hExpect(str_contains($response['body'], '?category=' . $slugBase . 'main'), 'chip link missing');
        p5hExpect(str_contains($response['body'], '1:00:00'), 'total time missing');

        return 'ok';
    });

    p5hCheck('a view is counted once per session and again from a new session', function () use ($base, $guestJar, $secondGuestJar, $slugBase, $courseIds) {
        $id = $courseIds[1];

        $first = p5hHttp($base, $guestJar, 'GET', '/en/courses/' . $slugBase . 'beta', null, ['Accept: text/html']);
        p5hExpect($first['status'] === 200, 'first visit status');
        $afterFirst = (int) DB::scalar('SELECT views_count FROM nv_courses WHERE id = ?', [$id]);
        p5hExpect($afterFirst === 4, 'expected 4 after first visit, got ' . $afterFirst);

        $second = p5hHttp($base, $guestJar, 'GET', '/en/courses/' . $slugBase . 'beta', null, ['Accept: text/html']);
        p5hExpect((int) DB::scalar('SELECT views_count FROM nv_courses WHERE id = ?', [$id]) === 4, 'same session inflated the counter');
        p5hExpect(str_contains($second['body'], '<strong>4</strong>'), 'rendered counter missing');

        p5hHttp($base, $secondGuestJar, 'GET', '/en/courses/' . $slugBase . 'beta', null, ['Accept: text/html']);
        p5hExpect((int) DB::scalar('SELECT views_count FROM nv_courses WHERE id = ?', [$id]) === 5, 'new session was not counted');

        return 'ok';
    });

    // ------------------------------------------------------- delete category

    p5hCheck('deleting the category removes its course links and audit trail entry', function () use ($base, $adminJar, $adminToken, $categoryId, $courseIds) {
        $response = p5hHttp($base, $adminJar, 'POST', '/en/admin/course-categories/' . $categoryId . '/delete', [
            '_token' => $adminToken,
        ]);
        p5hExpect($response['status'] === 200, 'delete status ' . $response['status']);
        $json = p5hJson($response, 'delete category');
        p5hExpect(($json['ok'] ?? null) === true, 'delete not ok');

        p5hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_categories WHERE id = ?', [$categoryId]) === 0, 'category survived');
        p5hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_category WHERE category_id = ?', [$categoryId]) === 0, 'pivot survived');
        p5hExpect(count(p5hAudit($categoryId, 'course_category')) === 3, 'delete audit row missing');

        $categoryId = 0;

        return 'ok';
    });
} finally {
    if ($courseIds !== []) {
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'course' AND target_id IN (" . $placeholders . ')',
            $courseIds
        );
    }

    $categoryIds = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll("SELECT id FROM nv_course_categories WHERE slug LIKE 'p5http-%'")
    );

    if ($categoryId > 0) {
        $categoryIds[] = $categoryId;
    }

    if ($categoryIds !== []) {
        $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'course_category' AND target_id IN (" . $placeholders . ')',
            $categoryIds
        );
    }

    DB::execute("DELETE FROM nv_courses WHERE slug LIKE 'p5http-%'");
    DB::execute("DELETE FROM nv_course_categories WHERE slug LIKE 'p5http-%'");
    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase5.http.%@novavix.test'");

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

// -------------------------------------------------------------------- report

$passed = 0;
$failed = 0;
$skipped = 0;

echo PHP_EOL . 'Novavix Academy — Phase 5 HTTP test suite' . PHP_EOL;
echo str_repeat('-', 68) . PHP_EOL;

foreach ($results as $result) {
    if ($result['skip']) {
        $skipped++;
        echo '[SKIP] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
        continue;
    }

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

echo str_repeat('-', 68) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d skipped, %d total', $passed, $failed, $skipped, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
