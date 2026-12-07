<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Public learning-path reads.
 *
 * A path is visible only when it is published AND still contains at least one
 * published course. Course counts and durations are derived from visible
 * lessons on published courses; the editorial estimated_duration is displayed
 * as a fallback label when no lesson durations exist yet.
 *
 * Nothing here authorizes against the admin graph: the public pages are open
 * to guests and the visibility rule above is the complete filter.
 */
final class PathCatalog
{
    public const PER_PAGE = 12;
    public const MAX_SEARCH_LENGTH = 100;

    private const PATH_SELECT =
        'SELECT p.id, p.title_ar, p.title_en, p.slug, p.summary_ar, p.summary_en,
                p.description_ar, p.description_en, p.image_path, p.level,
                p.estimated_duration, p.category_id, p.status, p.sort_order,
                p.created_at, p.updated_at,
                cat.slug AS category_slug,
                cat.title_ar AS category_title_ar,
                cat.title_en AS category_title_en,
                cat.icon AS category_icon,
                (SELECT COUNT(*) FROM nv_learning_path_courses pc
                 INNER JOIN nv_courses c ON c.id = pc.course_id
                 WHERE pc.path_id = p.id AND c.status = ?) AS courses_count,
                (SELECT COALESCE(SUM(l.duration_seconds), 0)
                 FROM nv_learning_path_courses pc
                 INNER JOIN nv_courses c ON c.id = pc.course_id
                 INNER JOIN nv_course_lessons l
                        ON l.course_id = c.id AND l.is_visible = 1
                 WHERE pc.path_id = p.id AND c.status = ?) AS total_seconds
         FROM nv_learning_paths p
         LEFT JOIN nv_course_categories cat ON cat.id = p.category_id';

