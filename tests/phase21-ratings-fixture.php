<?php

declare(strict_types=1);

/**
 * Disposable Phase 21 fixture for the instructor-rating moderation browser suite.
 *
 *   php tests/phase21-ratings-fixture.php create
 *   php tests/phase21-ratings-fixture.php cleanup
 *
 * Test database only. It writes one admin, one second admin, one instructor,
 * one student, one published course, a completed enrollment and a single
 * published rating, all under the p21ruf-/phase21.ratings.* prefix.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;

$action    = $argv[1] ?? 'create';
$stateFile = __DIR__ . '/storage/phase21-ratings-fixture.json';
$password  = 'Phase21Rating12345!';

function p21ruOut(array $payload): void
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function p21ruState(): array
{
    return is_file($GLOBALS['stateFile'])
        ? (array) (json_decode((string) file_get_contents($GLOBALS['stateFile']), true) ?: [])
        : [];
}

function p21ruRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    if ($id <= 0) {
        throw new RuntimeException('missing role ' . $name);
    }

    return $id;
}

function p21ruUser(string $role, string $first, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p21ruRoleId($role), $first, 'تقييم', $email, password_hash($GLOBALS['password'], PASSWORD_DEFAULT)]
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

function p21ruPurge(array $state): void
{
    $users   = array_values(array_filter((array) ($state['users'] ?? [])));
    $courses = array_values(array_filter((array) ($state['courses'] ?? [])));
    $ratings = array_values(array_filter((array) ($state['ratings'] ?? [])));

    foreach ($ratings as $ratingId) {
        try {
            DB::execute('DELETE FROM nv_activity_log WHERE target_type = "instructor_rating" AND target_id = ?', [$ratingId]);
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    foreach ($users as $userId) {
        try {
            DB::execute('DELETE FROM nv_instructor_ratings WHERE user_id = ? OR instructor_id = ?', [$userId, $userId]);
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id = ?', [$userId]);
            DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$userId]);
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    if ($courses !== []) {
        $bind = implode(',', array_fill(0, count($courses), '?'));
        try {
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $bind . ')', $courses);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $bind . ')', $courses);
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    foreach ($users as $userId) {
        try {
            DB::execute('DELETE FROM nv_rate_limits WHERE identifier = ?', ['u' . $userId]);
            DB::execute('DELETE FROM nv_users WHERE id = ?', [$userId]);
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    @unlink($GLOBALS['stateFile']);
}

if ($action === 'cleanup') {
    p21ruPurge(p21ruState());

    try {
        DB::execute("DELETE FROM nv_courses WHERE slug LIKE 'p21ruf-%'");
        DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase21.ratings.%'");
    } catch (Throwable $exception) {
        // Best-effort residue sweep.
    }

    p21ruOut(['cleaned' => true]);
    exit(0);
}

if ($action !== 'create') {
    p21ruOut(['error' => 'unknown action ' . $action]);
    exit(1);
}

p21ruPurge(p21ruState());

$suffix = bin2hex(random_bytes(4));
$slug   = 'p21ruf-' . $suffix;

$adminId   = p21ruUser('admin', 'مدير', 'phase21.ratings.' . $suffix . '.admin@novavix.test');
$adminTwoId = p21ruUser('admin', 'مدير2', 'phase21.ratings.' . $suffix . '.admin2@novavix.test');
$instId    = p21ruUser('instructor', 'منى', 'phase21.ratings.' . $suffix . '.inst@novavix.test');
$studentId = p21ruUser('student', 'سارة', 'phase21.ratings.' . $suffix . '.student@novavix.test');
$otherId   = p21ruUser('student', 'غير', 'phase21.ratings.' . $suffix . '.other@novavix.test');

DB::execute(
    'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, price, status, instructor_id, created_by, updated_by)
     VALUES (?, ?, ?, ?, 0, "published", ?, ?, ?)',
    ['كورس اختبار تقييم المدرب', $slug, 'صفحة اختبار', 'وصف قصير.', $instId, $adminId, $adminId]
);
$courseId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, completed_at, last_activity_at)
     VALUES (?, ?, "completed", NOW(), NOW())',
    [$studentId, $courseId]
);

DB::execute(
    'INSERT INTO nv_instructor_ratings (instructor_id, user_id, rating, body, status)
     VALUES (?, ?, 4, ?, "published")',
    [$instId, $studentId, 'الشرح واضح لكن الأمثلة تحتاج تحديثًا.']
);
$ratingId = (int) DB::lastInsertId();

file_put_contents($stateFile, json_encode([
    'suffix'   => $suffix,
    'users'    => [$adminId, $adminTwoId, $instId, $studentId, $otherId],
    'courses'  => [$courseId],
    'ratings'  => [$ratingId],
]));

p21ruOut([
    'slug'       => $slug,
    'course_id'  => $courseId,
    'instructor' => $instId,
    'rating_id'  => $ratingId,
    'password'   => $password,
    'body'       => 'الشرح واضح لكن الأمثلة تحتاج تحديثًا.',
    'emails'     => [
        'admin'   => 'phase21.ratings.' . $suffix . '.admin@novavix.test',
        'admin2'  => 'phase21.ratings.' . $suffix . '.admin2@novavix.test',
        'inst'    => 'phase21.ratings.' . $suffix . '.inst@novavix.test',
        'student' => 'phase21.ratings.' . $suffix . '.student@novavix.test',
        'other'   => 'phase21.ratings.' . $suffix . '.other@novavix.test',
    ],
]);
