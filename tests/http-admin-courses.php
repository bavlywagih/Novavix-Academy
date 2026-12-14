<?php

declare(strict_types=1);

/**
 * Phase 4 — Step 1: AdminCourses HTTP endpoints.
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-admin-courses.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase4.http.courses.* e-mail prefix and p4http- slug prefix.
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

final class HttpCoursesSkip extends RuntimeException
{
}

/** @var array<int, array{name: string, ok: bool, skip: bool, detail: string}> $results */
$results = [];
/** @var array<int, string> $bodies */
$bodies = [];
/** @var array<int, string> $jars */
$jars = [];

$suffix   = bin2hex(random_bytes(6));
$emailBase = 'phase4.http.courses.' . $suffix . '.';
$slugBase  = 'p4http-' . $suffix . '-';
$password  = 'HttpCourses12345';

function hcCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'skip' => false, 'detail' => is_string($detail) ? $detail : ''];
    } catch (HttpCoursesSkip $skip) {
        $results[] = ['name' => $name, 'ok' => true, 'skip' => true, 'detail' => $skip->getMessage()];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'skip' => false, 'detail' => $exception->getMessage()];
    }
}

function hcExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed>|null $data
 * @param array<int, string> $headers
 * @param bool $multipart
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function hcHttp(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    array $headers = ['Accept: application/json'],
    bool $multipart = false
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
        $options[CURLOPT_POSTFIELDS] = $multipart ? (array) $data : http_build_query((array) $data);
    }

    curl_setopt_array($ch, $options);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function hcHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function hcJson(array $response, string $label): array
{
    global $bodies;

    $bodies[] = $response['body'];
    $type     = hcHeader($response, 'content-type');

    hcExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    hcExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function hcExpectPrivate(array $response, string $label): void
{
    $cache = strtolower(hcHeader($response, 'cache-control'));
    hcExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' is cacheable: ' . $cache);

    $robots = strtolower(hcHeader($response, 'x-robots-tag'));
    hcExpect(str_contains($robots, 'noindex') && str_contains($robots, 'nofollow'), $label . ' robots header: ' . $robots);
}

function hcNoLeak(string $body, string $label): void
{
    foreach ([
        'SQLSTATE',
        'PDOException',
        'Stack trace',
        'password_hash',
        'session_version',
        'role_id',
        'Xdebug',
        'nv_courses',
        'phase4 forced audit failure',
    ] as $needle) {
        hcExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function hcTokenFromPage(string $body): string
{
    if (preg_match('/id="admin-courses-csrf"\s+name="_token"\s+value="([a-f0-9]{64})"/', $body, $match) !== 1
        && preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) !== 1
    ) {
        throw new RuntimeException('course page CSRF token not found');
    }

    return $match[1];
}

function hcLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);

    $form = hcHttp($base, $jar, 'GET', '/ar/login', null, ['Accept: text/html']);
    hcExpect($form['status'] === 200, 'login page ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = hcHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $password,
    ], ['Accept: text/html']);

    hcExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function hcJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase4-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function hcCourseRow(int $id): ?array
{
    return DB::fetch('SELECT * FROM nv_courses WHERE id = ?', [$id]);
}

function hcAudit(int $courseId, ?string $action = null): array
{
    $sql    = "SELECT * FROM nv_activity_log WHERE target_type = 'course' AND target_id = ?";
    $params = [$courseId];

    if ($action !== null) {
        $sql .= ' AND action = ?';
        $params[] = $action;
    }

    return DB::fetchAll($sql . ' ORDER BY id ASC', $params);
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, string>
 */
function hcForm(string $slug, array $overrides = []): array
{
    return array_merge([
        'title_ar'       => 'كورس HTTP ' . $slug,
        'slug'           => $slug,
        'summary_ar'     => 'ملخص',
        'description_ar' => 'وصف',
        'level'          => 'beginner',
        'duration'       => '3 hours',
        'price'          => '120',
        'discount_price' => '',
        'status'         => 'draft',
    ], $overrides);
}

// ------------------------------------------------------------------ fixtures

$adminRoleId      = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'admin'");
$studentRoleId    = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
$instructorRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'instructor'");
$managePermission = (int) DB::scalar("SELECT id FROM nv_permissions WHERE name = 'courses.manage'");

hcExpect($adminRoleId > 0 && $studentRoleId > 0 && $instructorRoleId > 0, 'roles missing');
hcExpect($managePermission > 0, 'courses.manage missing');

$rolePermissions = array_map(
    static fn (array $row): int => (int) $row['permission_id'],
    DB::fetchAll('SELECT permission_id FROM nv_role_permissions WHERE role_id = ? ORDER BY permission_id', [$adminRoleId])
);

$hash = password_hash($password, PASSWORD_DEFAULT);
hcExpect(is_string($hash), 'password_hash failed');

$insertUser = static function (int $roleId, string $label) use ($emailBase, $hash): int {
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase4', $label, $emailBase . $label . '@novavix.test', $hash, 'active']
    );

    return DB::lastInsertId();
};

