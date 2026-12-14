<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;
use Throwable;

/**
 * Manual lesson attendance (Phase 27).
 *
 * Attendance is opt-in per lesson (nv_course_lessons.attendance_mode = manual).
 * Only the course instructor/creator or an admin may read or write the roster;
 * students only read their own records. Attendance never changes certificate
 * or completion eligibility on its own.
 */
final class Attendance
{
    public const STATUSES = ['present', 'absent', 'late', 'excused'];
    public const MODES = ['none', 'manual'];
    private const ENROLLED_STATUSES = ['active', 'completed'];

    private static ?bool $supported = null;

    public static function supports(): bool
    {
        if (self::$supported === null) {
            try {
                self::$supported = Schema::hasTable('nv_attendance_records')
                    && Schema::hasTable('nv_course_lessons')
                    && Schema::hasColumn('nv_course_lessons', 'attendance_mode');
            } catch (Throwable $exception) {
                self::$supported = false;
            }
        }

        return self::$supported;
    }

    /** @param array<string, mixed> $actor */
    public static function isStaff(array $actor): bool
    {
        $role = (string) ($actor['role_name'] ?? '');

        return in_array($role, ['instructor', 'admin', 'super_admin'], true);
    }

    /** @param array<string, mixed> $actor */
    public static function isAdmin(array $actor): bool
    {
        return in_array((string) ($actor['role_name'] ?? ''), ['admin', 'super_admin'], true);
    }

    public static function today(): string
    {
        return date('Y-m-d');
    }

    public static function validDate(string $date): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return false;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    /**
     * Courses the actor may manage, limited to ones containing manual
     * attendance lessons.
     *
     * @param array<string, mixed> $actor
     * @return array<int, array<string, mixed>>
     */
    public static function manageableCourses(array $actor): array
    {
        if (!self::supports() || !self::isStaff($actor)) {
            return [];
        }

        $actorId = (int) ($actor['id'] ?? 0);
        $where = "c.status = 'published'";
        $params = [];

        if (!self::isAdmin($actor)) {
            $where .= ' AND (c.instructor_id = ? OR (c.instructor_id IS NULL AND c.created_by = ?))';
            $params[] = $actorId;
            $params[] = $actorId;
        }

        return Database::fetchAll(
            "SELECT c.id, c.title_ar, c.slug, c.instructor_id, c.created_by,
                    (SELECT COUNT(*) FROM nv_course_lessons l
                      WHERE l.course_id = c.id AND l.attendance_mode = 'manual') AS attendance_lessons,
                    (SELECT COUNT(*) FROM nv_course_enrollments e
                      WHERE e.course_id = c.id AND e.status IN ('active', 'completed')) AS students_count
             FROM nv_courses c
             WHERE {$where}
             HAVING attendance_lessons > 0
             ORDER BY c.title_ar ASC",
            $params
        );
    }

    /**
     * @param array<string, mixed> $actor
     * @return array<int, array<string, mixed>>|null
     */
    public static function courseLessons(array $actor, int $courseId): ?array
    {
        if (!self::supports() || !self::isStaff($actor) || $courseId <= 0) {
            return null;
        }

        $course = self::courseForActor($actor, $courseId);

        if ($course === null) {
            return null;
        }

        $rows = Database::fetchAll(
            "SELECT l.id, l.section_id, l.title_ar, l.sort_order, l.attendance_mode,
                    s.title_ar AS section_title,
                    (SELECT COUNT(*) FROM nv_attendance_records r WHERE r.lesson_id = l.id) AS records_count
             FROM nv_course_lessons l
             LEFT JOIN nv_course_sections s ON s.id = l.section_id
             WHERE l.course_id = ? AND l.attendance_mode = 'manual'
             ORDER BY s.sort_order ASC, s.id ASC, l.sort_order ASC, l.id ASC",
            [$courseId]
        );

        return ['course' => $course, 'lessons' => $rows];
    }

    /** @param array<string, mixed> $actor @return array<string, mixed>|null */
    private static function courseForActor(array $actor, int $courseId): ?array
    {
        $actorId = (int) ($actor['id'] ?? 0);
        $sql = 'SELECT c.id, c.title_ar, c.slug, c.instructor_id, c.created_by
                FROM nv_courses c WHERE c.id = ?';
        $params = [$courseId];

        if (!self::isAdmin($actor)) {
            $sql .= ' AND (c.instructor_id = ? OR (c.instructor_id IS NULL AND c.created_by = ?))';
            $params[] = $actorId;
            $params[] = $actorId;
        }

        $course = Database::fetch($sql, $params);

        return is_array($course) ? $course : null;
    }

