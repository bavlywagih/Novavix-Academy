<?php

declare(strict_types=1);

/**
 * Phase 24 — service tests for the product expansion services:
 * learning timeline, goals history, notification filters + derived due
 * notifications, new instructor analytics, audit log viewer, instructor
 * assignment ownership, user-aware search, and Mailer drivers/template.
 *
 * Run: php tests/phase24-services.php
 *
 * Only the isolated *_test database is used. Fixtures use the
 * phase24.svc.* e-mail prefix and p24svc- slug prefix and are removed in the
 * finally block. No runtime database or migration is touched.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Lang;
use App\Services\AdminAudit;
use App\Services\Assignments;
use App\Services\CertificateService;
use App\Services\Goals;
use App\Services\LearningInsights;
use App\Services\LearningTimeline;
use App\Services\Mailer;
use App\Services\Notifications;
use App\Services\Quizzes;
use App\Services\Search;
use App\Services\SubmissionMedia;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function p24Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p24Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $result */
function p24Ok(array $result, string $context): array
{
    p24Expect(
        ($result['ok'] ?? null) === true,
        $context . ' expected ok, got ' . (json_encode($result, JSON_UNESCAPED_UNICODE) ?: '?')
    );

    return $result;
}

function p24RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p24Expect($id > 0, 'missing role ' . $name);

    return $id;
}

function p24User(string $role, string $first, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [p24RoleId($role), $first, 'Phase24', $email, '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'active']
    );

    return DB::lastInsertId();
}

/** @param array<string, mixed> $overrides */
function p24Course(string $slug, int $instructorId, int $actorId, array $overrides = []): int
{
    $data = array_merge([
        'title_ar'      => 'دورة ' . $slug,
        'summary_ar'    => 'ملخص ' . $slug,
        'description_ar' => 'وصف ' . $slug,
        'level'         => 'beginner',
        'duration'      => '2 hours',
        'price'         => 0,
        'is_free'       => 1,
        'status'        => 'published',
    ], $overrides);

    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, slug, summary_ar, description_ar, level, duration,
             price, is_free, status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $data['title_ar'], $slug, $data['summary_ar'], $data['description_ar'],
            $data['level'], $data['duration'], $data['price'], $data['is_free'],
            $data['status'], $instructorId, $actorId, $actorId,
        ]
    );

    return DB::lastInsertId();
}

/** @param array<string, mixed> $overrides */
function p24Lesson(int $courseId, int $actorId, string $title, array $overrides = []): int
{
    $sectionId = (int) ($overrides['section_id'] ?? 0);

    if ($sectionId <= 0) {
        DB::execute(
            'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
             VALUES (?, ?, 10, ?, ?)',
            [$courseId, 'قسم ' . $title, $actorId, $actorId]
        );
        $sectionId = DB::lastInsertId();
    }

    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, description_ar, content, content_type,
             sort_order, is_free, is_visible, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, 10, ?, 1, ?, ?)',
        [
            $courseId,
            $sectionId,
            $title,
            (string) ($overrides['description_ar'] ?? ('وصف ' . $title)),
            (string) ($overrides['content'] ?? ('محتوى ' . $title)),
            'text',
            (int) ($overrides['is_free'] ?? 0),
            $actorId,
            $actorId,
        ]
    );

    return DB::lastInsertId();
}

function p24Enroll(int $userId, int $courseId, string $status = 'active', ?string $lastActivitySql = 'NOW()'): void
{
    if ($lastActivitySql === null) {
        DB::execute(
            'INSERT INTO nv_course_enrollments (user_id, course_id, status, source)
             VALUES (?, ?, ?, ?)',
            [$userId, $courseId, $status, 'self']
        );

        return;
    }

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, ?, ' . $lastActivitySql . ')',
        [$userId, $courseId, $status, 'self']
    );
}

/** @return array<int, int> */
function p24ItemIds(array $items): array
{
    return array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $items);
}

/** @var array<int, string> $p24TempFiles */
$p24TempFiles = [];

function p24Temp(string $extension, string $contents): string
{
    global $p24TempFiles;

    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p24-' . bin2hex(random_bytes(8)) . '.' . $extension;
    file_put_contents($path, $contents);
    $p24TempFiles[] = $path;

    return $path;
}

/** @return array<string, mixed> */
function p24Upload(string $path, string $name, string $mime): array
{
    return [
        'name'     => $name,
        'type'     => $mime,
        'tmp_name' => $path,
        'error'    => UPLOAD_ERR_OK,
        'size'     => (int) filesize($path),
    ];
}

/** @param array<string, mixed> $result */
function p24ValidationCode(array $result, string $field): string
{
    p24Expect(($result['ok'] ?? true) === false, 'expected validation failure');
    p24Expect(($result['reason'] ?? '') === 'validation', 'expected validation reason, got ' . (string) ($result['reason'] ?? '?'));

    return (string) (((array) ($result['errors'] ?? []))[$field] ?? '');
}

$suffix   = bin2hex(random_bytes(5));
$prefix   = 'p24svc-' . $suffix;
$email    = 'phase24.svc.' . $suffix . '.';

$courseIds = [];
$userIds   = [];
$auditWatermark = (int) DB::scalar('SELECT COALESCE(MAX(id), 0) FROM nv_activity_log');

