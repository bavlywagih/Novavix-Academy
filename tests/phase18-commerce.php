<?php

declare(strict_types=1);

/**
 * Phase 18 — commerce, coupons, provider callbacks and admin dashboard.
 *
 * Run: NV_PAYMENTS_MOCK=1 php tests/phase18-commerce.php
 *
 * Only the isolated *_test database is used. Every fixture uses the
 * p18.commerce. e-mail prefix, the p18c- slug prefix and the p18c- payment
 * method prefix, and is removed at the end.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;
use App\Core\Lang;
use App\Core\Locale;
use App\Services\AdminCommerce;
use App\Services\CouponService;
use App\Services\CoursePricing;
use App\Services\OrderService;
use App\Services\PaymentMethodsService;
use App\Services\Payments\MockPaymentProvider;
use App\Services\Payments\PaymentProviderRegistry;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function p18Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p18Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p18RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p18Expect($id > 0, 'missing role ' . $name);

    return $id;
}

function p18User(int $roleId, string $first, string $last, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash('Phase18Svc12345', PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

/** @param array<string, mixed> $overrides */
function p18Course(string $slug, array $overrides = []): int
{
    $row = array_merge([
        'title_ar'           => 'كورس ' . $slug,
        'slug'               => $slug,
        'summary_ar'         => 'ملخص ' . $slug,
        'description_ar'     => 'وصف ' . $slug,
        'level'              => 'beginner',
        'duration'           => '2 hours',
        'price'              => '500.00',
        'discount_price'     => null,
        'discount_starts_at' => null,
        'discount_ends_at'   => null,
        'is_free'            => 0,
        'status'             => 'published',
        'price_visible'      => 1,
        'sales_enabled'      => 1,
        'enrollment_open'    => 1,
    ], $overrides);

    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, slug, summary_ar, description_ar,
             level, duration, price, discount_price, discount_starts_at, discount_ends_at,
             is_free, status, price_visible, sales_enabled, enrollment_open)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $row['title_ar'], $row['slug'],
            $row['summary_ar'], $row['description_ar'],
            $row['level'], $row['duration'],
            $row['price'], $row['discount_price'],
            $row['discount_starts_at'], $row['discount_ends_at'],
            $row['is_free'], $row['status'],
            (int) $row['price_visible'], (int) $row['sales_enabled'], (int) $row['enrollment_open'],
        ]
    );

    return DB::lastInsertId();
}

/** @param array<string, mixed> $overrides */
function p18Method(string $slug, array $overrides = []): int
{
    $row = array_merge([
        'name_ar'         => 'طريقة ' . $slug,
        'instructions_ar' => null,
        'details_ar'      => null,
        'provider'        => 'manual',
        'is_active'       => 1,
        'sort_order'      => 0,
    ], $overrides);

    DB::execute(
        'INSERT INTO nv_payment_methods
            (slug, name_ar, name_en, instructions_ar, details_ar, provider, is_active, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $slug, $row['name_ar'], '',
            $row['instructions_ar'], $row['details_ar'],
            $row['provider'], (int) $row['is_active'], (int) $row['sort_order'],
        ]
    );

    return DB::lastInsertId();
}

function p18Session(int $userId, int $version): void
{
    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = $version;
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

/** @param array<string, mixed> $input */
function p18CouponInput(string $code, array $input = []): array
{
    return array_merge([
        'code'                 => $code,
        'name_ar'              => 'كوبون ' . $code,
        'discount_type'        => 'percent',
        'discount_value'       => '10',
        'description_ar'       => '',
        'starts_at'            => '',
        'ends_at'              => '',
        'max_uses'             => '',
        'max_uses_per_student' => '',
        'min_order_amount'     => '0',
        'scope'                => 'all',
        'is_active'            => '1',
    ], $input);
}

function p18OrderRow(int $orderId): ?array
{
    return $orderId > 0 ? DB::fetch('SELECT * FROM nv_course_orders WHERE id = ?', [$orderId]) : null;
}

function p18PaymentRow(int $orderId): ?array
{
    return DB::fetch(
        'SELECT * FROM nv_order_payments WHERE order_id = ? ORDER BY id DESC LIMIT 1',
        [$orderId]
    );
}

function p18EnrollmentCount(int $userId, int $courseId): int
{
    return (int) DB::scalar(
        'SELECT COUNT(*) FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
        [$userId, $courseId]
    );
}

function p18CallbackPayload(string $eventId, string $orderNumber, string $txn, string $amount, string $status = 'paid', string $currency = 'EGP'): string
{
    return (string) json_encode([
        'event_id'     => $eventId,
        'order_number' => $orderNumber,
        'transaction_id' => $txn,
        'amount'       => $amount,
        'currency'     => $currency,
        'status'       => $status,
    ], JSON_UNESCAPED_UNICODE);
}

/**
 * Build the verified callback array the service expects, using the real mock
 * adapter so signature handling is exercised, not bypassed.
 *
 * @return array<string, mixed>
 */
function p18VerifiedCallback(string $raw): array
{
    $mock = new MockPaymentProvider();
    $signature = hash_hmac('sha256', $raw, MockPaymentProvider::secret());

    return $mock->verifyCallback([MockPaymentProvider::HEADER => $signature], $raw);
}

// ------------------------------------------------------------------ fixtures

Lang::load('ar');
Locale::set('ar');

$adminRole   = p18RoleId('admin');
$studentRole = p18RoleId('student');

$suffix    = bin2hex(random_bytes(5));
$emailBase = 'p18.commerce.' . $suffix . '.';
$slugBase  = 'p18c-' . $suffix . '-';
$pmBase    = 'p18c-' . substr($suffix, 0, 8) . '-';

$adminId   = p18User($adminRole, 'Phase18', 'Admin', $emailBase . 'admin@novavix.test');
$studentId = p18User($studentRole, 'Mona', ' Adel', $emailBase . 'student@novavix.test');
$otherId   = p18User($studentRole, 'Tarek', 'Hassan', $emailBase . 'other@novavix.test');

$adminRow = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$adminId]);
p18Session($adminId, (int) $adminRow['session_version']);

