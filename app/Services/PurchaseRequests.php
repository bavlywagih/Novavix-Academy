<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Purchase enquiries sent when a paid course has no active payment method.
 *
 * Students submit a phone number and an optional note. Staff move the enquiry
 * through new -> contacted -> closed. The flow never creates an order, never
 * changes a price and never touches payment data.
 */
final class PurchaseRequests
{
    public const STATUSES = ['new', 'contacted', 'closed'];
    public const PER_PAGE = 20;

    /**
     * Roles that may read an enquiry. Instructors are excluded on purpose: the
     * enquiry carries the student's phone number, which only staff with
     * order-review rights should see.
     */
    public const STAFF_ROLES = ['super_admin', 'admin'];

    /** How many staff members a single enquiry is pushed to. */
    public const STAFF_NOTIFY_LIMIT = 40;

    public static function available(): bool
    {
        return Schema::hasTable('nv_purchase_requests');
    }

    /**
     * Status counters shared by the admin tabs and the sidebar badge.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $counts = ['new' => 0, 'contacted' => 0, 'closed' => 0];

        if (!self::available()) {
            return $counts;
        }

        try {
            $rows = Database::fetchAll(
                'SELECT status, COUNT(*) AS total FROM nv_purchase_requests GROUP BY status'
            );

            foreach ($rows as $row) {
                $key = (string) $row['status'];

                if (array_key_exists($key, $counts)) {
                    $counts[$key] = (int) $row['total'];
                }
            }
        } catch (Throwable $exception) {
            return ['new' => 0, 'contacted' => 0, 'closed' => 0];
        }

        return $counts;
    }

    /**
     * @return array{ok: bool, error?: string, id?: int}
     */
    public static function create(int $userId, int $courseId, string $phone, string $note): array
    {
        if ($userId <= 0 || $courseId <= 0) {
            return ['ok' => false, 'error' => 'invalid'];
        }

        if (!self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $phone = trim($phone);
        $note  = trim($note);

        if ($phone === '' || mb_strlen($phone) < 6 || mb_strlen($phone) > 40) {
            return ['ok' => false, 'error' => 'phone'];
        }

        if (mb_strlen($note) > 1000) {
            return ['ok' => false, 'error' => 'note'];
        }

        try {
            if (Schema::hasTable('nv_course_enrollments')) {
                $enrolled = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
                    [$userId, $courseId]
                );

                if ($enrolled > 0) {
                    return ['ok' => false, 'error' => 'already_enrolled'];
                }
            }

            $existing = Database::fetch(
                'SELECT id FROM nv_purchase_requests
                 WHERE user_id = ? AND course_id = ? AND status <> ?
                 ORDER BY id DESC LIMIT 1',
                [$userId, $courseId, 'closed']
            );

            if ($existing !== null) {
                return ['ok' => false, 'error' => 'duplicate'];
            }

            Database::execute(
                'INSERT INTO nv_purchase_requests (user_id, course_id, phone, note)
                 VALUES (?, ?, ?, ?)',
                [$userId, $courseId, $phone, $note]
            );

            $id = (int) Database::lastInsertId();

            // A lead nobody is told about is a lost sale. Staff are notified
            // right away; the student keeps receiving page confirmations only.
            self::notifyStaff($id);

            return ['ok' => true, 'id' => $id];
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }
    }