$adminId      = $insertUser($adminRoleId, 'admin');
$studentId    = $insertUser($studentRoleId, 'student');
$instructorId = $insertUser($instructorRoleId, 'instructor');

$adminJar = $studentJar = $instructorJar = $guestJar = '';
$adminToken = '';

$createdA = $createdB = $createdImage = 0;

try {
    $adminJar      = hcJar('admin');
    $studentJar    = hcJar('student');
    $instructorJar = hcJar('instructor');
    $guestJar      = hcJar('guest');

    hcLogin($base, $adminJar, $emailBase . 'admin@novavix.test', $password);
    hcLogin($base, $studentJar, $emailBase . 'student@novavix.test', $password);
    hcLogin($base, $instructorJar, $emailBase . 'instructor@novavix.test', $password);

    // ------------------------------------------------------------ access

    hcCheck('a guest is redirected away from the page', function () use ($base, $guestJar) {
        $response = hcHttp($base, $guestJar, 'GET', '/ar/admin/courses', null, ['Accept: text/html']);
        hcExpect($response['status'] === 302, 'guest page status ' . $response['status']);
        hcExpect(stripos(hcHeader($response, 'location'), 'login') !== false, 'guest must be sent to login');

        return '302';
    });

    hcCheck('a guest receives 401 JSON from the list endpoint', function () use ($base, $guestJar) {
        $response = hcHttp($base, $guestJar, 'GET', '/ar/admin/courses/data');
        hcExpect($response['status'] === 401, 'guest data status ' . $response['status']);
        $json = hcJson($response, 'guest data');
        hcExpect(($json['ok'] ?? null) === false && ($json['error']['code'] ?? null) === 'unauthenticated', 'guest error shape');
        $cache = strtolower(hcHeader($response, 'cache-control'));
        hcExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), 'guest data is cacheable: ' . $cache);
        hcNoLeak($response['body'], 'guest data');

        return 'ok';
    });

    hcCheck('a student is denied the page and the list', function () use ($base, $studentJar) {
        $page = hcHttp($base, $studentJar, 'GET', '/ar/admin/courses', null, ['Accept: text/html']);
        hcExpect($page['status'] === 403, 'student page status ' . $page['status']);

        $data = hcHttp($base, $studentJar, 'GET', '/ar/admin/courses/data');
        hcExpect($data['status'] === 403, 'student data status ' . $data['status']);
        $json = hcJson($data, 'student data');
        hcExpect(($json['error']['code'] ?? null) === 'forbidden', 'student error code');

        return 'ok';
    });

    hcCheck('an instructor holding courses.manage is denied writes by the role gate', function () use ($base, $instructorJar) {
        $response = hcHttp($base, $instructorJar, 'POST', '/ar/admin/courses', hcForm('p4http-instructor-write'));
        hcExpect($response['status'] === 403, 'instructor write status ' . $response['status']);
        $json = hcJson($response, 'instructor write');
        hcExpect(($json['error']['code'] ?? null) === 'forbidden', 'instructor error code');

        return 'ok';
    });

    // ------------------------------------------------------------- page

    hcCheck('the admin page renders the dialog, create button and CSRF token', function () use ($base, $adminJar, &$adminToken) {
        $response = hcHttp($base, $adminJar, 'GET', '/ar/admin/courses', null, ['Accept: text/html']);
        hcExpect($response['status'] === 200, 'admin page status ' . $response['status']);
        hcExpect(str_contains($response['body'], 'id="admin-course-dialog"'), 'dialog missing');
        hcExpect(str_contains($response['body'], 'id="admin-course-create-open"'), 'create button missing');
        hcExpect(str_contains($response['body'], 'data-can-manage="1"'), 'manage flag missing');
        hcExpect(str_contains($response['body'], 'data-endpoint="' . $base . '/ar/admin/courses/data"'), 'data endpoint mismatch');
        hcExpect(str_contains($response['body'], 'href="' . $base . '/ar/admin/courses"'), 'subnav link missing');
        hcExpect(str_contains($response['body'], 'name="image_url"'), 'image URL field missing');
        hcExpect(str_contains($response['body'], 'name="cover"'), 'cover upload field missing');
        hcExpect(stripos($response['body'], 'type="file"') !== false, 'page must render the cover file input');
        hcExpect(stripos($response['body'], 'enctype="multipart/form-data"') === false, 'page still posts multipart');
        hcExpectPrivate($response, 'admin page');

        $adminToken = hcTokenFromPage($response['body']);
        hcExpect(strlen($adminToken) === 64, 'token length');

        return 'token ok';
    });

    hcCheck('the admin navbar shows the Courses link in Arabic and the legacy English URL redirects', function () use ($base, $adminJar) {
        $response = hcHttp($base, $adminJar, 'GET', '/ar/admin', null, ['Accept: text/html']);
        hcExpect($response['status'] === 200, 'admin dashboard status ' . $response['status']);
        hcExpect(
            str_contains($response['body'], 'href="' . $base . '/ar/admin/courses"'),
            'Arabic navbar courses href missing'
        );
        hcExpect(
            str_contains($response['body'], '<span>الكورسات</span>'),
            'Arabic navbar courses label missing'
        );
        hcExpect(strpos($response['body'], '<span>Courses</span>') === false, 'English navbar label still rendered');

        $legacy = hcHttp($base, $adminJar, 'GET', '/en/admin', null, ['Accept: text/html']);
        hcExpect($legacy['status'] === 301, 'legacy admin status ' . $legacy['status']);
        hcExpect(str_ends_with(hcHeader($legacy, 'location'), '/ar/admin'), 'legacy admin redirect missing');

        return 'Arabic + 301';
    });

    hcCheck('the Courses navbar link is hidden without courses.view', function () use ($base, $adminJar, $adminRoleId) {
        $viewPermission = (int) DB::scalar("SELECT id FROM nv_permissions WHERE name = 'courses.view'");
        hcExpect($viewPermission > 0, 'courses.view permission missing');

        DB::execute(
            'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $viewPermission]
        );

        try {
            $dashboard = hcHttp($base, $adminJar, 'GET', '/ar/admin', null, ['Accept: text/html']);
            hcExpect($dashboard['status'] === 200, 'dashboard status ' . $dashboard['status']);
            hcExpect(
                !str_contains($dashboard['body'], 'href="' . $base . '/ar/admin/courses"'),
                'courses link must be hidden without courses.view'
            );
            hcExpect(
                !str_contains($dashboard['body'], '<span>Courses</span>'),
                'courses label must be hidden without courses.view'
            );

            $page = hcHttp($base, $adminJar, 'GET', '/ar/admin/courses', null, ['Accept: text/html']);
            hcExpect($page['status'] === 403, 'courses page without courses.view returned ' . $page['status']);
        } finally {
            DB::execute(
                'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
                [$adminRoleId, $viewPermission]
            );
        }

        $restored = hcHttp($base, $adminJar, 'GET', '/ar/admin', null, ['Accept: text/html']);
        hcExpect(
            str_contains($restored['body'], 'href="' . $base . '/ar/admin/courses"'),
            'courses link must return after restoring courses.view'
        );

        return 'ok';
    });

    hcCheck('the page script avoids innerHTML/localStorage and frees previews', function () use ($base, $guestJar) {
        $response = hcHttp($base, $guestJar, 'GET', '/assets/js/admin-courses.js', null, ['Accept: */*']);
        hcExpect($response['status'] === 200, 'script status ' . $response['status']);
        hcExpect(stripos($response['body'], 'innerHTML') === false, 'script uses innerHTML');
        hcExpect(stripos($response['body'], 'localStorage') === false, 'script uses localStorage');
        hcExpect(str_contains($response['body'], 'textContent'), 'script should build rows with textContent');
        hcExpect(str_contains($response['body'], 'isSafeHttpUrl'), 'script should validate image URLs');
        hcExpect(str_contains($response['body'], 'URL.createObjectURL'), 'script should preview the selected cover');
        hcExpect(str_contains($response['body'], 'revokeObjectURL'), 'script should free preview object URLs');
        hcExpect(stripos($response['body'], 'remove_image') === false, 'script still handles remove_image');

        return 'ok';
    });

    // ------------------------------------------------------------- list

    hcCheck('the list endpoint returns the documented shape and private headers', function () use ($base, $adminJar) {
        $response = hcHttp($base, $adminJar, 'GET', '/ar/admin/courses/data');
        hcExpect($response['status'] === 200, 'list status ' . $response['status']);
        hcExpectPrivate($response, 'list');

        $json = hcJson($response, 'list');
        hcExpect(($json['ok'] ?? null) === true, 'list ok flag');
        hcExpect(is_array($json['data']['items'] ?? null), 'items array');
        hcExpect(isset($json['data']['pagination']['page'], $json['data']['pagination']['pages'], $json['data']['pagination']['total']), 'pagination keys');
        hcExpect(is_array($json['data']['query'] ?? null), 'query keys');
        hcExpect(is_string($json['data']['summary'] ?? null), 'summary string');
        hcNoLeak($response['body'], 'list');

        return 'ok';
    });

    hcCheck('list filters accept q/status/level and stay scoped', function () use ($base, $adminJar, $slugBase) {
        $response = hcHttp($base, $adminJar, 'GET', '/ar/admin/courses/data?q=' . urlencode($slugBase) . '&status=draft&level=advanced');
        hcExpect($response['status'] === 200, 'filtered list status ' . $response['status']);
        $json = hcJson($response, 'filtered list');
        hcExpect(($json['data']['items'] ?? null) === [], 'no fixture should match advanced');
        hcExpect((int) ($json['data']['query']['page'] ?? 0) === 1, 'query page mismatch');

        return 'ok';
    });

    // ----------------------------------------------------------- writes

    hcCheck('a write without a CSRF token is rejected with 419', function () use ($base, $adminJar) {
        $response = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses', hcForm('p4http-no-token'));
        hcExpect($response['status'] === 419, 'no-token status ' . $response['status']);
        $json = hcJson($response, 'no token');
        hcExpect(($json['error']['code'] ?? null) === 'csrf', 'csrf error code');
        hcExpect(DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE slug = ?', ['p4http-no-token']) === 0, 'no-token write stored a row');

        return 'ok';
    });

    hcCheck('validation failures return 422 with localized fields', function () use ($base, $adminJar, $adminToken, $slugBase) {
        $form = hcForm($slugBase . 'invalid', ['title_ar' => '', 'slug' => 'Bad Slug!']);
        $form['_token'] = $adminToken;

        $response = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses', $form);
        hcExpect($response['status'] === 422, 'validation status ' . $response['status']);
        $json = hcJson($response, 'validation');
        hcExpect(($json['error']['code'] ?? null) === 'validation', 'validation code');
        hcExpect(is_string($json['error']['fields']['title_ar'] ?? null) && $json['error']['fields']['title_ar'] !== '', 'title_ar field message missing');
        hcExpect(is_string($json['error']['fields']['slug'] ?? null) && $json['error']['fields']['slug'] !== '', 'slug field message missing');
        hcNoLeak($response['body'], 'validation');

        return 'ok';
    });

    hcCheck('a valid create returns 201, persists the row and audits it', function () use ($base, $adminJar, $adminToken, $slugBase, $adminId, &$createdA) {
        $slug = $slugBase . 'alpha';
        $form = hcForm($slug, ['price' => '99', 'discount_price' => '79.5', 'status' => 'published']);
        $form['_token'] = $adminToken;

        $response = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses', $form);
        hcExpect($response['status'] === 201, 'create status ' . $response['status']);
        $json = hcJson($response, 'create');
        hcExpect(($json['ok'] ?? null) === true, 'create ok flag');
        hcExpect(($json['data']['changed'] ?? null) === true, 'create changed flag');
        hcExpect(($json['data']['action'] ?? null) === 'course.create', 'create action');
        $createdA = (int) ($json['data']['id'] ?? 0);
        hcExpect($createdA > 0, 'create id');

        $row = hcCourseRow($createdA);
        hcExpect($row !== null && $row['slug'] === $slug, 'row not stored');
        hcExpect((string) $row['price'] === '99.00', 'canonical price');
        hcExpect((string) $row['discount_price'] === '79.50', 'canonical discount');
        hcExpect((int) $row['created_by'] === $adminId, 'created_by');

        $audit = hcAudit($createdA, 'course.create');
        hcExpect(count($audit) === 1, 'create audit rows ' . count($audit));
        hcExpect((int) $audit[0]['actor_user_id'] === $adminId, 'audit actor');
        hcNoLeak($response['body'], 'create');

        return 'id=' . $createdA;
    });

    hcCheck('a duplicate slug returns 422 slug_taken over HTTP', function () use ($base, $adminJar, $adminToken, $slugBase) {
        $form = hcForm($slugBase . 'alpha');
        $form['_token'] = $adminToken;

        $response = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses', $form);
        hcExpect($response['status'] === 422, 'duplicate status ' . $response['status']);
        $json = hcJson($response, 'duplicate');
        hcExpect(isset($json['error']['fields']['slug']), 'duplicate slug field missing');
        hcExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE slug = ?', [$slugBase . 'alpha']) === 1, 'duplicate stored twice');

        return 'ok';
    });

    hcCheck('the created course appears in the list with labels and tones', function () use ($base, $adminJar, &$createdA) {
        $response = hcHttp($base, $adminJar, 'GET', '/ar/admin/courses/data?q=' . urlencode('p4http-'));
        hcExpect($response['status'] === 200, 'scoped list status ' . $response['status']);
        $json = hcJson($response, 'scoped list');

        $found = null;
        foreach ((array) $json['data']['items'] as $item) {
            if ((int) $item['id'] === $createdA) {
                $found = $item;
            }
        }

        hcExpect(is_array($found), 'created course not in list');
        hcExpect($found['status'] === 'published' && $found['status_tone'] === 'ok', 'status tone');
        hcExpect($found['level'] === 'beginner' && is_string($found['level_label']), 'level label');
        hcExpect($found['price_display'] === '79.50' && $found['price_original'] === '99.00', 'price display');
        hcExpect($found['has_discount'] === true, 'discount flag');
        hcExpect($found['image_url'] === '', 'image url should be empty');
        hcExpect($found['toggle_action'] === 'draft', 'toggle action');

        return 'ok';
    });

    hcCheck('detail returns the course, 404 for unknown ids and 401 for guests', function () use ($base, $adminJar, $guestJar, &$createdA) {
        $response = hcHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $createdA . '/data');
        hcExpect($response['status'] === 200, 'detail status ' . $response['status']);
        hcExpectPrivate($response, 'detail');
        $json = hcJson($response, 'detail');
        hcExpect((int) ($json['data']['course']['id'] ?? 0) === $createdA, 'detail id');
        hcExpect(array_key_exists('description_ar', $json['data']['course']), 'detail description');
        hcNoLeak($response['body'], 'detail');

        $missing = hcHttp($base, $adminJar, 'GET', '/ar/admin/courses/99999999/data');
        hcExpect($missing['status'] === 404, 'missing detail status ' . $missing['status']);

        $guest = hcHttp($base, $guestJar, 'GET', '/ar/admin/courses/' . $createdA . '/data');
        hcExpect($guest['status'] === 401, 'guest detail status ' . $guest['status']);

        return 'ok';
    });

    hcCheck('update reports changes and a repeated payload reports no change', function () use ($base, $adminJar, $adminToken, $slugBase, &$createdA) {
        $form = hcForm($slugBase . 'alpha', [
            'title_ar'   => 'كورس محدّث',
            'price'      => '150',
            'status'     => 'draft',
        ]);
        $form['_token'] = $adminToken;

        $response = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . $createdA, $form);
        hcExpect($response['status'] === 200, 'update status ' . $response['status']);
        $json = hcJson($response, 'update');
        hcExpect(($json['data']['changed'] ?? null) === true, 'update changed flag');
        hcExpect(hcCourseRow($createdA)['status'] === 'draft', 'status not updated');
        hcExpect(count(hcAudit($createdA, 'course.update')) === 1, 'update audit missing');

        $repeat = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . $createdA, $form);
        hcExpect($repeat['status'] === 200, 'repeat status ' . $repeat['status']);
        $repeatJson = hcJson($repeat, 'repeat update');
        hcExpect(($repeatJson['data']['changed'] ?? null) === false, 'repeat must report no change');
        hcExpect(count(hcAudit($createdA, 'course.update')) === 1, 'repeat must not audit');

        return 'ok';
    });

    hcCheck('status changes publish, stay idempotent, validate and 404', function () use ($base, $adminJar, $adminToken, &$createdA) {
        $publish = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . $createdA . '/status', [
            '_token' => $adminToken,
            'status' => 'published',
        ]);
        hcExpect($publish['status'] === 200, 'publish status ' . $publish['status']);
        $json = hcJson($publish, 'publish');
        hcExpect(($json['data']['changed'] ?? null) === true, 'publish changed');
        hcExpect(hcCourseRow($createdA)['status'] === 'published', 'publish row');
        hcExpect(count(hcAudit($createdA, 'course.status.update')) === 1, 'status audit missing');

        $repeat = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . $createdA . '/status', [
            '_token' => $adminToken,
            'status' => 'published',
        ]);
        $repeatJson = hcJson($repeat, 'repeat publish');
        hcExpect(($repeatJson['data']['changed'] ?? null) === false, 'repeat publish must not change');

        $invalid = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . $createdA . '/status', [
            '_token' => $adminToken,
            'status' => 'featured',
        ]);
        hcExpect($invalid['status'] === 422, 'invalid status ' . $invalid['status']);
        $invalidJson = hcJson($invalid, 'invalid status');
        hcExpect(isset($invalidJson['error']['fields']['status']), 'status field message missing');

        $missing = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses/99999999/status', [
            '_token' => $adminToken,
            'status' => 'draft',
        ]);
        hcExpect($missing['status'] === 404, 'missing status 404 ' . $missing['status']);

        return 'ok';
    });

    hcCheck('the CSRF token is accepted from the X-CSRF-Token header', function () use ($base, $adminJar, $adminToken, $slugBase, &$createdB) {
        $form = hcForm($slugBase . 'bravo');

        $response = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses', $form, [
            'Accept: application/json',
            'X-CSRF-Token: ' . $adminToken,
        ]);
        hcExpect($response['status'] === 201, 'header create status ' . $response['status']);
        $json = hcJson($response, 'header create');
        $createdB = (int) ($json['data']['id'] ?? 0);
        hcExpect($createdB > 0, 'header create id');

        return 'id=' . $createdB;
    });

    hcCheck('a course image URL is stored and returned by list and detail', function () use ($base, $adminJar, $adminToken, $slugBase, &$createdImage) {
        $imageUrl = 'https://cdn.example.com/courses/http-phase4.webp';
        $slug     = $slugBase . 'image';

        $form = hcForm($slug);
        $form['_token']    = $adminToken;
        $form['image_url'] = $imageUrl;

        $response = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses', $form, ['Accept: application/json']);
        hcExpect($response['status'] === 201, 'image URL create status ' . $response['status']);
        $json = hcJson($response, 'image URL create');
        $createdImage = (int) ($json['data']['id'] ?? 0);
        hcExpect($createdImage > 0, 'image URL create id');

        $row = hcCourseRow($createdImage);
        hcExpect($row !== null, 'image course row missing');
        hcExpect((string) $row['image_path'] === $imageUrl, 'image_path must store the URL');

        $detail = hcJson(hcHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $createdImage . '/data'), 'image detail');
        hcExpect(($detail['data']['course']['image_url'] ?? null) === $imageUrl, 'detail image_url mismatch');
        hcExpect(!array_key_exists('image_path', (array) $detail['data']['course']), 'detail must not expose image_path');

        $list = hcJson(hcHttp($base, $adminJar, 'GET', '/ar/admin/courses/data?q=' . urlencode($slug)), 'image list');
        $found = null;
        foreach ((array) $list['data']['items'] as $item) {
            if ((int) $item['id'] === $createdImage) {
                $found = $item;
            }
        }
        hcExpect(is_array($found) && $found['image_url'] === $imageUrl, 'list image_url mismatch');

        return $imageUrl;
    });

    hcCheck('clearing the image URL stores NULL in the payload', function () use ($base, $adminJar, $adminToken, $slugBase, &$createdImage) {
        $form = hcForm($slugBase . 'image', ['title_ar' => 'كورس HTTP صورة']);
        $form['_token']    = $adminToken;
        $form['image_url'] = '';

        $response = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . $createdImage, $form, ['Accept: application/json']);
        hcExpect($response['status'] === 200, 'clear image status ' . $response['status']);
        $json = hcJson($response, 'clear image');
        hcExpect(($json['data']['changed'] ?? null) === true, 'clear image changed');

        hcExpect(hcCourseRow($createdImage)['image_path'] === null, 'image_path must be NULL');

        $detail = hcJson(hcHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $createdImage . '/data'), 'cleared detail');
        $course = (array) ($detail['data']['course'] ?? []);
        hcExpect(array_key_exists('image_url', $course) && $course['image_url'] === null, 'image_url must be null');

        return 'ok';
    });

    hcCheck('invalid or script image URLs return 422 and are not stored', function () use ($base, $adminJar, $adminToken, $slugBase) {
        $urls = [
            'javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'file:///etc/passwd',
            'ftp://example.com/x.png',
        ];

        $index = 0;

        foreach ($urls as $url) {
            $index++;
            $slug = $slugBase . 'bad' . $index;

            $form = hcForm($slug);
            $form['_token']    = $adminToken;
            $form['image_url'] = $url;

            $response = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses', $form, ['Accept: application/json']);
            hcExpect($response['status'] === 422, 'invalid URL status ' . $response['status'] . ' for ' . $url);
            $json = hcJson($response, 'invalid URL');
            hcExpect(isset($json['error']['fields']['image_url']), 'image_url field error missing for ' . $url);
            hcExpect(stripos($response['body'], 'alert(1)') === false, 'response must not reflect the URL');
            hcExpect(
                (int) DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE slug = ?', [$slug]) === 0,
                'invalid URL stored: ' . $slug
            );
        }

        return 'ok';
    });

    // ------------------------------------------------- permissions on HTTP

    hcCheck('removing courses.manage blocks HTTP writes but keeps the page read-only', function () use ($base, $adminJar, $adminToken, $adminRoleId, $managePermission, $slugBase, $rolePermissions) {
        DB::execute('DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?', [$adminRoleId, $managePermission]);

        try {
            $write = hcHttp($base, $adminJar, 'POST', '/ar/admin/courses', array_merge(hcForm($slugBase . 'blocked'), ['_token' => $adminToken]));
            hcExpect($write['status'] === 403, 'blocked write status ' . $write['status']);

            $read = hcHttp($base, $adminJar, 'GET', '/ar/admin/courses/data');
            hcExpect($read['status'] === 200, 'read after manage removal ' . $read['status']);

            $page = hcHttp($base, $adminJar, 'GET', '/ar/admin/courses', null, ['Accept: text/html']);
            hcExpect($page['status'] === 200, 'page after manage removal ' . $page['status']);
            hcExpect(str_contains($page['body'], 'data-can-manage="0"'), 'page must show the read-only flag');
            hcExpect(!str_contains($page['body'], 'id="admin-course-create-open"'), 'create button must be hidden');
        } finally {
            DB::execute('DELETE FROM nv_role_permissions WHERE role_id = ?', [$adminRoleId]);
            foreach (array_unique(array_merge($rolePermissions, [$managePermission])) as $permissionId) {
                DB::execute(
                    'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
                    [$adminRoleId, $permissionId]
                );
            }
        }

        return 'ok';
    });
} finally {
    // Restore the admin role exactly.
    DB::execute('DELETE FROM nv_role_permissions WHERE role_id = ?', [$adminRoleId]);
    foreach (array_unique(array_merge($rolePermissions, [$managePermission])) as $permissionId) {
        DB::execute(
            'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
            [$adminRoleId, $permissionId]
        );
    }

    $ids = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll('SELECT id FROM nv_courses WHERE slug LIKE ?', ['p4http-%'])
    );

    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'course' AND target_id IN (" . $placeholders . ')',
            $ids
        );
    }

    DB::execute('DELETE FROM nv_courses WHERE slug LIKE ?', ['p4http-%']);
    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', [$emailBase . '%']);

    foreach ($jars as $jar) {
        @unlink($jar);
    }

}

// -------------------------------------------------------------------- report

$passed  = 0;
$failed  = 0;
$skipped = 0;

echo PHP_EOL . 'Novavix Academy — Phase 4 AdminCourses HTTP suite' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if (!empty($result['skip'])) {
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

echo str_repeat('-', 64) . PHP_EOL;
echo sprintf(
    'Result: %d passed, %d failed, %d skipped, %d total',
    $passed,
    $failed,
    $skipped,
    count($results)
) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
