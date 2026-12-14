<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use Throwable;

/**
 * Independent instructor ratings.
 *
 * A student may rate an instructor once, after enrolling in one of that
 * instructor's courses. Public output never exposes the reviewer's identity or
 * contact details; only a first-name initial is shown next to the comment.
 */
final class InstructorRatings
{
    public const PER_PAGE = 6;
    public const ADMIN_PER_PAGE = 20;

    /** Only these two moderation states exist; hidden rows are never deleted. */
    public const MODERATION_STATUSES = ['published', 'hidden'];

    public static function available(): bool
    {
        return Schema::hasTable('nv_instructor_ratings');
    }

    /**
     * @return array{average: float, count: int, distribution: array<int, int>}
     */
    public static function summary(int $instructorId): array
    {
        $empty = ['average' => 0.0, 'count' => 0, 'distribution' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0]];

        if ($instructorId <= 0 || !self::available()) {
            return $empty;
        }

        try {
            $rows = Database::fetchAll(
                'SELECT rating, COUNT(*) AS total FROM nv_instructor_ratings
                 WHERE instructor_id = ? AND status = "published"
                 GROUP BY rating',
                [$instructorId]
            );

            $count = 0;
            $sum   = 0;
            $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];

            foreach ($rows as $row) {
                $rating = (int) $row['rating'];
                $total  = (int) $row['total'];

                if (isset($distribution[$rating])) {
                    $distribution[$rating] = $total;
                }

                $count += $total;
                $sum   += $rating * $total;
            }

