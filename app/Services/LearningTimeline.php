<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Unified learning activity timeline (Phase 24).
 *
 * Every row comes from an existing domain table (progress, watch heartbeat,
 * submissions, quiz attempts, enrollments and certificates). Nothing is
 * synthesised. All queries are scoped to a single session-resolved user id and
 * only ever select rows owned by that user.
 */
final class LearningTimeline
{
    public const PER_PAGE = 20;

    /** @var array<int, string> */
    public const FILTERS = ['all', 'lessons', 'assignments', 'quizzes', 'courses', 'certificates', 'other'];

    /** @var array<string, array<int, string>> */
    private const GROUPS = [
        'lessons'      => ['lesson_completed', 'lesson_watched'],
        'assignments'  => ['assignment_submitted', 'assignment_graded'],
        'quizzes'      => ['quiz_submitted'],
        'courses'      => ['course_enrolled', 'course_completed'],
        'certificates' => ['certificate_issued'],
        'other'        => ['note_added', 'bookmark_added'],
    ];

    public static function available(): bool
    {
        return Schema::hasTable('nv_course_enrollments')
            && Schema::hasTable('nv_lesson_progress')
            && Schema::hasTable('nv_courses')
            && Schema::hasTable('nv_course_lessons');
    }

    public static function normalizeFilter(string $type): string
    {
        $type = strtolower(trim($type));

        return in_array($type, self::FILTERS, true) ? $type : 'all';
    }

    /**
     * Grouped totals for the filter chips. One aggregated query over the same
     * real union used for the feed, so counts always match the rows.
     *
     * @return array{total: int, groups: array<string, int>, types: array<string, int>}
     */
    public static function summary(int $userId): array
    {
        $empty = ['total' => 0, 'groups' => array_fill_keys(self::FILTERS, 0), 'types' => []];

        if ($userId <= 0 || !self::available()) {
            return $empty;
        }

        try {
            [$union, $params] = self::unionSql($userId);

            if ($union === '') {
                return $empty;
            }

            $rows = Database::fetchAll(
                'SELECT event_type, COUNT(*) AS total FROM (' . $union . ') events GROUP BY event_type',
                $params
            );
        } catch (Throwable $exception) {
            return $empty;
        }

        $types = [];
        $total = 0;

        foreach ($rows as $row) {
            $count = (int) ($row['total'] ?? 0);
            $type  = (string) ($row['event_type'] ?? '');
            $types[$type] = $count;
            $total += $count;
        }

        $groups = array_fill_keys(self::FILTERS, 0);
        $groups['all'] = $total;

        foreach (self::GROUPS as $group => $typesInGroup) {
            $sum = 0;
            foreach ($typesInGroup as $eventType) {
                $sum += (int) ($types[$eventType] ?? 0);
            }
            $groups[$group] = $sum;
        }

        return ['total' => $total, 'groups' => $groups, 'types' => $types];
    }

