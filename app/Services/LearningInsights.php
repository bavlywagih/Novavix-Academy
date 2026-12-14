<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Phase 17D progress insights for the admin analytics page and the instructor
 * dashboard. Every query is aggregated from the real learning, assignment and
 * enrollment tables; optional Phase 16 tables degrade to null/empty values.
 *
 * Instructor reads are always scoped by nv_courses.instructor_id, and the
 * student detail page only resolves students enrolled in at least one course
 * owned by that instructor.
 */
final class LearningInsights
{
    /**
     * @return array{
     *   courses: array<int, array<string, mixed>>,
     *   top: array<int, array<string, mixed>>,
     *   behind: array<int, array<string, mixed>>,
     *   pending: array<int, array<string, mixed>>,
     *   metrics: array<string, int|float|null>,
     *   assignments: bool
     * }
     */
    public static function forAdmin(): array
    {
        return self::build(null);
    }

    /**
     * @return array{
     *   courses: array<int, array<string, mixed>>,
     *   top: array<int, array<string, mixed>>,
     *   behind: array<int, array<string, mixed>>,
     *   pending: array<int, array<string, mixed>>,
     *   metrics: array<string, int|float|null>,
     *   assignments: bool
     * }
     */
    public static function forInstructor(int $userId): array
    {
        return self::build($userId > 0 ? $userId : -1);
    }