            return [
                'average'      => $count > 0 ? round($sum / $count, 1) : 0.0,
                'count'        => $count,
                'distribution' => $distribution,
            ];
        } catch (Throwable $exception) {
            return $empty;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function recent(int $instructorId, int $limit = self::PER_PAGE): array
    {
        if ($instructorId <= 0 || !self::available()) {
            return [];
        }

        try {
            return Database::fetchAll(
                'SELECT r.id, r.rating, r.body, r.created_at, u.first_name
                 FROM nv_instructor_ratings r
                 INNER JOIN nv_users u ON u.id = r.user_id
                 WHERE r.instructor_id = ? AND r.status = "published"
                 ORDER BY r.created_at DESC, r.id DESC
                 LIMIT ' . max(1, min(50, $limit)),
                [$instructorId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function own(int $userId, int $instructorId): ?array
    {
        if ($userId <= 0 || $instructorId <= 0 || !self::available()) {
            return null;
        }

        try {
            return Database::fetch(
                'SELECT * FROM nv_instructor_ratings WHERE instructor_id = ? AND user_id = ?',
                [$instructorId, $userId]
            );
        } catch (Throwable $exception) {
            return null;
        }
    }

    public static function canRate(int $userId, int $instructorId): bool
    {
        if ($userId <= 0 || $instructorId <= 0 || $userId === $instructorId) {
            return false;
        }

        try {
            return (int) Database::scalar(
                'SELECT COUNT(*)
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 WHERE e.user_id = ? AND c.instructor_id = ?',
                [$userId, $instructorId]
            ) > 0;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public static function save(int $userId, int $instructorId, $rating, string $body): array
    {
        if (!self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $rating = (int) $rating;
        $body   = trim($body);

        if ($rating < 1 || $rating > 5) {
            return ['ok' => false, 'error' => 'rating'];
        }

        if (mb_strlen($body) > 1000) {
            return ['ok' => false, 'error' => 'body'];
        }

        if (!self::canRate($userId, $instructorId)) {
            return ['ok' => false, 'error' => 'enrollment_required'];
        }

        try {
            Database::execute(
                'INSERT INTO nv_instructor_ratings (instructor_id, user_id, rating, body)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    rating = VALUES(rating),
                    body = VALUES(body),
                    status = IF(status = "hidden", "hidden", "published")',
                [$instructorId, $userId, $rating, $body]
            );

            return ['ok' => true];
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }
    }

    /**
     * Instructors the student has learned with but not rated yet, used by the
     * periodic prompt. Completed courses come first, then recent activity.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function pendingForStudent(int $userId, int $limit = 3): array
    {
        if ($userId <= 0 || !self::available()) {
            return [];
        }

        try {
            return Database::fetchAll(
                'SELECT c.instructor_id, u.first_name, u.last_name,
                        MAX(e.completed_at IS NOT NULL) AS completed,
                        MAX(COALESCE(e.last_activity_at, e.updated_at, e.created_at)) AS touched_at
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 INNER JOIN nv_users u ON u.id = c.instructor_id
                 LEFT JOIN nv_instructor_ratings r
                        ON r.instructor_id = c.instructor_id AND r.user_id = e.user_id
                 WHERE e.user_id = ? AND c.instructor_id IS NOT NULL
                       AND u.status = "active" AND r.id IS NULL
                 GROUP BY c.instructor_id, u.first_name, u.last_name
                 ORDER BY completed DESC, touched_at DESC
                 LIMIT ' . max(1, min(10, $limit)),
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    /* ------------------------------------------------------------------ *
     * Staff moderation (phase 21, SP2)
     * ------------------------------------------------------------------ */

    /**
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $counts = ['all' => 0, 'published' => 0, 'hidden' => 0];

        if (!self::available()) {
            return $counts;
        }

        try {
            $rows = Database::fetchAll('SELECT status, COUNT(*) AS total FROM nv_instructor_ratings GROUP BY status');
        } catch (Throwable $exception) {
            return $counts;
        }

        foreach ($rows as $row) {
            $total = (int) $row['total'];
            $key   = (string) $row['status'];

            if (isset($counts[$key])) {
                $counts[$key] += $total;
            }

            $counts['all'] += $total;
        }

        return $counts;
    }

    /**
     * Admin list with optional status filter and a free-text search over the
     * two names and the review body. The student's full name is shown to staff
     * only; the public page keeps the initial-only display.
     *
     * @return array{items: array<int, array<string, mixed>>, pagination: array{page: int, pages: int, total: int}, counts: array<string, int>}
     */
    public static function moderation(int $page = 1, string $status = 'all', string $search = ''): array
    {
        $empty = [
            'items'      => [],
            'pagination' => ['page' => 1, 'pages' => 0, 'total' => 0],
            'counts'     => ['all' => 0, 'published' => 0, 'hidden' => 0],
        ];

        if (!self::available()) {
            return $empty;
        }

        $status = in_array($status, ['published', 'hidden'], true) ? $status : 'all';
        $search = trim($search);

        $where  = [];
        $params = [];

        if ($status !== 'all') {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }

        if ($search !== '') {
            // LIKE metacharacters are turned into plain spaces rather than
            // escaped, so the query never depends on the sql_mode in use.
            $needle = trim(str_replace(['%', '_', '\\'], ' ', $search));

            if ($needle === '') {
                // The search box had content, but nothing searchable in it
                // (e.g. "%"). Show the empty state instead of every row.
                $search = '';
                $where[] = '1 = 0';
            } else {
                $like = '%' . $needle . '%';

                $where[] = '(i.first_name LIKE ? OR i.last_name LIKE ?'
                    . ' OR s.first_name LIKE ? OR s.last_name LIKE ?'
                    . ' OR r.body LIKE ?)';
                $params = array_merge($params, [$like, $like, $like, $like, $like]);
            }
        }

        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $from   = ' FROM nv_instructor_ratings r
                    INNER JOIN nv_users i ON i.id = r.instructor_id
                    INNER JOIN nv_users s ON s.id = r.user_id';

        try {
            $total = (int) Database::scalar('SELECT COUNT(*)' . $from . $clause, $params);
            $pages = $total > 0 ? (int) ceil($total / self::ADMIN_PER_PAGE) : 0;
            $page  = $pages > 0 ? min(max(1, $page), $pages) : 1;
            $items = Database::fetchAll(
                'SELECT r.id, r.instructor_id, r.user_id, r.rating, r.body, r.status,
                        r.created_at, r.updated_at,
                        i.first_name AS instructor_first, i.last_name AS instructor_last,
                        s.first_name AS student_first, s.last_name AS student_last,
                        (SELECT COUNT(*) FROM nv_course_enrollments e
                          WHERE e.user_id = r.user_id AND e.course_id IN
                                (SELECT c.id FROM nv_courses c WHERE c.instructor_id = r.instructor_id)) AS shared_courses'
                . $from . $clause . '
                  ORDER BY r.created_at DESC, r.id DESC
                  LIMIT ' . self::ADMIN_PER_PAGE . ' OFFSET ' . (($page - 1) * self::ADMIN_PER_PAGE),
                $params
            );

            return [
                'items'      => $items,
                'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
                'counts'     => self::counts(),
            ];
        } catch (Throwable $exception) {
            Logger::warning('instructor_ratings.moderation_failed');

            return $empty;
        }
    }

    /**
     * Hide or restore one rating. Every decision is written to the admin audit
     * log, including a no-op, so the log shows that staff reviewed the item.
     *
     * @return array{ok: bool, error?: string, changed?: bool}
     */
    public static function setStatus(int $id, string $status, int $actorId): array
    {
        if (!self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        if ($actorId <= 0) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        if ($id <= 0 || !in_array($status, self::MODERATION_STATUSES, true)) {
            return ['ok' => false, 'error' => 'invalid'];
        }

        try {
            return Database::transaction(static function () use ($id, $status, $actorId): array {
                $row = Database::fetch('SELECT id, status FROM nv_instructor_ratings WHERE id = ?', [$id]);

                if ($row === null) {
                    return ['ok' => false, 'error' => 'not_found'];
                }

                $old = (string) $row['status'];

                if ($old !== $status) {
                    Database::execute('UPDATE nv_instructor_ratings SET status = ? WHERE id = ?', [$status, $id]);
                }

                AdminAudit::record(
                    $actorId,
                    AdminAudit::INSTRUCTOR_RATING_STATUS_UPDATE,
                    $id,
                    ['old_status' => $old, 'new_status' => $status]
                );

                return ['ok' => true, 'changed' => $old !== $status];
            });
        } catch (Throwable $exception) {
            Logger::warning('instructor_ratings.status_failed', ['id' => $id]);

            return ['ok' => false, 'error' => 'server'];
        }
    }
}
