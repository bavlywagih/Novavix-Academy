<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Global discovery across courses, instructors, learning paths, categories
 * and free public lessons. All queries use prepared statements and bounded
 * limits; the caller supplies the sanitised filter array.
 */
final class Search
{
    public const PER_PAGE = 10;
    public const MAX_QUERY = 80;
    public const RECENT_KEY = 'nv_search_recent';
    public const RECENT_MAX = 6;
    public const TYPES = ['all', 'courses', 'instructors', 'paths', 'categories', 'lessons', 'questions'];
    public const LEVELS = ['beginner', 'intermediate', 'advanced'];

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function run(string $query, array $filters = [], int $page = 1, int $viewerId = 0): array
    {
        $query  = self::normalizeQuery($query);
        $type   = self::normalizeType($filters['type'] ?? 'all');
        $page   = max(1, $page);
        $viewerId = max(0, $viewerId);
        $groups = [
            'courses'     => ['items' => [], 'total' => 0],
            'instructors' => ['items' => [], 'total' => 0],
            'paths'       => ['items' => [], 'total' => 0],
            'categories'  => ['items' => [], 'total' => 0],
            'lessons'     => ['items' => [], 'total' => 0],
            'questions'   => ['items' => [], 'total' => 0],
        ];

        $result = [
            'q'          => $query,
            'type'       => $type,
            'filters'    => $filters,
            'groups'     => $groups,
            'pagination' => ['page' => 1, 'pages' => 0, 'total' => 0],
            'empty'      => true,
        ];

        if ($query === '' && !self::hasActiveFilter($filters)) {
            return $result;
        }

        $types = $type === 'all'
            ? ['courses', 'instructors', 'paths', 'categories', 'lessons', 'questions']
            : [$type];

        foreach ($types as $current) {
            $perPage = $type === 'all' ? 4 : self::PER_PAGE;

            $bucket = match ($current) {
                'courses'     => self::courses($query, $filters, $page, $perPage),
                'instructors' => self::instructors($query, $page, $perPage),
                'paths'       => self::paths($query, $page, $perPage),
                'categories'  => self::categories($query, $page, $perPage),
                'lessons'     => self::lessons($query, $page, $perPage, $viewerId),
                'questions'   => self::questions($query, $page, $perPage, $viewerId),
                default       => ['items' => [], 'total' => 0, 'pagination' => null],
            };

            $result['groups'][$current] = [
                'items'      => $bucket['items'],
                'total'      => $bucket['total'],
                'pagination' => $bucket['pagination'],
            ];

            if ($bucket['total'] > 0) {
                $result['empty'] = false;
            }
        }

        if ($type !== 'all') {
            $pagination = $result['groups'][$type]['pagination'];

            if (is_array($pagination)) {
                $result['pagination'] = $pagination;
            }
        }

        return $result;
    }

    public static function normalizeQuery($raw): string
    {
        if (!is_scalar($raw)) {
            return '';
        }

        return mb_substr(trim((string) $raw), 0, self::MAX_QUERY);
    }

    /**
     * @param mixed $raw
     */
    public static function normalizeType($raw): string
    {
        $type = is_scalar($raw) ? strtolower(trim((string) $raw)) : '';

        return in_array($type, self::TYPES, true) ? $type : 'all';
    }

    /**
     * @param array<string, mixed> $filters
     */
    public static function hasActiveFilter(array $filters): bool
    {
        foreach (['category', 'level', 'price', 'duration'] as $key) {
            if (is_scalar($filters[$key] ?? null) && trim((string) $filters[$key]) !== '') {
                return true;
            }
        }

        return false;
    }

    public static function remember(string $query): void
    {
        $query = self::normalizeQuery($query);

        if ($query === '' || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $recent = self::recent();
        $recent = array_values(array_filter($recent, static fn (string $item): bool => $item !== $query));
        array_unshift($recent, $query);
        $_SESSION[self::RECENT_KEY] = array_slice($recent, 0, self::RECENT_MAX);
    }

    /**
     * @return array<int, string>
     */
    public static function recent(): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return [];
        }

        $stored = $_SESSION[self::RECENT_KEY] ?? [];

