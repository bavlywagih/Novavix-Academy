<?php

declare(strict_types=1);

/**
 * Phase 21 SP6 — HTTP contract of measured watch progress and the admin rule.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   NV_CONFIG_FILE="<project>/config/config.test.php" C:\xampp\php\php.exe tests/http-phase21-progress.php
 *
 * Test database only. The fixture users, course and the temporary
 * learning.auto_complete_percent row are removed at the end.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Settings;
use App\Services\LearningRules;
use App\Services\StudentLearning;

$base = rtrim((string) Config::get('app.url', ''), '');

if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];
/** @var array<int, string> $jars */
$jars   = [];
$track  = ['users' => [], 'courses' => [], 'sections' => [], 'lessons' => []];
$setupError = null;

$suffix  = substr(bin2hex(random_bytes(3)), 0, 6);
$emailBase = 'phase21.pg.' . $suffix . '.';
$password  = 'Phase21Http12345!';

function pCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function pExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed>|null $data
 * @param array<int, string> $headers
 * @return array{status: int, body: string, headers: array<string, array<int, string>>, json: array<string, mixed>|null}
 */
function pHttp(string $base, string $jar, string $method, string $path, ?array $data = null, array $headers = ['Accept: text/html']): array
{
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

    $json = str_contains(implode(',', $raw['content-type'] ?? []), 'application/json')
        ? json_decode($body, true)
        : null;

    return ['status' => $status, 'body' => $body, 'headers' => $raw, 'json' => is_array($json) ? $json : null];
}

function pAjax(): array
{
    return ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];
}

function pJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase21-progress-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function pLogin(string $base, string $jar, string $email): void
{
    $form = pHttp($base, $jar, 'GET', '/ar/login');
    pExpect($form['status'] === 200, 'login page returned ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = pHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $GLOBALS['password'],
    ]);

    if ($login['status'] !== 302) {
        throw new RuntimeException('login for ' . $email . ' returned ' . $login['status']);
    }
}

function pToken(string $base, string $jar, string $path): string
{
    $page = pHttp($base, $jar, 'GET', $path);

    if (preg_match('/data-csrf="([a-f0-9]{32,})"/', $page['body'], $match) === 1) {
        return $match[1];
    }

    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $page['body'], $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException('no CSRF token on ' . $path . ' (status ' . $page['status'] . ')');
}

function pRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    pExpect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function pUser(int $roleId, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId, 'طالب', 'التقدّم', $email, password_hash($GLOBALS['password'], PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $GLOBALS['track']['users'][] = $id;

    return $id;
}

/** @return array{id: int, slug: string, lessons: array<int, int>} */
function pCourse(string $slug, int $count, int $ownerId): array
{
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "2 hours", "0.00", 1, "published", ?, ?, ?)',
        ['دورة تقدّم ' . $slug, $slug, 'ملخص', 'وصف', $ownerId, $ownerId, $ownerId]
    );
    $courseId = (int) DB::lastInsertId();
    $GLOBALS['track']['courses'][] = $courseId;

    DB::execute('INSERT INTO nv_course_sections (course_id, title_ar, sort_order) VALUES (?, ?, 0)', [$courseId, 'قسم']);
    $sectionId = (int) DB::lastInsertId();
    $GLOBALS['track']['sections'][] = $sectionId;

    $lessons = [];

    for ($i = 1; $i <= $count; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, content_type, duration_seconds, is_visible, is_free)
             VALUES (?, ?, ?, "video", 100, 1, 1)',
            [$courseId, $sectionId, 'درس ' . $i]
        );
        $lessons[] = (int) DB::lastInsertId();
        $GLOBALS['track']['lessons'][] = $lessons[count($lessons) - 1];
    }

    return ['id' => $courseId, 'slug' => $slug, 'lessons' => $lessons];
}

function pEnroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, "self", NOW())
         ON DUPLICATE KEY UPDATE status = VALUES(status)',
        [$userId, $courseId, StudentLearning::ENROLLMENT_ACTIVE]
    );
}

/** One paced heartbeat through the real endpoint. */
function pBeat(string $base, string $jar, string $token, int $lessonId, int $position, int $watched, int $duration): array
{
    return pHttp($base, $jar, 'POST', '/ar/student/lessons/' . $lessonId . '/position', [
        '_token'    => $token,
        'position'  => (string) $position,
        'watched'   => (string) $watched,
        'duration'  => (string) $duration,
        'media_key' => 'media-1',
    ], pAjax());
}

