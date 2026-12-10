<?php

declare(strict_types=1);

/**
 * Phase 15 — player 404 semantics, stale-slug resolution and curriculum safety.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/phase15-player.php
 *
 * Fixtures live in the isolated *_test database only and are removed.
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

if (!str_ends_with((string) DB::databaseName(), '_test')) {
    fwrite(STDERR, "Refusing to run Phase 15 HTTP tests outside a *_test database.\n");
    exit(1);
}

$results = [];
$jars = [];
$files = [];

function p15Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p15Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p15Http(string $base, string $jar, string $method, string $path, ?array $data = null, array $headers = ['Accept: text/html']): array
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
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
    }

    curl_setopt_array($ch, $options);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $raw, 'location' => $location];
}

function p15Jar(string $name): string
{
    global $jars;

    $jar = NV_BASE_PATH . '/storage/temp/phase15-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p15User(string $role, string $prefix): array
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    $email = $prefix . '.' . bin2hex(random_bytes(5)) . '@novavix.test';

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase15', 'Player', $email, password_hash('Password12345', PASSWORD_DEFAULT), 'active']
    );

    return ['id' => (int) DB::lastInsertId(), 'email' => $email];
}

function p15Session(int $userId): void
{
    $row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    $_SESSION['auth_user_id'] = $userId;
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at'] = time();
    $_SESSION['auth_last_seen'] = time();
}

function p15Image(int $courseId, int $lessonId, int $actorId, string $name): int
{
    global $files;

    $relative = 'courses/' . $courseId . '/blocks/' . $name;
    $absolute = CourseMedia::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $dir = dirname($absolute);

    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('cannot create media directory');
    }

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAEUlEQVR42mNk+M/AwMDAwAAAJgABWwH2GQAAAABJRU5ErkJggg==');
    file_put_contents($absolute, $png);
    $files[] = $absolute;

    DB::execute(
        'INSERT INTO nv_course_lesson_files
            (course_id, lesson_id, kind, original_name, path, mime, size_bytes, width, height, state, sort_order, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$courseId, $lessonId, 'image', $name, $relative, 'image/png', strlen($png), 2, 1, 'ready', 0, $actorId]
    );

    return (int) DB::lastInsertId();
}

function p15Course(array $admin, string $title, string $slug, bool $free): int
{
    $id = $admin['id'] ?? 0;
    $payload = [
        'title_ar' => $title,
        'title_en' => $title,
        'slug' => $slug,
        'summary_ar' => 'ملخص',
        'summary_en' => 'Summary',
        'description_ar' => 'وصف',
        'description_en' => 'Description',
        'level' => 'beginner',
        'duration' => '1 hour',
        'price' => $free ? '' : '250',
        'discount_price' => '',
        'is_free' => $free ? '1' : '0',
        'status' => 'published',
    ];

    $result = AdminCourses::create((int) $id, $payload);
    p15Expect(($result['ok'] ?? false) === true, 'course create: ' . json_encode($result));

    return (int) $result['id'];
}

function p15Section(int $adminId, int $courseId): int
{
    $section = AdminCourseContent::createSection($adminId, $courseId, [
        'title_ar' => 'القسم', 'title_en' => 'Section', 'summary_ar' => '', 'summary_en' => '',
    ]);
    p15Expect(($section['ok'] ?? false) === true, 'section create: ' . json_encode($section));

    return (int) $section['id'];
}

function p15Lesson(int $adminId, int $courseId, int $sectionId, string $title, bool $free, bool $visible = true): int
{
    $lesson = AdminCourseContent::createLesson($adminId, $courseId, $sectionId, [
        'title_ar' => $title,
        'title_en' => $title,
        'description_ar' => 'وصف ' . $title,
        'description_en' => 'Description ' . $title,
        'content' => '<p>' . $title . ' content</p>',
        'content_type' => 'text',
        'duration_seconds' => '300',
        'is_free' => $free ? '1' : '0',
        'is_visible' => $visible ? '1' : '0',
    ]);
    p15Expect(($lesson['ok'] ?? false) === true, 'lesson create: ' . json_encode($lesson));

    return (int) $lesson['id'];
}

$suffix = bin2hex(random_bytes(5));
$freeSlug = 'p15-free-' . $suffix;
$paidSlug = 'p15-paid-' . $suffix;
$draftSlug = 'p15-draft-' . $suffix;
$deletedSlug = 'p15-deleted-' . $suffix;
$missingSlug = 'p15-missing-' . $suffix;

$admin = p15User('admin', 'phase15.player.admin');
p15Session($admin['id']);
$courses = [];
$secretText = 'PAID-SECRET-' . $suffix;

try {
    $freeCourse = p15Course($admin, 'Phase 15 free', $freeSlug, true);
    $courses[] = $freeCourse;
    $freeSection = p15Section($admin['id'], $freeCourse);
    $freeLesson = p15Lesson($admin['id'], $freeCourse, $freeSection, 'Visible first', true);
    $freeNext = p15Lesson($admin['id'], $freeCourse, $freeSection, 'Visible second', true);
    $hiddenLesson = p15Lesson($admin['id'], $freeCourse, $freeSection, 'Hidden lesson', true, false);

    $deletedCourse = p15Course($admin, 'Phase 15 deleted', $deletedSlug, true);
    $courses[] = $deletedCourse;
    $deletedSection = p15Section($admin['id'], $deletedCourse);
    $deletedLesson = p15Lesson($admin['id'], $deletedCourse, $deletedSection, 'Deleted lesson', true);

    $paidCourse = p15Course($admin, 'Phase 15 paid', $paidSlug, false);
    $courses[] = $paidCourse;
    $paidSection = p15Section($admin['id'], $paidCourse);
    $previewLesson = p15Lesson($admin['id'], $paidCourse, $paidSection, 'Preview lesson', true);
    $paidLesson = p15Lesson($admin['id'], $paidCourse, $paidSection, 'Paid lesson', false);
    $paidImage = p15Image($paidCourse, $paidLesson, $admin['id'], 'paid-' . $suffix . '.png');

    $secret = CourseBlocks::create($admin['id'], $paidCourse, $paidLesson, [
        'type' => 'text',
        'title_ar' => 'محتوى خاص',
        'title_en' => 'Private content',
        'body_ar' => $secretText,
        'body_en' => $secretText,
    ]);
    p15Expect(($secret['ok'] ?? false) === true, 'secret block create');

    $draft = AdminCourses::create($admin['id'], [
        'title_ar' => 'Phase 15 draft',
        'title_en' => 'Phase 15 draft',
        'slug' => $draftSlug,
        'summary_ar' => 'ملخص',
        'summary_en' => 'Summary',
        'description_ar' => 'وصف',
        'description_en' => 'Description',
        'level' => 'beginner',
        'duration' => '1 hour',
        'price' => '',
        'is_free' => '1',
        'status' => 'draft',
    ]);
    p15Expect(($draft['ok'] ?? false) === true, 'draft course create');
    $courses[] = (int) $draft['id'];
    $draftSection = p15Section($admin['id'], (int) $draft['id']);
    $draftLesson = p15Lesson($admin['id'], (int) $draft['id'], $draftSection, 'Draft lesson', true);

    $guestJar = p15Jar('guest');

    p15Check('visible free lesson returns 200', function () use ($base, $guestJar, $freeSlug, $freeLesson) {
        $response = p15Http($base, $guestJar, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson);
        p15Expect($response['status'] === 200, 'status ' . $response['status']);
        p15Expect(strpos($response['body'], 'data-lesson-player') !== false, 'player root missing');
        p15Expect(strpos($response['body'], 'data-player-curriculum') !== false, 'curriculum missing');
        p15Expect(strpos($response['body'], 'Visible second') !== false, 'curriculum title missing');

        return '200 + curriculum';
    });

    p15Check('stale course slug with a visible lesson redirects to the canonical course', function () use ($base, $guestJar, $freeSlug, $freeLesson) {
        $response = p15Http($base, $guestJar, 'GET', '/en/courses/p15-stale-' . bin2hex(random_bytes(3)) . '?lesson=' . $freeLesson);
        p15Expect($response['status'] === 301, 'status ' . $response['status']);
        $location = (string) ($response['headers']['location'][0] ?? '');
        p15Expect(strpos($location, '/en/courses/' . $freeSlug . '?lesson=' . $freeLesson) !== false, 'location ' . $location);

        return '301 canonical course';
    });

    p15Check('stale player slug redirects to the canonical lesson URL', function () use ($base, $guestJar, $freeSlug, $freeNext) {
        $response = p15Http($base, $guestJar, 'GET', '/en/courses/p15-stale-' . bin2hex(random_bytes(3)) . '/lesson/' . $freeNext);
        p15Expect($response['status'] === 301, 'status ' . $response['status']);
        $location = (string) ($response['headers']['location'][0] ?? '');
        p15Expect(strpos($location, '/en/courses/' . $freeSlug . '/lesson/' . $freeNext) !== false, 'location ' . $location);

        return '301 canonical lesson';
    });

    p15Check('invalid, hidden and draft lessons keep real 404 responses', function () use ($base, $guestJar, $freeSlug, $draftSlug, $hiddenLesson, $draftLesson) {
        $missing = p15Http($base, $guestJar, 'GET', '/en/courses/' . $freeSlug . '/lesson/999999999');
        p15Expect($missing['status'] === 404, 'missing status ' . $missing['status']);

        $hidden = p15Http($base, $guestJar, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $hiddenLesson);
        p15Expect($hidden['status'] === 404, 'hidden status ' . $hidden['status']);
        p15Expect(strpos($hidden['body'], 'Hidden lesson content') === false, 'hidden content leaked');

        $draft = p15Http($base, $guestJar, 'GET', '/en/courses/' . $draftSlug . '/lesson/' . $draftLesson);
        p15Expect($draft['status'] === 404, 'draft status ' . $draft['status']);
        p15Expect(strpos($draft['body'], 'Draft lesson content') === false, 'draft content leaked');

        return '404 x3';
    });

    p15Check('a lesson deleted after being published stops playing with 404', function () use ($base, $guestJar, $deletedSlug, $deletedLesson, $deletedCourse, $admin) {
        $path = '/en/courses/' . $deletedSlug . '/lesson/' . $deletedLesson;
        $before = p15Http($base, $guestJar, 'GET', $path);
        p15Expect($before['status'] === 200, 'published status ' . $before['status']);
        p15Expect(strpos($before['body'], 'Deleted lesson content') !== false, 'published content missing');

        $deleted = AdminCourseContent::deleteLesson((int) $admin['id'], $deletedCourse, $deletedLesson);
        p15Expect(($deleted['ok'] ?? false) === true, 'delete failed: ' . json_encode($deleted));

        $after = p15Http($base, $guestJar, 'GET', $path);
        p15Expect($after['status'] === 404, 'deleted status ' . $after['status']);
        p15Expect(strpos($after['body'], 'Deleted lesson content') === false, 'deleted content leaked');

        return '200 before, 404 after delete';
    });

    p15Check('unknown course slug without a lesson stays 404', function () use ($base, $guestJar, $missingSlug) {
        $response = p15Http($base, $guestJar, 'GET', '/en/courses/' . $missingSlug);
        p15Expect($response['status'] === 404, 'status ' . $response['status']);

        return '404 no fallback-to-home';
    });

    p15Check('missing course page redirects to the canonical course for a visible lesson', function () use ($base, $guestJar, $freeSlug, $freeNext, $missingSlug) {
        $response = p15Http($base, $guestJar, 'GET', '/en/courses/' . $missingSlug . '?lesson=' . $freeNext);
        p15Expect($response['status'] === 301, 'status ' . $response['status']);
        $location = (string) ($response['headers']['location'][0] ?? '');
        p15Expect(strpos($location, '/en/courses/' . $freeSlug) !== false, 'location ' . $location);

        return '301';
    });

    p15Check('paid lesson and its private file stay gated for guests', function () use ($base, $guestJar, $paidSlug, $paidLesson, $paidImage, $secretText) {
        $lesson = p15Http($base, $guestJar, 'GET', '/en/courses/' . $paidSlug . '/lesson/' . $paidLesson);
        p15Expect($lesson['status'] === 302, 'lesson status ' . $lesson['status']);
        p15Expect(strpos($lesson['body'], $secretText) === false, 'paid content leaked');

        $media = p15Http($base, $guestJar, 'GET', '/en/media/lesson/' . $paidImage, null, ['Accept: image/png']);
        p15Expect(in_array($media['status'], [403, 404], true), 'media status ' . $media['status']);

        return '302 + media ' . $media['status'];
    });

    p15Check('guest preview curriculum marks the paid lesson locked without leaking content', function () use ($base, $guestJar, $paidSlug, $paidLesson, $previewLesson, $secretText, $paidImage) {
        $response = p15Http($base, $guestJar, 'GET', '/en/courses/' . $paidSlug . '/lesson/' . $previewLesson);
        p15Expect($response['status'] === 200, 'status ' . $response['status']);
        $body = $response['body'];

        p15Expect(strpos($body, 'is-current') !== false, 'current lesson state missing');
        p15Expect(strpos($body, 'is-locked') !== false, 'locked lesson state missing');
        p15Expect(strpos($body, $secretText) === false, 'locked lesson content leaked');
        p15Expect(strpos($body, '/media/lesson/' . $paidImage) === false, 'locked lesson file URL leaked');
        p15Expect(strpos($body, '?lesson=' . $paidLesson) !== false, 'locked curriculum link should point at the course page');
        p15Expect(strpos($body, '/lesson/' . $paidLesson) === false, 'locked curriculum link must not be a player URL');

        return 'locked metadata only';
    });

    p15Check('guest preview never auto-advances into a locked lesson', function () use ($base, $guestJar, $paidSlug, $previewLesson) {
        $response = p15Http($base, $guestJar, 'GET', '/en/courses/' . $paidSlug . '/lesson/' . $previewLesson);
        p15Expect($response['status'] === 200, 'status ' . $response['status']);
        $body = $response['body'];
        p15Expect(preg_match('/data-next-url=""/', $body) === 1, 'next URL must be empty when the next lesson is locked');
        p15Expect(substr_count($body, 'data-primary-media') === 0, 'preview without blocks should not expose paid primary media');

        return 'no next URL';
    });

    p15Check('player previous and next links use canonical lesson URLs', function () use ($base, $guestJar, $freeSlug, $freeLesson, $freeNext) {
        $first = p15Http($base, $guestJar, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson);
        p15Expect($first['status'] === 200, 'first status ' . $first['status']);

        $getSteps = static function (string $html): array {
            $document = new DOMDocument();
            @$document->loadHTML($html);
            $xpath = new DOMXPath($document);
            $steps = [];
            foreach ($xpath->query('//nav[contains(@class,"course-player-nav")]//a[contains(@class,"course-player-step")]') as $link) {
                $steps[] = [
                    'href' => $link->getAttribute('href'),
                    'label' => trim((string) $link->textContent),
                ];
            }

            return $steps;
        };

        $steps = $getSteps($first['body']);
        p15Expect(count($steps) === 1, 'first lesson steps ' . json_encode($steps));
        p15Expect(str_ends_with((string) $steps[0]['href'], '/lesson/' . $freeNext), 'next href ' . $steps[0]['href']);
        p15Expect(strpos((string) $steps[0]['label'], 'Next lesson') !== false, 'next label missing');

        $second = p15Http($base, $guestJar, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeNext);
        p15Expect($second['status'] === 200, 'second status ' . $second['status']);
        $steps = $getSteps($second['body']);
        p15Expect(count($steps) === 1, 'second lesson steps ' . json_encode($steps));
        p15Expect(str_ends_with((string) $steps[0]['href'], '/lesson/' . $freeLesson), 'previous href ' . $steps[0]['href']);
        p15Expect(strpos((string) $steps[0]['label'], 'Previous lesson') !== false, 'previous label missing');

        return 'next/previous canonical';
    });

    p15Check('canonical redirects terminate without a loop or homepage fallback', function () use ($base, $guestJar, $freeSlug, $freeNext) {
        $stale = '/en/courses/p15-loop-' . bin2hex(random_bytes(3)) . '/lesson/' . $freeNext;
        $first = p15Http($base, $guestJar, 'GET', $stale);
        p15Expect($first['status'] === 301, 'stale status ' . $first['status']);
        p15Expect($first['location'] !== '', 'redirect Location missing');
        p15Expect(parse_url($first['location'], PHP_URL_PATH) !== $stale, 'redirect points at itself');

        $targetPath = (string) parse_url($first['location'], PHP_URL_PATH);
        $second = p15Http($base, $guestJar, 'GET', $targetPath);
        p15Expect($second['status'] === 200, 'canonical status ' . $second['status']);
        p15Expect($second['location'] === '', 'canonical URL redirected again');
        p15Expect(strpos($second['body'], 'data-lesson-player') !== false, 'canonical page is not the player');
        p15Expect(strpos($targetPath, '/courses/' . $freeSlug . '/lesson/' . $freeNext) !== false, 'unexpected target ' . $targetPath);

        return 'single hop to player';
    });

    p15Check('progress AJAX endpoints answer JSON without HTML redirects', function () use ($base, $guestJar, $freeLesson) {
        foreach (['position' => ['position' => '5'], 'complete' => ['completed' => '1']] as $action => $payload) {
            $response = p15Http(
                $base,
                $guestJar,
                'POST',
                '/en/student/lessons/' . $freeLesson . '/' . $action,
                $payload,
                ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']
            );
            p15Expect($response['status'] === 401, $action . ' status ' . $response['status']);
            p15Expect($response['location'] === '', $action . ' redirected');
            p15Expect(strpos($response['body'], '<html') === false, $action . ' returned HTML');
            $json = json_decode($response['body'], true);
            p15Expect(is_array($json) && ($json['ok'] ?? null) === false, $action . ' is not a JSON error');
        }

        return '401 JSON for position + complete';
    });

} finally {
    foreach (array_unique($courses) as $courseId) {
        if ($courseId > 0) {
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
        }
    }

    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase15.player.%@novavix.test'");

    foreach ($files as $file) {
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
echo 'Phase 15 player HTTP: ' . $passed . ' passed, ' . $failed . ' failed.' . PHP_EOL;

exit($failed > 0 ? 1 : 0);
