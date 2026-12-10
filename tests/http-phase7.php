<?php

declare(strict_types=1);

/**
 * Phase 7 — HTTP tests for enrollment, the student dashboard, my courses,
 * the profile and the lesson-progress endpoints.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase7.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase7.http.* e-mail prefix and p7http- slug prefix and are removed
 * afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$base = rtrim((string) Config::get('app.url', ''), '');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];
/** @var array<int, string> $jars */
$jars = [];

$suffix    = bin2hex(random_bytes(6));
$slugBase  = 'p7http-' . $suffix . '-';
$emailBase = 'phase7.http.' . $suffix . '.';
$password  = 'Phase7Http12345';

function p7hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p7hExpect(bool $condition, string $message): void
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
function p7hHttp(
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

function p7hHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function p7hJson(array $response, string $label): array
{
    $type = p7hHeader($response, 'content-type');
    p7hExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    p7hExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function p7hPrivate(array $response, string $label): void
{
    $cache = strtolower(p7hHeader($response, 'cache-control'));
    p7hExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' cache: ' . $cache);

    $robots = strtolower(p7hHeader($response, 'x-robots-tag'));
    p7hExpect(str_contains($robots, 'noindex'), $label . ' robots: ' . $robots);
}

function p7hNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version'] as $needle) {
        p7hExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function p7hToken(string $body, string $label = 'page'): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    if (preg_match('/data-csrf="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException($label . ' CSRF token not found');
}

function p7hLogin(string $base, string $jar, string $email, string $password, string $locale = 'en'): void
{
    @unlink($jar);

    $form = p7hHttp($base, $jar, 'GET', '/' . $locale . '/login');
    p7hExpect($form['status'] === 200, 'login page ' . $form['status']);

    $token = p7hToken($form['body'], 'login');

    $login = p7hHttp($base, $jar, 'POST', '/' . $locale . '/login', [
        '_token'   => $token,
        'email'    => $email,
        'password' => $password,
    ]);

    p7hExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
    p7hExpect(
        str_contains(p7hHeader($login, 'location'), '/' . $locale . '/student'),
        'student login did not land on the dashboard: ' . p7hHeader($login, 'location')
    );
}

function p7hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase7-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p7hRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p7hExpect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function p7hUser(int $roleId, string $first, string $last, string $email, string $password): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash($password, PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

/**
 * @return array{id: int, section: int, lessons: array<int, int>}
 */
function p7hCourse(string $slug, bool $free, string $status, int $lessonCount): array
{
    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
             level, duration, price, is_free, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            'كورس ' . $slug, 'Course ' . $slug, $slug,
            'ملخص ' . $slug, 'Summary ' . $slug,
            'وصف ' . $slug, 'Description ' . $slug,
            'beginner', '2 hours', $free ? null : 199.00, $free ? 1 : 0, $status,
        ]
    );
    $courseId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order) VALUES (?, ?, ?, ?)',
        [$courseId, 'القسم', 'Section', 0]
    );
    $sectionId = DB::lastInsertId();

    $lessons = [];

    for ($i = 1; $i <= $lessonCount; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons
                (course_id, section_id, title_ar, title_en, content_type, duration_seconds, is_visible, is_free)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$courseId, $sectionId, 'درس ' . $i . ' ' . $slug, 'Lesson ' . $i . ' ' . $slug, 'text', 600, 1, 1]
        );
        $lessons[] = DB::lastInsertId();
    }

    return ['id' => $courseId, 'section' => $sectionId, 'lessons' => $lessons];
}

// ----------------------------------------------------------------- fixtures

$studentRole = p7hRoleId('student');

$studentA = p7hUser($studentRole, 'Nour', 'Saleh', $emailBase . 'a@novavix.test', $password);
$studentB = p7hUser($studentRole, 'Rami', 'Fouad', $emailBase . 'b@novavix.test', $password);

$courseIds = [];

