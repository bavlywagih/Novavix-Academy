<?php

declare(strict_types=1);

/**
 * Phase 24 — disposable browser fixture for the new pages.
 *
 *   php tests/phase24-ui-fixture.php create
 *   php tests/phase24-ui-fixture.php cleanup
 *
 * Only the isolated *_test database is touched.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;

$action    = $argv[1] ?? 'create';
$stateFile = __DIR__ . '/storage/phase24-ui-fixture.json';

function p24fxState(string $file): array
{
    return is_file($file) ? (array) (json_decode((string) file_get_contents($file), true) ?: []) : [];
}

if ($action === 'cleanup') {
    $state = p24fxState($stateFile);
    $courseId = (int) ($state['course_id'] ?? 0);

    if ($courseId > 0) {
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($state['user_ids'] ?? [])))));
    if ($ids !== []) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $in . ')', $ids);
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $in . ')', $ids);
    }

    @unlink($stateFile);
    echo "clean users=" . count($ids) . " course={$courseId}\n";
    exit(0);
}

if ($action !== 'create') {
    exit("usage: create|cleanup\n");
}

$password = 'Phase24UiPass12345!';
$suffix   = bin2hex(random_bytes(4));
$roleId   = static fn (string $name): int => (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
$hash     = password_hash($password, PASSWORD_DEFAULT);
$users    = [];
$emails   = [];

$makeUser = static function (string $role, string $first, string $last, string $label) use ($roleId, $hash, $suffix, &$users, &$emails): int {
    $email = 'p24.ui.' . $suffix . '.' . $label . '@example.test';
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status, last_login_at)
         VALUES (?, ?, ?, ?, ?, "active", NOW())',
        [$roleId($role), $first, $last, $email, $hash]
    );
    $id = (int) DB::lastInsertId();
    $users[] = $id;
    $emails[$label] = $email;

    return $id;
};

$adminId      = $makeUser('admin', 'مشرف', 'المرحلة', 'admin');
$instructorId = $makeUser('instructor', 'مدرب', 'المرحلة', 'instructor');
$studentId    = $makeUser('student', 'طالب', 'المرحلة', 'student');

DB::execute(
    'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                             status, instructor_id, created_by, updated_by)
     VALUES (?, ?, "ملخص", "وصف", "beginner", "ساعة", "0.00", 1, "published", ?, ?, ?)',
    ['كورس المرحلة 24 ' . $suffix, 'p24ui-' . $suffix, $instructorId, $adminId, $adminId]
);
$courseId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
     VALUES (?, ?, "active", "self", NOW())',
    [$studentId, $courseId]
);

DB::execute(
    'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
     VALUES (?, ?, 10, ?, ?)',
    [$courseId, 'قسم المتصفح', $instructorId, $instructorId]
);
$sectionId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_lessons
        (course_id, section_id, title_ar, description_ar, content, content_type,
         sort_order, is_free, is_visible, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, "text", 10, 0, 1, ?, ?)',
    [$courseId, $sectionId, 'درس المتصفح ' . $suffix, 'وصف', 'محتوى الدرس', $instructorId, $instructorId]
);
$lessonId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
     VALUES (?, ?, ?, 40, NOW())',
    [$studentId, $courseId, $lessonId]
);

$token = 'p24ui' . $suffix;
DB::execute(
    'INSERT INTO nv_course_questions (course_id, user_id, body, status)
     VALUES (?, ?, ?, "open")',
    [$courseId, $studentId, 'سؤال المتصفح ' . $token]
);
$questionId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_answers (question_id, user_id, body)
     VALUES (?, ?, ?)',
    [$questionId, $instructorId, 'إجابة المتصفح ' . $token]
);

DB::execute(
    'INSERT INTO nv_assignments
        (course_id, title_ar, instructions_ar, allowed_types, max_file_mb, allow_resubmission,
         max_score, due_at, is_published, created_by)
     VALUES (?, ?, ?, ?, ?, ?, 100, DATE_ADD(NOW(), INTERVAL 3 DAY), 1, ?)',
    [$courseId, 'واجب المتصفح ' . $suffix, 'سلّم ملف PDF فقط.', 'pdf,jpg', 2, 0, $instructorId]
);
$assignmentId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_notifications (user_id, type, title_ar, body_ar, url, dedupe_key)
     VALUES (?, "assignment", ?, ?, "student/assignments#assignment-' . $assignmentId . '", ?)',
    [$studentId, 'إشعار المتصفح ' . $suffix, 'يوجد واجب جديد', 'p24ui.notify.' . $suffix]
);

file_put_contents($stateFile, json_encode([
    'suffix'        => $suffix,
    'token'         => $token,
    'password'      => $password,
    'emails'        => $emails,
    'user_ids'      => $users,
    'course_id'     => $courseId,
    'course_slug'   => 'p24ui-' . $suffix,
    'lesson_id'     => $lessonId,
    'instructor_id' => $instructorId,
    'student_id'    => $studentId,
    'assignment_id' => $assignmentId,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "created suffix={$suffix} course={$courseId} assignment={$assignmentId}\n";
