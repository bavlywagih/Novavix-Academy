<?php

declare(strict_types=1);

/**
 * Phase 17 — HTTP checks for the student dashboard feeds, notification center,
 * instructor insights/student detail and admin analytics insights.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase17.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\Assignments;
use App\Services\Notifications;

$base = rtrim((string) Config::get('app.url', ''), '');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];
/** @var array<int, string> $jars */
$jars = [];

$suffix   = bin2hex(random_bytes(6));
$prefix   = 'phase17.http.' . $suffix;
$slugBase = 'p17h-' . $suffix;
$password = 'Phase17Http12345';

function p17hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p17hExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{status: int, body: string, headers: array<string, array<int, string>>} */
function p17hHttp(string $base, string $jar, string $method, string $path, ?array $data = null): array
{
    $ch  = curl_init($base . $path);
    $raw = [];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => ['Accept: text/html'],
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

function p17hHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function p17hToken(string $body, string $label = 'page'): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException($label . ' CSRF token not found');
}

function p17hLogin(string $base, string $jar, string $email, string $password, string $locale = 'en'): void
{
    @unlink($jar);

    $form = p17hHttp($base, $jar, 'GET', '/' . $locale . '/login');
    p17hExpect($form['status'] === 200, 'login page ' . $form['status']);
    $token = p17hToken($form['body'], 'login');

    $login = p17hHttp($base, $jar, 'POST', '/' . $locale . '/login', [
        '_token'   => $token,
        'email'    => $email,
        'password' => $password,
    ]);

    p17hExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p17hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase17-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p17hNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version'] as $needle) {
        p17hExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function p17hPrivate(array $response, string $label): void
{
    $cache = strtolower(p17hHeader($response, 'cache-control'));
    p17hExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' cache: ' . $cache);

    $robots = strtolower(p17hHeader($response, 'x-robots-tag'));
    p17hExpect(str_contains($robots, 'noindex'), $label . ' robots: ' . $robots);
}

function p17hUser(string $role, string $email, string $label, string $passwordHash): int
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    p17hExpect($roleId > 0, 'missing role ' . $role);

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase17H', $label, $email, $passwordHash, 'active']
    );

    return DB::lastInsertId();
}

function p17hCourse(string $slug, string $title, int $instructorId, int $actorId): int
{
    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, title_en, slug, summary_ar, summary_en, level, duration,
             price, status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$title . ' AR', $title . ' EN', $slug, 'ملخص', 'Summary', 'beginner', '1 hour', 0, 'published', $instructorId, $actorId, $actorId]
    );

    return DB::lastInsertId();
}

function p17hLesson(int $courseId, int $actorId, string $title): int
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, 10, ?, ?)',
        [$courseId, $title, $title, $actorId, $actorId]
    );
    $sectionId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, title_en, content, content_type,
             sort_order, is_free, is_visible, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, 10, 0, 1, ?, ?)',
        [$courseId, $sectionId, $title, $title, 'Lesson body', 'text', $actorId, $actorId]
    );

    return DB::lastInsertId();
}

$adminId = $instructorAId = $instructorBId = $studentAId = $studentBId = $outsiderId = 0;
$courseAId = $courseBId = 0;
$gradedAssignmentId = $upcomingAssignmentId = 0;