        if (!is_array($stored)) {
            return [];
        }

        $clean = [];

        foreach ($stored as $item) {
            if (is_scalar($item)) {
                $value = mb_substr(trim((string) $item), 0, self::MAX_QUERY);

                if ($value !== '') {
                    $clean[] = $value;
                }
            }
        }

        return array_slice($clean, 0, self::RECENT_MAX);
    }

    public static function clearRecent(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION[self::RECENT_KEY]);
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: array<int, array<string, mixed>>, total: int, pagination: array{page: int, pages: int, total: int}|null}
     */
    private static function courses(string $query, array $filters, int $page, int $perPage): array
    {
        try {
            $result = AdminCourses::publicPaginate([
                'search'   => $query,
                'level'    => (string) ($filters['level'] ?? ''),
                'category' => (string) ($filters['category'] ?? ''),
                'price'    => (string) ($filters['price'] ?? ''),
                'duration' => (string) ($filters['duration'] ?? ''),
                'page'     => $page,
            ]);
        } catch (Throwable $exception) {
            return self::emptyBucket();
        }

        if (($result['ok'] ?? false) !== true) {
            return self::emptyBucket();
        }

        $pagination = (array) ($result['pagination'] ?? []);
        $rows       = array_slice((array) ($result['items'] ?? []), 0, $perPage);
        $ids        = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $ratings    = self::ratings($ids);
        $items      = [];

        foreach ($rows as $row) {
            $title = (string) ($row['title_ar'] ?? '');
            $summary = (string) ($row['summary_ar'] ?? '');
            $rating = $ratings[(int) $row['id']] ?? null;
            $meta   = [];

            if ((string) $row['level'] !== '') {
                $meta[] = (string) __('admin.courses.levels.' . $row['level']);
            }

            if ((int) ($row['lesson_count'] ?? 0) > 0) {
                $meta[] = (string) __('course_catalog.lessons', ['count' => (int) $row['lesson_count']]);
            }

            if ((bool) ($row['is_free'] ?? false)) {
                $meta[] = (string) __('course_public.free');
            }

            $items[] = [
                'type'    => 'course',
                'id'      => (int) $row['id'],
                'title'   => $title,
                'url'     => url('courses/' . (string) $row['slug']),
                'excerpt' => $summary,
                'meta'    => implode(' · ', $meta),
                'image'   => (string) ($row['cover_url'] ?? ''),
                'badge'   => (string) __('phase14.search.types.courses'),
                'rating'  => $rating,
            ];
        }

        $total = (int) ($pagination['total'] ?? 0);

        return [
            'items'      => $items,
            'total'      => $total,
            'pagination' => [
                'page'  => max(1, (int) ($pagination['page'] ?? 1)),
                'pages' => max(0, (int) ($pagination['pages'] ?? 0)),
                'total' => $total,
            ],
        ];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, pagination: array{page: int, pages: int, total: int}|null}
     */
    private static function instructors(string $query, int $page, int $perPage): array
    {
        $like = '%' . self::escapeLike($query) . '%';
        $where = 'WHERE EXISTS (SELECT 1 FROM nv_courses c WHERE c.instructor_id = u.id AND c.status = "published")';
        $params = [];

        if ($query !== '') {
            $where .= ' AND (u.first_name LIKE ? OR u.last_name LIKE ? OR CONCAT(u.first_name, " ", u.last_name) LIKE ? OR u.bio LIKE ?)';
            $params = [$like, $like, $like, $like];
        }

        try {
            $total = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_users u ' . $where,
                $params
            );
            $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
            $page   = $pages > 0 ? min($page, $pages) : 1;
            $offset = ($page - 1) * $perPage;

            $rows = Database::fetchAll(
                'SELECT u.id, u.first_name, u.last_name, u.bio,
                        (SELECT COUNT(*) FROM nv_courses c
                         WHERE c.instructor_id = u.id AND c.status = "published") AS course_count
                 FROM nv_users u ' . $where . '
                 ORDER BY course_count DESC, u.id ASC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $params
            );
        } catch (Throwable $exception) {
            return self::emptyBucket();
        }

        $items = [];

        foreach ($rows as $row) {
            $name = trim((string) $row['first_name'] . ' ' . (string) $row['last_name']);
            $items[] = [
                'type'    => 'instructor',
                'id'      => (int) $row['id'],
                'title'   => $name,
                'url'     => url('instructors/' . (int) $row['id']),
                'excerpt' => mb_substr(trim((string) ($row['bio'] ?? '')), 0, 140),
                'meta'    => (string) __('phase14.search.course_count', ['count' => (int) $row['course_count']]),
                'image'   => '',
                'initial' => self::initials($name),
                'badge'   => (string) __('phase14.search.types.instructors'),
            ];
        }

        return [
            'items'      => $items,
            'total'      => $total,
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
        ];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, pagination: array{page: int, pages: int, total: int}|null}
     */
    private static function paths(string $query, int $page, int $perPage): array
    {
        $like   = '%' . self::escapeLike($query) . '%';
        $where  = 'WHERE p.status = "published"';
        $params = [];

        if ($query !== '') {
            $where .= ' AND (p.title_ar LIKE ? OR p.summary_ar LIKE ?)';
            $params = [$like, $like];
        }

        try {
            $total = (int) Database::scalar('SELECT COUNT(*) FROM nv_learning_paths p ' . $where, $params);
            $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
            $page   = $pages > 0 ? min($page, $pages) : 1;
            $offset = ($page - 1) * $perPage;

            $rows = Database::fetchAll(
                'SELECT p.*, (SELECT COUNT(*) FROM nv_learning_path_courses pc WHERE pc.path_id = p.id) AS course_count
                 FROM nv_learning_paths p ' . $where . '
                 ORDER BY p.sort_order ASC, p.id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $params
            );
        } catch (Throwable $exception) {
            return self::emptyBucket();
        }

        $items = [];

        foreach ($rows as $row) {
            $title = (string) ($row['title_ar'] ?? '');
            $items[] = [
                'type'    => 'path',
                'id'      => (int) $row['id'],
                'title'   => $title,
                'url'     => url('paths/' . (string) $row['slug']),
                'excerpt' => (string) ($row['summary_ar'] ?? ''),
                'meta'    => (string) __('phase14.search.course_count', ['count' => (int) $row['course_count']]),
                'image'   => CourseMedia::pathCoverUrl((int) $row['id'], $row['image_path'] ?? null),
                'badge'   => (string) __('phase14.search.types.paths'),
            ];
        }

        return [
            'items'      => $items,
            'total'      => $total,
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
        ];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, pagination: array{page: int, pages: int, total: int}|null}
     */
    private static function categories(string $query, int $page, int $perPage): array
    {
        $like   = '%' . self::escapeLike($query) . '%';
        $where  = 'WHERE cat.is_active = 1';
        $params = [];

        if ($query !== '') {
            $where .= ' AND (cat.title_ar LIKE ?)';
            $params = [$like];
        }

        try {
            $total = (int) Database::scalar('SELECT COUNT(*) FROM nv_course_categories cat ' . $where, $params);
            $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
            $page   = $pages > 0 ? min($page, $pages) : 1;
            $offset = ($page - 1) * $perPage;

            $rows = Database::fetchAll(
                'SELECT cat.*,
                        (SELECT COUNT(*) FROM nv_course_category cc
                         INNER JOIN nv_courses c ON c.id = cc.course_id AND c.status = "published"
                         WHERE cc.category_id = cat.id) AS course_count
                 FROM nv_course_categories cat ' . $where . '
                 ORDER BY cat.sort_order ASC, cat.id ASC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $params
            );
        } catch (Throwable $exception) {
            return self::emptyBucket();
        }

        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'type'    => 'category',
                'id'      => (int) $row['id'],
                'title'   => (string) ($row['title_ar'] ?? ''),
                'url'     => url('courses') . '?category=' . rawurlencode((string) $row['slug']),
                'excerpt' => (string) ($row['description_ar'] ?? ''),
                'meta'    => (string) __('phase14.search.course_count', ['count' => (int) $row['course_count']]),
                'image'   => '',
                'icon'    => (string) ($row['icon'] ?? 'spark'),
                'badge'   => (string) __('phase14.search.types.categories'),
            ];
        }

        return [
            'items'      => $items,
            'total'      => $total,
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
        ];
    }

    /**
     * Free public lessons only. A paid body never appears in search results.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, pagination: array{page: int, pages: int, total: int}|null}
     */
    private static function lessons(string $query, int $page, int $perPage, int $viewerId = 0): array
    {
        $like = '%' . self::escapeLike($query) . '%';

        $enrolledExists = $viewerId > 0
            ? 'EXISTS (SELECT 1 FROM nv_course_enrollments e
                       WHERE e.course_id = c.id AND e.user_id = ?
                         AND e.status IN ("active", "completed"))'
            : '0 = 1';

        $accessSql = '(c.is_free = 1 OR l.is_free = 1 OR ' . $enrolledExists . ')';
        $where  = 'WHERE c.status = "published" AND l.is_visible = 1 AND ' . $accessSql;
        $params = $viewerId > 0 ? [$viewerId] : [];

        if ($query !== '') {
            $where .= ' AND (l.title_ar LIKE ? OR l.description_ar LIKE ?';

            if ($viewerId > 0) {
                // Lesson body text is searchable only for courses the viewer is
                // actively enrolled in, so paid content never leaks in results.
                $where .= ' OR (EXISTS (SELECT 1 FROM nv_course_enrollments e2
                                        WHERE e2.course_id = c.id AND e2.user_id = ?
                                          AND e2.status IN ("active", "completed"))
                                 AND l.content LIKE ?)';
            }

            $where .= ')';
            $params[] = $like;
            $params[] = $like;

            if ($viewerId > 0) {
                $params[] = $viewerId;
                $params[] = $like;
            }
        }

        try {
            $total = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_lessons l
                 INNER JOIN nv_courses c ON c.id = l.course_id ' . $where,
                $params
            );
            $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
            $page   = $pages > 0 ? min($page, $pages) : 1;
            $offset = ($page - 1) * $perPage;

            $selectParams = $params;
            $enrolledSelect = $viewerId > 0
                ? 'EXISTS (SELECT 1 FROM nv_course_enrollments e3
                           WHERE e3.course_id = c.id AND e3.user_id = ?
                             AND e3.status IN ("active", "completed")) AS is_enrolled'
                : '0 AS is_enrolled';

            if ($viewerId > 0) {
                array_unshift($selectParams, $viewerId);
            }

            $rows = Database::fetchAll(
                'SELECT l.id, l.title_ar, l.description_ar,
                        l.duration_seconds, c.slug, c.title_ar AS course_title_ar,
                        c.is_free AS course_is_free, l.is_free AS lesson_is_free,
                        ' . $enrolledSelect . '
                 FROM nv_course_lessons l
                 INNER JOIN nv_courses c ON c.id = l.course_id ' . $where . '
                 ORDER BY l.id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $selectParams
            );
        } catch (Throwable $exception) {
            return self::emptyBucket();
        }

        $items = [];

        foreach ($rows as $row) {
            $courseTitle = (string) ($row['course_title_ar'] ?? '');
            $isEnrolled = (int) ($row['is_enrolled'] ?? 0) === 1;
            $isFree = (int) ($row['course_is_free'] ?? 0) === 1 || (int) ($row['lesson_is_free'] ?? 0) === 1;
            $meta = $courseTitle;

            if ($viewerId > 0) {
                $meta .= ' • ' . __($isEnrolled ? 'phase24.search.enrolled'
                    : ($isFree ? 'phase24.search.free_preview' : 'phase24.search.enrolled_only'));
            }

            $items[] = [
                'type'    => 'lesson',
                'id'      => (int) $row['id'],
                'title'   => (string) ($row['title_ar'] ?? ''),
                'url'     => url('courses/' . (string) $row['slug'] . '/lesson/' . (int) $row['id']),
                'excerpt' => (string) ($row['description_ar'] ?? ''),
                'meta'    => $meta,
                'image'   => '',
                'badge'   => (string) __('phase14.search.types.lessons'),
            ];
        }

        return [
            'items'      => $items,
            'total'      => $total,
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
        ];
    }

    /**
     * User-aware course questions search: only questions from courses the
     * viewer is enrolled in are ever returned.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, pagination: array{page: int, pages: int, total: int}|null}
     */
    private static function questions(string $query, int $page, int $perPage, int $viewerId): array
    {
        if ($viewerId <= 0
            || !Schema::hasTable('nv_course_questions')
            || !Schema::hasTable('nv_course_enrollments')
        ) {
            return self::emptyBucket();
        }

        $like = '%' . self::escapeLike($query) . '%';
        $where = 'WHERE c.status = "published"
                    AND EXISTS (SELECT 1 FROM nv_course_enrollments e
                                WHERE e.course_id = q.course_id AND e.user_id = ?
                                  AND e.status IN ("active", "completed"))';
        $params = [$viewerId];

        if ($query !== '') {
            $where .= ' AND (q.body LIKE ?';

            if (Schema::hasTable('nv_course_answers')) {
                $where .= ' OR EXISTS (SELECT 1 FROM nv_course_answers a
                                       WHERE a.question_id = q.id AND a.body LIKE ?)';
            }

            $where .= ')';
            $params[] = $like;

            if (Schema::hasTable('nv_course_answers')) {
                $params[] = $like;
            }
        }

        try {
            $total = (int) Database::scalar(
                'SELECT COUNT(*)
                 FROM nv_course_questions q
                 INNER JOIN nv_courses c ON c.id = q.course_id ' . $where,
                $params
            );
            $pages  = $total > 0 ? (int) ceil($total / $perPage) : 0;
            $page   = $pages > 0 ? min($page, $pages) : 1;
            $offset = ($page - 1) * $perPage;

            $answerCount = Schema::hasTable('nv_course_answers')
                ? '(SELECT COUNT(*) FROM nv_course_answers a WHERE a.question_id = q.id)'
                : '0';

            $rows = Database::fetchAll(
                'SELECT q.id, q.course_id, q.body, q.status, q.created_at,
                        c.slug, c.title_ar AS course_title_ar,
                        ' . $answerCount . ' AS answer_count
                 FROM nv_course_questions q
                 INNER JOIN nv_courses c ON c.id = q.course_id ' . $where . '
                 ORDER BY q.id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $params
            );
        } catch (Throwable $exception) {
            return self::emptyBucket();
        }

        $items = [];

        foreach ($rows as $row) {
            $body = trim((string) ($row['body'] ?? ''));
            $items[] = [
                'type'    => 'question',
                'id'      => (int) $row['id'],
                'title'   => mb_strimwidth($body, 0, 90, '…'),
                'url'     => url('courses/' . (string) $row['slug']) . '#questions',
                'excerpt' => '',
                'meta'    => trim('' . (string) ($row['course_title_ar'] ?? '') . ' • '
                    . __('phase24.search.answers_count', ['count' => (int) ($row['answer_count'] ?? 0)])),
                'image'   => '',
                'badge'   => (string) __('phase14.search.types.questions'),
            ];
        }

        return [
            'items'      => $items,
            'total'      => $total,
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $total],
        ];
    }

    /**
     * @param array<int, int> $courseIds
     * @return array<int, array{average: float, count: int}>
     */
    private static function ratings(array $courseIds): array
    {
        if ($courseIds === [] || !Schema::hasTable('nv_course_reviews')) {
            return [];
        }

        try {
            $rows = Database::fetchAll(
                'SELECT course_id, ROUND(AVG(rating), 1) AS average, COUNT(*) AS total
                 FROM nv_course_reviews
                 WHERE status = "published"
                   AND course_id IN (' . implode(',', array_fill(0, count($courseIds), '?')) . ')
                 GROUP BY course_id',
                $courseIds
            );
        } catch (Throwable $exception) {
            return [];
        }

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row['course_id']] = [
                'average' => (float) $row['average'],
                'count'   => (int) $row['total'],
            ];
        }

        return $map;
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, pagination: null}
     */
    private static function emptyBucket(): array
    {
        return ['items' => [], 'total' => 0, 'pagination' => null];
    }


    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $letters = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            if ($part !== '') {
                $letters .= mb_substr($part, 0, 1);
            }
        }

        return $letters === '' ? '?' : mb_strtoupper($letters);
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
