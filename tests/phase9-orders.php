<?php

declare(strict_types=1);

/**
 * Phase 9 — order, manual payment and enrollment service tests.
 *
 * Run: php tests/phase9-orders.php
 *
 * Only the isolated *_test database is used. Fixtures use the phase9.svc.
 * e-mail prefix, p9svc- slug prefix and p9svc- payment-method prefix and are
 * removed afterwards (including private receipt files).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;
use App\Core\Lang;
use App\Core\Locale;
use App\Services\AdminAudit;
use App\Services\CoursePricing;
use App\Services\OrderService;
use App\Services\PaymentMethodsService;
use App\Services\StudentLearning;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function p9Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p9Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p9RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p9Expect($id > 0, 'missing role ' . $name);

    return $id;
}

function p9User(int $roleId, string $first, string $last, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash('Phase9Svc12345', PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

/**
 * @param array<string, mixed> $overrides
 * @return array{id: int}
 */
function p9Course(string $slug, array $overrides = []): array
{
    $base = [
        'title_ar'          => 'كورس ' . $slug,
        'title_en'          => 'Course ' . $slug,
        'slug'              => $slug,
        'summary_ar'        => 'ملخص ' . $slug,
        'summary_en'        => 'Summary ' . $slug,
        'description_ar'    => 'وصف ' . $slug,
        'description_en'    => 'Description ' . $slug,
        'level'             => 'beginner',
        'duration'          => '2 hours',
        'price'             => null,
        'discount_price'    => null,
        'discount_starts_at' => null,
        'discount_ends_at'  => null,
        'is_free'           => 1,
        'status'            => 'published',
    ];

    $row = array_merge($base, $overrides);

    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
             level, duration, price, discount_price, discount_starts_at, discount_ends_at,
             is_free, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $row['title_ar'], $row['title_en'], $row['slug'],
            $row['summary_ar'], $row['summary_en'],
            $row['description_ar'], $row['description_en'],
            $row['level'], $row['duration'],
            $row['price'], $row['discount_price'],
            $row['discount_starts_at'], $row['discount_ends_at'],
            $row['is_free'], $row['status'],
        ]
    );

    return ['id' => DB::lastInsertId()];
}

/**
 * @param array<string, mixed> $overrides
 */
function p9Method(string $slug, array $overrides = []): int
{
    $row = array_merge([
        'name_ar'         => 'طريقة ' . $slug,
        'name_en'         => 'Method ' . $slug,
        'instructions_ar' => 'حوّل المبلغ ثم ارفع الإيصال.',
        'instructions_en' => 'Transfer the amount, then upload the receipt.',
        'details_ar'      => 'بيانات الاستلام يكتبها المدير.',
        'details_en'      => 'Receiving details are written by the administrator.',
        'is_active'       => 1,
        'sort_order'      => 0,
    ], $overrides);

    DB::execute(
        'INSERT INTO nv_payment_methods
            (slug, name_ar, name_en, instructions_ar, instructions_en,
             details_ar, details_en, provider, is_active, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $slug, $row['name_ar'], $row['name_en'],
            $row['instructions_ar'], $row['instructions_en'],
            $row['details_ar'], $row['details_en'],
            $row['provider'] ?? 'manual', (int) $row['is_active'], (int) $row['sort_order'],
        ]
    );

    return DB::lastInsertId();
}

function p9Proof(int $orderId, int $paymentId, int $userId, string $status = 'pending', ?string $reason = null): int
{
    $path = 'orders/' . $orderId . '/proofs/' . bin2hex(random_bytes(16)) . '.pdf';

    DB::execute(
        'INSERT INTO nv_payment_proofs
            (order_id, payment_id, file_path, original_name, mime, size_bytes,
             uploaded_by, review_status, rejection_reason)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$orderId, $paymentId, $path, 'receipt.pdf', 'application/pdf', 1024, $userId, $status, $reason]
    );

    return DB::lastInsertId();
}

function p9PaymentId(int $orderId): int
{
    return (int) DB::scalar(
        'SELECT id FROM nv_order_payments WHERE order_id = ? ORDER BY id DESC LIMIT 1',
        [$orderId]
    );
}

function p9Order(?int $id): ?array
{
    return $id === null || $id <= 0 ? null : DB::fetch('SELECT * FROM nv_course_orders WHERE id = ?', [$id]);
}

