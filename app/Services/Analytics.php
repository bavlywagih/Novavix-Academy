<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Real, permission-scoped counts and short trend series for the admin
 * analytics page and the instructor dashboard. Optional tables return null
 * so the UI can print "Not Available" instead of inventing a number.
 */
final class Analytics
{
    /**
     * @return array<string, mixed>
     */
    public static function admin(): array
    {
        $metrics = [
            'students'        => 0,
            'students_active' => 0,
            'courses_published' => 0,
            'courses_draft'   => 0,
            'enrollments'     => 0,
            'completions'     => 0,
            'lessons'         => 0,
            'paths'           => 0,
            'lab_projects'    => null,
            'open_questions'  => null,
            'reviews'         => null,
            'avg_rating'      => null,
        ];

        try {
            $metrics['students'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id WHERE r.name = "student"'
            );
            $metrics['students_active'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id
                 WHERE r.name = "student" AND u.status = "active"'
            );
            $metrics['courses_published'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_courses WHERE status = "published"'
            );
            $metrics['courses_draft'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_courses WHERE status = "draft"'
            );
            $metrics['enrollments'] = (int) Database::scalar('SELECT COUNT(*) FROM nv_course_enrollments');
            $metrics['completions'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_enrollments WHERE completed_at IS NOT NULL'
            );
            $metrics['lessons'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_lessons WHERE is_visible = 1'
            );
            $metrics['paths'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_learning_paths WHERE status = "published"'
            );
        } catch (Throwable $exception) {
            // Counts stay at zero; the page still renders.
        }

        if (Schema::hasTable('nv_lab_projects')) {
            try {
                $metrics['lab_projects'] = (int) Database::scalar('SELECT COUNT(*) FROM nv_lab_projects');
            } catch (Throwable $exception) {
                $metrics['lab_projects'] = null;
            }
        }

        if (Questions::available()) {
            $metrics['open_questions'] = Questions::openCount();
        }

        if (Schema::hasTable('nv_course_reviews')) {
            try {
                $row = Database::fetch(
                    'SELECT COUNT(*) AS total, ROUND(AVG(rating), 1) AS average
                     FROM nv_course_reviews WHERE status = "published"'
                );
                $metrics['reviews'] = (int) ($row['total'] ?? 0);
                $metrics['avg_rating'] = (int) ($row['total'] ?? 0) > 0 ? (float) $row['average'] : null;
            } catch (Throwable $exception) {
                $metrics['reviews'] = null;
                $metrics['avg_rating'] = null;
            }
        }

        return [
            'metrics' => $metrics,
            'trends'  => [
                7  => self::trends(7),
                30 => self::trends(30),
                90 => self::trends(90),
            ],
            'series'  => self::series(14),
        ];
    }

