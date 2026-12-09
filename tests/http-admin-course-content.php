<?php

declare(strict_types=1);

/**
 * Phase 4 — Step 3: HTTP tests for the course content builder and private media.
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-admin-course-content.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase4.http.content.* e-mail prefix and p4hc- slug prefix.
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

final class HttpContentSkip extends RuntimeException
{
}

/** @var array<int, array{name: string, ok: bool, skip: bool, detail: string}> $results */
$results = [];
/** @var array<int, string> $bodies */
$bodies = [];
/** @var array<int, string> $jars */
$jars = [];

$suffix    = bin2hex(random_bytes(6));
$emailBase = 'phase4.http.content.' . $suffix . '.';
$slug      = 'p4hc-' . $suffix;
$password  = 'HttpContent12345';

function hcCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'skip' => false, 'detail' => is_string($detail) ? $detail : ''];
    } catch (HttpContentSkip $skip) {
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

function hcNoLeak(string $body, string $label): void
{
    foreach ([
        'SQLSTATE',
        'PDOException',
        'Stack trace',
        'password_hash',
        'session_version',
        'role_id',
        'nv_course_',
        'private/uploads',
    ] as $needle) {
        hcExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function hcLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);

    $form = hcHttp($base, $jar, 'GET', '/en/login', null, ['Accept: text/html']);
    hcExpect($form['status'] === 200, 'login page ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = hcHttp($base, $jar, 'POST', '/en/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $password,
    ], ['Accept: text/html']);

    hcExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function hcJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase4-http-content-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function hcToken(string $body): string
{
    if (preg_match('/data-csrf="([a-f0-9]{64})"/', $body, $match) !== 1
        && preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) !== 1
    ) {
        throw new RuntimeException('content page CSRF token not found');
    }

    return $match[1];
}

function hcStoredFile(string $relative): string
{
    return NV_BASE_PATH . '/storage/private/uploads/' . $relative;
}

function hcStoredExists(string $relative): bool
{
    $absolute = hcStoredFile($relative);
    clearstatcache(true, $absolute);

    return is_file($absolute);
}

// ------------------------------------------------------------------ fixtures

$adminRoleId      = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'admin'");
$studentRoleId    = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
$instructorRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'instructor'");

hcExpect($adminRoleId > 0 && $studentRoleId > 0 && $instructorRoleId > 0, 'roles missing');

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

DB::execute(
    "INSERT INTO nv_courses
        (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
         instructor_id, level, duration, price, discount_price, is_free, status, sort_order,
         created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'published', 0, ?, ?)",
    [
        'كورس محتوى HTTP',
        'HTTP content course',
        $slug,
        'ملخص',
        'Summary',
        'وصف',
        'Description',
        $instructorId,
        'beginner',
        '2 hours',
        '150',
        '',
        $adminId,
        $adminId,
    ]
);
$courseId = (int) DB::lastInsertId();

$adminJar = $studentJar = $guestJar = '';
$token    = '';
$sectionId = $lessonId = $fileId = 0;
$storedPaths = [];
$imagePath   = '';