function p9Session(int $userId, int $version): void
{
    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = $version;
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

function p9RemovePrivate(int $orderId): void
{
    $dir = NV_BASE_PATH . '/storage/private/uploads/orders/' . $orderId;

    if (!is_dir($dir)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($dir);
}

// ------------------------------------------------------------------ fixtures

Lang::load('ar');
Lang::load('en');
Locale::set('ar');

$adminRole   = p9RoleId('admin');
$studentRole = p9RoleId('student');

$suffix    = bin2hex(random_bytes(5));
$emailBase = 'phase9.svc.' . $suffix . '.';
$slugBase  = 'p9svc-' . $suffix . '-';
$pmBase    = 'p9svc-' . substr($suffix, 0, 8) . '-';

$adminId   = p9User($adminRole, 'Phase9', 'Admin', $emailBase . 'admin@novavix.test');
$studentId = p9User($studentRole, 'Nour', 'Sami', $emailBase . 'student@novavix.test');
$otherId   = p9User($studentRole, 'Hany', 'Fathy', $emailBase . 'other@novavix.test');

$adminRow = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$adminId]);
p9Session($adminId, (int) $adminRow['session_version']);

$methodActive   = p9Method($pmBase . 'active', ['sort_order' => 2]);
$methodInactive = p9Method($pmBase . 'inactive', ['is_active' => 0]);
$methodSort     = p9Method($pmBase . 'sort', ['sort_order' => 1]);

$courseIds = [];
$orderIds  = [];
$methodIds = [$methodActive, $methodInactive, $methodSort];

