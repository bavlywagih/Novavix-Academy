<?php

declare(strict_types=1);

/**
 * Phase 17 — dashboard feeds, assignments/grades notifications, learning
 * insights, instructor student detail and duplicate-safe progress.
 *
 * Run: php tests/phase17-insights.php
 *
 * Isolated *_test database only. Courses, users, enrollments, progress,
 * assignments, submissions and notifications created here are removed in the
 * finally block. No runtime database or migration is touched.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\Assignments;
use App\Services\LearningInsights;
use App\Services\Notifications;
use App\Services\StudentLearning;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function p17Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p17Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $result */
function p17Ok(array $result, string $context): array
{
    p17Expect(
        ($result['ok'] ?? null) === true,
        $context . ' expected ok, got ' . (json_encode($result, JSON_UNESCAPED_UNICODE) ?: '?')
    );

    return $result;
}

function p17User(string $role, string $email, string $label): int
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    p17Expect($roleId > 0, 'missing role ' . $role);

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase17', $label, $email, '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'active']
    );

    return DB::lastInsertId();
}

function p17Session(int $userId): void
{
    $row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    p17Expect($row !== null, 'fixture user missing');

    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

function p17Course(string $slug, string $title, int $instructorId, int $actorId): int
{
    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, title_en, slug, summary_ar, summary_en, level, duration,
             price, status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$title, $title . ' EN', $slug, 'ملخص', 'Summary', 'beginner', '1 hour', 0, 'published', $instructorId, $actorId, $actorId]
    );

    return DB::lastInsertId();
}

/** @return array{section: int, lesson: int} */
function p17Lesson(int $courseId, int $actorId, string $title): array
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

    return ['section' => $sectionId, 'lesson' => DB::lastInsertId()];
}

$suffix = bin2hex(random_bytes(5));
$prefix = 'phase17.' . $suffix;
$adminId = $instructorAId = $instructorBId = $studentAId = $studentBId = $outsiderId = 0;
$courseAId = $courseBId = 0;
$assignmentId = 0;
$lessonA1 = $lessonA2 = $lessonB1 = 0;

