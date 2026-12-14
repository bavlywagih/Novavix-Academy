<?php

declare(strict_types=1);

/**
 * Phase 25.8 — assessment weights, assignment averaging rules, quiz/final
 * conditions, certificate snapshots and legacy fallback.
 * Run: NV_CONFIG_FILE="$PWD/config/config.test.php" C:\xampp\php\php.exe tests/phase25-assessment-policy.php
 *
 * Isolated *_test database only; every fixture is removed in finally.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\AssessmentPolicy;
use App\Services\CertificateService;

$results = [];
$created = ['users' => [], 'courses' => [], 'certificates' => []];
$suffix = bin2hex(random_bytes(4));
$legacyBackup = CertificateService::policy();

function p25pCheck(string $name, callable $test): void
{
    global $results;
    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p25pExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p25pRole(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ? LIMIT 1', [$name]);
    p25pExpect($id > 0, 'role missing: ' . $name);
    return $id;
}

function p25pUser(string $role, string $label): int
{
    global $suffix, $created;
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p25pRole($role), 'Phase25P', $label, 'phase25p.' . $suffix . '.' . $label . '@novavix.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.']
    );
    $id = DB::lastInsertId();
    $created['users'][] = $id;
    return $id;
}

function p25pCourse(string $label, int $instructorId, int $adminId): int
{
    global $suffix, $created;
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "1 hour", "0.00", 1, "published", ?, ?, ?)',
        ['كورس تقييم ' . $label, 'p25p-' . $suffix . '-' . $label, 'ملخص', 'وصف', $instructorId, $adminId, $adminId]
    );
    $id = DB::lastInsertId();
    $created['courses'][] = $id;
    return $id;
}

function p25pLesson(int $courseId, int $adminId, string $title, int $sort): int
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?)',
        [$courseId, 'قسم ' . $title, $sort, $adminId, $adminId]
    );
    $sectionId = DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, content_type, duration_seconds,
                                        sort_order, is_free, is_visible, created_by, updated_by)
         VALUES (?, ?, ?, "text", 300, ?, 1, 1, ?, ?)',
        [$courseId, $sectionId, $title, $sort, $adminId, $adminId]
    );
    return DB::lastInsertId();
}

function p25pEnroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$userId, $courseId]
    );
}

function p25pCompleteLesson(int $userId, int $courseId, int $lessonId): void
{
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, 300, NOW())
         ON DUPLICATE KEY UPDATE completed_at = NOW()',
        [$userId, $courseId, $lessonId]
    );
}

function p25pAssignment(int $courseId, int $adminId, string $title, float $max, array $extra = []): int
{
    $optional = (int) ($extra['is_optional'] ?? 0);
    DB::execute(
        'INSERT INTO nv_assignments (course_id, title_ar, instructions_ar, max_score, is_published,
                                     is_optional, allow_text, allow_files, allow_links, created_by)
         VALUES (?, ?, "تعليمات", ?, 1, ?, 1, 1, 1, ?)',
        [$courseId, $title, $max, $optional, $adminId]
    );
    return DB::lastInsertId();
}

function p25pSubmission(int $assignmentId, int $userId, int $attempt, ?float $score, string $status = 'submitted'): int
{
    DB::execute(
        'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, score, submitted_at)
         VALUES (?, ?, ?, ?, ?, NOW())',
        [$assignmentId, $userId, $attempt, $status, $score]
    );
    return DB::lastInsertId();
}

function p25pQuiz(int $courseId, int $adminId, string $title): int
{
    DB::execute(
        'INSERT INTO nv_quizzes (course_id, title_ar, description, pass_percent, is_published, max_attempts, created_by)
         VALUES (?, ?, "وصف الاختبار", 50, 1, 3, ?)',
        [$courseId, $title, $adminId]
    );
    return DB::lastInsertId();
}

function p25pQuizAttempt(int $quizId, int $userId, float $percent): void
{
    DB::execute(
        'INSERT INTO nv_quiz_attempts (quiz_id, user_id, attempt_no, status, submitted_at, score, max_score, percent, passed)
         VALUES (?, ?, 1, "submitted", NOW(), ?, 100, ?, ?)',
        [$quizId, $userId, $percent, $percent, $percent >= 50 ? 1 : 0]
    );
}

function p25pPolicyInput(array $overrides = []): array
{
    return array_merge([
        'lessons_weight' => '40',
        'assignments_weight' => '30',
        'quizzes_weight' => '30',
        'assignment_average_policy' => 'graded_only',
        'resubmission_scoring' => 'best',
        'min_progress' => '50',
        'require_assignments' => '1',
        'min_assignment_avg' => '60',
        'require_quizzes' => '1',
        'min_quiz_avg' => '60',
        'min_final_grade' => '60',
    ], $overrides);
}

$admin = 0;
$instructor = 0;
$student = 0;
$other = 0;
$course = 0;
$legacyCourse = 0;
$exceptionCourse = 0;
$emptyCourse = 0;
$lessons = [];
$assignments = [];
$quizzes = [];

try {
    $admin = p25pUser('super_admin', 'admin');
    $instructor = p25pUser('instructor', 'instructor');
    $student = p25pUser('student', 'student');
    $other = p25pUser('student', 'other');

    $course = p25pCourse('main', $instructor, $admin);
    $lessons[] = p25pLesson($course, $admin, 'الدرس الأول', 1);
    $lessons[] = p25pLesson($course, $admin, 'الدرس الثاني', 2);

    $assignments['a1'] = p25pAssignment($course, $admin, 'واجب أول', 100);
    $assignments['a2'] = p25pAssignment($course, $admin, 'واجب ثان', 50);
    $assignments['optional'] = p25pAssignment($course, $admin, 'واجب اختياري', 100, ['is_optional' => 1]);
    $assignments['exempt'] = p25pAssignment($course, $admin, 'واجب معفى', 100);

    $quizzes['q1'] = p25pQuiz($course, $admin, 'اختبار أول');
    $quizzes['q2'] = p25pQuiz($course, $admin, 'اختبار ثان');

    p25pEnroll($student, $course);
    p25pEnroll($other, $course);

    DB::execute(
        'INSERT INTO nv_assignment_exemptions (assignment_id, user_id, reason, created_by)
         VALUES (?, ?, ?, ?)',
        [$assignments['exempt'], $student, 'إعفاء اختبار', $admin]
    );

    // ---------------------------------------------------------------- validation
    p25pCheck('defaults are 40/30/30 and validation requires sum 100', function () use ($admin, $course) {
        $defaults = AssessmentPolicy::defaults();
        p25pExpect($defaults['lessons_weight'] === 40 && $defaults['assignments_weight'] === 30 && $defaults['quizzes_weight'] === 30, 'default weights changed');

        $bad = AssessmentPolicy::saveCoursePolicy($admin, $course, p25pPolicyInput(['quizzes_weight' => '20']));
        p25pExpect(($bad['ok'] ?? true) === false && $bad['error'] === 'weights_sum', json_encode($bad));

        $over = AssessmentPolicy::saveCoursePolicy($admin, $course, p25pPolicyInput(['lessons_weight' => '101']));
        p25pExpect(($over['ok'] ?? true) === false && $over['error'] === 'weights', json_encode($over));

        $avg = AssessmentPolicy::saveCoursePolicy($admin, $course, p25pPolicyInput(['assignment_average_policy' => 'magic']));
        p25pExpect(($avg['ok'] ?? true) === false && $avg['error'] === 'average_policy', json_encode($avg));

        $res = AssessmentPolicy::saveCoursePolicy($admin, $course, p25pPolicyInput(['resubmission_scoring' => 'newest']));
        p25pExpect(($res['ok'] ?? true) === false && $res['error'] === 'resubmission_policy', json_encode($res));

        $threshold = AssessmentPolicy::saveCoursePolicy($admin, $course, p25pPolicyInput(['min_progress' => '120']));
        p25pExpect(($threshold['ok'] ?? true) === false && $threshold['error'] === 'threshold', json_encode($threshold));

        p25pExpect(AssessmentPolicy::findCoursePolicy($course) === null, 'invalid input persisted a policy');
        return 'weights_sum/weights/average/resubmission/threshold rejected';
    });

    p25pCheck('only administrators with courses.manage can save a course policy', function () use ($admin, $instructor, $student, $course) {
        $a = AssessmentPolicy::saveCoursePolicy($student, $course, p25pPolicyInput());
        p25pExpect(($a['ok'] ?? true) === false && $a['error'] === 'forbidden', json_encode($a));

        $b = AssessmentPolicy::saveCoursePolicy($instructor, $course, p25pPolicyInput());
        p25pExpect(($b['ok'] ?? true) === false && $b['error'] === 'forbidden', json_encode($b));

        $saved = AssessmentPolicy::saveCoursePolicy($admin, $course, p25pPolicyInput());
        p25pExpect(($saved['ok'] ?? false) === true, json_encode($saved));

        $audit = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_activity_log WHERE actor_user_id = ? AND action = ? AND target_id = ?',
            [$admin, 'certificate.policy', $course]
        );
        p25pExpect($audit === 1, 'policy save audit row missing: ' . $audit);

        return 'forbidden for student/instructor, saved + audited for admin';
    });

    // ---------------------------------------------------------------- rules
    p25pCheck('graded-only average excludes ungraded and optional/exempt do not block completion', function () use ($student, $course, $lessons, $assignments) {
        p25pCompleteLesson($student, $course, $lessons[0]);

        p25pSubmission($assignments['a1'], $student, 1, 90, 'graded');
        p25pSubmission($assignments['a1'], $student, 2, 70, 'graded');
        p25pSubmission($assignments['optional'], $student, 1, 100, 'graded');
        p25pSubmission($assignments['a2'], $student, 1, null, 'submitted');

        $assessment = AssessmentPolicy::assess($student, $course);
        p25pExpect(($assessment['ok'] ?? false) === true, json_encode($assessment));

        $m = $assessment['metrics'];
        p25pExpect($m['progress_percent'] === 50, 'progress ' . $m['progress_percent']);
        p25pExpect($m['assignments_required'] === 2, 'required ' . $m['assignments_required']);
        p25pExpect($m['assignments_completed'] === 2, 'completed ' . $m['assignments_completed']);
        p25pExpect($m['assignments_pending'] === 0, 'pending ' . $m['assignments_pending']);
        p25pExpect((float) $m['assignment_average_percent'] === 95.0, 'average ' . $m['assignment_average_percent']);
        p25pExpect((int) $m['assignments_exempted'] === 1, 'exempted ' . $m['assignments_exempted']);
        p25pExpect((int) $m['assignments_optional'] === 1, 'optional ' . $m['assignments_optional']);

        p25pExpect($assessment['eligible'] === false && $assessment['reason'] === 'quizzes', json_encode($assessment['reason']));
        return 'avg 95 from graded only; ungraded not zero; optional/exempt skipped; quiz pending blocks';
    });

    p25pCheck('submit all quizzes passes checks and issues a snapshot certificate', function () use ($student, $course, $quizzes, $assignments, &$created) {
        p25pQuizAttempt($quizzes['q1'], $student, 80);
        p25pQuizAttempt($quizzes['q2'], $student, 50);

        $assessment = AssessmentPolicy::assess($student, $course);
        $m = $assessment['metrics'];
        p25pExpect((float) $m['quiz_average_percent'] === 65.0, 'quiz average ' . $m['quiz_average_percent']);
        p25pExpect((float) $m['final_grade_percent'] === 68.0, 'final ' . $m['final_grade_percent']);
        p25pExpect($assessment['eligible'] === true && $assessment['reason'] === null, json_encode($assessment));
        p25pExpect(in_array('min_final_grade', $assessment['conditions_met'], true), 'final condition not met');
        p25pExpect($assessment['conditions_remaining'] === [], 'remaining conditions ' . json_encode($assessment['conditions_remaining']));

        $issued = CertificateService::issueIfEligible($student, $course);
        p25pExpect(($issued['ok'] ?? false) === true && ($issued['already'] ?? false) === false, json_encode($issued));
        $certId = (int) $issued['id'];
        $GLOBALS['created']['certificates'][] = $certId;

        $snapshotRaw = DB::scalar('SELECT eligibility_snapshot FROM nv_certificates WHERE id = ?', [$certId]);
        $snapshot = AssessmentPolicy::decodeSnapshot(is_string($snapshotRaw) ? $snapshotRaw : null);
        p25pExpect(is_array($snapshot), 'snapshot not stored');
        p25pExpect(($snapshot['policy']['source'] ?? '') === 'course', 'snapshot source ' . json_encode($snapshot['policy']['source'] ?? null));
        p25pExpect((float) ($snapshot['metrics']['final_grade_percent'] ?? -1) === 68.0, 'snapshot final changed');
        p25pExpect(count((array) ($snapshot['checks'] ?? [])) >= 6, 'snapshot checks missing');

        // edits to policy must never alter an already issued certificate
        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput(['lessons_weight' => '50', 'assignments_weight' => '25', 'quizzes_weight' => '25']));
        $after = DB::fetch('SELECT certificate_number, issued_at, eligibility_snapshot FROM nv_certificates WHERE id = ?', [$certId]);
        p25pExpect((string) ($after['eligibility_snapshot'] ?? '') === (string) $snapshotRaw, 'existing snapshot mutated');
        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput());

        return 'avg 65, final 68, certificate ' . $certId . ' snapshot stored and immutable';
    });

    p25pCheck('best vs latest resubmission scoring honours edited scores', function () use ($student, $course, $assignments) {
        $best = AssessmentPolicy::assess($student, $course)['metrics'];
        p25pExpect((float) $best['assignment_average_percent'] === 95.0, 'best average ' . $best['assignment_average_percent']);

        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput(['resubmission_scoring' => 'latest']));
        $latest = AssessmentPolicy::assess($student, $course)['metrics'];
        p25pExpect((float) $latest['assignment_average_percent'] === 85.0, 'latest average ' . $latest['assignment_average_percent']);

        DB::execute(
            'UPDATE nv_assignment_submissions SET score = 80 WHERE assignment_id = ? AND user_id = ? AND attempt_no = 2',
            [$assignments['a1'], $student]
        );
        $edited = AssessmentPolicy::assess($student, $course)['metrics'];
        p25pExpect((float) $edited['assignment_average_percent'] === 90.0, 'edited latest average ' . $edited['assignment_average_percent']);

        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput());
        return 'best 95, latest 85, edited latest 90';
    });

    p25pCheck('zero_ungraded policy counts ungraded as zero only when chosen', function () use ($student, $course) {
        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput(['assignment_average_policy' => 'zero_ungraded']));
        $zero = AssessmentPolicy::assess($student, $course)['metrics'];
        p25pExpect((float) $zero['assignment_average_percent'] === 76.0, 'zero_ungraded average ' . $zero['assignment_average_percent']);

        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput([
            'assignment_average_policy' => 'zero_ungraded',
            'min_assignment_avg' => '90',
        ]));
        $blocked = AssessmentPolicy::assess($student, $course);
        p25pExpect($blocked['eligible'] === false && $blocked['reason'] === 'assignments', json_encode($blocked['reason']));

        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput());
        return 'zero policy average 76 and blocks at min 90';
    });

    p25pCheck('every eligibility condition is enforced independently', function () use ($student, $course, $lessons, $assignments, $quizzes) {
        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput(['min_progress' => '60']));
        $p = AssessmentPolicy::assess($student, $course);
        p25pExpect($p['reason'] === 'incomplete', 'progress expected incomplete got ' . json_encode($p['reason']));
        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput(['min_final_grade' => '75']));
        $f = AssessmentPolicy::assess($student, $course);
        p25pExpect($f['reason'] === 'final_grade', 'final expected final_grade got ' . json_encode($f['reason']));
        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput(['min_quiz_avg' => '70']));
        $q = AssessmentPolicy::assess($student, $course);
        p25pExpect($q['reason'] === 'quizzes', 'quiz expected quizzes got ' . json_encode($q['reason']));
        AssessmentPolicy::saveCoursePolicy($GLOBALS['admin'], $course, p25pPolicyInput());

        DB::execute('DELETE FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?', [$assignments['a2'], $student]);
        $pending = AssessmentPolicy::assess($student, $course);
        p25pExpect($pending['eligible'] === false && $pending['reason'] === 'assignments', 'missing assignment did not block');
        p25pExpect((int) $pending['metrics']['assignments_pending'] === 1, 'pending count ' . $pending['metrics']['assignments_pending']);
        p25pExpect(in_array('require_assignments', $pending['conditions_remaining'], true), 'remaining condition missing');
        p25pSubmission($assignments['a2'], $student, 1, null, 'submitted');

        return 'progress/final/quiz/pending assignments each block';
    });

    p25pCheck('exemption is per student and a second student needs every required submission', function () use ($student, $other, $course, $lessons, $assignments, $quizzes) {
        p25pCompleteLesson($other, $course, $lessons[0]);
        p25pSubmission($assignments['a1'], $other, 1, 90, 'graded');
        p25pSubmission($assignments['a2'], $other, 1, 40, 'graded');
        p25pQuizAttempt($quizzes['q1'], $other, 70);
        p25pQuizAttempt($quizzes['q2'], $other, 70);

        $blocked = AssessmentPolicy::assess($other, $course);
        p25pExpect($blocked['eligible'] === false && $blocked['reason'] === 'assignments', 'exempt assignment leaked to other student');
        p25pExpect((int) $blocked['metrics']['assignments_exempted'] === 0, 'other student got exemption');
        p25pExpect((int) $blocked['metrics']['assignments_pending'] === 1, 'other pending ' . $blocked['metrics']['assignments_pending']);

        p25pSubmission($assignments['exempt'], $other, 1, 80, 'graded');
        $ok = AssessmentPolicy::assess($other, $course);
        p25pExpect($ok['eligible'] === true, json_encode($ok));
        return 'other student required the non-exempt assignment; exemption isolated';
    });

    p25pCheck('legacy fallback keeps global per-assignment rule and stores a legacy snapshot', function () use ($admin, $student, $instructor) {
        CertificateService::savePolicy($admin, ['progress_threshold' => 60, 'assignment_threshold' => 60]);
        $legacyCourseId = p25pCourse('legacy', $instructor, $admin);
        $GLOBALS['legacyCourse'] = $legacyCourseId;
        $l1 = p25pLesson($legacyCourseId, $admin, 'درس قديم 1', 1);
        $l2 = p25pLesson($legacyCourseId, $admin, 'درس قديم 2', 2);
        $a = p25pAssignment($legacyCourseId, $admin, 'واجب قديم', 100);
        p25pEnroll($student, $legacyCourseId);

        p25pCompleteLesson($student, $legacyCourseId, $l1);
        $blockedProgress = CertificateService::issueIfEligible($student, $legacyCourseId);
        p25pExpect(($blockedProgress['ok'] ?? true) === false && ($blockedProgress['reason'] ?? '') === 'incomplete', json_encode($blockedProgress));

        p25pCompleteLesson($student, $legacyCourseId, $l2);
        p25pSubmission($a, $student, 1, 50, 'graded');
        $blockedAssign = CertificateService::issueIfEligible($student, $legacyCourseId);
        p25pExpect(($blockedAssign['ok'] ?? true) === false && ($blockedAssign['reason'] ?? '') === 'assignments', json_encode($blockedAssign));

        DB::execute('UPDATE nv_assignment_submissions SET score = 70 WHERE assignment_id = ? AND user_id = ?', [$a, $student]);
        $issued = CertificateService::issueIfEligible($student, $legacyCourseId);
        p25pExpect(($issued['ok'] ?? false) === true && ($issued['already'] ?? false) === false, json_encode($issued));
        $GLOBALS['created']['certificates'][] = (int) $issued['id'];

        $raw = DB::scalar('SELECT eligibility_snapshot FROM nv_certificates WHERE id = ?', [(int) $issued['id']]);
        $snapshot = AssessmentPolicy::decodeSnapshot(is_string($raw) ? $raw : null);
        p25pExpect(($snapshot['legacy'] ?? false) === true, 'legacy flag missing');
        p25pExpect(($snapshot['policy']['source'] ?? '') === 'legacy', 'legacy source missing');
        return 'legacy thresholds 60/60 preserved and legacy snapshot stored';
    });

    p25pCheck('manual exception bypasses per-course conditions and records it', function () use ($admin, $student, $instructor, &$created) {
        $courseId = p25pCourse('exception', $instructor, $admin);
        $GLOBALS['exceptionCourse'] = $courseId;
        p25pLesson($courseId, $admin, 'درس استثناء', 1);
        p25pAssignment($courseId, $admin, 'واجب استثناء', 100);
        p25pEnroll($student, $courseId);
        AssessmentPolicy::saveCoursePolicy($admin, $courseId, p25pPolicyInput([
            'min_progress' => '100',
            'min_assignment_avg' => '100',
            'require_quizzes' => '1',
            'min_final_grade' => '100',
        ]));

        $blocked = AssessmentPolicy::assess($student, $courseId);
        p25pExpect($blocked['eligible'] === false, 'exception course should block before grant');

        $granted = CertificateService::grantManualException($admin, $student, $courseId, 'استثناء اختبار معتمد');
        p25pExpect(($granted['ok'] ?? false) === true && ($granted['already'] ?? false) === false, json_encode($granted));
        $certId = (int) $granted['id'];
        $created['certificates'][] = $certId;

        $raw = DB::scalar('SELECT eligibility_snapshot FROM nv_certificates WHERE id = ?', [$certId]);
        $snapshot = AssessmentPolicy::decodeSnapshot(is_string($raw) ? $raw : null);
        p25pExpect(($snapshot['exception'] ?? false) === true && ($snapshot['eligible'] ?? false) === true, 'exception snapshot missing');

        $after = AssessmentPolicy::assess($student, $courseId);
        p25pExpect($after['eligible'] === true && $after['exception'] === true, 'assessed exception not visible');
        return 'exception certificate ' . $certId . ' with exception snapshot';
    });

    p25pCheck('course with no lessons never issues a certificate', function () use ($admin, $student, $instructor) {
        $courseId = p25pCourse('empty', $instructor, $admin);
        $GLOBALS['emptyCourse'] = $courseId;
        p25pEnroll($student, $courseId);
        AssessmentPolicy::saveCoursePolicy($admin, $courseId, p25pPolicyInput(['min_progress' => '0', 'require_assignments' => '0', 'require_quizzes' => '0', 'min_assignment_avg' => '0', 'min_quiz_avg' => '0', 'min_final_grade' => '0']));
        $assessment = AssessmentPolicy::assess($student, $courseId);
        p25pExpect($assessment['eligible'] === false && $assessment['reason'] === 'incomplete', json_encode($assessment));
        $issued = CertificateService::issueIfEligible($student, $courseId);
        p25pExpect(($issued['ok'] ?? true) === false && ($issued['reason'] ?? '') === 'incomplete', json_encode($issued));
        return 'incomplete for empty curriculum';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    try {
        CertificateService::savePolicy($admin > 0 ? $admin : 1, [
            'progress_threshold' => (string) $legacyBackup['progress_threshold'],
            'assignment_threshold' => (string) $legacyBackup['assignment_threshold'],
        ]);

        if ($created['certificates'] !== []) {
            $ph = implode(',', array_fill(0, count($created['certificates']), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE target_type = "certificate" AND target_id IN (' . $ph . ')', $created['certificates']);
            DB::execute('DELETE FROM nv_certificates WHERE id IN (' . $ph . ')', $created['certificates']);
        }

        if ($created['courses'] !== []) {
            $ph = implode(',', array_fill(0, count($created['courses']), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE action = "certificate.policy" AND target_id IN (' . $ph . ')', $created['courses']);
            DB::execute('DELETE FROM nv_certificate_exceptions WHERE course_id IN (' . $ph . ')', $created['courses']);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $ph . ')', $created['courses']);
        }

        if ($created['users'] !== []) {
            $ph = implode(',', array_fill(0, count($created['users']), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $ph . ') OR target_type = "user" AND target_id IN (' . $ph . ')', array_merge($created['users'], $created['users']));
            DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $ph . ')', $created['users']);
            DB::execute('DELETE FROM nv_users WHERE id IN (' . $ph . ')', $created['users']);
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