try {
    $free  = p7hCourse($slugBase . 'free', true, 'published', 2);
    $paid  = p7hCourse($slugBase . 'paid', false, 'published', 1);
    $draft = p7hCourse($slugBase . 'draft', true, 'draft', 1);

    $courseIds = [$free['id'], $paid['id'], $draft['id']];

    $freeSlug = $slugBase . 'free';
    $freeLesson1 = $free['lessons'][0];
    $freeLesson2 = $free['lessons'][1];

    // ------------------------------------------------------------- guests

    p7hCheck('guests are redirected from the student dashboard to login', function () use ($base) {
        $jar      = p7hJar('guest');
        $response = p7hHttp($base, $jar, 'GET', '/en/student');

        p7hExpect($response['status'] === 302, 'status ' . $response['status']);
        p7hExpect(str_contains(p7hHeader($response, 'location'), '/en/login'), 'location ' . p7hHeader($response, 'location'));

        return 'redirected';
    });

    p7hCheck('guests can still watch a free lesson but get no tracking', function () use ($base, $freeSlug, $freeLesson1) {
        $jar      = p7hJar('guest-player');
        $response = p7hHttp($base, $jar, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson1);

        p7hExpect($response['status'] === 200, 'status ' . $response['status']);
        p7hNoLeak($response['body'], 'guest player');
        p7hPrivate($response, 'guest player');

        p7hExpect(str_contains($response['body'], 'data-lesson-player'), 'player marker missing');
        p7hExpect(str_contains($response['body'], 'data-enrolled="0"'), 'guest should not be enrolled');
        p7hExpect(str_contains($response['body'], 'data-lesson-callout'), 'guest callout missing');
        p7hExpect(str_contains($response['body'], 'student/lessons/' . $freeLesson1 . '/complete') === false, 'guest got a complete URL');
        p7hExpect(str_contains($response['body'], 'enablejsapi=1') === false, 'guest iframe should not enable tracking');
        p7hExpect(str_contains($response['body'], 'assets/js/lesson-player.js'), 'player script missing');

        return 'no tracking';
    });

    p7hCheck('an unknown lesson id answers 404 without a server error', function () use ($base, $freeSlug) {
        $jar      = p7hJar('guest-missing-lesson');
        $response = p7hHttp($base, $jar, 'GET', '/en/courses/' . $freeSlug . '/lesson/999999');

        p7hExpect(in_array($response['status'], [403, 404], true), 'status ' . $response['status']);
        p7hNoLeak($response['body'], 'missing lesson');

        return '404';
    });

    p7hCheck('guest progress endpoints answer JSON 401 (never a redirect)', function () use ($base, $freeLesson1) {
        $jar = p7hJar('guest-api');
        $response = p7hHttp($base, $jar, 'POST', '/en/student/lessons/' . $freeLesson1 . '/complete', [
            'completed' => '1',
            '_token'    => str_repeat('a', 64),
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p7hExpect($response['status'] === 401, 'status ' . $response['status']);

        $json = p7hJson($response, 'guest complete');
        p7hExpect(($json['ok'] ?? null) === false, 'guest complete not an error');
        p7hExpect((string) ($json['error']['code'] ?? '') === 'guest', 'error code ' . ($json['error']['code'] ?? ''));

        return '401 JSON';
    });

    // ------------------------------------------------------------- enrollment

    $jarA = p7hJar('student-a');

    p7hCheck('a student logs in and lands on the empty dashboard', function () use ($base, $jarA, $emailBase, $password) {
        p7hLogin($base, $jarA, $emailBase . 'a@novavix.test', $password);

        $response = p7hHttp($base, $jarA, 'GET', '/en/student');
        p7hExpect($response['status'] === 200, 'dashboard status ' . $response['status']);
        p7hPrivate($response, 'dashboard');
        p7hNoLeak($response['body'], 'dashboard');

        p7hExpect(str_contains($response['body'], 'student-empty'), 'empty state missing');
        p7hExpect(str_contains($response['body'], 'data-course-filters') === false, 'filters should not render when empty');
        p7hExpect(str_contains($response['body'], '/en/courses'), 'explore link missing');
        p7hExpect(str_contains($response['body'], 'Nour'), 'student name missing');

        return 'empty dashboard';
    });

    p7hCheck('the course page offers the enroll form to a signed-in guest of the course', function () use ($base, $jarA, $freeSlug, $emailBase) {
        $response = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug);
        p7hExpect($response['status'] === 200, 'course status ' . $response['status']);

        p7hExpect(str_contains($response['body'], 'data-enroll-form'), 'enroll form missing');
        p7hExpect(str_contains($response['body'], '/en/student/enroll'), 'enroll action missing');
        p7hExpect(str_contains($response['body'], 'name="slug" value="' . $freeSlug . '"'), 'slug field missing');
        p7hExpect(str_contains($response['body'], 'student.course_detail.enroll') === false, 'raw translation key leaked');

        return 'form ok';
    });

    p7hCheck('enrolling through the form redirects back to the course with a flash', function () use ($base, $jarA, $freeSlug, $emailBase) {
        $form = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug);
        $token = p7hToken($form['body'], 'course enroll');

        $response = p7hHttp($base, $jarA, 'POST', '/en/student/enroll', [
            '_token' => $token,
            'slug'   => $freeSlug,
        ]);

        p7hExpect($response['status'] === 302, 'enroll status ' . $response['status']);
        p7hExpect(str_contains(p7hHeader($response, 'location'), '/en/courses/' . $freeSlug), 'redirect ' . p7hHeader($response, 'location'));

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments e
             INNER JOIN nv_courses c ON c.id = e.course_id
             WHERE e.user_id = (SELECT id FROM nv_users WHERE email = ?) AND c.slug = ?',
            [$emailBase . 'a@novavix.test', $freeSlug]
        );
        p7hExpect($count === 1, 'enrollment rows ' . $count);

        return 'enrolled';
    });

    p7hCheck('duplicate enrollment stays one row and is reported as already', function () use ($base, $jarA, $freeSlug, $freeLesson1, $emailBase) {
        $player = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson1);
        p7hExpect(preg_match('/data-csrf="([a-f0-9]{64})"/', $player['body'], $match) === 1, 'player token missing');

        $response = p7hHttp($base, $jarA, 'POST', '/en/student/enroll', [
            '_token' => $match[1],
            'slug'   => $freeSlug,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p7hExpect($response['status'] === 200, 'duplicate status ' . $response['status']);
        $json = p7hJson($response, 'duplicate enroll');
        p7hExpect(($json['ok'] ?? null) === true, 'duplicate not ok');
        p7hExpect(($json['data']['already'] ?? null) === true, 'already flag missing');

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments e
             INNER JOIN nv_courses c ON c.id = e.course_id
             WHERE e.user_id = (SELECT id FROM nv_users WHERE email = ?) AND c.slug = ?',
            [$emailBase . 'a@novavix.test', $freeSlug]
        );
        p7hExpect($count === 1, 'duplicate created a second row');

        return 'already';
    });

    p7hCheck('paid and draft courses are rejected server-side even over AJAX', function () use ($base, $jarA, $slugBase, $freeSlug, $freeLesson1, $emailBase) {
        $player = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson1);
        p7hExpect(preg_match('/data-csrf="([a-f0-9]{64})"/', $player['body'], $match) === 1, 'player token missing');
        $token = $match[1];

        $paid = p7hHttp($base, $jarA, 'POST', '/en/student/enroll', [
            '_token' => $token,
            'slug'   => $slugBase . 'paid',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p7hExpect($paid['status'] === 422, 'paid status ' . $paid['status']);
        $paidJson = p7hJson($paid, 'paid enroll');
        p7hExpect((string) ($paidJson['error']['code'] ?? '') === 'payment_required', 'paid code ' . ($paidJson['error']['code'] ?? ''));

        $draft = p7hHttp($base, $jarA, 'POST', '/en/student/enroll', [
            '_token' => $token,
            'slug'   => $slugBase . 'draft',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p7hExpect($draft['status'] === 422, 'draft status ' . $draft['status']);
        $draftJson = p7hJson($draft, 'draft enroll');
        p7hExpect((string) ($draftJson['error']['code'] ?? '') === 'not_available', 'draft code ' . ($draftJson['error']['code'] ?? ''));

        $rows = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments e
             INNER JOIN nv_courses c ON c.id = e.course_id
             WHERE e.user_id = (SELECT id FROM nv_users WHERE email = ?)
               AND c.slug IN (?, ?)',
            [$emailBase . 'a@novavix.test', $slugBase . 'paid', $slugBase . 'draft']
        );
        p7hExpect($rows === 0, 'paid/draft enrollment rows exist');

        return 'rejected';
    });

    p7hCheck('My Courses lists the course with progress and filters', function () use ($base, $jarA, $slugBase) {
        $response = p7hHttp($base, $jarA, 'GET', '/en/student/courses');
        p7hExpect($response['status'] === 200, 'status ' . $response['status']);
        p7hPrivate($response, 'my courses');
        p7hNoLeak($response['body'], 'my courses');

        p7hExpect(str_contains($response['body'], 'data-course-list'), 'list missing');
        p7hExpect(str_contains($response['body'], 'data-course-filters'), 'filters missing');
        p7hExpect(str_contains($response['body'], 'data-status="not_started"'), 'status missing');
        p7hExpect(str_contains($response['body'], 'Course ' . $slugBase . 'free'), 'title missing');
        p7hExpect(str_contains($response['body'], 'assets/js/student.js'), 'student script missing');
        p7hExpect(str_contains($response['body'], 'role="progressbar"'), 'progress bar missing');

        return 'listed';
    });

    // ------------------------------------------------------------- player

    p7hCheck('the enrolled player exposes progress, completion and resume data', function () use ($base, $jarA, $freeSlug, $freeLesson1, $emailBase) {
        $response = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson1);
        p7hExpect($response['status'] === 200, 'status ' . $response['status']);
        p7hPrivate($response, 'player');
        p7hNoLeak($response['body'], 'player');

        foreach ([
            'data-enrolled="1"',
            'data-complete-url="' . $base . '/en/student/lessons/' . $freeLesson1 . '/complete"',
            'data-position-url="' . $base . '/en/student/lessons/' . $freeLesson1 . '/position"',
            'data-csrf="',
            'data-lesson-progress',
            'data-lesson-complete',
            'data-lesson-complete-label',
            'aria-live="polite"',
        ] as $marker) {
            p7hExpect(str_contains($response['body'], $marker), 'missing ' . $marker);
        }

        p7hExpect(str_contains($response['body'], 'data-lesson-callout') === false, 'enrolled player shows a callout');

        return 'tracking UI';
    });

    p7hCheck('completing a lesson updates progress and the dashboard', function () use ($base, $jarA, $freeSlug, $freeLesson1, $emailBase) {
        $player = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson1);
        p7hExpect(preg_match('/data-csrf="([a-f0-9]{64})"/', $player['body'], $match) === 1, 'player token missing');

        $response = p7hHttp($base, $jarA, 'POST', '/en/student/lessons/' . $freeLesson1 . '/complete', [
            '_token'    => $match[1],
            'completed' => '1',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p7hExpect($response['status'] === 200, 'complete status ' . $response['status']);
        p7hPrivate($response, 'complete');
        $json = p7hJson($response, 'complete');
        p7hExpect(($json['ok'] ?? null) === true, 'complete not ok');
        p7hExpect(($json['data']['completed'] ?? null) === true, 'completed flag');
        p7hExpect((int) ($json['data']['progress']['completed'] ?? -1) === 1, 'completed count');
        p7hExpect((int) ($json['data']['progress']['percent'] ?? -1) === 50, 'percent ' . ($json['data']['progress']['percent'] ?? ''));

        $dashboard = p7hHttp($base, $jarA, 'GET', '/en/student');
        p7hExpect(str_contains($dashboard['body'], '>50<') || str_contains($dashboard['body'], '50%'), 'dashboard percent not updated');
        p7hExpect(str_contains($dashboard['body'], 'student-stats'), 'stats missing');

        return '50%';
    });

    p7hCheck('uncompleting a lesson clears the mark', function () use ($base, $jarA, $freeSlug, $freeLesson1, $emailBase) {
        $player = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson1);
        p7hExpect(preg_match('/data-csrf="([a-f0-9]{64})"/', $player['body'], $match) === 1, 'player token missing');

        $response = p7hHttp($base, $jarA, 'POST', '/en/student/lessons/' . $freeLesson1 . '/complete', [
            '_token'    => $match[1],
            'completed' => '0',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        $json = p7hJson($response, 'uncomplete');
        p7hExpect(($json['data']['completed'] ?? null) === false, 'still completed');
        p7hExpect((int) ($json['data']['progress']['completed'] ?? -1) === 0, 'count not cleared');

        return 'cleared';
    });

    p7hCheck('video positions are saved, validated and clamped', function () use ($base, $jarA, $freeSlug, $freeLesson1, $emailBase) {
        $player = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson1);
        p7hExpect(preg_match('/data-csrf="([a-f0-9]{64})"/', $player['body'], $match) === 1, 'player token missing');
        $token = $match[1];

        $ok = p7hHttp($base, $jarA, 'POST', '/en/student/lessons/' . $freeLesson1 . '/position', [
            '_token'   => $token,
            'position' => '125',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p7hExpect($ok['status'] === 200, 'position status ' . $ok['status']);
        $okJson = p7hJson($ok, 'position');
        p7hExpect((int) ($okJson['data']['position'] ?? -1) === 125, 'position ' . ($okJson['data']['position'] ?? ''));

        $clamped = p7hHttp($base, $jarA, 'POST', '/en/student/lessons/' . $freeLesson1 . '/position', [
            '_token'   => $token,
            'position' => '5000',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        $clampedJson = p7hJson($clamped, 'clamped position');
        p7hExpect((int) ($clampedJson['data']['position'] ?? -1) === 600, 'not clamped: ' . ($clampedJson['data']['position'] ?? ''));

        $bad = p7hHttp($base, $jarA, 'POST', '/en/student/lessons/' . $freeLesson1 . '/position', [
            '_token'   => $token,
            'position' => '-3',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p7hExpect($bad['status'] === 422, 'bad position status ' . $bad['status']);
        $badJson = p7hJson($bad, 'bad position');
        p7hExpect((string) ($badJson['error']['code'] ?? '') === 'position', 'bad code ' . ($badJson['error']['code'] ?? ''));

        $reopen = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson1);
        p7hExpect(str_contains($reopen['body'], 'data-position="600"'), 'resume position not restored into the player');

        return '125 → 600 clamp';
    });

    p7hCheck('opening a different lesson never completes it', function () use ($base, $jarA, $freeSlug, $freeLesson2, $emailBase) {
        $open = p7hHttp($base, $jarA, 'GET', '/en/courses/' . $freeSlug . '/lesson/' . $freeLesson2);
        p7hExpect($open['status'] === 200, 'status ' . $open['status']);

        $row = DB::fetch(
            'SELECT position_seconds, completed_at FROM nv_lesson_progress p
             INNER JOIN nv_users u ON u.id = p.user_id
             WHERE u.email = ? AND p.lesson_id = ?',
            [$emailBase . 'a@novavix.test', $freeLesson2]
        );

        p7hExpect($row === null, 'opening created a progress row');
        p7hExpect(str_contains($open['body'], 'data-completed="0"'), 'already flagged completed');

        return 'no row';
    });

    p7hCheck('a missing CSRF token on AJAX is a JSON 419', function () use ($base, $jarA, $freeLesson1) {
        $response = p7hHttp($base, $jarA, 'POST', '/en/student/lessons/' . $freeLesson1 . '/complete', [
            'completed' => '1',
            '_token'    => 'deadbeef',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p7hExpect($response['status'] === 419, 'status ' . $response['status']);
        $json = p7hJson($response, 'csrf');
        p7hExpect((string) ($json['error']['code'] ?? '') === 'csrf', 'code ' . ($json['error']['code'] ?? ''));

        return '419 JSON';
    });

    // ------------------------------------------------------------- isolation

    p7hCheck('another student sees none of the first student data', function () use ($base, $slugBase, $emailBase, $password) {
        $jarB = p7hJar('student-b');
        p7hLogin($base, $jarB, $emailBase . 'b@novavix.test', $password);

        $dashboard = p7hHttp($base, $jarB, 'GET', '/en/student');
        p7hExpect($dashboard['status'] === 200, 'status ' . $dashboard['status']);
        p7hExpect(str_contains($dashboard['body'], 'student-empty'), 'second student is not empty');
        p7hExpect(str_contains($dashboard['body'], 'Course ' . $slugBase . 'free') === false, 'leaked first student course');

        $courses = p7hHttp($base, $jarB, 'GET', '/en/student/courses');
        p7hExpect(str_contains($courses['body'], 'Course ' . $slugBase . 'free') === false, 'leaked course in my courses');

        return 'isolated';
    });

    // ------------------------------------------------------------- profile

    p7hCheck('the profile page loads and saves name, phone and bio', function () use ($base, $jarA, $emailBase) {
        $page = p7hHttp($base, $jarA, 'GET', '/en/student/profile');
        p7hExpect($page['status'] === 200, 'profile status ' . $page['status']);
        p7hPrivate($page, 'profile');
        p7hNoLeak($page['body'], 'profile');
        p7hExpect(str_contains($page['body'], 'student-profile-grid'), 'profile grid missing');

        $token = p7hToken($page['body'], 'profile');

        $save = p7hHttp($base, $jarA, 'POST', '/en/student/profile', [
            '_token'     => $token,
            'first_name' => 'Nour',
            'last_name'  => 'Saleh',
            'phone'      => '+201000000001',
            'bio'        => 'Phase seven bio',
        ]);

        p7hExpect($save['status'] === 302, 'save status ' . $save['status']);

        $row = DB::fetch('SELECT phone, bio FROM nv_users WHERE email = ?', [$emailBase . 'a@novavix.test']);
        p7hExpect((string) $row['phone'] === '+201000000001', 'phone ' . $row['phone']);
        p7hExpect((string) $row['bio'] === 'Phase seven bio', 'bio ' . $row['bio']);

        $invalid = p7hHttp($base, $jarA, 'POST', '/en/student/profile', [
            '_token'     => $token,
            'first_name' => '',
            'last_name'  => 'Saleh',
        ]);

        p7hExpect($invalid['status'] === 422, 'invalid profile status ' . $invalid['status']);

        return 'saved + validated';
    });

    // ------------------------------------------------------------- locale / RTL

    p7hCheck('the Arabic dashboard is RTL and shows the learning nav entry', function () use ($base, $emailBase, $password) {
        $jar = p7hJar('student-ar');
        p7hLogin($base, $jar, $emailBase . 'a@novavix.test', $password, 'ar');

        $response = p7hHttp($base, $jar, 'GET', '/ar/student');
        p7hExpect($response['status'] === 200, 'status ' . $response['status']);
        p7hExpect(str_contains($response['body'], 'dir="rtl"'), 'rtl missing');
        p7hExpect(str_contains($response['body'], 'لوحتي'), 'learning nav label missing');
        p7hExpect(str_contains($response['body'], '/ar/student/courses'), 'courses tab missing');

        return 'rtl';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    if ($courseIds !== []) {
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

        try {
            DB::execute('DELETE FROM nv_lesson_progress WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_lessons WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $courseIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'course cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    try {
        DB::execute('DELETE FROM nv_users WHERE email IN (?, ?)', [$emailBase . 'a@novavix.test', $emailBase . 'b@novavix.test']);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'user cleanup: ' . $exception->getMessage() . "\n");
    }

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$failed = 0;

foreach ($results as $result) {
    echo ($result['ok'] ? 'PASS' : 'FAIL') . '  ' . $result['name'];

    if ($result['detail'] !== '') {
        echo ' — ' . $result['detail'];
    }

    echo "\n";

    if (!$result['ok']) {
        $failed++;
    }
}

echo "\n" . (count($results) - $failed) . '/' . count($results) . " checks passed\n";
exit($failed === 0 ? 0 : 1);