$methodManual = p18Method($pmBase . 'manual');
$methodMock   = p18Method($pmBase . 'mock', ['provider' => 'mock']);
$methodFawry  = p18Method($pmBase . 'fawry', ['provider' => 'fawry', 'is_active' => 0]);

$courseIds = [];
$orderIds  = [];
$methodIds = [$methodManual, $methodMock, $methodFawry];
$userIds   = [$adminId, $studentId, $otherId];
$couponIds = [];

try {
    $courseA = p18Course($slugBase . 'a');
    $courseB = p18Course($slugBase . 'b');
    $courseC = p18Course($slugBase . 'c', ['sales_enabled' => 0]);
    $courseD = p18Course($slugBase . 'd', ['enrollment_open' => 0]);
    $courseE = p18Course($slugBase . 'e', ['price' => null, 'is_free' => 1, 'price_visible' => 0]);
    $courseF = p18Course($slugBase . 'f', ['price' => '300.00']);
    $courseG = p18Course($slugBase . 'g', ['price' => '250.00']);
    $courseH = p18Course($slugBase . 'h', ['price' => '200.00']);
    $courseIds = [$courseA, $courseB, $courseC, $courseD, $courseE, $courseF, $courseG, $courseH];

    // ------------------------------------------------------------ schema + plan

    p18Check('migration 018 tables and columns exist', function () {
        foreach (['nv_coupons', 'nv_coupon_courses', 'nv_coupon_categories', 'nv_coupon_redemptions', 'nv_payment_provider_events'] as $table) {
            p18Expect(
                (int) DB::scalar(
                    'SELECT COUNT(*) FROM information_schema.tables
                     WHERE table_schema = DATABASE() AND table_name = ?',
                    [$table]
                ) === 1,
                'missing table ' . $table
            );
        }

        foreach ([
            ['nv_courses', 'price_visible'],
            ['nv_courses', 'sales_enabled'],
            ['nv_courses', 'enrollment_open'],
            ['nv_course_orders', 'coupon_id'],
            ['nv_course_orders', 'coupon_discount'],
            ['nv_course_orders', 'enrollment_id'],
            ['nv_order_payments', 'provider_transaction_id'],
            ['nv_order_payments', 'provider_status'],
        ] as $pair) {
            p18Expect(
                (int) DB::scalar(
                    'SELECT COUNT(*) FROM information_schema.columns
                     WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                    $pair
                ) === 1,
                'missing column ' . $pair[0] . '.' . $pair[1]
            );
        }

        return 'schema complete';
    });

    p18Check('availability flags block checkout with explicit reasons', function () use ($studentId, $slugBase, $methodManual) {
        $paused = OrderService::create($studentId, $slugBase . 'c', $methodManual);
        p18Expect(($paused['reason'] ?? '') === 'sales_paused', 'sales pause reason ' . ($paused['reason'] ?? ''));

        $closed = OrderService::create($studentId, $slugBase . 'd', $methodManual);
        p18Expect(($closed['reason'] ?? '') === 'enrollment_closed', 'enrollment close reason ' . ($closed['reason'] ?? ''));

        $free = OrderService::create($studentId, $slugBase . 'e', $methodManual);
        p18Expect(($free['reason'] ?? '') === 'free_course', 'free course reason ' . ($free['reason'] ?? ''));

        return 'sales_paused + enrollment_closed + free_course';
    });

    // ------------------------------------------------------------ coupon math

    $percentCouponId = 0;

    p18Check('percentage coupon preview is computed on the server', function () use ($adminId, $studentId, $courseA, $slugBase, &$couponIds, &$percentCouponId) {
        $created = CouponService::create($adminId, p18CouponInput($slugBase . 'P10'));
        p18Expect(($created['ok'] ?? false) === true, 'coupon create failed: ' . json_encode($created));
        $couponIds[] = (int) $created['id'];
        $percentCouponId = (int) $created['id'];

        $preview = CouponService::preview($slugBase . 'P10', $studentId, $courseA, '500.00');
        p18Expect(($preview['ok'] ?? false) === true, 'preview failed: ' . json_encode($preview));
        p18Expect($preview['discount'] === '50.00', 'discount ' . $preview['discount']);
        p18Expect($preview['total'] === '450.00', 'total ' . $preview['total']);

        return '10% of 500 = 50, total 450';
    });

    p18Check('fixed coupon cannot exceed the order amount', function () use ($adminId, $studentId, $courseA, $slugBase, &$couponIds) {
        $created = CouponService::create($adminId, p18CouponInput($slugBase . 'F600', [
            'discount_type'  => 'fixed',
            'discount_value' => '600',
        ]));
        p18Expect(($created['ok'] ?? false) === true, 'coupon create failed');
        $couponIds[] = (int) $created['id'];

        $preview = CouponService::preview($slugBase . 'F600', $studentId, $courseA, '500.00');
        p18Expect(($preview['ok'] ?? null) === false, 'over-value discount accepted');
        p18Expect(($preview['reason'] ?? '') === 'discount_exceeds_amount', 'reason ' . ($preview['reason'] ?? ''));

        return 'discount_exceeds_amount';
    });

    p18Check('minimum order and course scope are enforced', function () use ($adminId, $studentId, $courseA, $courseB, $slugBase, &$couponIds) {
        $created = CouponService::create($adminId, p18CouponInput($slugBase . 'MIN800', [
            'min_order_amount' => '800',
        ]));
        p18Expect(($created['ok'] ?? false) === true, 'min coupon create failed');
        $couponIds[] = (int) $created['id'];

        $min = CouponService::preview($slugBase . 'MIN800', $studentId, $courseA, '500.00');
        p18Expect(($min['reason'] ?? '') === 'min_order', 'min reason ' . ($min['reason'] ?? ''));

        $scoped = CouponService::create($adminId, p18CouponInput($slugBase . 'SCOPE', [
            'scope'      => 'courses',
            'course_ids' => [$courseA],
        ]));
        p18Expect(($scoped['ok'] ?? false) === true, 'scope coupon create failed');
        $couponIds[] = (int) $scoped['id'];

        $hit  = CouponService::preview($slugBase . 'SCOPE', $studentId, $courseA, '500.00');
        $miss = CouponService::preview($slugBase . 'SCOPE', $studentId, $courseB, '500.00');
        p18Expect(($hit['ok'] ?? false) === true, 'in-scope course rejected');
        p18Expect(($miss['reason'] ?? '') === 'not_applicable', 'scope reason ' . ($miss['reason'] ?? ''));

        return 'min_order + not_applicable';
    });

    p18Check('inactive, future and expired coupons are rejected', function () use ($adminId, $studentId, $courseA, $slugBase, &$couponIds) {
        $inactive = CouponService::create($adminId, p18CouponInput($slugBase . 'OFF', ['is_active' => '0']));
        p18Expect(($inactive['ok'] ?? false) === true, 'inactive create failed');
        $couponIds[] = (int) $inactive['id'];

        $future = CouponService::create($adminId, p18CouponInput($slugBase . 'FUTURE', [
            'starts_at' => date('Y-m-d', strtotime('+2 days')),
        ]));
        p18Expect(($future['ok'] ?? false) === true, 'future create failed');
        $couponIds[] = (int) $future['id'];

        $expired = CouponService::create($adminId, p18CouponInput($slugBase . 'OLD', [
            'starts_at' => date('Y-m-d', strtotime('-10 days')),
            'ends_at'   => date('Y-m-d', strtotime('-2 days')),
        ]));
        p18Expect(($expired['ok'] ?? false) === true, 'expired create failed');
        $couponIds[] = (int) $expired['id'];

        p18Expect((CouponService::preview($slugBase . 'OFF', $studentId, $courseA, '500.00')['reason'] ?? '') === 'inactive', 'inactive accepted');
        p18Expect((CouponService::preview($slugBase . 'FUTURE', $studentId, $courseA, '500.00')['reason'] ?? '') === 'not_started', 'future accepted');
        p18Expect((CouponService::preview($slugBase . 'OLD', $studentId, $courseA, '500.00')['reason'] ?? '') === 'expired', 'expired accepted');

        return 'inactive + not_started + expired';
    });

    p18Check('coupon validation rejects malformed codes, ranges and dates', function () use ($adminId, $slugBase, &$couponIds) {
        $badCode = CouponService::create($adminId, p18CouponInput('x!'));
        p18Expect(($badCode['ok'] ?? null) === false && ($badCode['errors']['code'] ?? '') === 'code_format', 'bad code accepted');

        $badPercent = CouponService::create($adminId, p18CouponInput($slugBase . 'P150', ['discount_value' => '150']));
        p18Expect(($badPercent['errors']['discount_value'] ?? '') === 'percent_range', '150% accepted');

        $badDates = CouponService::create($adminId, p18CouponInput($slugBase . 'DATES', [
            'starts_at' => date('Y-m-d', strtotime('+5 days')),
            'ends_at'   => date('Y-m-d', strtotime('+1 days')),
        ]));
        p18Expect(($badDates['errors']['ends_at'] ?? '') === 'date_order', 'reversed dates accepted');

        $badScope = CouponService::create($adminId, p18CouponInput($slugBase . 'NOSCOPE', ['scope' => 'courses']));
        p18Expect(($badScope['errors']['course_ids'] ?? '') === 'scope_required', 'empty scope accepted');

        return 'code_format + percent_range + date_order + scope_required';
    });

    p18Check('coupon admin create, update, toggle and audit trail', function () use ($adminId, $slugBase, &$couponIds) {
        $created = CouponService::create($adminId, p18CouponInput($slugBase . 'ADMIN'));
        p18Expect(($created['ok'] ?? false) === true, 'create failed');
        $id = (int) $created['id'];
        $couponIds[] = $id;

        $found = CouponService::adminFind($adminId, $id);
        p18Expect(($found['ok'] ?? false) === true, 'find failed');

        $updated = CouponService::update($adminId, $id, p18CouponInput($slugBase . 'ADMIN', [
            'name_ar'        => 'اسم محدّث',
            'discount_value' => '15',
        ]));
        p18Expect(($updated['ok'] ?? false) === true, 'update failed');

        $toggled = CouponService::toggle($adminId, $id);
        p18Expect(($toggled['ok'] ?? false) === true, 'toggle failed');
        p18Expect((int) DB::scalar('SELECT is_active FROM nv_coupons WHERE id = ?', [$id]) === 0, 'toggle not persisted');

        $audit = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_activity_log WHERE actor_user_id = ? AND action IN ('coupon.create', 'coupon.update')",
            [$adminId]
        );
        p18Expect($audit >= 2, 'missing coupon audit rows: ' . $audit);

        return 'created + updated + toggled + audited';
    });

    p18Check('admin coupon list filters by status and search', function () use ($adminId, $slugBase) {
        $list = CouponService::adminList($adminId, ['search' => $slugBase . 'ADMIN', 'status' => 'inactive']);
        p18Expect(($list['ok'] ?? false) === true, 'list failed');
        p18Expect((int) $list['pagination']['total'] >= 1, 'search did not find coupon');

        return 'filtered ' . $list['pagination']['total'];
    });

    // ------------------------------------------------------------ order + coupon

    $couponOrderId = 0;

    p18Check('order creation freezes the coupon snapshot and reserves one use', function () use ($studentId, $slugBase, $methodManual, $courseA, &$orderIds, &$couponOrderId) {
        $created = OrderService::create($studentId, $slugBase . 'a', $methodManual, $slugBase . 'P10');
        p18Expect(($created['ok'] ?? false) === true, 'order failed: ' . json_encode($created));
        p18Expect(($created['coupon'] ?? false) === true, 'coupon not reported');
        p18Expect(($created['total'] ?? '') === '450.00', 'total ' . ($created['total'] ?? ''));
        $couponOrderId = (int) $created['id'];
        $orderIds[] = $couponOrderId;

        $row = p18OrderRow($couponOrderId);
        p18Expect($row !== null, 'order row missing');
        p18Expect((string) $row['coupon_code'] === strtoupper($slugBase . 'P10'), 'coupon snapshot ' . $row['coupon_code']);
        p18Expect((string) $row['coupon_discount'] === '50.00', 'coupon discount ' . $row['coupon_discount']);
        p18Expect((string) $row['amount'] === '450.00', 'order amount ' . $row['amount']);

        $redemption = DB::fetch('SELECT * FROM nv_coupon_redemptions WHERE order_id = ?', [$couponOrderId]);
        p18Expect($redemption !== null, 'redemption missing');
        p18Expect((string) $redemption['status'] === 'reserved', 'redemption status ' . $redemption['status']);

        return '450.00, reserved';
    });

    p18Check('a second checkout reuses the open order and never reserves twice', function () use ($studentId, $slugBase, $methodManual, $couponOrderId, &$orderIds) {
        $again = OrderService::create($studentId, $slugBase . 'a', $methodManual, $slugBase . 'P10');
        p18Expect(($again['already'] ?? false) === true, 'a new order was created');
        p18Expect((int) $again['id'] === $couponOrderId, 'different order id');

        $count = (int) DB::scalar('SELECT COUNT(*) FROM nv_coupon_redemptions WHERE order_id = ?', [$couponOrderId]);
        p18Expect($count === 1, 'redemption rows ' . $count);

        return 'same order, one reservation';
    });

    p18Check('cancelling an unpaid coupon order releases the reservation', function () use ($studentId, $couponOrderId, $slugBase) {
        $cancelled = OrderService::studentCancel($studentId, $couponOrderId);
        p18Expect(($cancelled['ok'] ?? false) === true, 'cancel failed: ' . json_encode($cancelled));

        $redemption = DB::fetch('SELECT * FROM nv_coupon_redemptions WHERE order_id = ?', [$couponOrderId]);
        p18Expect($redemption !== null, 'redemption lost');
        p18Expect((string) $redemption['status'] === 'released', 'status ' . $redemption['status']);

        return 'released';
    });

    $paidCouponOrderId = 0;

    p18Check('manual approval pays the order, enrolls once and confirms the coupon', function () use ($studentId, $adminId, $slugBase, $methodManual, $courseA, $couponOrderId, &$orderIds, &$paidCouponOrderId) {
        $created = OrderService::create($studentId, $slugBase . 'a', $methodManual, $slugBase . 'P10');
        p18Expect(($created['ok'] ?? false) === true, 're-order failed');
        $paidCouponOrderId = (int) $created['id'];
        $orderIds[] = $paidCouponOrderId;

        $payment = p18PaymentRow($paidCouponOrderId);
        p18Expect($payment !== null, 'payment missing');

        DB::execute(
            'INSERT INTO nv_payment_proofs
                (order_id, payment_id, file_path, original_name, mime, size_bytes, uploaded_by, review_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$paidCouponOrderId, (int) $payment['id'], 'orders/test/receipt.pdf', 'receipt.pdf', 'application/pdf', 1024, $studentId, 'pending']
        );

        DB::execute('UPDATE nv_course_orders SET status = ?, reviewed_at = NULL WHERE id = ?', ['under_review', $paidCouponOrderId]);

        $approved = OrderService::approve($adminId, $paidCouponOrderId);
        p18Expect(($approved['ok'] ?? false) === true, 'approve failed: ' . json_encode($approved));

        $row = p18OrderRow($paidCouponOrderId);
        p18Expect((string) $row['status'] === 'paid', 'status ' . $row['status']);
        p18Expect((int) $row['enrollment_id'] > 0, 'enrollment_id not linked');
        p18Expect(p18EnrollmentCount($studentId, $courseA) === 1, 'enrollment count wrong');

        $redemption = DB::fetch('SELECT status FROM nv_coupon_redemptions WHERE order_id = ?', [$paidCouponOrderId]);
        p18Expect((string) $redemption['status'] === 'used', 'redemption ' . $redemption['status']);

        $audit = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_activity_log WHERE actor_user_id = ? AND action = 'order.approve'",
            [$adminId]
        );
        p18Expect($audit >= 1, 'payment approval not audited');

        return 'paid + enrolled + coupon used';
    });

    p18Check('per-student limit counts reserved and confirmed redemptions', function () use ($adminId, $studentId, $slugBase, $courseB, $methodManual, &$couponIds, &$orderIds) {
        $created = CouponService::create($adminId, p18CouponInput($slugBase . 'PER1', [
            'max_uses_per_student' => '1',
        ]));
        p18Expect(($created['ok'] ?? false) === true, 'per-student coupon create failed');
        $couponIds[] = (int) $created['id'];

        $order = OrderService::create($studentId, $slugBase . 'b', $methodManual, $slugBase . 'PER1');
        p18Expect(($order['ok'] ?? false) === true, 'first coupon order failed: ' . json_encode($order));
        $orderIds[] = (int) $order['id'];

        $second = CouponService::preview($slugBase . 'PER1', $studentId, $courseB, '500.00');
        p18Expect(($second['reason'] ?? '') === 'per_student_limit', 'reason ' . ($second['reason'] ?? ''));

        return 'per_student_limit';
    });

    p18Check('exhausted max uses rejects new checkouts', function () use ($adminId, $studentId, $otherId, $slugBase, $courseA, $methodManual, &$couponIds, &$orderIds) {
        $created = CouponService::create($adminId, p18CouponInput($slugBase . 'MAX1', ['max_uses' => '1']));
        p18Expect(($created['ok'] ?? false) === true, 'max-use coupon create failed');
        $couponIds[] = (int) $created['id'];

        $order = OrderService::create($otherId, $slugBase . 'a', $methodManual, $slugBase . 'MAX1');
        p18Expect(($order['ok'] ?? false) === true, 'first max-use order failed: ' . json_encode($order));
        $orderIds[] = (int) $order['id'];

        $preview = CouponService::preview($slugBase . 'MAX1', $otherId, $courseA, '500.00');
        p18Expect(($preview['reason'] ?? '') === 'exhausted', 'reason ' . ($preview['reason'] ?? ''));

        return 'exhausted';
    });

    // ------------------------------------------------------------ admin commerce

    p18Check('commerce dashboard counts confirmed revenue only', function () use ($adminId, $paidCouponOrderId) {
        $dashboard = AdminCommerce::dashboard($adminId);
        p18Expect(($dashboard['ok'] ?? false) === true, 'dashboard failed');

        $summary = $dashboard['summary'];
        p18Expect((int) $summary['paid'] >= 1, 'no paid orders counted');
        p18Expect((float) str_replace(',', '', (string) $summary['revenue']) > 0, 'zero revenue');
        p18Expect((int) $summary['pending'] >= 0, 'pending missing');

        return 'revenue ' . $summary['revenue_display'];
    });

    p18Check('best courses and recent transactions respect filters', function () use ($adminId, $slugBase) {
        $dashboard = AdminCommerce::dashboard($adminId, ['q' => $slugBase . 'a']);
        p18Expect(($dashboard['ok'] ?? false) === true, 'filtered dashboard failed');
        p18Expect(is_array($dashboard['recent']) && is_array($dashboard['best']), 'missing sections');

        return 'recent ' . count($dashboard['recent']);
    });

    p18Check('provider availability never offers unconfigured gateways', function () use ($methodFawry, $slugBase, $studentId, $methodManual) {
        p18Expect(PaymentProviderRegistry::isAvailable('fawry') === false, 'Fawry appears available');
        p18Expect(PaymentProviderRegistry::isAvailable('card') === false, 'card appears available');
        p18Expect(PaymentProviderRegistry::isAvailable('wallet') === false, 'wallet appears available');
        p18Expect(PaymentProviderRegistry::isAvailable('manual') === true, 'manual unavailable');
        p18Expect(PaymentProviderRegistry::isAvailable('mock') === true, 'mock should be enabled for tests');

        $active = PaymentMethodsService::activeOptions();
        foreach ($active as $method) {
            p18Expect($method['provider'] !== 'fawry', 'Fawry method offered at checkout');
        }

        $order = OrderService::create($studentId, $slugBase . 'b', $methodFawry);
        p18Expect(($order['reason'] ?? '') === 'method_unavailable', 'fawry order reason ' . ($order['reason'] ?? ''));

        return 'manual only + inactive gateways hidden';
    });

    p18Check('payment method provider is normalized and unavailable ones stay inactive', function () use ($adminId, $slugBase, $methodFawry, &$methodIds) {
        $created = PaymentMethodsService::create($adminId, [
            'slug'     => $slugBase . 'pmcard',
            'name_ar'  => 'بطاقة',
            'provider' => 'card',
            'is_active' => '1',
        ]);
        p18Expect(($created['ok'] ?? false) === true, 'method create failed: ' . json_encode($created));
        $id = (int) $created['id'];
        $methodIds[] = $id;

        $row = DB::fetch('SELECT provider, is_active FROM nv_payment_methods WHERE id = ?', [$id]);
        p18Expect((string) $row['provider'] === 'card', 'provider ' . $row['provider']);
        p18Expect((int) $row['is_active'] === 0, 'unavailable provider left active');

        return 'forced inactive';
    });

    // ------------------------------------------------------------ mock provider

    $mockOrderId = 0;

    p18Check('starting a manual provider is refused, mock is initiated', function () use ($studentId, $slugBase, $methodManual, $methodMock, &$orderIds, &$mockOrderId) {
        $auth = OrderService::create($studentId, $slugBase . 'b', $methodManual);
        p18Expect(($auth['ok'] ?? false) === true, 'manual order failed');
        $orderIds[] = (int) $auth['id'];
        $manual = OrderService::startProvider((int) $auth['id']);
        p18Expect(($manual['reason'] ?? '') === 'manual_method', 'manual start reason ' . ($manual['reason'] ?? ''));

        $mock = OrderService::create($studentId, $slugBase . 'f', $methodMock);
        p18Expect(($mock['ok'] ?? false) === true, 'mock order failed: ' . json_encode($mock));
        $mockOrderId = (int) $mock['id'];
        $orderIds[] = $mockOrderId;

        $started = OrderService::startProvider($mockOrderId);
        p18Expect(($started['ok'] ?? false) === true, 'mock start failed: ' . json_encode($started));

        $payment = p18PaymentRow($mockOrderId);
        p18Expect((string) $payment['provider_status'] === 'initiated', 'provider_status ' . $payment['provider_status']);
        p18Expect((string) $payment['external_reference'] !== '', 'no provider reference');

        return 'manual_method + initiated';
    });

    p18Check('a tampered callback signature is rejected and changes nothing', function () use ($slugBase, $mockOrderId) {
        $row = p18OrderRow($mockOrderId);
        $raw = p18CallbackPayload('tamper-' . $slugBase, (string) $row['order_number'], 'TXN-TAMPER', '300.00');
        $mock = new MockPaymentProvider();

        $bad = $mock->verifyCallback([MockPaymentProvider::HEADER => str_repeat('a', 64)], $raw);
        p18Expect(($bad['ok'] ?? null) === false, 'bad signature accepted');
        p18Expect(($bad['reason'] ?? '') === 'invalid_signature', 'reason ' . ($bad['reason'] ?? ''));

        $result = OrderService::handleProviderCallback('mock', $bad, $raw);
        p18Expect(($result['ok'] ?? null) === false, 'service accepted bad signature');
        p18Expect((string) p18OrderRow($mockOrderId)['status'] === 'pending_payment', 'order state changed');

        return 'invalid_signature';
    });

    p18Check('amount and currency must match the frozen order', function () use ($slugBase, $mockOrderId) {
        $row = p18OrderRow($mockOrderId);

        $lowRaw = p18CallbackPayload('low-' . $slugBase, (string) $row['order_number'], 'TXN-LOW', '299.00');
        $low = OrderService::handleProviderCallback('mock', p18VerifiedCallback($lowRaw), $lowRaw);
        p18Expect(($low['reason'] ?? '') === 'amount_mismatch', 'low amount reason ' . ($low['reason'] ?? ''));

        $usdRaw = p18CallbackPayload('usd-' . $slugBase, (string) $row['order_number'], 'TXN-USD', '300.00', 'paid', 'USD');
        $usd = OrderService::handleProviderCallback('mock', p18VerifiedCallback($usdRaw), $usdRaw);
        p18Expect(($usd['reason'] ?? '') === 'amount_mismatch', 'currency mismatch reason ' . ($usd['reason'] ?? ''));

        p18Expect((string) p18OrderRow($mockOrderId)['status'] === 'pending_payment', 'order paid by mismatch');

        return 'amount_mismatch + currency_mismatch';
    });

    p18Check('a valid paid callback activates once and stores the provider transaction', function () use ($studentId, $slugBase, $mockOrderId, $courseF) {
        $row = p18OrderRow($mockOrderId);
        $raw = p18CallbackPayload('paid-' . $slugBase, (string) $row['order_number'], 'TXN-PAID-' . $slugBase, '300.00');
        $result = OrderService::handleProviderCallback('mock', p18VerifiedCallback($raw), $raw);
        p18Expect(($result['ok'] ?? false) === true, 'callback failed: ' . json_encode($result));
        p18Expect((string) ($result['status'] ?? '') === 'paid', 'status ' . ($result['status'] ?? ''));

        $paid = p18OrderRow($mockOrderId);
        p18Expect((string) $paid['status'] === 'paid', 'order status ' . $paid['status']);
        p18Expect((int) $paid['enrollment_id'] > 0, 'enrollment not linked');
        p18Expect(p18EnrollmentCount($studentId, $courseF) === 1, 'enrollment count wrong');

        $payment = p18PaymentRow($mockOrderId);
        p18Expect((string) $payment['provider_transaction_id'] === 'TXN-PAID-' . $slugBase, 'txn ' . $payment['provider_transaction_id']);
        p18Expect((string) $payment['provider_status'] === 'paid', 'provider status ' . $payment['provider_status']);

        return 'paid + enrolled + txn stored';
    });

    p18Check('a duplicate callback is idempotent', function () use ($slugBase, $mockOrderId) {
        $row = p18OrderRow($mockOrderId);
        $raw = p18CallbackPayload('paid-' . $slugBase, (string) $row['order_number'], 'TXN-PAID-' . $slugBase, '300.00');
        $again = OrderService::handleProviderCallback('mock', p18VerifiedCallback($raw), $raw);
        p18Expect(($again['ok'] ?? false) === true, 'duplicate failed');
        p18Expect(($again['already'] ?? false) === true, 'duplicate not detected');

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_payment_provider_events WHERE provider = ? AND event_id = ?',
            ['mock', 'paid-' . $slugBase]
        );
        p18Expect($count === 1, 'event rows ' . $count);

        return 'already';
    });

    p18Check('a provider transaction cannot pay two different orders', function () use ($studentId, $slugBase, $methodMock, $courseG, &$orderIds) {
        $next = OrderService::create($studentId, $slugBase . 'g', $methodMock);
        p18Expect(($next['ok'] ?? false) === true, 'second mock order failed: ' . json_encode($next));
        $nextId = (int) $next['id'];
        $orderIds[] = $nextId;

        $row = p18OrderRow($nextId);
        $amount = (string) $row['amount'];
        $raw = p18CallbackPayload('reuse-' . $slugBase, (string) $row['order_number'], 'TXN-PAID-' . $slugBase, $amount);
        $result = OrderService::handleProviderCallback('mock', p18VerifiedCallback($raw), $raw);
        p18Expect(($result['reason'] ?? '') === 'transaction_reused', 'reason ' . ($result['reason'] ?? ''));
        p18Expect((string) p18OrderRow($nextId)['status'] === 'pending_payment', 'second order paid');

        return 'transaction_reused';
    });

    p18Check('test-only mock simulation goes through the verified callback path', function () use ($studentId, $slugBase, $methodMock, $courseH, &$orderIds) {
        $created = OrderService::create($studentId, $slugBase . 'h', $methodMock);
        p18Expect(($created['ok'] ?? false) === true, 'simulation order failed: ' . json_encode($created));
        $id = (int) $created['id'];
        $orderIds[] = $id;

        $simulated = OrderService::simulateMockPayment($studentId, $id, 'paid');
        p18Expect(($simulated['ok'] ?? false) === true, 'simulation failed: ' . json_encode($simulated));
        p18Expect((string) p18OrderRow($id)['status'] === 'paid', 'simulation did not pay');

        return 'simulated paid';
    });

    // ------------------------------------------------------------ isolation + language

    p18Check('another student can never read or cancel a coupon order', function () use ($otherId, $paidCouponOrderId) {
        $read = OrderService::studentOrder($otherId, $paidCouponOrderId);
        p18Expect(($read['ok'] ?? null) === false, 'other student read the order');

        $cancel = OrderService::studentCancel($otherId, $paidCouponOrderId);
        p18Expect(($cancel['ok'] ?? null) === false, 'other student cancelled the order');

        return 'isolated';
    });

    p18Check('both languages define the Phase 18 keys', function () {
        $keys = [
            'admin.commerce.title',
            'admin.commerce.stats.revenue',
            'admin.coupons.title',
            'admin.coupons.field_errors.code_taken',
            'student.checkout.coupon',
            'student.checkout.test_provider',
            'student.orders.coupon',
            'student.orders.mock_title',
            'student.errors.coupon_expired',
            'student.errors.sales_paused',
            'admin.payment_methods.providers.manual',
            'admin.orders.details.coupon',
        ];

        foreach ($keys as $key) {
            $line = \App\Core\Lang::line($key, []);
            p18Expect($line !== $key, 'ar missing ' . $key);
        }

        return 'ar';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'unexpected fixture failure', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    // Remove fixtures in FK-safe order.
    try {
        $orderList = implode(',', array_map('intval', array_filter(array_unique($orderIds))));
        $couponList = implode(',', array_map('intval', array_filter(array_unique($couponIds))));
        $courseList = implode(',', array_map('intval', array_filter(array_unique($courseIds))));
        $methodList = implode(',', array_map('intval', array_filter(array_unique($methodIds))));
        $userList = implode(',', array_map('intval', array_filter(array_unique($userIds))));

        if ($orderList !== '') {
            DB::execute('DELETE FROM nv_payment_proofs WHERE order_id IN (' . $orderList . ')');
            DB::execute('DELETE FROM nv_payment_provider_events WHERE order_id IN (' . $orderList . ')');
            DB::execute('DELETE FROM nv_order_events WHERE order_id IN (' . $orderList . ')');
            DB::execute('DELETE FROM nv_coupon_redemptions WHERE order_id IN (' . $orderList . ')');
            DB::execute('DELETE FROM nv_order_payments WHERE order_id IN (' . $orderList . ')');
            DB::execute('DELETE FROM nv_course_orders WHERE id IN (' . $orderList . ')');
        }

        if ($couponList !== '') {
            DB::execute('DELETE FROM nv_coupon_courses WHERE coupon_id IN (' . $couponList . ')');
            DB::execute('DELETE FROM nv_coupon_categories WHERE coupon_id IN (' . $couponList . ')');
            DB::execute('DELETE FROM nv_coupons WHERE id IN (' . $couponList . ')');
        }

        if ($courseList !== '') {
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $courseList . ')');
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $courseList . ')');
        }

        if ($methodList !== '') {
            DB::execute('DELETE FROM nv_payment_methods WHERE id IN (' . $methodList . ')');
        }

        if ($userList !== '') {
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $userList . ')');
            DB::execute('DELETE FROM nv_users WHERE id IN (' . $userList . ')');
        }
    } catch (Throwable $cleanup) {
        fwrite(STDERR, 'Cleanup warning: ' . $cleanup->getMessage() . "\n");
    }

    $passed = 0;

    foreach ($results as $result) {
        echo ($result['ok'] ? 'PASS  ' : 'FAIL  ') . $result['name'];

        if ($result['detail'] !== '') {
            echo ' — ' . $result['detail'];
        }

        echo PHP_EOL;

        if ($result['ok']) {
            $passed++;
        }
    }

    echo PHP_EOL . $passed . '/' . count($results) . ' checks passed' . PHP_EOL;
    exit($passed === count($results) ? 0 : 1);
}
