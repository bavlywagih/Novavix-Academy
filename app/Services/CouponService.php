<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Server-side coupon validation, redemption and administration.
 *
 * The browser only ever sends a coupon code. Every amount, scope check, usage
 * limit and date window is recomputed here against the locked database row.
 * A redemption row reserves a use while the order is open; cancelling the
 * order releases it, and the row itself stays as history.
 */
final class CouponService
{
    public const TYPE_PERCENT = 'percent';
    public const TYPE_FIXED   = 'fixed';

    public const SCOPE_ALL        = 'all';
    public const SCOPE_COURSES    = 'courses';
    public const SCOPE_CATEGORIES = 'categories';

    public const STATUS_RESERVED = 'reserved';
    public const STATUS_USED     = 'used';
    public const STATUS_RELEASED = 'released';

    private const MAX_CODE = 40;
    private const MAX_SEARCH = 100;
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;

    public static function available(): bool
    {
        return Schema::hasTable('nv_coupons')
            && Schema::hasTable('nv_coupon_courses')
            && Schema::hasTable('nv_coupon_categories')
            && Schema::hasTable('nv_coupon_redemptions')
            && Schema::hasColumn('nv_course_orders', 'coupon_id');
    }

    /** @return array{ok: false, reason: string} */
    private static function unavailable(): array
    {
        return ['ok' => false, 'reason' => 'unavailable'];
    }