try {
    $adminId               = p24User('admin', 'Admin', $email . 'admin@novavix.test');
    $instructorAId         = p24User('instructor', 'TutorA', $email . 'insta@novavix.test');
    $instructorBId         = p24User('instructor', 'TutorB', $email . 'instb@novavix.test');
    $insightInstructorId   = p24User('instructor', 'Insight', $email . 'insight@novavix.test');
    $studentIds            = [];
    foreach (['a', 'b', 'c', 'd', 'e'] as $tag) {
        $studentIds[$tag] = p24User('student', 'Student' . strtoupper($tag), $email . $tag . '@novavix.test');
    }
    $userIds = array_merge(
        [$adminId, $instructorAId, $instructorBId, $insightInstructorId],
        array_values($studentIds)
    );

    // ---------------------------------------------------------------- language

    p24Check('phase24 Arabic keys resolve through Lang', static function () {
        $keys = [
            'phase24.timeline.title',
            'phase24.timeline.lead',
            'phase24.notify.quiz_title',
            'phase24.notify.quiz_passed_body',
            'phase24.notify.quiz_failed_body',
            'phase24.notify.certificate_title',
            'phase24.notify.certificate_body',
            'phase24.notify.due_title',
            'phase24.notify.due_body',
            'phase24.instructor.assignments_nav',
            'phase24.analytics.active_students',
            'phase24.analytics.most_viewed',
            'phase24.audit.title',
            'phase24.audit.privacy_note',
            'phase24.search.enrolled',
            'phase24.search.enrolled_only',
            'phase24.search.free_preview',
            'phase24.search.answers_count',
            'phase14.search.types.questions',
        ];

        foreach ($keys as $key) {
            $line = Lang::line($key, ['count' => 2]);
            p24Expect($line !== '' && $line !== $key, 'unresolved key ' . $key);
        }

        return count($keys) . ' keys resolved';
    });

    // -------------------------------------------------------- timeline fixtures

    $courseT = p24Course($prefix . '-timeline', $instructorAId, $adminId);
    $courseIds[] = $courseT;
    $lessonT = p24Lesson($courseT, $adminId, 'درس الخط الزمني');
    $studentT = $studentIds['a'];
    $outsiderT = $studentIds['b'];
    p24Enroll($studentT, $courseT);

    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, 120, DATE_SUB(NOW(), INTERVAL 2 DAY))',
        [$studentT, $courseT, $lessonT]
    );

    DB::execute(
        'INSERT INTO nv_quizzes (course_id, title_ar, max_attempts, pass_percent, is_published, created_by)
         VALUES (?, ?, 3, 50, 1, ?)',
        [$courseT, 'اختبار الخط الزمني', $adminId]
    );
    $timelineQuizId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_quiz_attempts
            (quiz_id, user_id, attempt_no, status, submitted_at, score, max_score, percent, passed)
         VALUES (?, ?, 1, "submitted", DATE_SUB(NOW(), INTERVAL 1 DAY), 4, 5, 80.00, 1)',
        [$timelineQuizId, $studentT]
    );

    DB::execute(
        'INSERT INTO nv_assignments (course_id, title_ar, instructions_ar, max_score, is_published, created_by)
         VALUES (?, ?, ?, 100, 1, ?)',
        [$courseT, 'واجب الخط الزمني', 'سلّم عملك.', $adminId]
    );
    $timelineAssignmentId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_assignment_submissions
            (assignment_id, user_id, attempt_no, status, score, feedback, submitted_at, graded_by, graded_at)
         VALUES (?, ?, 1, "graded", 85, "جيد", DATE_SUB(NOW(), INTERVAL 1 DAY), ?, NOW())',
        [$timelineAssignmentId, $studentT, $adminId]
    );

    DB::execute(
        'INSERT INTO nv_certificates (user_id, course_id, certificate_number, verification_code, status, issued_at)
         VALUES (?, ?, ?, ?, "valid", NOW())',
        [$studentT, $courseT, 'P24-' . $suffix, bin2hex(random_bytes(24))]
    );

    p24Check('learning timeline groups real events and filters them', function () use ($studentT, $outsiderT, $timelineQuizId) {
        p24Expect(LearningTimeline::available(), 'timeline not available');

        $page = LearningTimeline::page($studentT, 'all', 1, 20);
        $summary = $page['summary'];

        p24Expect(($summary['groups']['lessons'] ?? 0) === 1, 'expected 1 lesson event');
        p24Expect(($summary['groups']['assignments'] ?? 0) === 2, 'expected submitted + graded');
        p24Expect(($summary['groups']['quizzes'] ?? 0) === 1, 'expected 1 quiz event');
        p24Expect(($summary['groups']['courses'] ?? 0) === 1, 'expected 1 enrollment event');
        p24Expect(($summary['groups']['certificates'] ?? 0) === 1, 'expected 1 certificate event');
        p24Expect(
            (int) $summary['total'] === array_sum(array_slice($summary['groups'], 1)) + (int) ($summary['groups']['other'] ?? 0)
            || (int) $summary['total'] >= 6,
            'timeline total inconsistent'
        );

        $types = array_column($page['items'], 'type');
        p24Expect(in_array('lesson_completed', $types, true), 'lesson_completed missing');
        p24Expect(in_array('quiz_submitted', $types, true), 'quiz_submitted missing');
        p24Expect(in_array('assignment_graded', $types, true), 'assignment_graded missing');
        p24Expect(in_array('certificate_issued', $types, true), 'certificate_issued missing');

        $quizPage = LearningTimeline::page($studentT, 'quizzes', 1, 20);
        p24Expect(count($quizPage['items']) === 1, 'quiz filter count mismatch');
        p24Expect((string) $quizPage['items'][0]['type'] === 'quiz_submitted', 'wrong quiz event');
        p24Expect(str_contains((string) $quizPage['items'][0]['url'], 'student/quizzes/' . $timelineQuizId), 'quiz URL mismatch');
        p24Expect((float) $quizPage['items'][0]['percent_value'] === 80.0, 'quiz percent missing');

        $lessonPage = LearningTimeline::page($studentT, 'lessons', 1, 20);
        p24Expect(count($lessonPage['items']) === 1, 'lesson filter count mismatch');

        $single = LearningTimeline::page($studentT, 'all', 1, 1);
        p24Expect((int) $single['pagination']['per_page'] === 1, 'per page clamp mismatch');
        p24Expect(count($single['items']) === 1, 'paged timeline should return one row');
        p24Expect((int) $single['pagination']['pages'] >= 2, 'expected multiple timeline pages');

        $normalized = LearningTimeline::page($studentT, 'not-a-filter', 1, 20);
        p24Expect((string) $normalized['filter'] === 'all', 'invalid filter must fall back to all');

        $other = LearningTimeline::page($outsiderT, 'all', 1, 20);
        p24Expect((int) $other['summary']['total'] === 0, 'other student timeline is not empty');
        p24Expect($other['items'] === [], 'other student sees timeline rows');

        return 'lessons=1 assignments=2 quizzes=1 courses=1 certificates=1';
    });

    // -------------------------------------------------------------------- goals

    p24Check('goal update edits in place and keeps single history row', function () use ($studentT) {
        p24Ok(Goals::save($studentT, '120', '3'), 'save goal');
        $current = Goals::current($studentT);
        p24Expect($current !== null, 'goal missing after save');
        $id = (int) $current['id'];
        $historyBefore = count(Goals::history($studentT, 10));
        p24Expect($historyBefore === 1, 'expected one history row after save');

        p24Ok(Goals::update($studentT, '200', '5'), 'update goal');
        $updated = Goals::current($studentT);
        p24Expect($updated !== null && (int) $updated['id'] === $id, 'update replaced the row instead of editing it');
        p24Expect((int) $updated['weekly_minutes'] === 200, 'minutes not updated');
        p24Expect((int) $updated['weekly_lessons'] === 5, 'lessons not updated');
        p24Expect(count(Goals::history($studentT, 10)) === $historyBefore, 'update created extra history');

        $invalid = Goals::update($studentT, '0', '0');
        p24Expect(($invalid['ok'] ?? true) === false && ($invalid['error'] ?? '') === 'empty', 'empty goal accepted');

        p24Expect(Goals::stop($studentT), 'stop goal failed');
        p24Expect(Goals::current($studentT) === null, 'goal still active after stop');
        p24Expect(count(Goals::history($studentT, 10)) === 1, 'history row lost after stop');

        return 'updated in place, kept 1 row';
    });

    // ----------------------------------------------------- assignment ownership

    $courseA = p24Course($prefix . '-course-a', $instructorAId, $adminId);
    $courseB = p24Course($prefix . '-course-b', $instructorBId, $adminId);
    $courseIds[] = $courseA;
    $courseIds[] = $courseB;

    p24Check('instructor assignment workspace enforces course ownership', function () use (
        $adminId,
        $instructorAId,
        $instructorBId,
        $courseA,
        $courseB,
        $studentIds
    ) {
        p24Expect(Assignments::available(), 'assignments unavailable');

        $optsA = array_map(static fn (array $row): int => (int) $row['id'], (array) (p24Ok(Assignments::courseOptions($instructorAId), 'opts A')['items'] ?? []));
        $optsB = array_map(static fn (array $row): int => (int) $row['id'], (array) (p24Ok(Assignments::courseOptions($instructorBId), 'opts B')['items'] ?? []));
        $idsA = $optsA;
        $idsB = $optsB;
        p24Expect(in_array($courseA, $idsA, true) && !in_array($courseB, $idsA, true), 'instructor A options leak other course');
        p24Expect(in_array($courseB, $idsB, true) && !in_array($courseA, $idsB, true), 'instructor B options leak other course');

        $input = [
            'course_id'       => (string) $courseA,
            'title_ar'        => 'واجب ملكية ' . bin2hex(random_bytes(3)),
            'instructions_ar' => 'تعليمات',
            'max_score'       => '100',
            'due_at'          => date('d/m/Y H:i', strtotime('+2 days')),
            'is_published'    => '1',
        ];

        $ownCreate = p24Ok(Assignments::create($instructorAId, $input), 'owner create');
        $assignmentId = (int) $ownCreate['id'];
        p24Expect($assignmentId > 0, 'assignment id missing');

        $foreign = Assignments::create($instructorBId, $input);
        p24Expect(($foreign['ok'] ?? true) === false && ($foreign['reason'] ?? '') === 'forbidden', 'other instructor created assignment');

        $adminCreate = p24Ok(Assignments::create($adminId, array_merge($input, ['title_ar' => 'واجب مشرف'])), 'admin create');
        $adminAssignmentId = (int) $adminCreate['id'];

        $listA = Assignments::adminList($instructorAId);
        $listIdsA = array_map(static fn (array $row): int => (int) $row['id'], (array) ($listA['items'] ?? $listA));
        p24Expect(in_array($assignmentId, $listIdsA, true), 'owner list missing assignment');
        $listB = Assignments::adminList($instructorBId);
        $listIdsB = array_map(static fn (array $row): int => (int) $row['id'], (array) ($listB['items'] ?? $listB));
        p24Expect(!in_array($assignmentId, $listIdsB, true), 'other instructor sees assignment in list');

        $detailOwn = p24Ok(Assignments::adminDetail($instructorAId, $assignmentId), 'owner detail');
        p24Expect((int) ($detailOwn['id'] ?? $detailOwn['assignment']['id'] ?? 0) === $assignmentId, 'owner detail id mismatch');

        $detailForeign = Assignments::adminDetail($instructorBId, $assignmentId);
        p24Expect(($detailForeign['ok'] ?? true) === false && ($detailForeign['reason'] ?? '') === 'forbidden', 'other instructor read detail');

        $studentId = $studentIds['c'];
        DB::execute(
            'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
             VALUES (?, ?, 1, "submitted", NOW())',
            [$assignmentId, $studentId]
        );
        $submissionId = DB::lastInsertId();

        $gradeForeign = Assignments::grade($instructorBId, $submissionId, '95', 'no');
        p24Expect(($gradeForeign['ok'] ?? true) === false && ($gradeForeign['reason'] ?? '') === 'forbidden', 'other instructor graded submission');

        $gradeOwn = p24Ok(Assignments::grade($instructorAId, $submissionId, '95', 'ممتاز'), 'owner grade');
        p24Expect(($gradeOwn['ok'] ?? false) === true, 'owner grade not ok');
        $row = DB::fetch('SELECT status, score, graded_by FROM nv_assignment_submissions WHERE id = ?', [$submissionId]);
        p24Expect($row !== null && (string) $row['status'] === 'graded', 'submission not graded');
        p24Expect((float) $row['score'] === 95.0, 'score mismatch');
        p24Expect((int) $row['graded_by'] === $instructorAId, 'grader mismatch');

        $deleteForeign = Assignments::delete($instructorBId, $assignmentId);
        p24Expect(($deleteForeign['ok'] ?? true) === false && ($deleteForeign['reason'] ?? '') === 'forbidden', 'other instructor deleted assignment');

        p24Ok(Assignments::delete($instructorAId, $assignmentId), 'owner delete');
        p24Expect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_assignments WHERE id = ?', [$assignmentId]) === 0,
            'assignment still exists'
        );
        p24Ok(Assignments::delete($adminId, $adminAssignmentId), 'admin delete');

        return 'owner allowed, other instructor forbidden, admin allowed';
    });

    // ---------------------------------------------------- assignment policy

    p24Check('assignment policy enforces allowed types, size and single attempt', function () use (
        $instructorAId,
        $studentIds,
        $prefix,
        $adminId,
        &$courseIds
    ) {
        p24Expect(Assignments::supportsPolicy(), 'policy columns missing (migration 026 not applied to test DB)');
        p24Expect(
            SubmissionMedia::normalizeTypes(['jpeg', 'exe', 'PNG', 'pdf']) === ['pdf', 'jpg', 'png'],
            'normalizeTypes must map jpeg, drop unknown and keep canonical order'
        );

        $courseP = p24Course($prefix . '-policy', $instructorAId, $adminId);
        $courseIds[] = $courseP;
        $studentP = $studentIds['b'];
        p24Enroll($studentP, $courseP);

        $base = [
            'course_id'       => (string) $courseP,
            'title_ar'        => 'واجب سياسة ' . bin2hex(random_bytes(3)),
            'instructions_ar' => 'سياسة التسليم',
            'max_score'       => '100',
            'due_at'          => '',
            'is_published'    => '1',
        ];

        $badType = Assignments::create($instructorAId, array_merge($base, ['allowed_types' => ['exe']]));
        p24Expect(p24ValidationCode($badType, 'allowed_types') === 'invalid_types', 'unknown extension accepted');

        $badSizeZero = Assignments::create($instructorAId, array_merge($base, ['max_file_mb' => '0']));
        p24Expect(p24ValidationCode($badSizeZero, 'max_file_mb') === 'invalid_size', 'zero size accepted');

        $badSizeOver = Assignments::create($instructorAId, array_merge($base, ['max_file_mb' => '999']));
        p24Expect(p24ValidationCode($badSizeOver, 'max_file_mb') === 'invalid_size', 'size above global limit accepted');

        $created = p24Ok(Assignments::create($instructorAId, array_merge($base, [
            'allowed_types'      => ['pdf', 'jpeg'],
            'max_file_mb'        => '1',
            'allow_resubmission' => '0',
        ])), 'policy create');
        $policyAssignmentId = (int) $created['id'];
        p24Expect($policyAssignmentId > 0, 'policy assignment id missing');

        $detail = p24Ok(Assignments::adminDetail($instructorAId, $policyAssignmentId), 'policy detail');
        $out = (array) ($detail['assignment'] ?? []);
        p24Expect(($out['allowed_types'] ?? null) === ['pdf', 'jpg'], 'stored allowed types mismatch');
        p24Expect(($out['max_file_mb'] ?? null) === 1, 'stored max file mb mismatch');
        p24Expect(($out['allow_resubmission'] ?? null) === false, 'allow_resubmission should be false');

        $list = p24Ok(Assignments::studentList($studentP), 'policy student list');
        $row = null;
        foreach ((array) $list['items'] as $item) {
            if ((int) $item['id'] === $policyAssignmentId) {
                $row = $item;
            }
        }
        p24Expect($row !== null, 'policy assignment not visible to enrolled student');
        p24Expect((bool) $row['can_submit'] === true && (int) $row['attempt_count'] === 0, 'first attempt must be allowed');
        p24Expect(($row['allowed_types'] ?? null) === ['pdf', 'jpg'], 'student list policy mismatch');

        $txt = p24Temp('txt', 'not allowed type');
        $wrongType = Assignments::submit($studentP, $policyAssignmentId, [
            p24Upload($txt, 'answer.txt', 'text/plain'),
        ]);
        p24Expect(p24ValidationCode($wrongType, 'files') === 'invalid_type', 'disallowed type was accepted');

        $bigPdf = p24Temp('pdf', "%PDF-1.4\n" . str_repeat('0', 1250000) . "\n%%EOF\n");
        $tooBig = Assignments::submit($studentP, $policyAssignmentId, [
            p24Upload($bigPdf, 'big.pdf', 'application/pdf'),
        ]);
        p24Expect(p24ValidationCode($tooBig, 'files') === 'too_large', 'oversized file was accepted');
        p24Expect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ?', [$policyAssignmentId]) === 0,
            'rejected submissions must not create rows'
        );

        $smallPdf = p24Temp('pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        $first = p24Ok(Assignments::submit($studentP, $policyAssignmentId, [
            p24Upload($smallPdf, 'answer.pdf', 'application/pdf'),
        ]), 'first allowed submit');
        p24Expect((int) ($first['id'] ?? 0) > 0, 'first submission id missing');

        $listAfter = p24Ok(Assignments::studentList($studentP), 'student list after submit');
        $rowAfter = null;
        foreach ((array) $listAfter['items'] as $item) {
            if ((int) $item['id'] === $policyAssignmentId) {
                $rowAfter = $item;
            }
        }
        p24Expect($rowAfter !== null, 'assignment disappeared after submit');
        p24Expect((bool) $rowAfter['can_submit'] === false, 'can_submit must be false when resubmission is closed');
        p24Expect((int) $rowAfter['attempt_count'] === 1, 'expected one attempt');

        $secondPdf = p24Temp('pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        $second = Assignments::submit($studentP, $policyAssignmentId, [
            p24Upload($secondPdf, 'again.pdf', 'application/pdf'),
        ]);
        p24Expect(p24ValidationCode($second, 'files') === 'resubmission_closed', 'second attempt was accepted');
        p24Expect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ?', [$policyAssignmentId]) === 1,
            'resubmission_closed must not add an attempt'
        );

        $defaults = p24Ok(Assignments::create($instructorAId, array_merge($base, [
            'title_ar' => 'واجب افتراضي ' . bin2hex(random_bytes(3)),
        ])), 'default policy create');
        $defaultId = (int) $defaults['id'];
        $defaultDetail = p24Ok(Assignments::adminDetail($instructorAId, $defaultId), 'default detail');
        $defaultOut = (array) ($defaultDetail['assignment'] ?? []);
        p24Expect(($defaultOut['allowed_types'] ?? null) === [], 'default allowed types must be empty');
        p24Expect(array_key_exists('max_file_mb', $defaultOut) && $defaultOut['max_file_mb'] === null, 'default max file mb must be null');
        p24Expect(($defaultOut['allow_resubmission'] ?? null) === true, 'default resubmission must be true');

        p24Ok(Assignments::delete($instructorAId, $policyAssignmentId), 'delete policy assignment');
        p24Ok(Assignments::delete($instructorAId, $defaultId), 'delete default assignment');
        p24Expect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_files f INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id WHERE s.assignment_id IN (?, ?)', [$policyAssignmentId, $defaultId]) === 0,
            'assignment delete must remove submission rows'
        );

        return 'types, 1MB limit, single attempt, backward-compatible defaults';
    });

    // ------------------------------------------------------- notifications

    $courseN = p24Course($prefix . '-notify', $instructorAId, $adminId);
    $courseIds[] = $courseN;
    $studentN = $studentIds['c'];
    $outsiderN = $studentIds['d'];
    p24Enroll($studentN, $courseN);

    DB::execute(
        'INSERT INTO nv_assignments (course_id, title_ar, instructions_ar, max_score, due_at, is_published, created_by)
         VALUES (?, ?, ?, 100, DATE_ADD(NOW(), INTERVAL 1 DAY), 1, ?)',
        [$courseN, 'واجب قريب', 'سلّم قريبًا.', $adminId]
    );
    $dueAssignmentId = DB::lastInsertId();

    p24Check('due-soon notifications dedupe without a cron job', function () use ($studentN, $outsiderN, $dueAssignmentId) {
        $first = Notifications::syncDueSoon($studentN, 3);
        p24Expect($first >= 1, 'first due-soon sync created nothing');

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND dedupe_key LIKE ?',
            [$studentN, 'assignment.due.' . $dueAssignmentId . '.%']
        );
        p24Expect($count === 1, 'expected exactly one due-soon notification, got ' . $count);

        Notifications::syncDueSoon($studentN, 3);
        $again = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND dedupe_key LIKE ?',
            [$studentN, 'assignment.due.' . $dueAssignmentId . '.%']
        );
        p24Expect($again === 1, 'second sync duplicated due-soon notification');

        $row = DB::fetch(
            'SELECT type, title_ar, body_ar, url FROM nv_notifications
             WHERE user_id = ? AND dedupe_key LIKE ? LIMIT 1',
            [$studentN, 'assignment.due.' . $dueAssignmentId . '.%']
        );
        p24Expect($row !== null && (string) $row['type'] === 'assignment', 'due-soon type mismatch');
        p24Expect(str_contains((string) $row['title_ar'], 'واجب قريب'), 'due-soon title missing assignment');
        p24Expect(str_contains((string) $row['body_ar'], 'واجب قريب'), 'due-soon body missing assignment');
        p24Expect(str_ends_with((string) $row['url'], '#assignment-' . $dueAssignmentId), 'due-soon URL mismatch');

        Notifications::syncDueSoon($outsiderN, 3);
        $outsiderRows = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND dedupe_key LIKE ?',
            [$outsiderN, 'assignment.due.' . $dueAssignmentId . '.%']
        );
        p24Expect($outsiderRows === 0, 'outsider received due-soon notification');

        DB::execute(
            'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
             VALUES (?, ?, 1, "submitted", NOW())',
            [$dueAssignmentId, $studentN]
        );
        Notifications::syncDueSoon($studentN, 3);
        $afterSubmit = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND dedupe_key LIKE ?',
            [$studentN, 'assignment.due.' . $dueAssignmentId . '.%']
        );
        p24Expect($afterSubmit === 1, 'submitted assignment still generated a new notification');

        return 'created once, deduped, scoped to enrolled';
    });

    p24Check('notification center filters by type and read status', function () use ($studentN) {
        Notifications::notify($studentN, 'phase24test', 'phase24.notify.due_title', ['assignment' => 'واحد'], '', [], url('student/workspace'), 'p24.test.1');
        Notifications::notify($studentN, 'phase24test', 'phase24.notify.due_title', ['assignment' => 'اثنان'], '', [], url('student/workspace'), 'p24.test.2');

        $all = Notifications::page($studentN, 1, 15, ['type' => 'phase24test', 'status' => 'all']);
        p24Expect((int) $all['pagination']['total'] === 2, 'type filter total mismatch');
        p24Expect(count($all['items']) === 2, 'type filter items mismatch');
        p24Expect($all['type'] === 'phase24test' && $all['status'] === 'all', 'filter echo mismatch');
        p24Expect(in_array('phase24test', $all['types'], true), 'types list missing phase24test');

        $firstId = (int) $all['items'][0]['id'];
        p24Expect(Notifications::markRead($studentN, $firstId), 'markRead failed');

        $unread = Notifications::page($studentN, 1, 15, ['type' => 'phase24test', 'status' => 'unread']);
        p24Expect((int) $unread['pagination']['total'] === 1, 'unread filter total mismatch');
        p24Expect((int) $unread['items'][0]['id'] !== $firstId, 'read row returned in unread filter');

        $read = Notifications::page($studentN, 1, 15, ['type' => 'phase24test', 'status' => 'read']);
        p24Expect((int) $read['pagination']['total'] === 1, 'read filter total mismatch');
        p24Expect((int) $read['items'][0]['id'] === $firstId, 'read row missing');

        $invalid = Notifications::page($studentN, 1, 15, ['type' => 'bad type!', 'status' => 'nope']);
        p24Expect($invalid['type'] === '' && $invalid['status'] === 'all', 'invalid filters not sanitized');

        $unreadCountBefore = Notifications::unread($studentN);
        Notifications::markAllRead($studentN);
        p24Expect(Notifications::unread($studentN) === 0, 'markAllRead left unread');
        p24Expect($unreadCountBefore >= 1, 'unread count setup failed');

        $secondId = (int) $all['items'][1]['id'];
        p24Expect(Notifications::delete($studentN, $secondId), 'delete failed');
        p24Expect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_notifications WHERE id = ?', [$secondId]) === 0,
            'deleted notification still exists'
        );

        return 'type/status filters + mark + delete';
    });

    // ---------------------------------------------------- quiz notifications

    $courseQ = p24Course($prefix . '-quiz', $instructorAId, $adminId);
    $courseIds[] = $courseQ;
    $lessonQ = p24Lesson($courseQ, $adminId, 'درس الاختبار');
    $studentQ = $studentIds['d'];
    p24Enroll($studentQ, $courseQ);

    DB::execute(
        'INSERT INTO nv_quizzes (course_id, title_ar, max_attempts, pass_percent, is_published, created_by)
         VALUES (?, ?, 3, 50, 1, ?)',
        [$courseQ, 'اختبار التنبيهات', $adminId]
    );
    $notifyQuizId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_quiz_questions (quiz_id, prompt, type, points, sort_order)
         VALUES (?, ?, "single", 1, 1)',
        [$notifyQuizId, 'ما ناتج 2 + 2؟']
    );
    $notifyQuestionId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_quiz_options (question_id, label, is_correct, sort_order) VALUES (?, ?, 1, 1)',
        [$notifyQuestionId, '4']
    );
    $correctOptionId = DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_quiz_options (question_id, label, is_correct, sort_order) VALUES (?, ?, 0, 2)',
        [$notifyQuestionId, '5']
    );

    p24Check('submitting a quiz creates one result notification', function () use ($studentQ, $notifyQuizId, $notifyQuestionId, $correctOptionId) {
        $start = p24Ok(Quizzes::startAttempt($studentQ, $notifyQuizId), 'start attempt');
        $attemptId = (int) ($start['attempt_id'] ?? 0);
        p24Expect($attemptId > 0, 'attempt id missing');

        $submit = p24Ok(Quizzes::submitAttempt($studentQ, $notifyQuizId, $attemptId, [
            'q' . $notifyQuestionId => [$correctOptionId],
        ]), 'submit attempt');
        p24Expect(($submit['passed'] ?? false) === true, 'correct quiz answer did not pass');

        $row = DB::fetch(
            'SELECT type, title_ar, body_ar, url, dedupe_key FROM nv_notifications
             WHERE user_id = ? AND type = "quiz" ORDER BY id DESC LIMIT 1',
            [$studentQ]
        );
        p24Expect($row !== null, 'quiz notification missing');
        p24Expect((string) $row['dedupe_key'] === 'quiz.result.' . $attemptId, 'quiz dedupe key mismatch');
        p24Expect(str_contains((string) $row['title_ar'], 'اختبار التنبيهات'), 'quiz title missing quiz name');
        p24Expect(str_contains((string) $row['url'], 'student/quizzes/' . $notifyQuizId), 'quiz URL mismatch');
        p24Expect(trim((string) $row['body_ar']) !== '', 'quiz body empty');

        $again = Quizzes::submitAttempt($studentQ, $notifyQuizId, $attemptId, [
            'q' . $notifyQuestionId => [$correctOptionId],
        ]);
        p24Expect(($again['ok'] ?? true) === false, 'double submit was accepted');
        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND dedupe_key = ?',
            [$studentQ, 'quiz.result.' . $attemptId]
        );
        p24Expect($count === 1, 'double submit duplicated quiz notification');

        return 'one notification for attempt ' . $attemptId;
    });

    // ------------------------------------------- certificate notification

    $courseC = p24Course($prefix . '-cert', $instructorAId, $adminId);
    $courseIds[] = $courseC;
    $lessonC = p24Lesson($courseC, $adminId, 'الدرس الوحيد');
    $studentC = $studentIds['e'];
    p24Enroll($studentC, $courseC);

    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, completed_at)
         VALUES (?, ?, ?, NOW())',
        [$studentC, $courseC, $lessonC]
    );

    p24Check('certificate issuance notifies once and never duplicates', function () use ($studentC, $courseC) {
        $courseRow = DB::fetch('SELECT title_ar FROM nv_courses WHERE id = ?', [$courseC]);
        $courseTitle = (string) ($courseRow['title_ar'] ?? '');

        $issued = CertificateService::issueIfEligible($studentC, $courseC);
        p24Ok($issued, 'issue certificate');
        p24Expect(($issued['already'] ?? false) === false, 'first issue marked already');

        $row = DB::fetch(
            'SELECT type, title_ar, url, dedupe_key FROM nv_notifications
             WHERE user_id = ? AND type = "certificate" ORDER BY id DESC LIMIT 1',
            [$studentC]
        );
        p24Expect($row !== null, 'certificate notification missing');
        p24Expect($courseTitle !== '' && str_contains((string) $row['title_ar'], $courseTitle), 'certificate notification title missing course');
        p24Expect(str_contains((string) $row['url'], 'student/certificates'), 'certificate URL mismatch');
        p24Expect(str_starts_with((string) $row['dedupe_key'], 'certificate.issued.'), 'certificate dedupe key mismatch');

        $second = CertificateService::issueIfEligible($studentC, $courseC);
        p24Ok($second, 'second issue check');
        p24Expect(($second['already'] ?? false) === true, 'second issue should be already');
        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = "certificate"',
            [$studentC]
        );
        p24Expect($count === 1, 'certificate notification duplicated');

        return 'notified once';
    });

    // ----------------------------------------------------- instructor insights

    $courseI = p24Course($prefix . '-insights', $insightInstructorId, $adminId);
    $courseIds[] = $courseI;
    $lessonI1 = p24Lesson($courseI, $adminId, 'درس الرؤية 1');
    $lessonI2 = p24Lesson($courseI, $adminId, 'درس الرؤية 2');
    $studentI1 = $studentIds['a'];
    $studentI2 = $studentIds['b'];

    p24Enroll($studentI1, $courseI, 'active', 'NOW()');
    p24Enroll($studentI2, $courseI, 'active', 'DATE_SUB(NOW(), INTERVAL 40 DAY)');

    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, 60, NOW())',
        [$studentI1, $courseI, $lessonI1]
    );
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, 10, NULL)',
        [$studentI1, $courseI, $lessonI2]
    );
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, 5, NULL)',
        [$studentI2, $courseI, $lessonI2]
    );

    DB::execute(
        'INSERT INTO nv_quizzes (course_id, title_ar, max_attempts, pass_percent, is_published, created_by)
         VALUES (?, ?, 3, 50, 1, ?)',
        [$courseI, 'اختبار الرؤية', $adminId]
    );
    $insightQuizId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_quiz_attempts (quiz_id, user_id, attempt_no, status, submitted_at, score, max_score, percent, passed)
         VALUES (?, ?, 1, "submitted", NOW(), 8, 10, 80.00, 1)',
        [$insightQuizId, $studentI1]
    );
    DB::execute(
        'INSERT INTO nv_quiz_attempts (quiz_id, user_id, attempt_no, status, submitted_at, score, max_score, percent, passed)
         VALUES (?, ?, 1, "submitted", NOW(), 4, 10, 40.00, 0)',
        [$insightQuizId, $studentI2]
    );

    DB::execute(
        'INSERT INTO nv_assignments (course_id, title_ar, max_score, due_at, is_published, created_by)
         VALUES (?, ?, 100, DATE_ADD(NOW(), INTERVAL 1 DAY), 1, ?)',
        [$courseI, 'واجب مستقبلي', $adminId]
    );
    $assignmentI1 = DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
         VALUES (?, ?, 1, "submitted", NOW())',
        [$assignmentI1, $studentI1]
    );

    DB::execute(
        'INSERT INTO nv_assignments (course_id, title_ar, max_score, due_at, is_published, created_by)
         VALUES (?, ?, 100, DATE_SUB(NOW(), INTERVAL 1 DAY), 1, ?)',
        [$courseI, 'واجب متأخر', $adminId]
    );
    $assignmentI2 = DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
         VALUES (?, ?, 1, "submitted", NOW())',
        [$assignmentI2, $studentI1]
    );

    p24Check('instructor insights compute new metrics from real rows and stay scoped', function () use (
        $insightInstructorId,
        $instructorAId,
        $courseI,
        $lessonI2
    ) {
        $data = LearningInsights::forInstructor($insightInstructorId);
        $metrics = $data['metrics'];

        $courseIdsInData = array_map(static fn (array $row): int => (int) $row['id'], (array) $data['courses']);
        p24Expect($courseIdsInData === [$courseI], 'insight course scope mismatch');

        p24Expect((int) $metrics['students'] === 2, 'students metric expected 2, got ' . $metrics['students']);
        p24Expect((int) $metrics['active_students'] === 1, 'active_students expected 1, got ' . $metrics['active_students']);
        p24Expect(
            $metrics['avg_quiz_score'] !== null && abs((float) $metrics['avg_quiz_score'] - 60.0) < 0.01,
            'avg_quiz_score expected 60, got ' . var_export($metrics['avg_quiz_score'], true)
        );
        p24Expect((int) $metrics['submission_rate'] === 50, 'submission_rate expected 50, got ' . var_export($metrics['submission_rate'], true));
        p24Expect((int) $metrics['late_students'] === 2, 'late_students expected 2, got ' . var_export($metrics['late_students'], true));
        p24Expect((int) $metrics['pending_grading'] === 2, 'pending_grading expected 2, got ' . $metrics['pending_grading']);

        $viewed = $data['most_viewed'];
        p24Expect($viewed !== [], 'most_viewed empty');
        p24Expect((int) $viewed[0]['id'] === $lessonI2, 'most_viewed should lead with the more viewed lesson');
        p24Expect((int) $viewed[0]['viewers'] === 2, 'most_viewed viewers mismatch');
        p24Expect((int) $viewed[0]['completions'] === 0, 'most_viewed completions mismatch');

        $dropoff = $data['dropoff'];
        p24Expect($dropoff !== [], 'dropoff empty');
        p24Expect((int) $dropoff[0]['id'] === $lessonI2, 'dropoff should point at the incomplete lesson');
        p24Expect((int) $dropoff[0]['started'] === 2, 'dropoff started mismatch');
        p24Expect((int) $dropoff[0]['completed'] === 0, 'dropoff completed mismatch');
        p24Expect((int) $dropoff[0]['drop_percent'] === 100, 'dropoff percent mismatch');

        $other = LearningInsights::forInstructor($instructorAId);
        $otherIds = array_map(static fn (array $row): int => (int) $row['id'], (array) $other['courses']);
        p24Expect(!in_array($courseI, $otherIds, true), 'other instructor sees scoped analytics');

        return 'active=1, quiz=60, rate=50, late=2, dropoff=100%';
    });

    // --------------------------------------------------------- admin audit log

    p24Check('admin audit page filters, paginates and sanitizes input', function () use ($adminId, $courseI) {
        p24Expect(AdminAudit::available(), 'audit table unavailable');

        $ids = [];
        DB::transaction(static function () use ($adminId, $courseI, &$ids): void {
            $ids[] = AdminAudit::record($adminId, AdminAudit::ASSIGNMENT_UPDATE, $courseI, [
                'entity' => 'assignment', 'operation' => 'create', 'entity_id' => 1,
            ]);
            $ids[] = AdminAudit::record($adminId, AdminAudit::ASSIGNMENT_UPDATE, $courseI, [
                'entity' => 'assignment', 'operation' => 'update', 'entity_id' => 2,
            ]);
        });

        $filters = ['actor' => $adminId, 'action' => AdminAudit::ASSIGNMENT_UPDATE, 'from' => date('Y-m-d'), 'to' => date('Y-m-d')];
        $page1 = AdminAudit::page(1, 1, $filters);
        p24Expect((int) $page1['pagination']['total'] >= 2, 'expected at least two audit rows for actor');
        p24Expect(count($page1['items']) === 1, 'perPage=1 should return one item');
        p24Expect((int) $page1['items'][0]['id'] === max($ids), 'audit page 1 should be newest');
        p24Expect((int) $page1['pagination']['pages'] >= 2, 'expected pagination');

        $page2 = AdminAudit::page(2, 1, $filters);
        p24Expect(count($page2['items']) === 1, 'page 2 should return one item');
        p24Expect((int) $page2['items'][0]['id'] === min($ids), 'audit page 2 should be older');
        p24Expect((int) $page2['pagination']['page'] === 2, 'page echo mismatch');

        p24Expect(in_array(AdminAudit::ASSIGNMENT_UPDATE, $page1['actions'], true), 'actions list missing action');
        $actorIds = array_map(static fn (array $row): int => (int) $row['id'], $page1['actors']);
        p24Expect(in_array($adminId, $actorIds, true), 'actors list missing actor');

        $item = $page1['items'][0];
        p24Expect((string) $item['action'] === AdminAudit::ASSIGNMENT_UPDATE, 'item action mismatch');
        p24Expect((string) $item['ip'] === '' || filter_var($item['ip'], FILTER_VALIDATE_IP) !== false, 'ip field invalid');

        $swapped = AdminAudit::page(1, 25, [
            'actor' => $adminId,
            'action' => AdminAudit::ASSIGNMENT_UPDATE,
            'from' => date('Y-m-d'),
            'to' => date('Y-m-d', strtotime('-1 day')),
        ]);
        p24Expect($swapped['filters']['from'] === date('Y-m-d', strtotime('-1 day')), 'from/to should swap');
        p24Expect($swapped['pagination']['total'] >= 2, 'swapped range lost rows');

        $invalid = AdminAudit::page(1, 25, ['actor' => -5, 'action' => 'DROP TABLE x', 'from' => 'not-a-date']);
        p24Expect($invalid['filters']['actor'] === 0 && $invalid['filters']['action'] === '' && $invalid['filters']['from'] === '', 'invalid filters not cleared');

        return 'filtered, paged, sanitized';
    });

    // ------------------------------------------------------------------ search

    $paidCourse = p24Course($prefix . '-search-paid', $instructorAId, $adminId, [
        'title_ar' => 'دورة مدفوعة ' . $suffix,
        'is_free'  => 0,
        'price'    => 250,
    ]);
    $courseIds[] = $paidCourse;
    $paidTitleToken = 'paidtitle' . $suffix;
    $paidContentToken = 'paidbody' . $suffix;
    $freeTitleToken = 'freetitle' . $suffix;
    $paidLessonId = p24Lesson($paidCourse, $adminId, 'عنوان ' . $paidTitleToken, [
        'content' => 'نص سري ' . $paidContentToken . ' داخل الدرس',
        'description_ar' => 'وصف عام',
        'is_free' => 0,
    ]);
    p24Lesson($paidCourse, $adminId, 'معاينة ' . $freeTitleToken, [
        'content' => 'معاينة مجانية',
        'description_ar' => 'معاينة',
        'is_free' => 1,
    ]);

    $searchEnrolled = $studentIds['a'];
    $searchOutsider = $studentIds['b'];
    p24Enroll($searchEnrolled, $paidCourse);

    $qToken = 'qtoken' . $suffix;
    $aToken = 'atoken' . $suffix;
    DB::execute(
        'INSERT INTO nv_course_questions (course_id, lesson_id, user_id, body, status)
         VALUES (?, ?, ?, ?, "open")',
        [$paidCourse, $paidLessonId, $searchEnrolled, 'سؤال خاص ' . $qToken . ' عن الدرس']
    );
    $searchQuestionId = DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_course_answers (question_id, user_id, body) VALUES (?, ?, ?)',
        [$searchQuestionId, $instructorAId, 'إجابة ' . $aToken . ' للمساعدة']
    );

    p24Check('user-aware search hides paid content and questions from non-enrolled users', function () use (
        $searchEnrolled,
        $searchOutsider,
        $paidTitleToken,
        $paidContentToken,
        $freeTitleToken,
        $paidLessonId
    ) {
        $lessonFilter = ['type' => 'lessons'];

        $guestTitle = Search::run($paidTitleToken, $lessonFilter, 1, 0);
        p24Expect((int) $guestTitle['groups']['lessons']['total'] === 0, 'guest saw paid lesson title');

        $outsiderTitle = Search::run($paidTitleToken, $lessonFilter, 1, $searchOutsider);
        p24Expect((int) $outsiderTitle['groups']['lessons']['total'] === 0, 'non-enrolled student saw paid lesson title');

        $enrolledTitle = Search::run($paidTitleToken, $lessonFilter, 1, $searchEnrolled);
        p24Expect((int) $enrolledTitle['groups']['lessons']['total'] === 1, 'enrolled student cannot find paid lesson');
        p24Expect((int) $enrolledTitle['groups']['lessons']['items'][0]['id'] === $paidLessonId, 'wrong lesson matched');

        $guestContent = Search::run($paidContentToken, $lessonFilter, 1, 0);
        p24Expect((int) $guestContent['groups']['lessons']['total'] === 0, 'guest matched paid lesson body');

        $outsiderContent = Search::run($paidContentToken, $lessonFilter, 1, $searchOutsider);
        p24Expect((int) $outsiderContent['groups']['lessons']['total'] === 0, 'outsider matched paid lesson body');

        $enrolledContent = Search::run($paidContentToken, $lessonFilter, 1, $searchEnrolled);
        p24Expect((int) $enrolledContent['groups']['lessons']['total'] === 1, 'enrolled student cannot search paid lesson body');

        $guestFree = Search::run($freeTitleToken, $lessonFilter, 1, 0);
        p24Expect((int) $guestFree['groups']['lessons']['total'] === 1, 'guest cannot see free lesson');

        $meta = (string) $enrolledTitle['groups']['lessons']['items'][0]['meta'];
        p24Expect(!str_contains($meta, 'phase24.'), 'raw lang key leaked into lesson meta');
        p24Expect(!str_contains($meta, 'phase14.'), 'raw lang key leaked into lesson meta');

        $questionsType = Search::run($paidTitleToken, ['type' => 'questions'], 1, 0);
        p24Expect((int) $questionsType['groups']['questions']['total'] === 0, 'guest question search returned rows');

        return 'paid title/body gated to enrolled viewer';
    });

    p24Check('question search returns enrolled questions and matches answers', function () use (
        $searchEnrolled,
        $searchOutsider,
        $qToken,
        $aToken,
        $searchQuestionId
    ) {
        $filter = ['type' => 'questions'];

        $byQuestion = Search::run($qToken, $filter, 1, $searchEnrolled);
        p24Expect((int) $byQuestion['groups']['questions']['total'] === 1, 'enrolled question search failed');
        $item = $byQuestion['groups']['questions']['items'][0];
        p24Expect((int) $item['id'] === $searchQuestionId, 'wrong question matched');
        p24Expect(str_contains((string) $item['meta'], '1'), 'answer count missing');
        p24Expect(!str_contains((string) $item['meta'], 'phase24.'), 'raw meta key leaked');

        $byAnswer = Search::run($aToken, $filter, 1, $searchEnrolled);
        p24Expect((int) $byAnswer['groups']['questions']['total'] === 1, 'answer body search failed');

        $outsider = Search::run($qToken, $filter, 1, $searchOutsider);
        p24Expect((int) $outsider['groups']['questions']['total'] === 0, 'non-enrolled student saw questions');

        $guest = Search::run($qToken, $filter, 1, 0);
        p24Expect((int) $guest['groups']['questions']['total'] === 0, 'guest saw questions');

        $all = Search::run($qToken, ['type' => 'all'], 1, $searchEnrolled);
        p24Expect((int) $all['groups']['questions']['total'] === 1, 'all search missing question group');

        $pagination = $byQuestion['pagination'];
        p24Expect((int) $pagination['total'] === 1 && (int) $pagination['page'] === 1, 'question pagination mismatch');

        return 'question + answer matched for enrolled only';
    });

    // ------------------------------------------------------------------ mailer

    p24Check('mailer supports mock/log/test guard and escapes templates', static function () {
        $original = Config::all();
        $logFile = NV_BASE_PATH . '/storage/logs/mail-' . date('Y-m-d') . '.log';
        $bodyMarker = 'TOP-SECRET-BODY-' . bin2hex(random_bytes(4));
        $subjectMarker = 'P24 mail test ' . bin2hex(random_bytes(3));

        try {
            Mailer::resetMock();

            $config = $original;
            $config['mail']['driver'] = 'mock';
            Config::load($config);

            p24Expect(Mailer::send('student@example.test', $subjectMarker, 'Reset token ' . $bodyMarker) === true, 'mock send returned false');
            $outbox = Mailer::mockOutbox();
            p24Expect(count($outbox) === 1, 'mock outbox expected one message');
            p24Expect($outbox[0]['to'] === 'student@example.test' && $outbox[0]['subject'] === $subjectMarker, 'mock message fields mismatch');
            p24Expect(str_contains($outbox[0]['body'], $bodyMarker), 'mock body not preserved');

            p24Expect(Mailer::send('not-an-email', 'Subject', 'Body') === false, 'invalid email accepted');
            p24Expect(Mailer::send('student@example.test', "Bad\r\nBcc: x@example.test", 'Body') === false, 'CRLF subject accepted');

            $logExists = is_file($logFile);
            p24Expect($logExists, 'mail log file was not written');
            $logContent = (string) file_get_contents($logFile);
            p24Expect(!str_contains($logContent, $bodyMarker), 'mail body leaked into mail log');
            p24Expect(str_contains($logContent, 'body_redacted'), 'log record missing body_redacted flag');

            // Mock must refuse outside testing even if someone configures it.
            $config['app']['env'] = 'production';
            Config::load($config);
            Mailer::resetMock();
            p24Expect(Mailer::send('student@example.test', $subjectMarker, 'Body') === false, 'mock accepted outside testing');
            p24Expect(Mailer::mockOutbox() === [], 'mock outbox filled outside testing');

            // SMTP without host fails safely (no throw, no connection).
            $config['mail']['driver'] = 'smtp';
            $config['mail']['host'] = '';
            Config::load($config);
            p24Expect(Mailer::send('student@example.test', $subjectMarker, 'Body') === false, 'smtp without host returned true');

            // Unknown driver fails closed.
            $config['mail']['driver'] = 'bogus';
            Config::load($config);
            p24Expect(Mailer::send('student@example.test', $subjectMarker, 'Body') === false, 'unknown driver returned true');

            $html = Mailer::template('<b>عنوان</b>', "سطر\n<script>alert(1)</script>", 'زر', 'javascript:alert(2)');
            p24Expect(str_starts_with($html, '<!doctype html>'), 'template doctype missing');
            p24Expect(str_contains($html, 'dir="rtl"') && str_contains($html, 'lang="ar"'), 'template not RTL Arabic');
            p24Expect(!str_contains($html, '<script>'), 'template failed to escape script');
            p24Expect(!str_contains($html, '<b>عنوان'), 'template failed to escape title');
            p24Expect(!str_contains($html, 'javascript:'), 'template kept javascript CTA URL');

            $cta = Mailer::template('عنوان', 'نص', 'افتح', 'https://example.test/a?b=1&c=2');
            p24Expect(str_contains($cta, 'href="https://example.test/a?b=1&amp;c=2"'), 'safe CTA link missing or unescaped');

            return 'mock/log/smtp guard + template escaping';
        } finally {
            Config::load($original);
            Mailer::resetMock();
        }
    });
} finally {
    if ($courseIds !== []) {
        $uniqueCourses = array_values(array_unique(array_map('intval', $courseIds)));
        $placeholders = implode(',', array_fill(0, count($uniqueCourses), '?'));
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $uniqueCourses);
    }

    if ($userIds !== []) {
        DB::execute(
            'DELETE FROM nv_activity_log WHERE id > ? AND actor_user_id IN ('
            . implode(',', array_fill(0, count($userIds), '?')) . ')',
            array_merge([$auditWatermark], array_map('intval', $userIds))
        );

        $uniqueUsers = array_values(array_unique(array_map('intval', $userIds)));
        $placeholders = implode(',', array_fill(0, count($uniqueUsers), '?'));
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $placeholders . ')', $uniqueUsers);
    }

    foreach ($p24TempFiles as $tempPath) {
        if (is_string($tempPath) && is_file($tempPath)) {
            @unlink($tempPath);
        }
    }
}

$passed = count(array_filter($results, static fn (array $row): bool => $row['ok']));
$failed = count($results) - $passed;

echo "Novavix Academy — Phase 24 services suite\n";
echo str_repeat('-', 70) . "\n";

foreach ($results as $row) {
    echo ($row['ok'] ? '[PASS] ' : '[FAIL] ') . $row['name']
        . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '') . "\n";
}

echo str_repeat('-', 70) . "\n";
echo 'Phase 24 services: ' . $passed . ' passed, ' . $failed . " failed.\n";

exit($failed === 0 ? 0 : 1);