    /**
     * Lesson + course for an authorized staff actor.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>|null
     */
    public static function lessonForActor(array $actor, int $lessonId): ?array
    {
        if (!self::supports() || !self::isStaff($actor) || $lessonId <= 0) {
            return null;
        }

        $lesson = Database::fetch(
            "SELECT l.id, l.course_id, l.section_id, l.title_ar, l.attendance_mode,
                    c.title_ar AS course_title, c.slug AS course_slug,
                    c.instructor_id, c.created_by
             FROM nv_course_lessons l
             INNER JOIN nv_courses c ON c.id = l.course_id
             WHERE l.id = ? AND l.attendance_mode = 'manual'",
            [$lessonId]
        );

        if (!is_array($lesson)) {
            return null;
        }

        $actorId = (int) ($actor['id'] ?? 0);

        if (!self::isAdmin($actor)) {
            $owner = $lesson['instructor_id'] !== null
                ? (int) $lesson['instructor_id']
                : (int) $lesson['created_by'];
            if ($owner !== $actorId) {
                return null;
            }
        }

        return $lesson;
    }

    /**
     * Roster for a lesson on a date with existing records and status counts.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>|null
     */
    public static function roster(array $actor, int $lessonId, string $date): ?array
    {
        $lesson = self::lessonForActor($actor, $lessonId);

        if ($lesson === null || !self::validDate($date)) {
            return null;
        }

        // Reject future sessions: attendance is only recorded for a day that
        // has actually started (Cairo timezone via app bootstrap).
        if ($date > self::today()) {
            $date = self::today();
        }

        $students = Database::fetchAll(
            "SELECT u.id, u.first_name, u.last_name, u.email,
                    e.status AS enrollment_status,
                    r.id AS record_id, r.status AS attendance_status, r.notes,
                    r.recorded_at, r.updated_at,
                    rec.first_name AS rec_first, rec.last_name AS rec_last
             FROM nv_course_enrollments e
             INNER JOIN nv_users u ON u.id = e.user_id
             LEFT JOIN nv_attendance_records r
                    ON r.student_id = u.id AND r.lesson_id = ? AND r.attendance_date = ?
             LEFT JOIN nv_users rec ON rec.id = r.recorded_by
             WHERE e.course_id = ? AND e.status IN ('active', 'completed')
             ORDER BY u.first_name ASC, u.last_name ASC, u.id ASC",
            [$lessonId, $date, (int) $lesson['course_id']]
        );

        $stats = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0, 'unrecorded' => 0];

        foreach ($students as &$student) {
            $status = (string) ($student['attendance_status'] ?? '');
            $student['status'] = in_array($status, self::STATUSES, true) ? $status : '';
            if ($student['status'] === '') {
                $stats['unrecorded']++;
            } else {
                $stats[$student['status']]++;
            }
        }
        unset($student);