    private const VISIBLE =
        "p.status = ? AND EXISTS (
            SELECT 1 FROM nv_learning_path_courses pc
            INNER JOIN nv_courses c ON c.id = pc.course_id
            WHERE pc.path_id = p.id AND c.status = ?
        )";

    /**
     * @param array<string, mixed> $filters
     * @return array{ok: bool, items: array<int, array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, pages: int}}
     */
    public static function publicPaginate(array $filters = []): array
    {
        $state  = self::normalizeFilters($filters);
        $status = AdminCourses::STATUS_PUBLISHED;

        if (!$state['valid']) {
            return self::emptyResult($state['page']);
        }

        $where  = [$state['where'] === '' ? '1 = 1' : $state['where']];
        $where[] = self::VISIBLE;
        $sql    = implode(' AND ', $where);
        $params = array_merge($state['params'], [$status, $status]);

        $total = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_learning_paths p WHERE ' . $sql,
            $params
        );

        $perPage = self::PER_PAGE;
        $pages   = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page    = $pages > 0 ? min($state['page'], $pages) : 1;
        $offset  = ($page - 1) * $perPage;

        $rows = [];

        if ($total > 0) {
            $rows = Database::fetchAll(
                self::PATH_SELECT
                . ' WHERE ' . $sql
                . ' ORDER BY ' . $state['order']
                . ' LIMIT ' . $perPage . ' OFFSET ' . $offset,
                array_merge([$status, $status], $params)
            );
        }

        return [
            'ok'         => true,
            'items'      => array_map(static fn (array $row): array => self::pathView($row), $rows),
            'pagination' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'pages'    => $pages,
            ],
        ];
    }

    /**
     * The homepage rail: a short, ordered list of visible paths.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function home(int $limit = 3): array
    {
        $limit  = max(1, min(6, $limit));
        $status = AdminCourses::STATUS_PUBLISHED;

        $rows = Database::fetchAll(
            self::PATH_SELECT
            . ' WHERE ' . self::VISIBLE
            . ' ORDER BY p.sort_order ASC, p.created_at DESC, p.id DESC'
            . ' LIMIT ' . $limit,
            [$status, $status, $status, $status]
        );

        return array_map(static fn (array $row): array => self::pathView($row), $rows);
    }

    /**
     * Active categories that are actually used by at least one visible path.
     *
     * @return array<int, array{slug: string, title: string, icon: string, paths_count: int}>
     */
    public static function categories(): array
    {
        $status = AdminCourses::STATUS_PUBLISHED;
        $rows   = Database::fetchAll(
            'SELECT cat.id, cat.slug, cat.title_ar, cat.title_en, cat.icon,
                    (SELECT COUNT(*) FROM nv_learning_paths p
                     WHERE p.category_id = cat.id AND ' . self::VISIBLE . ') AS paths_count
             FROM nv_course_categories cat
             WHERE cat.is_active = 1
             ORDER BY cat.sort_order ASC, cat.id ASC',
            [$status, $status]
        );

        return array_values(array_filter(array_map(static function (array $row): array {
            return [
                'slug'        => (string) $row['slug'],
                'title'       => self::localized($row, 'title_ar', 'title_en'),
                'icon'        => (string) ($row['icon'] ?? 'spark'),
                'paths_count' => (int) ($row['paths_count'] ?? 0),
            ];
        }, $rows), static fn (array $row): bool => $row['paths_count'] > 0));
    }

    /**
     * One visible path and its published courses in roadmap order.
     *
     * @return array{ok: bool, path?: array<string, mixed>, courses?: array<int, array<string, mixed>>}
     */
    public static function publicBySlug(string $slug): array
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            return ['ok' => false];
        }

        $status = AdminCourses::STATUS_PUBLISHED;
        $row    = Database::fetch(
            self::PATH_SELECT . ' WHERE p.slug = ? AND ' . self::VISIBLE,
            [$status, $status, $slug, $status, $status]
        );

        if ($row === null) {
            return ['ok' => false];
        }

        $courseRows = Database::fetchAll(
            'SELECT c.id, c.title_ar, c.title_en, c.slug, c.summary_ar, c.summary_en,
                    c.level, c.duration, c.price, c.discount_price, c.image_path,
                    c.status, c.is_free, c.is_featured, c.views_count,
                    c.sort_order, c.instructor_id, c.created_at, c.updated_at,
                    i.first_name AS instructor_first_name,
                    i.last_name AS instructor_last_name,
                    (SELECT COUNT(*) FROM nv_course_lessons l
                     WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                    (SELECT COALESCE(SUM(l.duration_seconds), 0) FROM nv_course_lessons l
                     WHERE l.course_id = c.id AND l.is_visible = 1) AS total_seconds
             FROM nv_learning_path_courses pc
             INNER JOIN nv_courses c ON c.id = pc.course_id
             LEFT JOIN nv_users i ON i.id = c.instructor_id
             WHERE pc.path_id = ? AND c.status = ?
             ORDER BY pc.sort_order ASC, c.sort_order ASC, c.id ASC',
            [(int) $row['id'], $status]
        );

        $courses = CourseCards::map($courseRows);

        return [
            'ok'      => true,
            'path'    => self::pathView($row),
            'courses' => $courses,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function pathView(array $row): array
    {
        $id       = (int) ($row['id'] ?? 0);
        $level    = (string) ($row['level'] ?? '');
        $seconds  = max(0, (int) ($row['total_seconds'] ?? 0));
        $estimate = trim((string) ($row['estimated_duration'] ?? ''));
        $category = null;

        if ((string) ($row['category_slug'] ?? '') !== '') {
            $category = [
                'slug'  => (string) $row['category_slug'],
                'title' => self::localized($row, 'category_title_ar', 'category_title_en'),
                'icon'  => (string) ($row['category_icon'] ?? 'spark'),
                'url'   => url('courses') . '?category=' . rawurlencode((string) $row['category_slug']),
            ];
        }

        return [
            'id'                 => $id,
            'slug'               => (string) ($row['slug'] ?? ''),
            'url'                => url('paths/' . (string) ($row['slug'] ?? '')),
            'title'              => self::localized($row, 'title_ar', 'title_en'),
            'summary'            => self::localized($row, 'summary_ar', 'summary_en'),
            'description'        => self::localized($row, 'description_ar', 'description_en'),
            'image_url'          => CourseMedia::pathCoverUrl($id, self::nullable($row['image_path'] ?? null)),
            'level'              => $level,
            'level_label'        => $level === '' ? '' : (string) __('admin.courses.levels.' . $level),
            'category'           => $category,
            'courses_count'      => max(0, (int) ($row['courses_count'] ?? 0)),
            'total_seconds'      => $seconds,
            'total_time'         => CourseCards::durationLabel($seconds),
            'estimated_duration' => $estimate,
            'duration_label'     => $estimate !== '' ? $estimate : CourseCards::durationLabel($seconds),
            'sort_order'         => (int) ($row['sort_order'] ?? 0),
            'status'             => (string) ($row['status'] ?? ''),
            'created_at'         => (string) ($row['created_at'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{valid: bool, where: string, params: array<int, string>, order: string, page: int}
     */
    private static function normalizeFilters(array $filters): array
    {
        $valid    = true;
        $search   = '';
        $level    = '';
        $category = '';
        $sort     = 'default';
        $page     = 1;

        if (isset($filters['page']) && is_scalar($filters['page'])) {
            $page = max(1, (int) $filters['page']);
        }

        foreach (['q', 'level', 'category', 'sort'] as $key) {
            if (!array_key_exists($key, $filters) || $filters[$key] === null) {
                continue;
            }

            $value = $filters[$key];

            if (!is_scalar($value)) {
                $valid = false;
                continue;
            }

            $value = trim((string) $value);

            if ($key === 'q') {
                $search = mb_substr($value, 0, self::MAX_SEARCH_LENGTH);
            } elseif ($key === 'level') {
                $level = strtolower($value);
            } elseif ($key === 'category') {
                $category = strtolower($value);
            } else {
                $sort = strtolower($value);
            }
        }

        if ($level !== '' && !in_array($level, AdminCourses::LEVELS, true)) {
            $level = '';
        }

        if ($category !== ''
            && (mb_strlen($category) > AdminCourses::MAX_SLUG_LENGTH
                || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $category) !== 1)
        ) {
            $valid = false;
        }

        if (!in_array($sort, ['default', 'newest'], true)) {
            $sort = 'default';
        }

        $orders = [
            'default' => 'p.sort_order ASC, p.id DESC',
            'newest'  => 'p.created_at DESC, p.id DESC',
        ];

        $where  = [];
        $params = [];

        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where[] = '(p.title_ar LIKE ? OR p.title_en LIKE ? OR p.slug LIKE ?
                OR p.summary_ar LIKE ? OR p.summary_en LIKE ?
                OR p.description_ar LIKE ? OR p.description_en LIKE ?)';

            for ($index = 0; $index < 7; $index++) {
                $params[] = $like;
            }
        }

        if ($level !== '') {
            $where[]  = 'p.level = ?';
            $params[] = $level;
        }

        if ($category !== '') {
            $where[]  = 'EXISTS (SELECT 1 FROM nv_course_categories cat
                WHERE cat.id = p.category_id AND cat.slug = ?)';
            $params[] = $category;
        }

        return [
            'valid'  => $valid,
            'where'  => $where === [] ? '' : implode(' AND ', $where),
            'params' => $params,
            'order'  => $orders[$sort],
            'page'   => $page,
        ];
    }

    /**
     * @return array{ok: bool, items: array<int, array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, pages: int}}
     */
    private static function emptyResult(int $page): array
    {
        return [
            'ok'         => true,
            'items'      => [],
            'pagination' => [
                'page'     => max(1, $page),
                'per_page' => self::PER_PAGE,
                'total'    => 0,
                'pages'    => 0,
            ],
        ];
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private static function nullable($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function localized(array $row, string $arKey, string $enKey): string
    {
        $ar = (string) ($row[$arKey] ?? '');
        $en = (string) ($row[$enKey] ?? '');

        return locale() === 'ar' ? $ar : ($en !== '' ? $en : $ar);
    }
}