    /** @return array{ok: false, reason: string} */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }

    // ---------------------------------------------------------------------
    // Checkout
    // ---------------------------------------------------------------------

    /**
     * Validate a code for one student/course and compute the final amount.
     * Does not consume a use. Pass $lock = true only inside the order
     * transaction, where the coupon row must be held until commit.
     *
     * @return array<string, mixed>
     */
    public static function preview(
        string $code,
        int $userId,
        int $courseId,
        string $amount,
        bool $lock = false
    ): array {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($userId <= 0 || $courseId <= 0) {
            return self::failure('not_found');
        }

        $code = self::normalizeCode($code);

        if ($code === '') {
            return self::failure('invalid_code');
        }

        $amount = self::money($amount);

        if ($amount === null || (float) $amount <= 0) {
            return self::failure('invalid_amount');
        }

        $coupon = Database::fetch(
            'SELECT * FROM nv_coupons WHERE code = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
            [$code]
        );

        if ($coupon === null) {
            return self::failure('not_found');
        }

        $reason = self::validate($coupon, $userId, $courseId, $amount, $lock);

        if ($reason !== null) {
            return self::failure($reason);
        }

        $discount = self::discountFor($coupon, $amount);

        if ($discount === null) {
            return self::failure('discount_exceeds_amount');
        }

        $final = self::subtract($amount, $discount);

        if ($final === null) {
            return self::failure('discount_exceeds_amount');
        }

        return [
            'ok'             => true,
            'coupon_id'      => (int) $coupon['id'],
            'code'           => (string) $coupon['code'],
            'discount_type'  => (string) $coupon['discount_type'],
            'discount_value' => self::money($coupon['discount_value']),
            'discount'       => $discount,
            'amount'         => $amount,
            'total'          => $final,
            'currency'       => CoursePricing::currency(),
        ];
    }

    /**
     * Reserve one coupon use for an order. Call inside the order transaction
     * after the coupon row was locked by preview() and after the order row
     * exists. A unique index on order_id makes a second row impossible.
     */
    public static function redeem(
        int $couponId,
        int $orderId,
        int $userId,
        string $code,
        string $discount,
        string $currency
    ): void {
        Database::execute(
            'INSERT INTO nv_coupon_redemptions
                (coupon_id, order_id, user_id, code, discount_amount, currency, status)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$couponId, $orderId, $userId, $code, $discount, $currency, self::STATUS_RESERVED]
        );
    }

    /**
     * Confirm a reserved redemption once its order is paid. The row is kept so
     * usage history and per-student limits stay correct.
     */
    public static function markUsed(int $orderId): void
    {
        if (!self::available()) {
            return;
        }

        Database::execute(
            "UPDATE nv_coupon_redemptions
             SET status = ?
             WHERE order_id = ? AND status = ?",
            [self::STATUS_USED, $orderId, self::STATUS_RESERVED]
        );
    }

    /**
     * Release a reservation when an unpaid order is cancelled. Paid orders
     * never release: the discount was granted.
     */
    public static function releaseForOrder(int $orderId): void
    {
        if (!self::available() || $orderId <= 0) {
            return;
        }

        Database::execute(
            "UPDATE nv_coupon_redemptions
             SET status = ?, released_at = NOW()
             WHERE order_id = ? AND status = ?",
            [self::STATUS_RELEASED, $orderId, self::STATUS_RESERVED]
        );
    }

    /**
     * @param array<string, mixed> $coupon
     */
    private static function validate(
        array $coupon,
        int $userId,
        int $courseId,
        string $amount,
        bool $lock
    ): ?string {
        if ((int) $coupon['is_active'] !== 1) {
            return 'inactive';
        }

        $now = time();
        $starts = self::timestamp($coupon['starts_at'] ?? null);
        $ends   = self::timestamp($coupon['ends_at'] ?? null);

        if ($starts !== null && $starts > $now) {
            return 'not_started';
        }

        if ($ends !== null && $ends < $now) {
            return 'expired';
        }

        $maxUses = $coupon['max_uses'] === null ? null : (int) $coupon['max_uses'];

        if ($maxUses !== null && $maxUses > 0) {
            $used = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_coupon_redemptions
                 WHERE coupon_id = ? AND status IN (?, ?)',
                [(int) $coupon['id'], self::STATUS_RESERVED, self::STATUS_USED]
            );

            if ($used >= $maxUses) {
                return 'exhausted';
            }
        }

        $perStudent = $coupon['max_uses_per_student'] === null
            ? null
            : (int) $coupon['max_uses_per_student'];

        if ($perStudent !== null && $perStudent > 0) {
            $usedByStudent = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_coupon_redemptions
                 WHERE coupon_id = ? AND user_id = ? AND status IN (?, ?)',
                [(int) $coupon['id'], $userId, self::STATUS_RESERVED, self::STATUS_USED]
            );

            if ($usedByStudent >= $perStudent) {
                return 'per_student_limit';
            }
        }

        $minimum = self::money($coupon['min_order_amount'] ?? null);

        if ($minimum !== null && (float) $amount < (float) $minimum) {
            return 'min_order';
        }

        $scope = (string) $coupon['scope'];

        if ($scope === self::SCOPE_COURSES) {
            $applies = Database::scalar(
                'SELECT COUNT(*) FROM nv_coupon_courses WHERE coupon_id = ? AND course_id = ?',
                [(int) $coupon['id'], $courseId]
            );

            if ((int) $applies === 0) {
                return 'not_applicable';
            }
        } elseif ($scope === self::SCOPE_CATEGORIES) {
            $applies = Database::scalar(
                'SELECT COUNT(*) FROM nv_coupon_categories cc
                 INNER JOIN nv_course_category l ON l.category_id = cc.category_id
                 WHERE cc.coupon_id = ? AND l.course_id = ?',
                [(int) $coupon['id'], $courseId]
            );

            if ((int) $applies === 0) {
                return 'not_applicable';
            }
        } elseif ($scope !== self::SCOPE_ALL) {
            return 'not_applicable';
        }

        if (self::discountFor($coupon, $amount) === null) {
            return 'discount_exceeds_amount';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $coupon
     */
    private static function discountFor(array $coupon, string $amount): ?string
    {
        $value = self::money($coupon['discount_value'] ?? null);

        if ($value === null || (float) $value <= 0) {
            return null;
        }

        $type = (string) $coupon['discount_type'];
        $discount = $type === self::TYPE_PERCENT
            ? round((float) $amount * (float) $value / 100, 2, PHP_ROUND_HALF_UP)
            : (float) $value;

        if (!is_finite($discount) || $discount <= 0) {
            return null;
        }

        // A coupon may not turn a paid course into a zero-value order.
        if ($discount >= (float) $amount) {
            return null;
        }

        return number_format($discount, 2, '.', '');
    }

    private static function subtract(string $amount, string $discount): ?string
    {
        $final = round((float) $amount - (float) $discount, 2, PHP_ROUND_HALF_UP);

        if (!is_finite($final) || $final <= 0) {
            return null;
        }

        return number_format($final, 2, '.', '');
    }

    // ---------------------------------------------------------------------
    // Administration
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function adminList(int $actorUserId, array $filters = []): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        $auth = self::authorize($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $page    = self::positiveInt($filters['page'] ?? null, 1);
        $perPage = min(self::MAX_PER_PAGE, self::positiveInt($filters['per_page'] ?? null, self::DEFAULT_PER_PAGE));
        $search  = is_scalar($filters['search'] ?? null)
            ? mb_substr(trim((string) $filters['search']), 0, self::MAX_SEARCH)
            : '';
        $status  = is_scalar($filters['status'] ?? null) ? strtolower(trim((string) $filters['status'])) : '';

        $where  = [];
        $params = [];

        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where[] = '(c.code LIKE ? OR c.name_ar LIKE ?)';
            $params[] = $like;
            $params[] = $like;
        }

        if ($status === 'active' || $status === 'inactive') {
            $where[] = 'c.is_active = ?';
            $params[] = $status === 'active' ? 1 : 0;
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $total = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_coupons c ' . $whereSql,
            $params
        );

        $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page   = $pages > 0 ? min($page, $pages) : 1;
        $offset = ($page - 1) * $perPage;

        $rows = $total > 0 ? Database::fetchAll(
            'SELECT c.*,
                (SELECT COUNT(*) FROM nv_coupon_redemptions r
                 WHERE r.coupon_id = c.id AND r.status IN (?, ?)) AS used_count,
                (SELECT COUNT(*) FROM nv_coupon_redemptions r
                 WHERE r.coupon_id = c.id AND r.status = ?) AS reserved_count
             FROM nv_coupons c
             ' . $whereSql . '
             ORDER BY c.created_at DESC, c.id DESC
             LIMIT ' . $perPage . ' OFFSET ' . $offset,
            array_merge([self::STATUS_RESERVED, self::STATUS_USED, self::STATUS_RESERVED], $params)
        ) : [];

        return [
            'ok'         => true,
            'items'      => array_map([self::class, 'adminRow'], $rows),
            'pagination' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'pages'    => $pages,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function adminFind(int $actorUserId, int $couponId): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        $auth = self::authorize($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        if ($couponId <= 0) {
            return self::failure('not_found');
        }

        $row = Database::fetch('SELECT * FROM nv_coupons WHERE id = ?', [$couponId]);

        if ($row === null) {
            return self::failure('not_found');
        }

        $row['used_count'] = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_coupon_redemptions
             WHERE coupon_id = ? AND status IN (?, ?)',
            [$couponId, self::STATUS_RESERVED, self::STATUS_USED]
        );

        $item = self::adminRow($row);
        $item['course_ids']     = self::courseIds($couponId);
        $item['category_ids']   = self::categoryIds($couponId);
        $item['redemptions']    = self::redemptions($couponId);

        return ['ok' => true, 'coupon' => $item];
    }

    /** @param array<string, mixed> $input */
    public static function create(int $actorUserId, array $input): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        $normalized = self::normalize($input);

        if (($normalized['ok'] ?? false) !== true) {
            return $normalized;
        }

        $values = $normalized['values'];

        return Database::transaction(static function () use ($actorUserId, $values): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $exists = Database::scalar('SELECT COUNT(*) FROM nv_coupons WHERE code = ?', [$values['code']]);

            if ((int) $exists > 0) {
                return self::validation(['code' => 'code_taken']);
            }

            Database::execute(
                'INSERT INTO nv_coupons
                    (code, name_ar, description_ar,
                     discount_type, discount_value, starts_at, ends_at,
                     max_uses, max_uses_per_student, min_order_amount, scope,
                     is_active, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $values['code'], $values['name_ar'], $values['description_ar'],
                    $values['discount_type'], $values['discount_value'],
                    $values['starts_at'], $values['ends_at'],
                    $values['max_uses'], $values['max_uses_per_student'],
                    $values['min_order_amount'], $values['scope'],
                    $values['is_active'] ? 1 : 0, $actorUserId, $actorUserId,
                ]
            );

            $couponId = Database::lastInsertId();

            self::syncScope($couponId, $values);

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COUPON_CREATED,
                $couponId,
                ['fields' => self::auditFields($values)]
            );

            return ['ok' => true, 'id' => $couponId, 'changed' => true];
        });
    }

    /** @param array<string, mixed> $input */
    public static function update(int $actorUserId, int $couponId, array $input): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($couponId <= 0) {
            return self::failure('not_found');
        }

        $normalized = self::normalize($input);

        if (($normalized['ok'] ?? false) !== true) {
            return $normalized;
        }

        $values = $normalized['values'];

        return Database::transaction(static function () use ($actorUserId, $couponId, $values): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $current = Database::fetch('SELECT * FROM nv_coupons WHERE id = ? FOR UPDATE', [$couponId]);

            if ($current === null) {
                return self::failure('not_found');
            }

            $taken = Database::scalar(
                'SELECT COUNT(*) FROM nv_coupons WHERE code = ? AND id <> ?',
                [$values['code'], $couponId]
            );

            if ((int) $taken > 0) {
                return self::validation(['code' => 'code_taken']);
            }

            $changed = self::changedFields($current, $values);

            Database::execute(
                'UPDATE nv_coupons SET
                    code = ?, name_ar = ?, description_ar = ?,
                    discount_type = ?, discount_value = ?, starts_at = ?, ends_at = ?,
                    max_uses = ?, max_uses_per_student = ?, min_order_amount = ?, scope = ?,
                    is_active = ?, updated_by = ?
                 WHERE id = ?',
                [
                    $values['code'], $values['name_ar'], $values['description_ar'],
                    $values['discount_type'], $values['discount_value'],
                    $values['starts_at'], $values['ends_at'],
                    $values['max_uses'], $values['max_uses_per_student'],
                    $values['min_order_amount'], $values['scope'],
                    $values['is_active'] ? 1 : 0, $actorUserId, $couponId,
                ]
            );

            $scopeChanged = self::syncScope($couponId, $values);

            if ($scopeChanged) {
                $changed[] = 'courses';
                $changed[] = 'categories';
            }

            if ($changed === []) {
                return ['ok' => true, 'id' => $couponId, 'changed' => false];
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COUPON_UPDATED,
                $couponId,
                ['fields' => array_values(array_unique($changed))]
            );

            return ['ok' => true, 'id' => $couponId, 'changed' => true];
        });
    }

    /** @return array<string, mixed> */
    public static function toggle(int $actorUserId, int $couponId): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($couponId <= 0) {
            return self::failure('not_found');
        }

        return Database::transaction(static function () use ($actorUserId, $couponId): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $current = Database::fetch('SELECT id, is_active FROM nv_coupons WHERE id = ? FOR UPDATE', [$couponId]);

            if ($current === null) {
                return self::failure('not_found');
            }

            $old = (int) $current['is_active'] === 1 ? 'active' : 'inactive';
            $new = $old === 'active' ? 'inactive' : 'active';

            Database::execute(
                'UPDATE nv_coupons SET is_active = ?, updated_by = ? WHERE id = ?',
                [$new === 'active' ? 1 : 0, $actorUserId, $couponId]
            );

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COUPON_STATUS_UPDATE,
                $couponId,
                ['old_status' => $old, 'new_status' => $new]
            );

            return ['ok' => true, 'is_active' => $new === 'active'];
        });
    }

    /** @return array<int, array<string, mixed>> */
    public static function activeForAdmin(): array
    {
        if (!self::available()) {
            return [];
        }

        return Database::fetchAll(
            'SELECT id, code FROM nv_coupons ORDER BY created_at DESC LIMIT 100'
        );
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /**
     * Course and category choices for the coupon scope editor. Read-only and
     * limited to the id/title fields the form needs.
     *
     * @return array<string, mixed>
     */
    public static function adminChoices(int $actorUserId): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        $auth = self::authorize($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $courses = Database::fetchAll(
            "SELECT id, slug, title_ar
             FROM nv_courses
             WHERE status = 'published'
             ORDER BY title_ar ASC, id ASC"
        );

        $categories = Database::fetchAll(
            'SELECT id, slug, title_ar
             FROM nv_course_categories
             ORDER BY sort_order ASC, id ASC'
        );

        $map = static function (array $row, string $prefix): array {
            return [
                'id'    => (int) $row['id'],
                'slug'  => (string) ($row['slug'] ?? ''),
                'title' => (string) ($row[$prefix . '_ar'] ?? ''),
            ];
        };

        return [
            'ok'         => true,
            'courses'    => array_map(static fn (array $row): array => $map($row, 'title'), $courses),
            'categories' => array_map(static fn (array $row): array => $map($row, 'title'), $categories),
        ];
    }

    /** @param array<string, mixed> $values */
    private static function syncScope(int $couponId, array $values): bool
    {
        $courseIds   = $values['scope'] === self::SCOPE_COURSES ? $values['course_ids'] : [];
        $categoryIds = $values['scope'] === self::SCOPE_CATEGORIES ? $values['category_ids'] : [];

        $currentCourses = self::courseIds($couponId);
        $currentCats    = self::categoryIds($couponId);

        sort($currentCourses);
        sort($currentCats);
        $nextCourses = $courseIds;
        $nextCats    = $categoryIds;
        sort($nextCourses);
        sort($nextCats);

        if ($currentCourses === $nextCourses && $currentCats === $nextCats) {
            return false;
        }

        Database::execute('DELETE FROM nv_coupon_courses WHERE coupon_id = ?', [$couponId]);
        Database::execute('DELETE FROM nv_coupon_categories WHERE coupon_id = ?', [$couponId]);

        foreach ($courseIds as $courseId) {
            Database::execute(
                'INSERT INTO nv_coupon_courses (coupon_id, course_id) VALUES (?, ?)',
                [$couponId, $courseId]
            );
        }

        foreach ($categoryIds as $categoryId) {
            Database::execute(
                'INSERT INTO nv_coupon_categories (coupon_id, category_id) VALUES (?, ?)',
                [$couponId, $categoryId]
            );
        }

        return true;
    }

    /** @return array<int, int> */
    private static function courseIds(int $couponId): array
    {
        $rows = Database::fetchAll(
            'SELECT course_id FROM nv_coupon_courses WHERE coupon_id = ? ORDER BY course_id',
            [$couponId]
        );

        return array_map(static fn (array $row): int => (int) $row['course_id'], $rows);
    }

    /** @return array<int, int> */
    private static function categoryIds(int $couponId): array
    {
        $rows = Database::fetchAll(
            'SELECT category_id FROM nv_coupon_categories WHERE coupon_id = ? ORDER BY category_id',
            [$couponId]
        );

        return array_map(static fn (array $row): int => (int) $row['category_id'], $rows);
    }

    /** @return array<int, array<string, mixed>> */
    private static function redemptions(int $couponId): array
    {
        $rows = Database::fetchAll(
            'SELECT r.id, r.code, r.discount_amount, r.currency, r.status, r.created_at,
                    r.released_at, o.id AS order_id, o.order_number, o.amount, o.status AS order_status,
                    u.first_name, u.last_name, u.email
             FROM nv_coupon_redemptions r
             INNER JOIN nv_course_orders o ON o.id = r.order_id
             INNER JOIN nv_users u ON u.id = r.user_id
             WHERE r.coupon_id = ?
             ORDER BY r.id DESC
             LIMIT 100',
            [$couponId]
        );

        return array_map(static fn (array $row): array => [
            'id'            => (int) $row['id'],
            'order_id'      => (int) $row['order_id'],
            'order_number'  => (string) $row['order_number'],
            'student'       => trim((string) $row['first_name'] . ' ' . (string) $row['last_name']),
            'email'         => (string) $row['email'],
            'discount'      => self::money($row['discount_amount']),
            'currency'      => (string) $row['currency'],
            'status'        => (string) $row['status'],
            'order_status'  => (string) $row['order_status'],
            'created_at'    => (string) $row['created_at'],
            'released_at'   => $row['released_at'],
        ], $rows);
    }

    /** @param array<string, mixed> $row */
    private static function adminRow(array $row): array
    {
        $type  = (string) $row['discount_type'];
        $value = self::money($row['discount_value']);
        $symbol = trim((string) config('currency.symbol', ''));

        return [
            'id'                   => (int) $row['id'],
            'code'                 => (string) $row['code'],
            'name'                 => (string) $row['name_ar'],
            'name_ar'              => (string) $row['name_ar'],
            'description_ar'       => (string) $row['description_ar'],
            'discount_type'        => $type,
            'discount_value'       => $value,
            'discount_label'       => $type === self::TYPE_PERCENT
                ? rtrim(rtrim((string) $value, '0'), '.') . '%'
                : trim((string) $value) . ($symbol !== '' ? ' ' . $symbol : ''),
            'starts_at'            => self::dateOut($row['starts_at'] ?? null),
            'ends_at'              => self::dateOut($row['ends_at'] ?? null),
            'max_uses'             => $row['max_uses'] === null ? null : (int) $row['max_uses'],
            'max_uses_per_student' => $row['max_uses_per_student'] === null
                ? null
                : (int) $row['max_uses_per_student'],
            'min_order_amount'     => self::money($row['min_order_amount'] ?? null),
            'scope'                => (string) $row['scope'],
            'is_active'            => (int) $row['is_active'] === 1,
            'used_count'           => (int) ($row['used_count'] ?? 0),
            'reserved_count'       => (int) ($row['reserved_count'] ?? 0),
            'created_at'           => (string) $row['created_at'],
            'updated_at'           => (string) $row['updated_at'],
        ];
    }

    /** @param array<string, mixed> $input */
    private static function normalize(array $input): array
    {
        $errors = [];

        $code = self::normalizeCode((string) self::scalar($input['code'] ?? ''));

        if (mb_strlen($code) < 2 || mb_strlen($code) > self::MAX_CODE
            || preg_match('/^[A-Z0-9][A-Z0-9_-]*$/', $code) !== 1
        ) {
            $errors['code'] = 'code_format';
        }

        $nameAr = self::scalar($input['name_ar'] ?? '');
        $descAr = self::scalar($input['description_ar'] ?? '');

        if ($nameAr === '') {
            $errors['name_ar'] = 'required';
        } elseif (mb_strlen($nameAr) > 160) {
            $errors['name_ar'] = 'too_long';
        }

        if (mb_strlen($descAr) > 300) {
            $errors['description_ar'] = 'too_long';
        }

        $type = strtolower(self::scalar($input['discount_type'] ?? ''));

        if (!in_array($type, [self::TYPE_PERCENT, self::TYPE_FIXED], true)) {
            $errors['discount_type'] = 'invalid_option';
        }

        $value = self::money($input['discount_value'] ?? null);

        if ($value === null || (float) $value <= 0) {
            $errors['discount_value'] = 'value_required';
        } elseif ($type === self::TYPE_PERCENT && (float) $value > 100) {
            $errors['discount_value'] = 'percent_range';
        }

        $starts = self::normalizeDate($input['starts_at'] ?? '', false);
        $ends   = self::normalizeDate($input['ends_at'] ?? '', true);

        if ($starts === false) {
            $errors['starts_at'] = 'date_format';
        }

        if ($ends === false) {
            $errors['ends_at'] = 'date_format';
        }

        if (is_string($starts) && is_string($ends) && strcmp($starts, $ends) > 0) {
            $errors['ends_at'] = 'date_order';
        }

        $maxUses = self::optionalLimit($input['max_uses'] ?? '');
        $perStudent = self::optionalLimit($input['max_uses_per_student'] ?? '');

        if ($maxUses === false) {
            $errors['max_uses'] = 'invalid_limit';
        }

        if ($perStudent === false) {
            $errors['max_uses_per_student'] = 'invalid_limit';
        }

        $minimum = self::money($input['min_order_amount'] ?? '0');

        if ($minimum === null) {
            $minimum = '0.00';
        } elseif ((float) $minimum < 0) {
            $errors['min_order_amount'] = 'invalid_amount';
        }

        $scope = strtolower(self::scalar($input['scope'] ?? self::SCOPE_ALL));

        if (!in_array($scope, [self::SCOPE_ALL, self::SCOPE_COURSES, self::SCOPE_CATEGORIES], true)) {
            $errors['scope'] = 'invalid_option';
        }

        $courseIds   = [];
        $categoryIds = [];

        if ($scope === self::SCOPE_COURSES) {
            $courseIds = self::idList($input['course_ids'] ?? []);
            if ($courseIds === null || $courseIds === []) {
                $errors['course_ids'] = 'scope_required';
            } elseif (!self::coursesExist($courseIds)) {
                $errors['course_ids'] = 'invalid_option';
            }
        }

        if ($scope === self::SCOPE_CATEGORIES) {
            $categoryIds = self::idList($input['category_ids'] ?? []);
            if ($categoryIds === null || $categoryIds === []) {
                $errors['category_ids'] = 'scope_required';
            } elseif (!self::categoriesExist($categoryIds)) {
                $errors['category_ids'] = 'invalid_option';
            }
        }

        $isActive = array_key_exists('is_active', $input)
            ? self::truthy($input['is_active'])
            : true;

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok'     => true,
            'values' => [
                'code'                 => $code,
                'name_ar'              => $nameAr,
                'description_ar'       => $descAr,
                'discount_type'        => $type,
                'discount_value'       => $value,
                'starts_at'            => is_string($starts) ? $starts : null,
                'ends_at'              => is_string($ends) ? $ends : null,
                'max_uses'             => $maxUses === null ? null : $maxUses,
                'max_uses_per_student' => $perStudent === null ? null : $perStudent,
                'min_order_amount'     => $minimum,
                'scope'                => $scope,
                'course_ids'           => $courseIds,
                'category_ids'         => $categoryIds,
                'is_active'            => $isActive,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $values
     * @return array<int, string>
     */
    private static function changedFields(array $current, array $values): array
    {
        $changed = [];

        foreach ([
            'code', 'name_ar', 'description_ar',
            'discount_type', 'discount_value', 'scope',
        ] as $field) {
            if ((string) ($current[$field] ?? '') !== (string) $values[$field]) {
                $changed[] = $field;
            }
        }

        foreach (['starts_at', 'ends_at'] as $field) {
            $old = substr((string) ($current[$field] ?? ''), 0, 10);
            $new = substr((string) ($values[$field] ?? ''), 0, 10);

            if ($old !== $new) {
                $changed[] = $field;
            }
        }

        foreach (['max_uses', 'max_uses_per_student'] as $field) {
            $old = $current[$field] === null ? null : (int) $current[$field];
            $new = $values[$field] === null ? null : (int) $values[$field];

            if ($old !== $new) {
                $changed[] = $field;
            }
        }

        if (self::money($current['min_order_amount'] ?? null) !== $values['min_order_amount']) {
            $changed[] = 'min_order_amount';
        }

        if ((int) $current['is_active'] !== ($values['is_active'] ? 1 : 0)) {
            $changed[] = 'is_active';
        }

        return $changed;
    }

    /** @param array<string, mixed> $values */
    private static function auditFields(array $values): array
    {
        $fields = ['code', 'name_ar', 'discount_type', 'discount_value', 'scope'];

        if ($values['starts_at'] !== null) {
            $fields[] = 'starts_at';
        }

        if ($values['ends_at'] !== null) {
            $fields[] = 'ends_at';
        }

        if ($values['max_uses'] !== null) {
            $fields[] = 'max_uses';
        }

        if ($values['max_uses_per_student'] !== null) {
            $fields[] = 'max_uses_per_student';
        }

        if ($values['scope'] === self::SCOPE_COURSES) {
            $fields[] = 'courses';
        }

        if ($values['scope'] === self::SCOPE_CATEGORIES) {
            $fields[] = 'categories';
        }

        if (!$values['is_active']) {
            $fields[] = 'is_active';
        }

        return array_values(array_unique($fields));
    }

    /** @return array{ok: false, reason: string, errors: array<string, string>} */
    private static function validation(array $errors): array
    {
        return ['ok' => false, 'reason' => 'validation', 'errors' => $errors];
    }

    /** @return array<string, mixed> */
    private static function authorize(int $actorUserId): array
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

        return ['ok' => true];
    }

    /** @return array<string, mixed> */
    private static function authorizeWrite(int $actorUserId): array
    {
        $context = AdminPolicy::lockWriteContext($actorUserId);

        if ($context['actor'] === null || $context['actor_role'] === null) {
            return self::failure('forbidden');
        }

        $sessionVersion = $_SESSION['auth_session_version'] ?? null;

        if (!is_int($sessionVersion) || $sessionVersion <= 0
            || $sessionVersion !== (int) $context['actor']['session_version']
        ) {
            return self::failure('stale_session');
        }

        if (!AdminPolicy::canReviewOrders($context['actor'], $context['permissions'])) {
            return self::failure('forbidden');
        }

        return ['ok' => true];
    }

    private static function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /** @param mixed $value */
    private static function scalar($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param mixed $value */
    private static function truthy($value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'on'
            || $value === 'true';
    }

    /** @param mixed $value */
    private static function money($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        if (preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $value) !== 1) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @param mixed $value
     * @return string|false|null null = no date, false = invalid, string = DATETIME
     */
    private static function normalizeDate($value, bool $endOfDay)
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $date = CoursePricing::normalizeDate((string) $value);

        if ($date === false || $date === null) {
            return $date;
        }

        return $date . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
    }

    /** @param mixed $value */
    private static function dateOut($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr((string) $value, 0, 10);
    }

    /** @param mixed $value @return int|false|null */
    private static function optionalLimit($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_scalar($value) || preg_match('/^\d{1,9}$/', trim((string) $value)) !== 1) {
            return false;
        }

        $number = (int) $value;

        return $number > 0 ? $number : null;
    }

    /**
     * @param mixed $value
     * @return array<int, int>|null
     */
    private static function idList($value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $ids = [];

        foreach ($value as $item) {
            if (!is_scalar($item) || preg_match('/^\d{1,10}$/', trim((string) $item)) !== 1) {
                return null;
            }

            $id = (int) $item;

            if ($id <= 0) {
                return null;
            }

            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /** @param array<int, int> $ids */
    private static function coursesExist(array $ids): bool
    {
        if ($ids === []) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $found = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_courses WHERE id IN (' . $placeholders . ')',
            $ids
        );

        return $found === count($ids);
    }

    /** @param array<int, int> $ids */
    private static function categoriesExist(array $ids): bool
    {
        if ($ids === []) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $found = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_course_categories WHERE id IN (' . $placeholders . ')',
            $ids
        );

        return $found === count($ids);
    }

    /** @param mixed $value */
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

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /** @param mixed $value */
    private static function timestamp($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $time = strtotime((string) $value);

        return $time === false ? null : $time;
    }
}
