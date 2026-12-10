<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use Throwable;

/**
 * Course questions and instructor answers (Phase 14).
 *
 * A student may ask on a course they are enrolled in. Only the course
 * instructor (or an administrator) may answer. Students may delete their own
 * question while it has no answers. Every read resolves rows from the
 * database; nothing is cached in the session.
 */
final class Questions
{
    public const PER_PAGE = 8;
    public const ADMIN_PER_PAGE = 20;
    public const MIN_BODY = 5;
    public const MAX_BODY = 2000;

    public static function available(): bool
    {
        return Schema::hasTable('nv_course_questions') && Schema::hasTable('nv_course_answers');
    }

    public static function canAsk(int $userId, int $courseId): bool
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
     * @param array<string, mixed> $user
     */
    public static function canAnswer(int $courseId, array $user): bool
    {
        $userId = (int) ($user['id'] ?? 0);

        if ($userId <= 0 || $courseId <= 0) {
            return false;
        }

        if (in_array((string) ($user['role_name'] ?? ''), ['super_admin', 'admin'], true)) {
            return true;
        }

        if ((string) ($user['role_name'] ?? '') !== 'instructor') {
            return false;
        }

        try {
            return (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_courses
                 WHERE id = ?
                   AND (instructor_id = ? OR (instructor_id IS NULL AND created_by = ?))',
                [$courseId, $userId, $userId]
            ) > 0;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * One page of visible questions with every answer attached.
     *
     * @return array{
     *   items: array<int, array<string, mixed>>,
     *   pagination: array{page: int, pages: int, total: int},
     *   open: int
     * }
     */
    public static function pageForCourse(
        int $courseId,
        int $page = 1,
        string $search = '',
        int $viewerId = 0,
        int $perPage = self::PER_PAGE
    ): array {
        $empty = ['items' => [], 'pagination' => ['page' => 1, 'pages' => 0, 'total' => 0], 'open' => 0];

        if ($courseId <= 0 || !self::available()) {
            return $empty;
        }

        $search = mb_substr(trim($search), 0, 80);
        $where  = 'WHERE q.course_id = ?';
        $params = [$courseId];

        if ($search !== '') {
            $where   .= ' AND q.body LIKE ?';
            $params[] = '%' . self::escapeLike($search) . '%';
        }

        try {
            $total  = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_questions q ' . $where,
                $params
            );
            $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
            $page   = $pages > 0 ? min(max(1, $page), $pages) : 1;
            $offset = ($page - 1) * $perPage;

            $items = Database::fetchAll(
                'SELECT q.*, u.first_name, u.last_name,
                        l.title_ar AS lesson_title_ar, l.title_en AS lesson_title_en,
                        (SELECT COUNT(*) FROM nv_course_answers a WHERE a.question_id = q.id) AS answer_count
                 FROM nv_course_questions q
                 INNER JOIN nv_users u ON u.id = q.user_id
                 LEFT JOIN nv_course_lessons l ON l.id = q.lesson_id
                 ' . $where . '
                 ORDER BY q.status = "open" DESC, q.created_at DESC, q.id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $params
            );

            self::attachAnswers($items, $viewerId);

            $open = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_questions WHERE course_id = ? AND status = "open"',
                [$courseId]
            );

            return [
                'items'      => $items,
                'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
                'open'       => $open,
            ];
        } catch (Throwable $exception) {
            return $empty;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private static function attachAnswers(array &$items, int $viewerId): void
    {
        if ($items === []) {
            return;
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $items);

        $answers = Database::fetchAll(
            'SELECT a.*, u.first_name, u.last_name, r.name AS role_name
             FROM nv_course_answers a
             INNER JOIN nv_users u ON u.id = a.user_id
             INNER JOIN nv_roles r ON r.id = u.role_id
             WHERE a.question_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
             ORDER BY a.created_at ASC, a.id ASC',
            $ids
        );

        $grouped = [];

        foreach ($answers as $answer) {
            $grouped[(int) $answer['question_id']][] = $answer;
        }

        foreach ($items as &$item) {
            $id = (int) $item['id'];
            $item['answers']     = $grouped[$id] ?? [];
            $item['answer_count'] = count($item['answers']);
            $item['is_own']      = $viewerId > 0 && (int) $item['user_id'] === $viewerId;
            $item['can_delete']  = $item['is_own']
                && (string) $item['status'] === 'open'
                && $item['answer_count'] === 0;
        }
        unset($item);
    }

    /**
     * @return array{ok: bool, error?: string, id?: int}
     */
    public static function ask(int $userId, int $courseId, $lessonId, $body): array
    {
        if ($userId <= 0 || $courseId <= 0 || !self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $body = is_scalar($body) ? trim((string) $body) : '';
        $body = mb_substr($body, 0, self::MAX_BODY);

        if (mb_strlen($body) < self::MIN_BODY) {
            return ['ok' => false, 'error' => 'too_short'];
        }

        if (!self::canAsk($userId, $courseId)) {
            return ['ok' => false, 'error' => 'not_enrolled'];
        }

        $lessonId = Growth::clampInt($lessonId, 0, PHP_INT_MAX);
        $lesson   = null;

        if ($lessonId > 0) {
            try {
                $lesson = Database::fetch(
                    'SELECT id FROM nv_course_lessons WHERE id = ? AND course_id = ? AND is_visible = 1',
                    [$lessonId, $courseId]
                );
            } catch (Throwable $exception) {
                $lesson = null;
            }

            if ($lesson === null) {
                return ['ok' => false, 'error' => 'lesson'];
            }
        }

        try {
            Database::execute(
                'INSERT INTO nv_course_questions (course_id, lesson_id, user_id, body)
                 VALUES (?, ?, ?, ?)',
                [$courseId, $lesson === null ? null : $lessonId, $userId, $body]
            );
            $id = Database::lastInsertId();
        } catch (Throwable $exception) {
            Logger::warning('questions.ask_failed', ['course_id' => $courseId, 'user_id' => $userId]);

            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true, 'id' => $id];
    }

    /**
     * @param array<string, mixed> $user
     * @return array{ok: bool, error?: string}
     */
    public static function answer(int $questionId, array $user, $body): array
    {
        if (!self::available() || $questionId <= 0) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $body = is_scalar($body) ? trim((string) $body) : '';
        $body = mb_substr($body, 0, self::MAX_BODY);

        if (mb_strlen($body) < self::MIN_BODY) {
            return ['ok' => false, 'error' => 'too_short'];
        }

        try {
            $question = Database::fetch(
                'SELECT id, course_id, user_id, status FROM nv_course_questions WHERE id = ?',
                [$questionId]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        if ($question === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $courseId = (int) $question['course_id'];

        if (!self::canAnswer($courseId, $user)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        try {
            Database::transaction(static function () use ($questionId, $user, $body, $courseId): void {
                Database::execute(
                    'INSERT INTO nv_course_answers (question_id, user_id, body) VALUES (?, ?, ?)',
                    [$questionId, (int) $user['id'], $body]
                );
                Database::execute(
                    'UPDATE nv_course_questions
                     SET status = "answered", answered_at = COALESCE(answered_at, NOW())
                     WHERE id = ? AND course_id = ?',
                    [$questionId, $courseId]
                );
            });

            $answerId = Database::lastInsertId();
        } catch (Throwable $exception) {
            Logger::warning('questions.answer_failed', ['question_id' => $questionId]);

            return ['ok' => false, 'error' => 'server'];
        }

        $askerId = (int) $question['user_id'];

        if ($askerId > 0 && $askerId !== (int) $user['id']) {
            Notifications::notify(
                $askerId,
                'question_answer',
                'phase14.notifications.answer_title',
                [],
                'phase14.notifications.answer_body',
                [],
                url('courses/' . Announcements::courseSlug($courseId) . '#questions'),
                'qa.answer.' . $answerId
            );
        }

        return ['ok' => true, 'id' => $answerId];
    }

    /**
     * A student may remove their own question only while it has no answers.
     *
     * @return array{ok: bool, error?: string}
     */
    public static function deleteOwn(int $userId, int $questionId): array
    {
        if (!self::available() || $userId <= 0 || $questionId <= 0) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        try {
            $question = Database::fetch(
                'SELECT id, user_id, status,
                        (SELECT COUNT(*) FROM nv_course_answers a WHERE a.question_id = nv_course_questions.id) AS answers
                 FROM nv_course_questions WHERE id = ?',
                [$questionId]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        if ($question === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        if ((int) $question['user_id'] !== $userId) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        if ((int) $question['answers'] > 0 || (string) $question['status'] !== 'open') {
            return ['ok' => false, 'error' => 'answered'];
        }

        try {
            Database::execute(
                'DELETE FROM nv_course_questions WHERE id = ? AND user_id = ?',
                [$questionId, $userId]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true];
    }

    /**
     * Admin monitor across every course.
     *
     * @return array{items: array<int, array<string, mixed>>, pagination: array{page: int, pages: int, total: int}}
     */
    public static function adminPage(int $page = 1, string $status = 'open'): array
    {
        $empty = ['items' => [], 'pagination' => ['page' => 1, 'pages' => 0, 'total' => 0]];

        if (!self::available()) {
            return $empty;
        }

        $status = in_array($status, ['open', 'answered', 'all'], true) ? $status : 'open';
        $where  = $status === 'all' ? '' : ' WHERE q.status = ?';
        $params = $status === 'all' ? [] : [$status];

        try {
            $total  = (int) Database::scalar('SELECT COUNT(*) FROM nv_course_questions q' . $where, $params);
            $pages  = $total > 0 ? (int) ceil($total / self::ADMIN_PER_PAGE) : 0;
            $page   = $pages > 0 ? min(max(1, $page), $pages) : 1;
            $offset = ($page - 1) * self::ADMIN_PER_PAGE;

            $items = Database::fetchAll(
                'SELECT q.*, u.first_name, u.last_name, c.title_ar, c.title_en, c.slug,
                        (SELECT COUNT(*) FROM nv_course_answers a WHERE a.question_id = q.id) AS answer_count
                 FROM nv_course_questions q
                 INNER JOIN nv_users u ON u.id = q.user_id
                 INNER JOIN nv_courses c ON c.id = q.course_id' . $where . '
                 ORDER BY q.created_at DESC, q.id DESC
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

    public static function openCount(?int $courseId = null): int
    {
        if (!self::available()) {
            return 0;
        }

        try {
            if ($courseId === null) {
                return (int) Database::scalar('SELECT COUNT(*) FROM nv_course_questions WHERE status = "open"');
            }

            return (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_questions WHERE course_id = ? AND status = "open"',
                [$courseId]
            );
        } catch (Throwable $exception) {
            return 0;
        }
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
