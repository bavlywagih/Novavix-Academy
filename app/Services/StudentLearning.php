<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use Throwable;

/**
 * Enrollment, lesson progress and the student dashboard.
 *
 * Every public method takes the student id from the caller, which always
 * resolves it from the session (never from request input). Reads and writes
 * are scoped to that id, so one student can never observe another student's
 * rows. Paid courses cannot be enrolled while no payment flow exists; free
 * preview lessons of a paid course therefore stay read-only for progress.
 */
final class StudentLearning
{
    public const ENROLLMENT_ACTIVE    = 'active';
    public const ENROLLMENT_COMPLETED = 'completed';

    public const LEARNING_NOT_STARTED = 'not_started';
    public const LEARNING_IN_PROGRESS = 'in_progress';
    public const LEARNING_COMPLETED   = 'completed';

    /** Hard ceiling so a malicious client cannot store absurd positions. */
    private const MAX_POSITION_SECONDS = 86400;

    /** Largest watch credit accepted in a single heartbeat. */
    private const MAX_WATCH_STEP = 30;

    /** Seconds of tolerance added to the real elapsed time between heartbeats. */
    private const WATCH_GRACE = 5;

    /** First heartbeat has no previous timestamp; allow a short initial credit. */
    private const FIRST_WATCH_ALLOWANCE = 15;

    private const CONTINUE_LIMIT = 3;
    private const COURSE_LIMIT   = 200;
    private const MY_COURSES_PER_PAGE = 9;
    public const MAX_COURSE_SEARCH = 100;

