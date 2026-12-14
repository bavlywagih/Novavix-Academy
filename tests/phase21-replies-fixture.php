<?php

declare(strict_types=1);

/**
 * Disposable Phase 21 fixture for the review-reply browser suite.
 *
 *   php tests/phase21-replies-fixture.php create
 *   php tests/phase21-replies-fixture.php cleanup
 *
 * Test database only. Nothing here touches the runtime database, uploads or
 * configuration: it writes users, one published course, a completed enrollment
 * and a single published review, all under the p21r-/phase21.replies.* prefix.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;

$action    = $argv[1] ?? 'create';
$stateFile = __DIR__ . '/storage/phase21-replies-fixture.json';
$password  = 'Phase21Reply12345!';

function p21rfOut(array $payload): void
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function p21rfState(): array
{
    return is_file($GLOBALS['stateFile'])
        ? (array) (json_decode((string) file_get_contents($GLOBALS['stateFile']), true) ?: [])
        : [];
}

function p21rfRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    if ($id <= 0) {
        throw new RuntimeException('missing role ' . $name);
    }

    return $id;
}

function p21rfUser(string $role, string $first, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p21rfRoleId($role), $first, 'ردود', $email, password_hash($GLOBALS['password'], PASSWORD_DEFAULT)]
    );

    $id = (int) DB::lastInsertId();

    if ($role === 'admin') {
        // Copy the seeded admin permissions so the real gate is exercised.
        $template = (int) DB::scalar(
            'SELECT r.id FROM nv_roles r INNER JOIN nv_users u ON u.role_id = r.id
             WHERE r.name = "admin" AND u.id <> ? LIMIT 1',
            [$id]
        );
        $own = (int) DB::scalar('SELECT role_id FROM nv_users WHERE id = ?', [$id]);

        if ($template > 0 && $own > 0) {
            DB::execute(
                'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id)
                 SELECT ?, permission_id FROM nv_role_permissions WHERE role_id = ?',
                [$own, $template]
            );
        }
    }

    return $id;
}

function p21rfPurge(array $state): void
{
    $users   = array_values(array_filter((array) ($state['users'] ?? [])));
    $courses = array_values(array_filter((array) ($state['courses'] ?? [])));

    if ($courses !== []) {
        $bind = implode(',', array_fill(0, count($courses), '?'));
        DB::execute('DELETE FROM nv_course_reviews WHERE course_id IN (' . $bind . ')', $courses);
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $bind . ')', $courses);
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $bind . ')', $courses);
    }

    foreach ($users as $userId) {
        DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$userId]);
        DB::execute('DELETE FROM nv_rate_limits WHERE identifier = ?', ['u' . $userId]);
        DB::execute('DELETE FROM nv_users WHERE id = ?', [$userId]);
    }

    @unlink($GLOBALS['stateFile']);
}

if ($action === 'cleanup') {
    p21rfPurge(p21rfState());

    // Sweep anything a crashed run may have left behind.
    DB::execute("DELETE FROM nv_courses WHERE slug LIKE 'p21rf-%'");
    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase21.replies.%'");
    p21rfOut(['cleaned' => true]);
    exit(0);
}

if ($action !== 'create') {
    p21rfOut(['error' => 'unknown action ' . $action]);
    exit(1);
}

p21rfPurge(p21rfState());

$suffix = p21rfState()['suffix'] ?? bin2hex(random_bytes(4));
$slug   = 'p21rf-' . $suffix;

$ownerId   = p21rfUser('instructor', 'مدرب', 'phase21.replies.' . $suffix . '.owner@novavix.test');
$otherId   = p21rfUser('instructor', 'آخر', 'phase21.replies.' . $suffix . '.other@novavix.test');
$adminId   = p21rfUser('admin', 'مدير', 'phase21.replies.' . $suffix . '.admin@novavix.test');
$studentId = p21rfUser('student', 'طالب', 'phase21.replies.' . $suffix . '.student@novavix.test');

DB::execute(
    'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, price, status, instructor_id, created_by, updated_by)
     VALUES (?, ?, ?, ?, 0, "published", ?, ?, ?)',
    ['كورس اختبار الردود', $slug, 'صفحة اختبار للردود', 'وصف قصير.', $ownerId, $adminId, $adminId]
);
$courseId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, completed_at, last_activity_at)
     VALUES (?, ?, "completed", NOW(), NOW())',
    [$studentId, $courseId]
);

DB::execute(
    'INSERT INTO nv_course_reviews (course_id, user_id, rating, body, status)
     VALUES (?, ?, 5, ?, "published")',
    [$courseId, $studentId, 'الشرح ممتاز لكن الأمثلة قليلة، أتمنى تمارين إضافية.']
);
$reviewId = (int) DB::lastInsertId();

file_put_contents($stateFile, json_encode([
    'suffix'     => $suffix,
    'users'      => [$ownerId, $otherId, $adminId, $studentId],
    'courses'    => [$courseId],
    'review_ids' => [$reviewId],
]));

p21rfOut([
    'slug'      => $slug,
    'course_id' => $courseId,
    'review_id' => $reviewId,
    'password'  => $password,
    'emails'    => [
        'owner'   => 'phase21.replies.' . $suffix . '.owner@novavix.test',
        'other'   => 'phase21.replies.' . $suffix . '.other@novavix.test',
        'admin'   => 'phase21.replies.' . $suffix . '.admin@novavix.test',
        'student' => 'phase21.replies.' . $suffix . '.student@novavix.test',
    ],
]);