try {
    $adminId    = pUser(pRoleId('admin'), $emailBase . 'admin@example.test');
    $instructor = pUser(pRoleId('instructor'), $emailBase . 'inst@example.test');
    $owner      = pUser(pRoleId('student'), $emailBase . 'owner@example.test');
    $outsider   = pUser(pRoleId('student'), $emailBase . 'other@example.test');

    $course  = pCourse('p21pg-' . $suffix, 3, $adminId);
    $foreign = pCourse('p21pgx-' . $suffix, 1, $adminId);

    pEnroll($owner, $course['id']);
    pEnroll($outsider, $foreign['id']);
    pEnroll($instructor, $course['id']);
} catch (Throwable $exception) {
    $setupError = 'SETUP FAIL: ' . $exception->getMessage();
}

if ($setupError !== null) {
    echo $setupError . "\n";
    exit(1);
}

$lesson   = $course['lessons'][0];
$lesson2  = $course['lessons'][1];
$guest    = pJar('guest');
$ownerJar = pJar('owner');
$otherJar = pJar('other');
$adminJar = pJar('admin');
$instJar  = pJar('inst');

pLogin($base, $ownerJar, $emailBase . 'owner@example.test');
pLogin($base, $otherJar, $emailBase . 'other@example.test');
pLogin($base, $adminJar, $emailBase . 'admin@example.test');
pLogin($base, $instJar, $emailBase . 'inst@example.test');

$playerPath = '/ar/courses/' . $course['slug'] . '/lesson/' . $lesson;
$token      = pToken($base, $ownerJar, $playerPath);

/* ------------------------------------------------------------------ running */

pCheck('a guest cannot record progress', function () use ($base, $guest, $lesson): string {
    $response = pHttp($base, $guest, 'POST', '/ar/student/lessons/' . $lesson . '/position', [
        'position' => '30', 'watched' => '10', 'duration' => '100',
    ], pAjax());

    pExpect($response['status'] === 401, 'status ' . $response['status']);
    pExpect(($response['json']['error']['code'] ?? '') === 'guest'
        || ($response['json']['code'] ?? '') === 'guest'
        || str_contains((string) json_encode($response['json']), 'guest'), json_encode($response['json']));

    return '401 guest';
});

pCheck('a heartbeat without a CSRF token is rejected', function () use ($base, $ownerJar, $lesson): string {
    $response = pHttp($base, $ownerJar, 'POST', '/ar/student/lessons/' . $lesson . '/position', [
        'position' => '30', 'watched' => '10', 'duration' => '100',
    ], pAjax());

    pExpect($response['status'] === 419, 'status ' . $response['status']);

    return '419';
});

pCheck('a student who is not enrolled cannot write another course lesson', function () use ($base, $otherJar, $lesson): string {
    $token = pToken($base, $otherJar, '/ar/student');
    $response = pHttp($base, $otherJar, 'POST', '/ar/student/lessons/' . $lesson . '/position', [
        '_token' => $token, 'position' => '30', 'watched' => '10', 'duration' => '100',
    ], pAjax());

    // 422 enrollment_required is the deliberate answer: the outsider has no row
    // for this course, and the endpoint says so without creating any history.
    pExpect(in_array($response['status'], [403, 404, 422], true), 'status ' . $response['status']);
    pExpect((int) DB::scalar(
        'SELECT COUNT(*) FROM nv_lesson_watch WHERE user_id = ? AND lesson_id = ?',
        [$GLOBALS['track']['users'][3], $lesson]
    ) === 0, 'an enrollment-less student created a watch row');
    pExpect((int) DB::scalar(
        'SELECT COUNT(*) FROM nv_lesson_progress WHERE user_id = ? AND lesson_id = ?',
        [$GLOBALS['track']['users'][3], $lesson]
    ) === 0, 'an enrollment-less student created a progress row');

    return 'rejected with ' . $response['status'];
});

