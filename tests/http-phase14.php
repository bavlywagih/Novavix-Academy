<?php

declare(strict_types=1);

/**
 * Phase 14 — HTTP tests for global search, course reviews/Q&A, announcements,
 * student workspace, goals, achievements, notifications, instructor pages and
 * admin growth monitoring.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase14.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase14.http.* e-mail prefix and p14http- slug prefix and are removed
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
$slugBase  = 'p14http-' . $suffix . '-';
$emailBase = 'phase14.http.' . $suffix . '.';
$password  = 'Phase14Http12345';

function p14hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p14hExpect(bool $condition, string $message): void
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
function p14hHttp(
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

function p14hHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function p14hJson(array $response, string $label): array
{
    $type = p14hHeader($response, 'content-type');
    p14hExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    p14hExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function p14hPrivate(array $response, string $label): void
{
    $cache = strtolower(p14hHeader($response, 'cache-control'));
    p14hExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' cache: ' . $cache);

    $robots = strtolower(p14hHeader($response, 'x-robots-tag'));
    p14hExpect(str_contains($robots, 'noindex'), $label . ' robots: ' . $robots);
}

function p14hNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version'] as $needle) {
        p14hExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function p14hToken(string $body, string $label = 'page'): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    if (preg_match('/data-csrf="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException($label . ' CSRF token not found');
}

function p14hLogin(string $base, string $jar, string $email, string $password, string $locale = 'en'): void
{
    @unlink($jar);

    $form = p14hHttp($base, $jar, 'GET', '/' . $locale . '/login');
    p14hExpect($form['status'] === 200, 'login page ' . $form['status']);

    $token = p14hToken($form['body'], 'login');

    $login = p14hHttp($base, $jar, 'POST', '/' . $locale . '/login', [
        '_token'   => $token,
        'email'    => $email,
        'password' => $password,
    ]);

    p14hExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p14hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase14-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p14hRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p14hExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p14hUser(int $roleId, string $first, string $email, string $password): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, 'Phase14', $email, password_hash($password, PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

function p14hCourse(string $slug, int $instructorId): array
{
    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
             level, duration, price, is_free, status, instructor_id, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            'دورة ' . $slug, 'HTTP Course ' . $slug, $slug,
            'ملخص', 'Summary', 'وصف', 'Description',
            'beginner', '2 hours', null, 1, 'published', $instructorId, $instructorId,
        ]
    );
    $courseId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order) VALUES (?, ?, ?, ?)',
        [$courseId, 'القسم', 'Section', 0]
    );
    $sectionId = DB::lastInsertId();

    $lessons = [];
    for ($i = 1; $i <= 2; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons
                (course_id, section_id, title_ar, title_en, content_type, duration_seconds, is_visible, is_free)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$courseId, $sectionId, 'درس ' . $i, 'Lesson ' . $i . ' ' . $slug, 'text', 600, 1, 1]
        );
        $lessons[] = DB::lastInsertId();
    }

    return ['id' => $courseId, 'lessons' => $lessons];
}

// ----------------------------------------------------------------- fixtures

$studentRole    = p14hRoleId('student');
$instructorRole = p14hRoleId('instructor');
$adminRole      = p14hRoleId('admin');

$student  = p14hUser($studentRole, 'Mariam', $emailBase . 'student@novavix.test', $password);
$outsider = p14hUser($studentRole, 'Omar', $emailBase . 'outsider@novavix.test', $password);
$tutor    = p14hUser($instructorRole, 'Hala', $emailBase . 'tutor@novavix.test', $password);
$admin    = p14hUser($adminRole, 'Adel', $emailBase . 'admin@novavix.test', $password);

$course = p14hCourse($slugBase . 'alpha', $tutor);

DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
     VALUES (?, ?, ?, ?, NOW())',
    [$student, $course['id'], 'active', 'self']
);

$slug = $slugBase . 'alpha';
$lessonId = $course['lessons'][0];

try {
    // --------------------------------------------------------------- search

    p14hCheck('public search page and JSON feed return real results', function () use ($base, $slug) {
        $jar = p14hJar('guest-search');

        $page = p14hHttp($base, $jar, 'GET', '/en/search?q=' . rawurlencode('HTTP Course ' . $slug));
        p14hExpect($page['status'] === 200, 'search page ' . $page['status']);
        p14hNoLeak($page['body'], 'search page');
        p14hExpect(str_contains($page['body'], 'data-search-endpoint'), 'search endpoint marker missing');
        p14hExpect(str_contains($page['body'], 'HTTP Course ' . $slug), 'fixture course missing from results');

        $feed = p14hHttp($base, $jar, 'GET', '/en/search/data?q=' . rawurlencode('HTTP Course ' . $slug), null, [
            'Accept: application/json',
            'X-Requested-With: XMLHttpRequest',
        ]);
        p14hExpect($feed['status'] === 200, 'search feed ' . $feed['status']);
        $json = p14hJson($feed, 'search feed');
        p14hExpect(($json['ok'] ?? false) === true, 'search feed ok false');
        p14hExpect((int) ($json['data']['count'] ?? 0) >= 1, 'search feed count ' . ($json['data']['count'] ?? 0));
        p14hExpect(str_contains((string) ($json['data']['html'] ?? ''), 'HTTP Course ' . $slug), 'feed html missing course');
        p14hNoLeak((string) ($json['data']['html'] ?? ''), 'search feed');

        return '200 + JSON';
    });

    p14hCheck('search escapes script input and handles empty queries', function () use ($base) {
        $jar = p14hJar('guest-search-xss');

        $xss = p14hHttp($base, $jar, 'GET', '/en/search?q=' . rawurlencode('<script>alert(1)</script>'));
        p14hExpect($xss['status'] === 200, 'xss search ' . $xss['status']);
        p14hExpect(str_contains($xss['body'], '<script>alert(1)</script>') === false, 'query rendered raw');
        p14hExpect(stripos($xss['body'], '&lt;script&gt;') !== false, 'escaped query missing');

        $empty = p14hHttp($base, $jar, 'GET', '/en/search');
        p14hExpect($empty['status'] === 200, 'empty search ' . $empty['status']);
        p14hNoLeak($empty['body'], 'empty search');

        return 'escaped + empty state';
    });

    // ----------------------------------------------------- public instructor

    p14hCheck('public instructor profile shows published work but no private data', function () use ($base, $tutor, $slug) {
        $jar = p14hJar('guest-instructor');

        $page = p14hHttp($base, $jar, 'GET', '/en/instructors/' . $tutor);
        p14hExpect($page['status'] === 200, 'instructor page ' . $page['status']);
        p14hNoLeak($page['body'], 'instructor page');
        p14hExpect(str_contains($page['body'], 'Hala'), 'instructor name missing');
        p14hExpect(str_contains($page['body'], 'HTTP Course ' . $slug), 'published course missing');
        p14hExpect(strpos($page['body'], '@novavix.test') === false, 'instructor email leaked');

        return '200 public';
    });

    // --------------------------------------------------------- guest gates

    p14hCheck('guest student/instructor/admin pages redirect or refuse', function () use ($base) {
        $jar = p14hJar('guest-gates');

        foreach ([
            '/en/student/workspace',
            '/en/student/notifications',
            '/en/student/achievements',
            '/en/student/goals',
            '/en/instructor',
            '/en/admin/analytics',
        ] as $path) {
            $response = p14hHttp($base, $jar, 'GET', $path);
            p14hExpect(
                in_array($response['status'], [302, 401, 403], true),
                $path . ' returned ' . $response['status']
            );
        }

        return 'gated';
    });

    // ------------------------------------------------- student pages + CSRF

    p14hCheck('student growth pages render with private headers', function () use ($base, $emailBase, $password) {
        $jar = p14hJar('student-pages');
        p14hLogin($base, $jar, $emailBase . 'student@novavix.test', $password);

        foreach ([
            '/en/student/workspace'      => 'id="bookmarks"',
            '/en/student/notifications'  => 'notifications',
            '/en/student/achievements'   => 'achievements',
            '/en/student/goals'          => 'weekly_minutes',
        ] as $path => $marker) {
            $page = p14hHttp($base, $jar, 'GET', $path);
            p14hExpect($page['status'] === 200, $path . ' status ' . $page['status']);
            p14hPrivate($page, $path);
            p14hNoLeak($page['body'], $path);
            p14hExpect(str_contains($page['body'], $marker) || stripos($page['body'], $marker) !== false, $path . ' missing ' . $marker);
            p14hExpect(preg_match('/phase14\.[a-z_]+\.[a-z_]/', $page['body']) !== 1, $path . ' leaks raw translation keys');
        }

        return '4 pages';
    });

    p14hCheck('player exposes an enrolled bookmark toggle', function () use ($base, $slug, $lessonId, $emailBase, $password) {
        $jar = p14hJar('student-player');
        p14hLogin($base, $jar, $emailBase . 'student@novavix.test', $password);

        $page = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug . '/lesson/' . $lessonId);
        p14hExpect($page['status'] === 200, 'player ' . $page['status']);
        p14hNoLeak($page['body'], 'player');
        p14hExpect(str_contains($page['body'], 'data-bookmark-form'), 'bookmark form missing');
        p14hExpect(str_contains($page['body'], 'Bookmark lesson'), 'bookmark label missing');

        return 'toggle rendered';
    });

    p14hCheck('bookmark AJAX toggles and rejects a non-enrolled student', function () use (
        $base, $slug, $lessonId, $emailBase, $password, $student, $outsider
    ) {
        // Enrolled student.
        $jar = p14hJar('student-bookmark');
        p14hLogin($base, $jar, $emailBase . 'student@novavix.test', $password);

        $player = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug . '/lesson/' . $lessonId);
        $token  = p14hToken($player['body'], 'player');

        $on = p14hHttp($base, $jar, 'POST', '/en/student/workspace/bookmarks', [
            '_token' => $token, 'lesson_id' => $lessonId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        p14hExpect($on['status'] === 200, 'bookmark on ' . $on['status']);
        p14hExpect((p14hJson($on, 'bookmark on')['bookmarked'] ?? null) === true, 'bookmark on false');

        $onPage = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug . '/lesson/' . $lessonId);
        p14hExpect(str_contains($onPage['body'], 'Remove bookmark'), 'active label missing after bookmark');

        $off = p14hHttp($base, $jar, 'POST', '/en/student/workspace/bookmarks', [
            '_token' => $token, 'lesson_id' => $lessonId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        p14hExpect($off['status'] === 200, 'bookmark off ' . $off['status']);
        p14hExpect((p14hJson($off, 'bookmark off')['bookmarked'] ?? true) === false, 'bookmark off true');

        // Non-enrolled student gets a 422 and no row.
        $jarOut = p14hJar('outsider-bookmark');
        p14hLogin($base, $jarOut, $emailBase . 'outsider@novavix.test', $password);
        $outsiderPage = p14hHttp($base, $jarOut, 'GET', '/en/courses/' . $slug . '/lesson/' . $lessonId);
        $outsiderToken = p14hToken($outsiderPage['body'], 'outsider player');
        $denied = p14hHttp($base, $jarOut, 'POST', '/en/student/workspace/bookmarks', [
            '_token' => $outsiderToken, 'lesson_id' => $lessonId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        p14hExpect($denied['status'] === 422, 'outsider bookmark ' . $denied['status']);

        $rows = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_lesson_bookmarks WHERE user_id = ? AND lesson_id = ?',
            [$outsider, $lessonId]
        );
        p14hExpect($rows === 0, 'outsider bookmark row stored');

        return 'toggle + 422';
    });

    // ------------------------------------------------------ reviews + Q&A

    p14hCheck('reviews are enrolled-only, escaped and single per student', function () use (
        $base, $slug, $emailBase, $password, $student
    ) {
        $jar = p14hJar('student-review');
        p14hLogin($base, $jar, $emailBase . 'student@novavix.test', $password);

        $page  = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug);
        $token = p14hToken($page['body'], 'course page');

        $body = '<script>alert(1)</script> Really useful';
        $post = p14hHttp($base, $jar, 'POST', '/en/courses/' . $slug . '/reviews', [
            '_token' => $token, 'rating' => 5, 'body' => $body,
        ]);
        p14hExpect($post['status'] === 302, 'review post ' . $post['status']);

        $after = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug);
        p14hExpect($after['status'] === 200, 'course after review ' . $after['status']);
        p14hExpect(str_contains($after['body'], '<script>alert(1)</script>') === false, 'review body rendered raw');
        p14hExpect(str_contains($after['body'], '&lt;script&gt;alert(1)&lt;/script&gt;'), 'escaped review body missing');

        $update = p14hHttp($base, $jar, 'POST', '/en/courses/' . $slug . '/reviews', [
            '_token' => $token, 'rating' => 4, 'body' => 'Updated opinion',
        ]);
        p14hExpect($update['status'] === 302, 'review update ' . $update['status']);

        $rows = DB::fetchAll('SELECT id, rating, body FROM nv_course_reviews WHERE user_id = ? AND course_id = ?', [
            $student, DB::scalar('SELECT id FROM nv_courses WHERE slug = ?', [$slug]),
        ]);
        p14hExpect(count($rows) === 1, 'review rows ' . count($rows));
        p14hExpect((int) $rows[0]['rating'] === 4, 'rating not updated');

        return 'escaped + updated';
    });

    p14hCheck('a non-enrolled student cannot review', function () use ($base, $slug, $emailBase, $password, $outsider) {
        $jar = p14hJar('outsider-review');
        p14hLogin($base, $jar, $emailBase . 'outsider@novavix.test', $password);

        $page  = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug);
        $token = p14hToken($page['body'], 'course page');

        $post = p14hHttp($base, $jar, 'POST', '/en/courses/' . $slug . '/reviews', [
            '_token' => $token, 'rating' => 5, 'body' => 'Not enrolled',
        ]);
        p14hExpect($post['status'] === 302, 'outsider review ' . $post['status']);

        $courseId = (int) DB::scalar('SELECT id FROM nv_courses WHERE slug = ?', [$slug]);
        $rows = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_reviews WHERE user_id = ? AND course_id = ?',
            [$outsider, $courseId]
        );
        p14hExpect($rows === 0, 'outsider review stored');

        return 'rejected';
    });

    $questionId = 0;

    p14hCheck('students ask, only the owner instructor answers, questions stay escaped', function () use (
        $base, $slug, $lessonId, $emailBase, $password, $tutor
    ) {
        global $questionId;

        $jar = p14hJar('student-ask');
        p14hLogin($base, $jar, $emailBase . 'student@novavix.test', $password);

        $page  = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug);
        $token = p14hToken($page['body'], 'course page');

        $askBody = '<b>How</b> does the second lesson work exactly?';
        $ask = p14hHttp($base, $jar, 'POST', '/en/courses/' . $slug . '/questions', [
            '_token' => $token, 'lesson_id' => $lessonId, 'body' => $askBody,
        ]);
        p14hExpect($ask['status'] === 302, 'ask ' . $ask['status']);

        $row = DB::fetch('SELECT id FROM nv_course_questions WHERE user_id = ? ORDER BY id DESC LIMIT 1', [
            (int) DB::scalar('SELECT id FROM nv_users WHERE email = ?', [$emailBase . 'student@novavix.test']),
        ]);
        p14hExpect($row !== null, 'question row missing');
        $questionId = (int) $row['id'];

        $after = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug);
        p14hExpect(str_contains($after['body'], '<b>How</b>') === false, 'question rendered raw');
        p14hExpect(stripos($after['body'], '&lt;b&gt;How&lt;/b&gt;') !== false, 'escaped question missing');

        // The student cannot answer their own question.
        $denied = p14hHttp($base, $jar, 'POST', '/en/questions/' . $questionId . '/answer', [
            '_token' => $token, 'body' => 'Self answer attempt',
        ]);
        p14hExpect($denied['status'] === 302, 'self answer ' . $denied['status']);
        $answers = (int) DB::scalar('SELECT COUNT(*) FROM nv_course_answers WHERE question_id = ?', [$questionId]);
        p14hExpect($answers === 0, 'student answer stored');

        return 'ask + escaped';
    });

    // --------------------------------------------------- instructor area

    p14hCheck('instructor dashboard and profile are owner-only', function () use (
        $base, $emailBase, $password, $slug, $student
    ) {
        $studentJar = p14hJar('student-instructor');
        p14hLogin($base, $studentJar, $emailBase . 'student@novavix.test', $password);
        $denied = p14hHttp($base, $studentJar, 'GET', '/en/instructor');
        p14hExpect($denied['status'] === 403, 'student instructor dashboard ' . $denied['status']);

        $jar = p14hJar('instructor');
        p14hLogin($base, $jar, $emailBase . 'tutor@novavix.test', $password);

        $dash = p14hHttp($base, $jar, 'GET', '/en/instructor');
        p14hExpect($dash['status'] === 200, 'dashboard ' . $dash['status']);
        p14hPrivate($dash, 'dashboard');
        p14hNoLeak($dash['body'], 'dashboard');
        p14hExpect(str_contains($dash['body'], 'HTTP Course ' . $slug), 'own course missing from dashboard');

        $profile = p14hHttp($base, $jar, 'GET', '/en/instructor/profile');
        p14hExpect($profile['status'] === 200, 'profile ' . $profile['status']);
        $token = p14hToken($profile['body'], 'profile');

        $save = p14hHttp($base, $jar, 'POST', '/en/instructor/profile', [
            '_token'      => $token,
            'headline_ar' => 'مدرّب تطوير',
            'headline_en' => 'Development coach',
            'specialties_ar' => 'PHP',
            'specialties_en' => 'PHP',
            'experience_ar'  => 'خبرة عشر سنوات',
            'experience_en'  => 'Ten years of experience',
        ]);
        p14hExpect($save['status'] === 302, 'profile save ' . $save['status']);

        return '403 for student + profile saved';
    });

    p14hCheck('instructor answers and publishes an announcement visible to enrolled students', function () use (
        $base, $slug, $emailBase, $password, $course
    ) {
        global $questionId;

        $jar = p14hJar('instructor-answer');
        p14hLogin($base, $jar, $emailBase . 'tutor@novavix.test', $password);

        $coursePage = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug);
        $token      = p14hToken($coursePage['body'], 'course page');

        $answer = p14hHttp($base, $jar, 'POST', '/en/questions/' . $questionId . '/answer', [
            '_token' => $token, 'body' => 'Start with the second section.',
        ]);
        p14hExpect($answer['status'] === 302, 'answer ' . $answer['status']);

        $status = (string) DB::scalar('SELECT status FROM nv_course_questions WHERE id = ?', [$questionId]);
        p14hExpect($status === 'answered', 'question status ' . $status);

        $ann = p14hHttp($base, $jar, 'POST', '/en/instructor/courses/' . $course['id'] . '/announcements', [
            '_token'                 => $token,
            'announcement'           => [
                'title_ar'     => 'إعلان هام',
                'title_en'     => 'Important announcement',
                'body_ar'      => 'نص الإعلان',
                'body_en'      => 'Body text',
                'is_published' => 1,
                'is_pinned'    => 1,
            ],
        ]);
        p14hExpect($ann['status'] === 302, 'announcement ' . $ann['status']);

        return 'answered + announced';
    });

    p14hCheck('enrolled student sees the announcement and answer notification', function () use (
        $base, $slug, $emailBase, $password
    ) {
        $jar = p14hJar('student-sees');
        p14hLogin($base, $jar, $emailBase . 'student@novavix.test', $password);

        $coursePage = p14hHttp($base, $jar, 'GET', '/en/courses/' . $slug);
        p14hExpect($coursePage['status'] === 200, 'course ' . $coursePage['status']);
        p14hExpect(str_contains($coursePage['body'], 'Important announcement'), 'announcement not visible');
        p14hExpect(str_contains($coursePage['body'], 'Start with the second section.'), 'answer not visible');

        $notifications = p14hHttp($base, $jar, 'GET', '/en/student/notifications');
        p14hExpect($notifications['status'] === 200, 'notifications ' . $notifications['status']);
        p14hNoLeak($notifications['body'], 'notifications');

        $types = (int) DB::scalar(
            'SELECT COUNT(DISTINCT type) FROM nv_notifications
             WHERE user_id = (SELECT id FROM nv_users WHERE email = ?) AND type IN ("question_answer", "announcement")',
            [$emailBase . 'student@novavix.test']
        );
        p14hExpect($types === 2, 'notification types ' . $types);

        return 'announcement + notification';
    });

    // --------------------------------------------------------- admin growth

    p14hCheck('admin analytics and moderation pages render for admins only', function () use (
        $base, $emailBase, $password, $student, $slug
    ) {
        $studentJar = p14hJar('student-admin');
        p14hLogin($base, $studentJar, $emailBase . 'student@novavix.test', $password);
        foreach (['/en/admin/analytics', '/en/admin/reviews', '/en/admin/questions'] as $path) {
            $response = p14hHttp($base, $studentJar, 'GET', $path);
            p14hExpect($response['status'] === 403, $path . ' for student ' . $response['status']);
        }

        $jar = p14hJar('admin-growth');
        p14hLogin($base, $jar, $emailBase . 'admin@novavix.test', $password);

        foreach (['/en/admin/analytics', '/en/admin/reviews', '/en/admin/questions'] as $path) {
            $page = p14hHttp($base, $jar, 'GET', $path);
            p14hExpect($page['status'] === 200, $path . ' status ' . $page['status']);
            p14hPrivate($page, $path);
            p14hNoLeak($page['body'], $path);
        }

        // Hide the student review through the audited moderation form.
        $reviewId = (int) DB::scalar(
            'SELECT id FROM nv_course_reviews WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$student]
        );
        p14hExpect($reviewId > 0, 'review fixture missing');

        $list  = p14hHttp($base, $jar, 'GET', '/en/admin/reviews');
        $token = p14hToken($list['body'], 'admin reviews');

        $hide = p14hHttp($base, $jar, 'POST', '/en/admin/reviews/' . $reviewId . '/status', [
            '_token' => $token, 'status' => 'hidden',
        ]);
        p14hExpect($hide['status'] === 302, 'hide review ' . $hide['status']);

        $status = (string) DB::scalar('SELECT status FROM nv_course_reviews WHERE id = ?', [$reviewId]);
        p14hExpect($status === 'hidden', 'review status ' . $status);

        return 'admin only + moderation';
    });
} finally {
    // ---------------------------------------------------------------- cleanup

    $ids = array_map('intval', DB::fetchAll(
        'SELECT id FROM nv_users WHERE email LIKE ?',
        [$emailBase . '%']
    ) ?: []);

    if ($ids !== []) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        DB::execute('DELETE FROM nv_courses WHERE slug LIKE ?', [$slugBase . '%']);
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $in . ')', $ids);
    }

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

// ------------------------------------------------------------------- report

$passed = 0;
$failed = 0;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo "[PASS] {$result['name']}" . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$result['name']} — {$result['detail']}" . PHP_EOL;
    }
}

echo PHP_EOL . "Phase 14 HTTP: {$passed} passed, {$failed} failed." . PHP_EOL;

exit($failed === 0 ? 0 : 1);
