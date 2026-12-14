<?php

declare(strict_types=1);

/**
 * Phase 23 — disposable browser fixture for quiz UI tests.
 *
 *   php tests/phase23-quizzes-fixture.php create
 *   php tests/phase23-quizzes-fixture.php cleanup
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
$stateFile = __DIR__ . '/storage/phase23-quizzes-fixture.json';

function p23State(string $file): array
{
    return is_file($file) ? (array) (json_decode((string) file_get_contents($file), true) ?: []) : [];
}

if ($action === 'cleanup') {
    $state = p23State($stateFile);
    $courseId = (int) ($state['course_id'] ?? 0);

    if ($courseId > 0) {
        DB::execute('DELETE FROM nv_quizzes WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_course_lessons WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_course_sections WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($state['user_ids'] ?? [])))));
    if ($ids !== []) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $in . ')', $ids);
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $in . ')', $ids);
    }

    $suffix = (string) ($state['suffix'] ?? '');
    if ($suffix !== '') {
        DB::execute("DELETE FROM nv_users WHERE email LIKE ?", ['p23.ui.' . $suffix . '.%']);
    }

    @unlink($stateFile);
    echo "clean users=" . count($ids) . " course={$courseId}\n";
    exit(0);
}

if ($action !== 'create') {
    exit("usage: create|cleanup\n");
}

$password = 'Phase23QuizUi12345!';
$suffix   = bin2hex(random_bytes(4));
$roleId   = static fn (string $name): int => (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
$hash     = password_hash($password, PASSWORD_DEFAULT);
$users    = [];
$emails   = [];

$makeUser = static function (string $role, string $first, string $last, string $label) use ($roleId, $hash, $suffix, &$users, &$emails): int {
    $email = 'p23.ui.' . $suffix . '.' . $label . '@example.test';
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

$adminId      = $makeUser('admin', 'مشرف', 'الاختبارات', 'admin');
$instructorId = $makeUser('instructor', 'مدرب', 'الاختبارات', 'instructor');
$studentId    = $makeUser('student', 'طالب', 'الاختبارات', 'student');

DB::execute(
    'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                             status, instructor_id, created_by, updated_by)
     VALUES (?, ?, "ملخص", "وصف", "beginner", "ساعة", "0.00", 1, "published", ?, ?, ?)',
    ['كورس اختبارات المتصفح ' . $suffix, 'p23ui-' . $suffix, $instructorId, $adminId, $adminId]
);
$courseId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
     VALUES (?, ?, "active", "self", NOW())',
    [$studentId, $courseId]
);

file_put_contents($stateFile, json_encode([
    'suffix'       => $suffix,
    'password'     => $password,
    'emails'       => $emails,
    'user_ids'     => $users,
    'course_id'    => $courseId,
    'instructor_id'=> $instructorId,
    'student_id'   => $studentId,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "created suffix={$suffix} course={$courseId}\n";