try {
    $adminId       = p17User('admin', $prefix . '.admin@novavix.test', 'Admin');
    $instructorAId = p17User('instructor', $prefix . '.insta@novavix.test', 'InstA');
    $instructorBId = p17User('instructor', $prefix . '.instb@novavix.test', 'InstB');
    $studentAId    = p17User('student', $prefix . '.studenta@novavix.test', 'StudentA');
    $studentBId    = p17User('student', $prefix . '.studentb@novavix.test', 'StudentB');
    $outsiderId    = p17User('student', $prefix . '.outsider@novavix.test', 'Outsider');

    $courseAId = p17Course($prefix . '-a', 'Phase 17 A', $instructorAId, $adminId);
    $courseBId = p17Course($prefix . '-b', 'Phase 17 B', $instructorBId, $adminId);

    $la1 = p17Lesson($courseAId, $adminId, 'A lesson 1');
    $la2 = p17Lesson($courseAId, $adminId, 'A lesson 2');
    $lb1 = p17Lesson($courseBId, $adminId, 'B lesson 1');
    $lessonA1 = (int) $la1['lesson'];
    $lessonA2 = (int) $la2['lesson'];
    $lessonB1 = (int) $lb1['lesson'];

    foreach ([[$studentAId, $courseAId], [$studentBId, $courseAId], [$studentAId, $courseBId]] as [$uid, $cid]) {
        DB::execute(
            'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
             VALUES (?, ?, ?, ?, NOW())',
            [$uid, $cid, 'active', 'self']
        );
    }

    // Student A has 50% in course A and 0% in B; student B has 0% in A.
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, completed_at)
         VALUES (?, ?, ?, NOW())',
        [$studentAId, $courseAId, $lessonA1]
    );

    p17Session($adminId);

    p17Check('assignments migration is available in the test database', function () {
        p17Expect(Assignments::available(), 'assignment tables missing');
        p17Expect(
            DB::scalar("SELECT migration FROM nv_schema_migrations WHERE migration = '017_assignments.sql'") !== null,
            '017 migration row missing'
        );

        return '017 present';
    });

    p17Check('publishing an assignment notifies every actively enrolled student only', function () use (
        $adminId,
        $courseAId,
        $studentAId,
        $studentBId,
        $outsiderId,
        &$assignmentId
    ) {
        $created = p17Ok(Assignments::create($adminId, [
            'course_id'       => (string) $courseAId,
            'title_ar'        => 'واجب الفصل السابع عشر',
            'title_en'        => 'Phase 17 assignment',
            'instructions_ar' => 'سلّم ملفًا.',
            'instructions_en' => 'Submit a file.',
            'max_score'       => '100',
            'due_at'          => date('d/m/Y H:i', strtotime('+3 days')),
            'is_published'    => '1',
        ]), 'create assignment');

        $assignmentId = (int) ($created['id'] ?? 0);
        p17Expect($assignmentId > 0, 'assignment id missing');

        $forA = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = "assignment"',
            [$studentAId]
        );
        $forB = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = "assignment"',
            [$studentBId]
        );
        $unrelated = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = "assignment"',
            [$outsiderId]
        );

        p17Expect($forA === 1 && $forB === 1, 'enrolled students must each get one notification');
        p17Expect($unrelated === 0, 'unrelated user got a notification');

        $recent = Notifications::recent($studentAId, 5);
        p17Expect(($recent[0]['type'] ?? '') === 'assignment', 'assignment notification is not first');

        $copy = DB::fetch(
            'SELECT title_ar, title_en, body_ar, body_en FROM nv_notifications
             WHERE user_id = ? AND type = "assignment" ORDER BY id DESC LIMIT 1',
            [$studentAId]
        );
        p17Expect(str_contains((string) $copy['title_ar'], 'واجب جديد في Phase 17 A'), 'Arabic title uses the wrong params');
        p17Expect(str_contains((string) $copy['title_en'], 'New assignment in Phase 17 A EN'), 'English title uses Arabic params');
        p17Expect(str_contains((string) $copy['body_en'], 'Phase 17 assignment'), 'English body uses the Arabic assignment title');

        return '2 of 2 enrolled students';
    });

    p17Check('the dashboard lists only unsubmitted open assignments', function () use ($studentAId, $studentBId, $assignmentId) {
        $feed = Assignments::dashboardForStudent($studentAId, 5);
        p17Expect(($feed['supported'] ?? false) === true, 'dashboard feed unsupported');
        p17Expect(count((array) $feed['upcoming']) === 1, 'expected one upcoming assignment');
        p17Expect((int) $feed['upcoming'][0]['id'] === $assignmentId, 'wrong upcoming assignment');
        p17Expect((array) $feed['grades'] === [], 'unexpected grades');

        DB::execute(
            'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
             VALUES (?, ?, 1, "submitted", NOW())',
            [$assignmentId, $studentAId]
        );

        $after = Assignments::dashboardForStudent($studentAId, 5);
        p17Expect((array) $after['upcoming'] === [], 'submitted assignment still shows as upcoming');

        $forB = Assignments::dashboardForStudent($studentBId, 5);
        p17Expect(count((array) $forB['upcoming']) === 1, 'other enrolled student lost the upcoming assignment');

        return 'open + unsubmitted only';
    });

    p17Check('grading notifies the owner with score and feedback, never another student', function () use (
        $adminId,
        $assignmentId,
        $studentAId,
        $studentBId
    ) {
        $submissionId = (int) DB::scalar(
            'SELECT id FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?',
            [$assignmentId, $studentAId]
        );
        p17Expect($submissionId > 0, 'submission missing');

        p17Ok(Assignments::grade($adminId, $submissionId, '80', 'Good structure'), 'grade submission');

        $gradeA = DB::fetch(
            'SELECT type, title_ar, title_en, body_ar, body_en, url FROM nv_notifications
             WHERE user_id = ? AND type = "grade" ORDER BY id DESC LIMIT 1',
            [$studentAId]
        );
        p17Expect($gradeA !== null, 'student did not receive a grade notification');
        p17Expect(str_contains((string) $gradeA['title_ar'], 'تم تصحيح واجب الفصل السابع عشر'), 'Arabic grade title is wrong');
        p17Expect(str_contains((string) $gradeA['title_en'], 'Phase 17 assignment was graded'), 'English grade title uses Arabic params');
        p17Expect(str_contains((string) $gradeA['body_en'], 'Phase 17 A EN'), 'English grade body uses the Arabic course title');
        p17Expect(str_contains((string) $gradeA['body_ar'], '80'), 'Arabic body is missing the score');
        p17Expect(str_contains((string) $gradeA['body_en'], 'Good structure'), 'English body is missing feedback');
        p17Expect(str_contains((string) $gradeA['url'], 'student/assignments'), 'notification URL is wrong');

        $gradeB = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = "grade"',
            [$studentBId]
        );
        p17Expect($gradeB === 0, 'a different student received the grade notification');

        $feed = Assignments::dashboardForStudent($studentAId, 5);
        p17Expect(count((array) $feed['grades']) === 1, 'grade feed should have one row');
        p17Expect((float) $feed['grades'][0]['best_score'] === 80.0, 'best score mismatch');

        return 'owner only + 80/100';
    });

    p17Check('duplicate completion is idempotent and updates the course percentage', function () use (
        $studentAId,
        $courseAId,
        $lessonA1
    ) {
        p17Ok(StudentLearning::setCompleted($studentAId, $lessonA1, true), 'first completion');
        p17Ok(StudentLearning::setCompleted($studentAId, $lessonA1, true), 'duplicate completion');

        $rows = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_lesson_progress WHERE user_id = ? AND lesson_id = ?',
            [$studentAId, $lessonA1]
        );
        p17Expect($rows === 1, 'duplicate completion created extra rows');

        $progress = StudentLearning::courseProgress($studentAId, $courseAId);
        p17Expect((int) $progress['total'] === 2, 'course total lessons mismatch');
        p17Expect((int) $progress['completed'] === 1, 'course completed lessons mismatch');
        p17Expect((int) $progress['percent'] === 50, 'course percentage mismatch');

        return 'one row, 50%';
    });

    p17Check('lesson completion rejects a tampered lesson id from an unenrolled student', function () use (
        $outsiderId,
        $lessonA1
    ) {
        $result = StudentLearning::setCompleted($outsiderId, $lessonA1, true);
        p17Expect(($result['ok'] ?? null) === false, 'unenrolled student completed a lesson');
        p17Expect(
            in_array((string) ($result['error'] ?? ''), ['not_found', 'enrollment_required'], true),
            'unexpected rejection reason: ' . (string) ($result['error'] ?? '')
        );
        p17Expect(
            (int) DB::scalar(
                'SELECT COUNT(*) FROM nv_lesson_progress WHERE user_id = ? AND lesson_id = ?',
                [$outsiderId, $lessonA1]
            ) === 0,
            'rejected completion still wrote a progress row'
        );

        return 'rejected: ' . (string) ($result['error'] ?? '');
    });

    p17Check('instructor insights are scoped to owned courses', function () use (
        $instructorAId,
        $instructorBId,
        $studentAId,
        $studentBId,
        $courseAId,
        $courseBId,
        $assignmentId
    ) {
        DB::execute(
            'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
             VALUES (?, ?, 1, "submitted", NOW())',
            [$assignmentId, $studentBId]
        );

        $a = LearningInsights::forInstructor($instructorAId);
        p17Expect(count((array) $a['courses']) === 1, 'instructor A should see exactly one course');
        p17Expect((int) $a['courses'][0]['id'] === $courseAId, 'instructor A sees a foreign course');
        p17Expect((int) $a['metrics']['students'] === 2, 'instructor A student count mismatch');
        p17Expect(count((array) $a['top']) >= 1, 'instructor A top students missing');
        p17Expect((int) $a['top'][0]['user_id'] === $studentAId, 'unexpected top student');
        p17Expect((int) $a['top'][0]['percent'] === 50, 'top student percent mismatch');
        p17Expect(count((array) $a['behind']) >= 1, 'instructor A behind students missing');
        p17Expect((int) $a['pending'][0]['id'] === $assignmentId, 'pending grading assignment missing');

        $b = LearningInsights::forInstructor($instructorBId);
        p17Expect(count((array) $b['courses']) === 1, 'instructor B should see exactly one course');
        p17Expect((int) $b['courses'][0]['id'] === $courseBId, 'instructor B sees a foreign course');

        $admin = LearningInsights::forAdmin();
        $ids = array_map(static fn (array $row): int => (int) $row['id'], (array) $admin['courses']);
        p17Expect(in_array($courseAId, $ids, true) && in_array($courseBId, $ids, true), 'admin insights miss courses');
        $distinctStudents = (int) DB::scalar(
            'SELECT COUNT(DISTINCT e.user_id) FROM nv_course_enrollments e
             INNER JOIN nv_courses c ON c.id = e.course_id'
        );
        p17Expect((int) $admin['metrics']['students'] === $distinctStudents, 'admin metric must count distinct students, not enrollments');

        return 'A=1 course, B=1 course, admin sees both';
    });

    p17Check('instructor student detail only exposes shared courses and assignments', function () use (
        $instructorAId,
        $instructorBId,
        $studentAId,
        $courseAId,
        $courseBId,
        $assignmentId,
        $outsiderId
    ) {
        $shared = LearningInsights::instructorStudent($instructorAId, $studentAId);
        p17Expect($shared !== null, 'instructor A cannot see their student');
        p17Expect(count((array) $shared['courses']) === 1, 'shared courses should be one');
        p17Expect((int) $shared['courses'][0]['id'] === $courseAId, 'wrong shared course');
        p17Expect(count((array) $shared['assignments']) === 1, 'shared assignments should be one');
        p17Expect((int) $shared['assignments'][0]['id'] === $assignmentId, 'wrong shared assignment');
        p17Expect((float) $shared['assignments'][0]['best_score'] === 80.0, 'detail best score mismatch');

        $other = LearningInsights::instructorStudent($instructorBId, $studentAId);
        p17Expect($other !== null, 'instructor B cannot see an enrolled student');
        $otherIds = array_map(static fn (array $row): int => (int) $row['id'], (array) $other['courses']);
        p17Expect(!in_array($courseAId, $otherIds, true), 'instructor B can see instructor A course');
        p17Expect(in_array($courseBId, $otherIds, true), 'instructor B cannot see their own course');

        p17Expect(LearningInsights::instructorStudent($instructorAId, $outsiderId) === null, 'outsider student was exposed');

        return 'owned courses only';
    });

    p17Check('notification feeds stay isolated per user', function () use ($studentAId, $studentBId) {
        $a = Notifications::recent($studentAId, 10);
        $b = Notifications::recent($studentBId, 10);
        $aTypes = array_column($a, 'type');
        $bTypes = array_column($b, 'type');

        p17Expect(in_array('grade', $aTypes, true), 'student A is missing their grade');
        p17Expect(!in_array('grade', $bTypes, true), 'student B can see student A grade');
        p17Expect((int) Notifications::unread($studentAId) >= 2, 'unread count missing assignment + grade');
        p17Expect((int) Notifications::unread($studentBId) === 1, 'student B unread count mismatch');

        return 'A=2, B=1';
    });
} finally {
    if ($courseAId > 0 || $courseBId > 0) {
        $ids = array_values(array_filter([$courseAId, $courseBId]));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $ids);
    }

    $users = DB::fetchAll("SELECT id FROM nv_users WHERE email LIKE 'phase17.%'");
    foreach ($users as $user) {
        DB::execute('DELETE FROM nv_users WHERE id = ?', [(int) $user['id']]);
    }
}

$passed = count(array_filter($results, static fn (array $row): bool => $row['ok']));
$failed = count($results) - $passed;

echo "Novavix Academy — Phase 17 dashboard & insights suite\n";
echo str_repeat('-', 70) . "\n";

foreach ($results as $row) {
    echo ($row['ok'] ? '[PASS] ' : '[FAIL] ') . $row['name']
        . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '') . "\n";
}

echo str_repeat('-', 70) . "\n";
echo 'Phase 17: ' . $passed . ' passed, ' . $failed . " failed.\n";

exit($failed === 0 ? 0 : 1);
