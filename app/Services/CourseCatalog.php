<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Public homepage catalogue queries.
 *
 * Every method here is read-only over published rows and never touches the
 * administrative authorization graph. The homepage is open to guests, so the
 * only visibility rule is `status = published`; lesson aggregates count only
 * visible lessons.
 */
final class CourseCatalog
{
    public const VIEW_DEBOUNCE_SECONDS = 21600;

    private static function cardSelect(): string
    {
        return 'SELECT c.id, c.title_ar, c.title_en, c.slug, c.summary_ar, c.summary_en,
                c.level, c.duration, c.price, c.discount_price,
                ' . CoursePricing::dateSelect('c') . ', c.image_path,
                c.status, c.is_free, c.is_featured, c.views_count,
                c.sort_order, c.instructor_id, c.created_at, c.updated_at,
                i.first_name AS instructor_first_name,
                i.last_name AS instructor_last_name,
                (SELECT COUNT(*) FROM nv_course_lessons l
                 WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                (SELECT COALESCE(SUM(l.duration_seconds), 0) FROM nv_course_lessons l
                 WHERE l.course_id = c.id AND l.is_visible = 1) AS total_seconds
         FROM nv_courses c
         LEFT JOIN nv_users i ON i.id = c.instructor_id';
    }

    /**
     * Active categories with their published-course counts.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function categories(): array
    {
        $rows = Database::fetchAll(
            'SELECT cat.id, cat.slug, cat.title_ar, cat.title_en, cat.icon,
                    (SELECT COUNT(*) FROM nv_course_category cc
                     INNER JOIN nv_courses c ON c.id = cc.course_id
                     WHERE cc.category_id = cat.id AND c.status = ?) AS courses_count
             FROM nv_course_categories cat
             WHERE cat.is_active = 1
             ORDER BY cat.sort_order ASC, cat.id ASC',
            [AdminCourses::STATUS_PUBLISHED]
        );

        return array_map(static function (array $row): array {
            return [
                'id'           => (int) $row['id'],
                'slug'         => (string) $row['slug'],
                'title'        => self::localized($row),
                'icon'         => (string) ($row['icon'] ?? 'spark'),
                'courses_count'=> (int) ($row['courses_count'] ?? 0),
            ];
        }, $rows);
    }

    /**
     * Published courses for one homepage rail.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rail(string $mode, int $limit = 4): array
    {
        $limit = max(1, min(12, $limit));

        $conditions = ['c.status = ?'];
        $params     = [AdminCourses::STATUS_PUBLISHED];
        $order      = 'c.sort_order ASC, c.id DESC';

        if ($mode === 'featured') {
            $conditions[] = 'c.is_featured = 1';
            $order        = 'c.sort_order ASC, c.id DESC';
        } elseif ($mode === 'free') {
            $conditions[] = 'c.is_free = 1';
        } elseif ($mode === 'newest') {
            $order = 'c.created_at DESC, c.id DESC';
        } elseif ($mode === 'views') {
            $order = 'c.views_count DESC, c.id DESC';
        } else {
            return [];
        }

        return Database::fetchAll(
            self::cardSelect() . '
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY ' . $order . '
             LIMIT ' . $limit,
            $params
        );
    }

    /**
     * Published courses to recommend next to one course. Courses that share a
     * category come first, then the most viewed ones. The current course is
     * always excluded and visibility stays `published`-only.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function related(int $courseId, int $limit = 3): array
    {
        if ($courseId <= 0) {
            return [];
        }

        $limit = max(1, min(6, $limit));

        $categoryIds = Database::fetchAll(
            'SELECT category_id FROM nv_course_category WHERE course_id = ?',
            [$courseId]
        );

        $ids = array_map(static fn (array $row): int => (int) $row['category_id'], $categoryIds);
        $match = '0';

        if ($ids !== []) {
            $match = 'EXISTS (SELECT 1 FROM nv_course_category cc
                      WHERE cc.course_id = c.id AND cc.category_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . '))';
        }

        return Database::fetchAll(
            self::cardSelect() . '
             WHERE c.status = ? AND c.id <> ?
             ORDER BY ' . $match . ' DESC, c.views_count DESC, c.id DESC
             LIMIT ' . $limit,
            array_merge([AdminCourses::STATUS_PUBLISHED, $courseId], $ids)
        );
    }

    /**
     * Platform counters for the homepage strip.
     *
     * @return array{courses: int, lessons: int, students: int, instructors: int, views: int}
     */
    public static function stats(): array
    {
        $courses = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_courses WHERE status = ?',
            [AdminCourses::STATUS_PUBLISHED]
        );

        $lessons = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_course_lessons l
             INNER JOIN nv_courses c ON c.id = l.course_id
             WHERE c.status = ? AND l.is_visible = 1',
            [AdminCourses::STATUS_PUBLISHED]
        );

        $students = (int) Database::scalar(
            "SELECT COUNT(*) FROM nv_users u
             INNER JOIN nv_roles r ON r.id = u.role_id
             WHERE r.name = 'student' AND u.status = 'active'"
        );

        $instructors = (int) Database::scalar(
            "SELECT COUNT(*) FROM nv_users u
             INNER JOIN nv_roles r ON r.id = u.role_id
             WHERE r.name = 'instructor' AND u.status = 'active'"
        );

        $views = (int) Database::scalar(
            'SELECT COALESCE(SUM(views_count), 0) FROM nv_courses WHERE status = ?',
            [AdminCourses::STATUS_PUBLISHED]
        );

        return [
            'courses'     => $courses,
            'lessons'     => $lessons,
            'students'    => $students,
            'instructors' => $instructors,
            'views'       => $views,
        ];
    }

    /**
     * Count one published-course view, debounced per session so a refresh storm
     * cannot inflate the counter. The caller owns no transaction.
     */
    public static function trackView(int $courseId): void
    {
        if ($courseId <= 0) {
            return;
        }

        $key = 'nv_course_view_' . $courseId;
        $now = time();

        if (isset($_SESSION[$key]) && is_int($_SESSION[$key])
            && $now - $_SESSION[$key] < self::VIEW_DEBOUNCE_SECONDS
        ) {
            return;
        }

        Database::execute(
            'UPDATE nv_courses SET views_count = views_count + 1 WHERE id = ? AND status = ?',
            [$courseId, AdminCourses::STATUS_PUBLISHED]
        );

        if (isset($_SESSION)) {
            $_SESSION[$key] = $now;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function localized(array $row): string
    {
        $ar = (string) ($row['title_ar'] ?? '');
        $en = (string) ($row['title_en'] ?? '');

        return locale() === 'ar' ? $ar : ($en !== '' ? $en : $ar);
    }
}
