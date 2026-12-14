<?php

declare(strict_types=1);

/**
 * Phase 24 — HTTP contract for the new pages and routes.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   C:\xampp\php\php.exe tests/http-phase24.php
 *
 * Test database only. Fixtures use the phase24.http. e-mail prefix and are
 * removed in the finally block. No runtime database is touched.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Lang;

$base = rtrim((string) Config::get('app.url', ''), '');

if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results     = [];
$jars        = [];
$suffix      = bin2hex(random_bytes(5));
$emailBase   = 'phase24.http.' . $suffix . '.';
$questionTok = 'p24question' . $suffix;
$lessonTok   = 'p24lesson' . $suffix;
$password    = 'Phase24Http12345!';
$userIds     = [];
$courseIds   = [];

function p24hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p24hExpect(bool $condition, string $message): void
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
function p24hHttp(string $base, string $jar, string $method, string $path, ?array $data = null, array $headers = ['Accept: text/html']): array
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

    $type = strtolower(implode(',', $raw['content-type'] ?? []));
    $json = str_contains($type, 'application/json') ? json_decode($body, true) : null;

    return ['status' => $status, 'body' => $body, 'headers' => $raw, 'json' => is_array($json) ? $json : null];
}

function p24hHeader(array $response, string $name): string
{
    return (string) (($response['headers'][strtolower($name)][0] ?? ''));
}

function p24hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase24-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p24hLogin(string $base, string $jar, string $email): void
{
    $form = p24hHttp($base, $jar, 'GET', '/ar/login');
    p24hExpect($form['status'] === 200, 'login page returned ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = p24hHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $GLOBALS['password'],
    ]);
    p24hExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p24hToken(string $base, string $jar, string $path): string
{
    $page = p24hHttp($base, $jar, 'GET', $path);
    p24hExpect($page['status'] === 200, 'token page ' . $path . ' returned ' . $page['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $page['body'], $match) === 1) {
        return $match[1];
    }

    if (preg_match('/data-csrf="([a-f0-9]{32,})"/', $page['body'], $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException('no CSRF token on ' . $path . ' (bytes=' . strlen($page['body'])
        . ', form=' . (str_contains($page['body'], 'admin-assignment-form') ? 'yes' : 'no')
        . ', error=' . (str_contains($page['body'], 'alert-nv error') ? 'yes' : 'no') . ')');
}

function p24hRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p24hExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p24hUser(string $role, string $label): int
{
    global $emailBase, $password, $userIds;

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p24hRoleId($role), 'اختبار', $label, $emailBase . $label . '@example.test', password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $userIds[] = $id;

    return $id;
}

function p24hCourse(string $slug, int $instructorId): int
{
    global $courseIds;

    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "1 hour", "0.00", 1, "published", ?, ?, ?)',
        ['دورة المرحلة ' . $slug, $slug, 'ملخص', 'وصف', $instructorId, $instructorId, $instructorId]
    );
    $id = (int) DB::lastInsertId();
    $courseIds[] = $id;

    return $id;
}

$assignmentId = 0;

try {
    Lang::load('ar');

    $adminId      = p24hUser('admin', 'admin');
    $instructorId = p24hUser('instructor', 'inst');
    $otherInstId  = p24hUser('instructor', 'inst2');
    $studentId    = p24hUser('student', 'student');
    $outsiderId   = p24hUser('student', 'outsider');

    $courseId = p24hCourse('p24h-' . $suffix, $instructorId);

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$studentId, $courseId]
    );

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
         VALUES (?, ?, 10, ?, ?)',
        [$courseId, 'قسم ' . $suffix, $instructorId, $instructorId]
    );
    $sectionId = (int) DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, description_ar, content, content_type,
             sort_order, is_free, is_visible, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, "text", 10, 0, 1, ?, ?)',
        [$courseId, $sectionId, 'درس ' . $lessonTok, 'وصف', 'محتوى الدرس السري ' . $lessonTok, $instructorId, $instructorId]
    );

    DB::execute(
        'INSERT INTO nv_course_questions (course_id, user_id, body, status)
         VALUES (?, ?, ?, "open")',
        [$courseId, $studentId, 'سؤال ' . $questionTok . ' عن الدرس']
    );
    $questionId = (int) DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_answers (question_id, user_id, body)
         VALUES (?, ?, ?)',
        [$questionId, $instructorId, 'إجابة ' . $questionTok . ' الواضحة']
    );

    DB::execute(
        'INSERT INTO nv_notifications (user_id, type, title_ar, body_ar, url, dedupe_key)
         VALUES (?, "assignment", ?, ?, ?, ?)',
        [$studentId, 'إشعار واجب ' . $suffix, 'نص الإشعار', 'student/assignments', 'p24h.notify.' . $suffix]
    );

    $guestJar     = p24hJar('guest');
    $adminJar     = p24hJar('admin');
    $instJar      = p24hJar('inst');
    $otherInstJar = p24hJar('inst2');
    $studentJar   = p24hJar('student');
    $outsiderJar  = p24hJar('outsider');

    p24hLogin($base, $adminJar, $emailBase . 'admin@example.test');
    p24hLogin($base, $instJar, $emailBase . 'inst@example.test');
    p24hLogin($base, $otherInstJar, $emailBase . 'inst2@example.test');
    p24hLogin($base, $studentJar, $emailBase . 'student@example.test');
    p24hLogin($base, $outsiderJar, $emailBase . 'outsider@example.test');

    p24hCheck('route gates for activity log and instructor assignments', function () use (
        $base, $guestJar, $adminJar, $instructorId, $instJar, $studentJar
    ): string {
        $guestAudit = p24hHttp($base, $guestJar, 'GET', '/ar/admin/activity-log');
        p24hExpect($guestAudit['status'] === 302 && str_contains(p24hHeader($guestAudit, 'location'), '/login'), 'guest audit ' . $guestAudit['status']);

        $guestAssign = p24hHttp($base, $guestJar, 'GET', '/ar/instructor/assignments');
        p24hExpect($guestAssign['status'] === 302, 'guest instructor assignments ' . $guestAssign['status']);

        p24hExpect(p24hHttp($base, $studentJar, 'GET', '/ar/admin/activity-log')['status'] === 403, 'student reached activity log');
        p24hExpect(p24hHttp($base, $instJar, 'GET', '/ar/admin/activity-log')['status'] === 403, 'instructor reached activity log');
        p24hExpect(p24hHttp($base, $adminJar, 'GET', '/ar/admin/activity-log')['status'] === 200, 'admin activity log failed');

        p24hExpect(p24hHttp($base, $studentJar, 'GET', '/ar/instructor/assignments')['status'] === 403, 'student reached instructor assignments');
        $instPage = p24hHttp($base, $instJar, 'GET', '/ar/instructor/assignments');
        p24hExpect($instPage['status'] === 200, 'instructor assignments ' . $instPage['status']);
        p24hExpect(str_contains($instPage['body'], 'admin-assignment-form'), 'instructor create form missing');
        p24hExpect(str_contains($instPage['body'], 'name="allowed_types[]"'), 'policy fields missing on instructor form');
        $adminPage = p24hHttp($base, $adminJar, 'GET', '/ar/instructor/assignments');
        p24hExpect($adminPage['status'] === 200, 'admin on instructor assignments ' . $adminPage['status']);

        return 'guest 302, role gates 403, forms render';
    });

    p24hCheck('instructor assignment HTTP flow enforces CSRF, validation, policy and ownership', function () use (
        $base, $instJar, $otherInstJar, $courseId, $instructorId, $otherInstId, $studentJar, &$assignmentId
    ): string {
        $noToken = p24hHttp($base, $instJar, 'POST', '/ar/instructor/assignments', [
            'course_id' => (string) $courseId,
            'title_ar'  => 'بدون رمز',
        ]);
        p24hExpect($noToken['status'] === 419, 'missing CSRF returned ' . $noToken['status']);

        $token = p24hToken($base, $instJar, '/ar/instructor/assignments');

        $invalid = p24hHttp($base, $instJar, 'POST', '/ar/instructor/assignments', [
            '_token'             => $token,
            'course_id'          => (string) $courseId,
            'title_ar'           => 'واجب سياسة غير صالح',
            'instructions_ar'    => '',
            'allowed_types'      => ['exe'],
            'max_file_mb'        => '0',
            'allow_resubmission' => '0',
            'max_score'          => '100',
            'due_at'             => '',
            'is_published'       => '1',
        ]);
        p24hExpect($invalid['status'] === 200, 'invalid policy status ' . $invalid['status']);
        p24hExpect(str_contains($invalid['body'], 'field-error'), 'validation errors not shown');
        p24hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignments WHERE course_id = ?', [$courseId]) === 0, 'invalid policy inserted a row');

        $payload = 'واجب <script>alert("x")</script> ' . bin2hex(random_bytes(3));
        $created = p24hHttp($base, $instJar, 'POST', '/ar/instructor/assignments', [
            '_token'             => $token,
            'course_id'          => (string) $courseId,
            'title_ar'           => $payload,
            'instructions_ar'    => 'سلّم PDF فقط ثم لا يمكن الإعادة.',
            'allowed_types'      => ['pdf', 'jpg'],
            'max_file_mb'        => '2',
            'allow_resubmission' => '0',
            'max_score'          => '50',
            'due_at'             => '',
            'is_published'       => '1',
        ]);
        p24hExpect($created['status'] === 302, 'create status ' . $created['status']);
        $location = p24hHeader($created, 'location');
        p24hExpect((string) parse_url($location, PHP_URL_PATH) === '/ar/instructor/assignments', 'unexpected redirect ' . $location);
        $assignmentId = (int) DB::scalar('SELECT MAX(id) FROM nv_assignments WHERE course_id = ?', [$courseId]);
        p24hExpect($assignmentId > 0, 'created assignment id missing');

        $row = DB::fetch('SELECT * FROM nv_assignments WHERE id = ?', [$assignmentId]);
        p24hExpect($row !== null, 'assignment row missing');
        p24hExpect((string) $row['allowed_types'] === 'pdf,jpg', 'allowed_types not stored: ' . $row['allowed_types']);
        p24hExpect((int) $row['max_file_mb'] === 2, 'max_file_mb not stored');
        p24hExpect((int) $row['allow_resubmission'] === 0, 'allow_resubmission not stored');
        p24hExpect((string) $row['created_by'] === (string) $instructorId, 'creator mismatch');

        $detail = p24hHttp($base, $instJar, 'GET', '/ar/instructor/assignments/' . $assignmentId);
        p24hExpect($detail['status'] === 200, 'owner detail ' . $detail['status']);
        p24hExpect(!str_contains($detail['body'], '<script>alert("x")</script>'), 'raw script rendered');
        p24hExpect(str_contains($detail['body'], '&lt;script&gt;'), 'escaped title missing');
        p24hExpect(str_contains($detail['body'], e(__('admin.assignments.policy.resubmission_no'))), 'policy summary missing');

        $otherToken = p24hToken($base, $otherInstJar, '/ar/account');
        $foreign = p24hHttp($base, $otherInstJar, 'POST', '/ar/instructor/assignments', [
            '_token'    => $otherToken,
            'course_id' => (string) $courseId,
            'title_ar'  => 'تعدي',
            'max_score' => '100',
        ]);
        p24hExpect($foreign['status'] === 403, 'foreign create status ' . $foreign['status']);
        p24hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignments WHERE course_id = ?', [$courseId]) === 1, 'foreign create inserted a row');
        p24hExpect(p24hHttp($base, $otherInstJar, 'GET', '/ar/instructor/assignments/' . $assignmentId)['status'] === 403, 'foreign detail not 403');
        p24hExpect(p24hHttp($base, $studentJar, 'GET', '/ar/instructor/assignments/' . $assignmentId)['status'] === 403, 'student reached assignment detail');

        return 'assignment #' . $assignmentId . ' policy stored; ownership enforced';
    });

    p24hCheck('admin audit log filters by action/actor/date and sanitizes bad input', function () use (
        $base, $adminJar, $instructorId, &$assignmentId
    ): string {
        $from = date('d/m/Y', strtotime('-1 day'));
        $to   = date('d/m/Y', strtotime('+1 day'));
        $page = p24hHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/activity-log?action=assignment.update&actor=' . $instructorId . '&from=' . rawurlencode($from) . '&to=' . rawurlencode($to)
        );
        p24hExpect($page['status'] === 200, 'filtered audit page ' . $page['status']);
        p24hExpect(str_contains($page['body'], e(__('phase24.audit.actions.assignment_update'))), 'action label missing');
        p24hExpect(str_contains($page['body'], '#' . $assignmentId), 'assignment target missing from audit page');
        p24hExpect(str_contains($page['body'], e(__('phase24.audit.privacy_note'))), 'privacy note missing');

        $bad = p24hHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/activity-log?action=' . rawurlencode('<script>alert(1)</script>') . '&actor=abc&from=not-a-date&to=99/99/9999&page=-3'
        );
        p24hExpect($bad['status'] === 200, 'sanitized audit page ' . $bad['status']);
        p24hExpect(!str_contains($bad['body'], '<script>alert(1)</script>'), 'raw filter echoed');

        return 'filtered target #' . $assignmentId . '; invalid filters ignored';
    });

    p24hCheck('admin assignment pages expose policy controls and admin can create', function () use (
        $base, $adminJar, $courseId, &$assignmentId
    ): string {
        $index = p24hHttp($base, $adminJar, 'GET', '/ar/admin/assignments');
        p24hExpect($index['status'] === 200, 'admin assignments ' . $index['status']);
        p24hExpect(str_contains($index['body'], 'name="max_file_mb"'), 'admin policy size input missing');
        p24hExpect(str_contains($index['body'], 'name="allow_resubmission"'), 'admin resubmission input missing');

        $token = p24hToken($base, $adminJar, '/ar/admin/assignments');
        $created = p24hHttp($base, $adminJar, 'POST', '/ar/admin/assignments', [
            '_token'             => $token,
            'course_id'          => (string) $courseId,
            'title_ar'           => 'واجب المشرف ' . bin2hex(random_bytes(3)),
            'instructions_ar'    => 'من لوحة الإدارة.',
            'allowed_types'      => ['zip'],
            'max_file_mb'        => '',
            'allow_resubmission' => '1',
            'max_score'          => '20',
            'due_at'             => '',
            'is_published'       => '1',
        ]);
        p24hExpect($created['status'] === 302, 'admin create status ' . $created['status']);
        $adminAssignmentId = (int) DB::scalar('SELECT MAX(id) FROM nv_assignments WHERE course_id = ?', [$courseId]);
        p24hExpect($adminAssignmentId > $assignmentId, 'admin assignment not stored');
        p24hExpect(
            (string) DB::scalar('SELECT allowed_types FROM nv_assignments WHERE id = ?', [$adminAssignmentId]) === 'zip',
            'admin policy not stored'
        );

        DB::execute('DELETE FROM nv_assignments WHERE id = ?', [$adminAssignmentId]);

        return 'policy controls render; admin create stored zip policy';
    });

    p24hCheck('student growth pages render assignments, filtered notifications, goals and timeline', function () use (
        $base, $studentJar, $suffix, &$assignmentId
    ): string {
        $assignments = p24hHttp($base, $studentJar, 'GET', '/ar/student/assignments');
        p24hExpect($assignments['status'] === 200, 'student assignments ' . $assignments['status']);
        p24hExpect(str_contains($assignments['body'], e(__('admin.assignments.file_types.pdf'))), 'type hint missing');
        p24hExpect(str_contains($assignments['body'], e(__('student.assignments.max_mb', ['mb' => 2]))), 'per-assignment size hint missing');
        p24hExpect(str_contains($assignments['body'], 'accept=".pdf,.jpg"'), 'accept attribute missing');
        p24hExpect(str_contains($assignments['body'], e(__('student.assignments.single_attempt'))), 'single attempt badge missing');
        p24hExpect(!str_contains($assignments['body'], '<script>alert("x")</script>'), 'raw assignment title rendered');

        $filtered = p24hHttp($base, $studentJar, 'GET', '/ar/student/notifications?type=assignment&status=unread');
        p24hExpect($filtered['status'] === 200, 'filtered notifications ' . $filtered['status']);
        p24hExpect(str_contains($filtered['body'], 'إشعار واجب ' . $suffix), 'fixture notification missing');
        $invalid = p24hHttp($base, $studentJar, 'GET', '/ar/student/notifications?type=' . rawurlencode('<x>') . '&status=nope&page=0');
        p24hExpect($invalid['status'] === 200, 'invalid notification filters ' . $invalid['status']);

        $token = p24hToken($base, $studentJar, '/ar/student/notifications');
        $readAll = p24hHttp($base, $studentJar, 'POST', '/ar/student/notifications/read-all', ['_token' => $token]);
        p24hExpect($readAll['status'] === 302, 'read-all status ' . $readAll['status']);
        p24hExpect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_notifications WHERE user_id = (SELECT id FROM nv_users WHERE email = ?) AND read_at IS NULL', [$GLOBALS['emailBase'] . 'student@example.test']) === 0,
            'read-all left unread rows'
        );

        $goals = p24hHttp($base, $studentJar, 'GET', '/ar/student/goals');
        p24hExpect($goals['status'] === 200, 'goals page ' . $goals['status']);

        $activity = p24hHttp($base, $studentJar, 'GET', '/ar/student/activity?filter=assignments&page=1');
        p24hExpect($activity['status'] === 200, 'activity page ' . $activity['status']);
        $badActivity = p24hHttp($base, $studentJar, 'GET', '/ar/student/activity?filter=bogus&page=abc');
        p24hExpect($badActivity['status'] === 200, 'invalid activity filter ' . $badActivity['status']);

        return 'assignments policy hints + notifications filter/read-all + goals + timeline';
    });

    p24hCheck('search questions respects enrollment and guest UI hides the type', function () use (
        $base, $studentJar, $outsiderJar, $guestJar, $questionTok
    ): string {
        $enrolled = p24hHttp($base, $studentJar, 'GET', '/ar/search?q=' . rawurlencode($questionTok) . '&type=questions');
        p24hExpect($enrolled['status'] === 200, 'enrolled question search ' . $enrolled['status']);
        p24hExpect(str_contains($enrolled['body'], 'سؤال ' . $questionTok), 'enrolled question missing');
        p24hExpect(str_contains($enrolled['body'], e(__('phase24.search.answers_count', ['count' => 1]))), 'answer count missing');

        $outsider = p24hHttp($base, $outsiderJar, 'GET', '/ar/search?q=' . rawurlencode($questionTok) . '&type=questions');
        p24hExpect($outsider['status'] === 200, 'outsider question search ' . $outsider['status']);
        p24hExpect(!str_contains($outsider['body'], 'سؤال ' . $questionTok), 'outsider saw enrolled question');
        p24hExpect(!str_contains($outsider['body'], 'إجابة ' . $questionTok), 'outsider saw answer text');

        $guest = p24hHttp($base, $guestJar, 'GET', '/ar/search?q=' . rawurlencode($questionTok));
        p24hExpect($guest['status'] === 200, 'guest search ' . $guest['status']);
        p24hExpect(!str_contains($guest['body'], 'type=' . rawurlencode('questions')) && !str_contains($guest['body'], 'value="questions"'), 'guest search shows questions filter');
        p24hExpect(!str_contains($guest['body'], 'سؤال ' . $questionTok), 'guest saw question body');
        p24hExpect(!str_contains($guest['body'], 'إجابة ' . $questionTok), 'guest saw question answer');

        return 'enrolled finds question + answer count; outsider/guest gated';
    });

    p24hCheck('instructor dashboard renders Phase 24 analytics from real rows', function () use (
        $base, $instJar, $courseId
    ): string {
        $page = p24hHttp($base, $instJar, 'GET', '/ar/instructor');
        p24hExpect($page['status'] === 200, 'instructor dashboard ' . $page['status']);
        foreach (['active_students', 'most_viewed', 'dropoff', 'avg_quiz_score', 'submission_rate'] as $key) {
            $label = Lang::line('phase24.analytics.' . $key);
            p24hExpect($label !== '' && $label !== 'phase24.analytics.' . $key, 'unresolved analytics key ' . $key);
            p24hExpect(str_contains($page['body'], e($label)), 'analytics label missing: ' . $key);
        }

        return 'new analytics cards/tables rendered';
    });
} finally {
    foreach ($courseIds as $courseIdToClean) {
        try { DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseIdToClean]); } catch (Throwable $e) {}
    }

    if ($userIds !== []) {
        try {
            DB::execute(
                'DELETE FROM nv_activity_log WHERE actor_user_id IN ('
                . implode(',', array_fill(0, count($userIds), '?')) . ')',
                $userIds
            );
        } catch (Throwable $e) {}
    }

    try { DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase24.http.%@example.test'"); } catch (Throwable $e) {}

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$passed = 0;
$failed = 0;
echo "Novavix Academy — Phase 24 HTTP suite\n";
echo str_repeat('-', 72) . "\n";
foreach ($results as $row) {
    if ($row['ok']) {
        $passed++;
        echo "[PASS] {$row['name']}" . ($row['detail'] !== '' ? " — {$row['detail']}" : '') . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$row['name']} — {$row['detail']}\n";
    }
}
echo str_repeat('-', 72) . "\n";
echo "Phase 24 HTTP: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