pCheck('one request claiming 90 watched seconds banks only the first allowance', function () use ($base, $ownerJar, $token, $lesson): string {
    $response = pBeat($base, $ownerJar, $token, $lesson, 99, 90, 100);
    $data     = $response['json']['data'] ?? [];

    pExpect($response['status'] === 200, 'status ' . $response['status'] . ' body ' . substr($response['body'], 0, 160));
    pExpect(($data['watch_percent'] ?? -1) === 15, 'watch_percent ' . json_encode($data));
    pExpect(($data['completed'] ?? true) === false, 'completed from a seek');
    pExpect(($data['auto_completed'] ?? true) === false, 'auto_completed from a seek');
    pExpect(array_key_exists('progress', $data), 'progress key missing from the contract');
    pExpect(($data['auto_complete_at'] ?? -1) === 90, 'auto_complete_at ' . ($data['auto_complete_at'] ?? 'missing'));

    return 'watch_percent 15, auto_complete_at 90';
});

pCheck('a refresh resumes at the watched percentage, not the skipped position', function () use ($base, $ownerJar, $course, $lesson): string {
    // The previous check stored position 99 with only 15s of measured watching.
    $page = pHttp($base, $ownerJar, 'GET', '/ar/courses/' . $course['slug'] . '/lesson/' . $lesson);

    pExpect($page['status'] === 200, 'status ' . $page['status']);
    pExpect(str_contains($page['body'], 'data-position="15"'),
        'the player did not resume at the 15% point (99s jump)');

    return '99s playhead with 15% watched → resume at 15s';
});

pCheck('paced heartbeats flip the lesson through the endpoint', function () use ($base, $ownerJar, $token, $lesson): string {
    $flip = null;
    $banked = 15;

    for ($i = 0; $i < 20 && $flip === null; $i++) {
        $banked += 5;
        $response = pBeat($base, $ownerJar, $token, $lesson, $banked, 5, 100);
        pExpect($response['status'] === 200, 'beat ' . $i . ' status ' . $response['status']);
        $data = $response['json']['data'] ?? [];

        if (($data['auto_completed'] ?? false) === true) {
            $flip = $data;
        }
    }

    pExpect(is_array($flip), 'the lesson never auto-completed after banking ' . $banked . 's');
    pExpect(($flip['completed'] ?? false) === true, 'completed flag missing');
    pExpect(($flip['watch_percent'] ?? 0) >= 90, 'percent ' . ($flip['watch_percent'] ?? 'missing'));

    $progress = $flip['progress'] ?? null;
    pExpect(is_array($progress), 'progress payload missing on the flip');
    pExpect(array_keys($progress) === ['percent', 'completed', 'total', 'status'],
        'progress keys are ' . json_encode(array_keys((array) $progress)));
    pExpect((int) ($progress['completed'] ?? 0) === 1, 'progress ' . json_encode($progress));

    $stored = (int) DB::scalar(
        'SELECT COALESCE(completed_at IS NOT NULL, 0) FROM nv_lesson_progress WHERE user_id = ? AND lesson_id = ?',
        [$GLOBALS['track']['users'][2], $lesson]
    );
    pExpect($stored === 1, 'completed_at never reached the database');

    return 'flipped at ' . $flip['watch_percent'] . '%, progress ' . json_encode($progress);
});

pCheck('the player page renders the watched percentage for this lesson', function () use ($base, $ownerJar, $course, $lesson): string {
    $path = '/ar/courses/' . $course['slug'] . '/lesson/' . $lesson;
    $page = pHttp($base, $ownerJar, 'GET', $path);

    pExpect($page['status'] === 200, 'status ' . $page['status']);
    pExpect(str_contains($page['body'], 'data-auto-complete-at="90"'), 'the auto-complete threshold is not exposed to the player');
    pExpect((bool) preg_match('/data-watch-percent="(9[0-9]|100)"/', $page['body']),
        'data-watch-percent missing or too low');

    $text = preg_replace('/<[^>]+>/', ' ', $page['body']) ?? '';
    pExpect((bool) preg_match('/شاهدت (9[0-9]|100)% من هذا الدرس/u', $text), 'the watched label is not visible');
    pExpect(str_contains($text, 'يُكمل الدرس تلقائيًا عند 90%') || str_contains($page['body'], 'is-completed'),
        'the auto-complete rule line is missing');

    return 'watch line rendered with the rule';
});

