<?php

declare(strict_types=1);

/**
 * Phase 10 — HTTP player + block transport tests (test database only).
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-player-blocks.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\AdminCourseContent;
use App\Services\AdminCourses;
use App\Services\CourseBlocks;
use App\Services\CourseMedia;

$base = rtrim((string) Config::get('app.url', ''), '/');

if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];
$jars = [];
$createdFiles = [];

function hpCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function hpExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function hpHttp(string $base, string $jar, string $method, string $path, ?array $data = null, array $headers = ['Accept: application/json']): array
{
    $ch = curl_init($base . $path);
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

function hpJar(string $name): string
{
    global $jars;

    $jar = NV_BASE_PATH . '/storage/temp/phase10-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function hpUser(string $role, string $prefix): array
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    $email = $prefix . '.' . bin2hex(random_bytes(4)) . '@novavix.test';

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase10', 'Http', $email, password_hash('Password12345', PASSWORD_DEFAULT), 'active']
    );

    return ['id' => (int) DB::lastInsertId(), 'email' => $email];
}

function hpSession(int $userId): void
{
    $row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    $_SESSION['auth_user_id'] = $userId;
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at'] = time();
    $_SESSION['auth_last_seen'] = time();
}

function hpLogin(string $base, string $jar, string $email): void
{
    $form = hpHttp($base, $jar, 'GET', '/ar/login', null, ['Accept: text/html']);
    hpExpect($form['status'] === 200, 'login page ' . $form['status']);
    hpExpect(preg_match('/name="_token" value="([a-f0-9]{64})"/', $form['body'], $match) === 1, 'login token missing');

    $login = hpHttp($base, $jar, 'POST', '/ar/login', [
        '_token' => $match[1],
        'email' => $email,
        'password' => 'Password12345',
    ], ['Accept: text/html']);

    hpExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function hpImage(int $courseId, int $lessonId, int $actorId, string $name): array
{
    global $createdFiles;

    $relative = 'courses/' . $courseId . '/blocks/' . $name;
    $absolute = CourseMedia::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $dir = dirname($absolute);

    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAEUlEQVR42mNk+M/AwMDAwAAAJgABWwH2GQAAAABJRU5ErkJggg==');
    file_put_contents($absolute, $png);
    $createdFiles[] = $absolute;

    DB::execute(
        'INSERT INTO nv_course_lesson_files
            (course_id, lesson_id, kind, original_name, path, mime, size_bytes, width, height, state, sort_order, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$courseId, $lessonId, 'image', $name, $relative, 'image/png', strlen($png), 2, 1, 'ready', 0, $actorId]
    );

    return ['id' => (int) DB::lastInsertId()];
}

$suffix = bin2hex(random_bytes(5));
$slug = 'p10http-' . $suffix;
$paidSlug = 'p10http-paid-' . $suffix;

$admin = hpUser('admin', 'phase10.http.admin');
$student = hpUser('student', 'phase10.http.student');
hpSession($admin['id']);

$freeCourse = 0;
$paidCourse = 0;
$freeLesson = 0;
$hiddenLesson = 0;
$paidLesson = 0;
$paidFile = 0;
$secretBlock = 0;
$deleteTarget = 0;

try {
    $course = AdminCourses::create($admin['id'], [
        'title_ar' => 'كورس بلوكات HTTP',
        'slug' => $slug,
        'summary_ar' => 'ملخص',
        'description_ar' => 'وصف',
        'level' => 'beginner',
        'duration' => '1 hour',
        'price' => '',
        'is_free' => '1',
        'status' => 'published',
    ]);
    hpExpect(($course['ok'] ?? false) === true, 'free course ' . json_encode($course));
    $freeCourse = (int) $course['id'];

    $section = AdminCourseContent::createSection($admin['id'], $freeCourse, [
        'title_ar' => 'القسم', 'summary_ar' => '',
    ]);
    $sectionId = (int) $section['id'];

    $lesson = AdminCourseContent::createLesson($admin['id'], $freeCourse, $sectionId, [
        'title_ar' => 'درس بلوكات',
        'description_ar' => 'وصف',
        'content' => '', 'content_type' => 'text',
        'duration_seconds' => '180', 'is_free' => '1', 'is_visible' => '1',
    ]);
    $freeLesson = (int) $lesson['id'];

    $hidden = AdminCourseContent::createLesson($admin['id'], $freeCourse, $sectionId, [
        'title_ar' => 'درس مخفي',
        'description_ar' => '',
        'content' => '', 'content_type' => 'text',
        'duration_seconds' => '60', 'is_free' => '1', 'is_visible' => '0',
    ]);
    $hiddenLesson = (int) $hidden['id'];

    $paid = AdminCourses::create($admin['id'], [
        'title_ar' => 'كورس مدفوع HTTP',
        'slug' => $paidSlug,
        'summary_ar' => 'ملخص',
        'description_ar' => 'وصف',
        'level' => 'beginner', 'duration' => '1 hour',
        'price' => '100', 'discount_price' => '', 'status' => 'published',
    ]);
    $paidCourse = (int) $paid['id'];

    $paidSection = AdminCourseContent::createSection($admin['id'], $paidCourse, [
        'title_ar' => 'قسم', 'summary_ar' => '',
    ]);
    $paidRow = AdminCourseContent::createLesson($admin['id'], $paidCourse, (int) $paidSection['id'], [
        'title_ar' => 'درس مدفوع',
        'description_ar' => '',
        'content' => '', 'content_type' => 'text',
        'duration_seconds' => '60', 'is_free' => '0', 'is_visible' => '1',
    ]);
    $paidLesson = (int) $paidRow['id'];

    $image = hpImage($freeCourse, $freeLesson, $admin['id'], 'http-' . $suffix . '.png');
    $paidImage = hpImage($paidCourse, $paidLesson, $admin['id'], 'paid-' . $suffix . '.png');
    $paidFile = (int) $paidImage['id'];

    CourseBlocks::create($admin['id'], $freeCourse, $freeLesson, [
        'type' => 'text',
        'title_ar' => 'نص آمن',
        'body_ar' => '<p>نص <strong>آمن</strong><script>alert(1)</script><a href="javascript:alert(2)">x</a></p>',
    ]);

    CourseBlocks::create($admin['id'], $freeCourse, $freeLesson, [
        'type' => 'youtube',
        'title_ar' => 'فيديو',
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
    ]);

    CourseBlocks::create($admin['id'], $freeCourse, $freeLesson, [
        'type' => 'gallery',
        'title_ar' => 'معرض',
        'images' => [
            ['file_id' => (string) $image['id'], 'caption_ar' => 'صورة أولى'],
        ],
    ]);

    $hiddenBlock = CourseBlocks::create($admin['id'], $freeCourse, $freeLesson, [
        'type' => 'text',
        'body_ar' => 'محتوى مخفي',
        'is_visible' => '0',
    ]);
    hpExpect(($hiddenBlock['ok'] ?? false) === true, 'hidden block');

    $hiddenLessonBlock = CourseBlocks::create($admin['id'], $freeCourse, $hiddenLesson, [
        'type' => 'text',
        'body_ar' => 'درس مخفي بمحتوى',
    ]);
    hpExpect(($hiddenLessonBlock['ok'] ?? false) === true, 'hidden lesson block');

    $secret = CourseBlocks::create($admin['id'], $paidCourse, $paidLesson, [
        'type' => 'text',
        'body_ar' => 'سر المدفوع',
        'youtube_url' => '',
    ]);
    $secretBlock = (int) $secret['id'];

    $deleteTarget = (int) CourseBlocks::create($admin['id'], $freeCourse, $freeLesson, [
        'type' => 'text', 'body_ar' => 'قابل للحذف',
    ])['id'];

    $guestJar = hpJar('guest');

    $GLOBALS['freeCourse'] = $freeCourse;
    $GLOBALS['paidCourse'] = $paidCourse;
    $GLOBALS['admin'] = $admin;
    $GLOBALS['student'] = $student;

    hpCheck('guest player renders ordered sanitized blocks', function () use ($base, $guestJar, $slug, $freeLesson) {
        $response = hpHttp($base, $guestJar, 'GET', '/ar/courses/' . $slug . '/lesson/' . $freeLesson, null, ['Accept: text/html']);
        hpExpect($response['status'] === 200, 'player status ' . $response['status']);
        $body = $response['body'];

        hpExpect(strpos($body, 'data-lesson-blocks') !== false, 'blocks container missing');
        hpExpect(strpos($body, '<strong>آمن</strong>') !== false, 'allowed markup missing');
        hpExpect(stripos($body, 'alert(1)') === false, 'script leak');
        hpExpect(stripos($body, 'javascript:alert') === false, 'javascript href leak');
        hpExpect(strpos($body, 'محتوى مخفي') === false, 'hidden block exposed');

        $textPos = strpos($body, 'lesson-block-text');
        $videoPos = strpos($body, 'lesson-block-youtube');
        $galleryPos = strpos($body, 'lesson-block-gallery');
        hpExpect($textPos !== false && $videoPos !== false && $galleryPos !== false, 'block types missing');
        hpExpect($textPos < $videoPos && $videoPos < $galleryPos, 'block order wrong');

        hpExpect(strpos($body, 'data-nv-youtube') !== false, 'custom player missing');
        hpExpect(strpos($body, 'youtube-nocookie.com/embed/dQw4w9WgXcQ') !== false, 'privacy embed missing');
        hpExpect(strpos($body, 'enablejsapi=1') !== false, 'jsapi missing');
        hpExpect(strpos($body, 'watch?v=') === false, 'raw watch URL exposed');
        hpExpect(strpos($body, 'data-labels') === false, 'admin internals leaked');
        hpExpect(strpos($body, 'course-builder') === false, 'builder assets leaked');
        hpExpect(strpos($body, 'صورة أولى') !== false, 'gallery caption missing');

        return 'blocks + player markup';
    });

    hpCheck('private media supports byte ranges for seeking', function () use ($base, $guestJar, $image) {
        $path = (string) DB::scalar('SELECT path FROM nv_course_lesson_files WHERE id = ?', [(int) $image['id']]);
        $absolute = CourseMedia::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        $bytes = (string) file_get_contents($absolute);

        $full = hpHttp($base, $guestJar, 'GET', '/ar/media/lesson/' . (int) $image['id'], null, ['Accept: image/png']);
        hpExpect($full['status'] === 200, 'full status ' . $full['status']);
        hpExpect(strtolower((string) ($full['headers']['accept-ranges'][0] ?? '')) === 'bytes', 'accept-ranges missing');

        $partial = hpHttp($base, $guestJar, 'GET', '/ar/media/lesson/' . (int) $image['id'], null, [
            'Accept: image/png',
            'Range: bytes=0-3',
        ]);
        hpExpect($partial['status'] === 206, 'range status ' . $partial['status']);
        hpExpect($partial['body'] === substr($bytes, 0, 4), 'range body mismatch');
        hpExpect(
            (string) ($partial['headers']['content-range'][0] ?? '') === 'bytes 0-3/' . strlen($bytes),
            'content-range ' . ($partial['headers']['content-range'][0] ?? 'missing')
        );

        $invalid = hpHttp($base, $guestJar, 'GET', '/ar/media/lesson/' . (int) $image['id'], null, [
            'Accept: image/png',
            'Range: bytes=999999-',
        ]);
        hpExpect($invalid['status'] === 416, 'invalid range status ' . $invalid['status']);

        return '206 + 416';
    });

    hpCheck('Arabic player is RTL and localized', function () use ($base, $guestJar, $slug, $freeLesson) {
        $response = hpHttp($base, $guestJar, 'GET', '/ar/courses/' . $slug . '/lesson/' . $freeLesson, null, ['Accept: text/html']);
        hpExpect($response['status'] === 200, 'AR player ' . $response['status']);
        hpExpect(strpos($response['body'], 'نص <strong>آمن</strong>') !== false, 'Arabic body missing');
        hpExpect(strpos($response['body'], 'Safe <strong>text</strong>') === false, 'English body still rendered');
        hpExpect(strpos($response['body'], 'dir="rtl"') !== false, 'RTL body direction missing');

        return 'AR ok';
    });

    hpCheck('hidden lessons are unreachable by URL', function () use ($base, $guestJar, $slug, $hiddenLesson) {
        $response = hpHttp($base, $guestJar, 'GET', '/ar/courses/' . $slug . '/lesson/' . $hiddenLesson, null, ['Accept: text/html']);
        hpExpect($response['status'] === 404, 'hidden lesson status ' . $response['status']);
        hpExpect(strpos($response['body'], 'درس مخفي بمحتوى') === false, 'hidden lesson content served');

        return '404';
    });

    hpCheck('paid lesson content and media stay gated for guests', function () use ($base, $guestJar, $paidSlug, $paidLesson, $paidFile) {
        $lesson = hpHttp($base, $guestJar, 'GET', '/ar/courses/' . $paidSlug . '/lesson/' . $paidLesson, null, ['Accept: text/html']);
        hpExpect($lesson['status'] === 302, 'paid lesson status ' . $lesson['status']);
        hpExpect(strpos($lesson['body'], 'سر المدفوع') === false, 'paid content leaked');

        $media = hpHttp($base, $guestJar, 'GET', '/ar/media/lesson/' . $paidFile, null, ['Accept: image/webp']);
        hpExpect(in_array($media['status'], [403, 404], true), 'paid media status ' . $media['status']);

        return 'gated';
    });

    hpCheck('block endpoints require auth, CSRF and permission', function () use ($base, $slug, $freeLesson) {
        $guestJar = hpJar('gate-guest');
        $guest = hpHttp($base, $guestJar, 'GET', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/content/data', null);
        hpExpect($guest['status'] === 401, 'guest data status ' . $guest['status']);

        $studentJar = hpJar('gate-student');
        hpLogin($base, $studentJar, $GLOBALS['student']['email']);
        $student = hpHttp($base, $studentJar, 'GET', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/content/data', null);
        hpExpect(in_array($student['status'], [401, 403], true), 'student data status ' . $student['status']);

        $write = hpHttp($base, $studentJar, 'POST', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/lessons/' . $freeLesson . '/blocks', [
            'type' => 'text', 'body_ar' => 'ممنوع',
        ]);
        hpExpect(in_array($write['status'], [401, 403], true), 'student write status ' . $write['status']);

        $adminJar = hpJar('gate-admin');
        hpLogin($base, $adminJar, $GLOBALS['admin']['email']);
        $page = hpHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/content', null, ['Accept: text/html']);
        hpExpect($page['status'] === 200, 'admin content page ' . $page['status']);
        hpExpect(preg_match('/data-csrf="([a-f0-9]{64})"/', $page['body'], $match) === 1, 'csrf token missing');
        $token = $match[1];

        $noToken = hpHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/lessons/' . $freeLesson . '/blocks', [
            'type' => 'text', 'body_ar' => 'بدون رمز',
        ]);
        hpExpect($noToken['status'] === 419, 'missing CSRF status ' . $noToken['status']);

        $created = hpHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/lessons/' . $freeLesson . '/blocks', [
            '_token' => $token,
            'type' => 'text',
            'title_ar' => 'كتلة AJAX',
            'body_ar' => 'Created over HTTP',
            'is_visible' => '1',
        ]);
        hpExpect($created['status'] === 200, 'create status ' . $created['status']);
        $payload = json_decode($created['body'], true);
        hpExpect(is_array($payload) && ($payload['ok'] ?? null) === true, 'create payload ' . $created['body']);

        $data = hpHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/content/data', null);
        hpExpect($data['status'] === 200, 'admin data status ' . $data['status']);
        hpExpect(strpos($data['body'], 'Created over HTTP') !== false, 'created block missing from tree');

        return '401/403/419/200';
    });

    hpCheck('a meeting block is created over AJAX and joined from the public lesson', function () use ($base, $guestJar, $slug, $freeLesson) {
        $adminJar = hpJar('meeting-admin');
        hpLogin($base, $adminJar, $GLOBALS['admin']['email']);
        $page = hpHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/content', null, ['Accept: text/html']);
        hpExpect($page['status'] === 200, 'admin page ' . $page['status']);
        hpExpect(preg_match('/data-csrf="([a-f0-9]{64})"/', $page['body'], $match) === 1, 'csrf token missing');

        $zoomUrl = 'https://us02web.zoom.us/j/12345678901?pwd=AbCdEf';
        $created = hpHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/lessons/' . $freeLesson . '/blocks', [
            '_token' => $match[1],
            'type' => 'meeting',
            'title_ar' => 'جلسة مباشرة',
            'meeting_provider' => 'zoom',
            'meeting_url' => $zoomUrl,
            'is_visible' => '1',
        ]);
        hpExpect($created['status'] === 200, 'meeting create ' . $created['status'] . ' ' . $created['body']);
        $payload = json_decode($created['body'], true);
        hpExpect(is_array($payload) && ($payload['ok'] ?? null) === true, 'meeting create payload');

        $bad = hpHttp($base, $adminJar, 'POST', '/ar/admin/courses/' . (int) $GLOBALS['freeCourse'] . '/lessons/' . $freeLesson . '/blocks', [
            '_token' => $match[1],
            'type' => 'meeting',
            'meeting_provider' => 'meet',
            'meeting_url' => 'https://zoom.us/j/12345678901',
        ]);
        hpExpect($bad['status'] === 422, 'mismatched meeting status ' . $bad['status']);
        $badPayload = json_decode($bad['body'], true);
        hpExpect(is_array($badPayload) && isset($badPayload['error']['fields']['meeting_url']), 'meeting field error missing');

        $public = hpHttp($base, $guestJar, 'GET', '/ar/courses/' . $slug . '/lesson/' . $freeLesson, null, ['Accept: text/html']);
        hpExpect($public['status'] === 200, 'public lesson ' . $public['status']);
        hpExpect(strpos($public['body'], 'lesson-meeting') !== false, 'meeting card missing');
        hpExpect(strpos($public['body'], 'انضم للاجتماع') !== false, 'join button missing');
        hpExpect(strpos($public['body'], $zoomUrl) !== false, 'meeting url missing');
        hpExpect(strpos($public['body'], 'rel="noopener noreferrer"') !== false, 'meeting link not isolated');

        return '200 / 422 / rendered';
    });

    hpCheck('deleting a block removes it from the public lesson', function () use ($base, $guestJar, $slug, $freeLesson, $deleteTarget) {
        CourseBlocks::delete($GLOBALS['admin']['id'], (int) $GLOBALS['freeCourse'], $deleteTarget);

        $response = hpHttp($base, $guestJar, 'GET', '/ar/courses/' . $slug . '/lesson/' . $freeLesson, null, ['Accept: text/html']);
        hpExpect($response['status'] === 200, 'status ' . $response['status']);
        hpExpect(strpos($response['body'], 'قابل للحذف') === false, 'deleted block still rendered');

        return 'removed';
    });
} finally {
    if ($freeCourse > 0) {
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$freeCourse]);
    }

    if ($paidCourse > 0) {
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$paidCourse]);
    }

    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase10.http.%@novavix.test'");

    foreach ($createdFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$passed = 0;
$failed = 0;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'] . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo 'Result: ' . $passed . ' passed, ' . $failed . ' failed, ' . count($results) . ' total' . PHP_EOL;

exit($failed > 0 ? 1 : 0);
