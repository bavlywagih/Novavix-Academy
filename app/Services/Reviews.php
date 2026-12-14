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
     * Recent published written reviews for the public homepage. An empty body
     * is not a testimonial, so only real text is returned; no placeholder
     * review is ever fabricated. The student is shown by first name only.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function homepage(int $limit = 3): array
    {
        $limit = max(1, min(6, $limit));

        if (!self::available()) {
            return [];
        }

        try {
            $rows = Database::fetchAll(
                'SELECT r.id, r.rating, r.body, r.created_at,
                        u.first_name, c.title_ar, c.slug
                 FROM nv_course_reviews r
                 INNER JOIN nv_users u ON u.id = r.user_id
                 INNER JOIN nv_courses c ON c.id = r.course_id
                 WHERE r.status = "published" AND c.status = "published"
                   AND CHAR_LENGTH(TRIM(r.body)) > 0
                 ORDER BY r.created_at DESC, r.id DESC
                 LIMIT ' . $limit
            );
        } catch (Throwable $exception) {
            return [];
        }

        return array_map(static function (array $row): array {
            $first   = trim((string) ($row['first_name'] ?? ''));
            $initial = $first !== '' ? mb_strtoupper(mb_substr($first, 0, 1)) : '?';

            return [
                'id'      => (int) $row['id'],
                'rating'  => max(1, min(5, (int) $row['rating'])),
                'body'    => trim((string) $row['body']),
                'student' => $first !== '' ? $first : (string) __('home.reviews.student'),
                'initial' => $initial,
                'course'  => (string) $row['title_ar'],
                'url'     => url('courses/' . (string) $row['slug']) . '#reviews',
                'date'    => substr((string) $row['created_at'], 0, 10),
            ];
        }, $rows);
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
                'items'      => self::attachReplies($items),
                'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
            ];
        } catch (Throwable $exception) {
            return $empty;
        }
    }

    /**
     * One completed course the student has not rated yet, used by the periodic
     * rating prompt. Returns null when nothing is pending.
     *
     * @return array<string, mixed>|null
     */
    public static function pendingForStudent(int $userId): ?array
    {
        if ($userId <= 0 || !self::available()) {
            return null;
        }

        try {
            return Database::fetch(
                'SELECT c.id, c.slug, c.title_ar, e.completed_at
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 LEFT JOIN nv_course_reviews r
                        ON r.course_id = c.id AND r.user_id = e.user_id
                 WHERE e.user_id = ? AND e.completed_at IS NOT NULL AND r.id IS NULL
                 ORDER BY e.completed_at DESC
                 LIMIT 1',
                [$userId]
            );
        } catch (Throwable $exception) {
            return null;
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
                'SELECT r.*, c.title_ar, c.slug,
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
                'items'      => self::attachReplies($items),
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

    /* ------------------------------------------------------------------ *
     * Official replies (Phase 21)
     * ------------------------------------------------------------------ */

    public const REPLY_MAX_LENGTH = 1000;

    public static function repliesAvailable(): bool
    {
        return Schema::hasTable('nv_review_replies');
    }

    /**
     * Only the course owner (or an administrator) may answer a review. The rule
     * is shared with announcements so a course transfer cannot leave a stale
     * instructor answering reviews they no longer own.
     */
    public static function canReply(array $actor, int $courseId): bool
    {
        if ($courseId <= 0 || (int) ($actor['id'] ?? 0) <= 0 || !self::repliesAvailable()) {
            return false;
        }

        return Announcements::canManage($courseId, $actor);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function replyFor(int $reviewId): ?array
    {
        if ($reviewId <= 0 || !self::repliesAvailable()) {
            return null;
        }

        try {
            $row = Database::fetch(
                'SELECT rep.id, rep.review_id, rep.user_id, rep.body, rep.author_role,
                        rep.created_at, rep.updated_at,
                        u.first_name, u.last_name
                 FROM nv_review_replies rep
                 INNER JOIN nv_users u ON u.id = rep.user_id
                 WHERE rep.review_id = ?',
                [$reviewId]
            );
        } catch (Throwable $exception) {
            return null;
        }

        return $row ?: null;
    }

    /**
     * Attaches the official reply to a page of reviews with one query, so a
     * twelve-review page costs thirteen queries instead of twenty-five.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private static function attachReplies(array $items): array
    {
        if ($items === [] || !self::repliesAvailable()) {
            return $items;
        }

        $ids = [];
        foreach ($items as $item) {
            $id = (int) ($item['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        if ($ids === []) {
            return $items;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        try {
            $rows = Database::fetchAll(
                'SELECT rep.review_id, rep.id, rep.user_id, rep.body, rep.author_role,
                        rep.created_at, rep.updated_at,
                        u.first_name, u.last_name
                 FROM nv_review_replies rep
                 INNER JOIN nv_users u ON u.id = rep.user_id
                 WHERE rep.review_id IN (' . $placeholders . ')',
                $ids
            );
        } catch (Throwable $exception) {
            return $items;
        }

        $byReview = [];
        foreach ($rows as $row) {
            $byReview[(int) $row['review_id']] = $row;
        }

        foreach ($items as $index => $item) {
            $items[$index]['reply'] = $byReview[(int) ($item['id'] ?? 0)] ?? null;
        }

        return $items;
    }

    /**
     * Creates or replaces the single official answer of a review.
     *
     * @return array{ok: bool, error?: string, created?: bool}
     */
    public static function saveReply(array $actor, int $reviewId, string $body): array
    {
        if (!self::available() || !self::repliesAvailable()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $body = trim(preg_replace('/\s+/u', ' ', $body) ?? '');

        if ($body === '') {
            return ['ok' => false, 'error' => 'empty_body'];
        }

        if (mb_strlen($body) > self::REPLY_MAX_LENGTH) {
            return ['ok' => false, 'error' => 'body_too_long'];
        }

        try {
            $review = Database::fetch(
                'SELECT r.id, r.user_id, r.course_id, c.slug, c.title_ar, c.instructor_id
                 FROM nv_course_reviews r
                 INNER JOIN nv_courses c ON c.id = r.course_id
                 WHERE r.id = ?',
                [$reviewId]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        if (!is_array($review)) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $actorId = (int) ($actor['id'] ?? 0);

        if (!self::canReply($actor, (int) $review['course_id'])) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        $role = in_array((string) ($actor['role_name'] ?? ''), ['super_admin', 'admin'], true)
            ? 'admin'
            : 'instructor';

        try {
            // Read the state first: after an ON DUPLICATE KEY UPDATE both the
            // insert and the edit leave a row behind, so existence can only be
            // decided before the write.
            $before = Database::fetch(
                'SELECT id FROM nv_review_replies WHERE review_id = ?',
                [$reviewId]
            );

            $changed = Database::execute(
                'INSERT INTO nv_review_replies (review_id, user_id, body, author_role)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE body = VALUES(body), user_id = VALUES(user_id),
                     author_role = VALUES(author_role)',
                [$reviewId, $actorId, $body, $role]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        if ($changed <= 0 && $before === null) {
            return ['ok' => false, 'error' => 'server'];
        }

        $created = $before === null;

        // Tell the student once, when their review is answered for the first
        // time. Later edits stay quiet so the notification center is not
        // refilled every time an instructor fixes a typo.
        if ($created && (int) $review['user_id'] !== $actorId) {
            Notifications::notify(
                (int) $review['user_id'],
                'review_reply',
                'phase21.reviews.notify_title',
                ['course' => (string) ($review['title_ar'] ?? '')],
                'phase21.reviews.notify_body',
                [],
                url('courses/' . (string) $review['slug']) . '#reviews',
                'review-reply:' . $reviewId
            );
        }

        return ['ok' => true, 'created' => $created];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public static function deleteReply(array $actor, int $reviewId): array
    {
        if (!self::repliesAvailable()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        try {
            $review = Database::fetch(
                'SELECT id, course_id FROM nv_course_reviews WHERE id = ?',
                [$reviewId]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        if (!is_array($review)) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        if (!self::canReply($actor, (int) $review['course_id'])) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        try {
            $deleted = Database::execute(
                'DELETE FROM nv_review_replies WHERE review_id = ?',
                [$reviewId]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return $deleted > 0 ? ['ok' => true] : ['ok' => false, 'error' => 'not_found'];
    }
}
