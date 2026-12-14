<?php

declare(strict_types=1);

/**
 * Disposable Phase 21 SP3 fixture for the purchase-lead browser suite.
 *
 *   php tests/phase21-leads-fixture.php create
 *   php tests/phase21-leads-fixture.php cleanup
 *
 * Test database only. Nothing here touches the runtime database, uploads or
 * configuration: it writes users and one published paid course under the
 * p21lf-/phase21.leadsui.* prefix, and it temporarily deactivates the payment
 * methods so the checkout page really shows the enquiry form. The previous
 * active method ids are stored and restored by the cleanup action.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;

$action    = $argv[1] ?? 'create';
$stateFile = __DIR__ . '/storage/phase21-leads-fixture.json';
$password  = 'Phase21Lead12345!';

function p21lfOut(array $payload): void
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function p21lfState(): array
{
    return is_file($GLOBALS['stateFile'])
        ? (array) (json_decode((string) file_get_contents($GLOBALS['stateFile']), true) ?: [])
        : [];
}

function p21lfRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    if ($id <= 0) {
        throw new RuntimeException('missing role ' . $name);
    }

    return $id;
}

function p21lfUser(string $role, string $first, string $email): int
{
    // The seeded admin role already carries orders.review, so no permission
    // rows are invented here.
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p21lfRoleId($role), $first, 'طلب', $email, password_hash($GLOBALS['password'], PASSWORD_DEFAULT)]
    );

    return (int) DB::lastInsertId();
}

function p21lfRestorePayments(array $state): void
{
    $ids = array_values(array_filter(array_map('intval', (array) ($state['payments'] ?? []))));

    if ($ids !== []) {
        $bind = implode(',', array_fill(0, count($ids), '?'));
        DB::execute('UPDATE nv_payment_methods SET is_active = 1 WHERE id IN (' . $bind . ')', $ids);
    }
}

function p21lfPurge(array $state): void
{
    $users   = array_values(array_filter((array) ($state['users'] ?? [])));
    $courses = array_values(array_filter((array) ($state['courses'] ?? [])));
    $leads   = array_values(array_filter((array) ($state['requests'] ?? [])));

    foreach ($leads as $id) {
        foreach (['staff', 'contacted', 'closed'] as $kind) {
            try {
                DB::execute(
                    'DELETE FROM nv_notifications
                     WHERE type IN ("purchase_request", "purchase_update") AND dedupe_key = ?',
                    ['purchase-request.' . $kind . '.' . $id]
                );
            } catch (Throwable $exception) {
                // Best-effort fixture cleanup.
            }
        }
    }

    if ($courses !== []) {
        $bind = implode(',', array_fill(0, count($courses), '?'));
        DB::execute('DELETE FROM nv_purchase_requests WHERE course_id IN (' . $bind . ')', $courses);
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $bind . ')', $courses);
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $bind . ')', $courses);
    }

    foreach ($users as $userId) {
        DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$userId]);
        DB::execute('DELETE FROM nv_purchase_requests WHERE user_id = ?', [$userId]);
        DB::execute('DELETE FROM nv_rate_limits WHERE identifier = ?', ['u' . $userId]);
        DB::execute('DELETE FROM nv_users WHERE id = ?', [$userId]);
    }

    @unlink($GLOBALS['stateFile']);
}

if ($action === 'cleanup') {
    $state = p21lfState();
    p21lfPurge($state);
    p21lfRestorePayments($state);

    // Sweep anything a crashed run may have left behind.
    DB::execute("DELETE FROM nv_courses WHERE slug LIKE 'p21lf-%'");
    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase21.leadsui.%'");
    p21lfOut(['cleaned' => true]);
    exit(0);
}

if ($action !== 'create') {
    if ($action === 'inspect') {
        $state    = p21lfState();
        $courseId = (int) ($state['course_id'] ?? 0);

        if ($courseId <= 0) {
            p21lfOut(['error' => 'fixture state is missing']);
            exit(1);
        }

        $wanted = (int) ($argv[2] ?? 0);

        $row = $wanted > 0
            ? DB::fetch('SELECT id, user_id, status, phone, note FROM nv_purchase_requests WHERE id = ?', [$wanted])
            : DB::fetch(
                'SELECT id, user_id, status, phone, note FROM nv_purchase_requests WHERE course_id = ? ORDER BY id DESC LIMIT 1',
                [$courseId]
            );

        if (is_array($row)) {
            $state['requests'] = array_values(array_unique(array_merge(
                array_map('intval', (array) ($state['requests'] ?? [])),
                [(int) $row['id']]
            )));
            file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
        }

        p21lfOut([
            'request'      => $row ?: null,
            'total'        => (int) DB::scalar('SELECT COUNT(*) FROM nv_purchase_requests WHERE course_id = ?', [$courseId]),
            'admin'        => (int) DB::scalar(
                'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = "purchase_request"',
                [(int) ($state['admin_id'] ?? 0)]
            ),
            'admin2'       => (int) DB::scalar(
                'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = "purchase_request"',
                [(int) ($state['admin2_id'] ?? 0)]
            ),
            'instructor'   => (int) DB::scalar(
                'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type IN ("purchase_request","purchase_update")',
                [(int) ($state['teacher_id'] ?? 0)]
            ),
            'student'      => (int) DB::scalar(
                'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = "purchase_update"',
                [(int) ($state['student_id'] ?? 0)]
            ),
            'student_lead' => (int) DB::scalar(
                'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = "purchase_request"',
                [(int) ($state['student_id'] ?? 0)]
            ),
        ]);
        exit(0);
    }

    p21lfOut(['error' => 'unknown action ' . $action]);
    exit(1);
}

$previous = p21lfState();
p21lfPurge($previous);
p21lfRestorePayments($previous);

$suffix = bin2hex(random_bytes(4));
$slug   = 'p21lf-' . $suffix;
$base   = 'phase21.leadsui.' . $suffix . '.';

$adminId    = p21lfUser('admin', 'مدير', $base . 'admin@novavix.test');
$adminTwoId = p21lfUser('admin', 'مدير ثان', $base . 'admin2@novavix.test');
$teacherId  = p21lfUser('instructor', 'منى', $base . 'inst@novavix.test');
$studentId  = p21lfUser('student', 'سارة', $base . 'student@novavix.test');
$otherId    = p21lfUser('student', 'آخر', $base . 'other@novavix.test');

DB::execute(
    'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, price, status, instructor_id, created_by, updated_by)
     VALUES (?, ?, ?, ?, 950, "published", ?, ?, ?)',
    ['كورس تنبيهات الطلبات', $slug, 'صفحة اختبار لطلبات الشراء', 'وصف قصير.', $teacherId, $adminId, $adminId]
);
$courseId = (int) DB::lastInsertId();

// The enquiry form only replaces the payment panel when nothing is live.
$hasMethods = (int) DB::scalar(
    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = "nv_payment_methods"'
) > 0;
$active = $hasMethods
    ? array_map('intval', array_column(DB::fetchAll('SELECT id FROM nv_payment_methods WHERE is_active = 1'), 'id'))
    : [];

if ($hasMethods) {
    DB::execute('UPDATE nv_payment_methods SET is_active = 0 WHERE is_active = 1');
}

file_put_contents($stateFile, json_encode([
    'suffix'      => $suffix,
    'users'       => [$adminId, $adminTwoId, $teacherId, $studentId, $otherId],
    'courses'     => [$courseId],
    'course_id'   => $courseId,
    'admin_id'    => $adminId,
    'admin2_id'   => $adminTwoId,
    'teacher_id'  => $teacherId,
    'student_id'  => $studentId,
    'payments'    => $active,
    'requests'    => [],
], JSON_PRETTY_PRINT));

p21lfOut([
    'slug'       => $slug,
    'course_id'  => $courseId,
    'password'   => $password,
    'payments'   => count($active),
    'course_title' => 'كورس تنبيهات الطلبات',
    'emails'     => [
        'admin'   => $base . 'admin@novavix.test',
        'admin2'  => $base . 'admin2@novavix.test',
        'inst'    => $base . 'inst@novavix.test',
        'student' => $base . 'student@novavix.test',
        'other'   => $base . 'other@novavix.test',
    ],
]);