    /**
     * @return array{
     *   items: array<int, array<string, mixed>>,
     *   pagination: array{page: int, pages: int, total: int, per_page: int},
     *   filter: string,
     *   summary: array{total: int, groups: array<string, int>, types: array<string, int>}
     * }
     */
    public static function page(int $userId, string $filter = 'all', int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $filter  = self::normalizeFilter($filter);
        $summary = self::summary($userId);
        $empty   = [
            'items'      => [],
            'pagination' => ['page' => 1, 'pages' => 0, 'total' => 0, 'per_page' => $perPage],
            'filter'     => $filter,
            'summary'    => $summary,
        ];

        if ($userId <= 0 || !self::available()) {
            return $empty;
        }

        $perPage = max(1, min(50, $perPage));
        $total   = (int) ($summary['groups'][$filter] ?? 0);
        $pages   = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page    = $pages > 0 ? min(max(1, $page), $pages) : 1;
        $offset  = ($page - 1) * $perPage;

        try {
            [$union, $params] = self::unionSql($userId);

            if ($union === '') {
                return $empty;
            }

            $where = '';
            if ($filter !== 'all') {
                $types = self::GROUPS[$filter] ?? [];
                if ($types === []) {
                    return $empty;
                }
                $marks = implode(', ', array_fill(0, count($types), '?'));
                $where = ' WHERE event_type IN (' . $marks . ')';
                $params = array_merge($params, $types);
            }

            $rows = Database::fetchAll(
                'SELECT * FROM (' . $union . ') events' . $where
                . ' ORDER BY occurred_at DESC, event_type ASC, entity_id DESC'
                . ' LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset,
                $params
            );
        } catch (Throwable $exception) {
            return $empty;
        }

        return [
            'items'      => array_map(static fn (array $row): array => self::decorate($row), $rows),
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'per_page' => $perPage],
            'filter'     => $filter,
            'summary'    => $summary,
        ];
    }

    /**
     * @return array{0: string, 1: array<int, int>}
     */
    private static function unionSql(int $userId): array
    {
        $branches = [];
        $params   = [];

        $branches[] = 'SELECT \'lesson_completed\' AS event_type, lp.completed_at AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                l.id AS lesson_id, l.title_ar AS title, lp.lesson_id AS entity_id,
                NULL AS score_value, NULL AS max_value, NULL AS percent_value, NULL AS passed,
                NULL AS attempt_no, NULL AS ref_text
            FROM nv_lesson_progress lp
            INNER JOIN nv_course_lessons l ON l.id = lp.lesson_id
            INNER JOIN nv_courses c ON c.id = lp.course_id
            WHERE lp.user_id = ? AND lp.completed_at IS NOT NULL';
        $params[] = $userId;

        if (Schema::hasTable('nv_lesson_watch')) {
            $branches[] = 'SELECT \'lesson_watched\' AS event_type,
                COALESCE(w.last_heartbeat_at, w.updated_at) AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                l.id AS lesson_id, l.title_ar AS title, l.id AS entity_id,
                NULL AS score_value, NULL AS max_value, NULL AS percent_value, NULL AS passed,
                NULL AS attempt_no, NULL AS ref_text
            FROM nv_lesson_watch w
            INNER JOIN nv_course_lessons l ON l.id = w.lesson_id
            INNER JOIN nv_courses c ON c.id = w.course_id
            WHERE w.user_id = ? AND COALESCE(w.last_heartbeat_at, w.updated_at) IS NOT NULL
              AND (w.watched_seconds > 0 OR w.last_position > 0)
              AND NOT EXISTS (
                  SELECT 1 FROM nv_lesson_progress p
                  WHERE p.user_id = w.user_id AND p.lesson_id = w.lesson_id
                    AND p.completed_at IS NOT NULL
              )';
            $params[] = $userId;
        }

        if (Schema::hasTable('nv_assignment_submissions') && Schema::hasTable('nv_assignments')) {
            $branches[] = 'SELECT \'assignment_submitted\' AS event_type, s.submitted_at AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                NULL AS lesson_id, a.title_ar AS title, a.id AS entity_id,
                NULL AS score_value, a.max_score AS max_value, NULL AS percent_value, NULL AS passed,
                s.attempt_no AS attempt_no, NULL AS ref_text
            FROM nv_assignment_submissions s
            INNER JOIN nv_assignments a ON a.id = s.assignment_id
            INNER JOIN nv_courses c ON c.id = a.course_id
            WHERE s.user_id = ?';
            $params[] = $userId;

            $branches[] = 'SELECT \'assignment_graded\' AS event_type, s.graded_at AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                NULL AS lesson_id, a.title_ar AS title, a.id AS entity_id,
                s.score AS score_value, a.max_score AS max_value, NULL AS percent_value, NULL AS passed,
                s.attempt_no AS attempt_no, NULL AS ref_text
            FROM nv_assignment_submissions s
            INNER JOIN nv_assignments a ON a.id = s.assignment_id
            INNER JOIN nv_courses c ON c.id = a.course_id
            WHERE s.user_id = ? AND s.graded_at IS NOT NULL AND s.score IS NOT NULL';
            $params[] = $userId;
        }

        if (Schema::hasTable('nv_quiz_attempts') && Schema::hasTable('nv_quizzes')) {
            $branches[] = 'SELECT \'quiz_submitted\' AS event_type, qa.submitted_at AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                NULL AS lesson_id, q.title_ar AS title, q.id AS entity_id,
                qa.score AS score_value, qa.max_score AS max_value, qa.percent AS percent_value,
                qa.passed AS passed, qa.attempt_no AS attempt_no, NULL AS ref_text
            FROM nv_quiz_attempts qa
            INNER JOIN nv_quizzes q ON q.id = qa.quiz_id
            INNER JOIN nv_courses c ON c.id = q.course_id
            WHERE qa.user_id = ? AND qa.submitted_at IS NOT NULL';
            $params[] = $userId;
        }

        $branches[] = 'SELECT \'course_enrolled\' AS event_type, e.created_at AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                NULL AS lesson_id, c.title_ar AS title, c.id AS entity_id,
                NULL AS score_value, NULL AS max_value, NULL AS percent_value, NULL AS passed,
                NULL AS attempt_no, NULL AS ref_text
            FROM nv_course_enrollments e
            INNER JOIN nv_courses c ON c.id = e.course_id
            WHERE e.user_id = ?';
        $params[] = $userId;

        $branches[] = 'SELECT \'course_completed\' AS event_type, e.completed_at AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                NULL AS lesson_id, c.title_ar AS title, c.id AS entity_id,
                NULL AS score_value, NULL AS max_value, NULL AS percent_value, NULL AS passed,
                NULL AS attempt_no, NULL AS ref_text
            FROM nv_course_enrollments e
            INNER JOIN nv_courses c ON c.id = e.course_id
            WHERE e.user_id = ? AND e.completed_at IS NOT NULL';
        $params[] = $userId;

        if (Schema::hasTable('nv_certificates')) {
            $branches[] = 'SELECT \'certificate_issued\' AS event_type, cert.issued_at AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                NULL AS lesson_id, c.title_ar AS title, cert.id AS entity_id,
                NULL AS score_value, NULL AS max_value, NULL AS percent_value, NULL AS passed,
                NULL AS attempt_no, cert.certificate_number AS ref_text
            FROM nv_certificates cert
            INNER JOIN nv_courses c ON c.id = cert.course_id
            WHERE cert.user_id = ? AND cert.status <> \'revoked\'';
            $params[] = $userId;
        }

        if (Schema::hasTable('nv_lesson_notes')) {
            $branches[] = 'SELECT \'note_added\' AS event_type, n.created_at AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                l.id AS lesson_id, l.title_ar AS title, n.id AS entity_id,
                NULL AS score_value, NULL AS max_value, NULL AS percent_value, NULL AS passed,
                NULL AS attempt_no, NULL AS ref_text
            FROM nv_lesson_notes n
            INNER JOIN nv_course_lessons l ON l.id = n.lesson_id
            INNER JOIN nv_courses c ON c.id = l.course_id
            WHERE n.user_id = ?';
            $params[] = $userId;
        }

        if (Schema::hasTable('nv_lesson_bookmarks')) {
            $branches[] = 'SELECT \'bookmark_added\' AS event_type, b.created_at AS occurred_at,
                c.id AS course_id, c.slug AS course_slug, c.title_ar AS course_title,
                l.id AS lesson_id, l.title_ar AS title, l.id AS entity_id,
                NULL AS score_value, NULL AS max_value, NULL AS percent_value, NULL AS passed,
                NULL AS attempt_no, NULL AS ref_text
            FROM nv_lesson_bookmarks b
            INNER JOIN nv_course_lessons l ON l.id = b.lesson_id
            INNER JOIN nv_courses c ON c.id = l.course_id
            WHERE b.user_id = ?';
            $params[] = $userId;
        }

        if ($branches === []) {
            return ['', []];
        }

        return [implode("\nUNION ALL\n", $branches), $params];
    }

    /**
     * Add safe internal links and typed values for the view. Never echo stored
     * text here; the view escapes with e().
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decorate(array $row): array
    {
        $type      = (string) ($row['event_type'] ?? '');
        $lessonId  = $row['lesson_id'] !== null ? (int) $row['lesson_id'] : 0;
        $entityId  = $row['entity_id'] !== null ? (int) $row['entity_id'] : 0;
        $courseId  = (int) ($row['course_id'] ?? 0);
        $slug      = (string) ($row['course_slug'] ?? '');
        $url       = 'student/activity';

        if (in_array($type, ['lesson_completed', 'lesson_watched', 'note_added', 'bookmark_added'], true)) {
            $url = $slug !== '' && $lessonId > 0
                ? 'courses/' . $slug . '/lesson/' . $lessonId
                : 'student/courses';
        } elseif (in_array($type, ['assignment_submitted', 'assignment_graded'], true)) {
            $url = 'student/assignments#assignment-' . $entityId;
        } elseif ($type === 'quiz_submitted') {
            $url = 'student/quizzes/' . $entityId;
        } elseif (in_array($type, ['course_enrolled', 'course_completed'], true)) {
            $url = $slug !== '' ? 'courses/' . $slug : 'student/courses';
        } elseif ($type === 'certificate_issued') {
            $url = 'student/certificates';
        }

        return [
            'type'         => $type,
            'occurred_at'  => (string) ($row['occurred_at'] ?? ''),
            'course_id'    => $courseId,
            'course_slug'  => $slug,
            'course_title' => (string) ($row['course_title'] ?? ''),
            'lesson_id'    => $lessonId,
            'title'        => (string) ($row['title'] ?? ''),
            'entity_id'    => $entityId,
            'score_value'  => $row['score_value'] !== null ? (float) $row['score_value'] : null,
            'max_value'    => $row['max_value'] !== null ? (float) $row['max_value'] : null,
            'percent_value'=> $row['percent_value'] !== null ? (float) $row['percent_value'] : null,
            'passed'       => $row['passed'] !== null ? (bool) ((int) $row['passed'] === 1) : null,
            'attempt_no'   => $row['attempt_no'] !== null ? (int) $row['attempt_no'] : null,
            'ref_text'     => (string) ($row['ref_text'] ?? ''),
            'url'          => url($url),
        ];
    }
}
