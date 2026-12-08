<?php

declare(strict_types=1);

/**
 * Phase 7 — service tests for enrollment, lesson progress and the dashboard.
 *
 * Run: php tests/phase7-student.php
 *
 * Only the isolated *_test database is used. Fixtures are prefixed with
 * "p7svc-" and removed afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Core\Lang;
use App\Core\Locale;
use App\Services\AdminCourses;
use App\Services\StudentLearning;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function p7Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p7Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p7RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p7Expect($id > 0, 'missing role ' . $name);

    return $id;
}

function p7User(int $roleId, string $first, string $last, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash('Phase7Svc12345', PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

/**
 * @param array<string, mixed> $overrides
 */
function p7Course(int $adminId, string $slug, array $overrides = []): int
{
    $form = array_merge([
        'title_ar'       => 'كورس المرحلة ' . $slug,
        'title_en'       => 'Phase Seven ' . $slug,
        'slug'           => $slug,
        'summary_ar'     => 'ملخص',
        'summary_en'     => 'Summary',
        'description_ar' => 'وصف',
        'description_en' => 'Description',
        'level'          => 'beginner',
        'duration'       => '2 hours',
        'price'          => '0',
        'discount_price' => '',
        'is_free'        => '1',
        'is_featured'    => '',
        'status'         => 'published',
        'sort_order'     => '0',
        'category_ids'   => [],
    ], $overrides);

    $result = AdminCourses::create($adminId, $form);
    p7Expect(($result['ok'] ?? null) === true, 'course ' . $slug . ' failed: ' . json_encode($result));

    return (int) $result['id'];
}

/**
 * @return array{section: int, lessons: array<int, int>}
 */
function p7Lessons(int $courseId, int $count, int $seconds = 600): array
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order) VALUES (?, ?, ?, ?)',
        [$courseId, 'القسم', 'Section', 0]
    );
    $sectionId = DB::lastInsertId();

    $lessons = [];

    for ($i = 1; $i <= $count; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons
                (course_id, section_id, title_ar, title_en, content_type, duration_seconds, is_visible, is_free)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$courseId, $sectionId, 'درس ' . $i, 'Lesson ' . $i, 'text', $seconds, 1, 1]
        );
        $lessons[] = DB::lastInsertId();
    }

    return ['section' => $sectionId, 'lessons' => $lessons];
}

// ------------------------------------------------------------------ fixtures

Lang::load('ar');
Lang::load('en');
Locale::set('ar');

$adminRole   = p7RoleId('admin');
$studentRole = p7RoleId('student');

$suffix      = bin2hex(random_bytes(5));
$emailBase   = 'phase7.svc.' . $suffix . '.';
$slugBase    = 'p7svc-' . $suffix . '-';

$adminId   = p7User($adminRole, 'Phase7', 'Admin', $emailBase . 'admin@novavix.test');
$studentId = p7User($studentRole, 'Mona', 'Ali', $emailBase . 'student@novavix.test');
$otherId   = p7User($studentRole, 'Omar', 'Hassan', $emailBase . 'other@novavix.test');

// The course factory runs through the admin guard; give the CLI process a
// valid admin session exactly like the other service suites do.
$adminRow = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$adminId]);
$_SESSION['auth_user_id']         = (int) $adminRow['id'];
$_SESSION['auth_session_version'] = (int) $adminRow['session_version'];
$_SESSION['auth_started_at']      = time();
$_SESSION['auth_last_seen']       = time();

$courseIds = [];
$freeId = $paidId = $draftId = 0;