    /**
     * @return array{
     *   courses: array<int, array<string, mixed>>,
     *   top: array<int, array<string, mixed>>,
     *   behind: array<int, array<string, mixed>>,
     *   pending: array<int, array<string, mixed>>,
     *   metrics: array<string, int|float|null>,
     *   assignments: bool
     * }
     */
    private static function build(?int $instructorId): array
    {
        $assignments = Schema::hasTable('nv_assignments')
            && Schema::hasTable('nv_assignment_submissions');

        $scopeSql    = $instructorId !== null ? ' AND c.instructor_id = ?' : '';
        $scopeParams = $instructorId !== null ? [$instructorId] : [];

        $empty = [
            'courses'     => [],
            'top'         => [],
            'behind'      => [],
            'pending'     => [],
            'most_viewed' => [],
            'dropoff'     => [],
            'metrics'     => [
                'courses'        => 0,
                'students'       => 0,
                'active_students'=> 0,
                'completions'    => 0,
                'pending_grading'=> 0,
                'avg_score'      => null,
                'avg_quiz_score' => null,
                'submission_rate'=> null,
                'late_students'  => null,
                'progress'       => 0,
            ],
            'assignments' => $assignments,
        ];

        try {
            $courses = Database::fetchAll(
                'SELECT c.id, c.slug, c.title_ar, c.status,
                        (SELECT COUNT(*) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                        (SELECT COUNT(*) FROM nv_course_enrollments e
                         WHERE e.course_id = c.id) AS students,
                        (SELECT COUNT(*) FROM nv_course_enrollments e
                         WHERE e.course_id = c.id AND e.completed_at IS NOT NULL) AS completions,
                        (SELECT COUNT(*) FROM nv_lesson_progress p
                         WHERE p.course_id = c.id AND p.completed_at IS NOT NULL
                           AND EXISTS (
                               SELECT 1 FROM nv_course_enrollments e2
                               WHERE e2.user_id = p.user_id AND e2.course_id = p.course_id
                           )) AS completed_lessons'
                . ($assignments
                    ? ',
                        (SELECT COUNT(*) FROM nv_assignment_submissions s
                         INNER JOIN nv_assignments a ON a.id = s.assignment_id
                         WHERE a.course_id = c.id AND s.status = "submitted") AS pending_grading,
                        (SELECT ROUND(AVG(s.score), 1) FROM nv_assignment_submissions s
                         INNER JOIN nv_assignments a ON a.id = s.assignment_id
                         WHERE a.course_id = c.id AND s.score IS NOT NULL) AS avg_score'
                    : ',
                        0 AS pending_grading,
                        NULL AS avg_score')
                . '
                 FROM nv_courses c
                 WHERE 1 = 1' . $scopeSql . '
                 ORDER BY students DESC, c.id DESC',
                $scopeParams
            );
        } catch (Throwable $exception) {
            return $empty;
        }

        $totalStudents = 0;
        $totalCompletions = 0;
        $pendingTotal = 0;
        $lessonUnits = 0;
        $completedUnits = 0;

        try {
            $totalStudents = (int) Database::scalar(
                'SELECT COUNT(DISTINCT e.user_id)
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 WHERE 1 = 1' . $scopeSql,
                $scopeParams
            );
        } catch (Throwable $exception) {
            $totalStudents = 0;
        }

        foreach ($courses as &$course) {
            $lessons   = (int) $course['lesson_count'];
            $students  = (int) $course['students'];
            $completed = (int) $course['completed_lessons'];

            $course['progress'] = ($lessons > 0 && $students > 0)
                ? min(100, (int) round($completed * 100 / ($lessons * $students)))
                : 0;
            $course['completion_rate'] = $students > 0
                ? min(100, (int) round((int) $course['completions'] * 100 / $students))
                : 0;
            $course['avg_score'] = $course['avg_score'] !== null ? (float) $course['avg_score'] : null;
            $course['pending_grading'] = (int) $course['pending_grading'];

            $totalCompletions += (int) $course['completions'];
            $pendingTotal     += $course['pending_grading'];
            $lessonUnits      += $lessons * $students;
            $completedUnits   += $completed;
        }
        unset($course);

        $top    = [];
        $behind = [];

        try {
            $rows = Database::fetchAll(
                'SELECT e.user_id, e.last_activity_at, e.created_at AS enrolled_at,
                        u.first_name, u.last_name,
                        c.id AS course_id, c.slug, c.title_ar,
                        (SELECT COUNT(*) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                        (SELECT COUNT(*) FROM nv_lesson_progress p
                         WHERE p.user_id = e.user_id AND p.course_id = c.id
                           AND p.completed_at IS NOT NULL) AS completed_lessons
                 FROM nv_course_enrollments e
                 INNER JOIN nv_users u ON u.id = e.user_id
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 WHERE 1 = 1' . $scopeSql . '
                 ORDER BY e.updated_at DESC, e.id DESC
                 LIMIT 500',
                $scopeParams
            );
        } catch (Throwable $exception) {
            $rows = [];
        }

        foreach ($rows as $row) {
            $lessons = (int) $row['lesson_count'];
            $done    = (int) $row['completed_lessons'];
            $row['percent'] = $lessons > 0 ? min(100, (int) round($done * 100 / $lessons)) : 0;
            $row['name'] = trim((string) $row['first_name'] . ' ' . (string) $row['last_name']);
            $row['last_seen'] = (string) ($row['last_activity_at'] ?? $row['enrolled_at'] ?? '');

            if ($row['percent'] > 0) {
                $top[] = $row;
            }

            if ($row['percent'] < 100) {
                $behind[] = $row;
            }
        }

        usort($top, static function (array $a, array $b): int {
            return [$b['percent'], (int) $b['completed_lessons'], (string) $b['last_seen']]
                <=> [$a['percent'], (int) $a['completed_lessons'], (string) $a['last_seen']];
        });
        usort($behind, static function (array $a, array $b): int {
            return [$a['percent'], (string) $a['last_seen']]
                <=> [$b['percent'], (string) $b['last_seen']];
        });

        $top    = array_slice($top, 0, 8);
        $behind = array_slice($behind, 0, 8);

        $pending = [];

        if ($assignments) {
            try {
                $pending = Database::fetchAll(
                    'SELECT a.id, a.title_ar, a.due_at,
                            c.id AS course_id, c.slug, c.title_ar AS course_title_ar,
                            (SELECT COUNT(*) FROM nv_assignment_submissions s
                             WHERE s.assignment_id = a.id AND s.status = "submitted") AS pending_count
                     FROM nv_assignments a
                     INNER JOIN nv_courses c ON c.id = a.course_id
                     WHERE a.is_published = 1' . $scopeSql . '
                     HAVING pending_count > 0
                     ORDER BY pending_count DESC, (a.due_at IS NULL) ASC, a.due_at ASC, a.id DESC
                     LIMIT 10',
                    $scopeParams
                );
            } catch (Throwable $exception) {
                $pending = [];
            }
        }

        $avgScore = null;

        if ($assignments) {
            try {
                $avg = Database::scalar(
                    'SELECT ROUND(AVG(s.score), 1)
                     FROM nv_assignment_submissions s
                     INNER JOIN nv_assignments a ON a.id = s.assignment_id
                     INNER JOIN nv_courses c ON c.id = a.course_id
                     WHERE s.score IS NOT NULL' . $scopeSql,
                    $scopeParams
                );
                $avgScore = $avg !== null ? (float) $avg : null;
            } catch (Throwable $exception) {
                $avgScore = null;
            }
        }

        $mostViewed = [];
        $dropoff = [];

        if (Schema::hasTable('nv_lesson_progress')) {
            try {
                $mostViewed = Database::fetchAll(
                    'SELECT l.id, l.title_ar, c.id AS course_id, c.slug, c.title_ar AS course_title_ar,
                            COUNT(DISTINCT p.user_id) AS viewers,
                            COUNT(DISTINCT CASE WHEN p.completed_at IS NOT NULL THEN p.user_id END) AS completions
                     FROM nv_lesson_progress p
                     INNER JOIN nv_course_lessons l ON l.id = p.lesson_id
                     INNER JOIN nv_courses c ON c.id = l.course_id
                     WHERE 1 = 1' . $scopeSql . '
                     GROUP BY l.id, l.title_ar, c.id, c.slug, c.title_ar
                     ORDER BY viewers DESC, l.id DESC
                     LIMIT 5',
                    $scopeParams
                );
            } catch (Throwable $exception) {
                $mostViewed = [];
            }

            try {
                $rows = Database::fetchAll(
                    'SELECT d.id, d.title_ar, d.course_id, d.slug, d.course_title_ar,
                            d.started, d.completed
                     FROM (
                         SELECT l.id, l.title_ar, c.id AS course_id, c.slug,
                                c.title_ar AS course_title_ar,
                                COUNT(DISTINCT p.user_id) AS started,
                                COUNT(DISTINCT CASE WHEN p.completed_at IS NOT NULL THEN p.user_id END) AS completed
                         FROM nv_lesson_progress p
                         INNER JOIN nv_course_lessons l ON l.id = p.lesson_id
                         INNER JOIN nv_courses c ON c.id = l.course_id
                         WHERE 1 = 1' . $scopeSql . '
                         GROUP BY l.id, l.title_ar, c.id, c.slug, c.title_ar
                     ) d
                     WHERE d.started > d.completed
                     ORDER BY (d.started - d.completed) DESC, d.id DESC
                     LIMIT 5',
                    $scopeParams
                );

                foreach ($rows as $row) {
                    $started = (int) $row['started'];
                    $completed = (int) $row['completed'];
                    $row['started'] = $started;
                    $row['completed'] = $completed;
                    $row['dropped'] = max(0, $started - $completed);
                    $row['drop_percent'] = $started > 0
                        ? (int) round($row['dropped'] * 100 / $started)
                        : 0;
                    $dropoff[] = $row;
                }
            } catch (Throwable $exception) {
                $dropoff = [];
            }
        }

        foreach ($mostViewed as &$viewedRow) {
            $viewedRow['viewers'] = (int) $viewedRow['viewers'];
            $viewedRow['completions'] = (int) $viewedRow['completions'];
        }
        unset($viewedRow);

        $activeStudents = 0;

        try {
            $activeStudents = (int) Database::scalar(
                'SELECT COUNT(DISTINCT e.user_id)
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 WHERE COALESCE(e.last_activity_at, e.updated_at, e.created_at) >= DATE_SUB(NOW(), INTERVAL 30 DAY)'
                . $scopeSql,
                $scopeParams
            );
        } catch (Throwable $exception) {
            $activeStudents = 0;
        }

        $avgQuizScore = null;

        if (Schema::hasTable('nv_quiz_attempts') && Schema::hasTable('nv_quizzes')) {
            try {
                $quizAvg = Database::scalar(
                    'SELECT ROUND(AVG(qa.percent), 1)
                     FROM nv_quiz_attempts qa
                     INNER JOIN nv_quizzes q ON q.id = qa.quiz_id
                     INNER JOIN nv_courses c ON c.id = q.course_id
                     WHERE qa.submitted_at IS NOT NULL' . $scopeSql,
                    $scopeParams
                );
                $avgQuizScore = $quizAvg !== null ? (float) $quizAvg : null;
            } catch (Throwable $exception) {
                $avgQuizScore = null;
            }
        }

        $submissionRate = null;
        $lateStudents = null;

        if ($assignments) {
            try {
                $expected = (int) Database::scalar(
                    'SELECT COALESCE(SUM((
                                SELECT COUNT(*) FROM nv_course_enrollments e
                                WHERE e.course_id = a.course_id
                                  AND e.status IN ("active", "completed")
                             )), 0)
                     FROM nv_assignments a
                     INNER JOIN nv_courses c ON c.id = a.course_id
                     WHERE a.is_published = 1' . $scopeSql,
                    $scopeParams
                );

                if ($expected > 0) {
                    $submitted = (int) Database::scalar(
                        'SELECT COUNT(DISTINCT s.assignment_id, s.user_id)
                         FROM nv_assignment_submissions s
                         INNER JOIN nv_assignments a ON a.id = s.assignment_id
                         INNER JOIN nv_courses c ON c.id = a.course_id
                         INNER JOIN nv_course_enrollments e
                             ON e.course_id = a.course_id AND e.user_id = s.user_id
                            AND e.status IN ("active", "completed")
                         WHERE a.is_published = 1' . $scopeSql,
                        $scopeParams
                    );
                    $submissionRate = min(100, (int) round($submitted * 100 / $expected));
                } else {
                    $submissionRate = 0;
                }
            } catch (Throwable $exception) {
                $submissionRate = null;
            }

            try {
                $lateStudents = (int) Database::scalar(
                    'SELECT COUNT(DISTINCT late.user_id) FROM (
                        SELECT s.user_id
                        FROM nv_assignment_submissions s
                        INNER JOIN nv_assignments a ON a.id = s.assignment_id
                        INNER JOIN nv_courses c ON c.id = a.course_id
                        WHERE a.is_published = 1 AND a.due_at IS NOT NULL
                          AND s.submitted_at > a.due_at' . $scopeSql . '
                        UNION
                        SELECT e.user_id
                        FROM nv_assignments a
                        INNER JOIN nv_courses c ON c.id = a.course_id
                        INNER JOIN nv_course_enrollments e
                            ON e.course_id = a.course_id AND e.status IN ("active", "completed")
                        WHERE a.is_published = 1 AND a.due_at IS NOT NULL AND a.due_at < NOW()
                          AND NOT EXISTS (
                              SELECT 1 FROM nv_assignment_submissions s2
                              WHERE s2.assignment_id = a.id AND s2.user_id = e.user_id
                          )' . $scopeSql . '
                     ) late',
                    array_merge($scopeParams, $scopeParams)
                );
            } catch (Throwable $exception) {
                $lateStudents = null;
            }
        }

