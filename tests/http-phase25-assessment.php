<?php

declare(strict_types=1);

/**
 * Phase 25.8 — HTTP contract for assessment policy admin UI, optional
 * assignments/exemptions, student eligibility breakdown and instructor/admin
 * per-student assessment visibility.
 *
 * Run (test server must listen on 127.0.0.1:8099):
 *   C:\xampp\php\php.exe tests/http-phase25-assessment.php
 *
 * Isolated *_test database only; fixtures removed in finally.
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
    fwrite(STDERR, "app.url is not configured.\n");
    exit(1);
}

$results = [];
$jars = [];
$userIds = [];
$courseIds = [];
$suffix = bin2hex(random_bytes(5));
$emailBase = 'phase25.http.assess.' . $suffix . '.';
$password = 'Phase25Http12345!';
$createdOptionalId = 0;

function p25qCheck(string $name, callable $test): void
{
    global $results;
    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p25qExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{status:int, body:string, headers:array<string,array<int,string>>} */
function p25qHttp(string $base, string $jar, string $method, string $path, ?array $data = null): array
{
    $ch = curl_init($base . $path);
    $raw = [];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_HTTPHEADER => ['Accept: text/html, application/json'],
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
    curl_close($ch);
    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function p25qHeader(array $response, string $name): string
{
    return (string) ($response['headers'][strtolower($name)][0] ?? '');
}

function p25qJar(string $name): string
{
    global $jars;
    $jar = NV_BASE_PATH . '/storage/temp/phase25-assess-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);
    return $jar;
}

function p25qLogin(string $base, string $jar, string $email): void
{
    global $password;
    $form = p25qHttp($base, $jar, 'GET', '/ar/login');
    p25qExpect($form['status'] === 200, 'login page ' . $form['status']);
    p25qExpect(preg_match('/name="_token" value="([a-f0-9]{32,})"/', $form['body'], $m) === 1, 'login token missing');
    $login = p25qHttp($base, $jar, 'POST', '/ar/login', [
        '_token' => $m[1],
        'email' => $email,
        'password' => $password,
    ]);
    p25qExpect($login['status'] === 302, 'login ' . $email . ' status ' . $login['status']);
}

function p25qToken(string $base, string $jar, string $path): string
{
    $page = p25qHttp($base, $jar, 'GET', $path);
    p25qExpect($page['status'] === 200, 'token page ' . $path . ' status ' . $page['status']);
    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $page['body'], $m) === 1) {
        return $m[1];
    }
    if (preg_match('/data-csrf="([a-f0-9]{32,})"/', $page['body'], $m) === 1) {
        return $m[1];
    }
    throw new RuntimeException('no CSRF on ' . $path);
}

function p25qFollow(string $base, string $jar, array $response): array
{
    $location = p25qHeader($response, 'location');
    $path = (string) (parse_url($location, PHP_URL_PATH) ?: '/');
    return p25qHttp($base, $jar, 'GET', $path);
}

function p25qRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p25qExpect($id > 0, 'role missing ' . $name);
    return $id;
}

function p25qUser(string $role, string $label): int
{
    global $emailBase, $password, $userIds;
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p25qRoleId($role), 'اختبار', $label, $emailBase . $label . '@example.test', password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $userIds[] = $id;
    return $id;
}

function p25qCourse(string $slug, string $title, int $instructorId, int $adminId): int
{
    global $courseIds;
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "1 hour", "0.00", 1, "published", ?, ?, ?)',
        [$title, $slug, 'ملخص ' . $slug, 'وصف ' . $slug, $instructorId, $adminId, $adminId]
    );
    $id = (int) DB::lastInsertId();
    $courseIds[] = $id;
    return $id;
}

function p25qLesson(int $courseId, string $title, int $sort, int $adminId): int
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?)',
        [$courseId, 'قسم ' . $title, $sort, $adminId, $adminId]
    );
    $sectionId = (int) DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, description_ar, content, content_type,
             sort_order, is_free, is_visible, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, "text", ?, 1, 1, ?, ?)',
        [$courseId, $sectionId, $title, 'وصف ' . $title, 'محتوى ' . $title, $sort, $adminId, $adminId]
    );
    return (int) DB::lastInsertId();
}