    /**
     * @return array{new_students: int, enrollments: int, completions: int, reviews: int|null}
     */
    private static function trends(int $days): array
    {
        $days = max(1, min(365, $days));
        $result = ['new_students' => 0, 'enrollments' => 0, 'completions' => 0, 'reviews' => null];

        try {
            $result['new_students'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_users u
                 INNER JOIN nv_roles r ON r.id = u.role_id
                 WHERE r.name = "student" AND u.created_at >= DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)'
            );
            $result['enrollments'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_enrollments
                 WHERE created_at >= DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)'
            );
            $result['completions'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_enrollments
                 WHERE completed_at IS NOT NULL AND completed_at >= DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)'
            );
        } catch (Throwable $exception) {
            // Keep zeros.
        }

        if (Schema::hasTable('nv_course_reviews')) {
            try {
                $result['reviews'] = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_course_reviews
                     WHERE created_at >= DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)'
                );
            } catch (Throwable $exception) {
                $result['reviews'] = null;
            }
        }

        return $result;
    }

    /**
     * Zero-filled daily series for a lightweight CSS chart.
     *
     * @return array{labels: array<int, string>, enrollments: array<int, int>, completions: array<int, int>}
     */
    private static function series(int $days): array
    {
        $days   = max(1, min(60, $days));
        $labels = [];
        $enroll = [];
        $done   = [];

        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $labels[] = date('m/d', strtotime('-' . $offset . ' day'));
        }

        $enroll = self::daily('nv_course_enrollments', 'created_at', $days);
        $done   = self::daily('nv_course_enrollments', 'completed_at', $days);

        return ['labels' => $labels, 'enrollments' => $enroll, 'completions' => $done];
    }

    /**
     * @return array<int, int>
     */
    private static function daily(string $table, string $column, int $days): array
    {
        $counts = [];

        try {
            $rows = Database::fetchAll(
                'SELECT DATE(' . $column . ') AS day, COUNT(*) AS total
                 FROM ' . $table . '
                 WHERE ' . $column . ' IS NOT NULL
                   AND ' . $column . ' >= DATE_SUB(CURDATE(), INTERVAL ' . ($days - 1) . ' DAY)
                 GROUP BY DATE(' . $column . ')'
            );
        } catch (Throwable $exception) {
            $rows = [];
        }

        foreach ($rows as $row) {
            $counts[(string) $row['day']] = (int) $row['total'];
        }

        $series = [];

        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $day      = date('Y-m-d', strtotime('-' . $offset . ' day'));
            $series[] = $counts[$day] ?? 0;
        }

        return $series;
    }

    /**
     * @return array<string, mixed>
     */
    public static function instructor(int $userId): array
    {
        $empty = [
            'courses' => [],
            'metrics' => [
                'courses' => 0, 'students' => 0, 'enrollments' => 0, 'completions' => 0,
                'open_questions' => null, 'reviews' => null, 'avg_rating' => null, 'announcements' => null,
            ],
            'activity' => [],
        ];

        if ($userId <= 0) {
            return $empty;
        }

        try {
            $courses = Database::fetchAll(
                'SELECT c.id, c.slug, c.title_ar, c.title_en, c.status, c.updated_at,
                        (SELECT COUNT(*) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                        (SELECT COUNT(DISTINCT e.user_id) FROM nv_course_enrollments e
                         WHERE e.course_id = c.id) AS students,
                        (SELECT COUNT(*) FROM nv_course_enrollments e
                         WHERE e.course_id = c.id AND e.completed_at IS NOT NULL) AS completions,
                        (SELECT COUNT(*) FROM nv_lesson_progress p
                         WHERE p.course_id = c.id AND p.completed_at IS NOT NULL) AS completed_lessons,
                        (SELECT COUNT(*) FROM nv_course_questions q
                         WHERE q.course_id = c.id AND q.status = "open") AS open_questions'
                . (Schema::hasTable('nv_course_reviews') ? ',
                        (SELECT ROUND(AVG(r.rating), 1) FROM nv_course_reviews r
                         WHERE r.course_id = c.id AND r.status = "published") AS avg_rating,
                        (SELECT COUNT(*) FROM nv_course_reviews r
                         WHERE r.course_id = c.id AND r.status = "published") AS reviews' : '')
                . '
                 FROM nv_courses c
                 WHERE c.instructor_id = ?
                 ORDER BY c.updated_at DESC, c.id DESC',
                [$userId]
            );
        } catch (Throwable $exception) {
            return $empty;
        }

        $metrics = $empty['metrics'];
        $metrics['courses'] = count($courses);

        foreach ($courses as &$course) {
            $lessons = (int) $course['lesson_count'];
            $students = (int) $course['students'];
            $completed = (int) $course['completed_lessons'];
            $course['progress'] = ($lessons > 0 && $students > 0)
                ? min(100, (int) round($completed * 100 / ($lessons * $students)))
                : 0;
            $course['reviews'] = (int) ($course['reviews'] ?? 0);
            $course['avg_rating'] = isset($course['avg_rating']) && $course['avg_rating'] !== null
                ? (float) $course['avg_rating']
                : null;

            $metrics['students'] += $students;
            $metrics['enrollments'] += $students;
            $metrics['completions'] += (int) $course['completions'];

            if ($metrics['open_questions'] !== null) {
                $metrics['open_questions'] += (int) $course['open_questions'];
            } elseif (Questions::available()) {
                $metrics['open_questions'] = (int) $course['open_questions'];
            }
        }
        unset($course);

        // Distinct students can be lower than the sum across courses.
        try {
            $metrics['students'] = (int) Database::scalar(
                'SELECT COUNT(DISTINCT e.user_id)
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 WHERE c.instructor_id = ?',
                [$userId]
            );
        } catch (Throwable $exception) {
            // Keep the summed value.
        }

        if (Schema::hasTable('nv_course_reviews')) {
            try {
                $row = Database::fetch(
                    'SELECT COUNT(*) AS total, ROUND(AVG(r.rating), 1) AS average
                     FROM nv_course_reviews r
                     INNER JOIN nv_courses c ON c.id = r.course_id
                     WHERE c.instructor_id = ? AND r.status = "published"',
                    [$userId]
                );
                $metrics['reviews'] = (int) ($row['total'] ?? 0);
                $metrics['avg_rating'] = $metrics['reviews'] > 0 ? (float) $row['average'] : null;
            } catch (Throwable $exception) {
                // Keep null.
            }
        }

        if (Schema::hasTable('nv_course_announcements')) {
            try {
                $metrics['announcements'] = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_course_announcements a
                     INNER JOIN nv_courses c ON c.id = a.course_id
                     WHERE c.instructor_id = ?',
                    [$userId]
                );
            } catch (Throwable $exception) {
                $metrics['announcements'] = null;
            }
        }

        return [
            'courses'  => $courses,
            'metrics'  => $metrics,
            'activity' => self::instructorActivity($userId),
        ];
    }

    /**
     * @return array<int, array{type: string, text: string, course: string, date: string, url: string}>
     */
    private static function instructorActivity(int $userId): array
    {
        $activity = [];

        try {
            $enrollments = Database::fetchAll(
                'SELECT u.first_name, u.last_name, c.slug, c.title_ar, c.title_en, e.created_at
                 FROM nv_course_enrollments e
                 INNER JOIN nv_users u ON u.id = e.user_id
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 WHERE c.instructor_id = ?
                 ORDER BY e.created_at DESC
                 LIMIT 5',
                [$userId]
            );
        } catch (Throwable $exception) {
            $enrollments = [];
        }

        foreach ($enrollments as $row) {
            $activity[] = [
                'type'   => 'enrollment',
                'text'   => trim((string) $row['first_name'] . ' ' . (string) $row['last_name']),
                'course' => self::localized($row, 'title_ar', 'title_en'),
                'date'   => (string) $row['created_at'],
                'url'    => url('courses/' . (string) $row['slug']),
            ];
        }

        try {
            $questions = Database::fetchAll(
                'SELECT u.first_name, u.last_name, c.slug, c.title_ar, c.title_en, q.created_at
                 FROM nv_course_questions q
                 INNER JOIN nv_courses c ON c.id = q.course_id
                 INNER JOIN nv_users u ON u.id = q.user_id
                 WHERE c.instructor_id = ? AND q.status = "open"
                 ORDER BY q.created_at DESC
                 LIMIT 5',
                [$userId]
            );
        } catch (Throwable $exception) {
            $questions = [];
        }

        foreach ($questions as $row) {
            $activity[] = [
                'type'   => 'question',
                'text'   => trim((string) $row['first_name'] . ' ' . (string) $row['last_name']),
                'course' => self::localized($row, 'title_ar', 'title_en'),
                'date'   => (string) $row['created_at'],
                'url'    => url('courses/' . (string) $row['slug']) . '#questions',
            ];
        }

        usort($activity, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));

        return array_slice($activity, 0, 8);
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
