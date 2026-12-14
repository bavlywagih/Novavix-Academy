<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use App\Services\Payments\PaymentProviderRegistry;
use PDOException;
use RuntimeException;
/**
 * Course orders, manual payment proofs and paid enrollment activation.
 *
 * Money is frozen when the order is created: price, discount and amount are
 * copied from the course row at that moment and never edited afterwards. A
 * student cannot confirm their own payment; only an administrator with
 * orders.review can. Approval and enrollment happen in one transaction, so a
 * paid order can never exist without the enrollment it paid for.
 *
 * Statuses: pending_payment, payment_submitted, under_review, paid, rejected,
 * cancelled, refunded. "refunded" exists for future reconciliation only; there
 * is no fake refund path.
 */
final class OrderService
{
    public const STATUS_PENDING   = 'pending_payment';
    public const STATUS_SUBMITTED = 'payment_submitted';
    public const STATUS_REVIEW    = 'under_review';
    public const STATUS_PAID      = 'paid';
    public const STATUS_REJECTED  = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_REFUNDED  = 'refunded';

    /** @var array<int, string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_SUBMITTED,
        self::STATUS_REVIEW,
        self::STATUS_PAID,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
        self::STATUS_REFUNDED,
    ];

    /** @var array<int, string> Statuses an administrator may approve/reject. */
    private const REVIEWABLE = [self::STATUS_SUBMITTED, self::STATUS_REVIEW];

    /** @var array<int, string> Statuses an administrator may cancel. */
    private const ADMIN_CANCELLABLE = [
        self::STATUS_PENDING,
        self::STATUS_SUBMITTED,
        self::STATUS_REVIEW,
        self::STATUS_REJECTED,
    ];

    /** @var array<int, string> Statuses a student may cancel. */
    private const STUDENT_CANCELLABLE = [self::STATUS_PENDING, self::STATUS_REJECTED];

    private const MAX_REASON = 500;
    private const MIN_REASON = 3;
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;
    private const MAX_SEARCH = 100;

    /**
     * Whether the order schema exists. The runtime database is kept at the
     * last approved migration, so every entry point must degrade instead of
     * querying missing tables.
     */
    public static function available(): bool
    {
        return Schema::hasAnyTable(
            'nv_course_orders',
            'nv_order_payments',
            'nv_payment_proofs',
            'nv_payment_methods',
            'nv_order_events'
        );
    }

    /** @return array<string, mixed> */
    private static function unavailable(): array
    {
        return ['ok' => false, 'reason' => 'unavailable'];
    }

    /** Coupon columns arrived with migration 018; keep runtime compatible. */
    private static function supportsCoupons(): bool
    {
        return Schema::hasColumn('nv_course_orders', 'coupon_id')
            && Schema::hasColumn('nv_course_orders', 'coupon_discount')
            && Schema::hasTable('nv_coupon_redemptions');
    }

    /** Provider tracking columns arrived with migration 018. */
    private static function supportsProviders(): bool
    {
        return Schema::hasColumn('nv_order_payments', 'provider_status')
            && Schema::hasColumn('nv_order_payments', 'provider_transaction_id')
            && Schema::hasTable('nv_payment_provider_events');
    }

    // ---------------------------------------------------------------------
    // Student side
    // ---------------------------------------------------------------------

    /**
     * Create an order with frozen pricing and one pending manual payment row.
     *
     * @return array<string, mixed>
     */
    public static function create(int $userId, string $slug, int $methodId, string $couponCode = ''): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($userId <= 0) {
            return self::failure('forbidden');
        }

        $slug = strtolower(trim($slug));

        if ($slug === '' || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            return self::failure('not_found');
        }

        if ($methodId <= 0) {
            return self::failure('method_required');
        }

        $courseResult = AdminCourses::publicBySlug($slug);

        if (($courseResult['ok'] ?? false) !== true) {
            return self::failure('not_found');
        }

        $course = (array) $courseResult['course'];

        if ((bool) $course['is_free']) {
            return self::failure('free_course');
        }

        $blocked = CoursePricing::checkoutBlockReason($course, true);

        if ($blocked !== null) {
            return self::failure($blocked);
        }

        $pricing = CoursePricing::effective($course);

        if ($pricing['amount'] === null || (float) $pricing['amount'] <= 0) {
            return self::failure('price_missing');
        }

        $method = Database::fetch(
            'SELECT * FROM nv_payment_methods WHERE id = ? AND is_active = 1 LIMIT 1',
            [$methodId]
        );

        if ($method === null
            || !PaymentProviderRegistry::isAvailable((string) $method['provider'])
        ) {
            return self::failure('method_unavailable');
        }

        $couponCode = strtoupper(trim($couponCode));

        if ($couponCode !== '' && (!CouponService::available() || !self::supportsCoupons())) {
            return self::failure('coupon_unavailable');
        }

        $courseId = (int) $course['id'];
        $title    = (string) $course['title_ar'];