    /**
     * Enroll the session's student in a free, published course.
     *
     * @return array{ok: bool, already?: bool, course_id?: int, error?: string}
     */
    public static function enroll(int $userId, string $slug): array
    {
        if ($userId <= 0) {
            return self::failure('guest');
        }

        $slug = strtolower(trim($slug));

        if ($slug === '' || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            return self::failure('not_found');
        }

        $course = Database::fetch(
            'SELECT id, slug, status, is_free, '
            . CoursePricing::availabilitySelect('nv_courses') . '
             FROM nv_courses WHERE slug = ? LIMIT 1',
            [$slug]
        );

        if ($course === null) {
            return self::failure('not_found');
        }

        if ((string) $course['status'] !== AdminCourses::STATUS_PUBLISHED) {
            return self::failure('not_available');
        }

        if ((int) $course['is_free'] !== 1) {
            return self::failure('payment_required');
        }

        $blocked = CoursePricing::checkoutBlockReason($course, false);

        if ($blocked !== null) {
            return self::failure($blocked);
        }

        $courseId = (int) $course['id'];

        try {
            $inserted = Database::execute(
                'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
                 VALUES (?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE updated_at = updated_at',
                [$userId, $courseId, self::ENROLLMENT_ACTIVE, 'self']
            );
        } catch (Throwable $exception) {
            Logger::error('student.enroll_failed', [
                'user_id'   => $userId,
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return self::failure('server');
        }

        return [
            'ok'        => true,
            'already'   => $inserted === 0,
            'course_id' => $courseId,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function enrollment(int $userId, int $courseId): ?array
    {
        if ($userId <= 0 || $courseId <= 0) {
            return null;
        }

        return Database::fetch(
            'SELECT id, user_id, course_id, status, source, last_lesson_id,
                    last_activity_at, completed_at, created_at
             FROM nv_course_enrollments
             WHERE user_id = ? AND course_id = ?
             LIMIT 1',
            [$userId, $courseId]
        );
    }

    /**
     * A paid course opens only for an active (or completed) enrollment.
     */
    public static function hasActiveEnrollment(int $userId, int $courseId): bool
    {
        if ($userId <= 0 || $courseId <= 0) {
            return false;
        }

        $status = Database::scalar(
            'SELECT status FROM nv_course_enrollments
             WHERE user_id = ? AND course_id = ?
             LIMIT 1',
            [$userId, $courseId]
        );

        return in_array((string) $status, [
            self::ENROLLMENT_ACTIVE,
            self::ENROLLMENT_COMPLETED,
        ], true);
    }

    /**
     * Dashboard payload for one student.
     *
     * @return array{
     *   courses: array<int, array<string, mixed>>,
     *   continue: array<int, array<string, mixed>>,
     *   activity: array<int, array<string, mixed>>,
     *   last_activity: array<string, mixed>|null,
     *   stats: array{
     *     courses: int,
     *     in_progress_courses: int,
     *     completed_courses: int,
     *     completed_lessons: int,
     *     total_lessons: int,
     *     percent: int
     *   }
     * }
     */
    public static function dashboard(int $userId): array
    {
        $courses = self::courses($userId);

        $completedCourses = 0;
        $inProgressCourses = 0;
        $completedLessons = 0;
        $totalLessons     = 0;
        $continue         = [];

        foreach ($courses as $course) {
            $completedLessons += (int) $course['completed_lessons'];
            $totalLessons     += (int) $course['total_lessons'];

            if ($course['learning_status'] === self::LEARNING_COMPLETED) {
                $completedCourses++;
            } else {
                if ($course['learning_status'] === self::LEARNING_IN_PROGRESS) {
                    $inProgressCourses++;
                }

                if (count($continue) < self::CONTINUE_LIMIT
                    && $course['learning_status'] !== self::LEARNING_NOT_STARTED) {
                    $continue[] = $course;
                }
            }
        }

        // A student who has only opened courses (no progress yet) still gets
        // useful cards; fall back to the most recent enrollments.
        if ($continue === []) {
            foreach ($courses as $course) {
                if ($course['learning_status'] !== self::LEARNING_COMPLETED
                    && count($continue) < self::CONTINUE_LIMIT) {
                    $continue[] = $course;
                }
            }
        }

        $activity = self::recentActivity($userId);

        return [
            'courses'  => $courses,
            'continue' => $continue,
            'activity' => $activity,
            'last_activity' => $activity[0] ?? null,
            'stats'    => [
                'courses'            => count($courses),
                'in_progress_courses'=> $inProgressCourses,
                'completed_courses'  => $completedCourses,
                'completed_lessons'  => $completedLessons,
                'total_lessons'      => $totalLessons,
                'percent'            => $totalLessons > 0
                    ? self::percent($completedLessons, $totalLessons)
                    : 0,
            ],
        ];
    }

    /**
     * Enrolled, published courses with per-student progress. Ordered by the
     * most recent learning activity.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function courses(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $rows = Database::fetchAll(
            'SELECT c.id, c.slug, c.title_ar, c.summary_ar,
                    c.level, c.duration, c.image_path, c.is_free,
                    i.first_name AS instructor_first_name,
                    i.last_name AS instructor_last_name,
                    e.created_at AS enrolled_at, e.last_activity_at, e.completed_at AS enrollment_completed_at,
                    e.last_lesson_id,
                    (SELECT COUNT(*) FROM nv_course_lessons l
                     WHERE l.course_id = c.id AND l.is_visible = 1) AS total_lessons
             FROM nv_course_enrollments e
             INNER JOIN nv_courses c ON c.id = e.course_id
             LEFT JOIN nv_users i ON i.id = c.instructor_id
             WHERE e.user_id = ? AND c.status = ?
             ORDER BY COALESCE(e.last_activity_at, e.created_at) DESC, e.id DESC
             LIMIT ' . self::COURSE_LIMIT,
            [$userId, AdminCourses::STATUS_PUBLISHED]
        );

        if ($rows === []) {
            return [];
        }

        $courseIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

        $orderRows = Database::fetchAll(
            'SELECT l.id, l.course_id
             FROM nv_course_lessons l
             INNER JOIN nv_course_sections s ON s.id = l.section_id
             WHERE l.course_id IN (' . $placeholders . ') AND l.is_visible = 1
             ORDER BY s.course_id ASC, s.sort_order ASC, s.id ASC, l.sort_order ASC, l.id ASC',
            $courseIds
        );

        $ordered = [];
        foreach ($orderRows as $row) {
            $ordered[(int) $row['course_id']][] = (int) $row['id'];
        }

        $completed = self::completedMap($userId, $courseIds);
        $started   = self::startedMap($userId, $courseIds);

        $cards = [];

        foreach ($rows as $row) {
            $cards[] = self::card(
                $row,
                $ordered[(int) $row['id']] ?? [],
                $completed[(int) $row['id']] ?? [],
                (int) ($started[(int) $row['id']] ?? 0)
            );
        }

        return $cards;
    }

    /**
     * My Courses page data: search, status filter and pagination. Progress
     * status is derived per course, so filtering happens after the scoped
     * query in PHP; the course list is capped at COURSE_LIMIT.
     *
     * @param array<string, mixed> $filters
     * @return array{
     *   items: array<int, array<string, mixed>>,
     *   pagination: array{page: int, per_page: int, total: int, pages: int},
     *   query: array{q: string, filter: string, page: int},
     *   counts: array{all: int, in_progress: int, not_started: int, completed: int},
     *   enrolled_total: int
     * }
     */
    public static function paginatedCourses(int $userId, array $filters = []): array
    {
        $search = is_scalar($filters['search'] ?? null)
            ? mb_substr(trim((string) $filters['search']), 0, self::MAX_COURSE_SEARCH)
            : '';

        $status = is_scalar($filters['filter'] ?? null)
            ? strtolower(trim((string) $filters['filter']))
            : 'all';

        if (!in_array($status, [
            'all',
            self::LEARNING_IN_PROGRESS,
            self::LEARNING_NOT_STARTED,
            self::LEARNING_COMPLETED,
        ], true)) {
            $status = 'all';
        }

        $page = max(1, (int) ($filters['page'] ?? 1));

        if ($page > 10000) {
            $page = 1;
        }

        $all = self::courses($userId);
        $enrolledTotal = count($all);

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $all = array_values(array_filter($all, static function (array $item) use ($needle): bool {
                $haystack = (string) ($item['search_text'] ?? '');

                if ($haystack === '') {
                    $haystack = mb_strtolower(implode(' ', [
                        (string) ($item['title'] ?? ''),
                        (string) ($item['summary'] ?? ''),
                        (string) ($item['instructor_name'] ?? ''),
                    ]));
                }

                return mb_strpos($haystack, $needle) !== false;
            }));
        }

        $counts = [
            'all'         => count($all),
            'in_progress' => 0,
            'not_started' => 0,
            'completed'   => 0,
        ];

        foreach ($all as $item) {
            $key = (string) ($item['learning_status'] ?? self::LEARNING_NOT_STARTED);

            if (isset($counts[$key])) {
                $counts[$key]++;
            }
        }

        $filtered = $status === 'all'
            ? $all
            : array_values(array_filter(
                $all,
                static fn (array $item): bool => (string) ($item['learning_status'] ?? '') === $status
            ));

        $total   = count($filtered);
        $perPage = self::MY_COURSES_PER_PAGE;
        $pages   = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page    = $pages > 0 ? min($page, $pages) : 1;
        $offset  = ($page - 1) * $perPage;

        return [
            'items'      => array_slice($filtered, $offset, $perPage),
            'pagination' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'pages'    => $pages,
            ],
            'query'      => [
                'q'      => $search,
                'filter' => $status,
                'page'   => $page,
            ],
            'counts'     => $counts,
            'enrolled_total' => $enrolledTotal,
        ];
    }

    /**
     * Progress of one course for one student, including the next lesson to
     * open and the last lesson the student opened.
     *
     * @return array{total: int, completed: int, percent: int, status: string, next_lesson_id: ?int, resume_lesson_id: ?int, last_lesson_id: ?int}
     */
    public static function courseProgress(int $userId, int $courseId): array
    {
        $empty = [
            'total'            => 0,
            'completed'        => 0,
            'percent'          => 0,
            'status'           => self::LEARNING_NOT_STARTED,
            'next_lesson_id'   => null,
            'resume_lesson_id' => null,
            'last_lesson_id'   => null,
        ];

        if ($userId <= 0 || $courseId <= 0) {
            return $empty;
        }

        $ordered = self::orderedLessonIds($courseId);
        $completed = self::completedLessonIds($userId, $courseId);

        $total = count($ordered);
        $done  = count($completed);

        $started = (int) Database::scalar(
            'SELECT COUNT(*)
             FROM nv_lesson_progress p
             INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
             WHERE p.user_id = ? AND p.course_id = ?',
            [$userId, $courseId]
        );

        $next = null;
        foreach ($ordered as $lessonId) {
            if (!in_array($lessonId, $completed, true)) {
                $next = $lessonId;
                break;
            }
        }

        $lastLessonId = Database::scalar(
            'SELECT last_lesson_id FROM nv_course_enrollments WHERE user_id = ? AND course_id = ? LIMIT 1',
            [$userId, $courseId]
        );

        $last = $lastLessonId === null || $lastLessonId === false
            ? null
            : (int) $lastLessonId;

        if ($last !== null && !in_array($last, $ordered, true)) {
            $last = null;
        }

        $status = self::learningStatus($total, $done, $started);

        return [
            'total'            => $total,
            'completed'        => $done,
            'percent'          => self::percent($done, $total),
            'status'           => $status,
            'next_lesson_id'   => $next,
            'resume_lesson_id' => $last ?? $next,
            'last_lesson_id'   => $last,
        ];
    }

    /**
     * Completed lesson ids of one course for the outline check marks.
     *
     * @return array<int, int>
     */
    public static function completedLessonIds(int $userId, int $courseId): array
    {
        if ($userId <= 0 || $courseId <= 0) {
            return [];
        }

        $rows = Database::fetchAll(
            'SELECT p.lesson_id
             FROM nv_lesson_progress p
             INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
             WHERE p.user_id = ? AND p.course_id = ? AND p.completed_at IS NOT NULL',
            [$userId, $courseId]
        );

        return array_map(static fn (array $row): int => (int) $row['lesson_id'], $rows);
    }

    /**
     * @return array{completed: bool, position: int, resume: int, media_key: string, watch_percent: int, watched_seconds: int, watch_duration: int}
     */
    public static function lessonState(int $userId, int $lessonId): array
    {
        $blank = [
            'completed'       => false,
            'position'        => 0,
            'resume'          => 0,
            'media_key'       => '',
            'watch_percent'   => 0,
            'watched_seconds' => 0,
            'watch_duration'  => 0,
        ];

        if ($userId <= 0 || $lessonId <= 0) {
            return $blank;
        }

        $tracksMedia = Schema::hasColumn('nv_lesson_progress', 'media_key');

        $row = Database::fetch(
            $tracksMedia
                ? 'SELECT completed_at, position_seconds, media_key
                   FROM nv_lesson_progress
                   WHERE user_id = ? AND lesson_id = ?
                   LIMIT 1'
                : 'SELECT completed_at, position_seconds
                   FROM nv_lesson_progress
                   WHERE user_id = ? AND lesson_id = ?
                   LIMIT 1',
            [$userId, $lessonId]
        );

        /*
         * Measured watching stands on its own: a lesson can hold watch seconds
         * without a progress row (a reset, or a heartbeat that never stored a
         * position), and the player must still show what was actually watched.
         * A missing row therefore only means "not completed, no resume point".
         */
        $watch = self::watchRow($userId, $lessonId);

        if ($row === null) {
            return [
                'completed'       => false,
                'position'        => 0,
                'resume'          => 0,
                'media_key'       => '',
                'watch_percent'   => $watch['percent'],
                'watched_seconds' => $watch['watched'],
                'watch_duration'  => $watch['duration'],
            ];
        }

        $completed = $row['completed_at'] !== null;
        $position  = max(0, (int) ($row['position_seconds'] ?? 0));

        /*
         * Refresh resumes where the measured percentage points to, never at a
         * skipped-to timestamp. Free seeking still works inside the session and
         * playback after a seek is banked, but the saved jump does not become a
         * permanent skip: the playhead is capped at percent × duration. Positions
         * with no measured watching keep their raw value so a paused resume
         * point is not thrown away.
         */
        $resume = $position;

        if ($watch['duration'] > 0 && $watch['percent'] > 0) {
            $point  = (int) floor($watch['duration'] * $watch['percent'] / 100);
            $resume = min($position, $point);
        }

        return [
            'completed'       => $completed,
            'position'        => $position,
            'resume'          => $resume,
            'media_key'       => (string) ($row['media_key'] ?? ''),
            'watch_percent'   => $watch['percent'],
            'watched_seconds' => $watch['watched'],
            'watch_duration'  => $watch['duration'],
        ];
    }

    /**
     * Server-measured watching for one lesson. The duration is the longest media
     * length the client ever reported, so a lesson is never shown as 100% only
     * because a shorter clip was played.
     *
     * @return array{watched: int, duration: int, percent: int}
     */
    public static function watchRow(int $userId, int $lessonId): array
    {
        if ($userId <= 0 || $lessonId <= 0) {
            return ['watched' => 0, 'duration' => 0, 'percent' => 0];
        }

        try {
            $row = Database::fetch(
                'SELECT watched_seconds, duration_seconds
                 FROM nv_lesson_watch
                 WHERE user_id = ? AND lesson_id = ?
                 LIMIT 1',
                [$userId, $lessonId]
            );
        } catch (Throwable $exception) {
            Logger::warning('student.watch_read_failed', ['lesson_id' => $lessonId]);

            return ['watched' => 0, 'duration' => 0, 'percent' => 0];
        }

        $watched  = max(0, (int) ($row['watched_seconds'] ?? 0));
        $duration = max(0, (int) ($row['duration_seconds'] ?? 0));

        return [
            'watched'  => $watched,
            'duration' => $duration,
            'percent'  => self::watchPercent($watched, $duration),
        ];
    }

    /**
     * Whole percentages, floored: 89.9% of a video has not been finished.
     */
    public static function watchPercent(int $watched, int $duration): int
    {
        if ($duration <= 0) {
            return 0;
        }

        return max(0, min(100, (int) floor(($watched / $duration) * 100)));
    }

    /**
     * Watch percentage for every lesson of a course in one query, for the
     * player sidebar. Lessons nobody watched are simply absent.
     *
     * @return array<int, int> lesson id => watched percent
     */
    public static function watchMap(int $userId, int $courseId): array
    {
        if ($userId <= 0 || $courseId <= 0) {
            return [];
        }

        try {
            $rows = Database::fetchAll(
                'SELECT lesson_id, watched_seconds, duration_seconds
                 FROM nv_lesson_watch
                 WHERE user_id = ? AND course_id = ?',
                [$userId, $courseId]
            );
        } catch (Throwable $exception) {
            Logger::warning('student.watch_map_failed', ['course_id' => $courseId]);

            return [];
        }

        $map = [];

        foreach ($rows as $row) {
            $percent = self::watchPercent(
                max(0, (int) ($row['watched_seconds'] ?? 0)),
                max(0, (int) ($row['duration_seconds'] ?? 0))
            );

            if ($percent > 0) {
                $map[(int) $row['lesson_id']] = $percent;
            }
        }

        return $map;
    }

    /**
     * Remember the last lesson a student opened. This never writes a progress
     * row and therefore never marks a lesson complete.
     *
     * @return array{ok: bool, error?: string}
     */
    public static function recordView(int $userId, int $lessonId): array
    {
        $lesson = self::lessonForUser($userId, $lessonId);

        if ($lesson === null) {
            return self::failure('not_found');
        }

        if ($lesson['enrollment_id'] === null) {
            return self::failure('enrollment_required');
        }

        try {
            Database::execute(
                'UPDATE nv_course_enrollments
                 SET last_lesson_id = ?, last_activity_at = NOW()
                 WHERE user_id = ? AND course_id = ?',
                [$lessonId, $userId, (int) $lesson['course_id']]
            );
        } catch (Throwable $exception) {
            Logger::error('student.view_failed', [
                'user_id'   => $userId,
                'lesson_id' => $lessonId,
                'message'   => $exception->getMessage(),
            ]);

            return self::failure('server');
        }

        return ['ok' => true];
    }

    /**
     * Save a playback position and the seconds actually watched since the
     * previous heartbeat for the session's student.
     *
     * Watch credit is clamped against the real elapsed time between heartbeats
     * so a seek or a tampered request cannot credit a whole video at once.
     *
     * @param mixed $position raw client value (numeric string or number)
     * @param mixed $watched  seconds played since the previous heartbeat
     * @param mixed $duration client-reported media duration in seconds
     * @param mixed $mediaKey which media block the position belongs to
     * @return array{ok: bool, position?: int, watched_seconds?: int, watch_percent?: int, duration?: int, error?: string}
     */
    public static function savePosition(int $userId, int $lessonId, $position, $watched = 0, $duration = 0, $mediaKey = ''): array
    {
        $lesson = self::lessonForUser($userId, $lessonId);

        if ($lesson === null) {
            return self::failure('not_found');
        }

        if ($lesson['enrollment_id'] === null) {
            return self::failure('enrollment_required');
        }

        if (!is_numeric($position)) {
            return self::failure('position');
        }

        $value = (float) $position;

        if (!is_finite($value) || $value < 0) {
            return self::failure('position');
        }

        $seconds = (int) floor($value);

        if ($seconds > self::MAX_POSITION_SECONDS) {
            return self::failure('position');
        }

        $clientDuration = is_numeric($duration) ? (int) floor((float) $duration) : 0;
        $clientDuration = max(0, min(self::MAX_POSITION_SECONDS, $clientDuration));

        $lessonDuration = $lesson['duration_seconds'] === null ? null : (int) $lesson['duration_seconds'];

        if ($lessonDuration !== null && $lessonDuration > 0 && $seconds > $lessonDuration) {
            $seconds = $lessonDuration;
        }

        $watchedStep = is_numeric($watched) ? (int) floor((float) $watched) : 0;
        $watchedStep = max(0, min(self::MAX_WATCH_STEP, $watchedStep));

        $mediaDuration = max($clientDuration, $lessonDuration ?? 0);

        // Only the block identifier is stored, and only safe characters survive.
        $mediaKey = preg_replace('/[^A-Za-z0-9_.:\-]/', '', is_string($mediaKey) ? $mediaKey : '') ?? '';
        $mediaKey = substr($mediaKey, 0, 64);
        $tracksMedia = Schema::hasColumn('nv_lesson_progress', 'media_key');

        try {
            $watch = Database::fetch(
                'SELECT watched_seconds, duration_seconds,
                        TIMESTAMPDIFF(SECOND, last_heartbeat_at, NOW()) AS gap
                 FROM nv_lesson_watch
                 WHERE user_id = ? AND lesson_id = ?
                 LIMIT 1',
                [$userId, $lessonId]
            );

            $allowed = $watch === null
                ? self::FIRST_WATCH_ALLOWANCE
                : max(0, (int) ($watch['gap'] ?? 0) + self::WATCH_GRACE);

            $watchStep = min($watchedStep, $allowed);
            $knownDuration = (int) ($watch['duration_seconds'] ?? 0);
            $storedDuration = max($knownDuration, $mediaDuration);

            Database::execute(
                'INSERT INTO nv_lesson_watch
                    (user_id, course_id, lesson_id, watched_seconds, duration_seconds, last_position, last_heartbeat_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                    watched_seconds = LEAST(86400, watched_seconds + VALUES(watched_seconds)),
                    duration_seconds = GREATEST(COALESCE(duration_seconds, 0), COALESCE(VALUES(duration_seconds), 0)),
                    last_position = VALUES(last_position),
                    last_heartbeat_at = NOW()',
                [
                    $userId,
                    (int) $lesson['course_id'],
                    $lessonId,
                    $watchStep,
                    $storedDuration > 0 ? $storedDuration : null,
                    $seconds,
                ]
            );

            Database::execute(
                $tracksMedia
                    ? 'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, media_key)
                       VALUES (?, ?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE position_seconds = VALUES(position_seconds),
                                               media_key = VALUES(media_key)'
                    : 'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds)
                       VALUES (?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE position_seconds = VALUES(position_seconds)',
                $tracksMedia
                    ? [$userId, (int) $lesson['course_id'], $lessonId, $seconds, $mediaKey]
                    : [$userId, (int) $lesson['course_id'], $lessonId, $seconds]
            );

            Database::execute(
                'UPDATE nv_course_enrollments
                 SET last_lesson_id = ?, last_activity_at = NOW()
                 WHERE user_id = ? AND course_id = ?',
                [$lessonId, $userId, (int) $lesson['course_id']]
            );
        } catch (Throwable $exception) {
            Logger::error('student.position_failed', [
                'user_id'   => $userId,
                'lesson_id' => $lessonId,
                'message'   => $exception->getMessage(),
            ]);

            return self::failure('server');
        }

        $watch         = self::watchRow($userId, $lessonId);
        $totalWatched  = $watch['watched'];
        $totalDuration = $watch['duration'];
        $percent       = $watch['percent'];
        $courseId      = (int) $lesson['course_id'];

        /*
         * Auto-completion is driven by measured watching, never by the playhead:
         * a student who seeks to the last second of a video has still only banked
         * the seconds they actually played. Text lessons (duration 0) and a
         * threshold of 0 stay out of this path entirely.
         */
        $threshold   = LearningRules::autoCompletePercent();
        $autoCompleted = false;
        $completed     = self::isCompleted($userId, $lessonId);

        if (!$completed && $threshold > 0 && $totalDuration > 0 && $percent >= $threshold) {
            $flip = self::setCompleted($userId, $lessonId, true);

            if (($flip['ok'] ?? false) === true) {
                $autoCompleted = true;
                $completed     = true;
            }
        }

        return [
            'ok'              => true,
            'position'        => $seconds,
            'watched_seconds' => $totalWatched,
            'watch_percent'   => $percent,
            'duration'        => $totalDuration,
            'completed'       => $completed,
            'auto_completed'  => $autoCompleted,
            'progress'        => $autoCompleted ? self::courseProgress($userId, $courseId) : null,
        ];
    }

    /**
     * Whether this student already completed the lesson.
     */
    public static function isCompleted(int $userId, int $lessonId): bool
    {
        if ($userId <= 0 || $lessonId <= 0) {
            return false;
        }

        try {
            return (int) Database::scalar(
                'SELECT COALESCE(completed_at IS NOT NULL, 0)
                 FROM nv_lesson_progress
                 WHERE user_id = ? AND lesson_id = ?
                 LIMIT 1',
                [$userId, $lessonId]
            ) === 1;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * Mark a lesson complete or clear the mark, then resync the enrollment.
     *
     * @return array{ok: bool, completed?: bool, progress?: array<string, mixed>, error?: string}
     */
    public static function setCompleted(int $userId, int $lessonId, bool $completed): array
    {
        $lesson = self::lessonForUser($userId, $lessonId);

        if ($lesson === null) {
            return self::failure('not_found');
        }

        if ($lesson['enrollment_id'] === null) {
            return self::failure('enrollment_required');
        }

        $courseId = (int) $lesson['course_id'];

        try {
            Database::transaction(static function () use ($userId, $courseId, $lessonId, $completed): void {
                if ($completed) {
                    Database::execute(
                        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, completed_at)
                         VALUES (?, ?, ?, NOW())
                         ON DUPLICATE KEY UPDATE completed_at = COALESCE(completed_at, NOW())',
                        [$userId, $courseId, $lessonId]
                    );
                } else {
                    Database::execute(
                        'UPDATE nv_lesson_progress
                         SET completed_at = NULL
                         WHERE user_id = ? AND lesson_id = ?',
                        [$userId, $lessonId]
                    );
                }

                self::syncEnrollment($userId, $courseId, $lessonId);
            });
        } catch (Throwable $exception) {
            Logger::error('student.complete_failed', [
                'user_id'   => $userId,
                'lesson_id' => $lessonId,
                'message'   => $exception->getMessage(),
            ]);

            return self::failure('server');
        }

        $progress = self::courseProgress($userId, $courseId);

        /*
         * Certificate issuance is a separate, best-effort step after the
         * progress transaction. It never changes the completion response and
         * never blocks the lesson if it fails; the certificates page retries
         * any due certificate later.
         */
        if ($completed && ($progress['status'] ?? '') === self::LEARNING_COMPLETED) {
            try {
                CertificateService::issueIfEligible($userId, $courseId);
            } catch (Throwable $exception) {
                Logger::error('student.certificate_after_complete_failed', [
                    'user_id'   => $userId,
                    'course_id' => $courseId,
                    'message'   => $exception->getMessage(),
                ]);
            }

            self::completionGrowthHooks($userId, $courseId);
        }

        // Badge checks are idempotent and never grant on a page view.
        if ($completed) {
            try {
                Achievements::evaluate($userId);
            } catch (Throwable $exception) {
                Logger::warning('achievements.after_lesson_failed', ['user_id' => $userId]);
            }
        }

        return [
            'ok'        => true,
            'completed' => $completed,
            'progress'  => $progress,
        ];
    }

    /**
     * Whether the session's student may record progress for a lesson.
     * Requires a published, visible lesson and a real enrollment.
     *
     * @return array<string, mixed>|null
     */
    public static function lessonForUser(int $userId, int $lessonId): ?array
    {
        if ($userId <= 0 || $lessonId <= 0) {
            return null;
        }

        return Database::fetch(
            'SELECT l.id, l.course_id, l.title_ar, l.duration_seconds,
                    c.slug, c.is_free, c.status,
                    e.id AS enrollment_id
             FROM nv_course_lessons l
             INNER JOIN nv_courses c ON c.id = l.course_id
             LEFT JOIN nv_course_enrollments e
                    ON e.course_id = c.id AND e.user_id = ?
                   AND e.status IN (?, ?)
             WHERE l.id = ? AND l.is_visible = 1 AND c.status = ?
             LIMIT 1',
            [
                $userId,
                self::ENROLLMENT_ACTIVE,
                self::ENROLLMENT_COMPLETED,
                $lessonId,
                AdminCourses::STATUS_PUBLISHED,
            ]
        );
    }

    /**
     * Latest lesson events plus enrollments that have no lesson activity yet
     * (a student who joined but has not started watching). Everything comes
     * from existing rows; no separate activity log is written.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function recentActivity(int $userId, int $limit = 5): array
    {
        if ($userId <= 0) {
            return [];
        }

        $limit = max(1, min(20, $limit));

        $rows = Database::fetchAll(
            'SELECT p.lesson_id, p.completed_at, p.position_seconds, p.updated_at,
                    l.title_ar AS lesson_title_ar,
                    c.slug AS course_slug, c.title_ar AS course_title_ar
             FROM nv_lesson_progress p
             INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
             INNER JOIN nv_courses c ON c.id = p.course_id AND c.status = ?
             WHERE p.user_id = ?
               AND (p.completed_at IS NOT NULL OR p.position_seconds > 0)
             ORDER BY p.updated_at DESC, p.id DESC
             LIMIT ' . $limit,
            [AdminCourses::STATUS_PUBLISHED, $userId]
        );

        $items = [];

        foreach ($rows as $row) {
            $completed = $row['completed_at'] !== null;
            $slug      = (string) $row['course_slug'];

            $items[] = [
                'type'         => $completed ? self::LEARNING_COMPLETED : self::LEARNING_IN_PROGRESS,
                'label'        => $completed
                    ? (string) __('student.activity.completed')
                    : (string) __('student.activity.watching'),
                'title'        => (string) $row['lesson_title_ar'],
                'course_title' => (string) $row['course_title_ar'],
                'url'          => url('courses/' . $slug . '/lesson/' . (int) $row['lesson_id']),
                'course_url'   => url('courses/' . $slug),
                'at'           => date('Y-m-d H:i', strtotime((string) $row['updated_at'])),
                '_ts'          => strtotime((string) $row['updated_at']) ?: 0,
            ];
        }

        $enrollments = Database::fetchAll(
            'SELECT e.created_at, c.slug, c.title_ar AS course_title_ar
             FROM nv_course_enrollments e
             INNER JOIN nv_courses c ON c.id = e.course_id AND c.status = ?
             WHERE e.user_id = ?
               AND NOT EXISTS (
                   SELECT 1 FROM nv_lesson_progress p
                   WHERE p.user_id = e.user_id AND p.course_id = e.course_id
                     AND (p.completed_at IS NOT NULL OR p.position_seconds > 0)
               )
             ORDER BY e.created_at DESC, e.id DESC
             LIMIT ' . $limit,
            [AdminCourses::STATUS_PUBLISHED, $userId]
        );

        foreach ($enrollments as $row) {
            $slug = (string) $row['slug'];

            $items[] = [
                'type'         => 'started',
                'label'        => (string) __('student.activity.started'),
                'title'        => (string) $row['course_title_ar'],
                'course_title' => (string) $row['course_title_ar'],
                'url'          => url('courses/' . $slug),
                'course_url'   => url('courses/' . $slug),
                'at'           => date('Y-m-d H:i', strtotime((string) $row['created_at'])),
                '_ts'          => strtotime((string) $row['created_at']) ?: 0,
            ];
        }

        usort($items, static fn (array $a, array $b): int => ($b['_ts'] ?? 0) <=> ($a['_ts'] ?? 0));

        $items = array_slice($items, 0, $limit);

        foreach ($items as &$item) {
            unset($item['_ts']);
        }
        unset($item);

        return $items;
    }

    /**
     * @param array<string, mixed> $enrollmentRow
     * @param array<int, int> $ordered
     * @param array<int, int> $completedIds
     * @return array<string, mixed>
     */
    private static function card(array $row, array $ordered, array $completedIds, int $started): array
    {
        $courseId = (int) $row['id'];
        $slug     = (string) $row['slug'];
        $total    = max(0, (int) $row['total_lessons']);
        $done     = count($completedIds);
        $percent  = self::percent($done, $total);
        $status   = self::learningStatus($total, $done, $started);

        $next = null;
        foreach ($ordered as $lessonId) {
            if (!in_array($lessonId, $completedIds, true)) {
                $next = $lessonId;
                break;
            }
        }

        $last = $row['last_lesson_id'] === null ? null : (int) $row['last_lesson_id'];

        if ($last !== null && !in_array($last, $ordered, true)) {
            $last = null;
        }

        $resume = $last ?? $next;
        $lessonUrl = url('courses/' . $slug . '/lesson/');

        $level = (string) ($row['level'] ?? '');

        $searchText = mb_strtolower(implode(' ', [
            (string) ($row['title_ar'] ?? ''),
            (string) ($row['summary_ar'] ?? ''),
            trim((string) ($row['instructor_first_name'] ?? '') . ' ' . (string) ($row['instructor_last_name'] ?? '')),
        ]));

        return [
            'id'                => $courseId,
            'slug'              => $slug,
            'title'             => (string) $row['title_ar'],
            'summary'           => (string) $row['summary_ar'],
            'search_text'       => $searchText,
            'cover_url'         => CourseMedia::coverUrl(
                $courseId,
                isset($row['image_path']) && (string) $row['image_path'] !== '' ? (string) $row['image_path'] : null
            ),
            'instructor_name'   => trim(
                trim((string) ($row['instructor_first_name'] ?? '')) . ' '
                . trim((string) ($row['instructor_last_name'] ?? ''))
            ),
            'level'             => $level,
            'level_label'       => $level === '' ? '' : (string) __('admin.courses.levels.' . $level),
            'is_free'           => (bool) ($row['is_free'] ?? false),
            'learning_status'   => $status,
            'status_label'      => (string) __('student.status.' . $status),
            'total_lessons'     => $total,
            'completed_lessons' => $done,
            'percent'           => $percent,
            'progress_text'     => (string) __('student.course.completed_of', [
                'completed' => $done,
                'total'     => $total,
            ]),
            'course_url'        => url('courses/' . $slug),
            'continue_url'      => $resume === null ? url('courses/' . $slug) : $lessonUrl . $resume,
            'continue_label'    => $status === self::LEARNING_COMPLETED
                ? (string) __('student.course.review')
                : ($status === self::LEARNING_NOT_STARTED
                    ? (string) __('student.course.start')
                    : (string) __('student.course.continue')),
            'enrolled_at'       => (string) $row['enrolled_at'],
            'last_activity_at'  => $row['last_activity_at'] === null ? '' : (string) $row['last_activity_at'],
        ];
    }

    /**
     * @return array<int, int>
     */
    private static function orderedLessonIds(int $courseId): array
    {
        $rows = Database::fetchAll(
            'SELECT l.id
             FROM nv_course_lessons l
             INNER JOIN nv_course_sections s ON s.id = l.section_id
             WHERE l.course_id = ? AND l.is_visible = 1
             ORDER BY s.sort_order ASC, s.id ASC, l.sort_order ASC, l.id ASC',
            [$courseId]
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * @param array<int, int> $courseIds
     * @return array<int, array<int, int>>
     */
    private static function completedMap(int $userId, array $courseIds): array
    {
        if ($courseIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

        $rows = Database::fetchAll(
            'SELECT p.course_id, p.lesson_id
             FROM nv_lesson_progress p
             INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
             WHERE p.user_id = ? AND p.completed_at IS NOT NULL
               AND p.course_id IN (' . $placeholders . ')',
            array_merge([$userId], $courseIds)
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['course_id']][] = (int) $row['lesson_id'];
        }

        return $map;
    }

    /**
     * @param array<int, int> $courseIds
     * @return array<int, int>
     */
    private static function startedMap(int $userId, array $courseIds): array
    {
        if ($courseIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

        $rows = Database::fetchAll(
            'SELECT p.course_id, COUNT(*) AS started
             FROM nv_lesson_progress p
             INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
             WHERE p.user_id = ?
               AND p.course_id IN (' . $placeholders . ')
             GROUP BY p.course_id',
            array_merge([$userId], $courseIds)
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['course_id']] = (int) $row['started'];
        }

        return $map;
    }

    private static function syncEnrollment(int $userId, int $courseId, int $lessonId): void
    {
        $progress = self::courseProgress($userId, $courseId);
        $done     = $progress['status'] === self::LEARNING_COMPLETED;

        Database::execute(
            'UPDATE nv_course_enrollments
             SET status = ?,
                 completed_at = ' . ($done ? 'COALESCE(completed_at, NOW())' : 'NULL') . ',
                 last_lesson_id = ?,
                 last_activity_at = NOW()
             WHERE user_id = ? AND course_id = ?',
            [$done ? self::ENROLLMENT_COMPLETED : self::ENROLLMENT_ACTIVE, $lessonId, $userId, $courseId]
        );
    }

    private static function learningStatus(int $total, int $completed, int $started): string
    {
        if ($total > 0 && $completed >= $total) {
            return self::LEARNING_COMPLETED;
        }

        if ($completed > 0 || $started > 0) {
            return self::LEARNING_IN_PROGRESS;
        }

        return self::LEARNING_NOT_STARTED;
    }

    private static function percent(int $completed, int $total): int
    {
        if ($total <= 0) {
            return 0;
        }

        return max(0, min(100, (int) round(($completed / $total) * 100)));
    }

    /**
     * @param array<string, mixed> $row
     */

    /**
     * @return array{ok: false, error: string}
     */
    private static function failure(string $error): array
    {
        return ['ok' => false, 'error' => $error];
    }

    /**
     * One deduplicated completion notification. Failures stay silent so the
     * lesson completion response is never affected.
     */
    private static function completionGrowthHooks(int $userId, int $courseId): void
    {
        if ($userId <= 0 || $courseId <= 0 || !Notifications::available()) {
            return;
        }

        try {
            $course = Database::fetch('SELECT slug, title_ar FROM nv_courses WHERE id = ?', [$courseId]);
        } catch (Throwable $exception) {
            return;
        }

        if ($course === null) {
            return;
        }

        $title = (string) ($course['title_ar'] ?? '');
        $slug  = (string) ($course['slug'] ?? '');

        Notifications::notify(
            $userId,
            'course_completed',
            'phase14.notifications.completion_title',
            ['course' => $title],
            'phase14.notifications.completion_body',
            [],
            $slug !== '' ? url('courses/' . $slug) : '',
            'completion.' . $courseId
        );
    }
}