try {
    $freeId  = p7Course($adminId, $slugBase . 'free');
    $paidId  = p7Course($adminId, $slugBase . 'paid', ['is_free' => '', 'price' => '199']);
    $draftId = p7Course($adminId, $slugBase . 'draft', ['status' => 'draft']);

    $courseIds = [$freeId, $paidId, $draftId];

    $freeLessons  = p7Lessons($freeId, 3, 600);
    $freeLessonA  = $freeLessons['lessons'][0];
    $freeLessonB  = $freeLessons['lessons'][1];
    $freeLessonC  = $freeLessons['lessons'][2];
    p7Lessons($paidId, 1, 300);
    p7Lessons($draftId, 1, 300);

    // ------------------------------------------------------------ enrollment

    p7Check('a student can enroll in a free published course', function () use ($studentId, $slugBase) {
        $result = StudentLearning::enroll($studentId, $slugBase . 'free');
        p7Expect(($result['ok'] ?? null) === true, 'enroll failed');
        p7Expect(($result['already'] ?? null) === false, 'first enroll must not be "already"');

        $row = DB::fetch(
            'SELECT status, source FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
            [$studentId, (int) $result['course_id']]
        );
        p7Expect($row !== null, 'enrollment row missing');
        p7Expect((string) $row['status'] === StudentLearning::ENROLLMENT_ACTIVE, 'status ' . $row['status']);
        p7Expect((string) $row['source'] === 'self', 'source ' . $row['source']);

        return 'course ' . $result['course_id'];
    });

    p7Check('duplicate enrollment is impossible (unique key + already flag)', function () use ($studentId, $slugBase, $freeId) {
        $result = StudentLearning::enroll($studentId, $slugBase . 'free');
        p7Expect(($result['ok'] ?? null) === true, 'repeat enroll failed');
        p7Expect(($result['already'] ?? null) === true, 'repeat enroll not flagged');

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
            [$studentId, $freeId]
        );
        p7Expect($count === 1, 'expected one enrollment row, found ' . $count);

        return 'one row';
    });

    p7Check('a paid course cannot be enrolled without a payment flow', function () use ($studentId, $slugBase) {
        $result = StudentLearning::enroll($studentId, $slugBase . 'paid');
        p7Expect(($result['ok'] ?? null) === false, 'paid enroll unexpectedly ok');
        p7Expect(($result['error'] ?? '') === 'payment_required', 'error ' . ($result['error'] ?? ''));

        return 'payment_required';
    });

    p7Check('draft courses cannot be enrolled', function () use ($studentId, $slugBase) {
        $result = StudentLearning::enroll($studentId, $slugBase . 'draft');
        p7Expect(($result['ok'] ?? null) === false, 'draft enroll unexpectedly ok');
        p7Expect(($result['error'] ?? '') === 'not_available', 'error ' . ($result['error'] ?? ''));

        return 'not_available';
    });

    p7Check('unknown slugs and guests are rejected', function () use ($studentId) {
        $missing = StudentLearning::enroll($studentId, 'p7svc-does-not-exist');
        p7Expect(($missing['error'] ?? '') === 'not_found', 'unknown slug ' . ($missing['error'] ?? ''));

        $guest = StudentLearning::enroll(0, 'anything');
        p7Expect(($guest['error'] ?? '') === 'guest', 'guest ' . ($guest['error'] ?? ''));

        return 'not_found + guest';
    });

    p7Check('the dashboard starts empty for a student without enrollments', function () use ($otherId) {
        $dashboard = StudentLearning::dashboard($otherId);
        p7Expect($dashboard['courses'] === [], 'courses not empty');
        p7Expect($dashboard['activity'] === [], 'activity not empty');
        p7Expect((int) $dashboard['stats']['courses'] === 0, 'stats.courses');
        p7Expect((int) $dashboard['stats']['percent'] === 0, 'stats.percent');

        return 'empty';
    });

    p7Check('My Courses returns the enrolled course with progress fields', function () use ($studentId, $freeId) {
        $courses = StudentLearning::courses($studentId);
        p7Expect(count($courses) === 1, 'expected 1 course, got ' . count($courses));

        $card = $courses[0];
        p7Expect((int) $card['id'] === $freeId, 'wrong course');
        p7Expect((int) $card['total_lessons'] === 3, 'total lessons ' . $card['total_lessons']);
        p7Expect((int) $card['completed_lessons'] === 0, 'completed lessons');
        p7Expect((int) $card['percent'] === 0, 'percent');
        p7Expect((string) $card['learning_status'] === StudentLearning::LEARNING_NOT_STARTED, 'status ' . $card['learning_status']);
        p7Expect(str_contains((string) $card['continue_url'], '/lesson/'), 'continue url ' . $card['continue_url']);

        return 'card ok';
    });

    // ------------------------------------------------- opening vs. progress

    p7Check('opening a lesson is not completion and creates no progress row', function () use ($studentId, $freeLessonA, $freeId) {
        $result = StudentLearning::recordView($studentId, $freeLessonA);
        p7Expect(($result['ok'] ?? null) === true, 'recordView failed');

        $row = DB::fetch(
            'SELECT COUNT(*) AS c FROM nv_lesson_progress WHERE user_id = ? AND lesson_id = ?',
            [$studentId, $freeLessonA]
        );
        p7Expect((int) $row['c'] === 0, 'progress row created by a view');

        $state = StudentLearning::lessonState($studentId, $freeLessonA);
        p7Expect($state['completed'] === false, 'completed after view');
        p7Expect($state['position'] === 0, 'position after view');

        $progress = StudentLearning::courseProgress($studentId, $freeId);
        p7Expect($progress['status'] === StudentLearning::LEARNING_NOT_STARTED, 'status ' . $progress['status']);

        $last = DB::scalar(
            'SELECT last_lesson_id FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
            [$studentId, $freeId]
        );
        p7Expect((int) $last === $freeLessonA, 'last_lesson_id not recorded');

        return 'no progress row';
    });

    p7Check('progress requires enrollment (another student cannot save)', function () use ($otherId, $freeLessonA) {
        $save = StudentLearning::savePosition($otherId, $freeLessonA, 30);
        p7Expect(($save['error'] ?? '') === 'enrollment_required', 'save error ' . ($save['error'] ?? ''));

        $complete = StudentLearning::setCompleted($otherId, $freeLessonA, true);
        p7Expect(($complete['error'] ?? '') === 'enrollment_required', 'complete error ' . ($complete['error'] ?? ''));

        return 'enrollment_required';
    });

    p7Check('positions are validated and clamped to the lesson duration', function () use ($studentId, $freeLessonA) {
        $negative = StudentLearning::savePosition($studentId, $freeLessonA, -5);
        p7Expect(($negative['error'] ?? '') === 'position', 'negative accepted');

        $garbage = StudentLearning::savePosition($studentId, $freeLessonA, 'abc');
        p7Expect(($garbage['error'] ?? '') === 'position', 'garbage accepted');

        $tooBig = StudentLearning::savePosition($studentId, $freeLessonA, 900000);
        p7Expect(($tooBig['error'] ?? '') === 'position', 'absurd position accepted');

        $saved = StudentLearning::savePosition($studentId, $freeLessonA, 5000);
        p7Expect(($saved['ok'] ?? null) === true, 'valid save failed');
        p7Expect((int) $saved['position'] === 600, 'not clamped: ' . $saved['position']);

        $state = StudentLearning::lessonState($studentId, $freeLessonA);
        p7Expect((int) $state['position'] === 600, 'stored position ' . $state['position']);

        return 'clamped to 600';
    });

    p7Check('saving a position marks the course in progress but not complete', function () use ($studentId, $freeId) {
        $progress = StudentLearning::courseProgress($studentId, $freeId);
        p7Expect((int) $progress['completed'] === 0, 'completed ' . $progress['completed']);
        p7Expect($progress['status'] === StudentLearning::LEARNING_IN_PROGRESS, 'status ' . $progress['status']);
        p7Expect((int) $progress['percent'] === 0, 'percent ' . $progress['percent']);

        return 'in_progress';
    });

    p7Check('completing one of three lessons yields 33%', function () use ($studentId, $freeLessonA, $freeId) {
        $result = StudentLearning::setCompleted($studentId, $freeLessonA, true);
        p7Expect(($result['ok'] ?? null) === true, 'complete failed');
        p7Expect($result['completed'] === true, 'completed flag');

        $progress = $result['progress'];
        p7Expect((int) $progress['completed'] === 1, 'completed ' . $progress['completed']);
        p7Expect((int) $progress['percent'] === 33, 'percent ' . $progress['percent']);

        $dashboard = StudentLearning::dashboard($studentId);
        p7Expect((int) $dashboard['stats']['completed_lessons'] === 1, 'dashboard completed lessons');
        p7Expect((int) $dashboard['stats']['percent'] === 33, 'dashboard percent');

        $ids = StudentLearning::completedLessonIds($studentId, $freeId);
        p7Expect($ids === [$freeLessonA], 'completed ids ' . json_encode($ids));

        return '33%';
    });

    p7Check('completing and uncompleting is idempotent and reversible', function () use ($studentId, $freeLessonB, $freeId) {
        StudentLearning::setCompleted($studentId, $freeLessonB, true);
        StudentLearning::setCompleted($studentId, $freeLessonB, true);

        $progress = StudentLearning::courseProgress($studentId, $freeId);
        p7Expect((int) $progress['completed'] === 2, 'duplicate completion counted ' . $progress['completed']);
        p7Expect((int) $progress['percent'] === 67, 'percent ' . $progress['percent']);

        StudentLearning::setCompleted($studentId, $freeLessonB, false);
        $progress = StudentLearning::courseProgress($studentId, $freeId);
        p7Expect((int) $progress['completed'] === 1, 'after uncomplete ' . $progress['completed']);

        return '67% then 33%';
    });

    p7Check('completing every lesson marks the enrollment completed', function () use ($studentId, $freeLessonB, $freeLessonC, $freeId) {
        StudentLearning::setCompleted($studentId, $freeLessonB, true);
        $result = StudentLearning::setCompleted($studentId, $freeLessonC, true);
        p7Expect((int) $result['progress']['percent'] === 100, 'percent ' . $result['progress']['percent']);

        $row = DB::fetch(
            'SELECT status, completed_at FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
            [$studentId, $freeId]
        );
        p7Expect((string) $row['status'] === StudentLearning::ENROLLMENT_COMPLETED, 'status ' . $row['status']);
        p7Expect($row['completed_at'] !== null, 'completed_at missing');

        $dashboard = StudentLearning::dashboard($studentId);
        p7Expect((int) $dashboard['stats']['completed_courses'] === 1, 'completed courses');

        StudentLearning::setCompleted($studentId, $freeLessonC, false);

        $row = DB::fetch(
            'SELECT status, completed_at FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
            [$studentId, $freeId]
        );
        p7Expect((string) $row['status'] === StudentLearning::ENROLLMENT_ACTIVE, 'status back ' . $row['status']);
        p7Expect($row['completed_at'] === null, 'completed_at not cleared');

        return '100% then active';
    });

    p7Check('the resume lesson prefers the last opened lesson', function () use ($studentId, $freeLessonB, $freeId) {
        StudentLearning::recordView($studentId, $freeLessonB);

        $progress = StudentLearning::courseProgress($studentId, $freeId);
        p7Expect((int) $progress['resume_lesson_id'] === $freeLessonB, 'resume ' . $progress['resume_lesson_id']);
        p7Expect((int) $progress['last_lesson_id'] === $freeLessonB, 'last ' . $progress['last_lesson_id']);

        return 'last lesson ' . $freeLessonB;
    });

    p7Check('one student never sees another student progress', function () use ($otherId, $studentId, $freeId) {
        p7Expect(StudentLearning::enrollment($otherId, $freeId) === null, 'other sees enrollment');
        p7Expect(StudentLearning::courses($otherId) === [], 'other sees courses');
        p7Expect(StudentLearning::completedLessonIds($otherId, $freeId) === [], 'other sees completions');

        $mine = StudentLearning::courses($studentId);
        p7Expect(count($mine) === 1, 'owner lost the course');

        return 'isolated';
    });

    p7Check('both translation files define the student strings used here', function () {
        foreach (['ar', 'en'] as $code) {
            Lang::load($code);
            Locale::set($code);

            foreach (['student.course.completed_of', 'student.player.mark_complete', 'student.errors.enrollment_required'] as $key) {
                p7Expect((string) __($key) !== $key, $code . ' missing ' . $key);
            }
        }

        Locale::set('ar');
        Lang::load('ar');

        return 'ar + en';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    // ---------------------------------------------------------------- cleanup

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
        DB::execute('DELETE FROM nv_users WHERE id IN (?, ?, ?)', [$adminId, $studentId, $otherId]);
        DB::execute(
            'DELETE FROM nv_activity_log WHERE actor_user_id IN (?, ?, ?)',
            [$adminId, $studentId, $otherId]
        );
    } catch (Throwable $exception) {
        fwrite(STDERR, 'user cleanup: ' . $exception->getMessage() . "\n");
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
