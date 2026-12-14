<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use Throwable;

/**
 * Phase 22 course-scoped student management.
 *
 * Every read is authorized against one course and only returns students
 * enrolled in that exact course. The data is assembled from the real Phase 21
 * tables (enrollment, lesson progress, server-side watch evidence, questions,
 * answers and reviews). Missing optional tables degrade to explicit
 * "unavailable" values instead of guessed numbers.
 *
 * Progress semantics are unchanged from the learning service: only visible
 * lessons count, and a lesson is complete only when nv_lesson_progress has a
 * completed_at value. Opening a lesson is never treated as watching it.
 */
final class CourseStudents
{
    public const STATE_COMPLETED    = 'completed';
    public const STATE_NOT_STARTED  = 'not_started';
    public const STATE_UNKNOWN      = 'unknown';
    public const STATE_ACTIVE       = 'active';
    public const STATE_LOW_ACTIVITY = 'low_activity';
    public const STATE_INACTIVE     = 'inactive';

    public const DEFAULT_DAYS      = 30;
    public const DEFAULT_LOW       = 25;
    public const DEFAULT_NEAR      = 80;
    public const DEFAULT_PER_PAGE  = 20;
    public const MAX_EXPORT_ROWS   = 20000;
    public const TIMELINE_LIMIT    = 300;

    /** @var array<int, array<string, mixed>> */
    private static array $datasets = [];

    /** @var array<int, array<string, mixed>|null> */
    private static array $courses = [];

    /**
     * Drop the per-process course/dataset caches. Normal web requests are
     * short-lived, so this only matters for tests and long-running CLI workers
     * that insert fixture rows after an earlier read.
     */
    public static function flush(): void
    {
        self::$datasets = [];
        self::$courses = [];
    }

