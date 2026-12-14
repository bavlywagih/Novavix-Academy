<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Read-only commerce reporting for administrators.
 *
 * Confirmed revenue is only the agreed amount of paid orders. Pending,
 * submitted, review, rejected and cancelled orders never count toward it.
 * Refunded orders are reported separately; there is no automatic refund flow.
 */
final class AdminCommerce
{
    public const BEST_COURSES_LIMIT = 6;
    public const RECENT_LIMIT = 10;

    /**
     * @param array<string, mixed> $filters search, status, method
     * @return array<string, mixed>
     */
    public static function dashboard(int $actorUserId, array $filters = []): array
    {
        if (!OrderService::available()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }

        $actor = AdminPolicy::actor($actorUserId);

        if ($actor === null) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        $permissions = AdminPolicy::permissions($actor);

        if (!AdminPolicy::canReviewOrders($actor, $permissions)) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        $overall = self::overall();
        $recent  = self::recent($filters);

        return [
            'ok'        => true,
            'summary'   => $overall,
            'best'      => self::bestCourses(),
            'recent'    => $recent,
            'methods'   => PaymentMethodsService::activeOptions(),
            'currency'  => CoursePricing::currency(),
        ];
    }

    /** @return array<string, mixed> */
    private static function overall(): array
    {
        $row = Database::fetch(
            'SELECT
                COUNT(*) AS total,
                COALESCE(SUM(status = ?), 0) AS paid,
                COALESCE(SUM(status IN (?, ?, ?)), 0) AS pending,
                COALESCE(SUM(status = ?), 0) AS rejected,
                COALESCE(SUM(status = ?), 0) AS cancelled,
                COALESCE(SUM(status = ?), 0) AS refunded,
                COALESCE(SUM(CASE WHEN status = ? THEN amount ELSE 0 END), 0) AS revenue,
                COALESCE(SUM(CASE WHEN status IN (?, ?, ?) THEN amount ELSE 0 END), 0) AS pending_amount
             FROM nv_course_orders',
            [
                OrderService::STATUS_PAID,
                OrderService::STATUS_PENDING,
                OrderService::STATUS_SUBMITTED,
                OrderService::STATUS_REVIEW,
                OrderService::STATUS_REJECTED,
                OrderService::STATUS_CANCELLED,
                OrderService::STATUS_REFUNDED,
                OrderService::STATUS_PAID,
                OrderService::STATUS_PENDING,
                OrderService::STATUS_SUBMITTED,
                OrderService::STATUS_REVIEW,
            ]
        );

        $paidEnrollments = 0;

        if (Schema::hasColumn('nv_course_enrollments', 'source')) {
            $paidEnrollments = (int) Database::scalar(
                "SELECT COUNT(*) FROM nv_course_enrollments WHERE source = 'purchase'"
            );
        }

        $revenue = is_numeric($row['revenue'] ?? null) ? (string) $row['revenue'] : '0.00';

        return [
            'total'             => (int) ($row['total'] ?? 0),
            'paid'              => (int) ($row['paid'] ?? 0),
            'pending'           => (int) ($row['pending'] ?? 0),
            'rejected'          => (int) ($row['rejected'] ?? 0),
            'cancelled'         => (int) ($row['cancelled'] ?? 0),
            'refunded'          => (int) ($row['refunded'] ?? 0),
            'revenue'           => OrderService::money($revenue),
            'revenue_display'   => CoursePricing::format(OrderService::money($revenue)),
            'pending_amount'    => OrderService::money($row['pending_amount'] ?? 0),
            'pending_display'   => CoursePricing::format(OrderService::money($row['pending_amount'] ?? 0)),
            'paid_enrollments'  => $paidEnrollments,
            'currency'          => CoursePricing::currency(),
        ];
    }

    /**
     * Most recent orders honouring the same search/status/method filters as
     * the order table. Deliberately small; the full list lives in /admin/orders.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private static function recent(array $filters): array
    {
        $search = is_scalar($filters['search'] ?? null)
            ? mb_substr(trim((string) $filters['search']), 0, 100)
            : '';
        $status = is_scalar($filters['status'] ?? null)
            ? strtolower(trim((string) $filters['status']))
            : '';
        $method = is_scalar($filters['method'] ?? null)
            ? (int) $filters['method']
            : 0;

        $where  = [];
        $params = [];

        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $where[] = '(o.order_number LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ?
                OR u.email LIKE ? OR c.title_ar LIKE ?)';
            for ($i = 0; $i < 5; $i++) {
                $params[] = $like;
            }
        }

        if ($status !== '' && in_array($status, OrderService::STATUSES, true)) {
            $where[] = 'o.status = ?';
            $params[] = $status;
        }

        if ($method > 0) {
            $where[] = 'o.payment_method_id = ?';
            $params[] = $method;
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $rows = Database::fetchAll(
            'SELECT o.id, o.order_number, o.status, o.amount, o.currency, o.created_at,
                    u.first_name, u.last_name, u.email,
                    c.title_ar,
                    pm.name_ar AS method_name_ar
             FROM nv_course_orders o
             INNER JOIN nv_users u ON u.id = o.user_id
             INNER JOIN nv_courses c ON c.id = o.course_id
             LEFT JOIN nv_payment_methods pm ON pm.id = o.payment_method_id
             ' . $whereSql . '
             ORDER BY o.created_at DESC, o.id DESC
             LIMIT ' . self::RECENT_LIMIT,
            $params
        );

        return array_map(static function (array $row): array {
            $first = trim((string) ($row['first_name'] ?? ''));
            $last  = trim((string) ($row['last_name'] ?? ''));
            $name  = trim($first . ' ' . $last);
            return [
                'id'             => (int) $row['id'],
                'number'         => (string) $row['order_number'],
                'status'         => (string) $row['status'],
                'status_label'   => OrderService::statusLabel((string) $row['status']),
                'amount_display' => CoursePricing::format(OrderService::money($row['amount'] ?? null)),
                'currency'       => (string) $row['currency'],
                'created_at'     => (string) $row['created_at'],
                'student_name'   => $name === '' ? (string) ($row['email'] ?? '') : $name,
                'student_email'  => (string) ($row['email'] ?? ''),
                'course_title'   => (string) ($row['title_ar'] ?? ''),
                'method_name'    => (string) ($row['method_name_ar'] ?? ''),
                'url'            => url('admin/orders/' . (int) $row['id']),
            ];
        }, $rows);
    }

    /**
     * Courses ranked by confirmed (paid) revenue only.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function bestCourses(): array
    {
        $rows = Database::fetchAll(
            'SELECT o.course_id,
                    COUNT(*) AS paid_orders,
                    COALESCE(SUM(o.amount), 0) AS revenue,
                    MAX(c.title_ar) AS title_ar,
                    MAX(c.slug) AS slug
             FROM nv_course_orders o
             INNER JOIN nv_courses c ON c.id = o.course_id
             WHERE o.status = ?
             GROUP BY o.course_id
             ORDER BY revenue DESC, paid_orders DESC
             LIMIT ' . self::BEST_COURSES_LIMIT,
            [OrderService::STATUS_PAID]
        );

        return array_map(static function (array $row): array {
            return [
                'course_id'      => (int) $row['course_id'],
                'title'          => (string) ($row['title_ar'] ?? ''),
                'slug'           => (string) ($row['slug'] ?? ''),
                'paid_orders'    => (int) $row['paid_orders'],
                'revenue'        => OrderService::money($row['revenue'] ?? 0),
                'revenue_display' => CoursePricing::format(OrderService::money($row['revenue'] ?? 0)),
            ];
        }, $rows);
    }
}
