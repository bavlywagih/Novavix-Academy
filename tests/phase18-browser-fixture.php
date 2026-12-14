<?php

declare(strict_types=1);

/**
 * Disposable Phase 18 browser fixture on the test database only.
 *
 *   php tests/phase18-browser-fixture.php create
 *   php tests/phase18-browser-fixture.php cleanup
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;

$action = $argv[1] ?? '';
$stateFile = __DIR__ . '/storage/phase18-browser-fixture.json';

if ($action === 'cleanup') {
    $state = [];

    if (is_file($stateFile)) {
        $state = json_decode((string) file_get_contents($stateFile), true) ?: [];
        @unlink($stateFile);
    }

    $userIds   = array_map('intval', (array) ($state['user_ids'] ?? []));
    $courseIds = array_map('intval', (array) ($state['course_ids'] ?? []));
    $methodIds = array_map('intval', (array) ($state['method_ids'] ?? []));
    $couponIds = array_map('intval', (array) ($state['coupon_ids'] ?? []));

    $in = static function (array $ids): string {
        return implode(',', array_fill(0, max(count($ids), 1), '?'));
    };

    if ($userIds !== []) {
        $orders = DB::fetchAll(
            'SELECT id FROM nv_course_orders WHERE user_id IN (' . $in($userIds) . ')',
            $userIds
        );
        $orderIds = array_map(static fn (array $row): int => (int) $row['id'], $orders);

        if ($orderIds !== []) {
            DB::execute('DELETE FROM nv_order_events WHERE order_id IN (' . $in($orderIds) . ')', $orderIds);
            $payments = DB::fetchAll('SELECT id FROM nv_order_payments WHERE order_id IN (' . $in($orderIds) . ')', $orderIds);
            $paymentIds = array_map(static fn (array $row): int => (int) $row['id'], $payments);
            DB::execute('DELETE FROM nv_payment_provider_events WHERE order_id IN (' . $in($orderIds) . ')', $orderIds);
            if ($paymentIds !== []) {
                DB::execute('DELETE FROM nv_payment_provider_events WHERE payment_id IN (' . $in($paymentIds) . ')', $paymentIds);
            }
            DB::execute('DELETE FROM nv_order_payments WHERE order_id IN (' . $in($orderIds) . ')', $orderIds);
            DB::execute('DELETE FROM nv_coupon_redemptions WHERE order_id IN (' . $in($orderIds) . ')', $orderIds);
            DB::execute('DELETE FROM nv_course_orders WHERE id IN (' . $in($orderIds) . ')', $orderIds);
        }

        DB::execute('DELETE FROM nv_coupon_redemptions WHERE user_id IN (' . $in($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_course_enrollments WHERE user_id IN (' . $in($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $in($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $in($userIds) . ')', $userIds);
    }

    if ($courseIds !== []) {
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $in($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $in($courseIds) . ')', $courseIds);
    }

    if ($methodIds !== []) {
        DB::execute('DELETE FROM nv_payment_methods WHERE id IN (' . $in($methodIds) . ')', $methodIds);
    }

    $uiCouponCode = 'UI' . (string) ($state['coupon']['code'] ?? '');

    if ($uiCouponCode !== 'UI') {
        $uiIds = array_map(
            'intval',
            array_column(DB::fetchAll('SELECT id FROM nv_coupons WHERE code = ?', [$uiCouponCode]), 'id')
        );

        if ($uiIds !== []) {
            DB::execute('DELETE FROM nv_coupon_redemptions WHERE coupon_id IN (' . $in($uiIds) . ')', $uiIds);
            DB::execute('DELETE FROM nv_coupon_courses WHERE coupon_id IN (' . $in($uiIds) . ')', $uiIds);
            DB::execute('DELETE FROM nv_coupon_categories WHERE coupon_id IN (' . $in($uiIds) . ')', $uiIds);
            DB::execute('DELETE FROM nv_coupons WHERE id IN (' . $in($uiIds) . ')', $uiIds);
        }
    }

    if ($couponIds !== []) {
        DB::execute('DELETE FROM nv_coupon_courses WHERE coupon_id IN (' . $in($couponIds) . ')', $couponIds);
        DB::execute('DELETE FROM nv_coupon_categories WHERE coupon_id IN (' . $in($couponIds) . ')', $couponIds);
        DB::execute('DELETE FROM nv_coupons WHERE id IN (' . $in($couponIds) . ')', $couponIds);
    }

    if ($userIds !== []) {
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $in($userIds) . ')', $userIds);
    }

    echo "cleaned\n";
    exit(0);
}

if ($action !== 'create') {
    fwrite(STDERR, "usage: php tests/phase18-browser-fixture.php create|cleanup\n");
    exit(1);
}

$suffix    = bin2hex(random_bytes(4));
$prefix    = 'phase18.browser.' . $suffix;
$password  = 'Phase18Browser12345';
$hash      = password_hash($password, PASSWORD_DEFAULT);
$slug      = 'p18browser-' . $suffix;
$couponCode = 'P18B' . strtoupper($suffix);
$base      = rtrim((string) \App\Core\Config::get('app.url'), '');

function p18bfUser(string $role, string $email, string $label, string $hash): int
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'P18', $label, $email, $hash, 'active']
    );

    return DB::lastInsertId();
}

$adminId   = p18bfUser('admin', $prefix . '.admin@novavix.test', 'Admin', $hash);
$studentId = p18bfUser('student', $prefix . '.student@novavix.test', 'Student', $hash);
$otherId   = p18bfUser('student', $prefix . '.other@novavix.test', 'Other', $hash);

DB::execute(
    'INSERT INTO nv_courses
        (title_ar, slug, summary_ar, level, duration,
         price, status, instructor_id, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    [
        'دورة دفع تجريبية', $slug,
        'ملخص الدورة', 'beginner', '2 hours',
        '500.00', 'published', $adminId, $adminId, $adminId,
    ]
);
$courseId = DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_payment_methods
        (slug, name_ar, name_en, instructions_ar, details_ar, provider, is_active, sort_order)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    [
        $slug . '-manual', 'تحويل بنكي', '',
        'حوّل المبلغ ثم ارفع الإيصال.', 'حساب تجريبي 1234', 'manual', 1, 1,
    ]
);
$manualId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_payment_methods
        (slug, name_ar, name_en, instructions_ar, details_ar, provider, is_active, sort_order)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    [
        $slug . '-mock', 'بوابة تجريبية', '',
        '', '', 'mock', 1, 2,
    ]
);
$mockId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_coupons
        (code, name_ar, description_ar,
         discount_type, discount_value, starts_at, ends_at,
         max_uses, max_uses_per_student, min_order_amount, scope, is_active, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    [
        $couponCode, 'كوبون المتصفح', '',
        'percent', '10.00', null, null, null, null, '0.00', 'all', 1, $adminId, $adminId,
    ]
);
$couponId = (int) DB::lastInsertId();

file_put_contents($stateFile, json_encode([
    'base'        => $base,
    'prefix'      => $prefix,
    'password'    => $password,
    'emails'      => [
        'admin'   => $prefix . '.admin@novavix.test',
        'student' => $prefix . '.student@novavix.test',
        'other'   => $prefix . '.other@novavix.test',
    ],
    'course'      => ['id' => $courseId, 'slug' => $slug],
    'coupon'      => ['id' => $couponId, 'code' => $couponCode],
    'methods'     => ['manual' => $manualId, 'mock' => $mockId],
    'user_ids'    => [$adminId, $studentId, $otherId],
    'course_ids'  => [$courseId],
    'coupon_ids'  => [$couponId],
    'method_ids'  => [$manualId, $mockId],
], JSON_PRETTY_PRINT));

echo json_encode([
    'base'        => $base,
    'prefix'      => $prefix,
    'password'    => $password,
    'emails'      => [
        'admin'   => $prefix . '.admin@novavix.test',
        'student' => $prefix . '.student@novavix.test',
    ],
    'course'      => ['id' => $courseId, 'slug' => $slug],
    'coupon'      => ['id' => $couponId, 'code' => $couponCode],
    'methods'     => ['manual' => $manualId, 'mock' => $mockId],
], JSON_PRETTY_PRINT);