    /**
     * Push a new enquiry to every active staff member, newest surface first.
     *
     * Returns how many notifications were stored, so callers and tests can see
     * that the lead actually reached a human.
     */
    public static function notifyStaff(int $requestId): int
    {
        if ($requestId <= 0 || !self::available()) {
            return 0;
        }

        $row = self::detail($requestId);

        if ($row === null) {
            return 0;
        }

        $sent   = 0;
        $target = url('admin/purchase-requests') . '?status=new#purchase-' . $requestId;
        $name   = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));

        foreach (self::staffRecipients() as $staffId) {
            if (Notifications::notify(
                $staffId,
                'purchase_request',
                'admin.purchase_requests.notify_title',
                ['course' => (string) ($row['course_title'] ?? '')],
                'admin.purchase_requests.notify_body',
                ['student' => $name !== '' ? $name : __('admin.purchase_requests.notify_anonymous'), 'phone' => (string) ($row['phone'] ?? '')],
                $target,
                'purchase-request.staff.' . $requestId
            )) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Tell the student that staff moved their enquiry forward.
     *
     * Only contacted/closed are worth a message; sending a lead back to "new"
     * would notify the student about internal bookkeeping.
     */
    public static function notifyStudent(int $requestId, string $status): bool
    {
        if ($requestId <= 0 || !in_array($status, ['contacted', 'closed'], true) || !self::available()) {
            return false;
        }

        $row = self::detail($requestId);

        if ($row === null || (int) ($row['request_user_id'] ?? 0) <= 0) {
            return false;
        }

        $keys = $status === 'contacted'
            ? ['student.checkout.notify_contacted_title', 'student.checkout.notify_contacted_body']
            : ['student.checkout.notify_closed_title', 'student.checkout.notify_closed_body'];

        return Notifications::notify(
            (int) $row['request_user_id'],
            'purchase_update',
            $keys[0],
            ['course' => (string) ($row['course_title'] ?? '')],
            $keys[1],
            [],
            (string) ($row['course_slug'] ?? '') !== '' ? url('student/checkout/' . (string) $row['course_slug']) : '',
            'purchase-request.' . $status . '.' . $requestId
        );
    }

    /**
     * One joined read used by both notification paths.
     *
     * @return array<string, mixed>|null
     */
    private static function detail(int $requestId): ?array
    {
        try {
            return Database::fetch(
                'SELECT r.id, r.user_id AS request_user_id, r.phone, r.status, r.note,
                        c.id AS course_id, c.title_ar AS course_title, c.slug AS course_slug,
                        u.first_name, u.last_name
                 FROM nv_purchase_requests r
                 INNER JOIN nv_courses c ON c.id = r.course_id
                 INNER JOIN nv_users u ON u.id = r.user_id
                 WHERE r.id = ?',
                [$requestId]
            );
        } catch (Throwable $exception) {
            return null;
        }
    }

    /**
     * Active staff ids that should hear about a new lead, capped so a large
     * team cannot turn one enquiry into a flood.
     *
     * The cap has to rotate. Ordering by seniority alone meant that once a team
     * grew past STAFF_NOTIFY_LIMIT the newest staff never saw a lead again —
     * silently and forever. Ranking by when each account last received a lead
     * notification (never-notified first) keeps the write bound identical while
     * every active staff member is reached within a few enquiries.
     *
     * @return array<int, int>
     */
    private static function staffRecipients(int $limit = self::STAFF_NOTIFY_LIMIT): array
    {
        $placeholders = implode(',', array_fill(0, count(self::STAFF_ROLES), '?'));

        try {
            $rows = Database::fetchAll(
                'SELECT u.id FROM nv_users u
                 INNER JOIN nv_roles r ON r.id = u.role_id
                 LEFT JOIN (
                     SELECT user_id, MAX(created_at) AS last_lead_at
                       FROM nv_notifications
                      WHERE type = ?
                      GROUP BY user_id
                 ) lead ON lead.user_id = u.id
                 WHERE r.name IN (' . $placeholders . ') AND u.status = ?
                 ORDER BY FIELD(r.name, ?, ?), lead.last_lead_at IS NULL DESC, lead.last_lead_at ASC, u.id ASC
                 LIMIT ' . max(1, $limit),
                array_merge(['purchase_request'], self::STAFF_ROLES, ['active', 'super_admin', 'admin'])
            );
        } catch (Throwable $exception) {
            return [];
        }

        return array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $rows)));
    }

    /**
     * Latest non-closed enquiry for a student and course, if any.
     *
     * @return array<string, mixed>|null
     */
    public static function openFor(int $userId, int $courseId): ?array
    {
        if ($userId <= 0 || $courseId <= 0 || !self::available()) {
            return null;
        }

        try {
            return Database::fetch(
                'SELECT id, status, created_at FROM nv_purchase_requests
                 WHERE user_id = ? AND course_id = ? AND status <> ?
                 ORDER BY id DESC LIMIT 1',
                [$userId, $courseId, 'closed']
            );
        } catch (Throwable $exception) {
            return null;
        }
    }

    /**
     * @return array{ok: bool, items?: array<int, array<string, mixed>>, pagination?: array{page: int, pages: int, total: int}, counts?: array<string, int>, reason?: string}
     */
    public static function adminPage(int $actorUserId, string $status = 'new', int $page = 1): array
    {
        $actor = AdminPolicy::actor($actorUserId);

        if ($actor === null) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        $permissions = AdminPolicy::permissions($actor);

        if (!AdminPolicy::canReviewOrders($actor, $permissions)) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        if (!self::available()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }

        $status = in_array($status, self::STATUSES, true) ? $status : 'new';

        try {
            $counts = self::counts();
            $total  = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_purchase_requests WHERE status = ?',
                [$status]
            );
            $pages = $total > 0 ? (int) ceil($total / self::PER_PAGE) : 0;
            $page  = $pages > 0 ? min(max(1, $page), $pages) : 1;
            $offset = ($page - 1) * self::PER_PAGE;

            $items = Database::fetchAll(
                'SELECT r.id, r.phone, r.note, r.status, r.admin_note, r.created_at, r.updated_at,
                        c.id AS course_id, c.title_ar AS course_title, c.slug AS course_slug,
                        u.id AS user_id, u.first_name, u.last_name, u.email
                 FROM nv_purchase_requests r
                 INNER JOIN nv_courses c ON c.id = r.course_id
                 INNER JOIN nv_users u ON u.id = r.user_id
                 WHERE r.status = ?
                 ORDER BY r.created_at DESC, r.id DESC
                 LIMIT ' . self::PER_PAGE . ' OFFSET ' . $offset,
                [$status]
            );

            return [
                'ok'         => true,
                'items'      => $items,
                'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
                'counts'     => $counts,
            ];
        } catch (Throwable $exception) {
            return ['ok' => false, 'reason' => 'server'];
        }
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public static function setStatus(int $actorUserId, int $id, string $status, string $adminNote = ''): array
    {
        if ($id <= 0 || !in_array($status, self::STATUSES, true)) {
            return ['ok' => false, 'error' => 'invalid'];
        }

        $actor = AdminPolicy::actor($actorUserId);

        if ($actor === null) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        $permissions = AdminPolicy::permissions($actor);

        if (!AdminPolicy::canReviewOrders($actor, $permissions)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        if (!self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $adminNote = trim($adminNote);

        if (mb_strlen($adminNote) > 1000) {
            return ['ok' => false, 'error' => 'note'];
        }

        try {
            $before = Database::fetch('SELECT user_id, status FROM nv_purchase_requests WHERE id = ?', [$id]);

            if ($before === null) {
                return ['ok' => false, 'error' => 'not_found'];
            }

            $previous = (string) ($before['status'] ?? '');

            $affected = Database::execute(
                'UPDATE nv_purchase_requests
                 SET status = ?, admin_note = ?, handled_by = ?, handled_at = NOW()
                 WHERE id = ?',
                [$status, $adminNote, $actorUserId, $id]
            );

            if ($affected === 0) {
                $exists = (int) Database::scalar('SELECT COUNT(*) FROM nv_purchase_requests WHERE id = ?', [$id]);

                if ($exists === 0) {
                    return ['ok' => false, 'error' => 'not_found'];
                }
            }

            // The student submitted a phone number because nobody was reachable.
            // When staff actually move the enquiry, say so in the notification
            // centre too — a change only visible after the next login is silent.
            $changed = $previous !== $status;

            if ($changed) {
                self::notifyStudent($id, $status);
            }

            return ['ok' => true, 'changed' => $changed];
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }
    }
}