pCheck('the sidebar carries a watch meter only for lessons with measured watching', function () use ($base, $ownerJar, $course, $lesson, $lesson2): string {
    $page = pHttp($base, $ownerJar, 'GET', '/ar/courses/' . $course['slug'] . '/lesson/' . $lesson);
    pExpect($page['status'] === 200, 'status ' . $page['status']);

    // The completed lesson keeps no meter; the unwatched one is rendered hidden.
    pExpect(!preg_match('/data-lesson-watch="' . $lesson . '"[^>]*style="--watch: (9[0-9]|100)%"/', $page['body'])
        || str_contains($page['body'], 'is-completed'), 'a completed lesson still advertises a watch meter');
    pExpect((bool) preg_match('#data-lesson-watch="' . $lesson2 . '"[^>]*hidden#', $page['body']),
        'an unwatched lesson has no hidden meter for the client to fill');

    $meters = preg_match_all('/data-lesson-watch="(\d+)"/', $page['body'], $matches) ? $matches[1] : [];
    pExpect(count($meters) === 2, 'expected a meter slot for lessons 2 and 3, got ' . json_encode($meters));

    return 'meters ' . json_encode($meters);
});

pCheck('a partially watched lesson shows its real percentage in the sidebar', function () use ($base, $ownerJar, $token, $course, $lesson2): string {
    pBeat($base, $ownerJar, $token, $lesson2, 30, 15, 100);
    $extra = 0;

    // Bank a little more inside the anti-cheat pace so the meter is not trivially small.
    for ($i = 0; $i < 4; $i++) {
        $extra += 5;
        pBeat($base, $ownerJar, $token, $lesson2, 30 + $extra, 5, 100);
    }

    $page = pHttp($base, $ownerJar, 'GET', '/ar/courses/' . $course['slug'] . '/lesson/' . $course['lessons'][2]);
    pExpect($page['status'] === 200, 'status ' . $page['status']);
    pExpect((bool) preg_match('#data-lesson-watch="' . $lesson2 . '"[^>]*style="--watch: (3[0-9]|4[0-5])%"#', $page['body']),
        'sidebar meter did not report the banked watching: '
        . (preg_match('#data-lesson-watch="' . $lesson2 . '"[^>]*style="([^"]*)"#', $page['body'], $m) ? $m[1] : 'absent'));
    pExpect(!str_contains($page['body'], 'hidden><span class="player-curriculum-watch-bar'), 'a watched lesson stayed hidden');

    return 'meter shows the banked percentage';
});

pCheck('the admin page exposes the rule and stores a new value', function () use ($base, $adminJar): string {
    $page = pHttp($base, $adminJar, 'GET', '/ar/admin/certificates');
    pExpect($page['status'] === 200, 'admin page status ' . $page['status']);
    pExpect((bool) preg_match('/name="auto_complete_percent"[^>]*value="90"/', $page['body']),
        'the auto-complete field is missing or unseeded');
    pExpect(str_contains($page['body'], 'admin/certificates/policy'), 'the field is not inside the policy form');

    $token = pToken($base, $adminJar, '/ar/admin/certificates');
    $save  = pHttp($base, $adminJar, 'POST', '/ar/admin/certificates/policy', [
        '_token'                => $token,
        'progress_threshold'    => '60',
        'assignment_threshold'  => '60',
        'auto_complete_percent' => '75',
    ]);

    pExpect($save['status'] === 302, 'save status ' . $save['status']);
    pExpect(LearningRules::autoCompletePercent() === 75, 'stored value is ' . LearningRules::autoCompletePercent());

    $reload = pHttp($base, $adminJar, 'GET', '/ar/admin/certificates');
    pExpect((bool) preg_match('/name="auto_complete_percent"[^>]*value="75"/', $reload['body']), 'the page did not reload the new value');

    return 'saved 75 and read it back';
});

pCheck('an invalid rule is refused and leaves the stored value alone', function () use ($base, $adminJar): string {
    $token = pToken($base, $adminJar, '/ar/admin/certificates');
    $save  = pHttp($base, $adminJar, 'POST', '/ar/admin/certificates/policy', [
        '_token'                => $token,
        'progress_threshold'    => '60',
        'assignment_threshold'  => '60',
        'auto_complete_percent' => '150',
    ]);

    pExpect($save['status'] === 302, 'status ' . $save['status']);
    pExpect(LearningRules::autoCompletePercent() === 75, 'a rejected value changed the rule to ' . LearningRules::autoCompletePercent());

    $follow = pHttp($base, $adminJar, 'GET', '/ar/admin/certificates');
    $text   = preg_replace('/<[^>]+>/', ' ', $follow['body']) ?? '';
    pExpect((bool) preg_match('/خطأ|غير صالحة|قيمة/', $text), 'no error message was flashed');

    return 'kept 75 and flashed an error';
});