try {
    $adminJar   = hcJar('admin');
    $studentJar = hcJar('student');
    $guestJar   = hcJar('guest');

    hcLogin($base, $adminJar, $emailBase . 'admin@novavix.test', $password);
    hcLogin($base, $studentJar, $emailBase . 'student@novavix.test', $password);

    // ------------------------------------------------------------ access

    hcCheck('a guest is redirected from the content page', function () use ($base, $guestJar, $courseId) {
        $page = hcHttp($base, $guestJar, 'GET', '/en/admin/courses/' . $courseId . '/content', null, ['Accept: text/html']);
        hcExpect($page['status'] === 302, 'guest page ' . $page['status']);
        hcExpect(stripos(hcHeader($page, 'location'), 'login') !== false, 'guest must go to login');

        return '302';
    });

    hcCheck('a guest receives 401 JSON from the content data endpoint', function () use ($base, $guestJar, $courseId) {
        $response = hcHttp($base, $guestJar, 'GET', '/en/admin/courses/' . $courseId . '/content/data');
        hcExpect($response['status'] === 401, 'guest data ' . $response['status']);
        $json = hcJson($response, 'guest data');
        hcExpect(($json['ok'] ?? null) === false && ($json['error']['code'] ?? null) === 'unauthenticated', 'guest error shape');
        hcExpect(str_contains(strtolower(hcHeader($response, 'cache-control')), 'no-store'), 'guest data cacheable');
        hcNoLeak($response['body'], 'guest data');

        return 'ok';
    });

    hcCheck('a student is denied the content page, data and writes', function () use ($base, $studentJar, $courseId) {
        $page = hcHttp($base, $studentJar, 'GET', '/en/admin/courses/' . $courseId . '/content', null, ['Accept: text/html']);
        hcExpect($page['status'] === 403, 'student page ' . $page['status']);

        $data = hcHttp($base, $studentJar, 'GET', '/en/admin/courses/' . $courseId . '/content/data');
        hcExpect($data['status'] === 403, 'student data ' . $data['status']);
        $json = hcJson($data, 'student data');
        hcExpect(($json['error']['code'] ?? null) === 'forbidden', 'student error code');

        $write = hcHttp($base, $studentJar, 'POST', '/en/admin/courses/' . $courseId . '/sections', [
            '_token' => str_repeat('a', 64),
            'title_ar' => 'x',
        ]);
        hcExpect($write['status'] === 403, 'student write ' . $write['status']);

        return 'ok';
    });

    hcCheck('the admin content page loads privately with a CSRF token', function () use ($base, $adminJar, $courseId, &$token) {
        $page = hcHttp($base, $adminJar, 'GET', '/en/admin/courses/' . $courseId . '/content', null, ['Accept: text/html']);
        hcExpect($page['status'] === 200, 'admin page ' . $page['status']);
        hcExpect(str_contains($page['body'], 'id="admin-course-content"'), 'content root missing');
        hcExpect(
            str_contains($page['body'], '<h1 class="section-title">HTTP content course</h1>'),
            'heading is not localized to the English course title'
        );
        $token = hcToken($page['body']);
        hcExpect(strlen($token) === 64, 'token length ' . strlen($token));

        $cache = strtolower(hcHeader($page, 'cache-control'));
        hcExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), 'page cacheable: ' . $cache);
        hcNoLeak(substr($page['body'], 0, 4000), 'content page');

        return 'token ok';
    });

    hcCheck('a write without a CSRF token is rejected with 419', function () use ($base, $adminJar, $courseId) {
        $response = hcHttp($base, $adminJar, 'POST', '/en/admin/courses/' . $courseId . '/sections', [
            'title_ar' => 'بدون توكن',
        ]);
        hcExpect($response['status'] === 419, 'csrf status ' . $response['status']);
        $json = hcJson($response, 'csrf');
        hcExpect(($json['error']['code'] ?? null) === 'csrf', 'csrf error code');

        return '419';
    });

    hcCheck('an admin creates a section and a lesson over AJAX', function () use (
        $base,
        $adminJar,
        $courseId,
        &$token,
        &$sectionId,
        &$lessonId
    ) {
        $section = hcHttp($base, $adminJar, 'POST', '/en/admin/courses/' . $courseId . '/sections', [
            '_token'     => $token,
            'title_ar'   => 'القسم الأول',
            'title_en'   => 'First section',
            'summary_ar' => '',
            'summary_en' => '',
        ]);
        hcExpect($section['status'] === 200, 'section ' . $section['status']);
        $json = hcJson($section, 'section');
        hcExpect(($json['ok'] ?? null) === true, 'section not ok');
        $sectionId = (int) DB::scalar('SELECT id FROM nv_course_sections WHERE course_id = ? ORDER BY id DESC LIMIT 1', [$courseId]);
        hcExpect($sectionId > 0, 'section row missing');

        $lesson = hcHttp($base, $adminJar, 'POST', '/en/admin/courses/' . $courseId . '/sections/' . $sectionId . '/lessons', [
            '_token'           => $token,
            'title_ar'         => 'درس مجاني',
            'title_en'         => 'Free lesson',
            'description_ar'   => 'شرح',
            'description_en'   => 'Explanation',
            'content'          => 'محتوى الدرس المجاني',
            'content_type'     => 'text',
            'duration_seconds' => '90',
            'is_free'          => '1',
            'is_visible'       => '1',
        ]);
        hcExpect($lesson['status'] === 200, 'lesson ' . $lesson['status']);
        $json = hcJson($lesson, 'lesson');
        hcExpect(($json['ok'] ?? null) === true, 'lesson not ok');
        $lessonId = (int) DB::scalar('SELECT id FROM nv_course_lessons WHERE section_id = ? ORDER BY id DESC LIMIT 1', [$sectionId]);
        hcExpect($lessonId > 0, 'lesson row missing');

        $data = hcHttp($base, $adminJar, 'GET', '/en/admin/courses/' . $courseId . '/content/data');
        hcExpect($data['status'] === 200, 'data ' . $data['status']);
        $tree = hcJson($data, 'tree');
        hcExpect(($tree['ok'] ?? null) === true, 'tree not ok');
        hcExpect(str_contains($data['body'], 'القسم الأول'), 'section missing from tree');
        hcExpect(str_contains($data['body'], 'درس مجاني'), 'lesson missing from tree');

        return 'section #' . $sectionId . ', lesson #' . $lessonId;
    });

    hcCheck('an image is uploaded, converted to WebP and served privately', function () use (
        $base,
        $adminJar,
        $guestJar,
        $courseId,
        $lessonId,
        $token,
        &$fileId,
        &$storedPaths,
        &$imagePath
    ) {
        if (!function_exists('imagejpeg')) {
            throw new HttpContentSkip('GD is unavailable');
        }

        $imagePath = NV_BASE_PATH . '/storage/temp/p4hc-' . bin2hex(random_bytes(4)) . '.jpg';
        $canvas = imagecreatetruecolor(640, 360);
        hcExpect($canvas !== false, 'imagecreatetruecolor failed');
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 30, 90, 160));
        imagejpeg($canvas, $imagePath, 85);
        imagedestroy($canvas);
        hcExpect(is_file($imagePath), 'temp image missing');

        $response = hcHttp($base, $adminJar, 'POST', '/en/admin/courses/' . $courseId . '/lessons/' . $lessonId . '/files', [
            '_token' => $token,
            'files'  => new CURLFile($imagePath, 'image/jpeg', 'lesson-photo.jpg'),
        ], ['Accept: application/json'], true);
        hcExpect($response['status'] === 200, 'upload ' . $response['status'] . ' ' . substr($response['body'], 0, 200));
        $json = hcJson($response, 'upload');
        hcExpect(($json['ok'] ?? null) === true, 'upload not ok');

        $row = DB::fetch('SELECT * FROM nv_course_lesson_files WHERE lesson_id = ? ORDER BY id DESC LIMIT 1', [$lessonId]);
        hcExpect($row !== null, 'file row missing');
        hcExpect((string) $row['kind'] === 'image', 'kind ' . $row['kind']);
        hcExpect(str_ends_with((string) $row['path'], '.webp'), 'path not webp: ' . $row['path']);
        hcExpect(str_contains((string) $row['path'], '/lessons/' . $lessonId . '/images/'), 'path not grouped');
        hcExpect((string) $row['thumb_path'] !== '', 'thumbnail missing');
        hcExpect(str_contains((string) $row['original_name'], 'lesson-photo'), 'original name lost');

        $fileId      = (int) $row['id'];
        $storedPaths = [(string) $row['path'], (string) $row['thumb_path']];

        foreach ($storedPaths as $path) {
            hcExpect(hcStoredExists($path), 'stored file missing: ' . $path);
        }

        $served = hcHttp($base, $guestJar, 'GET', '/en/media/lesson/' . $fileId, null, ['Accept: image/webp']);
        hcExpect($served['status'] === 200, 'guest media for free lesson ' . $served['status']);
        hcExpect(stripos(hcHeader($served, 'content-type'), 'image/webp') !== false, 'media content-type ' . hcHeader($served, 'content-type'));

        $thumb = hcHttp($base, $guestJar, 'GET', '/en/media/thumb/' . $fileId, null, ['Accept: image/webp']);
        hcExpect($thumb['status'] === 200, 'thumb ' . $thumb['status']);

        return $row['path'];
    });

    hcCheck('a paid lesson hides its media from guests but not from admins', function () use (
        $base,
        $adminJar,
        $guestJar,
        $courseId,
        $lessonId,
        $fileId,
        $token
    ) {
        $update = hcHttp($base, $adminJar, 'POST', '/en/admin/courses/' . $courseId . '/lessons/' . $lessonId, [
            '_token'           => $token,
            'title_ar'         => 'درس مدفوع',
            'title_en'         => 'Paid lesson',
            'description_ar'   => 'شرح',
            'description_en'   => 'Explanation',
            'content'          => 'محتوى مدفوع',
            'content_type'     => 'text',
            'duration_seconds' => '',
            'is_free'          => '0',
            'is_visible'       => '1',
        ]);
        hcExpect($update['status'] === 200, 'paid update ' . $update['status']);

        $guest = hcHttp($base, $guestJar, 'GET', '/en/media/lesson/' . $fileId, null, ['Accept: image/webp']);
        hcExpect($guest['status'] === 404, 'guest paid media ' . $guest['status']);
        hcExpect(trim($guest['body']) === '', 'paid 404 body leaks');

        $admin = hcHttp($base, $adminJar, 'GET', '/en/media/lesson/' . $fileId, null, ['Accept: image/webp']);
        hcExpect($admin['status'] === 200, 'admin paid media ' . $admin['status']);

        return 'paid locked';
    });

    hcCheck('the public course page shows the outline without paid content', function () use ($base, $guestJar, $slug) {
        $page = hcHttp($base, $guestJar, 'GET', '/ar/courses/' . $slug, null, ['Accept: text/html']);
        hcExpect($page['status'] === 200, 'public page ' . $page['status']);
        hcExpect(str_contains($page['body'], 'كورس محتوى HTTP'), 'public title missing');
        hcExpect(str_contains($page['body'], 'درس مدفوع'), 'paid lesson missing from outline');
        hcExpect(!str_contains($page['body'], 'محتوى مدفوع'), 'paid content leaked to guests');

        $cache = strtolower(hcHeader($page, 'cache-control'));
        hcExpect(str_contains($cache, 'no-store'), 'public page cacheable: ' . $cache);

        hcNoLeak($page['body'], 'public page');

        return 'outline ok';
    });

    hcCheck('deleting a file removes both the row and the stored files', function () use (
        $base,
        $adminJar,
        $courseId,
        $fileId,
        $storedPaths,
        $token,
        $guestJar
    ) {
        $response = hcHttp($base, $adminJar, 'POST', '/en/admin/courses/' . $courseId . '/files/' . $fileId . '/delete', [
            '_token' => $token,
        ]);
        hcExpect($response['status'] === 200, 'delete ' . $response['status']);
        $json = hcJson($response, 'delete');
        hcExpect(($json['ok'] ?? null) === true, 'delete not ok');

        hcExpect(DB::fetch('SELECT id FROM nv_course_lesson_files WHERE id = ?', [$fileId]) === null, 'file row survived');
        foreach ($storedPaths as $path) {
            hcExpect(!hcStoredExists($path), 'file survived: ' . $path);
        }

        $missing = hcHttp($base, $guestJar, 'GET', '/en/media/lesson/' . $fileId, null, ['Accept: image/webp']);
        hcExpect($missing['status'] === 404, 'deleted media ' . $missing['status']);

        return 'removed';
    });
} finally {
    if ($courseId > 0) {
        $rows = DB::fetchAll(
            'SELECT path, thumb_path FROM nv_course_lesson_files WHERE course_id = ?',
            [$courseId]
        );
        foreach ($rows as $row) {
            foreach ([(string) ($row['path'] ?? ''), (string) ($row['thumb_path'] ?? '')] as $rel) {
                if ($rel !== '') {
                    @unlink(NV_BASE_PATH . '/storage/private/uploads/' . $rel);
                }
            }
        }

        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    DB::execute('DELETE FROM nv_users WHERE id IN (?, ?, ?)', [$adminId, $studentId, $instructorId]);

    foreach ($jars as $jar) {
        @unlink($jar);
    }

    if ($imagePath !== '') {
        @unlink($imagePath);
    }
}

foreach ($results as $row) {
    $label = $row['skip'] ? 'SKIP' : ($row['ok'] ? 'PASS' : 'FAIL');
    echo '[' . $label . '] ' . $row['name'] . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '') . PHP_EOL;
}

$failed = count(array_filter($results, static fn (array $row): bool => !$row['ok']));
echo str_repeat('-', 64) . PHP_EOL;
echo 'Result: ' . (count($results) - $failed) . ' passed, ' . $failed . ' failed, ' . count($results) . ' total' . PHP_EOL;

exit($failed === 0 ? 0 : 1);
