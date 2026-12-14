<?php

declare(strict_types=1);

/**
 * Phase 22 — disposable fixture for course student management tests.
 *
 *   php tests/phase22-students-fixture.php create
 *   php tests/phase22-students-fixture.php bulk [count]
 *   php tests/phase22-students-fixture.php cleanup
 *
 * Only the isolated *_test database is touched. Every row created here uses
 * the p22.students.* / p22.bulk.* e-mail prefixes and is removed by cleanup.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;

$action    = $argv[1] ?? 'create';
$stateFile = __DIR__ . '/storage/phase22-students-fixture.json';

function p22sState(string $file): array
{
    return is_file($file) ? (array) (json_decode((string) file_get_contents($file), true) ?: []) : [];
}

function p22sDeleteUsers(array $ids): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if ($ids === []) {
        return 0;
    }

    $in = implode(',', array_fill(0, count($ids), '?'));
    DB::execute('DELETE FROM nv_lesson_watch WHERE user_id IN (' . $in . ')', $ids);
    DB::execute('DELETE FROM nv_lesson_progress WHERE user_id IN (' . $in . ')', $ids);
    DB::execute('DELETE FROM nv_course_enrollments WHERE user_id IN (' . $in . ')', $ids);
    DB::execute('DELETE FROM nv_users WHERE id IN (' . $in . ')', $ids);

    return count($ids);
}

if ($action === 'cleanup') {
    $state = p22sState($stateFile);
    $courses = array_merge((array) ($state['course_ids'] ?? []), (array) ($state['other_course_ids'] ?? []));

    foreach (array_map('intval', $courses) as $courseId) {
        DB::execute('DELETE FROM nv_course_reviews WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_course_answers WHERE question_id IN (SELECT id FROM nv_course_questions WHERE course_id = ?)', [$courseId]);
        DB::execute('DELETE FROM nv_course_questions WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_lesson_watch WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_lesson_progress WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_course_lessons WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_course_sections WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    $ids = array_map('intval', (array) ($state['user_ids'] ?? []));
    $suffix = (string) ($state['suffix'] ?? '');
    if ($suffix !== '') {
        $bulk = DB::fetchAll('SELECT id FROM nv_users WHERE email LIKE ?', ['p22.bulk.' . $suffix . '.%']);
        foreach ($bulk as $row) {
            $ids[] = (int) $row['id'];
        }
    }
    $removed = p22sDeleteUsers($ids);

    @unlink($stateFile);
    echo "clean users={$removed} courses=" . count($courses) . "\n";
    exit(0);
}

if ($action === 'bulk') {
    $state = p22sState($stateFile);
    if ($state === []) {
        fwrite(STDERR, "Run create first.\n");
        exit(1);
    }

    $count = max(1, min(5000, (int) ($argv[2] ?? 1000)));
    $courseId = (int) $state['course_ids'][0];
    $lessonIds = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll('SELECT id FROM nv_course_lessons WHERE course_id = ? ORDER BY sort_order LIMIT 4', [$courseId])
    );
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['student']);
    $hash = password_hash((string) $state['password'], PASSWORD_DEFAULT);
    $suffix = (string) $state['suffix'];
    $now = time();
    $ids = [];

    DB::transaction(static function () use ($count, $courseId, $lessonIds, $roleId, $hash, $suffix, $now, &$ids): void {
        for ($i = 1; $i <= $count; $i++) {
            DB::execute(
                'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status, last_login_at)
                 VALUES (?, ?, ?, ?, ?, "active", NOW())',
                [$roleId, 'طالب', 'أداء ' . $i, 'p22.bulk.' . $suffix . '.' . $i . '@example.test', $hash]
            );
            $userId = (int) DB::lastInsertId();
            $ids[] = $userId;

            $daysAgo = $i % 90;
            $done = $i % 7 === 0;
            DB::execute(
                'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_lesson_id, last_activity_at, completed_at, created_at)
                 VALUES (?, ?, ?, "self", ?, ?, ?, NOW() - INTERVAL 120 DAY)',
                [
                    $userId,
                    $courseId,
                    $done ? 'completed' : 'active',
                    $lessonIds[0],
                    date('Y-m-d H:i:s', $now - $daysAgo * 86400),
                    $done ? date('Y-m-d H:i:s', $now - $daysAgo * 86400) : null,
                ]
            );

            $doneLessons = $done ? count($lessonIds) : $i % max(1, count($lessonIds));
            foreach ($lessonIds as $index => $lessonId) {
                if ($index >= $doneLessons) {
                    continue;
                }
                $at = date('Y-m-d H:i:s', $now - $daysAgo * 86400);
                DB::execute(
                    'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at, created_at, updated_at)
                     VALUES (?, ?, ?, 600, ?, ?, ?)',
                    [$userId, $courseId, $lessonId, $at, $at, $at]
                );
                DB::execute(
                    'INSERT INTO nv_lesson_watch (user_id, course_id, lesson_id, watched_seconds, duration_seconds, last_position, last_heartbeat_at, updated_at)
                     VALUES (?, ?, ?, 300, 600, 300, ?, ?)',
                    [$userId, $courseId, $lessonId, $at, $at]
                );
            }
        }
    });

    $state['bulk_ids'] = array_merge((array) ($state['bulk_ids'] ?? []), $ids);
    file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "bulk created " . count($ids) . "\n";
    exit(0);
}

if ($action !== 'create') {
    exit("usage: create|bulk [count]|cleanup\n");
}

$password = 'Phase22Students12345!';
$suffix = bin2hex(random_bytes(4));
$roleId = static fn (string $name): int => (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
$users = [];
$emails = [];

$makeUser = static function (string $role, string $first, string $last, string $label) use ($roleId, $password, $suffix, &$users, &$emails): int {
    $email = 'p22.students.' . $suffix . '.' . $label . '@example.test';
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status, last_login_at)
         VALUES (?, ?, ?, ?, ?, "active", NOW())',
        [$roleId($role), $first, $last, $email, password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $users[] = $id;
    $emails[$label] = $email;

    return $id;
};

$instructorId = $makeUser('instructor', 'مدرب', 'الاختبار', 'instructor');
$otherInstructorId = $makeUser('instructor', 'مدرب', 'آخر', 'other-instructor');
$adminId = $makeUser('admin', 'مشرف', 'الاختبار', 'admin');
$superId = $makeUser('super_admin', 'سوبر', 'الاختبار', 'super');

$makeCourse = static function (string $slug, int $instructorId) use ($adminId): int {
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, "ملخص", "وصف", "beginner", "ساعتان", "0.00", 1, "published", ?, ?, ?)',
        ['كورس إدارة الطلاب ' . $slug, $slug, $instructorId, $adminId, $adminId]
    );

    return (int) DB::lastInsertId();
};

$courseId = $makeCourse('p22s-' . $suffix, $instructorId);
$otherCourseId = $makeCourse('p22s-other-' . $suffix, $otherInstructorId);

$makeLessons = static function (int $courseId, int $count): array {
    DB::execute('INSERT INTO nv_course_sections (course_id, title_ar, sort_order) VALUES (?, "قسم", 0)', [$courseId]);
    $sectionId = (int) DB::lastInsertId();
    $ids = [];

    for ($i = 1; $i <= $count; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, content_type, duration_seconds, is_visible, is_free, sort_order)
             VALUES (?, ?, ?, "text", 600, 1, 1, ?)',
            [$courseId, $sectionId, 'درس ' . $i, $i]
        );
        $ids[] = (int) DB::lastInsertId();
    }

    return $ids;
};

$lessonIds = $makeLessons($courseId, 4);
$otherLessons = $makeLessons($otherCourseId, 2);

$makeStudent = static function (string $first, string $last, string $email) use ($roleId, $password, &$users): int {
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status, last_login_at)
         VALUES (?, ?, ?, ?, ?, "active", NOW())',
        [$roleId('student'), $first, $last, $email, password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $users[] = $id;

    return $id;
};

$enroll = static function (int $studentId, int $courseId, ?string $completedAt = null): void {
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_lesson_id, last_activity_at, completed_at, created_at)
         VALUES (?, ?, ?, "purchase", NULL, NULL, ?, NOW() - INTERVAL 90 DAY)',
        [$studentId, $courseId, $completedAt !== null ? 'completed' : 'active', $completedAt]
    );
};

$progress = static function (int $studentId, int $courseId, int $lessonId, ?string $completedAt, ?int $position, string $updatedAt): void {
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$studentId, $courseId, $lessonId, $position, $completedAt, $updatedAt, $updatedAt]
    );
};

$watch = static function (int $studentId, int $courseId, int $lessonId, int $seconds, int $position, string $updatedAt): void {
    DB::execute(
        'INSERT INTO nv_lesson_watch (user_id, course_id, lesson_id, watched_seconds, duration_seconds, last_position, last_heartbeat_at, updated_at)
         VALUES (?, ?, ?, ?, 600, ?, ?, ?)',
        [$studentId, $courseId, $lessonId, $seconds, $position, $updatedAt, $updatedAt]
    );
};

$students = [];
$today = date('Y-m-d');

// Active: one lesson completed, a second one watched inside the default window.
$activeId = $makeStudent('طالب', 'نشط', 'p22.students.' . $suffix . '.active@example.test');
$students['active'] = $activeId;
$enroll($activeId, $courseId);
$progress($activeId, $courseId, $lessonIds[0], date('Y-m-d 10:00:00', strtotime('-10 days')), 600, date('Y-m-d 09:00:00', strtotime('-10 days')));
$progress($activeId, $courseId, $lessonIds[1], null, 250, date('Y-m-d 09:00:00'));
DB::execute('UPDATE nv_course_enrollments SET last_activity_at = ?, last_lesson_id = ? WHERE user_id = ? AND course_id = ?', [date('Y-m-d 09:00:00'), $lessonIds[1], $activeId, $courseId]);
$watch($activeId, $courseId, $lessonIds[1], 250, 250, date('Y-m-d 09:00:00'));

// Completed: every lesson done.
$doneId = $makeStudent('طالب', 'مكتمل', 'p22.students.' . $suffix . '.done@example.test');
$students['done'] = $doneId;
$enroll($doneId, $courseId, date('Y-m-d 12:00:00', strtotime('-8 days')));
foreach ($lessonIds as $index => $lessonId) {
    $at = date('Y-m-d 11:00:00', strtotime('-' . (9 - $index) . ' days'));
    $progress($doneId, $courseId, $lessonId, $at, 600, $at);
}
DB::execute('UPDATE nv_course_enrollments SET last_activity_at = ?, last_lesson_id = ? WHERE user_id = ? AND course_id = ?', [date('Y-m-d 12:00:00', strtotime('-8 days')), $lessonIds[3], $doneId, $courseId]);

// Inactive: last learning activity older than the low-activity window (default 60 days).
$inactiveId = $makeStudent('طالب', 'غير نشط', 'p22.students.' . $suffix . '.inactive@example.test');
$students['inactive'] = $inactiveId;
$enroll($inactiveId, $courseId);
$old = date('Y-m-d 09:00:00', strtotime('-120 days'));
$progress($inactiveId, $courseId, $lessonIds[0], null, 100, $old);
DB::execute('UPDATE nv_course_enrollments SET last_activity_at = ?, last_lesson_id = ? WHERE user_id = ? AND course_id = ?', [$old, $lessonIds[0], $inactiveId, $courseId]);

// Low activity: inside the low window but outside the active window (default 30..60 days).
$lowId = $makeStudent('طالب', 'نشاط منخفض', 'p22.students.' . $suffix . '.low@example.test');
$students['low'] = $lowId;
$enroll($lowId, $courseId);
$between = date('Y-m-d 09:00:00', strtotime('-42 days'));
$progress($lowId, $courseId, $lessonIds[0], null, 50, $between);
DB::execute('UPDATE nv_course_enrollments SET last_activity_at = ?, last_lesson_id = ? WHERE user_id = ? AND course_id = ?', [$between, $lessonIds[0], $lowId, $courseId]);

// Nearly finished: 3 of 4 lessons done (75%), still active and not completed.
$nearlyId = $makeStudent('طالب', 'قريب', 'p22.students.' . $suffix . '.nearly@example.test');
$students['nearly'] = $nearlyId;
$enroll($nearlyId, $courseId);
foreach ([0, 1, 2] as $index) {
    $at = date('Y-m-d 10:00:00', strtotime('-' . (6 - $index) . ' days'));
    $progress($nearlyId, $courseId, $lessonIds[$index], $at, 600, $at);
}
DB::execute('UPDATE nv_course_enrollments SET last_activity_at = ?, last_lesson_id = ? WHERE user_id = ? AND course_id = ?', [date('Y-m-d 10:00:00', strtotime('-4 days')), $lessonIds[2], $nearlyId, $courseId]);

// Not started: enrolled, no progress or watch evidence.
$freshId = $makeStudent('طالب', 'لم يبدأ', 'p22.students.' . $suffix . '.fresh@example.test');
$students['fresh'] = $freshId;
$enroll($freshId, $courseId);

// Student enrolled in another course only.
$otherStudentId = $makeStudent('طالب', 'كورس آخر', 'p22.students.' . $suffix . '.other@example.test');
$students['other'] = $otherStudentId;
$enroll($otherStudentId, $otherCourseId);
$progress($otherStudentId, $otherCourseId, $otherLessons[0], null, 50, $today . ' 09:00:00');

DB::execute(
    'INSERT INTO nv_course_questions (course_id, lesson_id, user_id, body, status, created_at, answered_at)
     VALUES (?, ?, ?, "كيف أحل هذه المشكلة؟", "answered", ?, ?)',
    [$courseId, $lessonIds[0], $activeId, date('Y-m-d 10:00:00', strtotime('-9 days')), date('Y-m-d 10:00:00', strtotime('-8 days'))]
);
$questionId = (int) DB::lastInsertId();
DB::execute(
    'INSERT INTO nv_course_answers (question_id, user_id, body, created_at) VALUES (?, ?, "إجابة مساعدة", ?)',
    [$questionId, $activeId, date('Y-m-d 10:00:00', strtotime('-8 days'))]
);
DB::execute(
    'INSERT INTO nv_course_reviews (course_id, user_id, rating, body, status, created_at)
     VALUES (?, ?, 5, "كورس ممتاز", "published", ?)',
    [$courseId, $activeId, date('Y-m-d 10:00:00', strtotime('-6 days'))]
);

file_put_contents($stateFile, json_encode([
    'suffix' => $suffix,
    'course_ids' => [$courseId],
    'other_course_ids' => [$otherCourseId],
    'user_ids' => $users,
    'instructor_id' => $instructorId,
    'other_instructor_id' => $otherInstructorId,
    'admin_id' => $adminId,
    'super_id' => $superId,
    'student_ids' => $students,
    'emails' => $emails,
    'password' => $password,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "fixture course={$courseId} other={$otherCourseId}\n";