try {
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $adminId       = p17hUser('admin', $prefix . '.admin@novavix.test', 'Admin', $hash);
    $instructorAId = p17hUser('instructor', $prefix . '.insta@novavix.test', 'InstA', $hash);
    $instructorBId = p17hUser('instructor', $prefix . '.instb@novavix.test', 'InstB', $hash);
    $studentAId    = p17hUser('student', $prefix . '.studenta@novavix.test', 'StudentA', $hash);
    $studentBId    = p17hUser('student', $prefix . '.studentb@novavix.test', 'StudentB', $hash);
    $outsiderId    = p17hUser('student', $prefix . '.outsider@novavix.test', 'Outsider', $hash);

    $courseAId = p17hCourse($slugBase . '-a', 'Phase17 Course A', $instructorAId, $adminId);
    $courseBId = p17hCourse($slugBase . '-b', 'Phase17 Course B', $instructorBId, $adminId);

    $lesson1 = p17hLesson($courseAId, $adminId, 'Phase17 Lesson 1');
    p17hLesson($courseAId, $adminId, 'Phase17 Lesson 2');
    p17hLesson($courseBId, $adminId, 'Phase17 B Lesson 1');

    foreach ([[$studentAId, $courseAId], [$studentBId, $courseAId], [$studentAId, $courseBId]] as [$uid, $cid]) {
        DB::execute(
            'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
             VALUES (?, ?, ?, ?, NOW())',
            [$uid, $cid, 'active', 'self']
        );
    }

    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, completed_at)
         VALUES (?, ?, ?, NOW())',
        [$studentAId, $courseAId, $lesson1]
    );

    // Service-level admin session so the notification hooks run for real.
    $row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$adminId]);
    $_SESSION['auth_user_id']         = $adminId;
    $_SESSION['auth_session_version'] = (int) ($row['session_version'] ?? 0);
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();

    $created = Assignments::create($adminId, [
        'course_id'       => (string) $courseAId,
        'title_ar'        => 'واجب تم تصحيحه',
        'title_en'        => 'Graded assignment',
        'instructions_ar' => 'سلّم ملفًا.',
        'instructions_en' => 'Submit a file.',
        'max_score'       => '100',
        'due_at'          => date('d/m/Y H:i', strtotime('+2 days')),
        'is_published'    => '1',
    ]);
    p17hExpect(($created['ok'] ?? false) === true, 'graded assignment create failed');
    $gradedAssignmentId = (int) $created['id'];

    DB::execute(
        'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
         VALUES (?, ?, 1, "submitted", NOW())',
        [$gradedAssignmentId, $studentAId]
    );
    $submissionId = DB::lastInsertId();
    $graded = Assignments::grade($adminId, $submissionId, '88', 'Strong work');
    p17hExpect(($graded['ok'] ?? false) === true, 'grading failed');

    $created = Assignments::create($adminId, [
        'course_id'       => (string) $courseAId,
        'title_ar'        => 'واجب قادم',
        'title_en'        => 'Upcoming assignment',
        'instructions_ar' => 'سلّم لاحقًا.',
        'instructions_en' => 'Submit later.',
        'max_score'       => '50',
        'due_at'          => date('d/m/Y H:i', strtotime('+5 days')),
        'is_published'    => '1',
    ]);
    p17hExpect(($created['ok'] ?? false) === true, 'upcoming assignment create failed');
    $upcomingAssignmentId = (int) $created['id'];

    // One pending submission for the instructor insights table.
    DB::execute(
        'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
         VALUES (?, ?, 1, "submitted", NOW())',
        [$gradedAssignmentId, $studentBId]
    );

    p17hCheck('student dashboard renders real upcoming, grade and notification data', function () use (
        $base,
        $password,
        $prefix,
        $gradedAssignmentId
    ) {
        $jar = p17hJar('student');
        p17hLogin($base, $jar, $prefix . '.studenta@novavix.test', $password, 'en');

        $response = p17hHttp($base, $jar, 'GET', '/en/student');
        p17hExpect($response['status'] === 200, 'dashboard status ' . $response['status']);
        p17hPrivate($response, 'student dashboard');
        p17hNoLeak($response['body'], 'student dashboard');

        foreach ([
            'Upcoming assignments',
            'Upcoming assignment',
            'Latest grades',
            'Graded assignment',
            '88 / 100',
            'Notifications',
            'New assignment in',
            'was graded',
        ] as $needle) {
            p17hExpect(str_contains($response['body'], $needle), 'dashboard missing: ' . $needle);
        }

        p17hExpect(
            str_contains($response['body'], 'href="' . $base . '/en/student/assignments#assignment-' . $gradedAssignmentId . '"'),
            'graded assignment link is wrong'
        );

        $notifications = p17hHttp($base, $jar, 'GET', '/en/student/notifications');
        p17hExpect($notifications['status'] === 200, 'notifications status ' . $notifications['status']);
        p17hExpect(str_contains($notifications['body'], 'New assignment in'), 'assignment notification missing');
        p17hExpect(str_contains($notifications['body'], 'was graded'), 'grade notification missing');
        p17hExpect(
            !str_contains($notifications['body'], $base . '/en/' . $base),
            'notification URL is double-prefixed'
        );
        p17hExpect(
            str_contains($notifications['body'], $base . '/en/student/assignments#assignment-' . $gradedAssignmentId),
            'notification link did not take the reader locale'
        );
        p17hExpect(
            !str_contains($notifications['body'], $base . '/ar/student/assignments#assignment-' . $gradedAssignmentId),
            'notification link still uses the creator locale'
        );

        return 'upcoming + grade + 3 unread';
    });

    p17hCheck('mark one read updates the unread count and stays private', function () use (
        $base,
        $password,
        $prefix,
        $studentAId
    ) {
        $jar = p17hJar('student-read');
        p17hLogin($base, $jar, $prefix . '.studenta@novavix.test', $password, 'en');
        $before = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND read_at IS NULL',
            [$studentAId]
        );
        p17hExpect($before === 3, 'expected 3 unread before mark-read, got ' . $before);

        $notificationId = (int) DB::scalar(
            'SELECT id FROM nv_notifications WHERE user_id = ? AND read_at IS NULL ORDER BY id DESC LIMIT 1',
            [$studentAId]
        );
        $page = p17hHttp($base, $jar, 'GET', '/en/student/notifications');
        $token = p17hToken($page['body'], 'notifications');
        $mark = p17hHttp($base, $jar, 'POST', '/en/student/notifications/' . $notificationId . '/read', [
            '_token' => $token,
        ]);
        p17hExpect($mark['status'] === 302, 'mark-read status ' . $mark['status']);

        $after = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND read_at IS NULL',
            [$studentAId]
        );
        p17hExpect($after === 2, 'expected 2 unread after mark-read, got ' . $after);

        return '3 → 2 unread';
    });

    p17hCheck('a student cannot mark or delete another student\'s notification', function () use (
        $base,
        $password,
        $prefix,
        $studentAId,
        $studentBId
    ) {
        $otherId = (int) DB::scalar(
            'SELECT id FROM nv_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$studentBId]
        );
        p17hExpect($otherId > 0, 'student B has no notification fixture');

        $jar = p17hJar('student-tamper');
        p17hLogin($base, $jar, $prefix . '.studenta@novavix.test', $password, 'en');
        $token = p17hToken(p17hHttp($base, $jar, 'GET', '/en/student/notifications')['body'], 'tamper');

        $read = p17hHttp($base, $jar, 'POST', '/en/student/notifications/' . $otherId . '/read', ['_token' => $token]);
        p17hExpect($read['status'] === 302, 'tamper read status ' . $read['status']);

        $delete = p17hHttp($base, $jar, 'POST', '/en/student/notifications/' . $otherId . '/delete', ['_token' => $token]);
        p17hExpect($delete['status'] === 302, 'tamper delete status ' . $delete['status']);

        $stillThere = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE id = ? AND user_id = ? AND read_at IS NULL',
            [$otherId, $studentBId]
        );
        p17hExpect($stillThere === 1, 'another student changed the notification');

        return 'unchanged for owner B';
    });

    p17hCheck('instructor dashboard shows scoped insights and links to student detail', function () use (
        $base,
        $password,
        $prefix,
        $studentAId
    ) {
        $jar = p17hJar('instructor');
        p17hLogin($base, $jar, $prefix . '.insta@novavix.test', $password, 'en');

        $response = p17hHttp($base, $jar, 'GET', '/en/instructor');
        p17hExpect($response['status'] === 200, 'instructor status ' . $response['status']);
        p17hPrivate($response, 'instructor dashboard');
        p17hNoLeak($response['body'], 'instructor dashboard');

        foreach ([
            'Learning progress insights',
            'Most advanced students',
            'Students behind on content',
            'Assignments awaiting grading',
            'Phase17H StudentA',
            'Phase17 Course A',
        ] as $needle) {
            p17hExpect(str_contains($response['body'], $needle), 'instructor dashboard missing: ' . $needle);
        }

        p17hExpect(
            !str_contains($response['body'], 'Phase17 Course B'),
            'instructor sees a foreign course'
        );
        p17hExpect(
            str_contains($response['body'], '/en/instructor/students/' . $studentAId),
            'student detail link missing'
        );

        $detail = p17hHttp($base, $jar, 'GET', '/en/instructor/students/' . $studentAId);
        p17hExpect($detail['status'] === 200, 'student detail status ' . $detail['status']);
        p17hPrivate($detail, 'student detail');
        foreach (['Phase17H StudentA', 'Phase17 Course A', 'Graded assignment', '88 / 100', 'Strong work'] as $needle) {
            p17hExpect(str_contains($detail['body'], $needle), 'student detail missing: ' . $needle);
        }
        p17hExpect(!str_contains($detail['body'], 'Phase17 Course B'), 'student detail leaks another course');

        return '1 owned course, detail visible';
    });

    p17hCheck('instructor student detail rejects outsiders and foreign instructors', function () use (
        $base,
        $password,
        $prefix,
        $studentAId,
        $outsiderId,
        $studentBId
    ) {
        $jar = p17hJar('instructor-b');
        p17hLogin($base, $jar, $prefix . '.instb@novavix.test', $password, 'en');

        $foreign = p17hHttp($base, $jar, 'GET', '/en/instructor/students/' . $studentBId);
        p17hExpect($foreign['status'] === 404, 'foreign student returned ' . $foreign['status']);

        $outsider = p17hHttp($base, $jar, 'GET', '/en/instructor/students/' . $outsiderId);
        p17hExpect($outsider['status'] === 404, 'outsider returned ' . $outsider['status']);

        $studentJar = p17hJar('student-denied');
        p17hLogin($base, $studentJar, $prefix . '.studenta@novavix.test', $password, 'en');
        $denied = p17hHttp($base, $studentJar, 'GET', '/en/instructor/students/' . $studentAId);
        p17hExpect($denied['status'] === 403, 'student reached instructor detail: ' . $denied['status']);

        return '404 + 404 + 403';
    });

    p17hCheck('admin analytics shows both courses, student links and pending grading', function () use (
        $base,
        $password,
        $prefix,
        $studentAId
    ) {
        $jar = p17hJar('admin');
        p17hLogin($base, $jar, $prefix . '.admin@novavix.test', $password, 'en');

        $response = p17hHttp($base, $jar, 'GET', '/en/admin/analytics');
        p17hExpect($response['status'] === 200, 'analytics status ' . $response['status']);
        p17hPrivate($response, 'admin analytics');
        p17hNoLeak($response['body'], 'admin analytics');

        foreach ([
            'Learning progress insights',
            'Phase17 Course A',
            'Phase17 Course B',
            'Assignments awaiting grading',
            '/en/admin/users/' . $studentAId,
            '/en/admin/assignments/',
        ] as $needle) {
            p17hExpect(str_contains($response['body'], $needle), 'admin analytics missing: ' . $needle);
        }

        return 'admin scope + drilldown links';
    });

    p17hCheck('Arabic dashboard and notifications resolve translated labels', function () use (
        $base,
        $password,
        $prefix
    ) {
        $jar = p17hJar('arabic');
        p17hLogin($base, $jar, $prefix . '.studenta@novavix.test', $password, 'ar');

        $response = p17hHttp($base, $jar, 'GET', '/ar/student');
        p17hExpect($response['status'] === 200, 'Arabic dashboard status ' . $response['status']);
        p17hExpect(str_contains($response['body'], 'dir="rtl"'), 'Arabic page is not RTL');
        foreach (['الواجبات القادمة', 'أحدث الدرجات', 'الإشعارات', 'واجب قادم', 'تم تصحيح'] as $needle) {
            p17hExpect(str_contains($response['body'], $needle), 'Arabic dashboard missing: ' . $needle);
        }

        return 'AR labels + RTL';
    });
} finally {
    if ($courseAId > 0 || $courseBId > 0) {
        $ids = array_values(array_filter([$courseAId, $courseBId]));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $ids);
    }

    foreach (DB::fetchAll("SELECT id FROM nv_users WHERE email LIKE 'phase17.http.%'") as $user) {
        DB::execute('DELETE FROM nv_users WHERE id = ?', [(int) $user['id']]);
    }

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$passed = count(array_filter($results, static fn (array $row): bool => $row['ok']));
$failed = count($results) - $passed;

echo "Novavix Academy — Phase 17 HTTP suite\n";
echo str_repeat('-', 70) . "\n";

foreach ($results as $row) {
    echo ($row['ok'] ? '[PASS] ' : '[FAIL] ') . $row['name']
        . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '') . "\n";
}

echo str_repeat('-', 70) . "\n";
echo 'Phase 17 HTTP: ' . $passed . ' passed, ' . $failed . " failed.\n";

exit($failed === 0 ? 0 : 1);