try {
    Lang::load('ar');

    $adminId = p25qUser('admin', 'admin');
    $instructorId = p25qUser('instructor', 'inst');
    $otherInstId = p25qUser('instructor', 'inst2');
    $studentId = p25qUser('student', 'student');
    $outsiderId = p25qUser('student', 'outsider');

    $courseTitle = 'كورس تقييم المرحلة 25 ' . $suffix;
    $otherCourseTitle = 'كورس آخر ' . $suffix;
    $courseA = p25qCourse('p25-assess-a-' . $suffix, $courseTitle, $instructorId, $adminId);
    $courseB = p25qCourse('p25-assess-b-' . $suffix, $otherCourseTitle, $otherInstId, $adminId);

    $lesson1 = p25qLesson($courseA, 'درس تقييم 1 ' . $suffix, 10, $adminId);
    p25qLesson($courseA, 'درس تقييم 2 ' . $suffix, 20, $adminId);

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$studentId, $courseA]
    );
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, 600, NOW())',
        [$studentId, $courseA, $lesson1]
    );

    // Required assignment (direct fixture) so one mandatory assignment stays pending.
    DB::execute(
        'INSERT INTO nv_assignments
            (course_id, title_ar, instructions_ar, max_score, due_at, is_published, created_by,
             allowed_types, max_file_mb, allow_resubmission, allow_text, allow_files, allow_links, is_optional)
         VALUES (?, ?, ?, 100, NULL, 1, ?, "pdf", 1, 1, 1, 1, 0, 0)',
        [$courseA, 'واجب إلزامي ' . $suffix, 'تعليمات', $instructorId]
    );

    $adminJar = p25qJar('admin');
    $instJar = p25qJar('inst');
    $otherInstJar = p25qJar('inst2');
    $studentJar = p25qJar('student');
    $outsiderJar = p25qJar('outsider');
    $guestJar = p25qJar('guest');

    p25qLogin($base, $adminJar, $emailBase . 'admin@example.test');
    p25qLogin($base, $instJar, $emailBase . 'inst@example.test');
    p25qLogin($base, $otherInstJar, $emailBase . 'inst2@example.test');
    p25qLogin($base, $studentJar, $emailBase . 'student@example.test');
    p25qLogin($base, $outsiderJar, $emailBase . 'outsider@example.test');

    $studentEmail = $emailBase . 'student@example.test';

    p25qCheck('admin assessment policy UI and endpoint permissions', function () use (
        $base, $adminJar, $instJar, $otherInstJar, $studentJar, $guestJar, $courseA, $courseTitle
    ): string {
        $page = p25qHttp($base, $adminJar, 'GET', '/ar/admin/certificates');
        p25qExpect($page['status'] === 200, 'admin certificates page ' . $page['status']);
        foreach ([
            'data-assessment-policy',
            'data-supported="1"',
            'name="lessons_weight"',
            'name="assignments_weight"',
            'name="quizzes_weight"',
            'name="assignment_average_policy"',
            'name="resubmission_scoring"',
            'name="min_progress"',
            'name="min_assignment_avg"',
            'name="min_quiz_avg"',
            'name="min_final_grade"',
            'name="require_assignments"',
            'name="require_quizzes"',
            'data-assessment-course',
            'data-assessment-policy-form',
        ] as $needle) {
            p25qExpect(str_contains($page['body'], $needle), 'admin policy UI missing ' . $needle);
        }
        p25qExpect(str_contains(p25qHeader($page, 'x-robots-tag'), 'noindex'), 'admin page missing noindex');
        p25qExpect(str_contains($page['body'], e($courseTitle)), 'course missing from policy selector');

        $json = p25qHttp($base, $adminJar, 'GET', '/ar/admin/certificates/course-policy?course_id=' . $courseA);
        p25qExpect($json['status'] === 200, 'policy GET status ' . $json['status']);
        $data = json_decode($json['body'], true);
        p25qExpect(is_array($data) && ($data['ok'] ?? false) === true, 'policy GET invalid json: ' . substr($json['body'], 0, 200));
        p25qExpect(($data['data']['supported'] ?? false) === true, 'policy GET not supported');
        p25qExpect(($data['data']['stored'] ?? true) === false, 'policy unexpectedly stored');
        p25qExpect((int) ($data['data']['policy']['lessons_weight'] ?? 0) === 40, 'default lessons weight mismatch');
        p25qExpect((int) ($data['data']['policy']['assignments_weight'] ?? 0) === 30, 'default assignments weight mismatch');
        p25qExpect((int) ($data['data']['policy']['quizzes_weight'] ?? 0) === 30, 'default quizzes weight mismatch');

        p25qExpect(p25qHttp($base, $adminJar, 'GET', '/ar/admin/certificates/course-policy')['status'] === 404, 'missing course_id not 404');
        p25qExpect(p25qHttp($base, $adminJar, 'GET', '/ar/admin/certificates/course-policy?course_id=999999999')['status'] === 404, 'unknown course not 404');

        $guest = p25qHttp($base, $guestJar, 'GET', '/ar/admin/certificates/course-policy?course_id=' . $courseA);
        p25qExpect($guest['status'] !== 200, 'guest read policy endpoint');
        $inst = p25qHttp($base, $instJar, 'GET', '/ar/admin/certificates/course-policy?course_id=' . $courseA);
        p25qExpect($inst['status'] === 403, 'instructor read admin policy endpoint: ' . $inst['status']);
        $student = p25qHttp($base, $studentJar, 'GET', '/ar/admin/certificates/course-policy?course_id=' . $courseA);
        p25qExpect($student['status'] === 403, 'student read admin policy endpoint: ' . $student['status']);
        return 'panel fields, defaults 40/30/30, gates enforced';
    });

    p25qCheck('policy save CSRF, validation, persistence and admin-only write gate', function () use (
        $base, $adminJar, $instJar, $studentJar, $courseA, $courseB
    ): string {
        $payload = [
            'course_id' => (string) $courseA,
            'lessons_weight' => '40',
            'assignments_weight' => '30',
            'quizzes_weight' => '30',
            'assignment_average_policy' => 'graded_only',
            'resubmission_scoring' => 'best',
            'min_progress' => '50',
            'require_assignments' => '1',
            'min_assignment_avg' => '60',
            'require_quizzes' => '0',
            'min_quiz_avg' => '60',
            'min_final_grade' => '0',
        ];

        $noToken = p25qHttp($base, $adminJar, 'POST', '/ar/admin/certificates/course-policy', $payload);
        p25qExpect($noToken['status'] === 419, 'policy POST without CSRF: ' . $noToken['status']);

        $token = p25qToken($base, $adminJar, '/ar/admin/certificates');

        foreach ([$studentJar, $instJar] as $jar) {
            $denied = p25qHttp($base, $jar, 'POST', '/ar/admin/certificates/course-policy', $payload + ['_token' => $token]);
            p25qExpect(in_array($denied['status'], [403, 419], true), 'non-admin policy save status ' . $denied['status']);
        }

        $badSum = p25qHttp($base, $adminJar, 'POST', '/ar/admin/certificates/course-policy', array_merge($payload, [
            '_token' => $token,
            'quizzes_weight' => '20',
        ]));
        p25qExpect($badSum['status'] === 302, 'bad weights status ' . $badSum['status']);
        $badPage = p25qFollow($base, $adminJar, $badSum);
        $expectedError = (string) Lang::line('admin.certificates.eligibility.errors.weights_sum');
        p25qExpect(str_contains($badPage['body'], e($expectedError)), 'weights sum error flash missing');
        p25qExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_assessment_policies WHERE course_id = ?', [$courseA]) === 0, 'invalid policy persisted');

        $saved = p25qHttp($base, $adminJar, 'POST', '/ar/admin/certificates/course-policy', array_merge($payload, [
            '_token' => $token,
            'lessons_weight' => '50',
            'assignments_weight' => '30',
            'quizzes_weight' => '20',
            'assignment_average_policy' => 'zero_ungraded',
            'resubmission_scoring' => 'latest',
            'min_progress' => '50',
        ]));
        p25qExpect($saved['status'] === 302, 'policy save status ' . $saved['status']);
        $page = p25qFollow($base, $adminJar, $saved);
        $expectedSaved = (string) Lang::line('admin.certificates.eligibility.course_saved');
        p25qExpect(str_contains($page['body'], e($expectedSaved)), 'policy saved flash missing');

        $json = p25qHttp($base, $adminJar, 'GET', '/ar/admin/certificates/course-policy?course_id=' . $courseA);
        $data = json_decode($json['body'], true);
        p25qExpect(($data['data']['stored'] ?? false) === true, 'policy not stored');
        p25qExpect((int) ($data['data']['policy']['lessons_weight'] ?? 0) === 50, 'stored lessons weight mismatch');
        p25qExpect((int) ($data['data']['policy']['quizzes_weight'] ?? 0) === 20, 'stored quizzes weight mismatch');
        p25qExpect((string) ($data['data']['policy']['assignment_average_policy'] ?? '') === 'zero_ungraded', 'stored average policy mismatch');
        p25qExpect((string) ($data['data']['policy']['resubmission_scoring'] ?? '') === 'latest', 'stored scoring mismatch');
        p25qExpect((int) ($data['data']['policy']['min_progress'] ?? 0) === 50, 'stored min progress mismatch');

        $otherJson = p25qHttp($base, $adminJar, 'GET', '/ar/admin/certificates/course-policy?course_id=' . $courseB);
        $otherData = json_decode($otherJson['body'], true);
        p25qExpect(($otherData['data']['stored'] ?? true) === false, 'policy leaked across courses');
        p25qExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_assessment_policies WHERE course_id = ?', [$courseB]) === 0, 'other course policy row created');
        return 'CSRF 419, bad sum blocked, saved 50/30/20 zero_ungraded latest';
    });

    p25qCheck('optional assignment via admin HTTP and detail UI', function () use (
        $base, $adminJar, $instJar, $studentJar, $courseA, $suffix, &$createdOptionalId
    ): string {
        $token = p25qToken($base, $adminJar, '/ar/admin/assignments');
        $title = 'واجب اختياري HTTP ' . $suffix;

        $studentCreate = p25qHttp($base, $studentJar, 'POST', '/ar/admin/assignments', [
            '_token' => $token,
            'course_id' => (string) $courseA,
            'title_ar' => 'محاولة طالب',
        ]);
        p25qExpect($studentCreate['status'] === 403, 'student created assignment: ' . $studentCreate['status']);

        $created = p25qHttp($base, $adminJar, 'POST', '/ar/admin/assignments', [
            '_token' => $token,
            'course_id' => (string) $courseA,
            'title_ar' => $title,
            'instructions_ar' => 'تعليمات الواجب الاختياري',
            'allowed_types' => ['pdf'],
            'max_file_mb' => '1',
            'allow_resubmission' => '1',
            'max_score' => '100',
            'is_published' => '1',
            'is_optional' => '1',
            'deadline_preset' => 'none',
            'due_at' => '',
            'lesson_id' => '',
            'max_attempts' => '2',
            'late_policy' => 'block',
            'allow_text' => '1',
            'allow_files' => '1',
            'allow_links' => '0',
        ]);
        p25qExpect($created['status'] === 302, 'optional create status ' . $created['status']);

        $row = DB::fetch('SELECT id, is_optional FROM nv_assignments WHERE course_id = ? AND title_ar = ? LIMIT 1', [$courseA, $title]);
        p25qExpect($row !== null, 'optional assignment row not created');
        $createdOptionalId = (int) $row['id'];
        p25qExpect((int) $row['is_optional'] === 1, 'is_optional not stored via HTTP');

        $detail = p25qHttp($base, $adminJar, 'GET', '/ar/admin/assignments/' . $createdOptionalId);
        p25qExpect($detail['status'] === 200, 'optional detail status ' . $detail['status']);
        $optionalLabel = (string) Lang::line('admin.assignments.optional_yes');
        $exemptionsTitle = (string) Lang::line('admin.assignments.exemptions.title');
        p25qExpect(str_contains($detail['body'], e($optionalLabel)), 'optional badge missing on detail');
        p25qExpect(str_contains($detail['body'], e($exemptionsTitle)), 'exemptions section missing on detail');
        p25qExpect(str_contains($detail['body'], 'name="is_optional"'), 'optional checkbox missing in edit form');

        $instDetail = p25qHttp($base, $instJar, 'GET', '/ar/instructor/assignments/' . $createdOptionalId);
        p25qExpect($instDetail['status'] === 200, 'owning instructor detail status ' . $instDetail['status']);
        p25qExpect(str_contains($instDetail['body'], e($exemptionsTitle)), 'instructor exemptions section missing');

        $studentDetail = p25qHttp($base, $studentJar, 'GET', '/ar/admin/assignments/' . $createdOptionalId);
        p25qExpect($studentDetail['status'] === 403, 'student reached admin assignment detail');
        return 'optional id=' . $createdOptionalId . ' badge/exemptions UI present';
    });

    p25qCheck('exemption HTTP add/remove and permission boundaries', function () use (
        $base, $adminJar, $instJar, $otherInstJar, $studentJar, $courseA, $createdOptionalId, $studentEmail
    ): string {
        p25qExpect($createdOptionalId > 0, 'optional fixture missing');

        $adminToken = p25qToken($base, $adminJar, '/ar/admin/assignments/' . $createdOptionalId);
        $instToken = p25qToken($base, $instJar, '/ar/instructor/assignments/' . $createdOptionalId);

        $studentAdd = p25qHttp($base, $studentJar, 'POST', '/ar/instructor/assignments/' . $createdOptionalId . '/exemptions', [
            '_token' => $instToken,
            'email' => $studentEmail,
            'reason' => 'طالب',
        ]);
        p25qExpect($studentAdd['status'] === 403, 'student exemption POST status ' . $studentAdd['status']);

        $foreignToken = p25qToken($base, $otherInstJar, '/ar/instructor/assignments');
        $foreign = p25qHttp($base, $otherInstJar, 'POST', '/ar/instructor/assignments/' . $createdOptionalId . '/exemptions', [
            '_token' => $foreignToken,
            'email' => $studentEmail,
            'reason' => 'دخيل',
        ]);
        p25qExpect($foreign['status'] === 302, 'foreign exemption POST status ' . $foreign['status']);
        $foreignPage = p25qFollow($base, $otherInstJar, $foreign);
        $failedLabel = (string) Lang::line('admin.assignments.flash.action_failed');
        p25qExpect(str_contains($foreignPage['body'], e($failedLabel)), 'foreign exemption did not flash failure');
        p25qExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_exemptions WHERE assignment_id = ?', [$createdOptionalId]) === 0, 'foreign instructor created exemption');

        $noToken = p25qHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $createdOptionalId . '/exemptions', [
            'email' => $studentEmail,
        ]);
        p25qExpect($noToken['status'] === 419, 'exemption POST without CSRF status ' . $noToken['status']);

        $badEmail = p25qHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $createdOptionalId . '/exemptions', [
            '_token' => $instToken,
            'email' => 'bad-email',
        ]);
        $badPage = p25qFollow($base, $instJar, $badEmail);
        $invalidLabel = (string) Lang::line('admin.assignments.errors.invalid_email');
        p25qExpect(str_contains($badPage['body'], e($invalidLabel)), 'invalid email flash missing');

        $added = p25qHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $createdOptionalId . '/exemptions', [
            '_token' => $instToken,
            'email' => $studentEmail,
            'reason' => 'ظرف خاص',
        ]);
        p25qExpect($added['status'] === 302, 'exemption add status ' . $added['status']);
        $addedPage = p25qFollow($base, $instJar, $added);
        $addedLabel = (string) Lang::line('admin.assignments.flash.exemption_added');
        p25qExpect(str_contains($addedPage['body'], e($addedLabel)), 'exemption added flash missing');
        p25qExpect(str_contains($addedPage['body'], $studentEmail), 'exempted student email missing from detail');

        $row = DB::fetch('SELECT id FROM nv_assignment_exemptions WHERE assignment_id = ? AND user_id = (SELECT id FROM nv_users WHERE email = ?)', [$createdOptionalId, $studentEmail]);
        p25qExpect($row !== null, 'exemption row missing');
        $exemptionId = (int) $row['id'];

        $foreignRemove = p25qHttp($base, $otherInstJar, 'POST', '/ar/instructor/assignments/' . $createdOptionalId . '/exemptions/' . $exemptionId . '/delete', [
            '_token' => $foreignToken,
        ]);
        p25qExpect($foreignRemove['status'] === 302, 'foreign remove status ' . $foreignRemove['status']);
        p25qExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_exemptions WHERE id = ?', [$exemptionId]) === 1, 'foreign instructor removed exemption');

        $removed = p25qHttp($base, $adminJar, 'POST', '/ar/admin/assignments/' . $createdOptionalId . '/exemptions/' . $exemptionId . '/delete', [
            '_token' => $adminToken,
        ]);
        p25qExpect($removed['status'] === 302, 'exemption remove status ' . $removed['status']);
        $removedPage = p25qFollow($base, $adminJar, $removed);
        $removedLabel = (string) Lang::line('admin.assignments.flash.exemption_removed');
        p25qExpect(str_contains($removedPage['body'], e($removedLabel)), 'exemption removed flash missing');
        p25qExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_exemptions WHERE id = ?', [$exemptionId]) === 0, 'exemption row not deleted');
        return 'CSRF 419, invalid email blocked, owner add OK, foreign denied, admin remove OK';
    });

    p25qCheck('student certificates page shows own assessment breakdown only', function () use (
        $base, $studentJar, $outsiderJar, $courseTitle, $otherCourseTitle, $studentEmail
    ): string {
        $page = p25qHttp($base, $studentJar, 'GET', '/ar/student/certificates');
        p25qExpect($page['status'] === 200, 'student certificates status ' . $page['status']);
        foreach ([
            'student-assessment-section',
            'student-assessment-card',
            e($courseTitle),
            e((string) Lang::line('student.certificates.assessment.title')),
            e((string) Lang::line('student.certificates.assessment.watch')),
            e((string) Lang::line('student.certificates.assessment.assignment_completion')),
            e((string) Lang::line('student.certificates.assessment.assignment_average')),
            e((string) Lang::line('student.certificates.assessment.quiz_average')),
            e((string) Lang::line('student.certificates.assessment.final_grade')),
            e((string) Lang::line('student.certificates.assessment.remaining')),
        ] as $needle) {
            p25qExpect(str_contains($page['body'], $needle), 'student assessment page missing ' . $needle);
        }
        p25qExpect(str_contains($page['body'], '50%'), 'student progress/final 50% missing');
        p25qExpect(!str_contains($page['body'], e($otherCourseTitle)), 'other course assessment leaked to student');

        $outsider = p25qHttp($base, $outsiderJar, 'GET', '/ar/student/certificates');
        p25qExpect($outsider['status'] === 200, 'outsider certificates status ' . $outsider['status']);
        p25qExpect(!str_contains($outsider['body'], e($courseTitle)), 'course title leaked to outsider');
        p25qExpect(!str_contains($outsider['body'], $studentEmail), 'student email leaked to outsider');
        return 'own breakdown rendered; outsider sees no other student/course';
    });

    p25qCheck('admin and instructor see per-student assessment with ownership gates', function () use (
        $base, $adminJar, $instJar, $otherInstJar, $studentJar, $courseA, $studentId, $courseTitle
    ): string {
        $adminPage = p25qHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $courseA . '/students/' . $studentId);
        p25qExpect($adminPage['status'] === 200, 'admin student detail status ' . $adminPage['status']);
        foreach ([
            'cs-assessment-panel',
            e((string) Lang::line('student.certificates.assessment.title')),
            e((string) Lang::line('student.certificates.assessment.watch')),
            e((string) Lang::line('student.certificates.assessment.final_grade')),
        ] as $needle) {
            p25qExpect(str_contains($adminPage['body'], $needle), 'admin student page missing ' . $needle);
        }
        p25qExpect(str_contains($adminPage['body'], '50%'), 'admin detail missing computed 50%');

        $json = p25qHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $courseA . '/students/' . $studentId . '/data');
        p25qExpect($json['status'] === 200, 'admin detail JSON status ' . $json['status']);
        $data = json_decode($json['body'], true);
        p25qExpect(is_array($data) && ($data['ok'] ?? false) === true, 'detail JSON invalid');
        p25qExpect(($data['assessment']['ok'] ?? false) === true, 'assessment missing from JSON');
        p25qExpect((int) ($data['assessment']['metrics']['progress_percent'] ?? -1) === 50, 'JSON progress mismatch');
        p25qExpect(in_array('require_assignments', (array) ($data['assessment']['conditions_remaining'] ?? []), true), 'pending required condition missing');

        $instPage = p25qHttp($base, $instJar, 'GET', '/ar/instructor/courses/' . $courseA . '/students/' . $studentId);
        p25qExpect($instPage['status'] === 200, 'owning instructor detail status ' . $instPage['status']);
        $instJson = p25qHttp($base, $instJar, 'GET', '/ar/instructor/courses/' . $courseA . '/students/' . $studentId . '/data');
        p25qExpect($instJson['status'] === 200, 'owning instructor JSON status ' . $instJson['status']);

        p25qExpect(p25qHttp($base, $otherInstJar, 'GET', '/ar/instructor/courses/' . $courseA . '/students/' . $studentId . '/data')['status'] === 403, 'foreign instructor read detail JSON');
        p25qExpect(p25qHttp($base, $studentJar, 'GET', '/ar/admin/courses/' . $courseA . '/students/' . $studentId . '/data')['status'] === 403, 'student read admin detail JSON');
        return 'progress=50, pending condition present, ownership 403 enforced';
    });
} finally {
    try {
        if ($userIds !== []) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $ph . ')', $userIds);
            DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $ph . ')', $userIds);
        }
        if ($courseIds !== []) {
            $ph = implode(',', array_fill(0, count($courseIds), '?'));
            DB::execute('DELETE FROM nv_course_assessment_policies WHERE course_id IN (' . $ph . ')', $courseIds);
            DB::execute('DELETE FROM nv_certificates WHERE course_id IN (' . $ph . ')', $courseIds);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $ph . ')', $courseIds);
        }
        if ($userIds !== []) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $ph . ') OR target_type = "user" AND target_id IN (' . $ph . ')', array_merge($userIds, $userIds));
            DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $ph . ')', $userIds);
            DB::execute('DELETE FROM nv_users WHERE id IN (' . $ph . ')', $userIds);
        }
        foreach ($jars as $jar) {
            @unlink($jar);
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, 'cleanup: ' . $exception->getMessage() . "\n");
    }
}

$passed = 0;
$failed = 0;
foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo 'PASS  ' . $result['name'] . '  [' . $result['detail'] . "]\n";
    } else {
        $failed++;
        echo 'FAIL  ' . $result['name'] . '  -> ' . $result['detail'] . "\n";
    }
}
echo "\n{$passed}/" . ($passed + $failed) . " checks passed\n";
exit($failed === 0 ? 0 : 1);