pCheck('an instructor cannot change the rule', function () use ($base, $instJar, $playerPath): string {
    // The instructor is enrolled in the fixture course only so a real session
    // token can be read from a page; the POST itself must still be refused.
    $token = pToken($base, $instJar, $playerPath);
    $save  = pHttp($base, $instJar, 'POST', '/ar/admin/certificates/policy', [
        '_token'                => $token,
        'progress_threshold'    => '60',
        'assignment_threshold'  => '60',
        'auto_complete_percent' => '10',
    ]);

    pExpect(in_array($save['status'], [403, 302], true), 'status ' . $save['status']);
    pExpect(LearningRules::autoCompletePercent() === 75, 'the instructor changed the rule');

    return 'blocked with ' . $save['status'];
});

pCheck('the player follows a lowered rule on the next heartbeat', function () use ($base, $ownerJar, $token, $course, $adminJar): string {
    $adminToken = pToken($base, $adminJar, '/ar/admin/certificates');
    pHttp($base, $adminJar, 'POST', '/ar/admin/certificates/policy', [
        '_token'                => $adminToken,
        'progress_threshold'    => '60',
        'assignment_threshold'  => '60',
        'auto_complete_percent' => '30',
    ]);

    $lesson3 = $course['lessons'][2];
    $banked  = 0;
    $flip    = null;

    for ($i = 0; $i < 10 && $flip === null; $i++) {
        $banked += 5;
        $data = pBeat($base, $ownerJar, $token, $lesson3, $banked, 5, 100)['json']['data'] ?? [];

        if (($data['auto_completed'] ?? false) === true) {
            $flip = $data;
        }
    }

    pExpect(is_array($flip), 'the lowered rule never fired (banked ' . $banked . 's)');
    pExpect(($flip['auto_complete_at'] ?? -1) === 30, 'the response still advertises the old rule');

    return 'auto-completed at ' . $flip['watch_percent'] . '% under a 30% rule';
});

/* ---------------------------------------------------------------- teardown */

foreach ($track['lessons'] as $lessonId) {
    DB::execute('DELETE FROM nv_lesson_watch WHERE lesson_id = ?', [$lessonId]);
    DB::execute('DELETE FROM nv_lesson_progress WHERE lesson_id = ?', [$lessonId]);
    DB::execute('DELETE FROM nv_course_lessons WHERE id = ?', [$lessonId]);
}

foreach ($track['sections'] as $sectionId) {
    DB::execute('DELETE FROM nv_course_sections WHERE id = ?', [$sectionId]);
}

foreach ($track['courses'] as $courseId) {
    DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$courseId]);
    DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
}

foreach ($track['users'] as $userId) {
    DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$userId]);
    DB::execute('DELETE FROM nv_users WHERE id = ?', [$userId]);
}

DB::execute('DELETE FROM nv_settings WHERE setting_key = ?', [LearningRules::KEY]);
Settings::flush();

foreach ($jars as $jar) {
    @unlink($jar);
}

$residue = (int) DB::scalar(
    'SELECT (SELECT COUNT(*) FROM nv_users WHERE email LIKE ?)
          + (SELECT COUNT(*) FROM nv_courses WHERE slug LIKE ?)
          + (SELECT COUNT(*) FROM nv_settings WHERE setting_key = ?)',
    [$emailBase . '%', 'p21pg%', LearningRules::KEY]
);

/* ----------------------------------------------------------------- report */

$failed = array_values(array_filter($results, static fn (array $row): bool => !$row['ok']));

foreach ($results as $row) {
    printf("%s  %s%s\n", $row['ok'] ? 'PASS' : 'FAIL', $row['name'], $row['detail'] !== '' ? '  [' . $row['detail'] . ']' : '');
}

echo "\n" . (count($results) - count($failed)) . '/' . count($results) . " http checks passed\n";
echo 'cleanup: residue = ' . $residue . "\n";

exit($failed === [] && $residue === 0 ? 0 : 1);