        try {
            return Database::transaction(static function () use (
                $userId,
                $courseId,
                $slug,
                $title,
                $pricing,
                $method,
                $couponCode
            ): array {
                // A student who already owns the course must never be charged
                // again. The unique enrollment row makes this a conflict; we
                // lock it here so a concurrent approval cannot race us.
                $enrollment = Database::fetch(
                    'SELECT status FROM nv_course_enrollments
                     WHERE user_id = ? AND course_id = ?
                     LIMIT 1 FOR UPDATE',
                    [$userId, $courseId]
                );

                if ($enrollment !== null && in_array((string) $enrollment['status'], [
                    StudentLearning::ENROLLMENT_ACTIVE,
                    StudentLearning::ENROLLMENT_COMPLETED,
                ], true)) {
                    return self::failure('already_enrolled');
                }

                // One open order per student/course. The generated open_key
                // enforces this even under concurrent requests.
                $existing = Database::fetch(
                    'SELECT id, order_number, status FROM nv_course_orders
                     WHERE user_id = ? AND course_id = ?
                       AND status IN (?, ?, ?)
                     LIMIT 1',
                    [
                        $userId,
                        $courseId,
                        self::STATUS_PENDING,
                        self::STATUS_SUBMITTED,
                        self::STATUS_REVIEW,
                    ]
                );

                if ($existing !== null) {
                    return [
                        'ok'           => true,
                        'already'      => true,
                        'id'           => (int) $existing['id'],
                        'order_number' => (string) $existing['order_number'],
                        'status'       => (string) $existing['status'],
                    ];
                }

                $baseAmount = (string) $pricing['amount'];
                $amount     = $baseAmount;
                $price      = (string) $pricing['price'];
                $discount   = $pricing['discount_active'] ? (string) $pricing['discount'] : null;
                $currency   = CoursePricing::currency();
                $couponId       = null;
                $couponCodeSnap = null;
                $couponDiscount = '0.00';

                if ($couponCode !== '') {
                    $coupon = CouponService::preview(
                        $couponCode,
                        $userId,
                        $courseId,
                        $baseAmount,
                        true
                    );

                    if (($coupon['ok'] ?? false) !== true) {
                        // Keep the "unknown code" case distinguishable from a
                        // missing course/slug that also reports not_found.
                        if ((string) ($coupon['reason'] ?? '') === 'not_found') {
                            $coupon['reason'] = 'coupon_not_found';
                        }

                        return $coupon;
                    }

                    $couponId       = (int) $coupon['coupon_id'];
                    $couponCodeSnap = (string) $coupon['code'];
                    $couponDiscount = (string) $coupon['discount'];
                    $amount         = (string) $coupon['total'];
                }

                $number   = '';
                $affected = 0;

                // A duplicate key is normally the one-open-order index; when it
                // is instead a rare order_number collision, retry with a fresh
                // number instead of surfacing a server error.
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    $number = self::newOrderNumber();

                    try {
                        if (self::supportsCoupons()) {
                            $affected = Database::execute(
                                'INSERT INTO nv_course_orders
                                    (order_number, user_id, course_id, payment_method_id,
                                     coupon_id, coupon_code, price, discount_price, coupon_discount,
                                     amount, currency, status)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                                [
                                    $number,
                                    $userId,
                                    $courseId,
                                    (int) $method['id'],
                                    $couponId,
                                    $couponCodeSnap,
                                    $price,
                                    $discount,
                                    $couponDiscount,
                                    $amount,
                                    $currency,
                                    self::STATUS_PENDING,
                                ]
                            );
                        } else {
                            $affected = Database::execute(
                                'INSERT INTO nv_course_orders
                                    (order_number, user_id, course_id, payment_method_id,
                                     price, discount_price, amount, currency, status)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                                [
                                    $number,
                                    $userId,
                                    $courseId,
                                    (int) $method['id'],
                                    $price,
                                    $discount,
                                    $amount,
                                    $currency,
                                    self::STATUS_PENDING,
                                ]
                            );
                        }

                        break;
                    } catch (PDOException $exception) {
                        if (!self::isDuplicateKey($exception)) {
                            throw $exception;
                        }

                        $row = Database::fetch(
                            'SELECT id, order_number, status FROM nv_course_orders
                             WHERE user_id = ? AND course_id = ?
                               AND status IN (?, ?, ?)
                             LIMIT 1',
                            [
                                $userId,
                                $courseId,
                                self::STATUS_PENDING,
                                self::STATUS_SUBMITTED,
                                self::STATUS_REVIEW,
                            ]
                        );

                        if ($row !== null) {
                            return [
                                'ok'           => true,
                                'already'      => true,
                                'id'           => (int) $row['id'],
                                'order_number' => (string) $row['order_number'],
                                'status'       => (string) $row['status'],
                            ];
                        }
                    }
                }

                if ($affected !== 1) {
                    throw new RuntimeException('Order creation affected an unexpected row count.');
                }

                $orderId = Database::lastInsertId();

                Database::execute(
                    'INSERT INTO nv_order_payments
                        (order_id, payment_method_id, provider,
                         method_name_ar, method_name_en, instructions_ar,
                         details_ar, amount, currency, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $orderId,
                        (int) $method['id'],
                        (string) $method['provider'],
                        (string) $method['name_ar'],
                        '',
                        $method['instructions_ar'],
                        $method['details_ar'],
                        $amount,
                        $currency,
                        'pending',
                    ]
                );

                if ($couponId !== null && $couponCodeSnap !== null) {
                    CouponService::redeem(
                        $couponId,
                        $orderId,
                        $userId,
                        $couponCodeSnap,
                        $couponDiscount,
                        $currency
                    );
                }

                self::addEvent(
                    $orderId,
                    $userId,
                    'created',
                    null,
                    self::STATUS_PENDING,
                    $title
                );

                AdminAudit::record(
                    $userId,
                    AdminAudit::ORDER_CREATED,
                    $orderId,
                    [
                        'course_id' => $courseId,
                        'amount'    => $amount,
                        'currency'  => $currency,
                    ]
                );

                return [
                    'ok'            => true,
                    'already'       => false,
                    'id'            => $orderId,
                    'order_number'  => $number,
                    'status'        => self::STATUS_PENDING,
                    'coupon'        => $couponId !== null,
                    'coupon_discount' => $couponDiscount,
                    'total'         => $amount,
                    'provider'      => (string) $method['provider'],
                ];
            });
        } catch (\Throwable $exception) {
            Logger::error('orders.create_failed', [
                'user_id' => $userId,
                'course'  => $slug,
                'message' => $exception->getMessage(),
            ]);

            return self::failure('server');
        }
    }

    /**
     * Attach a manual receipt and move the order into review.
     *
     * @param array<string, mixed> $file One entry of $_FILES.
     * @return array<string, mixed>
     */
    public static function submitProof(int $userId, int $orderId, array $file): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($userId <= 0 || $orderId <= 0) {
            return self::failure('not_found');
        }

        $order = Database::fetch(
            'SELECT id, user_id, course_id, payment_method_id, amount, currency, status
             FROM nv_course_orders WHERE id = ? LIMIT 1',
            [$orderId]
        );

        if ($order === null || (int) $order['user_id'] !== $userId) {
            return self::failure('not_found');
        }

        if (!in_array((string) $order['status'], [self::STATUS_PENDING, self::STATUS_REJECTED], true)) {
            return self::failure('invalid_state');
        }

        $stored = PaymentProofStorage::store($orderId, $file);

        if (($stored['ok'] ?? false) !== true) {
            return self::failure('proof_' . (string) ($stored['error'] ?? 'invalid'));
        }

        $path = (string) ($stored['file']['path'] ?? '');
        $mime = (string) ($stored['file']['mime'] ?? '');
        $size = (int) ($stored['file']['size'] ?? 0);
        $name = (string) ($stored['file']['original_name'] ?? '');

        try {
            $result = Database::transaction(static function () use (
                $userId,
                $orderId,
                $path,
                $mime,
                $size,
                $name
            ): array {
                $locked = Database::fetch(
                    'SELECT id, user_id, course_id, payment_method_id, amount, currency, status
                     FROM nv_course_orders WHERE id = ? FOR UPDATE',
                    [$orderId]
                );

                if ($locked === null || (int) $locked['user_id'] !== $userId) {
                    return self::failure('not_found');
                }

                $from = (string) $locked['status'];

                if (!in_array($from, [self::STATUS_PENDING, self::STATUS_REJECTED], true)) {
                    return self::failure('invalid_state');
                }

                // Resubmitting a rejected order makes it open again and would
                // collide with a newer open order for the same course. Fail
                // with a typed conflict instead of a 500 from the unique key.
                $otherOpen = Database::fetch(
                    'SELECT id FROM nv_course_orders
                     WHERE user_id = ? AND course_id = ? AND id <> ?
                       AND status IN (?, ?, ?)
                     LIMIT 1',
                    [
                        $userId,
                        (int) $locked['course_id'],
                        $orderId,
                        self::STATUS_PENDING,
                        self::STATUS_SUBMITTED,
                        self::STATUS_REVIEW,
                    ]
                );

                if ($otherOpen !== null) {
                    return self::failure('already_open');
                }

                // Reuse the pending payment row; after a rejection start a new
                // attempt so the old evidence and decision stay untouched.
                $payment = null;

                if ($from === self::STATUS_PENDING) {
                    $payment = Database::fetch(
                        "SELECT * FROM nv_order_payments
                         WHERE order_id = ? AND status = 'pending'
                         ORDER BY id DESC LIMIT 1",
                        [$orderId]
                    );
                }

                if ($payment === null) {
                    $methodId = $locked['payment_method_id'] === null
                        ? null
                        : (int) $locked['payment_method_id'];
                    $method = $methodId === null ? null : Database::fetch(
                        'SELECT * FROM nv_payment_methods WHERE id = ? LIMIT 1',
                        [$methodId]
                    );

                    $methodNameAr = $method === null ? '' : (string) $method['name_ar'];

                    Database::execute(
                        'INSERT INTO nv_order_payments
                            (order_id, payment_method_id, provider,
                             method_name_ar, method_name_en, instructions_ar,
                             details_ar, amount, currency, status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            $orderId,
                            $methodId,
                            'manual',
                            $methodNameAr,
                            '',
                            $method['instructions_ar'] ?? null,
                            $method['details_ar'] ?? null,
                            (string) $locked['amount'],
                            (string) $locked['currency'],
                            'pending',
                        ]
                    );
                } else {
                    $methodId = $payment['payment_method_id'] === null
                        ? null
                        : (int) $payment['payment_method_id'];
                }

                $paymentId = Database::lastInsertId();

                if ($payment !== null) {
                    $paymentId = (int) $payment['id'];
                    Database::execute(
                        "UPDATE nv_order_payments
                         SET status = 'submitted', submitted_at = NOW()
                         WHERE id = ? AND status = 'pending'",
                        [$paymentId]
                    );
                }

                Database::execute(
                    'INSERT INTO nv_payment_proofs
                        (order_id, payment_id, file_path, original_name, mime,
                         size_bytes, uploaded_by, review_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$orderId, $paymentId, $path, $name, $mime, $size, $userId, 'pending']
                );

                $proofId = (int) Database::lastInsertId();

                Database::execute(
                    'UPDATE nv_course_orders
                     SET status = ?, reviewed_at = NULL, reviewed_by = NULL
                     WHERE id = ?',
                    [self::STATUS_SUBMITTED, $orderId]
                );

                self::addEvent(
                    $orderId,
                    $userId,
                    $from === self::STATUS_REJECTED ? 'proof_resubmitted' : 'proof_submitted',
                    $from,
                    self::STATUS_SUBMITTED,
                    null
                );

                AdminAudit::record(
                    $userId,
                    AdminAudit::ORDER_PROOF_SUBMITTED,
                    $orderId,
                    [
                        'payment_id' => $paymentId,
                        'mime'       => $mime,
                    ]
                );

                return [
                    'ok'         => true,
                    'id'         => $orderId,
                    'payment_id' => $paymentId,
                    'proof_id'   => $proofId,
                    'proof_name' => $name,
                    'status'     => self::STATUS_SUBMITTED,
                ];
            });
        } catch (\Throwable $exception) {
            PaymentProofStorage::delete($path);

            Logger::error('orders.proof_failed', [
                'order_id' => $orderId,
                'message'  => $exception->getMessage(),
            ]);

            return self::failure('server');
        }

        if (($result['ok'] ?? false) !== true) {
            PaymentProofStorage::delete($path);
        }

        return $result;
    }

    /**
     * Student cancellation, allowed only before review starts.
     *
     * @return array<string, mixed>
     */
    public static function studentCancel(int $userId, int $orderId): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($userId <= 0 || $orderId <= 0) {
            return self::failure('not_found');
        }

        return Database::transaction(static function () use ($userId, $orderId): array {
            $order = Database::fetch(
                'SELECT id, user_id, status FROM nv_course_orders WHERE id = ? FOR UPDATE',
                [$orderId]
            );

            if ($order === null || (int) $order['user_id'] !== $userId) {
                return self::failure('not_found');
            }

            $from = (string) $order['status'];

            if (!in_array($from, self::STUDENT_CANCELLABLE, true)) {
                return self::failure('invalid_state');
            }

            Database::execute(
                'UPDATE nv_course_orders
                 SET status = ?, cancelled_at = NOW()
                 WHERE id = ?',
                [self::STATUS_CANCELLED, $orderId]
            );

            Database::execute(
                "UPDATE nv_order_payments SET status = 'cancelled'
                 WHERE order_id = ? AND status IN ('pending', 'submitted')",
                [$orderId]
            );

            CouponService::releaseForOrder($orderId);

            self::addEvent($orderId, $userId, 'cancelled', $from, self::STATUS_CANCELLED, null);

            return ['ok' => true, 'status' => self::STATUS_CANCELLED];
        });
    }

    /**
     * The one open order for a student/course pair, if any.
     *
     * @return array<string, mixed>|null
     */
    public static function openOrder(int $userId, int $courseId): ?array
    {
        if (!self::available()) {
            return null;
        }

        if ($userId <= 0 || $courseId <= 0) {
            return null;
        }

        $row = Database::fetch(
            'SELECT id, order_number, status FROM nv_course_orders
             WHERE user_id = ? AND course_id = ? AND status IN (?, ?, ?)
             LIMIT 1',
            [
                $userId,
                $courseId,
                self::STATUS_PENDING,
                self::STATUS_SUBMITTED,
                self::STATUS_REVIEW,
            ]
        );

        return $row === null ? null : [
            'id'           => (int) $row['id'],
            'order_number' => (string) $row['order_number'],
            'status'       => (string) $row['status'],
        ];
    }

    /**
     * Orders belonging to the signed-in student.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function studentOrders(int $userId, array $filters = []): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($userId <= 0) {
            return self::failure('forbidden');
        }

        $page    = self::positiveInt($filters['page'] ?? null, 1);
        $perPage = self::DEFAULT_PER_PAGE;

        $where = ['o.user_id = ?'];
        $params = [$userId];

        $status = is_scalar($filters['status'] ?? null) ? strtolower(trim((string) $filters['status'])) : '';

        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[] = 'o.status = ?';
            $params[] = $status;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $total = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_course_orders o ' . $whereSql,
            $params
        );

        $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page   = $pages > 0 ? min($page, $pages) : 1;
        $offset = ($page - 1) * $perPage;

        $rows = $total > 0 ? Database::fetchAll(
            'SELECT o.*, c.slug AS course_slug, c.title_ar,
                    pm.name_ar AS method_name_ar
             FROM nv_course_orders o
             INNER JOIN nv_courses c ON c.id = o.course_id
             LEFT JOIN nv_payment_methods pm ON pm.id = o.payment_method_id
             ' . $whereSql . '
             ORDER BY o.created_at DESC, o.id DESC
             LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $params
        ) : [];

        return [
            'ok'         => true,
            'items'      => array_map([self::class, 'publicOrder'], $rows),
            'pagination' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'pages'    => $pages,
            ],
            'summary'    => self::studentSummary($userId),
        ];
    }

    /**
     * One order with everything the owning student may see.
     *
     * @return array<string, mixed>
     */
    public static function studentOrder(int $userId, int $orderId): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($userId <= 0 || $orderId <= 0) {
            return self::failure('not_found');
        }

        $order = self::fetchOrder($orderId);

        if ($order === null || (int) $order['user_id'] !== $userId) {
            return self::failure('not_found');
        }

        $pricing = self::orderPayload($order, false);

        $pricing['payments'] = self::paymentsFor($orderId, false);
        $pricing['events']   = self::eventsFor($orderId);
        $pricing['enrollment_status'] = self::enrollmentStatus(
            (int) $order['user_id'],
            (int) $order['course_id']
        );
        $pricing['can_submit_proof'] = in_array((string) $order['status'], [
            self::STATUS_PENDING,
            self::STATUS_REJECTED,
        ], true);
        $pricing['can_cancel'] = in_array((string) $order['status'], self::STUDENT_CANCELLABLE, true);

        return ['ok' => true, 'order' => $pricing];
    }

    /**
     * Counters shown on the student dashboard. Only real rows are counted.
     *
     * @return array{pending: int, review: int, paid: int, enrolled: int}
     */
    public static function studentSummary(int $userId): array
    {
        $empty = ['pending' => 0, 'review' => 0, 'paid' => 0, 'enrolled' => 0];

        if (!self::available() || $userId <= 0) {
            return $empty;
        }

        $row = Database::fetch(
            'SELECT
                COALESCE(SUM(o.status = ?), 0) AS pending,
                COALESCE(SUM(o.status IN (?, ?)), 0) AS review,
                COALESCE(SUM(o.status = ?), 0) AS paid
             FROM nv_course_orders o
             WHERE o.user_id = ?',
            [
                self::STATUS_PENDING,
                self::STATUS_SUBMITTED,
                self::STATUS_REVIEW,
                self::STATUS_PAID,
                $userId,
            ]
        );

        $enrolled = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments
             WHERE user_id = ? AND status IN (?, ?)',
            [$userId, StudentLearning::ENROLLMENT_ACTIVE, StudentLearning::ENROLLMENT_COMPLETED]
        );

        return [
            'pending'  => (int) ($row['pending'] ?? 0),
            'review'   => (int) ($row['review'] ?? 0),
            'paid'     => (int) ($row['paid'] ?? 0),
            'enrolled' => $enrolled,
        ];
    }

    // ---------------------------------------------------------------------
    // Admin side
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function adminPaginate(int $actorUserId, array $filters = []): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        $auth = self::authorizeAdmin($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $page    = self::positiveInt($filters['page'] ?? null, 1);
        $perPage = min(self::MAX_PER_PAGE, self::positiveInt(
            $filters['per_page'] ?? null,
            self::DEFAULT_PER_PAGE
        ));

        $search = is_scalar($filters['search'] ?? null)
            ? mb_substr(trim((string) $filters['search']), 0, self::MAX_SEARCH)
            : '';
        $status = is_scalar($filters['status'] ?? null)
            ? strtolower(trim((string) $filters['status']))
            : '';
        $method = self::positiveInt($filters['method'] ?? null, 0);
        $sort   = is_scalar($filters['sort'] ?? null)
            ? strtolower(trim((string) $filters['sort']))
            : 'desc';

        $where  = [];
        $params = [];

        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where[] = '(o.order_number LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ?
                OR u.email LIKE ? OR c.title_ar LIKE ?)';
            for ($i = 0; $i < 5; $i++) {
                $params[] = $like;
            }
        }

        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[] = 'o.status = ?';
            $params[] = $status;
        }

        if ($method > 0) {
            $where[] = 'o.payment_method_id = ?';
            $params[] = $method;
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $orderSql = $sort === 'asc'
            ? 'o.created_at ASC, o.id ASC'
            : 'o.created_at DESC, o.id DESC';

        $total = (int) Database::scalar(
            'SELECT COUNT(*)
             FROM nv_course_orders o
             INNER JOIN nv_users u ON u.id = o.user_id
             INNER JOIN nv_courses c ON c.id = o.course_id
             ' . $whereSql,
            $params
        );

        $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page   = $pages > 0 ? min($page, $pages) : 1;
        $offset = ($page - 1) * $perPage;

        $rows = $total > 0 ? Database::fetchAll(
            'SELECT o.*, u.first_name, u.last_name, u.email,
                    c.slug AS course_slug, c.title_ar,
                    pm.name_ar AS method_name_ar,
                    (SELECT COUNT(*) FROM nv_payment_proofs pp
                     WHERE pp.order_id = o.id) AS proof_count
             FROM nv_course_orders o
             INNER JOIN nv_users u ON u.id = o.user_id
             INNER JOIN nv_courses c ON c.id = o.course_id
             LEFT JOIN nv_payment_methods pm ON pm.id = o.payment_method_id
             ' . $whereSql . '
             ORDER BY ' . $orderSql . '
             LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $params
        ) : [];

        return [
            'ok'         => true,
            'items'      => array_map([self::class, 'adminOrderRow'], $rows),
            'pagination' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'pages'    => $pages,
            ],
            'summary'    => self::adminSummary($whereSql, $params),
            'methods'    => PaymentMethodsService::activeOptions(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function adminOrder(int $actorUserId, int $orderId): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        $auth = self::authorizeAdmin($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $order = self::fetchOrder($orderId);

        if ($order === null) {
            return self::failure('not_found');
        }

        $payload = self::orderPayload($order, true);
        $payload['payments'] = self::paymentsFor($orderId, true);
        $payload['events']   = self::eventsFor($orderId);
        $payload['enrollment_status'] = self::enrollmentStatus(
            (int) $order['user_id'],
            (int) $order['course_id']
        );
        $payload['can_approve'] = in_array((string) $order['status'], self::REVIEWABLE, true);
        $payload['can_reject']  = in_array((string) $order['status'], self::REVIEWABLE, true);
        $payload['can_cancel']  = in_array((string) $order['status'], self::ADMIN_CANCELLABLE, true);

        return ['ok' => true, 'order' => $payload];
    }

    /**
     * Approve one submitted manual payment: mark it paid, activate the
     * enrollment and write the audit row in the same transaction.
     *
     * @return array<string, mixed>
     */
    public static function approve(int $actorUserId, int $orderId): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($orderId <= 0) {
            return self::failure('not_found');
        }

        try {
            $result = Database::transaction(static function () use ($actorUserId, $orderId): array {
                $auth = self::authorizeAdminWrite($actorUserId);

                if (($auth['ok'] ?? false) !== true) {
                    return $auth;
                }

                $order = Database::fetch(
                    'SELECT * FROM nv_course_orders WHERE id = ? FOR UPDATE',
                    [$orderId]
                );

                if ($order === null) {
                    return self::failure('not_found');
                }

                $from = (string) $order['status'];

                if ($from === self::STATUS_PAID) {
                    return self::failure('already_paid');
                }

                if (!in_array($from, self::REVIEWABLE, true)) {
                    return self::failure('invalid_state');
                }

                $payment = Database::fetch(
                    "SELECT * FROM nv_order_payments
                     WHERE order_id = ? AND status IN ('submitted', 'pending')
                     ORDER BY id DESC LIMIT 1
                     FOR UPDATE",
                    [$orderId]
                );

                if ($payment === null) {
                    return self::failure('no_payment');
                }

                $proof = Database::fetch(
                    "SELECT id FROM nv_payment_proofs
                     WHERE order_id = ? AND payment_id = ? AND review_status = 'pending'
                     ORDER BY id DESC LIMIT 1",
                    [$orderId, (int) $payment['id']]
                );

                if ($proof === null) {
                    return self::failure('no_proof');
                }

                // The amount must still match the frozen order snapshot.
                if (self::money($payment['amount'] ?? null) !== self::money($order['amount'] ?? null)
                    || strtoupper((string) $payment['currency']) !== strtoupper((string) $order['currency'])
                ) {
                    return self::failure('amount_mismatch');
                }

                Database::execute(
                    "UPDATE nv_order_payments
                     SET status = 'paid', reviewed_at = NOW(), reviewed_by = ?
                     WHERE id = ?",
                    [$actorUserId, (int) $payment['id']]
                );

                Database::execute(
                    "UPDATE nv_payment_proofs
                     SET review_status = 'approved', reviewed_at = NOW(), reviewed_by = ?
                     WHERE id = ?",
                    [$actorUserId, (int) $proof['id']]
                );

                Database::execute(
                    'UPDATE nv_course_orders
                     SET status = ?, paid_at = NOW(), reviewed_at = NOW(), reviewed_by = ?
                     WHERE id = ?',
                    [self::STATUS_PAID, $actorUserId, $orderId]
                );

                // Approval and access are one unit. Never downgrade a
                // completed enrollment back to active.
                $enrollmentId = self::activateEnrollment(
                    (int) $order['user_id'],
                    (int) $order['course_id']
                );

                if (Schema::hasColumn('nv_course_orders', 'enrollment_id')) {
                    Database::execute(
                        'UPDATE nv_course_orders SET enrollment_id = ? WHERE id = ?',
                        [$enrollmentId, $orderId]
                    );
                }

                CouponService::markUsed($orderId);

                self::addEvent(
                    $orderId,
                    $actorUserId,
                    'approved',
                    $from,
                    self::STATUS_PAID,
                    null
                );

                AdminAudit::record(
                    $actorUserId,
                    AdminAudit::ORDER_APPROVED,
                    $orderId,
                    [
                        'from_status' => $from,
                        'to_status'   => self::STATUS_PAID,
                        'amount'      => (string) $order['amount'],
                        'currency'    => (string) $order['currency'],
                    ]
                );

                return ['ok' => true, 'status' => self::STATUS_PAID, 'changed' => true];
            });

            if (($result['ok'] ?? false) === true) {
                self::growthAfterPurchase($orderId);
            }

            return $result;
        } catch (\Throwable $exception) {
            Logger::error('orders.approve_failed', [
                'order_id' => $orderId,
                'actor_id' => $actorUserId,
                'message'  => $exception->getMessage(),
            ]);

            return self::failure('server');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function reject(int $actorUserId, int $orderId, string $reason): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($orderId <= 0) {
            return self::failure('not_found');
        }

        $reason = self::cleanReason($reason);

        if ($reason === null) {
            return self::failure('reason_required');
        }

        try {
            return Database::transaction(static function () use (
                $actorUserId,
                $orderId,
                $reason
            ): array {
                $auth = self::authorizeAdminWrite($actorUserId);

                if (($auth['ok'] ?? false) !== true) {
                    return $auth;
                }

                $order = Database::fetch(
                    'SELECT * FROM nv_course_orders WHERE id = ? FOR UPDATE',
                    [$orderId]
                );

                if ($order === null) {
                    return self::failure('not_found');
                }

                $from = (string) $order['status'];

                if (!in_array($from, self::REVIEWABLE, true)) {
                    return self::failure('invalid_state');
                }

                $payment = Database::fetch(
                    "SELECT * FROM nv_order_payments
                     WHERE order_id = ? AND status IN ('submitted', 'pending')
                     ORDER BY id DESC LIMIT 1
                     FOR UPDATE",
                    [$orderId]
                );

                if ($payment !== null) {
                    Database::execute(
                        "UPDATE nv_order_payments
                         SET status = 'rejected', reviewed_at = NOW(), reviewed_by = ?
                         WHERE id = ?",
                        [$actorUserId, (int) $payment['id']]
                    );

                    Database::execute(
                        "UPDATE nv_payment_proofs
                         SET review_status = 'rejected', reviewed_at = NOW(), reviewed_by = ?,
                             rejection_reason = ?
                         WHERE order_id = ? AND payment_id = ? AND review_status = 'pending'",
                        [$actorUserId, $reason, $orderId, (int) $payment['id']]
                    );
                }

                Database::execute(
                    'UPDATE nv_course_orders
                     SET status = ?, reviewed_at = NOW(), reviewed_by = ?
                     WHERE id = ?',
                    [self::STATUS_REJECTED, $actorUserId, $orderId]
                );

                self::addEvent(
                    $orderId,
                    $actorUserId,
                    'rejected',
                    $from,
                    self::STATUS_REJECTED,
                    $reason
                );

                AdminAudit::record(
                    $actorUserId,
                    AdminAudit::ORDER_REJECTED,
                    $orderId,
                    [
                        'from_status' => $from,
                        'to_status'   => self::STATUS_REJECTED,
                        'reason'      => $reason,
                    ]
                );

                return ['ok' => true, 'status' => self::STATUS_REJECTED, 'changed' => true];
            });
        } catch (\Throwable $exception) {
            Logger::error('orders.reject_failed', [
                'order_id' => $orderId,
                'actor_id' => $actorUserId,
                'message'  => $exception->getMessage(),
            ]);

            return self::failure('server');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function adminCancel(int $actorUserId, int $orderId): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($orderId <= 0) {
            return self::failure('not_found');
        }

        try {
            return Database::transaction(static function () use ($actorUserId, $orderId): array {
                $auth = self::authorizeAdminWrite($actorUserId);

                if (($auth['ok'] ?? false) !== true) {
                    return $auth;
                }

                $order = Database::fetch(
                    'SELECT * FROM nv_course_orders WHERE id = ? FOR UPDATE',
                    [$orderId]
                );

                if ($order === null) {
                    return self::failure('not_found');
                }

                $from = (string) $order['status'];

                if (!in_array($from, self::ADMIN_CANCELLABLE, true)) {
                    return self::failure('invalid_state');
                }

                Database::execute(
                    'UPDATE nv_course_orders
                     SET status = ?, cancelled_at = NOW(), reviewed_at = NOW(), reviewed_by = ?
                     WHERE id = ?',
                    [self::STATUS_CANCELLED, $actorUserId, $orderId]
                );

                Database::execute(
                    "UPDATE nv_order_payments SET status = 'cancelled'
                     WHERE order_id = ? AND status IN ('pending', 'submitted')",
                    [$orderId]
                );

                CouponService::releaseForOrder($orderId);

                self::addEvent($orderId, $actorUserId, 'cancelled', $from, self::STATUS_CANCELLED, null);

                AdminAudit::record(
                    $actorUserId,
                    AdminAudit::ORDER_CANCELLED,
                    $orderId,
                    [
                        'from_status' => $from,
                        'to_status'   => self::STATUS_CANCELLED,
                        'amount'      => (string) $order['amount'],
                        'currency'    => (string) $order['currency'],
                    ]
                );

                return ['ok' => true, 'status' => self::STATUS_CANCELLED, 'changed' => true];
            });
        } catch (\Throwable $exception) {
            Logger::error('orders.cancel_failed', [
                'order_id' => $orderId,
                'actor_id' => $actorUserId,
                'message'  => $exception->getMessage(),
            ]);

            return self::failure('server');
        }
    }

    /**
     * Ask the configured provider to begin a payment for an order that was
     * created with an online method. The order and amount already exist; this
     * call only stores the provider reference.
     *
     * @return array<string, mixed>
     */
    public static function startProvider(int $orderId): array
    {
        if (!self::available() || $orderId <= 0) {
            return self::failure('not_found');
        }

        if (!self::supportsProviders()) {
            return self::failure('provider_unavailable');
        }

        $order = Database::fetch('SELECT * FROM nv_course_orders WHERE id = ? LIMIT 1', [$orderId]);

        if ($order === null) {
            return self::failure('not_found');
        }

        $payment = Database::fetch(
            'SELECT * FROM nv_order_payments WHERE order_id = ? ORDER BY id DESC LIMIT 1',
            [$orderId]
        );

        if ($payment === null) {
            return self::failure('no_payment');
        }

        $provider = (string) $payment['provider'];

        if ($provider === 'manual') {
            return self::failure('manual_method');
        }

        $adapter = PaymentProviderRegistry::adapter($provider);

        if ($adapter === null || !$adapter->isConfigured()) {
            return self::failure('provider_unavailable');
        }

        $started = $adapter->start($order, $payment, url('student/orders/' . $orderId));

        if (($started['ok'] ?? false) !== true) {
            return self::failure((string) ($started['reason'] ?? 'provider_unavailable'));
        }

        $reference = (string) ($started['provider_reference'] ?? '');

        Database::execute(
            "UPDATE nv_order_payments
             SET external_reference = ?, provider_status = 'initiated', initiated_at = NOW()
             WHERE id = ?",
            [$reference !== '' ? $reference : null, (int) $payment['id']]
        );

        self::addEvent($orderId, null, 'provider_initiated', null, null, $provider);

        return [
            'ok'                 => true,
            'provider'           => $provider,
            'provider_reference' => $reference,
            'redirect_url'       => $started['redirect_url'] ?? null,
        ];
    }

    /**
     * Apply one already-verified provider callback. The event id is unique per
     * provider, the payment row is locked, and the amount/currency must match
     * the frozen order. A paid order is never paid twice.
     *
     * @param array<string, mixed> $callback Result of PaymentProvider::verifyCallback().
     * @return array<string, mixed>
     */
    public static function handleProviderCallback(string $provider, array $callback, string $rawPayload = ''): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if (!self::supportsProviders()) {
            return self::failure('provider_unavailable');
        }

        $provider = strtolower(trim($provider));

        if (!in_array($provider, PaymentProviderRegistry::callbackNames(), true)) {
            return self::failure('unknown_provider');
        }

        if (($callback['ok'] ?? false) !== true || ($callback['signature_valid'] ?? false) !== true) {
            return self::failure((string) ($callback['reason'] ?? 'invalid_signature'));
        }

        $eventId      = (string) ($callback['event_id'] ?? '');
        $orderNumber  = (string) ($callback['order_number'] ?? '');
        $transactionId = (string) ($callback['provider_transaction_id'] ?? '');
        $status       = strtolower((string) ($callback['status'] ?? ''));
        $amount       = self::money($callback['amount'] ?? null);
        $currency     = strtoupper((string) ($callback['currency'] ?? ''));

        if ($eventId === '' || $orderNumber === '' || $transactionId === '' || $amount === null) {
            return self::failure('invalid_payload');
        }

        if (!in_array($status, ['paid', 'failed', 'pending'], true)) {
            return self::failure('invalid_status');
        }

        $payloadJson = $rawPayload !== ''
            ? $rawPayload
            : (string) json_encode($callback['payload'] ?? [], JSON_UNESCAPED_UNICODE);

        try {
            Database::execute(
                'INSERT INTO nv_payment_provider_events
                    (provider, event_id, event_type, payload, signature_valid, processed)
                 VALUES (?, ?, ?, ?, 1, 0)',
                [$provider, $eventId, 'callback', mb_substr($payloadJson, 0, 60000)]
            );
        } catch (PDOException $exception) {
            if (self::isDuplicateKey($exception)) {
                $seen = Database::fetch(
                    'SELECT id, order_id, processed FROM nv_payment_provider_events
                     WHERE provider = ? AND event_id = ? LIMIT 1',
                    [$provider, $eventId]
                );

                return [
                    'ok'        => true,
                    'already'   => true,
                    'processed' => (int) ($seen['processed'] ?? 0) === 1,
                    'order_id'  => $seen === null ? null : (int) $seen['order_id'],
                    'status'    => 'duplicate',
                ];
            }

            throw $exception;
        }

        $eventRowId = (int) Database::lastInsertId();

        try {
            $result = Database::transaction(static function () use (
                $provider,
                $eventRowId,
                $orderNumber,
                $transactionId,
                $status,
                $amount,
                $currency
            ): array {
                $order = Database::fetch(
                    'SELECT * FROM nv_course_orders WHERE order_number = ? FOR UPDATE',
                    [$orderNumber]
                );

                if ($order === null) {
                    return self::failure('not_found');
                }

                $orderId = (int) $order['id'];

                $payment = Database::fetch(
                    'SELECT * FROM nv_order_payments
                     WHERE order_id = ? AND provider = ?
                     ORDER BY id DESC LIMIT 1
                     FOR UPDATE',
                    [$orderId, $provider]
                );

                if ($payment === null) {
                    return self::failure('no_payment');
                }

                Database::execute(
                    'UPDATE nv_payment_provider_events SET order_id = ?, payment_id = ? WHERE id = ?',
                    [$orderId, (int) $payment['id'], $eventRowId]
                );

                if (self::money($payment['amount'] ?? null) !== $amount
                    || strtoupper((string) $payment['currency']) !== $currency
                    || self::money($order['amount'] ?? null) !== $amount
                    || strtoupper((string) $order['currency']) !== $currency
                ) {
                    return self::failure('amount_mismatch');
                }

                $other = Database::scalar(
                    'SELECT COUNT(*) FROM nv_order_payments
                     WHERE provider_transaction_id = ? AND id <> ?',
                    [$transactionId, (int) $payment['id']]
                );

                if ((int) $other > 0) {
                    return self::failure('transaction_reused');
                }

                if ($status === 'pending') {
                    Database::execute(
                        "UPDATE nv_order_payments
                         SET provider_status = 'pending', provider_transaction_id = ?
                         WHERE id = ?",
                        [$transactionId, (int) $payment['id']]
                    );

                    Database::execute(
                        'UPDATE nv_payment_provider_events SET processed = 1, processed_at = NOW() WHERE id = ?',
                        [$eventRowId]
                    );

                    return ['ok' => true, 'status' => 'pending', 'order_id' => $orderId];
                }

                if ($status === 'failed') {
                    Database::execute(
                        "UPDATE nv_order_payments
                         SET status = 'failed', provider_status = 'failed',
                             provider_transaction_id = ?, failure_reason = ?, completed_at = NOW()
                         WHERE id = ?",
                        [$transactionId, 'provider_reported_failure', (int) $payment['id']]
                    );

                    self::addEvent($orderId, null, 'provider_failed', (string) $order['status'], null, $provider);

                    Database::execute(
                        'UPDATE nv_payment_provider_events SET processed = 1, processed_at = NOW() WHERE id = ?',
                        [$eventRowId]
                    );

                    return ['ok' => true, 'status' => 'failed', 'order_id' => $orderId];
                }

                if ((string) $order['status'] === self::STATUS_PAID
                    || (string) $payment['status'] === 'paid'
                ) {
                    Database::execute(
                        'UPDATE nv_payment_provider_events SET processed = 1, processed_at = NOW() WHERE id = ?',
                        [$eventRowId]
                    );

                    return [
                        'ok'       => true,
                        'status'   => self::STATUS_PAID,
                        'order_id' => $orderId,
                        'already'  => true,
                    ];
                }

                if (!in_array((string) $order['status'], [
                    self::STATUS_PENDING,
                    self::STATUS_SUBMITTED,
                    self::STATUS_REVIEW,
                ], true)) {
                    return self::failure('invalid_state');
                }

                Database::execute(
                    "UPDATE nv_order_payments
                     SET status = 'paid', provider_status = 'paid',
                         provider_transaction_id = ?, external_reference = ?, completed_at = NOW()
                     WHERE id = ?",
                    [$transactionId, $transactionId, (int) $payment['id']]
                );

                Database::execute(
                    'UPDATE nv_course_orders
                     SET status = ?, paid_at = NOW(), reviewed_at = NOW()
                     WHERE id = ?',
                    [self::STATUS_PAID, $orderId]
                );

                $enrollmentId = self::activateEnrollment(
                    (int) $order['user_id'],
                    (int) $order['course_id']
                );

                if (Schema::hasColumn('nv_course_orders', 'enrollment_id')) {
                    Database::execute(
                        'UPDATE nv_course_orders SET enrollment_id = ? WHERE id = ?',
                        [$enrollmentId, $orderId]
                    );
                }

                CouponService::markUsed($orderId);

                self::addEvent(
                    $orderId,
                    null,
                    'approved',
                    (string) $order['status'],
                    self::STATUS_PAID,
                    $provider
                );

                Database::execute(
                    'UPDATE nv_payment_provider_events SET processed = 1, processed_at = NOW() WHERE id = ?',
                    [$eventRowId]
                );

                return ['ok' => true, 'status' => self::STATUS_PAID, 'order_id' => $orderId];
            });
        } catch (\Throwable $exception) {
            Logger::error('orders.provider_callback_failed', [
                'provider' => $provider,
                'event_id' => $eventId,
                'message'  => $exception->getMessage(),
            ]);

            return self::failure('server');
        }

        if (($result['ok'] ?? false) === true
            && ($result['status'] ?? '') === self::STATUS_PAID
            && isset($result['order_id'])
        ) {
            self::growthAfterPurchase((int) $result['order_id']);
        }

        return $result;
    }

    /**
     * Test-only: produce a correctly signed mock callback for the student's
     * own mock order. The mock adapter is disabled in production and its
     * callbacks never represent real money; this exists so the full callback
     * path can be exercised without a provider.
     *
     * @return array<string, mixed>
     */
    public static function simulateMockPayment(int $userId, int $orderId, string $status = 'paid'): array
    {
        $mock = new \App\Services\Payments\MockPaymentProvider();

        if (!$mock->isConfigured() || !self::supportsProviders()) {
            return self::failure('mock_disabled');
        }

        $order = Database::fetch(
            'SELECT id, user_id, order_number, amount, currency, status
             FROM nv_course_orders WHERE id = ? LIMIT 1',
            [$orderId]
        );

        if ($order === null || (int) $order['user_id'] !== $userId) {
            return self::failure('not_found');
        }

        $payment = Database::fetch(
            "SELECT id, provider FROM nv_order_payments
             WHERE order_id = ? AND provider = 'mock'
             ORDER BY id DESC LIMIT 1",
            [$orderId]
        );

        if ($payment === null) {
            return self::failure('no_payment');
        }

        if (!in_array($status, ['paid', 'failed', 'pending'], true)) {
            return self::failure('invalid_status');
        }

        $payload = [
            'event_id'     => 'mock-' . bin2hex(random_bytes(8)),
            'order_number' => (string) $order['order_number'],
            'transaction_id' => 'MOCK-TX-' . strtoupper(bin2hex(random_bytes(6))),
            'status'       => $status,
            'amount'       => self::money($order['amount']),
            'currency'     => strtoupper((string) $order['currency']),
        ];

        $body = (string) json_encode($payload);
        $signature = hash_hmac('sha256', $body, $mock::secret());

        $verified = $mock->verifyCallback(
            ['x-novavix-signature' => $signature],
            $body
        );

        return self::handleProviderCallback('mock', $verified, $body);
    }

    /**
     * Resolve a receipt for streaming. Owners and order reviewers only.
     *
     * @return array{path: string, mime: string, name: string}|null
     */
    public static function proofForServing(int $proofId, int $userId): ?array
    {
        if (!self::available() || $proofId <= 0 || $userId <= 0) {
            return null;
        }

        $row = Database::fetch(
            'SELECT p.file_path, p.mime, p.original_name, o.user_id
             FROM nv_payment_proofs p
             INNER JOIN nv_course_orders o ON o.id = p.order_id
             WHERE p.id = ?',
            [$proofId]
        );

        if ($row === null) {
            return null;
        }

        $owner = (int) $row['user_id'] === $userId;
        $admin = false;

        if (!$owner) {
            $actor = AdminPolicy::actor($userId);
            $admin = $actor !== null
                && AdminPolicy::canReviewOrders($actor, AdminPolicy::permissions($actor));
        }

        if (!$owner && !$admin) {
            return null;
        }

        $absolute = PaymentProofStorage::absolutePath((string) $row['file_path']);

        if ($absolute === null) {
            return null;
        }

        return [
            'path' => $absolute,
            'mime' => (string) $row['mime'],
            'name' => (string) $row['original_name'],
        ];
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    private static function fetchOrder(int $orderId): ?array
    {
        if ($orderId <= 0) {
            return null;
        }

        return Database::fetch(
            'SELECT o.*, u.first_name, u.last_name, u.email,
                    c.slug AS course_slug, c.title_ar,
                    c.image_path, c.discount_starts_at, c.discount_ends_at,
                    pm.name_ar AS method_name_ar
             FROM nv_course_orders o
             INNER JOIN nv_users u ON u.id = o.user_id
             INNER JOIN nv_courses c ON c.id = o.course_id
             LEFT JOIN nv_payment_methods pm ON pm.id = o.payment_method_id
             WHERE o.id = ?',
            [$orderId]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function orderPayload(array $row, bool $admin): array
    {
        $courseTitle = (string) ($row['title_ar'] ?? '');

        $payload = [
            'id'           => (int) $row['id'],
            'number'       => (string) $row['order_number'],
            'status'       => (string) $row['status'],
            'status_label' => self::statusLabel((string) $row['status']),
            'price'        => self::money($row['price'] ?? null),
            'discount_price' => $row['discount_price'] === null ? null : self::money($row['discount_price']),
            'amount'       => self::money($row['amount'] ?? null),
            'currency'     => (string) $row['currency'],
            'amount_display' => CoursePricing::format(self::money($row['amount'] ?? null)),
            'method_name'  => (string) ($row['method_name_ar'] ?? ''),
            'course'       => [
                'id'      => (int) $row['course_id'],
                'slug'    => (string) ($row['course_slug'] ?? ''),
                'title'   => $courseTitle,
                'url'     => url('courses/' . (string) ($row['course_slug'] ?? '')),
            ],
            'created_at'   => (string) $row['created_at'],
            'updated_at'   => (string) $row['updated_at'],
            'paid_at'      => $row['paid_at'],
            'reviewed_at'  => $row['reviewed_at'],
            'cancelled_at' => $row['cancelled_at'],
            'coupon'       => [
                'code'     => isset($row['coupon_code']) && $row['coupon_code'] !== null
                    ? (string) $row['coupon_code']
                    : null,
                'discount' => isset($row['coupon_discount']) && $row['coupon_discount'] !== null
                    ? self::money($row['coupon_discount'])
                    : null,
                'discount_display' => isset($row['coupon_discount']) && $row['coupon_discount'] !== null
                    ? CoursePricing::format(self::money($row['coupon_discount']))
                    : null,
            ],
        ];

        if ($admin) {
            $first = trim((string) ($row['first_name'] ?? ''));
            $last  = trim((string) ($row['last_name'] ?? ''));
            $name  = trim($first . ' ' . $last);

            $payload['student'] = [
                'id'    => (int) $row['user_id'],
                'name'  => $name === '' ? (string) ($row['email'] ?? '') : $name,
                'email' => (string) ($row['email'] ?? ''),
            ];
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function publicOrder(array $row): array
    {
        $payload = self::orderPayload($row, false);
        $payload['url'] = url('student/orders/' . (int) $row['id']);

        return $payload;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function adminOrderRow(array $row): array
    {
        $payload = self::orderPayload($row, true);
        $payload['url'] = url('admin/orders/' . (int) $row['id']);
        $payload['proof_count'] = (int) ($row['proof_count'] ?? 0);

        return $payload;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function paymentsFor(int $orderId, bool $admin): array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM nv_order_payments WHERE order_id = ? ORDER BY id ASC',
            [$orderId]
        );

        $proofs = Database::fetchAll(
            'SELECT id, payment_id, file_path, original_name, mime, size_bytes,
                    review_status, reviewed_at, rejection_reason, created_at
             FROM nv_payment_proofs WHERE order_id = ? ORDER BY id ASC',
            [$orderId]
        );

        $byPayment = [];

        foreach ($proofs as $proof) {
            $byPayment[(int) $proof['payment_id']][] = [
                'id'              => (int) $proof['id'],
                'name'            => (string) $proof['original_name'],
                'mime'            => (string) $proof['mime'],
                'size'            => (int) $proof['size_bytes'],
                'review_status'   => (string) $proof['review_status'],
                'rejection_reason' => $proof['rejection_reason'],
                'created_at'      => (string) $proof['created_at'],
                'url'             => url('media/order-proof/' . (int) $proof['id']),
            ];
        }

        $items = [];

        foreach ($rows as $payment) {
            $items[] = [
                'id'            => (int) $payment['id'],
                'provider'      => (string) $payment['provider'],
                'status'        => (string) $payment['status'],
                'amount'        => self::money($payment['amount'] ?? null),
                'currency'      => (string) $payment['currency'],
                'method_name'   => (string) ($payment['method_name_ar'] ?? ''),
                'instructions'  => (string) ($payment['instructions_ar'] ?? ''),
                'details'       => (string) ($payment['details_ar'] ?? ''),
                'external_reference' => $admin ? $payment['external_reference'] : null,
                'provider_transaction_id' => $admin ? ($payment['provider_transaction_id'] ?? null) : null,
                'provider_status' => $admin ? (string) ($payment['provider_status'] ?? '') : null,
                'failure_reason'  => $admin ? ($payment['failure_reason'] ?? null) : null,
                'initiated_at'    => $admin ? ($payment['initiated_at'] ?? null) : null,
                'completed_at'    => $admin ? ($payment['completed_at'] ?? null) : null,
                'submitted_at'  => $payment['submitted_at'],
                'reviewed_at'   => $payment['reviewed_at'],
                'created_at'    => (string) $payment['created_at'],
                'proofs'        => $byPayment[(int) $payment['id']] ?? [],
            ];
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function eventsFor(int $orderId): array
    {
        $rows = Database::fetchAll(
            'SELECT event, from_status, to_status, note, created_at
             FROM nv_order_events WHERE order_id = ? ORDER BY id ASC',
            [$orderId]
        );

        return array_map(static fn (array $row): array => [
            'event'       => (string) $row['event'],
            'from_status' => $row['from_status'],
            'to_status'   => $row['to_status'],
            'note'        => $row['note'],
            'created_at'  => (string) $row['created_at'],
        ], $rows);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function adminSummary(string $whereSql, array $params): array
    {
        $row = Database::fetch(
            'SELECT
                COUNT(*) AS total,
                COALESCE(SUM(o.status = ?), 0) AS pending,
                COALESCE(SUM(o.status IN (?, ?)), 0) AS review,
                COALESCE(SUM(o.status = ?), 0) AS paid,
                COALESCE(SUM(o.status = ?), 0) AS rejected,
                COALESCE(SUM(o.status = ?), 0) AS cancelled,
                COALESCE(SUM(CASE WHEN o.status = ? THEN o.amount ELSE 0 END), 0) AS amount_paid,
                COALESCE(SUM(CASE WHEN o.status IN (?, ?) THEN o.amount ELSE 0 END), 0) AS amount_review
             FROM nv_course_orders o
             INNER JOIN nv_users u ON u.id = o.user_id
             INNER JOIN nv_courses c ON c.id = o.course_id
             ' . $whereSql,
            array_merge([
                self::STATUS_PENDING,
                self::STATUS_SUBMITTED,
                self::STATUS_REVIEW,
                self::STATUS_PAID,
                self::STATUS_REJECTED,
                self::STATUS_CANCELLED,
                self::STATUS_PAID,
                self::STATUS_SUBMITTED,
                self::STATUS_REVIEW,
            ], $params)
        );

        return [
            'total'        => (int) ($row['total'] ?? 0),
            'pending'      => (int) ($row['pending'] ?? 0),
            'review'       => (int) ($row['review'] ?? 0),
            'paid'         => (int) ($row['paid'] ?? 0),
            'rejected'     => (int) ($row['rejected'] ?? 0),
            'cancelled'    => (int) ($row['cancelled'] ?? 0),
            'amount_paid'   => self::money($row['amount_paid'] ?? 0),
            'amount_review' => self::money($row['amount_review'] ?? 0),
            'amount_paid_display'   => CoursePricing::format(self::money($row['amount_paid'] ?? 0)),
            'amount_review_display' => CoursePricing::format(self::money($row['amount_review'] ?? 0)),
        ];
    }

    private static function enrollmentStatus(int $userId, int $courseId): string
    {
        $status = Database::scalar(
            'SELECT status FROM nv_course_enrollments WHERE user_id = ? AND course_id = ? LIMIT 1',
            [$userId, $courseId]
        );

        return is_string($status) ? $status : 'none';
    }

    /**
     * Create or reactivate the paid enrollment and return its id. A completed
     * enrollment is never downgraded.
     */
    private static function activateEnrollment(int $userId, int $courseId): int
    {
        Database::execute(
            "INSERT INTO nv_course_enrollments
                (user_id, course_id, status, source, last_activity_at)
             VALUES (?, ?, ?, 'purchase', NULL)
             ON DUPLICATE KEY UPDATE
                status = IF(status = 'completed', 'completed', VALUES(status)),
                source = VALUES(source),
                updated_at = NOW()",
            [$userId, $courseId, StudentLearning::ENROLLMENT_ACTIVE]
        );

        $id = Database::scalar(
            'SELECT id FROM nv_course_enrollments WHERE user_id = ? AND course_id = ? LIMIT 1',
            [$userId, $courseId]
        );

        return is_numeric($id) ? (int) $id : 0;
    }

    private static function addEvent(
        int $orderId,
        ?int $actorUserId,
        string $event,
        ?string $from,
        ?string $to,
        ?string $note
    ): void {
        Database::execute(
            'INSERT INTO nv_order_events
                (order_id, actor_user_id, event, from_status, to_status, note)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$orderId, $actorUserId, $event, $from, $to, $note]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function authorizeAdmin(int $actorUserId): array
    {
        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $actor = AdminPolicy::actor($actorUserId);

        if ($actor === null) {
            return self::failure('forbidden');
        }

        $permissions = AdminPolicy::permissions($actor);

        if (!AdminPolicy::canReviewOrders($actor, $permissions)) {
            return self::failure('forbidden');
        }

        return ['ok' => true, 'actor' => $actor, 'permissions' => $permissions];
    }

    /**
     * Locked, transactional authorization for approving/rejecting/cancelling.
     *
     * @return array<string, mixed>
     */
    private static function authorizeAdminWrite(int $actorUserId): array
    {
        $context = AdminPolicy::lockWriteContext($actorUserId);

        if ($context['actor'] === null || $context['actor_role'] === null) {
            return self::failure('forbidden');
        }

        $sessionVersion = self::sessionVersion();

        if ($sessionVersion === null
            || $sessionVersion !== (int) $context['actor']['session_version']
        ) {
            return self::failure('stale_session');
        }

        if (!AdminPolicy::canReviewOrders($context['actor'], $context['permissions'])) {
            return self::failure('forbidden');
        }

        return ['ok' => true];
    }

    private static function newOrderNumber(): string
    {
        try {
            $random = strtoupper(bin2hex(random_bytes(4)));
        } catch (\Throwable $exception) {
            $random = strtoupper(substr(sha1(uniqid('', true)), 0, 8));
        }

        return 'NV-' . gmdate('Ymd') . '-' . $random;
    }

    public static function statusLabel(string $status): string
    {
        return (string) __('student.orders.status.' . $status);
    }


    /**
     * @param mixed $value
     */
    public static function money($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @param mixed $value
     */
    private static function positiveInt($value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $parsed = (int) $value;

            return $parsed > 0 ? $parsed : $default;
        }

        return $default;
    }

    private static function cleanReason(string $reason): ?string
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        $reason = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $reason);

        if (mb_strlen($reason) < self::MIN_REASON || mb_strlen($reason) > self::MAX_REASON) {
            return null;
        }

        return $reason;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private static function isDuplicateKey(PDOException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $exception->getCode() === '23000' || $driverCode === 1062;
    }

    private static function sessionVersion(): ?int
    {
        if (!isset($_SESSION)
            || !is_array($_SESSION)
            || !array_key_exists('auth_session_version', $_SESSION)
        ) {
            return null;
        }

        $version = $_SESSION['auth_session_version'];

        return is_int($version) && $version > 0 ? $version : null;
    }

    /**
     * @return array{ok: false, reason: string}
     */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }

    /**
     * Post-approval growth hooks. Runs outside the payment transaction so a
     * notification or badge failure can never roll the approval back.
     */
    private static function growthAfterPurchase(int $orderId): void
    {
        try {
            $order = Database::fetch(
                'SELECT user_id, course_id FROM nv_course_orders WHERE id = ?',
                [$orderId]
            );
        } catch (\Throwable $exception) {
            return;
        }

        if ($order === null) {
            return;
        }

        $userId   = (int) $order['user_id'];
        $courseId = (int) $order['course_id'];

        if ($userId <= 0 || $courseId <= 0) {
            return;
        }

        try {
            $course = Database::fetch('SELECT slug, title_ar FROM nv_courses WHERE id = ?', [$courseId]);
        } catch (\Throwable $exception) {
            $course = null;
        }

        $title = '';
        $slug  = '';

        if ($course !== null) {
            $title = (string) ($course['title_ar'] ?? '');
            $slug  = (string) ($course['slug'] ?? '');
        }

        Notifications::notify(
            $userId,
            'enrollment',
            'phase14.notifications.enrollment_title',
            ['course' => $title],
            'phase14.notifications.enrollment_body',
            [],
            $slug !== '' ? url('courses/' . $slug) : '',
            'enrollment.' . $courseId
        );

        Achievements::evaluate($userId);
    }
}
