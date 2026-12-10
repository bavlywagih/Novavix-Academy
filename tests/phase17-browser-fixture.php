<?php

declare(strict_types=1);

/**
 * Creates / removes a disposable, browser-testable Phase 17 fixture on the
 * test database. Never touches the runtime database.
 *
 *   php tests/phase17-browser-fixture.php create
 *   php tests/phase17-browser-fixture.php cleanup
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\Assignments;

$action = $argv[1] ?? '';
$stateFile = __DIR__ . '/storage/phase17-browser-fixture.json';

function p17bfUser(string $role, string $email, string $label, string $hash): int
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Browser', $label, $email, $hash, 'active']
    );

    return DB::lastInsertId();
}

function p17bfCourse(string $slug, string $title, int $instructorId, int $actorId): int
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

if ($action === 'cleanup') {
    $ids = [];
    if (is_file($stateFile)) {
        $state = json_decode((string) file_get_contents($stateFile), true);
        $ids = array_map('intval', (array) ($state['course_ids'] ?? []));
        @unlink($stateFile);
    }

    if ($ids !== []) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $ph . ')', $ids);
    }

    foreach (DB::fetchAll("SELECT id FROM nv_users WHERE email LIKE 'phase17.browser.%'") as $user) {
        DB::execute('DELETE FROM nv_users WHERE id = ?', [(int) $user['id']]);
    }

    echo "cleaned\n";
    exit(0);
}

if ($action !== 'create') {
    fwrite(STDERR, "usage: php tests/phase17-browser-fixture.php create|cleanup\n");
    exit(1);
}

$suffix = bin2hex(random_bytes(5));
$prefix = 'phase17.browser.' . $suffix;
$password = 'Phase17Browser12345';
$hash = password_hash($password, PASSWORD_DEFAULT);
$base = rtrim((string) \App\Core\Config::get('app.url'), '');

$adminId = p17bfUser('admin', $prefix . '.admin@novavix.test', 'Admin', $hash);
$instructorId = p17bfUser('instructor', $prefix . '.instructor@novavix.test', 'Hala', $hash);
$studentId = p17bfUser('student', $prefix . '.student@novavix.test', 'Mariam', $hash);

$courseId = p17bfCourse('p17browser-' . $suffix, 'Browser Course', $instructorId, $adminId);

DB::execute(
    'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order, created_by, updated_by)
     VALUES (?, ?, ?, 10, ?, ?)',
    [$courseId, 'الوحدة الأولى', 'Section one', $adminId, $adminId]
);
$sectionId = DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_lessons
        (course_id, section_id, title_ar, title_en, content, content_type,
         sort_order, is_free, is_visible, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, 10, 0, 1, ?, ?)',
    [$courseId, $sectionId, 'الدرس الأول', 'Lesson one', 'Lesson body', 'text', $adminId, $adminId]
);
$lessonOne = DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_lessons
        (course_id, section_id, title_ar, title_en, content, content_type,
         sort_order, is_free, is_visible, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, 20, 0, 1, ?, ?)',
    [$courseId, $sectionId, 'الدرس الثاني', 'Lesson two', 'Lesson body 2', 'text', $adminId, $adminId]
);
$lessonTwo = DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
     VALUES (?, ?, "active", "self", NOW())',
    [$studentId, $courseId]
);

DB::execute(
    'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, completed_at)
     VALUES (?, ?, ?, NOW())',
    [$studentId, $courseId, $lessonOne]
);

$row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$adminId]);
$_SESSION['auth_user_id'] = $adminId;
$_SESSION['auth_session_version'] = (int) ($row['session_version'] ?? 0);
$_SESSION['auth_started_at'] = time();
$_SESSION['auth_last_seen'] = time();

$graded = Assignments::create($adminId, [
    'course_id'       => (string) $courseId,
    'title_ar'        => 'الواجب المصحح',
    'title_en'        => 'Graded assignment',
    'instructions_ar' => 'سلّم ملفًا.',
    'instructions_en' => 'Submit a file.',
    'max_score'       => '100',
    'due_at'          => date('d/m/Y H:i', strtotime('+2 days')),
    'is_published'    => '1',
]);
if (($graded['ok'] ?? false) !== true) {
    fwrite(STDERR, 'graded assignment failed: ' . json_encode($graded, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}
$gradedAssignmentId = (int) $graded['id'];

DB::execute(
    'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
     VALUES (?, ?, 1, "submitted", NOW())',
    [$gradedAssignmentId, $studentId]
);
$submissionId = DB::lastInsertId();
$grade = Assignments::grade($adminId, $submissionId, '88', 'Strong work');
if (($grade['ok'] ?? false) !== true) {
    fwrite(STDERR, 'grading failed: ' . json_encode($grade, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}

$upcoming = Assignments::create($adminId, [
    'course_id'       => (string) $courseId,
    'title_ar'        => 'الواجب القادم',
    'title_en'        => 'Upcoming assignment',
    'instructions_ar' => 'سلّم لاحقًا.',
    'instructions_en' => 'Submit later.',
    'max_score'       => '50',
    'due_at'          => date('d/m/Y H:i', strtotime('+5 days')),
    'is_published'    => '1',
]);
if (($upcoming['ok'] ?? false) !== true) {
    fwrite(STDERR, 'upcoming assignment failed: ' . json_encode($upcoming, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
}
$upcomingAssignmentId = (int) $upcoming['id'];

// A second student with no progress so "behind" has a real row.
$slowId = p17bfUser('student', $prefix . '.slow@novavix.test', 'Omar', $hash);
DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
     VALUES (?, ?, "active", "self", NOW())',
    [$slowId, $courseId]
);

DB::execute(
    'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, submitted_at)
     VALUES (?, ?, 1, "submitted", NOW())',
    [$gradedAssignmentId, $slowId]
);

$state = [
    'course_ids'  => [$courseId],
    'slug'        => 'p17browser-' . $suffix,
    'course_id'   => $courseId,
    'lesson_id'   => $lessonTwo,
    'second_lesson_id' => $lessonOne,
    'assignment_ids' => [$gradedAssignmentId, $upcomingAssignmentId],
    'student_id'  => $studentId,
    'slow_id'     => $slowId,
    'instructor_id' => $instructorId,
    'admin_id'    => $adminId,
    'password'    => $password,
    'emails'      => [
        'student'    => $prefix . '.student@novavix.test',
        'slow'       => $prefix . '.slow@novavix.test',
        'instructor' => $prefix . '.instructor@novavix.test',
        'admin'      => $prefix . '.admin@novavix.test',
    ],
    'base' => $base,
];

if (!is_dir(dirname($stateFile))) {
    mkdir(dirname($stateFile), 0775, true);
}
file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