try {
    $paidCourse = p9Course($slugBase . 'paid', [
        'price'          => '500.00',
        'discount_price' => '400.00',
        'is_free'        => 0,
    ]);
    $courseIds[] = $paidCourse['id'];

    $freeCourse = p9Course($slugBase . 'free');
    $courseIds[] = $freeCourse['id'];

    $noPriceCourse = p9Course($slugBase . 'noprice', ['price' => null, 'is_free' => 0]);
    $courseIds[] = $noPriceCourse['id'];

    // --------------------------------------------------------- pricing rules

    p9Check('a free course cannot be ordered', function () use ($studentId, $slugBase, $methodActive) {
        $result = OrderService::create($studentId, $slugBase . 'free', $methodActive);
        p9Expect(($result['ok'] ?? null) === false, 'free course order accepted');
        p9Expect(($result['reason'] ?? '') === 'free_course', 'reason ' . ($result['reason'] ?? ''));

        return 'free_course';
    });

    p9Check('a paid course without a price is never sellable', function () use ($studentId, $slugBase, $methodActive) {
        $result = OrderService::create($studentId, $slugBase . 'noprice', $methodActive);
        p9Expect(($result['ok'] ?? null) === false, 'priceless course order accepted');
        p9Expect(($result['reason'] ?? '') === 'price_missing', 'reason ' . ($result['reason'] ?? ''));

        return 'price_missing';
    });

    p9Check('a missing or inactive method is refused', function () use ($studentId, $slugBase, $methodInactive) {
        $missing = OrderService::create($studentId, $slugBase . 'paid', 0);
        p9Expect(($missing['reason'] ?? '') === 'method_required', 'missing method reason');

        $inactive = OrderService::create($studentId, $slugBase . 'paid', $methodInactive);
        p9Expect(($inactive['reason'] ?? '') === 'method_unavailable', 'inactive method reason');

        p9Expect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_course_orders WHERE user_id = ?', [$studentId]) === 0,
            'a refused order left a row'
        );

        return 'method_required + method_unavailable';
    });

    p9Check('an active discount is frozen into the order snapshot', function () use ($studentId, $slugBase, $methodActive, $paidCourse, &$orderIds) {
        $result = OrderService::create($studentId, $slugBase . 'paid', $methodActive);
        p9Expect(($result['ok'] ?? null) === true, 'order failed: ' . json_encode($result));
        p9Expect(($result['already'] ?? null) === false, 'first order flagged already');

        $order = p9Order((int) $result['id']);
        p9Expect($order !== null, 'order row missing');
        $orderIds[] = (int) $result['id'];

        p9Expect(number_format((float) $order['price'], 2, '.', '') === '500.00', 'price ' . $order['price']);
        p9Expect(number_format((float) $order['discount_price'], 2, '.', '') === '400.00', 'discount ' . $order['discount_price']);
        p9Expect(number_format((float) $order['amount'], 2, '.', '') === '400.00', 'amount ' . $order['amount']);
        p9Expect((string) $order['status'] === OrderService::STATUS_PENDING, 'status ' . $order['status']);
        p9Expect(preg_match('/^NV-\d{8}-[0-9A-F]{8}$/', (string) $order['order_number']) === 1, 'number ' . $order['order_number']);

        $payment = DB::fetch('SELECT * FROM nv_order_payments WHERE order_id = ?', [(int) $order['id']]);
        p9Expect($payment !== null, 'payment row missing');
        p9Expect((string) $payment['status'] === 'pending', 'payment status ' . $payment['status']);
        p9Expect(number_format((float) $payment['amount'], 2, '.', '') === '400.00', 'payment amount');
        p9Expect((string) $payment['details_ar'] !== '', 'method details were not copied');

        $event = DB::scalar("SELECT COUNT(*) FROM nv_order_events WHERE order_id = ? AND event = 'created'", [(int) $order['id']]);
        p9Expect((int) $event === 1, 'created event missing');

        $audit = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_activity_log WHERE action = ? AND target_id = ?",
            [AdminAudit::ORDER_CREATED, (int) $order['id']]
        );
        p9Expect($audit === 1, 'create audit missing');

        return $order['order_number'];
    });

    p9Check('a second checkout reuses the one open order', function () use ($studentId, $slugBase, $methodSort, &$orderIds) {
        $result = OrderService::create($studentId, $slugBase . 'paid', $methodSort);
        p9Expect(($result['ok'] ?? null) === true, 'repeat create failed');
        p9Expect(($result['already'] ?? null) === true, 'repeat create not flagged already');
        p9Expect((int) $result['id'] === $orderIds[0], 'a second open order was created');
        p9Expect(
            (int) DB::scalar(
                "SELECT COUNT(*) FROM nv_course_orders WHERE user_id = ? AND status IN ('pending_payment','payment_submitted','under_review')",
                [$studentId]
            ) === 1,
            'more than one open order'
        );

        return 'same #' . $result['id'];
    });

    p9Check('an expired or future discount never reduces the price', function () use ($studentId, $slugBase, $methodActive, &$courseIds, &$orderIds) {
        $expired = p9Course($slugBase . 'expired', [
            'price' => '300.00', 'discount_price' => '250.00',
            'discount_starts_at' => '2020-01-01 00:00:00',
            'discount_ends_at'   => '2020-12-31 23:59:59',
            'is_free' => 0,
        ]);
        $courseIds[] = $expired['id'];

        $future = p9Course($slugBase . 'future', [
            'price' => '300.00', 'discount_price' => '250.00',
            'discount_starts_at' => '2099-01-01 00:00:00',
            'discount_ends_at'   => '2099-12-31 23:59:59',
            'is_free' => 0,
        ]);
        $courseIds[] = $future['id'];

        $a = OrderService::create($studentId, $slugBase . 'expired', $methodActive);
        $b = OrderService::create($studentId, $slugBase . 'future', $methodActive);
        p9Expect(($a['ok'] ?? null) === true && ($b['ok'] ?? null) === true, 'orders failed');
        $orderIds[] = (int) $a['id'];
        $orderIds[] = (int) $b['id'];

        foreach ([$a['id'], $b['id']] as $id) {
            $order = p9Order((int) $id);
            p9Expect(number_format((float) $order['amount'], 2, '.', '') === '300.00', 'discount leaked into ' . $id);
            p9Expect($order['discount_price'] === null, 'inactive discount was snapshotted for ' . $id);
        }

        return 'original price outside window';
    });

    p9Check('the pricing helper accepts dd/mm/yyyy admin dates', function () {
        p9Expect(CoursePricing::normalizeDate('31/12/2026') === '2026-12-31', 'dd/mm/yyyy not normalized');
        p9Expect(CoursePricing::normalizeDate('31/02/2026') === false, 'invalid calendar date accepted');
        p9Expect(CoursePricing::normalizeDate('2026-12-31') === '2026-12-31', 'canonical date rejected');

        return 'dd/mm/yyyy';
    });

    // ------------------------------------------------------------ ownership

    p9Check('another student can never read or cancel the order', function () use ($studentId, $otherId, &$orderIds) {
        $orderId = $orderIds[0];

        p9Expect((OrderService::studentOrder($otherId, $orderId)['ok'] ?? null) === false, 'other student read the order');

        $cancel = OrderService::studentCancel($otherId, $orderId);
        p9Expect(($cancel['ok'] ?? null) === false && ($cancel['reason'] ?? '') === 'not_found', 'other student cancelled the order');

        $list = OrderService::studentOrders($otherId);
        p9Expect(($list['items'] ?? null) === [], 'other student list is not empty');

        return 'isolated';
    });

    // ---------------------------------------------------------------- proof

    p9Check('a proof upload without a file is refused', function () use ($studentId, &$orderIds) {
        $result = OrderService::submitProof($studentId, $orderIds[0], []);
        p9Expect(($result['ok'] ?? null) === false, 'empty upload accepted');
        p9Expect(($result['reason'] ?? '') === 'proof_required', 'reason ' . ($result['reason'] ?? ''));

        $broken = OrderService::submitProof($studentId, $orderIds[0], [
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => 'C:/definitely/not/uploaded.pdf',
            'size' => 100,
            'name' => 'fake.pdf',
        ]);
        p9Expect(($broken['reason'] ?? '') === 'proof_upload_failed', 'reason ' . ($broken['reason'] ?? ''));

        return 'proof_required + proof_upload_failed';
    });

    p9Check('approval without a pending proof is refused', function () use ($adminId, &$orderIds) {
        $orderId = $orderIds[0];

        DB::execute(
            'UPDATE nv_course_orders SET status = ? WHERE id = ?',
            [OrderService::STATUS_SUBMITTED, $orderId]
        );

        $result = OrderService::approve($adminId, $orderId);
        p9Expect(($result['ok'] ?? null) === false, 'approved without a proof');
        p9Expect(($result['reason'] ?? '') === 'no_proof', 'reason ' . ($result['reason'] ?? ''));
        p9Expect((string) p9Order($orderId)['status'] === OrderService::STATUS_SUBMITTED, 'status changed');

        return 'no_proof';
    });

    p9Check('approval marks the order paid and enrolls in one transaction', function () use ($adminId, $studentId, &$orderIds, $paidCourse) {
        $orderId = $orderIds[0];
        $paymentId = p9PaymentId($orderId);
        $proofId = p9Proof($orderId, $paymentId, $studentId);

        $result = OrderService::approve($adminId, $orderId);
        p9Expect(($result['ok'] ?? null) === true, 'approval failed: ' . json_encode($result));

        $order = p9Order($orderId);
        p9Expect((string) $order['status'] === OrderService::STATUS_PAID, 'status ' . $order['status']);
        p9Expect($order['paid_at'] !== null, 'paid_at missing');
        p9Expect((int) $order['reviewed_by'] === $adminId, 'reviewed_by');

        $payment = DB::fetch('SELECT * FROM nv_order_payments WHERE id = ?', [$paymentId]);
        p9Expect((string) $payment['status'] === 'paid', 'payment status ' . $payment['status']);

        $proof = DB::fetch('SELECT * FROM nv_payment_proofs WHERE id = ?', [$proofId]);
        p9Expect((string) $proof['review_status'] === 'approved', 'proof status ' . $proof['review_status']);

        p9Expect(StudentLearning::hasActiveEnrollment($studentId, $paidCourse['id']), 'no active enrollment after approval');

        $approvedEvents = (int) DB::scalar("SELECT COUNT(*) FROM nv_order_events WHERE order_id = ? AND event = 'approved'", [$orderId]);
        p9Expect($approvedEvents === 1, 'approval event missing');

        $audit = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_activity_log WHERE action = ? AND target_id = ? AND actor_user_id = ?",
            [AdminAudit::ORDER_APPROVED, $orderId, $adminId]
        );
        p9Expect($audit === 1, 'approval audit missing');

        return 'paid + enrolled';
    });

    p9Check('a second approval is refused and never duplicates enrollment', function () use ($adminId, $studentId, &$orderIds, $paidCourse) {
        $again = OrderService::approve($adminId, $orderIds[0]);
        p9Expect(($again['ok'] ?? null) === false, 'double approval accepted');
        p9Expect(in_array($again['reason'] ?? '', ['already_paid', 'invalid_state'], true), 'reason ' . ($again['reason'] ?? ''));

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
            [$studentId, $paidCourse['id']]
        );
        p9Expect($count === 1, 'enrollment rows: ' . $count);

        return 'single enrollment';
    });

    p9Check('an enrolled student can never be charged for the same course again', function () use ($studentId, $slugBase, $methodActive, $paidCourse) {
        $before = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_orders WHERE user_id = ? AND course_id = ?',
            [$studentId, $paidCourse['id']]
        );

        $result = OrderService::create($studentId, $slugBase . 'paid', $methodActive);
        p9Expect(($result['ok'] ?? null) === false, 'duplicate purchase accepted');
        p9Expect(($result['reason'] ?? '') === 'already_enrolled', 'reason ' . ($result['reason'] ?? ''));

        $after = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_orders WHERE user_id = ? AND course_id = ?',
            [$studentId, $paidCourse['id']]
        );
        p9Expect($after === $before, 'a new order row was created');

        return 'already_enrolled';
    });

    // --------------------------------------------------------- reject flow

    p9Check('rejection requires a real reason and keeps the evidence', function () use ($adminId, $studentId, $slugBase, $methodActive, &$courseIds, &$orderIds) {
        $course = p9Course($slugBase . 'reject', ['price' => '150.00', 'is_free' => 0]);
        $courseIds[] = $course['id'];

        $created = OrderService::create($studentId, $slugBase . 'reject', $methodActive);
        p9Expect(($created['ok'] ?? null) === true, 'order failed');
        $orderId = (int) $created['id'];
        $orderIds[] = $orderId;

        $proofId = p9Proof($orderId, p9PaymentId($orderId), $studentId);

        DB::execute('UPDATE nv_course_orders SET status = ? WHERE id = ?', [OrderService::STATUS_SUBMITTED, $orderId]);

        $short = OrderService::reject($adminId, $orderId, ' x ');
        p9Expect(($short['reason'] ?? '') === 'reason_required', 'short reason accepted');

        $long = OrderService::reject($adminId, $orderId, str_repeat('a', 501));
        p9Expect(($long['reason'] ?? '') === 'reason_required', 'long reason accepted');

        $result = OrderService::reject($adminId, $orderId, '  Receipt unreadable  ');
        p9Expect(($result['ok'] ?? null) === true, 'reject failed: ' . json_encode($result));

        $order = p9Order($orderId);
        p9Expect((string) $order['status'] === OrderService::STATUS_REJECTED, 'status ' . $order['status']);

        $proof = DB::fetch('SELECT * FROM nv_payment_proofs WHERE id = ?', [$proofId]);
        p9Expect((string) $proof['review_status'] === 'rejected', 'proof status ' . $proof['review_status']);
        p9Expect((string) $proof['rejection_reason'] === 'Receipt unreadable', 'reason not trimmed');

        $detail = OrderService::studentOrder($studentId, $orderId);
        p9Expect(($detail['ok'] ?? null) === true, 'student lost the order');
        p9Expect((bool) $detail['order']['can_submit_proof'] === true, 're-upload not allowed after rejection');

        return 'rejected + re-upload possible';
    });

    p9Check('a paid order can never be rejected or cancelled', function () use ($adminId, &$orderIds) {
        $paidId = $orderIds[0];

        $reject = OrderService::reject($adminId, $paidId, 'Too late');
        p9Expect(($reject['ok'] ?? null) === false, 'paid order rejected');
        p9Expect(in_array($reject['reason'] ?? '', ['already_paid', 'invalid_state'], true), 'reason ' . ($reject['reason'] ?? ''));

        $cancel = OrderService::adminCancel($adminId, $paidId);
        p9Expect(($cancel['ok'] ?? null) === false, 'paid order cancelled');

        return 'immutable money state';
    });

    p9Check('an amount mismatch blocks approval', function () use ($adminId, $studentId, $slugBase, $methodActive, &$courseIds, &$orderIds) {
        $course = p9Course($slugBase . 'mismatch', ['price' => '220.00', 'is_free' => 0]);
        $courseIds[] = $course['id'];

        $created = OrderService::create($studentId, $slugBase . 'mismatch', $methodActive);
        p9Expect(($created['ok'] ?? null) === true, 'order failed');
        $orderId = (int) $created['id'];
        $orderIds[] = $orderId;

        $paymentId = p9PaymentId($orderId);
        p9Proof($orderId, $paymentId, $studentId);
        DB::execute('UPDATE nv_course_orders SET status = ? WHERE id = ?', [OrderService::STATUS_SUBMITTED, $orderId]);
        DB::execute('UPDATE nv_order_payments SET amount = ? WHERE id = ?', ['219.00', $paymentId]);

        $blocked = OrderService::approve($adminId, $orderId);
        p9Expect(($blocked['ok'] ?? null) === false, 'mismatched amount approved');
        p9Expect(($blocked['reason'] ?? '') === 'amount_mismatch', 'reason ' . ($blocked['reason'] ?? ''));
        p9Expect((string) p9Order($orderId)['status'] === OrderService::STATUS_SUBMITTED, 'status changed');

        DB::execute('UPDATE nv_order_payments SET amount = ? WHERE id = ?', ['220.00', $paymentId]);
        $ok = OrderService::approve($adminId, $orderId);
        p9Expect(($ok['ok'] ?? null) === true, 'valid amount rejected');

        return 'amount checked';
    });

    // ---------------------------------------------------------- cancellation

    p9Check('student cancellation only works before review starts', function () use ($studentId, $adminId, $slugBase, $methodActive, &$courseIds, &$orderIds) {
        $course = p9Course($slugBase . 'cancel', ['price' => '90.00', 'is_free' => 0]);
        $courseIds[] = $course['id'];

        $created = OrderService::create($studentId, $slugBase . 'cancel', $methodActive);
        $orderId = (int) ($created['id'] ?? 0);
        $orderIds[] = $orderId;

        $cancel = OrderService::studentCancel($studentId, $orderId);
        p9Expect(($cancel['ok'] ?? null) === true, 'cancel failed');
        p9Expect((string) p9Order($orderId)['status'] === OrderService::STATUS_CANCELLED, 'status');
        p9Expect(
            (string) DB::scalar('SELECT status FROM nv_order_payments WHERE order_id = ?', [$orderId]) === 'cancelled',
            'payment not cancelled'
        );

        $again = OrderService::studentCancel($studentId, $orderId);
        p9Expect(($again['ok'] ?? null) === false, 'second cancel accepted');

        $approve = OrderService::approve($adminId, $orderId);
        p9Expect(($approve['ok'] ?? null) === false, 'cancelled order approved');

        return 'cancelled';
    });

    p9Check('admin can cancel an unpaid order and the audit records it', function () use ($adminId, $studentId, $slugBase, $methodActive, &$courseIds, &$orderIds) {
        $course = p9Course($slugBase . 'admincancel', ['price' => '70.00', 'is_free' => 0]);
        $courseIds[] = $course['id'];

        $created = OrderService::create($studentId, $slugBase . 'admincancel', $methodActive);
        $orderId = (int) ($created['id'] ?? 0);
        $orderIds[] = $orderId;

        $result = OrderService::adminCancel($adminId, $orderId);
        p9Expect(($result['ok'] ?? null) === true, 'admin cancel failed');
        p9Expect((string) p9Order($orderId)['status'] === OrderService::STATUS_CANCELLED, 'status');

        $audit = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_activity_log WHERE action = ? AND target_id = ?',
            [AdminAudit::ORDER_CANCELLED, $orderId]
        );
        p9Expect($audit === 1, 'cancel audit missing');

        return 'cancelled + audited';
    });

    // ------------------------------------------------------------ permissions

    p9Check('a student actor can never approve, even with a session', function () use ($studentId, &$orderIds) {
        $studentRow = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$studentId]);
        $previous = $_SESSION;

        p9Session($studentId, (int) $studentRow['session_version']);

        $result = OrderService::approve($studentId, $orderIds[0]);

        $_SESSION = $previous;

        p9Expect(($result['ok'] ?? null) === false, 'student approved an order');
        p9Expect(($result['reason'] ?? '') === 'forbidden', 'reason ' . ($result['reason'] ?? ''));

        return 'forbidden';
    });

    p9Check('a stale admin session is refused before any write', function () use ($adminId, $studentId, $slugBase, $methodActive, &$courseIds, &$orderIds) {
        $course = p9Course($slugBase . 'stale', ['price' => '60.00', 'is_free' => 0]);
        $courseIds[] = $course['id'];

        $created = OrderService::create($studentId, $slugBase . 'stale', $methodActive);
        $orderId = (int) ($created['id'] ?? 0);
        $orderIds[] = $orderId;

        $previous = $_SESSION;
        p9Session($adminId, 999999);

        $result = OrderService::approve($adminId, $orderId);

        $_SESSION = $previous;

        p9Expect(($result['reason'] ?? '') === 'stale_session', 'reason ' . ($result['reason'] ?? ''));
        p9Expect((string) p9Order($orderId)['status'] === OrderService::STATUS_PENDING, 'stale session wrote');

        return 'stale_session';
    });

    // ---------------------------------------------------------------- lists

    p9Check('student summary counts real orders and active enrollments', function () use ($studentId) {
        $summary = OrderService::studentSummary($studentId);
        p9Expect(($summary['paid'] ?? 0) >= 2, 'paid ' . $summary['paid']);
        p9Expect(($summary['enrolled'] ?? 0) >= 2, 'enrolled ' . $summary['enrolled']);

        return json_encode($summary);
    });

    p9Check('admin pagination filters by status, method and search', function () use ($adminId, $studentId, $emailBase, $slugBase) {
        $all = OrderService::adminPaginate($adminId, ['search' => 'phase9.svc', 'sort' => 'asc']);
        p9Expect(($all['ok'] ?? null) === true, 'admin list failed');
        p9Expect(($all['pagination']['total'] ?? 0) >= 7, 'total ' . ($all['pagination']['total'] ?? '?'));

        $paid = OrderService::adminPaginate($adminId, ['status' => 'paid', 'search' => $emailBase]);
        p9Expect(($paid['pagination']['total'] ?? 0) === 2, 'paid filter total ' . ($paid['pagination']['total'] ?? '?'));

        $rejected = OrderService::adminPaginate($adminId, ['status' => 'rejected', 'search' => $emailBase]);
        p9Expect(($rejected['pagination']['total'] ?? 0) === 1, 'rejected filter');

        $byCourse = OrderService::adminPaginate($adminId, ['search' => $slugBase . 'mismatch']);
        p9Expect(($byCourse['pagination']['total'] ?? 0) === 1, 'course search');

        $byNumber = OrderService::adminPaginate($adminId, ['search' => (string) p9Order($paid['items'][0]['id'])['order_number']]);
        p9Expect(($byNumber['pagination']['total'] ?? 0) >= 1, 'number search');

        return 'filters applied';
    });

    p9Check('admin detail exposes the timeline, proofs and enrollment state', function () use ($adminId, $studentId, &$orderIds, $paidCourse) {
        $result = OrderService::adminOrder($adminId, $orderIds[0]);
        p9Expect(($result['ok'] ?? null) === true, 'detail failed');

        $order = $result['order'];
        p9Expect((string) $order['status'] === OrderService::STATUS_PAID, 'status');
        p9Expect((string) $order['enrollment_status'] === 'active', 'enrollment ' . ($order['enrollment_status'] ?? '?'));
        p9Expect(($order['events'] ?? []) !== [], 'events missing');
        p9Expect(($order['payments'][0]['proofs'] ?? []) !== [], 'proofs missing');

        $student = OrderService::adminOrder($studentId, $orderIds[0]);
        p9Expect(($student['ok'] ?? null) === false, 'student read admin detail');

        return 'detail complete';
    });

    // ------------------------------------------------------ payment methods

    p9Check('admin payment method validation covers required, format and duplicates', function () use ($adminId, $pmBase) {
        $missing = PaymentMethodsService::create($adminId, [
            'slug' => '', 'name_ar' => '', 'is_active' => '1',
        ]);
        p9Expect(($missing['reason'] ?? '') === 'validation', 'empty method accepted');
        p9Expect(isset($missing['errors']['slug'], $missing['errors']['name_ar']), 'expected field errors');

        $format = PaymentMethodsService::create($adminId, [
            'slug' => 'Bad Slug', 'name_ar' => 'اسم', 'is_active' => '1',
        ]);
        p9Expect(($format['errors']['slug'] ?? '') === 'slug_format', 'slug format not validated');

        $created = PaymentMethodsService::create($adminId, [
            'slug' => $pmBase . 'service',
            'name_ar' => 'فودافون كاش',
            'name_en' => 'Vodafone Cash',
            'instructions_ar' => 'اكتب رقم المحفظة هنا.',
            'instructions_en' => 'Write the wallet number here.',
            'details_ar' => 'الرقم يضعه المدير.',
            'details_en' => 'The administrator enters the number.',
            'is_active' => '1',
            'sort_order' => '5',
        ]);
        p9Expect(($created['ok'] ?? null) === true, 'create failed: ' . json_encode($created));

        $taken = PaymentMethodsService::create($adminId, [
            'slug' => $pmBase . 'service', 'name_ar' => 'مكرر', 'is_active' => '1',
        ]);
        p9Expect(($taken['errors']['slug'] ?? '') === 'slug_taken', 'duplicate slug accepted');

        $badSort = PaymentMethodsService::update($adminId, (int) $created['id'], [
            'slug' => $pmBase . 'service', 'name_ar' => 'فودافون كاش',
            'sort_order' => '-3', 'is_active' => '1',
        ]);
        p9Expect(($badSort['errors']['sort_order'] ?? '') === 'invalid_order', 'negative order accepted');

        return 'method #' . $created['id'];
    });

    p9Check('payment method update, no-change and toggle behave', function () use ($adminId, $pmBase) {
        $id = (int) DB::scalar('SELECT id FROM nv_payment_methods WHERE slug = ?', [$pmBase . 'service']);

        $same = PaymentMethodsService::update($adminId, $id, [
            'slug' => $pmBase . 'service',
            'name_ar' => 'فودافون كاش',
            'name_en' => 'Vodafone Cash',
            'instructions_ar' => 'اكتب رقم المحفظة هنا.',
            'instructions_en' => 'Write the wallet number here.',
            'details_ar' => 'الرقم يضعه المدير.',
            'details_en' => 'The administrator enters the number.',
            'sort_order' => '5',
            'is_active' => '1',
        ]);
        p9Expect(($same['ok'] ?? null) === true && ($same['changed'] ?? null) === false, 'no-change not detected');

        $changed = PaymentMethodsService::update($adminId, $id, [
            'slug' => $pmBase . 'service',
            'name_ar' => 'فودافون كاش',
            'name_en' => 'Vodafone Cash',
            'instructions_ar' => 'نص محدث.',
            'instructions_en' => 'Updated text.',
            'details_ar' => 'الرقم يضعه المدير.',
            'details_en' => 'The administrator enters the number.',
            'sort_order' => '5',
            'is_active' => '1',
        ]);
        p9Expect(($changed['ok'] ?? null) === true && ($changed['changed'] ?? null) === true, 'update not applied');

        $off = PaymentMethodsService::setActive($adminId, $id, false);
        p9Expect(($off['ok'] ?? null) === true && ($off['changed'] ?? null) === true, 'deactivate failed');
        p9Expect(
            (string) DB::scalar('SELECT is_active FROM nv_payment_methods WHERE id = ?', [$id]) === '0',
            'active flag not stored'
        );

        $on = PaymentMethodsService::setActive($adminId, $id, true);
        p9Expect(($on['ok'] ?? null) === true, 'reactivate failed');

        return 'updated + toggled';
    });

    p9Check('active options are ordered, active-only and admin-defined', function () use ($methodActive, $methodSort, $methodInactive) {
        $options = PaymentMethodsService::activeOptions();
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $options);

        p9Expect(in_array($methodActive, $ids, true), 'active method missing');
        p9Expect(in_array($methodSort, $ids, true), 'second active method missing');
        p9Expect(!in_array($methodInactive, $ids, true), 'inactive method listed');

        $positionActive = array_search($methodActive, $ids, true);
        $positionSort   = array_search($methodSort, $ids, true);
        p9Expect($positionSort < $positionActive, 'sort order ignored');

        foreach ($options as $option) {
            if ((int) $option['id'] === $methodActive) {
                p9Expect((string) $option['details_ar'] !== '', 'details not provided by the admin row');
                p9Expect((string) $option['provider'] === 'manual', 'provider ' . $option['provider']);
            }
        }

        return count($options) . ' active options';
    });

    p9Check('find reports how many orders used a method', function () use ($adminId, $methodActive, $orderIds) {
        $result = PaymentMethodsService::find($adminId, $methodActive);
        p9Expect(($result['ok'] ?? null) === true, 'find failed');
        p9Expect(($result['method']['used_orders'] ?? 0) >= 1, 'used_orders ' . ($result['method']['used_orders'] ?? '?'));

        return 'used by ' . $result['method']['used_orders'];
    });

    // -------------------------------------------------------- proof serving

    p9Check('proof files are served to the owner and reviewers only', function () use ($adminId, $studentId, $otherId, &$orderIds) {
        $orderId = $orderIds[0];
        $paymentId = p9PaymentId($orderId);

        $relative = 'orders/' . $orderId . '/proofs/' . bin2hex(random_bytes(16)) . '.pdf';
        $absolute = NV_BASE_PATH . '/storage/private/uploads/' . $relative;
        @mkdir(dirname($absolute), 0770, true);
        file_put_contents($absolute, "%PDF-1.4 test");

        DB::execute(
            'INSERT INTO nv_payment_proofs
                (order_id, payment_id, file_path, original_name, mime, size_bytes, uploaded_by, review_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$orderId, $paymentId, $relative, 'receipt.pdf', 'application/pdf', 14, $studentId, 'approved']
        );
        $proofId = DB::lastInsertId();

        p9Expect(OrderService::proofForServing($proofId, $studentId) !== null, 'owner denied');
        p9Expect(OrderService::proofForServing($proofId, $adminId) !== null, 'reviewer denied');
        p9Expect(OrderService::proofForServing($proofId, $otherId) === null, 'other student allowed');
        p9Expect(OrderService::proofForServing($proofId + 99999, $studentId) === null, 'missing proof resolved');

        return 'owner + reviewer';
    });

    // --------------------------------------------------------- translations

    p9Check('both languages define the Phase 9 keys', function () {
        $keys = [
            'admin.nav.orders',
            'admin.nav.payment_methods',
            'admin.orders.title',
            'admin.orders.stats.amount_paid',
            'admin.orders.details.proofs',
            'admin.orders.reject.reason',
            'admin.payment_methods.title',
            'admin.payment_methods.provider_note',
            'student.nav.orders',
            'student.checkout.title',
            'student.checkout.details',
            'student.orders.status.paid',
            'student.orders.proof_upload',
            'student.orders.cancel_confirm',
            'student.errors.amount_mismatch',
            'course_public.buy_now',
            'admin.courses.errors.date_order',
        ];

        foreach (['ar', 'en'] as $code) {
            Lang::load($code);
            Locale::set($code);

            foreach ($keys as $key) {
                p9Expect((string) __($key) !== $key, $code . ' missing ' . $key);
            }
        }

        Locale::set('ar');
        Lang::load('ar');

        return 'ar + en';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    try {
        if ($orderIds !== []) {
            $orderIds = array_values(array_unique(array_filter($orderIds)));

            foreach ($orderIds as $orderId) {
                p9RemovePrivate($orderId);
            }

            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE target_type = ? AND target_id IN (' . $placeholders . ')', array_merge(['order'], $orderIds));
            DB::execute('DELETE FROM nv_course_orders WHERE id IN (' . $placeholders . ')', $orderIds);
        }

        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (?, ?, ?)', [$adminId, $studentId, $otherId]);

        DB::execute('DELETE FROM nv_course_enrollments WHERE user_id IN (?, ?, ?)', [$adminId, $studentId, $otherId]);

        if ($courseIds !== []) {
            $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

            DB::execute('DELETE FROM nv_lesson_progress WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_lessons WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $courseIds);
        }

        DB::execute('DELETE FROM nv_payment_methods WHERE slug LIKE ?', [$pmBase . '%']);

        DB::execute('DELETE FROM nv_users WHERE id IN (?, ?, ?)', [$adminId, $studentId, $otherId]);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'phase9 cleanup: ' . $exception->getMessage() . "\n");
    }
}

$failed = 0;

foreach ($results as $result) {
    echo ($result['ok'] ? 'PASS' : 'FAIL') . '  ' . $result['name'];

    if ($result['detail'] !== '') {
        echo ' — ' . $result['detail'];
    }

    echo "\n";

    if (!$result['ok']) {
        $failed++;
    }
}

echo "\n" . (count($results) - $failed) . '/' . count($results) . " checks passed\n";
exit($failed === 0 ? 0 : 1);
