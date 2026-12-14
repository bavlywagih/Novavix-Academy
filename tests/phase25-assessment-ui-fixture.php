<?php

declare(strict_types=1);

/**
 * Disposable Phase 25.8 browser fixture (test database only).
 *   php tests/phase25-assessment-ui-fixture.php create
 *   php tests/phase25-assessment-ui-fixture.php cleanup
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;

$action = $argv[1] ?? '';
$stateFile = __DIR__ . '/storage/phase25-assessment-ui-fixture.json';
$password = 'Phase25Ui12345!';
$suffix = bin2hex(random_bytes(4));

function p25ufRole(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    if ($id <= 0) {
        throw new RuntimeException('missing role ' . $name);
    }
    return $id;
}

if ($action === 'cleanup') {
    $state = is_file($stateFile) ? (array) (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
    @unlink($stateFile);
    try {
        $userIds = array_map('intval', (array) ($state['user_ids'] ?? []));
        $courseIds = array_map('intval', (array) ($state['course_ids'] ?? []));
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
        echo "cleaned\n";
    } catch (Throwable $exception) {
        fwrite(STDERR, 'cleanup failed: ' . $exception->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

if ($action !== 'create') {
    fwrite(STDERR, "usage: create|cleanup\n");
    exit(1);
}

$emails = [
    'admin' => 'phase25ui.admin.' . $suffix . '@example.test',
    'student' => 'phase25ui.student.' . $suffix . '@example.test',
];
$userIds = [];

try {
    foreach (['admin' => 'admin', 'student' => 'student'] as $label => $role) {
        DB::execute(
            'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
             VALUES (?, ?, ?, ?, ?, "active")',
            [p25ufRole($role), 'Phase25', $label, $emails[$label], password_hash($password, PASSWORD_DEFAULT)]
        );
        $userIds[] = (int) DB::lastInsertId();
    }
    $adminId = $userIds[0];
    $studentId = $userIds[1];

    $title = 'كورس واجهة التقييم ' . $suffix;
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "1 hour", "0.00", 1, "published", ?, ?, ?)',
        [$title, 'p25-ui-' . $suffix, 'ملخص', 'وصف', $adminId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
         VALUES (?, ?, 10, ?, ?)',
        [$courseId, 'قسم ' . $suffix, $adminId, $adminId]
    );
    $sectionId = (int) DB::lastInsertId();

    $lessonIds = [];
    foreach (['درس 1', 'درس 2'] as $i => $label) {
        DB::execute(
            'INSERT INTO nv_course_lessons
                (course_id, section_id, title_ar, description_ar, content, content_type,
                 sort_order, is_free, is_visible, created_by, updated_by)
             VALUES (?, ?, ?, ?, ?, "text", ?, 1, 1, ?, ?)',
            [$courseId, $sectionId, $label . ' ' . $suffix, 'وصف', 'محتوى', ($i + 1) * 10, $adminId, $adminId]
        );
        $lessonIds[] = (int) DB::lastInsertId();
    }

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$studentId, $courseId]
    );
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, 600, NOW())',
        [$studentId, $courseId, $lessonIds[0]]
    );
    DB::execute(
        'INSERT INTO nv_assignments
            (course_id, title_ar, instructions_ar, max_score, due_at, is_published, created_by,
             allowed_types, max_file_mb, allow_resubmission, allow_text, allow_files, allow_links, is_optional)
         VALUES (?, ?, ?, 100, NULL, 1, ?, "pdf", 1, 1, 1, 1, 0, 0)',
        [$courseId, 'واجب ' . $suffix, 'تعليمات', $adminId]
    );

    file_put_contents($stateFile, json_encode([
        'emails' => $emails,
        'password' => $password,
        'user_ids' => $userIds,
        'course_ids' => [$courseId],
        'student_id' => $studentId,
        'course_title' => $title,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    echo "created course {$courseId}\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'create failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
