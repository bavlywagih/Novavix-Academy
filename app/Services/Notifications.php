<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * In-site notifications only. Nothing here sends email; the mail driver stays
 * optional and is never required for a notification to be delivered.
 */
final class Notifications
{
    public const PER_PAGE = 15;

    public static function available(): bool
    {
        return Schema::hasTable('nv_notifications');
    }

    /**
     * @param array<string, string|int> $titleParams
     * @param array<string, string|int> $bodyParams
     */
    public static function notify(
        int $userId,
        string $type,
        string $titleKey,
        array $titleParams = [],
        string $bodyKey = '',
        array $bodyParams = [],
        string $url = '',
        ?string $dedupeKey = null
    ): bool {
        if ($userId <= 0 || !self::available()) {
            return false;
        }

        try {
            $title = \App\Core\Lang::line($titleKey, $titleParams);
            $body  = $bodyKey !== '' ? \App\Core\Lang::line($bodyKey, $bodyParams) : '';

            Database::execute(
                'INSERT INTO nv_notifications
                    (user_id, type, title_ar, body_ar, url, dedupe_key)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE id = id',
                [
                    $userId,
                    mb_substr($type, 0, 40),
                    mb_substr($title, 0, 191),
                    mb_substr($body, 0, 500),
                    mb_substr($url, 0, 255),
                    $dedupeKey !== null ? mb_substr($dedupeKey, 0, 120) : null,
                ]
            );

            return true;
        } catch (Throwable $exception) {
            // A notification must never break the action that caused it.
            \App\Core\Logger::warning('notifications.create_failed', [
                'user_id' => $userId,
                'type'    => $type,
            ]);

            return false;
        }
    }

    /**
     * Notify every actively enrolled student of a course.
     */
    /**
     * @param array<string, string|int> $titleParams
     * @param array<string, string|int> $bodyParams
     */
    public static function notifyCourse(
        int $courseId,
        string $type,
        string $titleKey,
        array $titleParams,
        string $bodyKey,
        array $bodyParams,
        string $url,
        ?string $dedupePrefix = null
    ): int
    {
        if ($courseId <= 0 || !self::available() || !Schema::hasTable('nv_course_enrollments')) {
            return 0;
        }

        try {
            $rows = Database::fetchAll(
                'SELECT user_id FROM nv_course_enrollments
                 WHERE course_id = ? AND status IN ("active", "completed")',
                [$courseId]
            );
        } catch (Throwable $exception) {
            return 0;
        }

        $sent = 0;

        foreach ($rows as $row) {
            $sent += self::notify(
                (int) $row['user_id'],
                $type,
                $titleKey,
                $titleParams,
                $bodyKey,
                $bodyParams,
                $url,
                $dedupePrefix !== null ? $dedupePrefix . '.' . (int) $row['user_id'] : null
            ) ? 1 : 0;
        }

        return $sent;
    }

