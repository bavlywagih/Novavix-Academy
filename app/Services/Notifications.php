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
     * @param array<string, string|int|array{ar?: string, en?: string}> $titleParams
     * @param array<string, string|int|array{ar?: string, en?: string}> $bodyParams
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
            $title = [
                'ar' => \App\Core\Lang::line($titleKey, self::localeParams($titleParams, 'ar'), 'ar'),
                'en' => \App\Core\Lang::line($titleKey, self::localeParams($titleParams, 'en'), 'en'),
            ];
            $body = $bodyKey !== ''
                ? [
                    'ar' => \App\Core\Lang::line($bodyKey, self::localeParams($bodyParams, 'ar'), 'ar'),
                    'en' => \App\Core\Lang::line($bodyKey, self::localeParams($bodyParams, 'en'), 'en'),
                ]
                : ['ar' => '', 'en' => ''];

            Database::execute(
                'INSERT INTO nv_notifications
                    (user_id, type, title_ar, title_en, body_ar, body_en, url, dedupe_key)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE id = id',
                [
                    $userId,
                    mb_substr($type, 0, 40),
                    mb_substr($title['ar'], 0, 191),
                    mb_substr($title['en'], 0, 191),
                    mb_substr($body['ar'], 0, 500),
                    mb_substr($body['en'], 0, 500),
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
     * Resolve parameters that may carry both Arabic and English variants.
     *
     * @param array<string, string|int|array{ar?: string, en?: string}> $params
     * @return array<string, string|int>
     */
    private static function localeParams(array $params, string $locale): array
    {
        $resolved = [];

        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $value = $value[$locale] ?? $value['ar'] ?? $value['en'] ?? '';
            }

            $resolved[$key] = $value;
        }

        return $resolved;
    }

    /**
     * Notify every actively enrolled student of a course.
     */
    /**
     * @param array<string, string|int|array{ar?: string, en?: string}> $titleParams
     * @param array<string, string|int|array{ar?: string, en?: string}> $bodyParams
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
     * @return array{
     *   items: array<int, array<string, mixed>>,
     *   pagination: array{page: int, pages: int, total: int},
     *   unread: int
     * }
     */
    public static function page(int $userId, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $empty = ['items' => [], 'pagination' => ['page' => 1, 'pages' => 0, 'total' => 0], 'unread' => 0];

        if ($userId <= 0 || !self::available()) {
            return $empty;
        }

        try {
            $total  = (int) Database::scalar('SELECT COUNT(*) FROM nv_notifications WHERE user_id = ?', [$userId]);
            $unread = self::unread($userId);
            $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
            $page   = $pages > 0 ? min(max(1, $page), $pages) : 1;
            $offset = ($page - 1) * $perPage;

            $items = Database::fetchAll(
                'SELECT id, type, title_ar, title_en, body_ar, body_en, url, read_at, created_at
                 FROM nv_notifications
                 WHERE user_id = ?
                 ORDER BY created_at DESC, id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                [$userId]
            );

            return [
                'items'      => $items,
                'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
                'unread'     => $unread,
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
                'SELECT id, type, title_ar, title_en, body_ar, body_en, url, read_at, created_at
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
