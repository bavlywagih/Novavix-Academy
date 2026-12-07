<?php

declare(strict_types=1);

/**
 * Phase 6 — HTTP tests for the public learning-path catalogue/details, the
 * admin path screens and the course-linking endpoints.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase6.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase6.http.* e-mail prefix, p6http- slug prefix and are removed afterwards,
 * including audit rows.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Locale;
use App\Services\AdminCourseCategories;
use App\Services\AdminCourses;

$base = rtrim((string) Config::get('app.url', ''), '/');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];
/** @var array<int, string> $jars */
$jars = [];

$suffix    = bin2hex(random_bytes(6));
$token     = 'p6h' . $suffix;
$slugBase  = 'p6http-' . $suffix . '-';
$emailBase = 'phase6.http.' . $suffix . '.';
$password  = 'Phase6Http12345';

function p6hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p6hExpect(bool $condition, string $message): void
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
function p6hHttp(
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

function p6hHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function p6hJson(array $response, string $label): array
{
    $type = p6hHeader($response, 'content-type');
    p6hExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    p6hExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function p6hExpectPrivate(array $response, string $label): void
{
    $cache = strtolower(p6hHeader($response, 'cache-control'));
    p6hExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' is cacheable: ' . $cache);

    $robots = strtolower(p6hHeader($response, 'x-robots-tag'));
    p6hExpect(str_contains($robots, 'noindex') && str_contains($robots, 'nofollow'), $label . ' robots header: ' . $robots);
}

function p6hNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version', 'nv_learning_path'] as $needle) {
        p6hExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function p6hToken(string $body): string
{
    if (preg_match('/id="admin-paths-csrf"\s+name="_token"\s+value="([a-f0-9]{64})"/', $body, $match) !== 1) {
        throw new RuntimeException('admin paths CSRF token not found');
    }

    return $match[1];
}

function p6hLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);

    $form = p6hHttp($base, $jar, 'GET', '/en/login', null, ['Accept: text/html']);
    p6hExpect($form['status'] === 200, 'login page ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = p6hHttp($base, $jar, 'POST', '/en/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $password,
    ], ['Accept: text/html']);

    p6hExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p6hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase6-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p6hRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p6hExpect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function p6hCreateUser(int $roleId, string $first, string $last, string $email, string $password): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash($password, PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

function p6hSession(int $userId): void
{
    $row = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$userId]);
    p6hExpect($row !== null, 'fixture actor missing');

    $_SESSION['auth_user_id']         = (int) $row['id'];
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

function p6hAddLesson(int $courseId, int $seconds): void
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

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function p6hCourseForm(string $slug, array $overrides = []): array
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
        'price'          => '0',
        'discount_price' => '',
        'is_free'        => '1',
        'is_featured'    => '',
        'status'         => 'draft',
        'sort_order'     => '0',
        'category_ids'   => [],
    ], $overrides);
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function p6hPathForm(string $slug, array $overrides = []): array
{
    return array_merge([
        'title_ar'           => 'مسار ' . $slug,
        'title_en'           => 'Path ' . $slug,
        'slug'               => $slug,
        'summary_ar'         => 'ملخص المسار',
        'summary_en'         => 'Path summary',
        'description_ar'     => 'وصف المسار',
        'description_en'     => 'Path description',
        'level'              => 'beginner',
        'estimated_duration' => '',
        'category_id'        => '',
        'sort_order'         => '0',
        'status'             => 'draft',
        'image_path'         => '',
        'remove_image'       => '0',
    ], $overrides);
}

function p6hAudit(int $id, string $type): array
{
    return DB::fetchAll(
        'SELECT * FROM nv_activity_log WHERE target_type = ? AND target_id = ? ORDER BY id ASC',
        [$type, $id]
    );
}

// ----------------------------------------------------------------- fixtures

$adminRoleId      = p6hRoleId('admin');
$studentRoleId    = p6hRoleId('student');
$instructorRoleId = p6hRoleId('instructor');

$adminId      = p6hCreateUser($adminRoleId, 'Phase6', 'Admin', $emailBase . 'admin@novavix.test', $password);
$studentId    = p6hCreateUser($studentRoleId, 'Phase6', 'Student', $emailBase . 'student@novavix.test', $password);
$instructorId = p6hCreateUser($instructorRoleId, 'Sara', 'Hassan', $emailBase . 'instructor@novavix.test', $password);

$catOn = $catOff = 0;
$c1 = $c2 = $c3 = $c4 = 0;

p6hSession($adminId);
Locale::set('ar');