    /**
     * Super admins see every course. Admins need the same read permissions as
     * the admin course screens. Instructors only reach courses they own; a
     * legacy course without instructor_id is owned through created_by, exactly
     * like announcement management.
     *
     * @param array<string, mixed>|null $user
     */
    public static function canView(int $courseId, ?array $user): bool
    {
        if ($courseId <= 0 || $user === null) {
            return false;
        }

        $role = (string) ($user['role_name'] ?? '');

        if ($role === 'super_admin') {
            return true;
        }

        if ($role === 'admin') {
            return Auth::can('admin.access') && Auth::can('courses.view');
        }

        if ($role !== 'instructor') {
            return false;
        }

        $userId = (int) ($user['id'] ?? 0);

        if ($userId <= 0) {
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
     * @return array{id: int, slug: string, title: string, status: string, instructor_id: int|null}|null
     */
    public static function course(int $courseId): ?array
    {
        if ($courseId <= 0) {
            return null;
        }

        if (array_key_exists($courseId, self::$courses)) {
            return self::$courses[$courseId];
        }

        try {
            $row = Database::fetch(
                'SELECT id, slug, title_ar, status, instructor_id
                 FROM nv_courses WHERE id = ? LIMIT 1',
                [$courseId]
            );
        } catch (Throwable $exception) {
            $row = null;
        }

        if ($row === null) {
            return self::$courses[$courseId] = null;
        }

        return self::$courses[$courseId] = [
            'id'            => (int) $row['id'],
            'slug'          => (string) $row['slug'],
            'title'         => (string) $row['title_ar'],
            'status'        => (string) $row['status'],
            'instructor_id' => $row['instructor_id'] !== null ? (int) $row['instructor_id'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{q: string, class: string, sort: string, page: int, per_page: int, days: int, low: int, near: int}
     */
    public static function normalizeFilters(array $raw): array
    {
        $classes = [
            'all', self::STATE_ACTIVE, self::STATE_LOW_ACTIVITY, self::STATE_INACTIVE,
            self::STATE_NOT_STARTED, self::STATE_UNKNOWN, self::STATE_COMPLETED,
            'low_progress', 'near_completion', 'in_progress',
        ];
        $sorts = ['activity', 'activity_asc', 'progress_desc', 'progress_asc', 'name', 'enrolled'];

        $class = (string) ($raw['class'] ?? 'all');
        $sort  = (string) ($raw['sort'] ?? 'activity');
        $page  = (int) ($raw['page'] ?? 1);
        $per   = (int) ($raw['per_page'] ?? self::DEFAULT_PER_PAGE);
        $days  = (int) ($raw['days'] ?? self::DEFAULT_DAYS);
        $low   = (int) ($raw['low'] ?? self::DEFAULT_LOW);
        $near  = (int) ($raw['near'] ?? self::DEFAULT_NEAR);

        return [
            'q'        => mb_substr(trim((string) ($raw['q'] ?? '')), 0, 100, 'UTF-8'),
            'class'    => in_array($class, $classes, true) ? $class : 'all',
            'sort'     => in_array($sort, $sorts, true) ? $sort : 'activity',
            'page'     => max(1, min(100000, $page)),
            'per_page' => in_array($per, [20, 50, 100], true) ? $per : self::DEFAULT_PER_PAGE,
            'days'     => $days > 0 ? max(1, min(365, $days)) : self::DEFAULT_DAYS,
            'low'      => $low > 0 ? max(5, min(45, $low)) : self::DEFAULT_LOW,
            'near'     => $near > 0 ? max(55, min(95, $near)) : self::DEFAULT_NEAR,
        ];
    }

    /**
     * @param array{q: string, class: string, sort: string, page: int, per_page: int, days: int, low: int, near: int} $filters
     * @return array{
     *   available: bool,
     *   items: array<int, array<string, mixed>>,
     *   total: int,
     *   filtered: int,
     *   page: int,
     *   pages: int,
     *   per_page: int,
     *   counts: array<string, int>,
     *   thresholds: array{days: int, low: int, near: int, active_after: string, low_after: string}
     * }
     */
    public static function list(int $courseId, array $filters): array
    {
        $filters = self::normalizeFilters($filters);
        $dataset = self::dataset($courseId);

        if (($dataset['available'] ?? false) !== true) {
            return [
                'available'  => false,
                'items'      => [],
                'total'      => 0,
                'filtered'   => 0,
                'page'       => 1,
                'pages'      => 1,
                'per_page'   => $filters['per_page'],
                'counts'     => self::emptyCounts(),
                'thresholds' => self::thresholds($filters),
            ];
        }

        $rows = self::search($dataset['rows'], $filters['q']);
        $counts = self::classCounts($rows, $filters);
        $filtered = self::applyClass($rows, $filters['class'], $filters);
        $filtered = self::sortRows($filtered, $filters['sort']);

        $total = count($filtered);
        $pages = max(1, (int) ceil($total / $filters['per_page']));
        $page  = min($filters['page'], $pages);
        $items = array_map(
            static fn (array $row): array => $row + ['state' => self::stateForRow($row, $filters)],
            array_slice($filtered, ($page - 1) * $filters['per_page'], $filters['per_page'])
        );

        return [
            'available'  => true,
            'items'      => $items,
            'total'      => count($dataset['rows']),
            'filtered'   => $total,
            'page'       => $page,
            'pages'      => $pages,
            'per_page'   => $filters['per_page'],
            'counts'     => $counts,
            'thresholds' => self::thresholds($filters),
        ];
    }

    /**
     * Real aggregate dashboard for one course. The activity period only changes
     * the activity buckets; progress and completion always cover the whole
     * enrollment.
     *
     * @return array<string, mixed>
     */
    public static function dashboard(int $courseId, int $days = self::DEFAULT_DAYS, int $low = self::DEFAULT_LOW, int $near = self::DEFAULT_NEAR): array
    {
        $filters = self::normalizeFilters([
            'days' => $days,
            'low'  => $low,
            'near' => $near,
        ]);
        $dataset = self::dataset($courseId);

        $base = [
            'available'   => ($dataset['available'] ?? false) === true,
            'metrics'     => [
                'students'            => 0,
                'active'              => 0,
                'low_activity'        => 0,
                'inactive'            => 0,
                'not_started'         => 0,
                'unknown'             => 0,
                'completed'           => 0,
                'avg_progress'        => 0.0,
                'started_unfinished'  => 0,
                'low_progress'        => 0,
                'near_completion'     => 0,
            ],
            'distribution' => self::emptyDistribution(),
            'activity'     => [],
            'activity_bucket_days' => $filters['days'] > 45 ? 7 : 1,
            'lessons'      => [],
            'stalls'       => [],
            'watch_available' => false,
            'thresholds'   => self::thresholds($filters),
        ];

        if ($base['available'] !== true) {
            return $base;
        }

        $rows = $dataset['rows'];
        $metrics = $base['metrics'];
        $distribution = self::emptyDistribution();
        $sumPercent = 0;

        foreach ($rows as $row) {
            $metrics['students']++;
            $sumPercent += (int) $row['percent'];

            if ((bool) $row['completed']) {
                $metrics['completed']++;
            } elseif ((bool) $row['evidence'] === false) {
                $metrics['not_started']++;
            } else {
                switch (self::stateForRow($row, $filters)) {
                    case self::STATE_ACTIVE:
                        $metrics['active']++;
                        break;
                    case self::STATE_LOW_ACTIVITY:
                        $metrics['low_activity']++;
                        break;
                    case self::STATE_INACTIVE:
                        $metrics['inactive']++;
                        break;
                    default:
                        $metrics['unknown']++;
                        break;
                }
            }

            if ((bool) $row['completed'] === false && (int) $row['started_lessons'] > 0) {
                $metrics['started_unfinished']++;

                if ((int) $row['percent'] < $filters['low']) {
                    $metrics['low_progress']++;
                } elseif ((int) $row['percent'] >= $filters['near']) {
                    $metrics['near_completion']++;
                }
            }

            $bucket = self::distributionBucket((int) $row['percent'], (bool) $row['completed'], (bool) $row['evidence']);
            $distribution[$bucket]++;
        }

        $metrics['avg_progress'] = $rows !== []
            ? round($sumPercent / count($rows), 1)
            : 0.0;

        $base['metrics'] = $metrics;
        $base['distribution'] = $distribution;
        $base['activity'] = self::activitySeries($courseId, $filters['days'], $base['activity_bucket_days']);

        $watchAvailable = Schema::hasTable('nv_lesson_watch');

        $base['stalls'] = self::stalledLessons($courseId);

        if ($watchAvailable) {
            $base['lessons'] = self::topLessons($courseId);
        }

        $base['watch_available'] = $watchAvailable;

        return $base;
    }

    /**
     * Full read-only detail for a student enrolled in this exact course.
     *
     * @return array<string, mixed>|null
     */
    public static function detail(int $courseId, int $studentId): ?array
    {
        if ($courseId <= 0 || $studentId <= 0) {
            return null;
        }

        $dataset = self::dataset($courseId);

        if (($dataset['available'] ?? false) !== true) {
            return null;
        }

        $row = null;

        foreach ($dataset['rows'] as $candidate) {
            if ((int) $candidate['user_id'] === $studentId) {
                $row = $candidate;
                break;
            }
        }

        if ($row === null) {
            return null;
        }

        $row['state'] = self::stateForRow($row, self::normalizeFilters([]));

        $timeline = [];
        $optional = [
            'questions' => Schema::hasTable('nv_course_questions'),
            'answers'   => Schema::hasTable('nv_course_answers'),
            'reviews'   => Schema::hasTable('nv_course_reviews'),
            'watch'     => Schema::hasTable('nv_lesson_watch'),
        ];

        try {
            $progress = Database::fetchAll(
                'SELECT p.lesson_id, p.position_seconds, p.created_at AS started_at, p.completed_at,
                        p.updated_at, l.title_ar
                 FROM nv_lesson_progress p
                 INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
                 WHERE p.user_id = ? AND p.course_id = ?
                 ORDER BY p.updated_at DESC, p.id DESC',
                [$studentId, $courseId]
            );
        } catch (Throwable $exception) {
            $progress = [];
        }

        $lastPosition = null;
        $lastPositionSource = 'none';
        $lastPositionLesson = '';

        if ($optional['watch']) {
            try {
                $watch = Database::fetch(
                    'SELECT w.lesson_id, w.last_position, w.last_heartbeat_at, w.updated_at, l.title_ar
                     FROM nv_lesson_watch w
                     INNER JOIN nv_course_lessons l ON l.id = w.lesson_id AND l.is_visible = 1
                     WHERE w.user_id = ? AND w.course_id = ?
                     ORDER BY w.updated_at DESC, w.lesson_id DESC
                     LIMIT 1',
                    [$studentId, $courseId]
                );
            } catch (Throwable $exception) {
                $watch = null;
            }

            if ($watch !== null) {
                $lastPosition = (int) $watch['last_position'];
                $lastPositionSource = 'watch';
                $lastPositionLesson = (string) $watch['title_ar'];
                $row['last_watch_lesson'] = (string) $watch['title_ar'];
                $row['last_heartbeat_at'] = $watch['last_heartbeat_at'] !== null ? (string) $watch['last_heartbeat_at'] : null;
                $row['last_watch_at'] = $watch['updated_at'] !== null ? (string) $watch['updated_at'] : null;
            }
        }

        if ($lastPositionSource === 'none') {
            foreach ($progress as $entry) {
                if ($entry['position_seconds'] !== null) {
                    $lastPosition = (int) $entry['position_seconds'];
                    $lastPositionSource = 'progress';
                    $lastPositionLesson = (string) $entry['title_ar'];
                    $row['last_watch_lesson'] = (string) $entry['title_ar'];
                    $row['last_heartbeat_at'] = null;
                    $row['last_watch_at'] = (string) ($entry['updated_at'] ?? '');
                    break;
                }
            }
        }

        foreach ($progress as $entry) {
            if (($entry['started_at'] ?? null) !== null) {
                $timeline[] = [
                    'type'  => 'lesson_started',
                    'at'    => (string) $entry['started_at'],
                    'title' => (string) $entry['title_ar'],
                    'meta'  => '',
                ];
            }

            if (($entry['completed_at'] ?? null) !== null) {
                $timeline[] = [
                    'type'  => 'lesson_completed',
                    'at'    => (string) $entry['completed_at'],
                    'title' => (string) $entry['title_ar'],
                    'meta'  => '',
                ];
            }
        }

        $questions = [];
        $askedCount = 0;
        $answeredCount = 0;

        if ($optional['questions']) {
            try {
                $questions = Database::fetchAll(
                    'SELECT id, lesson_id, body, status, created_at, answered_at
                     FROM nv_course_questions
                     WHERE user_id = ? AND course_id = ?
                     ORDER BY created_at ASC, id ASC',
                    [$studentId, $courseId]
                );
            } catch (Throwable $exception) {
                $questions = [];
            }
        }

        foreach ($questions as $question) {
            $askedCount++;
            $excerpt = self::excerpt((string) $question['body'], 140);

            $timeline[] = [
                'type'  => 'question',
                'at'    => (string) $question['created_at'],
                'title' => __('course_students.timeline.question'),
                'meta'  => $excerpt,
            ];

            if (($question['answered_at'] ?? null) !== null) {
                $answeredCount++;
                $timeline[] = [
                    'type'  => 'question_answered',
                    'at'    => (string) $question['answered_at'],
                    'title' => __('course_students.timeline.question_answered'),
                    'meta'  => $excerpt,
                ];
            }
        }

        $answersGiven = 0;

        if ($optional['answers']) {
            try {
                $answersGiven = (int) Database::scalar(
                    'SELECT COUNT(*)
                     FROM nv_course_answers a
                     INNER JOIN nv_course_questions q ON q.id = a.question_id
                     WHERE q.course_id = ? AND a.user_id = ?',
                    [$courseId, $studentId]
                );
            } catch (Throwable $exception) {
                $answersGiven = 0;
            }
        }

        $review = null;

        if ($optional['reviews']) {
            try {
                $review = Database::fetch(
                    'SELECT rating, body, status, created_at, updated_at
                     FROM nv_course_reviews
                     WHERE course_id = ? AND user_id = ?
                     LIMIT 1',
                    [$courseId, $studentId]
                );
            } catch (Throwable $exception) {
                $review = null;
            }
        }

        if ($review !== null) {
            $timeline[] = [
                'type'  => 'review',
                'at'    => (string) $review['created_at'],
                'title' => __('course_students.timeline.review'),
                'meta'  => __('course_students.timeline.review_meta', [
                    'rating' => (string) (int) $review['rating'],
                ]),
            ];
        }

        if (($row['enrolled_at'] ?? null) !== null) {
            $timeline[] = [
                'type'  => 'enrolled',
                'at'    => (string) $row['enrolled_at'],
                'title' => __('course_students.timeline.enrolled'),
                'meta'  => '',
            ];
        }

        if (($row['completed_at'] ?? null) !== null) {
            $timeline[] = [
                'type'  => 'course_completed',
                'at'    => (string) $row['completed_at'],
                'title' => __('course_students.timeline.course_completed'),
                'meta'  => '',
            ];
        }

        usort($timeline, static function (array $a, array $b): int {
            $left  = strtotime((string) $a['at']);
            $right = strtotime((string) $b['at']);
            $left  = $left === false ? 0 : $left;
            $right = $right === false ? 0 : $right;

            if ($left === $right) {
                return strcmp((string) $b['type'], (string) $a['type']);
            }

            return $right <=> $left;
        });

        $timelineTotal = count($timeline);

        if ($timelineTotal > self::TIMELINE_LIMIT) {
            $timeline = array_slice($timeline, 0, self::TIMELINE_LIMIT);
        }

        return [
            'student' => $row,
            'progress_rows' => count($progress),
            'last_position' => $lastPosition,
            'last_position_lesson' => $lastPositionLesson,
            'last_position_source' => $lastPositionSource,
            'participation' => [
                'questions'      => $askedCount,
                'answered'       => $answeredCount,
                'answers_given'  => $answersGiven,
                'review'         => $review,
            ],
            'timeline' => $timeline,
            'timeline_total' => $timelineTotal,
            'timeline_limited' => $timelineTotal > self::TIMELINE_LIMIT,
            'watch_available' => $optional['watch'],
        ];
    }

    /**
     * All rows matching the current search/class filters, without pagination.
     * Used by the CSV export; the caller streams the result.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public static function exportRows(int $courseId, array $filters): array
    {
        $filters = self::normalizeFilters($filters);
        $dataset = self::dataset($courseId);

        if (($dataset['available'] ?? false) !== true) {
            return [];
        }

        $rows = self::search($dataset['rows'], $filters['q']);
        $rows = self::applyClass($rows, $filters['class'], $filters);
        $rows = self::sortRows($rows, $filters['sort']);
        $rows = array_map(
            static fn (array $row): array => $row + ['state' => self::stateForRow($row, $filters)],
            $rows
        );

        return array_slice($rows, 0, self::MAX_EXPORT_ROWS);
    }

    /**
     * @return array{days: int, low: int, near: int, active_after: string, low_after: string}
     */
    public static function thresholds(array $filters): array
    {
        $filters = self::normalizeFilters($filters);
        $now = time();

        return [
            'days'         => $filters['days'],
            'low'          => $filters['low'],
            'near'         => $filters['near'],
            'active_after' => date('Y-m-d H:i:s', $now - ($filters['days'] * 86400)),
            'low_after'    => date('Y-m-d H:i:s', $now - ($filters['days'] * 2 * 86400)),
        ];
    }

    /**
     * @return array{available: bool, rows: array<int, array<string, mixed>>}
     */
    private static function dataset(int $courseId): array
    {
        if (array_key_exists($courseId, self::$datasets)) {
            return self::$datasets[$courseId];
        }

        $unavailable = ['available' => false, 'rows' => []];

        if ($courseId <= 0 || !Schema::hasTable('nv_course_enrollments') || !Schema::hasTable('nv_lesson_progress')) {
            return self::$datasets[$courseId] = $unavailable;
        }

        try {
            $enrollments = Database::fetchAll(
                'SELECT e.id AS enrollment_id, e.user_id, e.status AS enrollment_status,
                        e.source AS enrollment_source, e.last_lesson_id, e.last_activity_at,
                        e.completed_at, e.created_at AS enrolled_at,
                        u.first_name, u.last_name, u.email, u.last_login_at,
                        l.title_ar AS last_lesson_title,
                        (SELECT COUNT(*) FROM nv_course_lessons cl
                         WHERE cl.course_id = e.course_id AND cl.is_visible = 1) AS total_lessons
                 FROM nv_course_enrollments e
                 INNER JOIN nv_users u ON u.id = e.user_id
                 LEFT JOIN nv_course_lessons l ON l.id = e.last_lesson_id AND l.course_id = e.course_id
                 WHERE e.course_id = ?
                 ORDER BY e.id ASC',
                [$courseId]
            );

            $progress = Database::fetchAll(
                'SELECT p.user_id,
                        COUNT(*) AS started_lessons,
                        SUM(CASE WHEN p.completed_at IS NOT NULL THEN 1 ELSE 0 END) AS completed_lessons,
                        MAX(p.updated_at) AS last_progress_at
                 FROM nv_lesson_progress p
                 INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
                 WHERE p.course_id = ?
                 GROUP BY p.user_id',
                [$courseId]
            );
        } catch (Throwable $exception) {
            Logger::error('course_students.dataset_failed', [
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return self::$datasets[$courseId] = $unavailable;
        }

        $watchAvailable = Schema::hasTable('nv_lesson_watch');
        $watch = [];

        if ($watchAvailable) {
            try {
                $watch = Database::fetchAll(
                    'SELECT w.user_id,
                            SUM(w.watched_seconds) AS watched_seconds,
                            COUNT(*) AS watch_rows,
                            MAX(w.updated_at) AS last_watch_at
                     FROM nv_lesson_watch w
                     INNER JOIN nv_course_lessons l ON l.id = w.lesson_id AND l.is_visible = 1
                     WHERE w.course_id = ?
                     GROUP BY w.user_id',
                    [$courseId]
                );
            } catch (Throwable $exception) {
                $watch = [];
            }
        }

        $progressByUser = [];
        foreach ($progress as $entry) {
            $progressByUser[(int) $entry['user_id']] = $entry;
        }

        $watchByUser = [];
        foreach ($watch as $entry) {
            $watchByUser[(int) $entry['user_id']] = $entry;
        }

        $rows = [];

        foreach ($enrollments as $enrollment) {
            $userId = (int) $enrollment['user_id'];
            $progressRow = $progressByUser[$userId] ?? null;
            $watchRow = $watchByUser[$userId] ?? null;

            $totalLessons = (int) $enrollment['total_lessons'];
            $started = $progressRow !== null ? (int) $progressRow['started_lessons'] : 0;
            $completedLessons = $progressRow !== null ? (int) $progressRow['completed_lessons'] : 0;
            $completed = $enrollment['completed_at'] !== null;
            $percent = $totalLessons > 0
                ? min(100, (int) round($completedLessons * 100 / $totalLessons))
                : 0;
            $watched = $watchRow !== null ? (int) $watchRow['watched_seconds'] : 0;
            $watchRows = $watchRow !== null ? (int) $watchRow['watch_rows'] : 0;
            $evidence = $started > 0 || $watchRows > 0;

            $timestamps = [];

            foreach ([
                $enrollment['last_activity_at'] ?? null,
                $progressRow['last_progress_at'] ?? null,
                $watchRow['last_watch_at'] ?? null,
            ] as $stamp) {
                if ($stamp !== null && $stamp !== '') {
                    $time = strtotime((string) $stamp);
                    if ($time !== false) {
                        $timestamps[] = $time;
                    }
                }
            }

            $lastLearning = $timestamps !== [] ? max($timestamps) : null;

            $name = trim((string) $enrollment['first_name'] . ' ' . (string) $enrollment['last_name']);
            $name = $name !== '' ? $name : (string) $enrollment['email'];

            $rows[] = [
                'enrollment_id'         => (int) $enrollment['enrollment_id'],
                'user_id'               => $userId,
                'name'                  => $name,
                'initials'              => self::initials($name),
                'email'                 => (string) $enrollment['email'],
                'enrollment_status'     => (string) $enrollment['enrollment_status'],
                'enrollment_source'     => (string) $enrollment['enrollment_source'],
                'enrolled_at'           => (string) $enrollment['enrolled_at'],
                'last_login_at'         => $enrollment['last_login_at'] !== null ? (string) $enrollment['last_login_at'] : null,
                'completed'             => $completed,
                'completed_at'          => $completed ? (string) $enrollment['completed_at'] : null,
                'last_lesson_id'        => $enrollment['last_lesson_id'] !== null ? (int) $enrollment['last_lesson_id'] : null,
                'last_lesson_title'     => trim((string) ($enrollment['last_lesson_title'] ?? '')),
                'total_lessons'         => $totalLessons,
                'started_lessons'       => $started,
                'completed_lessons'     => min($totalLessons, $completedLessons),
                'in_progress_lessons'   => max(0, $started - $completedLessons),
                'not_started_lessons'   => max(0, $totalLessons - $started),
                'percent'               => $percent,
                'evidence'              => $evidence,
                'last_learning_at'      => $lastLearning !== null ? date('Y-m-d H:i:s', $lastLearning) : null,
                'last_learning_ts'      => $lastLearning,
                'last_progress_at'      => $progressRow['last_progress_at'] ?? null,
                'last_watch_at'         => $watchRow['last_watch_at'] ?? null,
                'watched_seconds'       => $watched,
                'watch_rows'            => $watchRows,
                'watch_available'       => $watchAvailable,
            ];
        }

        return self::$datasets[$courseId] = ['available' => true, 'rows' => $rows];
    }

    /**
     * Re-evaluate the activity bucket for the selected period and return it.
     */
    private static function stateForRow(array $row, array $filters): string
    {
        if ((bool) $row['completed']) {
            return self::STATE_COMPLETED;
        }

        if ((bool) $row['evidence'] === false) {
            return self::STATE_NOT_STARTED;
        }

        if ($row['last_learning_ts'] === null) {
            return self::STATE_UNKNOWN;
        }

        $now = time();
        $last = (int) $row['last_learning_ts'];

        if ($last >= $now - ($filters['days'] * 86400)) {
            return self::STATE_ACTIVE;
        }

        if ($last >= $now - ($filters['days'] * 2 * 86400)) {
            return self::STATE_LOW_ACTIVITY;
        }

        return self::STATE_INACTIVE;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function search(array $rows, string $query): array
    {
        $query = trim($query);

        if ($query === '') {
            return $rows;
        }

        $needle = mb_strtolower($query, 'UTF-8');
        $results = [];

        foreach ($rows as $row) {
            $haystack = mb_strtolower((string) $row['name'] . ' ' . (string) $row['email'], 'UTF-8');

            if (mb_strpos($haystack, $needle, 0, 'UTF-8') !== false) {
                $results[] = $row;
            }
        }

        return $results;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private static function applyClass(array $rows, string $class, array $filters): array
    {
        if ($class === 'all') {
            return $rows;
        }

        $results = [];

        foreach ($rows as $row) {
            $state = self::stateForRow($row, $filters);
            $match = false;

            switch ($class) {
                case self::STATE_COMPLETED:
                    $match = (bool) $row['completed'];
                    break;
                case self::STATE_NOT_STARTED:
                    $match = $state === self::STATE_NOT_STARTED;
                    break;
                case self::STATE_UNKNOWN:
                    $match = $state === self::STATE_UNKNOWN;
                    break;
                case self::STATE_ACTIVE:
                    $match = $state === self::STATE_ACTIVE;
                    break;
                case self::STATE_LOW_ACTIVITY:
                    $match = $state === self::STATE_LOW_ACTIVITY;
                    break;
                case self::STATE_INACTIVE:
                    $match = $state === self::STATE_INACTIVE;
                    break;
                case 'low_progress':
                    $match = !(bool) $row['completed']
                        && (int) $row['started_lessons'] > 0
                        && (int) $row['percent'] < $filters['low'];
                    break;
                case 'near_completion':
                    $match = !(bool) $row['completed']
                        && (int) $row['percent'] >= $filters['near'];
                    break;
                case 'in_progress':
                    $match = !(bool) $row['completed']
                        && (int) $row['started_lessons'] > 0
                        && (int) $row['percent'] > 0;
                    break;
            }

            if ($match) {
                $results[] = $row;
            }
        }

        return $results;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function sortRows(array $rows, string $sort): array
    {
        usort($rows, static function (array $a, array $b) use ($sort): int {
            switch ($sort) {
                case 'activity_asc':
                    $left = $a['last_learning_ts'];
                    $right = $b['last_learning_ts'];

                    if ($left === null && $right === null) {
                        return $a['name'] <=> $b['name'];
                    }

                    if ($left === null) {
                        return 1;
                    }

                    if ($right === null) {
                        return -1;
                    }

                    return ($left <=> $right) ?: ($a['name'] <=> $b['name']);
                case 'progress_desc':
                    return ((int) $b['percent'] <=> (int) $a['percent'])
                        ?: ((int) $b['completed_lessons'] <=> (int) $a['completed_lessons'])
                        ?: ($a['name'] <=> $b['name']);
                case 'progress_asc':
                    return ((int) $a['percent'] <=> (int) $b['percent'])
                        ?: ($a['name'] <=> $b['name']);
                case 'name':
                    return ($a['name'] <=> $b['name']);
                case 'enrolled':
                    return (strtotime((string) $b['enrolled_at']) <=> strtotime((string) $a['enrolled_at']))
                        ?: ($a['name'] <=> $b['name']);
                case 'activity':
                default:
                    $left = $a['last_learning_ts'];
                    $right = $b['last_learning_ts'];

                    if ($left === null && $right === null) {
                        return $a['name'] <=> $b['name'];
                    }

                    if ($left === null) {
                        return 1;
                    }

                    if ($right === null) {
                        return -1;
                    }

                    return ($right <=> $left) ?: ($a['name'] <=> $b['name']);
            }
        });

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $filters
     * @return array<string, int>
     */
    private static function classCounts(array $rows, array $filters): array
    {
        $counts = [
            'all'             => count($rows),
            self::STATE_ACTIVE => 0,
            self::STATE_LOW_ACTIVITY => 0,
            self::STATE_INACTIVE => 0,
            self::STATE_NOT_STARTED => 0,
            self::STATE_UNKNOWN => 0,
            self::STATE_COMPLETED => 0,
            'low_progress'    => 0,
            'near_completion' => 0,
            'in_progress'     => 0,
        ];

        foreach ($rows as $row) {
            $state = self::stateForRow($row, $filters);
            $counts[$state]++;

            if (!(bool) $row['completed'] && (int) $row['started_lessons'] > 0) {
                if ((int) $row['percent'] < $filters['low']) {
                    $counts['low_progress']++;
                } elseif ((int) $row['percent'] >= $filters['near']) {
                    $counts['near_completion']++;
                }

                if ((int) $row['percent'] > 0) {
                    $counts['in_progress']++;
                }
            }
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    private static function emptyCounts(): array
    {
        return [
            'all' => 0,
            self::STATE_ACTIVE => 0,
            self::STATE_LOW_ACTIVITY => 0,
            self::STATE_INACTIVE => 0,
            self::STATE_NOT_STARTED => 0,
            self::STATE_UNKNOWN => 0,
            self::STATE_COMPLETED => 0,
            'low_progress' => 0,
            'near_completion' => 0,
            'in_progress' => 0,
        ];
    }

    /**
     * @return array<string, int>
     */
    private static function emptyDistribution(): array
    {
        return [
            'zero' => 0,
            'q1'   => 0,
            'q2'   => 0,
            'q3'   => 0,
            'q4'   => 0,
            'full' => 0,
        ];
    }

    private static function distributionBucket(int $percent, bool $completed, bool $evidence): string
    {
        if ($completed || $percent >= 100) {
            return 'full';
        }

        if (!$evidence || $percent <= 0) {
            return 'zero';
        }

        if ($percent <= 25) {
            return 'q1';
        }

        if ($percent <= 50) {
            return 'q2';
        }

        if ($percent <= 75) {
            return 'q3';
        }

        return 'q4';
    }

    /**
     * Distinct students with real learning evidence per day/week. The series
     * uses only progress and watch timestamps; login timestamps never count.
     *
     * @return array<int, array{date: string, label: string, count: int}>
     */
    private static function activitySeries(int $courseId, int $days, int $bucketDays): array
    {
        $since = date('Y-m-d H:i:s', time() - ($days * 86400));
        $pairs = [];

        try {
            $rows = Database::fetchAll(
                'SELECT DATE(p.updated_at) AS day, p.user_id
                 FROM nv_lesson_progress p
                 INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
                 WHERE p.course_id = ? AND p.updated_at >= ?
                 GROUP BY DATE(p.updated_at), p.user_id',
                [$courseId, $since]
            );

            foreach ($rows as $row) {
                $pairs[] = [(string) $row['day'], (int) $row['user_id']];
            }
        } catch (Throwable $exception) {
            // Leave the series empty rather than inventing activity.
        }

        if (Schema::hasTable('nv_lesson_watch')) {
            try {
                $rows = Database::fetchAll(
                    'SELECT DATE(w.updated_at) AS day, w.user_id
                     FROM nv_lesson_watch w
                     INNER JOIN nv_course_lessons l ON l.id = w.lesson_id AND l.is_visible = 1
                     WHERE w.course_id = ? AND w.updated_at >= ?
                     GROUP BY DATE(w.updated_at), w.user_id',
                    [$courseId, $since]
                );

                foreach ($rows as $row) {
                    $pairs[] = [(string) $row['day'], (int) $row['user_id']];
                }
            } catch (Throwable $exception) {
                // Watch evidence is optional here.
            }
        }

        if ($pairs === []) {
            return [];
        }

        $buckets = [];

        foreach ($pairs as [$day, $userId]) {
            $time = strtotime($day . ' 00:00:00');

            if ($time === false) {
                continue;
            }

            if ($bucketDays > 1) {
                $offset = (int) (date('N', $time)) - 1;
                $time -= $offset * 86400;
            }

            $key = date('Y-m-d', $time);
            $buckets[$key][$userId] = true;
        }

        ksort($buckets);
        $series = [];

        foreach ($buckets as $date => $users) {
            $time = strtotime($date . ' 00:00:00');
            $series[] = [
                'date'  => $date,
                'label' => date('d/m', $time !== false ? $time : 0),
                'count' => count($users),
            ];
        }

        return $series;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function topLessons(int $courseId): array
    {
        try {
            return Database::fetchAll(
                'SELECT l.id, l.title_ar, SUM(w.watched_seconds) AS seconds,
                        COUNT(DISTINCT w.user_id) AS students
                 FROM nv_lesson_watch w
                 INNER JOIN nv_course_lessons l ON l.id = w.lesson_id AND l.is_visible = 1
                 WHERE w.course_id = ? AND l.course_id = ?
                 GROUP BY l.id, l.title_ar
                 HAVING seconds > 0
                 ORDER BY seconds DESC, l.id ASC
                 LIMIT 5',
                [$courseId, $courseId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    /**
     * Lessons with the largest number of real progress rows that are not yet
     * complete. This is evidence of a stall, not a claim about intent.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function stalledLessons(int $courseId): array
    {
        try {
            return Database::fetchAll(
                'SELECT l.id, l.title_ar,
                        COUNT(*) AS started,
                        SUM(CASE WHEN p.completed_at IS NULL THEN 1 ELSE 0 END) AS stalled
                 FROM nv_lesson_progress p
                 INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
                 WHERE p.course_id = ? AND l.course_id = ?
                 GROUP BY l.id, l.title_ar
                 HAVING stalled > 0
                 ORDER BY stalled DESC, l.id ASC
                 LIMIT 5',
                [$courseId, $courseId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
        $initials = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_substr($part, 0, 1, 'UTF-8');
        }

        if ($initials === '') {
            $initials = mb_substr(trim($name), 0, 1, 'UTF-8');
        }

        return mb_strtoupper($initials, 'UTF-8');
    }

    private static function excerpt(string $text, int $limit): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text, 'UTF-8') > $limit
            ? rtrim(mb_substr($text, 0, $limit, 'UTF-8')) . '…'
            : $text;
    }
}