        return [
            'lesson'   => $lesson,
            'date'     => $date,
            'students' => $students,
            'stats'    => $stats,
        ];
    }

    /**
     * Explicit save of a day's roster. Only enrolled students are accepted and
     * every row is inserted/updated exactly once (unique student+lesson+date).
     *
     * @param array<string, mixed> $actor
     * @param array<int|string, mixed> $statuses studentId => status
     * @param array<int|string, mixed> $notes studentId => note
     * @return array{ok: bool, reason?: string, saved?: int, errors?: array<int, string>}
     */
    public static function save(array $actor, int $lessonId, string $date, array $statuses, array $notes = []): array
    {
        if (!self::supports()) {
            return ['ok' => false, 'reason' => 'unavailable'];
        }

        $lesson = self::lessonForActor($actor, $lessonId);

        if ($lesson === null) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        if (!self::validDate($date)) {
            return ['ok' => false, 'reason' => 'validation', 'errors' => ['date' => 'invalid_date']];
        }

        if ($date > self::today()) {
            return ['ok' => false, 'reason' => 'validation', 'errors' => ['date' => 'future_date']];
        }

        $roster = self::roster($actor, $lessonId, $date);
        $allowed = [];

        foreach ((array) ($roster['students'] ?? []) as $student) {
            $allowed[(int) $student['id']] = true;
        }

        if ($allowed === []) {
            return ['ok' => false, 'reason' => 'validation', 'errors' => ['roster' => 'no_students']];
        }

        $clean = [];

        foreach ($statuses as $rawId => $rawStatus) {
            $studentId = (int) $rawId;
            if (!isset($allowed[$studentId])) {
                continue;
            }
            $status = strtolower(trim((string) $rawStatus));
            if ($status === '') {
                continue;
            }
            if (!in_array($status, self::STATUSES, true)) {
                return ['ok' => false, 'reason' => 'validation', 'errors' => ['status' => 'invalid']];
            }
            $note = isset($notes[$studentId]) ? trim((string) $notes[$studentId]) : '';
            if (function_exists('mb_substr')) {
                $note = mb_substr($note, 0, 255, 'UTF-8');
            } else {
                $note = substr($note, 0, 255);
            }
            $clean[$studentId] = ['status' => $status, 'notes' => $note];
        }

        if ($clean === []) {
            return ['ok' => false, 'reason' => 'validation', 'errors' => ['roster' => 'empty']];
        }

        $actorId = (int) ($actor['id'] ?? 0);
        $courseId = (int) $lesson['course_id'];
        $instructorId = $lesson['instructor_id'] !== null ? (int) $lesson['instructor_id'] : null;

        Database::transaction(function () use ($clean, $lessonId, $courseId, $instructorId, $date, $actorId): void {
            foreach ($clean as $studentId => $row) {
                Database::execute(
                    'INSERT INTO nv_attendance_records
                        (student_id, course_id, lesson_id, instructor_id, attendance_date,
                         status, notes, recorded_by, recorded_at, updated_by, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, NOW())
                     ON DUPLICATE KEY UPDATE
                        status = VALUES(status),
                        notes = VALUES(notes),
                        instructor_id = VALUES(instructor_id),
                        updated_by = VALUES(updated_by),
                        updated_at = NOW()',
                    [
                        $studentId,
                        $courseId,
                        $lessonId,
                        $instructorId,
                        $date,
                        $row['status'],
                        $row['notes'],
                        $actorId,
                        $actorId,
                    ]
                );
            }
        });

        return ['ok' => true, 'saved' => count($clean)];
    }

    /**
     * Student's own attendance log + summary.
     *
     * @return array{records: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public static function studentHistory(int $studentId): array
    {
        $empty = [
            'records' => [],
            'summary' => [
                'total' => 0, 'present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0,
                'percentage' => null, 'courses' => [],
            ],
        ];

        if ($studentId <= 0 || !self::supports()) {
            return $empty;
        }

        $rows = Database::fetchAll(
            "SELECT r.id, r.attendance_date, r.status, r.notes, r.recorded_at, r.updated_at,
                    c.id AS course_id, c.title_ar AS course_title,
                    l.id AS lesson_id, l.title_ar AS lesson_title,
                    i.first_name AS instructor_first, i.last_name AS instructor_last
             FROM nv_attendance_records r
             INNER JOIN nv_courses c ON c.id = r.course_id
             INNER JOIN nv_course_lessons l ON l.id = r.lesson_id
             LEFT JOIN nv_users i ON i.id = r.instructor_id
             WHERE r.student_id = ?
             ORDER BY r.attendance_date DESC, r.id DESC",
            [$studentId]
        );

        $summary = $empty['summary'];
        $perCourse = [];

        foreach ($rows as $row) {
            $status = (string) $row['status'];
            if (!in_array($status, self::STATUSES, true)) {
                continue;
            }
            $summary['total']++;
            $summary[$status]++;
            $courseId = (int) $row['course_id'];
            if (!isset($perCourse[$courseId])) {
                $perCourse[$courseId] = [
                    'course_id' => $courseId,
                    'title_ar'  => (string) $row['course_title'],
                    'total'     => 0, 'present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0,
                ];
            }
            $perCourse[$courseId]['total']++;
            $perCourse[$courseId][$status]++;
        }

        if ($summary['total'] > 0) {
            $summary['percentage'] = (int) round(($summary['present'] + $summary['late']) / $summary['total'] * 100);
        }

        foreach ($perCourse as &$course) {
            $course['percentage'] = $course['total'] > 0
                ? (int) round(($course['present'] + $course['late']) / $course['total'] * 100)
                : 0;
        }
        unset($course);

        $summary['courses'] = array_values($perCourse);

        return ['records' => $rows, 'summary' => $summary];
    }

    /**
     * Staff report rows per course/lesson/student, scoped to the actor.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $filters course_id, lesson_id, status, search, from, to
     * @return array<int, array<string, mixed>>
     */
    public static function reportRows(array $actor, array $filters = []): array
    {
        if (!self::supports() || !self::isStaff($actor)) {
            return [];
        }

        $where = ["l.attendance_mode = 'manual'"];
        $params = [];

        if (!self::isAdmin($actor)) {
            $actorId = (int) ($actor['id'] ?? 0);
            $where[] = '(c.instructor_id = ? OR (c.instructor_id IS NULL AND c.created_by = ?))';
            $params[] = $actorId;
            $params[] = $actorId;
        }

        $courseId = (int) ($filters['course_id'] ?? 0);
        if ($courseId > 0) {
            $where[] = 'r.course_id = ?';
            $params[] = $courseId;
        }

        $lessonId = (int) ($filters['lesson_id'] ?? 0);
        if ($lessonId > 0) {
            $where[] = 'r.lesson_id = ?';
            $params[] = $lessonId;
        }

        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }

        $from = (string) ($filters['from'] ?? '');
        if (self::validDate($from)) {
            $where[] = 'r.attendance_date >= ?';
            $params[] = $from;
        }

        $to = (string) ($filters['to'] ?? '');
        if (self::validDate($to)) {
            $where[] = 'r.attendance_date <= ?';
            $params[] = $to;
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . str_replace(['%', '_', '\\'], ['\\%', '\\_', '\\\\'], $search) . '%';
            $where[] = "(CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR u.email LIKE ? OR l.title_ar LIKE ? OR c.title_ar LIKE ?)";
            array_push($params, $like, $like, $like, $like);
        }

        return Database::fetchAll(
            'SELECT r.id, r.attendance_date, r.status, r.notes, r.recorded_at, r.updated_at,
                    u.id AS student_id, u.first_name, u.last_name, u.email,
                    c.id AS course_id, c.title_ar AS course_title,
                    l.id AS lesson_id, l.title_ar AS lesson_title,
                    i.first_name AS instructor_first, i.last_name AS instructor_last
             FROM nv_attendance_records r
             INNER JOIN nv_users u ON u.id = r.student_id
             INNER JOIN nv_courses c ON c.id = r.course_id
             INNER JOIN nv_course_lessons l ON l.id = r.lesson_id
             LEFT JOIN nv_users i ON i.id = r.instructor_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY r.attendance_date DESC, r.id DESC
             LIMIT 2000',
            $params
        );
    }

    /**
     * Aggregate percentages overall and per course for staff reports.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public static function summarizeRows(array $rows): array
    {
        $summary = [
            'total' => 0, 'present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0,
            'percentage' => null, 'courses' => [],
        ];

        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            if (!in_array($status, self::STATUSES, true)) {
                continue;
            }
            $summary['total']++;
            $summary[$status]++;
            $cid = (int) $row['course_id'];
            if (!isset($summary['courses'][$cid])) {
                $summary['courses'][$cid] = [
                    'course_id' => $cid,
                    'title_ar'  => (string) $row['course_title'],
                    'total'     => 0, 'present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0,
                ];
            }
            $summary['courses'][$cid]['total']++;
            $summary['courses'][$cid][$status]++;
        }

        if ($summary['total'] > 0) {
            $summary['percentage'] = (int) round(($summary['present'] + $summary['late']) / $summary['total'] * 100);
        }

        foreach ($summary['courses'] as &$course) {
            $course['percentage'] = $course['total'] > 0
                ? (int) round(($course['present'] + $course['late']) / $course['total'] * 100)
                : 0;
        }
        unset($course);

        $summary['courses'] = array_values($summary['courses']);

        return $summary;
    }

    /**
     * Per-lesson stats for a course (all recorded dates).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function lessonStats(int $courseId): array
    {
        if (!self::supports() || $courseId <= 0) {
            return [];
        }

        return Database::fetchAll(
            "SELECT l.id, l.title_ar, COUNT(r.id) AS total,
                    SUM(CASE WHEN r.status = 'present' THEN 1 ELSE 0 END) AS present,
                    SUM(CASE WHEN r.status = 'absent' THEN 1 ELSE 0 END) AS absent,
                    SUM(CASE WHEN r.status = 'late' THEN 1 ELSE 0 END) AS late,
                    SUM(CASE WHEN r.status = 'excused' THEN 1 ELSE 0 END) AS excused
             FROM nv_course_lessons l
             LEFT JOIN nv_attendance_records r ON r.lesson_id = l.id
             WHERE l.course_id = ? AND l.attendance_mode = 'manual'
             GROUP BY l.id, l.title_ar
             ORDER BY l.sort_order ASC, l.id ASC",
            [$courseId]
        );
    }
}