try {
    $categoryResult = AdminCourseCategories::create($adminId, [
        'slug'           => $slugBase . 'cat-on',
        'title_ar'       => 'مسار التصنيف ' . $token,
        'title_en'       => 'Path Category ' . $token,
        'description_ar' => '',
        'description_en' => '',
        'icon'           => 'code',
        'sort_order'     => '10',
        'is_active'      => '1',
    ]);
    p6hExpect(($categoryResult['ok'] ?? null) === true, 'fixture category failed');
    $catOn = (int) $categoryResult['id'];

    $offResult = AdminCourseCategories::create($adminId, [
        'slug'           => $slugBase . 'cat-off',
        'title_ar'       => 'مغلق ' . $token,
        'title_en'       => 'Hidden ' . $token,
        'description_ar' => '',
        'description_en' => '',
        'icon'           => 'code',
        'sort_order'     => '20',
        'is_active'      => '',
    ]);
    p6hExpect(($offResult['ok'] ?? null) === true, 'fixture inactive category failed');
    $catOff = (int) $offResult['id'];

    $createCourse = static function (string $slug, array $overrides) use ($adminId): int {
        $result = AdminCourses::create($adminId, p6hCourseForm($slug, $overrides));
        p6hExpect(($result['ok'] ?? null) === true, 'fixture course ' . $slug . ' failed');

        return (int) $result['id'];
    };

    $c1 = $createCourse($slugBase . 'c1', [
        'title_ar' => 'دورة ألفا ' . $token,
        'title_en' => 'Zephyr Alpha ' . $token,
        'status'   => 'published',
    ]);
    $c2 = $createCourse($slugBase . 'c2', [
        'title_ar' => 'دورة بيتا ' . $token,
        'title_en' => 'Zephyr Beta ' . $token,
        'level'    => 'advanced',
        'status'   => 'published',
    ]);
    $c3 = $createCourse($slugBase . 'c3', [
        'title_ar' => 'مسودة ' . $token,
        'title_en' => 'Zephyr Draft ' . $token,
        'status'   => 'draft',
    ]);
    $c4 = $createCourse($slugBase . 'c4', [
        'title_ar' => 'مؤرشف ' . $token,
        'title_en' => 'Zephyr Archived ' . $token,
        'status'   => 'archived',
    ]);

    p6hAddLesson($c1, 1800);
    p6hAddLesson($c2, 3600);

    $_SESSION = [];

    $guestJar = p6hJar('guest');
    $arJar    = p6hJar('guest-ar');

    // ------------------------------------------------------- guest collection

    p6hCheck('guests see the empty learning-path catalogue with the search form', function () use ($base, $guestJar) {
        $response = p6hHttp($base, $guestJar, 'GET', '/en/paths', null, ['Accept: text/html']);
        p6hExpect($response['status'] === 200, 'paths status ' . $response['status']);
        p6hNoLeak($response['body'], 'paths page');

        foreach (['paths-hero', 'paths-search-bar', 'paths-filter-row', 'data-paths-form', 'data-paths-results', 'paths-catalog'] as $marker) {
            p6hExpect(str_contains($response['body'], $marker), 'missing ' . $marker);
        }

        p6hExpect(str_contains($response['body'], 'data-endpoint="' . $base . '/en/paths/data"'), 'data endpoint mismatch');
        p6hExpect(str_contains($response['body'], 'assets/js/paths-catalog.js'), 'catalogue script missing');

        $cache = strtolower(p6hHeader($response, 'cache-control'));
        p6hExpect(str_contains($cache, 'no-store'), 'paths page cache header ' . $cache);

        return 'ok';
    });

    p6hCheck('guests get an empty JSON feed with private headers', function () use ($base, $guestJar) {
        $response = p6hHttp($base, $guestJar, 'GET', '/en/paths/data');
        p6hExpect($response['status'] === 200, 'paths data status ' . $response['status']);
        p6hExpectPrivate($response, 'paths data');
        p6hNoLeak($response['body'], 'paths data');

        $json = p6hJson($response, 'paths data');
        p6hExpect(($json['ok'] ?? null) === true, 'data ok');
        p6hExpect(($json['data']['items'] ?? null) === [], 'expected empty items');
        p6hExpect((int) ($json['data']['pagination']['total'] ?? -1) === 0, 'expected zero total');
        p6hExpect(str_contains((string) ($json['data']['html'] ?? ''), 'paths-empty'), 'empty state fragment missing');

        $invalid = p6hHttp($base, $guestJar, 'GET', '/en/paths/data?category=Not_A_Slug');
        $jsonInvalid = p6hJson($invalid, 'invalid category data');
        p6hExpect(($jsonInvalid['data']['items'] ?? null) === [], 'invalid category must be empty');

        return 'ok';
    });

    p6hCheck('the Arabic catalogue renders right-to-left', function () use ($base, $arJar) {
        $response = p6hHttp($base, $arJar, 'GET', '/ar/paths', null, ['Accept: text/html']);
        p6hExpect($response['status'] === 200, 'ar paths status ' . $response['status']);
        p6hExpect(str_contains($response['body'], 'dir="rtl"'), 'rtl missing');
        p6hExpect(str_contains($response['body'], 'data-paths-form'), 'search form missing');

        return 'ok';
    });

    p6hCheck('an unknown path slug returns 404', function () use ($base, $guestJar) {
        $response = p6hHttp($base, $guestJar, 'GET', '/en/paths/does-not-exist', null, ['Accept: text/html']);
        p6hExpect($response['status'] === 404, 'unknown path status ' . $response['status']);

        return 'ok';
    });

    // ---------------------------------------------------------- admin access

    p6hCheck('a guest cannot open or query the path admin', function () use ($base, $guestJar) {
        $page = p6hHttp($base, $guestJar, 'GET', '/en/admin/learning-paths', null, ['Accept: text/html']);
        p6hExpect($page['status'] === 302, 'guest page status ' . $page['status']);
        p6hExpect(stripos(p6hHeader($page, 'location'), 'login') !== false, 'guest should be sent to login');

        $data = p6hHttp($base, $guestJar, 'GET', '/en/admin/learning-paths/data');
        p6hExpect($data['status'] === 401, 'guest data status ' . $data['status']);
        $json = p6hJson($data, 'guest path data');
        p6hExpect(($json['error']['code'] ?? null) === 'unauthenticated', 'guest data error code');

        return 'ok';
    });

    $studentJar = p6hJar('student');
    $instructorJar = p6hJar('instructor');
    $adminJar = p6hJar('admin');
    $adminToken = '';

    p6hLogin($base, $studentJar, $emailBase . 'student@novavix.test', $password);
    p6hLogin($base, $instructorJar, $emailBase . 'instructor@novavix.test', $password);
    p6hLogin($base, $adminJar, $emailBase . 'admin@novavix.test', $password);

    p6hCheck('students and instructors are denied the path admin screen and writes', function () use ($base, $studentJar, $instructorJar, $slugBase) {
        foreach ([$studentJar, $instructorJar] as $jar) {
            $page = p6hHttp($base, $jar, 'GET', '/en/admin/learning-paths', null, ['Accept: text/html']);
            p6hExpect($page['status'] === 403, 'denied page status ' . $page['status']);

            $data = p6hHttp($base, $jar, 'GET', '/en/admin/learning-paths/data');
            p6hExpect($data['status'] === 403, 'denied data status ' . $data['status']);

            $write = p6hHttp($base, $jar, 'POST', '/en/admin/learning-paths', p6hPathForm($slugBase . 'denied'));
            p6hExpect($write['status'] === 403, 'denied write status ' . $write['status']);
        }

        p6hExpect(
            (int) DB::scalar("SELECT COUNT(*) FROM nv_learning_paths WHERE slug LIKE 'p6http-%denied'") === 0,
            'denied write stored a row'
        );

        return 'ok';
    });

    p6hCheck('the admin page renders the dialog, filters, nav link and token', function () use ($base, $adminJar, &$adminToken) {
        $response = p6hHttp($base, $adminJar, 'GET', '/en/admin/learning-paths', null, ['Accept: text/html']);
        p6hExpect($response['status'] === 200, 'admin page status ' . $response['status']);
        p6hNoLeak($response['body'], 'admin page');

        foreach (['id="admin-path-dialog"', 'id="admin-path-create-open"', 'id="admin-paths"', 'id="admin-paths-csrf"', 'data-can-manage="1"'] as $marker) {
            p6hExpect(str_contains($response['body'], $marker), 'missing ' . $marker);
        }

        p6hExpect(str_contains($response['body'], 'data-endpoint="' . $base . '/en/admin/learning-paths/data"'), 'data endpoint mismatch');
        p6hExpect(str_contains($response['body'], 'href="' . $base . '/en/admin/learning-paths"'), 'subnav link missing');
        p6hExpect(str_contains($response['body'], 'assets/js/admin-paths.js'), 'admin script missing');
        p6hExpectPrivate($response, 'admin page');

        $adminToken = p6hToken($response['body']);
        p6hExpect(strlen($adminToken) === 64, 'token length');

        return 'ok';
    });

    p6hCheck('the admin list endpoint returns items with private headers', function () use ($base, $adminJar) {
        $response = p6hHttp($base, $adminJar, 'GET', '/en/admin/learning-paths/data');
        p6hExpect($response['status'] === 200, 'admin data status ' . $response['status']);
        p6hExpectPrivate($response, 'admin data');

        $json = p6hJson($response, 'admin data');
        p6hExpect(is_array($json['data']['items'] ?? null), 'items array');

        return count($json['data']['items']) . ' items';
    });

    // ------------------------------------------------------------ create path

    $pathA = $pathDraft = $pathEmpty = 0;

    p6hCheck('a path write without a CSRF token is rejected', function () use ($base, $adminJar, $slugBase) {
        $response = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths', p6hPathForm($slugBase . 'notoken'));
        p6hExpect($response['status'] === 419, 'no-token status ' . $response['status']);
        $json = p6hJson($response, 'no-token path');
        p6hExpect(($json['error']['code'] ?? null) === 'csrf', 'csrf error code');
        p6hExpect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_learning_paths WHERE slug = ?', [$slugBase . 'notoken']) === 0,
            'no-token row stored'
        );

        return 'ok';
    });

    p6hCheck('path validation returns field errors for a missing title and bad slug', function () use ($base, $adminJar, $adminToken, $slugBase) {
        $missing = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths', p6hPathForm($slugBase . 'missing', [
            '_token' => $adminToken,
            'title_ar' => '',
        ]));
        p6hExpect($missing['status'] === 422, 'missing title status ' . $missing['status']);
        $json = p6hJson($missing, 'missing title');
        p6hExpect(($json['error']['code'] ?? null) === 'validation', 'missing title error code');
        p6hExpect(isset($json['error']['fields']['title_ar']), 'title_ar field error');

        $bad = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths', p6hPathForm('Bad Slug', [
            '_token' => $adminToken,
        ]));
        p6hExpect($bad['status'] === 422, 'bad slug status ' . $bad['status']);
        $jsonBad = p6hJson($bad, 'bad slug');
        p6hExpect(isset($jsonBad['error']['fields']['slug']), 'slug field error');

        return 'ok';
    });

    p6hCheck('an admin creates a published path, which is stored and audited', function () use ($base, $adminJar, $adminToken, $slugBase, $token, $catOn, &$pathA) {
        $response = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths', p6hPathForm($slugBase . 'a', [
            '_token'         => $adminToken,
            'title_ar'       => 'مسار الويب ' . $token,
            'title_en'       => 'Web Path ' . $token,
            'summary_en'     => 'Path summary ' . $token,
            'description_ar' => 'وصف تفصيلي ' . $token,
            'level'          => 'intermediate',
            'category_id'    => (string) $catOn,
            'sort_order'     => '10',
            'status'         => 'published',
        ]));
        p6hExpect($response['status'] === 201, 'create status ' . $response['status']);
        $json = p6hJson($response, 'create path');
        p6hExpect(($json['ok'] ?? null) === true, 'create ok');
        p6hExpect(($json['data']['action'] ?? null) === 'learning_path.create', 'create action');

        $pathA = (int) ($json['data']['id'] ?? 0);
        p6hExpect($pathA > 0, 'created id missing');

        $row = DB::fetch('SELECT * FROM nv_learning_paths WHERE id = ?', [$pathA]);
        p6hExpect($row !== null, 'path row missing');
        p6hExpect($row['status'] === 'published' && $row['level'] === 'intermediate', 'row values');
        p6hExpect((int) $row['category_id'] === $catOn, 'category not stored');

        $audit = p6hAudit($pathA, 'learning_path');
        p6hExpect(count($audit) === 1, 'create audit rows ' . count($audit));
        $meta = json_decode((string) $audit[0]['metadata'], true);
        p6hExpect(in_array('title_ar', $meta['fields'] ?? [], true), 'audit fields missing');

        return 'id ' . $pathA;
    });

    p6hCheck('an admin creates a draft path and a published empty path', function () use ($base, $adminJar, $adminToken, $slugBase, $token, &$pathDraft, &$pathEmpty) {
        $draft = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths', p6hPathForm($slugBase . 'draft', [
            '_token'   => $adminToken,
            'title_ar' => 'مسودة المسار ' . $token,
            'title_en' => 'Draft Path ' . $token,
            'status'   => 'draft',
            'sort_order' => '1',
        ]));
        p6hExpect($draft['status'] === 201, 'draft create status ' . $draft['status']);
        $pathDraft = (int) (p6hJson($draft, 'create draft')['data']['id'] ?? 0);

        $empty = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths', p6hPathForm($slugBase . 'empty', [
            '_token'   => $adminToken,
            'title_ar' => 'مسار فارغ ' . $token,
            'title_en' => 'Empty Path ' . $token,
            'status'   => 'published',
        ]));
        p6hExpect($empty['status'] === 201, 'empty create status ' . $empty['status']);
        $pathEmpty = (int) (p6hJson($empty, 'create empty')['data']['id'] ?? 0);

        p6hExpect($pathDraft > 0 && $pathEmpty > 0, 'fixture ids');

        return 'draft ' . $pathDraft . ', empty ' . $pathEmpty;
    });

    p6hCheck('a duplicate path slug is rejected with a field error', function () use ($base, $adminJar, $adminToken, $slugBase) {
        $response = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths', p6hPathForm($slugBase . 'a', [
            '_token' => $adminToken,
        ]));
        p6hExpect($response['status'] === 422, 'duplicate status ' . $response['status']);
        $json = p6hJson($response, 'duplicate path');
        p6hExpect(($json['error']['code'] ?? null) === 'validation', 'duplicate error code');
        p6hExpect(isset($json['error']['fields']['slug']), 'duplicate slug field error');

        return 'ok';
    });

    p6hCheck('updating a path reports changes only when values differ', function () use ($base, $adminJar, $adminToken, $pathA, $slugBase, $token, $catOn) {
        $payload = p6hPathForm($slugBase . 'a', [
            '_token'         => $adminToken,
            'title_ar'       => 'مسار الويب ' . $token,
            'title_en'       => 'Web Path ' . $token,
            'summary_en'     => 'Path summary ' . $token,
            'description_ar' => 'وصف تفصيلي ' . $token,
            'level'          => 'intermediate',
            'category_id'    => (string) $catOn,
            'sort_order'     => '10',
            'status'         => 'published',
        ]);

        $noop = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA, $payload);
        p6hExpect($noop['status'] === 200, 'noop status ' . $noop['status']);
        $jsonNoop = p6hJson($noop, 'noop path');
        p6hExpect(($jsonNoop['data']['changed'] ?? null) === false, 'noop must report changed false');
        p6hExpect(count(p6hAudit($pathA, 'learning_path')) === 1, 'noop wrote an audit row');

        $payload['title_en'] = 'Renamed ' . $token;
        $changed = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA, $payload);
        p6hExpect($changed['status'] === 200, 'update status ' . $changed['status']);
        $jsonChanged = p6hJson($changed, 'update path');
        p6hExpect(($jsonChanged['data']['changed'] ?? null) === true, 'update must report changed true');
        p6hExpect(
            (string) DB::scalar('SELECT title_en FROM nv_learning_paths WHERE id = ?', [$pathA]) === 'Renamed ' . $token,
            'title not updated'
        );
        p6hExpect(count(p6hAudit($pathA, 'learning_path')) === 2, 'update audit row missing');

        return 'ok';
    });

    p6hCheck('status updates are audited and invalid values rejected', function () use ($base, $adminJar, $adminToken, $pathA) {
        $invalid = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/status', [
            '_token' => $adminToken,
            'status' => 'weird',
        ]);
        p6hExpect($invalid['status'] === 422, 'invalid status ' . $invalid['status']);
        p6hExpect(isset(p6hJson($invalid, 'invalid status')['error']['fields']['status']), 'status field error');

        $draft = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/status', [
            '_token' => $adminToken,
            'status' => 'draft',
        ]);
        p6hExpect($draft['status'] === 200, 'status draft ' . $draft['status']);
        p6hExpect((p6hJson($draft, 'status draft')['data']['changed'] ?? null) === true, 'status not changed');
        p6hExpect((string) DB::scalar('SELECT status FROM nv_learning_paths WHERE id = ?', [$pathA]) === 'draft', 'status not stored');

        $publish = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/status', [
            '_token' => $adminToken,
            'status' => 'published',
        ]);
        p6hExpect($publish['status'] === 200, 'status publish ' . $publish['status']);
        p6hExpect((string) DB::scalar('SELECT status FROM nv_learning_paths WHERE id = ?', [$pathA]) === 'published', 'publish not stored');

        $rows = p6hAudit($pathA, 'learning_path');
        $last = end($rows);
        p6hExpect((string) $last['action'] === 'learning_path.status.update', 'status audit action');
        $meta = json_decode((string) $last['metadata'], true);
        p6hExpect(($meta['old_status'] ?? '') === 'draft' && ($meta['new_status'] ?? '') === 'published', 'status audit metadata');

        return 'ok';
    });

    // ------------------------------------------------------- course linking

    p6hCheck('the course manager page renders the roadmap, picker and endpoints', function () use ($base, $adminJar, $pathA) {
        $response = p6hHttp($base, $adminJar, 'GET', '/en/admin/learning-paths/' . $pathA . '/courses', null, ['Accept: text/html']);
        p6hExpect($response['status'] === 200, 'courses page status ' . $response['status']);
        p6hNoLeak($response['body'], 'courses page');

        foreach (['id="admin-path-courses"', 'id="admin-path-add-open"', 'id="admin-path-picker"', 'id="admin-path-linked-template"', 'admin-path-roadmap'] as $marker) {
            p6hExpect(str_contains($response['body'], $marker), 'missing ' . $marker);
        }

        p6hExpect(str_contains($response['body'], 'data-add-url="' . $base . '/en/admin/learning-paths/' . $pathA . '/courses"'), 'add url mismatch');
        p6hExpect(str_contains($response['body'], 'assets/js/admin-path-courses.js'), 'course manager script missing');
        p6hExpectPrivate($response, 'courses page');

        return 'ok';
    });

    p6hCheck('adding courses appends published links, ignores duplicates and rejects unpublished ids', function () use ($base, $adminJar, $adminToken, $pathA, $c1, $c2, $c3, $c4) {
        $add = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/courses', [
            '_token'     => $adminToken,
            'course_ids' => [$c1, $c2],
        ]);
        p6hExpect($add['status'] === 200, 'add status ' . $add['status']);
        $json = p6hJson($add, 'add courses');
        p6hExpect(($json['data']['changed'] ?? null) === true && (int) $json['data']['added'] === 2, 'add payload');

        $rows = DB::fetchAll(
            'SELECT course_id, sort_order FROM nv_learning_path_courses WHERE path_id = ? ORDER BY sort_order ASC',
            [$pathA]
        );
        p6hExpect(count($rows) === 2, 'pivot rows ' . count($rows));
        p6hExpect((int) $rows[0]['sort_order'] === 1 && (int) $rows[1]['sort_order'] === 2, 'pivot order');

        $again = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/courses', [
            '_token'     => $adminToken,
            'course_ids' => [$c2, $c1],
        ]);
        $jsonAgain = p6hJson($again, 'duplicate add');
        p6hExpect(($jsonAgain['data']['changed'] ?? null) === false && (int) $jsonAgain['data']['added'] === 0, 'duplicates not ignored');

        $draft = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/courses', [
            '_token'     => $adminToken,
            'course_ids' => [$c3],
        ]);
        p6hExpect($draft['status'] === 422, 'draft course status ' . $draft['status']);
        p6hExpect(isset(p6hJson($draft, 'draft add')['error']['fields']['courses']), 'draft course field error');

        $archived = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/courses', [
            '_token'     => $adminToken,
            'course_ids' => [$c4],
        ]);
        p6hExpect($archived['status'] === 422, 'archived course status ' . $archived['status']);

        p6hExpect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_learning_path_courses WHERE path_id = ?', [$pathA]) === 2,
            'rejected batch partially linked'
        );

        return 'ok';
    });

    p6hCheck('the course data feed separates linked and addable courses', function () use ($base, $adminJar, $pathA, $c1, $c2, $c3, $token) {
        $response = p6hHttp($base, $adminJar, 'GET', '/en/admin/learning-paths/' . $pathA . '/courses/data');
        p6hExpect($response['status'] === 200, 'courses data status ' . $response['status']);
        p6hExpectPrivate($response, 'courses data');

        $json = p6hJson($response, 'courses data');
        $linkedIds = array_map(static fn (array $row): int => (int) $row['id'], $json['data']['linked'] ?? []);
        sort($linkedIds);
        $expected = [$c1, $c2];
        sort($expected);
        p6hExpect($linkedIds === $expected, 'linked ids ' . implode(',', $linkedIds));

        $availableIds = array_map(static fn (array $row): int => (int) $row['id'], $json['data']['available'] ?? []);
        p6hExpect(!in_array($c1, $availableIds, true) && !in_array($c2, $availableIds, true), 'linked leaked into available');
        p6hExpect(!in_array($c3, $availableIds, true), 'draft leaked into available');

        $search = p6hHttp($base, $adminJar, 'GET', '/en/admin/learning-paths/' . $pathA . '/courses/data?q=' . urlencode($token));
        $jsonSearch = p6hJson($search, 'courses search');
        p6hExpect(is_array($jsonSearch['data']['available'] ?? null), 'search available array');

        return 'ok';
    });

    p6hCheck('reordering requires the exact linked set and persists the roadmap order', function () use ($base, $adminJar, $adminToken, $pathA, $c1, $c2) {
        $partial = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/courses/order', [
            '_token'     => $adminToken,
            'course_ids' => [$c2],
        ]);
        p6hExpect($partial['status'] === 422, 'partial order status ' . $partial['status']);
        p6hExpect(isset(p6hJson($partial, 'partial order')['error']['fields']['order']), 'order field error');

        $ok = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/courses/order', [
            '_token'     => $adminToken,
            'course_ids' => [$c2, $c1],
        ]);
        p6hExpect($ok['status'] === 200, 'order status ' . $ok['status']);
        p6hExpect((p6hJson($ok, 'order')['data']['changed'] ?? null) === true, 'order not changed');

        $rows = DB::fetchAll(
            'SELECT course_id, sort_order FROM nv_learning_path_courses WHERE path_id = ? ORDER BY sort_order ASC',
            [$pathA]
        );
        p6hExpect((int) $rows[0]['course_id'] === $c2 && (int) $rows[1]['course_id'] === $c1, 'order not stored');

        $data = p6hJson(p6hHttp($base, $adminJar, 'GET', '/en/admin/learning-paths/' . $pathA . '/courses/data'), 'ordered data');
        $linkedIds = array_map(static fn (array $row): int => (int) $row['id'], $data['data']['linked'] ?? []);
        p6hExpect($linkedIds === [$c2, $c1], 'data feed order ' . implode(',', $linkedIds));

        return 'ok';
    });

    // ------------------------------------------------------------ public flow

    p6hCheck('the public catalogue lists the published path only', function () use ($base, $guestJar, $token) {
        $response = p6hHttp($base, $guestJar, 'GET', '/en/paths?q=' . urlencode($token), null, ['Accept: text/html']);
        p6hExpect($response['status'] === 200, 'catalogue status ' . $response['status']);
        p6hExpect(str_contains($response['body'], 'Renamed ' . $token), 'published path missing');
        p6hExpect(!str_contains($response['body'], 'Draft Path ' . $token), 'draft path leaked');
        p6hExpect(!str_contains($response['body'], 'Empty Path ' . $token), 'empty path leaked');
        p6hExpect(str_contains($response['body'], 'value="' . $token . '"'), 'search value not preserved');
        p6hExpect(str_contains($response['body'], 'path-card'), 'path card missing');
        p6hExpect(str_contains($response['body'], 'Path Category ' . $token), 'category chip missing');

        $json = p6hJson(p6hHttp($base, $guestJar, 'GET', '/en/paths/data?q=' . urlencode($token)), 'filtered data');
        p6hExpect(count($json['data']['items'] ?? []) === 1, 'filtered item count');

        return 'ok';
    });

    p6hCheck('path details render the roadmap, facts, start link and course cards', function () use ($base, $guestJar, $slugBase, $token, $c1, $c2) {
        $response = p6hHttp($base, $guestJar, 'GET', '/en/paths/' . $slugBase . 'a', null, ['Accept: text/html']);
        p6hExpect($response['status'] === 200, 'detail status ' . $response['status']);
        p6hNoLeak($response['body'], 'detail page');

        foreach (['path-hero', 'path-facts', 'path-about', 'path-roadmap', 'path-step', 'path-step-marker'] as $marker) {
            p6hExpect(str_contains($response['body'], $marker), 'missing ' . $marker);
        }

        p6hExpect(str_contains($response['body'], 'Zephyr Beta ' . $token), 'beta missing');
        p6hExpect(str_contains($response['body'], 'Zephyr Alpha ' . $token), 'alpha missing');

        $beta = strpos($response['body'], 'Zephyr Beta ' . $token);
        $alpha = strpos($response['body'], 'Zephyr Alpha ' . $token);
        p6hExpect($beta !== false && $alpha !== false && $beta < $alpha, 'roadmap order not applied');

        p6hExpect(str_contains($response['body'], '/en/courses/' . $slugBase . 'c2'), 'start course link missing');
        p6hExpect(str_contains($response['body'], '1:30:00'), 'total duration missing');

        $arabic = p6hHttp($base, $guestJar, 'GET', '/ar/paths/' . $slugBase . 'a', null, ['Accept: text/html']);
        p6hExpect($arabic['status'] === 200 && str_contains($arabic['body'], 'dir="rtl"'), 'ar detail');

        return 'ok';
    });

    p6hCheck('the homepage shows the learning-paths section without drafts', function () use ($base, $guestJar, $token) {
        $response = p6hHttp($base, $guestJar, 'GET', '/en', null, ['Accept: text/html']);
        p6hExpect($response['status'] === 200, 'home status ' . $response['status']);
        p6hExpect(str_contains($response['body'], 'home-paths'), 'home paths section missing');
        p6hExpect(str_contains($response['body'], 'Renamed ' . $token), 'published path missing from home');
        p6hExpect(!str_contains($response['body'], 'Draft Path ' . $token), 'draft leaked into home');
        p6hExpect(str_contains($response['body'], '/en/paths'), 'all-paths link missing');

        return 'ok';
    });

    p6hCheck('draft and empty paths are not reachable by slug', function () use ($base, $guestJar, $slugBase) {
        foreach (['draft', 'empty'] as $suffix) {
            $response = p6hHttp($base, $guestJar, 'GET', '/en/paths/' . $slugBase . $suffix, null, ['Accept: text/html']);
            p6hExpect($response['status'] === 404, $suffix . ' path status ' . $response['status']);
        }

        return 'ok';
    });

    p6hCheck('a linked draft course is hidden from the public page and shown in the admin feed', function () use ($base, $guestJar, $adminJar, $adminToken, $pathA, $slugBase, $token, $c3) {
        DB::execute(
            'INSERT INTO nv_learning_path_courses (path_id, course_id, sort_order) VALUES (?, ?, ?)',
            [$pathA, $c3, 9]
        );

        $public = p6hHttp($base, $guestJar, 'GET', '/en/paths/' . $slugBase . 'a', null, ['Accept: text/html']);
        p6hExpect($public['status'] === 200, 'detail status with draft link ' . $public['status']);
        p6hExpect(!str_contains($public['body'], 'Zephyr Draft ' . $token), 'draft course leaked into detail');

        $data = p6hJson(p6hHttp($base, $adminJar, 'GET', '/en/admin/learning-paths/' . $pathA . '/courses/data'), 'admin feed');
        $linkedIds = array_map(static fn (array $row): int => (int) $row['id'], $data['data']['linked'] ?? []);
        p6hExpect(in_array($c3, $linkedIds, true), 'draft link missing from admin feed');
        p6hExpect((int) ($data['data']['path']['courses_count'] ?? 0) === 3, 'admin total count');
        p6hExpect((int) ($data['data']['path']['published_courses_count'] ?? 0) === 2, 'admin published count');

        $remove = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/courses/' . $c3 . '/remove', [
            '_token' => $adminToken,
        ]);
        p6hExpect($remove['status'] === 200, 'draft link remove status ' . $remove['status']);

        return 'ok';
    });

    p6hCheck('removing a linked course updates the public detail and is repeatable', function () use ($base, $guestJar, $adminJar, $adminToken, $pathA, $slugBase, $token, $c2) {
        $remove = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/courses/' . $c2 . '/remove', [
            '_token' => $adminToken,
        ]);
        p6hExpect($remove['status'] === 200, 'remove status ' . $remove['status']);
        p6hExpect((p6hJson($remove, 'remove')['data']['changed'] ?? null) === true, 'remove not changed');

        $again = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/courses/' . $c2 . '/remove', [
            '_token' => $adminToken,
        ]);
        p6hExpect((p6hJson($again, 'remove again')['data']['changed'] ?? null) === false, 'second remove changed');

        $public = p6hHttp($base, $guestJar, 'GET', '/en/paths/' . $slugBase . 'a', null, ['Accept: text/html']);
        p6hExpect($public['status'] === 200, 'detail after remove ' . $public['status']);
        p6hExpect(!str_contains($public['body'], 'Zephyr Beta ' . $token), 'removed course still shown');
        p6hExpect(str_contains($public['body'], 'Zephyr Alpha ' . $token), 'remaining course missing');

        return 'ok';
    });

    p6hCheck('unpublishing a path hides it until it is published again', function () use ($base, $guestJar, $adminJar, $adminToken, $pathA, $slugBase, $token) {
        $draft = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/status', [
            '_token' => $adminToken,
            'status' => 'draft',
        ]);
        p6hExpect($draft['status'] === 200, 'unpublish status ' . $draft['status']);

        $hidden = p6hHttp($base, $guestJar, 'GET', '/en/paths/' . $slugBase . 'a', null, ['Accept: text/html']);
        p6hExpect($hidden['status'] === 404, 'draft path still reachable ' . $hidden['status']);

        $catalogue = p6hHttp($base, $guestJar, 'GET', '/en/paths?q=' . urlencode($token), null, ['Accept: text/html']);
        p6hExpect(!str_contains($catalogue['body'], 'Renamed ' . $token), 'draft path still listed');

        $publish = p6hHttp($base, $adminJar, 'POST', '/en/admin/learning-paths/' . $pathA . '/status', [
            '_token' => $adminToken,
            'status' => 'published',
        ]);
        p6hExpect($publish['status'] === 200, 'republish status ' . $publish['status']);

        $visible = p6hHttp($base, $guestJar, 'GET', '/en/paths/' . $slugBase . 'a', null, ['Accept: text/html']);
        p6hExpect($visible['status'] === 200, 'republished detail ' . $visible['status']);

        return 'ok';
    });

    p6hCheck('path cover media is not served when no stored image exists', function () use ($base, $guestJar, $adminJar, $pathA) {
        $guest = p6hHttp($base, $guestJar, 'GET', '/en/media/path/' . $pathA . '/cover', null, ['Accept: image/webp']);
        p6hExpect($guest['status'] === 404, 'guest cover status ' . $guest['status']);

        $admin = p6hHttp($base, $adminJar, 'GET', '/en/media/path/' . $pathA . '/cover', null, ['Accept: image/webp']);
        p6hExpect($admin['status'] === 404, 'admin cover status ' . $admin['status']);

        return 'ok';
    });
} finally {
    $pathIds = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll("SELECT id FROM nv_learning_paths WHERE slug LIKE 'p6http-%'")
    );

    if ($pathIds !== []) {
        $placeholders = implode(',', array_fill(0, count($pathIds), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'learning_path' AND target_id IN (" . $placeholders . ')',
            $pathIds
        );
    }

    $courseIds = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll("SELECT id FROM nv_courses WHERE slug LIKE 'p6http-%'")
    );

    if ($courseIds !== []) {
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'course' AND target_id IN (" . $placeholders . ')',
            $courseIds
        );
    }

    $categoryIds = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll("SELECT id FROM nv_course_categories WHERE slug LIKE 'p6http-%'")
    );

    if ($categoryIds !== []) {
        $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'course_category' AND target_id IN (" . $placeholders . ')',
            $categoryIds
        );
    }

    DB::execute("DELETE FROM nv_learning_paths WHERE slug LIKE 'p6http-%'");
    DB::execute("DELETE FROM nv_courses WHERE slug LIKE 'p6http-%'");
    DB::execute("DELETE FROM nv_course_categories WHERE slug LIKE 'p6http-%'");
    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase6.http.%@novavix.test'");

    foreach ($jars as $jar) {
        @unlink($jar);
    }

    $_SESSION = [];
}

// -------------------------------------------------------------------- report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 6 HTTP test suite' . PHP_EOL;
echo str_repeat('-', 70) . PHP_EOL;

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

echo str_repeat('-', 70) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
