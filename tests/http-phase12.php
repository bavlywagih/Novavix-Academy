<?php

declare(strict_types=1);

/**
 * Phase 12 — HTTP tests for the expanded student experience: AJAX course
 * search, dashboard activity, path ownership, related courses and the
 * home discovery sections.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase12.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase12.http.* e-mail prefix and p12http- slug prefix and are removed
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
$slugBase  = 'p12http-' . $suffix . '-';
$emailBase = 'phase12.http.' . $suffix . '.';
$password  = 'Phase12Http12345';

function p12hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p12hExpect(bool $condition, string $message): void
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
function p12hHttp(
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

function p12hHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function p12hJson(array $response, string $label): array
{
    $type = p12hHeader($response, 'content-type');
    p12hExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    p12hExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function p12hPrivate(array $response, string $label): void
{
    $cache = strtolower(p12hHeader($response, 'cache-control'));
    p12hExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' cache: ' . $cache);

    $robots = strtolower(p12hHeader($response, 'x-robots-tag'));
    p12hExpect(str_contains($robots, 'noindex'), $label . ' robots: ' . $robots);
}

function p12hNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version'] as $needle) {
        p12hExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function p12hToken(string $body, string $label = 'page'): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    if (preg_match('/data-csrf="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException($label . ' CSRF token not found');
}

function p12hLogin(string $base, string $jar, string $email, string $password, string $locale = 'en'): void
{
    @unlink($jar);

    $form = p12hHttp($base, $jar, 'GET', '/' . $locale . '/login');
    p12hExpect($form['status'] === 200, 'login page ' . $form['status']);

    $token = p12hToken($form['body'], 'login');

    $login = p12hHttp($base, $jar, 'POST', '/' . $locale . '/login', [
        '_token'   => $token,
        'email'    => $email,
        'password' => $password,
    ]);

    p12hExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p12hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase12-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p12hRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p12hExpect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function p12hUser(int $roleId, string $first, string $last, string $email, string $password): int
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
function p12hCourse(string $slug, string $titleAr, string $titleEn, string $status, int $lessonCount, ?int $instructorId = null): array
{
    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
             level, duration, price, is_free, status, instructor_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $titleAr, $titleEn, $slug,
            'ملخص ' . $slug, 'Summary ' . $slug,
            'وصف ' . $slug, 'Description ' . $slug,
            'beginner', '2 hours', null, 1, $status, $instructorId,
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

function p12hCategory(string $slug, string $titleAr, string $titleEn): int
{
    DB::execute(
        'INSERT INTO nv_course_categories (slug, title_ar, title_en, icon, sort_order, is_active)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$slug, $titleAr, $titleEn, 'code', 50, 1]
    );

    return DB::lastInsertId();
}

function p12hLinkCategory(int $courseId, int $categoryId): void
{
    DB::execute(
        'INSERT INTO nv_course_category (course_id, category_id) VALUES (?, ?)',
        [$courseId, $categoryId]
    );
}

function p12hPath(string $slug, string $titleAr, string $titleEn, array $courseIds): int
{
    DB::execute(
        'INSERT INTO nv_learning_paths
            (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
             level, estimated_duration, status, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $titleAr, $titleEn, $slug,
            'ملخص المسار', 'Path summary',
            'وصف المسار', 'Path description',
            'beginner', '4 hours', 'published', 10,
        ]
    );
    $pathId = DB::lastInsertId();

    $order = 0;
    foreach ($courseIds as $courseId) {
        DB::execute(
            'INSERT INTO nv_learning_path_courses (path_id, course_id, sort_order) VALUES (?, ?, ?)',
            [$pathId, $courseId, $order++]
        );
    }

    return $pathId;
}

// ----------------------------------------------------------------- fixtures

$studentRole = p12hRoleId('student');
$instructorRole = p12hRoleId('instructor');

$studentA = p12hUser($studentRole, 'Hana', 'Youssef', $emailBase . 'a@novavix.test', $password);
$studentB = p12hUser($studentRole, 'Kareem', 'Adel', $emailBase . 'b@novavix.test', $password);
$studentC = p12hUser($studentRole, 'Laila', 'Fouad', $emailBase . 'c@novavix.test', $password);
$instructorId = p12hUser($instructorRole, 'Phase12', 'Tutor', $emailBase . 'tutor@novavix.test', $password);

$courseIds = [];
$categoryIds = [];

try {
    $catId = p12hCategory($slugBase . 'cat', 'تصنيف المسار', 'Path category');
    $categoryIds[] = $catId;

    $alpha = p12hCourse($slugBase . 'alpha', 'ألفا المرحلة', 'Phase Twelve Alpha', 'published', 2, $instructorId);
    $bravo = p12hCourse($slugBase . 'bravo', 'برافو المرحلة', 'Phase Twelve Bravo', 'published', 2, $instructorId);
    $charlie = p12hCourse($slugBase . 'charlie', 'تشارلي المرحلة', 'Phase Twelve Charlie', 'published', 1, $instructorId);
    $draft = p12hCourse($slugBase . 'draft', 'مسودة المرحلة', 'Phase Twelve Draft', 'draft', 1, $instructorId);

    $courseIds = [$alpha['id'], $bravo['id'], $charlie['id'], $draft['id']];

    p12hLinkCategory($alpha['id'], $catId);
    p12hLinkCategory($bravo['id'], $catId);
    p12hLinkCategory($draft['id'], $catId);

    $pathId = p12hPath($slugBase . 'path', 'مسار المرحلة', 'Phase Twelve Path', [$alpha['id'], $bravo['id']]);

    // Student A completed alpha and joined charlie without starting it (the
    // "Started course" activity). Student B owns only bravo; student C owns
    // nothing in this path.
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, ?, NOW())',
        [$studentA, $alpha['id'], 'active', 'self']
    );
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, ?, NOW())',
        [$studentA, $charlie['id'], 'active', 'self']
    );
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, ?, NOW())',
        [$studentB, $bravo['id'], 'active', 'self']
    );
    foreach ($alpha['lessons'] as $alphaLesson) {
        DB::execute(
            'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, completed_at)
             VALUES (?, ?, ?, NOW())',
            [$studentA, $alpha['id'], $alphaLesson]
        );
    }

    DB::execute(
        'UPDATE nv_course_enrollments SET status = ?, completed_at = NOW() WHERE user_id = ? AND course_id = ?',
        ['completed', $studentA, $alpha['id']]
    );

    $alphaSlug = $slugBase . 'alpha';
    $bravoSlug = $slugBase . 'bravo';
    $pathSlug  = $slugBase . 'path';

    // ------------------------------------------------------------ guest data

    p12hCheck('guest AJAX search answers 401 JSON, not a redirect', function () use ($base) {
        $jar      = p12hJar('guest-data');
        $response = p12hHttp($base, $jar, 'GET', '/en/student/courses/data?q=alpha', null, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p12hExpect($response['status'] === 401, 'status ' . $response['status']);
        p12hPrivate($response, 'guest data');

        $json = p12hJson($response, 'guest data');
        p12hExpect(($json['ok'] ?? null) === false, 'guest data not an error');
        p12hExpect((string) ($json['error']['code'] ?? '') === 'guest', 'code ' . ($json['error']['code'] ?? ''));

        return '401 JSON';
    });

    // ------------------------------------------------------- login + listing

    $jarA = p12hJar('student-a');

    p12hCheck('My Courses renders search, filters and the first page server-side', function () use ($base, $jarA, $emailBase, $password, $slugBase) {
        p12hLogin($base, $jarA, $emailBase . 'a@novavix.test', $password);

        $response = p12hHttp($base, $jarA, 'GET', '/en/student/courses');
        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hPrivate($response, 'my courses');
        p12hNoLeak($response['body'], 'my courses');

        foreach ([
            'data-course-search',
            'data-course-results',
            '/en/student/courses/data',
            'data-course-filter="all"',
            'data-course-filter="in_progress"',
            'data-course-filter="completed"',
            'student-filter-count',
            'Phase Twelve Alpha',
            'Phase Twelve Charlie',
            'assets/js/student-courses.js',
        ] as $marker) {
            p12hExpect(str_contains($response['body'], $marker), 'missing ' . $marker);
        }

        p12hExpect(str_contains($response['body'], 'student.courses.search_label') === false, 'raw translation key leaked');

        return 'listing ok';
    });

    p12hCheck('a search query is echoed escaped and narrows the page', function () use ($base, $jarA, $slugBase) {
        $response = p12hHttp($base, $jarA, 'GET', '/en/student/courses?q=' . rawurlencode('<script>alert(1)</script>'));

        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hExpect(str_contains($response['body'], '<script>alert(1)</script>') === false, 'search term rendered raw');
        p12hExpect(str_contains($response['body'], '&lt;script&gt;alert(1)&lt;/script&gt;'), 'escaped search term missing');
        p12hExpect(str_contains($response['body'], 'student.courses.no_results') === false, 'raw no-results key leaked');
        p12hExpect(str_contains($response['body'], 'Phase Twelve Alpha') === false, 'filtered page still lists courses');

        return 'escaped + narrowed';
    });

    // ------------------------------------------------------------ AJAX data

    p12hCheck('the JSON endpoint returns rendered HTML, counts and pagination', function () use ($base, $jarA) {
        $response = p12hHttp($base, $jarA, 'GET', '/en/student/courses/data?q=alpha', null, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hPrivate($response, 'courses data');
        p12hNoLeak($response['body'], 'courses data');

        $json = p12hJson($response, 'courses data');
        p12hExpect(($json['ok'] ?? null) === true, 'not ok');
        p12hExpect(($json['data']['query']['q'] ?? '') === 'alpha', 'query ' . ($json['data']['query']['q'] ?? ''));
        p12hExpect((int) ($json['data']['pagination']['total'] ?? -1) === 1, 'total ' . ($json['data']['pagination']['total'] ?? ''));
        p12hExpect((int) ($json['data']['enrolled_total'] ?? -1) === 2, 'enrolled_total ' . ($json['data']['enrolled_total'] ?? ''));
        p12hExpect((int) ($json['data']['counts']['all'] ?? -1) === 1, 'counts.all ' . ($json['data']['counts']['all'] ?? ''));
        p12hExpect(str_contains((string) $json['data']['html'], 'Phase Twelve Alpha'), 'html missing the course');
        p12hExpect(str_contains((string) $json['data']['html'], 'Phase Twelve Charlie') === false, 'html leaked another course');

        return 'JSON + HTML';
    });

    p12hCheck('filter and page parameters are normalised server-side', function () use ($base, $jarA) {
        $filtered = p12hHttp($base, $jarA, 'GET', '/en/student/courses/data?filter=completed', null, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        $json = p12hJson($filtered, 'completed filter');
        p12hExpect((string) ($json['data']['query']['filter'] ?? '') === 'completed', 'filter ' . ($json['data']['query']['filter'] ?? ''));
        p12hExpect((int) ($json['data']['pagination']['total'] ?? -1) === 1, 'completed total ' . ($json['data']['pagination']['total'] ?? ''));

        $bogus = p12hHttp($base, $jarA, 'GET', '/en/student/courses/data?filter=archive&page=999', null, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        $bogusJson = p12hJson($bogus, 'bogus filter');
        p12hExpect((string) ($bogusJson['data']['query']['filter'] ?? '') === 'all', 'bogus filter kept');
        p12hExpect((int) ($bogusJson['data']['pagination']['page'] ?? -1) === 1, 'page ' . ($bogusJson['data']['pagination']['page'] ?? ''));

        return 'normalised';
    });

    p12hCheck('SQL injection and wildcard input stay inert', function () use ($base, $jarA) {
        $injection = "'; DROP TABLE nv_courses; --";
        $response = p12hHttp($base, $jarA, 'GET', '/en/student/courses/data?q=' . rawurlencode($injection), null, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        $json = p12hJson($response, 'injection');
        p12hExpect((int) ($json['data']['pagination']['total'] ?? -1) === 0, 'injection matched ' . ($json['data']['pagination']['total'] ?? ''));
        p12hExpect(str_contains((string) $json['data']['html'], 'student-empty'), 'no-results empty state missing');

        $table = (int) DB::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'nv_courses'");
        p12hExpect($table === 1, 'nv_courses missing');

        return 'inert';
    });

    p12hCheck('a second student sees only their own course set (no user_id input)', function () use ($base, $emailBase, $password) {
        $jarB = p12hJar('student-b');
        p12hLogin($base, $jarB, $emailBase . 'b@novavix.test', $password);

        $response = p12hHttp($base, $jarB, 'GET', '/en/student/courses/data?user_id=' . 1, null, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        p12hExpect($response['status'] === 200, 'status ' . $response['status']);

        $json = p12hJson($response, 'student b');
        p12hExpect((int) ($json['data']['enrolled_total'] ?? -1) === 1, 'b sees enrollments ' . ($json['data']['enrolled_total'] ?? ''));
        p12hExpect((int) ($json['data']['pagination']['total'] ?? -1) === 1, 'b sees items ' . ($json['data']['pagination']['total'] ?? ''));
        p12hExpect(str_contains((string) $json['data']['html'], 'Phase Twelve Bravo'), 'b is missing their course');
        p12hExpect(str_contains((string) $json['data']['html'], 'Phase Twelve Alpha') === false, 'b sees another student course');

        $page = p12hHttp($base, $jarB, 'GET', '/en/student/courses');
        p12hExpect(str_contains($page['body'], 'Phase Twelve Alpha') === false, 'b sees a courses listing');

        return 'isolated';
    });

    // -------------------------------------------------------------- dashboard

    p12hCheck('the dashboard shows the in-progress stat, last activity and started event', function () use ($base, $jarA, $slugBase) {
        $response = p12hHttp($base, $jarA, 'GET', '/en/student');
        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hPrivate($response, 'dashboard');
        p12hNoLeak($response['body'], 'dashboard');

        foreach ([
            'student-last-activity',
            'Last activity',
            'In progress',
            'Started course',
            'student-activity-icon is-started',
            'student-stats',
        ] as $marker) {
            p12hExpect(str_contains($response['body'], $marker), 'missing ' . $marker);
        }

        p12hExpect(str_contains($response['body'], '/en/courses/' . $slugBase . 'charlie'), 'started activity does not link the course');

        return 'stats + activity';
    });

    // ------------------------------------------------------------ path views

    p12hCheck('a guest sees the path without ownership or progress', function () use ($base, $pathSlug) {
        $jar      = p12hJar('guest-path');
        $response = p12hHttp($base, $jar, 'GET', '/en/paths/' . $pathSlug);

        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hNoLeak($response['body'], 'guest path');
        p12hExpect(str_contains($response['body'], 'path-roadmap'), 'roadmap missing');
        p12hExpect(str_contains($response['body'], 'path-step-owned') === false, 'guest sees an owned badge');
        p12hExpect(str_contains($response['body'], 'path-owned-summary') === false, 'guest sees an owned summary');
        p12hExpect(str_contains($response['body'], 'path-step-progress') === false, 'guest sees progress');
        p12hExpect(str_contains($response['body'], 'Start the path'), 'start label missing');

        return 'no ownership';
    });

    p12hCheck('a student sees ownership and progress only for their own course', function () use ($base, $jarA, $slugBase, $emailBase) {
        $response = p12hHttp($base, $jarA, 'GET', '/en/paths/' . $slugBase . 'path');
        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hNoLeak($response['body'], 'student path');

        p12hExpect(str_contains($response['body'], 'path-owned-summary'), 'owned summary missing');
        p12hExpect((substr_count($response['body'], 'path-step-owned') >= 1), 'owned badge missing');
        p12hExpect(substr_count($response['body'], 'class="student-progress"') === 1, 'progress rendered ' . substr_count($response['body'], 'class="student-progress"') . ' times');
        p12hExpect(str_contains($response['body'], 'Continue where you left off'), 'continue label missing');
        p12hExpect(str_contains($response['body'], 'path-step-progress-label'), 'progress label missing');
        p12hExpect(str_contains($response['body'], 'Completed') && str_contains($response['body'], '100% complete'), 'actual course status and percent missing');

        // Opening the path page must not enroll the second course.
        $enrolledBravo = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments e
             INNER JOIN nv_users u ON u.id = e.user_id
             INNER JOIN nv_courses c ON c.id = e.course_id
             WHERE u.email = ? AND c.slug = ?',
            [$emailBase . 'a@novavix.test', $slugBase . 'bravo']
        );
        p12hExpect($enrolledBravo === 0, 'path page auto-enrolled the second course: ' . $enrolledBravo);

        return 'ownership only';
    });

    p12hCheck('a student without the courses gets no ownership on the path', function () use ($base, $emailBase, $password, $slugBase) {
        $jarD = p12hJar('student-d');
        p12hLogin($base, $jarD, $emailBase . 'c@novavix.test', $password);

        $response = p12hHttp($base, $jarD, 'GET', '/en/paths/' . $slugBase . 'path');

        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hExpect(str_contains($response['body'], 'path-step-owned') === false, 'unowned student got a badge');
        p12hExpect(str_contains($response['body'], 'path-owned-summary') === false, 'unowned student got a summary');
        p12hExpect(str_contains($response['body'], 'Start the path'), 'start label missing');

        return 'no ownership';
    });

    p12hCheck('the Arabic path detail is right-to-left and fully translated', function () use ($base, $slugBase) {
        $jar      = p12hJar('guest-path-ar');
        $response = p12hHttp($base, $jar, 'GET', '/ar/paths/' . $slugBase . 'path');

        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hExpect(str_contains($response['body'], 'dir="rtl"'), 'rtl direction missing');
        p12hExpect(str_contains($response['body'], 'مسار المرحلة'), 'Arabic path title missing');
        p12hExpect(str_contains($response['body'], 'خريطة المسار'), 'Arabic roadmap heading missing');
        p12hExpect(str_contains($response['body'], 'عدد الكورسات'), 'Arabic course count missing');
        p12hExpect(str_contains($response['body'], 'ألفا المرحلة'), 'Arabic course link missing');
        p12hExpect(str_contains($response['body'], 'paths.') === false, 'raw translation key leaked');

        return 'ar detail ok';
    });

    // ---------------------------------------------------------- related block

    p12hCheck('the course page recommends a same-category published course', function () use ($base, $jarA, $alphaSlug) {
        $response = p12hHttp($base, $jarA, 'GET', '/en/courses/' . $alphaSlug);
        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hNoLeak($response['body'], 'course detail');

        p12hExpect(str_contains($response['body'], 'course-related'), 'related block missing');
        p12hExpect(str_contains($response['body'], 'Courses you may like'), 'related heading missing');
        p12hExpect(str_contains($response['body'], 'Phase Twelve Bravo'), 'same-category course missing');
        p12hExpect(str_contains($response['body'], 'Phase Twelve Draft') === false, 'draft course recommended');

        $relatedStart = strpos($response['body'], 'course-related');
        p12hExpect($relatedStart !== false, 'related block not found');
        $relatedHtml = substr($response['body'], $relatedStart);
        p12hExpect(str_contains($relatedHtml, 'href="/en/courses/' . $alphaSlug . '"') === false, 'current course recommended in the related block');

        return 'related ok';
    });

    // ------------------------------------------------------------- home page

    p12hCheck('the home page renders features, categories and the closing CTA', function () use ($base) {
        $jar      = p12hJar('guest-home');
        $response = p12hHttp($base, $jar, 'GET', '/en');

        p12hExpect($response['status'] === 200 || $response['status'] === 301, 'status ' . $response['status']);

        if ($response['status'] === 301) {
            $response = p12hHttp($base, $jar, 'GET', p12hHeader($response, 'location'));
        }

        p12hExpect($response['status'] === 200, 'home status ' . $response['status']);
        p12hNoLeak($response['body'], 'home');

        foreach (['home-features', 'home-feature-card', 'home-cta', 'home-cta-actions', 'home-category-grid', 'home-stats'] as $marker) {
            p12hExpect(str_contains($response['body'], $marker), 'missing ' . $marker);
        }

        p12hExpect(str_contains($response['body'], 'home.cta.') === false, 'raw home translation key leaked');

        return 'sections ok';
    });

    // ---------------------------------------------------------------- Arabic

    p12hCheck('the Arabic My Courses page is RTL with translated filters', function () use ($base, $emailBase, $password) {
        $jar = p12hJar('student-ar');
        p12hLogin($base, $jar, $emailBase . 'a@novavix.test', $password, 'ar');

        $response = p12hHttp($base, $jar, 'GET', '/ar/student/courses');
        p12hExpect($response['status'] === 200, 'status ' . $response['status']);
        p12hExpect(str_contains($response['body'], 'dir="rtl"'), 'rtl missing');
        p12hExpect(str_contains($response['body'], 'قيد التعلم'), 'Arabic in-progress filter missing');
        p12hExpect(str_contains($response['body'], 'بحث'), 'Arabic search button missing');
        p12hExpect(str_contains($response['body'], 'student.courses.') === false, 'raw key leaked');

        return 'rtl + ar';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    if ($courseIds !== []) {
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

        try {
            DB::execute('DELETE FROM nv_lesson_progress WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_learning_path_courses WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_lessons WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_category WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $courseIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'course cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    try {
        DB::execute('DELETE FROM nv_learning_paths WHERE slug LIKE ?', ['p12http-%']);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'path cleanup: ' . $exception->getMessage() . "\n");
    }

    if ($categoryIds !== []) {
        $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));

        try {
            DB::execute('DELETE FROM nv_course_categories WHERE id IN (' . $placeholders . ')', $categoryIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'category cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    try {
        DB::execute('DELETE FROM nv_users WHERE id IN (?, ?, ?, ?)', [$studentA, $studentB, $studentC, $instructorId]);
        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (?, ?, ?, ?)', [$studentA, $studentB, $studentC, $instructorId]);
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