    /**
     * Derive "assignment due soon" notifications on demand so the platform does
     * not depend on cron (shared hosts such as InfinityFree throttle cron).
     * Dedupe keys include the assignment id and due timestamp.
     */
    public static function syncDueSoon(int $userId, int $days = 3): int
    {
        if ($userId <= 0 || !self::available()
            || !Schema::hasTable('nv_assignments')
            || !Schema::hasTable('nv_assignment_submissions')
            || !Schema::hasTable('nv_course_enrollments')
        ) {
            return 0;
        }

        $days = max(1, min(14, $days));
        $sent = 0;

        try {
            $rows = Database::fetchAll(
                'SELECT a.id, a.title_ar, a.due_at, c.title_ar AS course_title_ar
                 FROM nv_assignments a
                 INNER JOIN nv_courses c ON c.id = a.course_id
                 INNER JOIN nv_course_enrollments e
                     ON e.course_id = a.course_id AND e.user_id = ?
                    AND e.status IN ("active", "completed")
                 WHERE a.is_published = 1 AND c.status = "published"
                   AND a.due_at IS NOT NULL
                   AND a.due_at >= NOW()
                   AND a.due_at <= DATE_ADD(NOW(), INTERVAL ' . $days . ' DAY)
                   AND NOT EXISTS (
                       SELECT 1 FROM nv_assignment_submissions s
                       WHERE s.assignment_id = a.id AND s.user_id = ?
                   )
                 ORDER BY a.due_at ASC
                 LIMIT 20',
                [$userId, $userId]
            );
        } catch (Throwable $exception) {
            return 0;
        }

        foreach ($rows as $row) {
            $dueTs = strtotime((string) $row['due_at']);

            if ($dueTs === false) {
                continue;
            }

            $ok = self::notify(
                $userId,
                'assignment',
                'phase24.notify.due_title',
                ['assignment' => (string) $row['title_ar']],
                'phase24.notify.due_body',
                [
                    'course'     => (string) $row['course_title_ar'],
                    'assignment' => (string) $row['title_ar'],
                    'due'        => date('d/m/Y H:i', $dueTs),
                ],
                url('student/assignments') . '#assignment-' . (int) $row['id'],
                'assignment.due.' . (int) $row['id'] . '.' . date('YmdHi', $dueTs)
            );

            if ($ok) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * @param array{type?: string, status?: string} $filters
     * @return array{
     *   items: array<int, array<string, mixed>>,
     *   pagination: array{page: int, pages: int, total: int},
     *   unread: int,
     *   types: array<int, string>,
     *   status: string,
     *   type: string
     * }
     */
    public static function page(int $userId, int $page = 1, int $perPage = self::PER_PAGE, array $filters = []): array
    {
        $empty = [
            'items'      => [],
            'pagination' => ['page' => 1, 'pages' => 0, 'total' => 0],
            'unread'     => 0,
            'types'      => [],
            'status'     => 'all',
            'type'       => '',
        ];

        if ($userId <= 0 || !self::available()) {
            return $empty;
        }

        $type   = strtolower(trim((string) ($filters['type'] ?? '')));
        $status = strtolower(trim((string) ($filters['status'] ?? 'all')));

        if (preg_match('/^[a-z0-9_]{1,40}$/', $type) !== 1) {
            $type = '';
        }

        if (!in_array($status, ['all', 'unread', 'read'], true)) {
            $status = 'all';
        }

        $where  = ['user_id = ?'];
        $params = [$userId];

        if ($type !== '') {
            $where[] = 'type = ?';
            $params[] = $type;
        }

        if ($status === 'unread') {
            $where[] = 'read_at IS NULL';
        } elseif ($status === 'read') {
            $where[] = 'read_at IS NOT NULL';
        }

        $whereSql = implode(' AND ', $where);

        try {
            $total  = (int) Database::scalar('SELECT COUNT(*) FROM nv_notifications WHERE ' . $whereSql, $params);
            $unread = self::unread($userId);
            $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
            $page   = $pages > 0 ? min(max(1, $page), $pages) : 1;
            $offset = ($page - 1) * $perPage;

            $items = Database::fetchAll(
                'SELECT id, type, title_ar, body_ar, url, read_at, created_at
                 FROM nv_notifications
                 WHERE ' . $whereSql . '
                 ORDER BY created_at DESC, id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $params
            );

            $types = array_map(
                static fn (array $row): string => (string) $row['type'],
                Database::fetchAll(
                    'SELECT DISTINCT type FROM nv_notifications WHERE user_id = ? ORDER BY type ASC',
                    [$userId]
                )
            );

            return [
                'items'      => $items,
                'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
                'unread'     => $unread,
                'types'      => $types,
                'status'     => $status,
                'type'       => $type,
            ];
        } catch (Throwable $exception) {
            return $empty;
        }
    }

    /**
     * Small unread-first feed for the dashboard widget.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function recent(int $userId, int $limit = 3): array
    {
        if ($userId <= 0 || !self::available()) {
            return [];
        }

        $limit = max(1, min(10, $limit));

        try {
            return Database::fetchAll(
                'SELECT id, type, title_ar, body_ar, url, read_at, created_at
                 FROM nv_notifications
                 WHERE user_id = ?
                 ORDER BY (read_at IS NULL) DESC, created_at DESC, id DESC
                 LIMIT ' . $limit,
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    public static function unread(int $userId): int
    {
        if ($userId <= 0 || !self::available()) {
            return 0;
        }

        try {
            return (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND read_at IS NULL',
                [$userId]
            );
        } catch (Throwable $exception) {
            return 0;
        }
    }

    public static function markRead(int $userId, int $id): bool
    {
        if ($userId <= 0 || $id <= 0 || !self::available()) {
            return false;
        }

        return Database::execute(
            'UPDATE nv_notifications SET read_at = NOW() WHERE id = ? AND user_id = ? AND read_at IS NULL',
            [$id, $userId]
        ) > 0;
    }

    public static function markAllRead(int $userId): int
    {
        if ($userId <= 0 || !self::available()) {
            return 0;
        }

        return Database::execute(
            'UPDATE nv_notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL',
            [$userId]
        );
    }

    public static function delete(int $userId, int $id): bool
    {
        if ($userId <= 0 || $id <= 0 || !self::available()) {
            return false;
        }

        return Database::execute(
            'DELETE FROM nv_notifications WHERE id = ? AND user_id = ?',
            [$id, $userId]
        ) > 0;
    }
}
