<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Course ratings and written reviews. Only enrolled students may create or
 * change their own review; moderation is limited to admins.
 */
final class Reviews
{
    public const PER_PAGE = 6;
    public const ADMIN_PER_PAGE = 20;

    public static function available(): bool
    {
        return Schema::hasTable('nv_course_reviews');
    }

    /**
     * @return array{average: float, count: int, distribution: array<int, int>}
     */
    public static function summary(int $courseId): array
    {
        $empty = ['average' => 0.0, 'count' => 0, 'distribution' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0]];

        if ($courseId <= 0 || !self::available()) {
            return $empty;
        }

        try {
            $rows = Database::fetchAll(
                'SELECT rating, COUNT(*) AS total
                 FROM nv_course_reviews
                 WHERE course_id = ? AND status = "published"
                 GROUP BY rating',
                [$courseId]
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
     * @return array{items: array<int, array<string, mixed>>, pagination: array{page: int, pages: int, total: int}}
     */
    public static function pageForCourse(int $courseId, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $empty = ['items' => [], 'pagination' => ['page' => 1, 'pages' => 0, 'total' => 0]];

        if ($courseId <= 0 || !self::available()) {
            return $empty;
        }

        try {
            $total = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_reviews WHERE course_id = ? AND status = "published"',
                [$courseId]
            );
            $pages = $total > 0 ? (int) ceil($total / $perPage) : 0;
            $page  = $pages > 0 ? min(max(1, $page), $pages) : 1;
            $offset = ($page - 1) * $perPage;

            $items = Database::fetchAll(
                'SELECT r.id, r.rating, r.body, r.created_at, r.updated_at,
                        u.first_name, u.last_name
                 FROM nv_course_reviews r
                 INNER JOIN nv_users u ON u.id = r.user_id
                 WHERE r.course_id = ? AND r.status = "published"
                 ORDER BY r.created_at DESC, r.id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                [$courseId]
            );

            return [
                'items'      => $items,
                'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
            ];
        } catch (Throwable $exception) {
            return $empty;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function own(int $userId, int $courseId): ?array
    {
        if ($userId <= 0 || $courseId <= 0 || !self::available()) {
            return null;
        }

        try {
            return Database::fetch(
                'SELECT * FROM nv_course_reviews WHERE user_id = ? AND course_id = ?',
                [$userId, $courseId]
            );
        } catch (Throwable $exception) {
            return null;
        }
    }

    public static function canReview(int $userId, int $courseId): bool
    {
        if ($userId <= 0 || $courseId <= 0 || !Schema::hasTable('nv_course_enrollments')) {
            return false;
        }

        try {
            return (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_enrollments
                 WHERE user_id = ? AND course_id = ? AND status IN ("active", "completed")',
                [$userId, $courseId]
            ) > 0;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public static function save(int $userId, int $courseId, $rating, $body): array
    {
        if ($userId <= 0 || $courseId <= 0 || !self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $rating = Growth::clampInt($rating, 1, 5);
        $body   = is_scalar($body) ? trim((string) $body) : '';
        $body   = mb_substr($body, 0, 2000);

        if (!self::canReview($userId, $courseId)) {
            return ['ok' => false, 'error' => 'not_enrolled'];
        }

        try {
            $own = self::own($userId, $courseId);

            if ($own !== null) {
                Database::execute(
                    'UPDATE nv_course_reviews
                     SET rating = ?, body = ?, status = "published", updated_at = NOW()
                     WHERE id = ? AND user_id = ?',
                    [$rating, $body, (int) $own['id'], $userId]
                );
            } else {
                Database::execute(
                    'INSERT INTO nv_course_reviews (course_id, user_id, rating, body)
                     VALUES (?, ?, ?, ?)',
                    [$courseId, $userId, $rating, $body]
                );
            }
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true];
    }

    public static function remove(int $userId, int $reviewId): array
    {
        if ($userId <= 0 || $reviewId <= 0 || !self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        try {
            $deleted = Database::execute(
                'DELETE FROM nv_course_reviews WHERE id = ? AND user_id = ?',
                [$reviewId, $userId]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return $deleted > 0 ? ['ok' => true] : ['ok' => false, 'error' => 'not_found'];
    }

    public static function report(int $userId, int $reviewId, $reason): array
    {
        if ($userId <= 0 || $reviewId <= 0 || !Schema::hasTable('nv_review_reports')) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $reason = is_scalar($reason) ? mb_substr(trim((string) $reason), 0, 300) : '';

        try {
            $review = Database::fetch('SELECT user_id FROM nv_course_reviews WHERE id = ?', [$reviewId]);

            if ($review === null) {
                return ['ok' => false, 'error' => 'not_found'];
            }

            if ((int) $review['user_id'] === $userId) {
                return ['ok' => false, 'error' => 'own_review'];
            }

            Database::execute(
                'INSERT INTO nv_review_reports (review_id, user_id, reason) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE reason = VALUES(reason)',
                [$reviewId, $userId, $reason]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true];
    }

    /**
     * Admin moderation list.
     *
     * @return array{items: array<int, array<string, mixed>>, pagination: array{page: int, pages: int, total: int}}
     */
    public static function moderation(int $page = 1, string $status = 'all'): array
    {
        $empty = ['items' => [], 'pagination' => ['page' => 1, 'pages' => 0, 'total' => 0]];

        if (!self::available()) {
            return $empty;
        }

        $status = in_array($status, ['published', 'hidden'], true) ? $status : 'all';
        $where  = $status === 'all' ? '' : ' WHERE r.status = ?';
        $params = $status === 'all' ? [] : [$status];

        try {
            $total = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_reviews r' . $where,
                $params
            );
            $pages  = $total > 0 ? (int) ceil($total / self::ADMIN_PER_PAGE) : 0;
            $page   = $pages > 0 ? min(max(1, $page), $pages) : 1;
            $offset = ($page - 1) * self::ADMIN_PER_PAGE;

            $items = Database::fetchAll(
                'SELECT r.*, c.title_ar, c.title_en, c.slug,
                        u.first_name, u.last_name,
                        (SELECT COUNT(*) FROM nv_review_reports rr WHERE rr.review_id = r.id) AS reports
                 FROM nv_course_reviews r
                 INNER JOIN nv_courses c ON c.id = r.course_id
                 INNER JOIN nv_users u ON u.id = r.user_id'
                . $where .
                ' ORDER BY r.created_at DESC, r.id DESC
                  LIMIT ' . self::ADMIN_PER_PAGE . ' OFFSET ' . $offset,
                $params
            );

            return [
                'items'      => $items,
                'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
            ];
        } catch (Throwable $exception) {
            return $empty;
        }
    }

    public static function setStatus(int $reviewId, string $status): array
    {
        if (!self::available() || !in_array($status, ['published', 'hidden'], true)) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        try {
            $updated = Database::execute(
                'UPDATE nv_course_reviews SET status = ? WHERE id = ?',
                [$status, $reviewId]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return $updated > 0 ? ['ok' => true] : ['ok' => false, 'error' => 'not_found'];
    }
}