        $distinctStudents = 0;

        try {
            $distinctStudents = (int) Database::scalar(
                'SELECT COUNT(DISTINCT e.user_id)
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 WHERE 1 = 1' . $scopeSql,
                $scopeParams
            );
        } catch (Throwable $exception) {
            $distinctStudents = $totalStudents;
        }

        return [
            'courses'     => array_map(static function (array $course): array {
                $course['id'] = (int) $course['id'];
                $course['lesson_count'] = (int) $course['lesson_count'];
                $course['students'] = (int) $course['students'];
                $course['completions'] = (int) $course['completions'];
                $course['completed_lessons'] = (int) $course['completed_lessons'];

                return $course;
            }, $courses),
            'top'         => $top,
            'behind'      => $behind,
            'pending'     => $pending,
            'most_viewed' => $mostViewed,
            'dropoff'     => $dropoff,
            'metrics'     => [
                'courses'         => count($courses),
                'students'        => $distinctStudents,
                'active_students' => $activeStudents,
                'completions'     => $totalCompletions,
                'pending_grading' => $pendingTotal,
                'avg_score'       => $avgScore,
                'avg_quiz_score'  => $avgQuizScore,
                'submission_rate' => $submissionRate,
                'late_students'   => $lateStudents,
                'progress'        => $lessonUnits > 0
                    ? min(100, (int) round($completedUnits * 100 / $lessonUnits))
                    : 0,
            ],
            'assignments' => $assignments,
        ];
    }

    /**
     * Read-only student detail for an instructor. Returns null unless the
     * student is enrolled in at least one course owned by the instructor.
     *
     * @return array{
     *   student: array<string, mixed>,
     *   courses: array<int, array<string, mixed>>,
     *   assignments: array<int, array<string, mixed>>,
     *   metrics: array<string, int|float>
     * }|null
     */
    public static function instructorStudent(int $instructorId, int $studentId): ?array
    {
        if ($instructorId <= 0 || $studentId <= 0) {
            return null;
        }

        try {
            $student = Database::fetch(
                'SELECT u.id, u.first_name, u.last_name, u.created_at, u.status
                 FROM nv_users u
                 INNER JOIN nv_roles r ON r.id = u.role_id
                 WHERE u.id = ? AND r.name = "student"
                 LIMIT 1',
                [$studentId]
            );

            if ($student === null) {
                return null;
            }

            $courses = Database::fetchAll(
                'SELECT c.id, c.slug, c.title_ar, c.status,
                        e.created_at AS enrolled_at, e.last_activity_at, e.completed_at,
                        (SELECT COUNT(*) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                        (SELECT COUNT(*) FROM nv_lesson_progress p
                         WHERE p.user_id = e.user_id AND p.course_id = c.id
                           AND p.completed_at IS NOT NULL) AS completed_lessons
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 WHERE e.user_id = ? AND c.instructor_id = ?
                 ORDER BY COALESCE(e.last_activity_at, e.created_at) DESC, e.id DESC',
                [$studentId, $instructorId]
            );
        } catch (Throwable $exception) {
            return null;
        }

        if ($courses === []) {
            return null;
        }

        $totalLessons = 0;
        $completedLessons = 0;
        $completedCourses = 0;

        foreach ($courses as &$course) {
            $lessons = (int) $course['lesson_count'];
            $done    = (int) $course['completed_lessons'];
            $course['percent'] = $lessons > 0 ? min(100, (int) round($done * 100 / $lessons)) : 0;
            $course['lesson_count'] = $lessons;
            $course['completed_lessons'] = $done;
            $totalLessons += $lessons;
            $completedLessons += $done;

            if ($course['completed_at'] !== null) {
                $completedCourses++;
            }
        }
        unset($course);

        $assignments = [];

        if (Schema::hasTable('nv_assignments') && Schema::hasTable('nv_assignment_submissions')) {
            try {
                $assignments = Database::fetchAll(
                    'SELECT a.id, a.title_ar, a.max_score, a.due_at,
                            c.id AS course_id, c.slug, c.title_ar AS course_title_ar,
                            (SELECT COUNT(*) FROM nv_assignment_submissions s
                             WHERE s.assignment_id = a.id AND s.user_id = ?) AS attempt_count,
                            (SELECT MAX(s.score) FROM nv_assignment_submissions s
                             WHERE s.assignment_id = a.id AND s.user_id = ?) AS best_score,
                            (SELECT s.feedback FROM nv_assignment_submissions s
                             WHERE s.assignment_id = a.id AND s.user_id = ?
                               AND s.score IS NOT NULL
                             ORDER BY s.score DESC, s.graded_at DESC, s.id DESC LIMIT 1) AS feedback,
                            (SELECT s.graded_at FROM nv_assignment_submissions s
                             WHERE s.assignment_id = a.id AND s.user_id = ?
                               AND s.score IS NOT NULL
                             ORDER BY s.graded_at DESC, s.id DESC LIMIT 1) AS graded_at
                     FROM nv_assignments a
                     INNER JOIN nv_courses c ON c.id = a.course_id
                     WHERE c.instructor_id = ? AND a.is_published = 1
                       AND EXISTS (
                           SELECT 1 FROM nv_course_enrollments e
                           WHERE e.user_id = ? AND e.course_id = c.id
                       )
                     ORDER BY (a.due_at IS NULL) ASC, a.due_at ASC, a.id DESC',
                    [$studentId, $studentId, $studentId, $studentId, $instructorId, $studentId]
                );
            } catch (Throwable $exception) {
                $assignments = [];
            }
        }

        return [
            'student'     => $student,
            'courses'     => $courses,
            'assignments' => $assignments,
            'metrics'     => [
                'courses'           => count($courses),
                'completed_courses' => $completedCourses,
                'completed_lessons' => $completedLessons,
                'total_lessons'     => $totalLessons,
                'percent'           => $totalLessons > 0
                    ? min(100, (int) round($completedLessons * 100 / $totalLessons))
                    : 0,
            ],
        ];
    }
}
