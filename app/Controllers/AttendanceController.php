<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Attendance;
use App\Services\Auth;
use Throwable;

/**
 * Manual lesson attendance: staff roster, explicit save, reports, CSV export
 * and the student's own attendance log. Every action re-resolves the actor
 * from the session and authorizes course ownership in Attendance.
 */
final class AttendanceController extends Controller
{
    public function index(): Response
    {
        $actor = $this->staff();

        if ($actor === null) {
            return $this->redirect(url('login'));
        }

        if (!Attendance::supports()) {
            return $this->staffView('attendance.index', [
                'supported' => false,
                'courses'   => [],
                'course'    => null,
                'lessons'   => [],
                'lessonStats' => [],
                'rows'      => [],
                'summary'   => Attendance::summarizeRows([]),
                'filters'   => [],
                'isAdmin'   => Attendance::isAdmin($actor),
                'flash'     => flash_get(),
                'bodyClass' => 'page-attendance page-staff-attendance',
            ]);
        }

        $filters = [
            'course_id' => (int) Request::query('course_id', 0),
            'lesson_id' => (int) Request::query('lesson_id', 0),
            'status'    => (string) Request::query('status', ''),
            'search'    => (string) Request::query('search', ''),
            'from'      => (string) Request::query('from', ''),
            'to'        => (string) Request::query('to', ''),
        ];

        $courses = Attendance::manageableCourses($actor);
        $allowedCourseIds = array_map(static fn (array $c): int => (int) $c['id'], $courses);

        // A staff member can only filter to a course they manage.
        if ($filters['course_id'] > 0 && !in_array($filters['course_id'], $allowedCourseIds, true)) {
            $filters['course_id'] = 0;
            $filters['lesson_id'] = 0;
        }

        $course = null;
        $lessons = [];
        $lessonStats = [];

        if ($filters['course_id'] > 0) {
            $detail = Attendance::courseLessons($actor, $filters['course_id']);
            if ($detail !== null) {
                $course = $detail['course'];
                $lessons = $detail['lessons'];
                $lessonStats = Attendance::lessonStats($filters['course_id']);
                $validLessonIds = array_map(static fn (array $l): int => (int) $l['id'], $lessons);
                if ($filters['lesson_id'] > 0 && !in_array($filters['lesson_id'], $validLessonIds, true)) {
                    $filters['lesson_id'] = 0;
                }
            }
        }

        $rows = Attendance::reportRows($actor, $filters);
        $summary = Attendance::summarizeRows($rows);

        return $this->staffView('attendance.index', [
            'supported'   => true,
            'courses'     => $courses,
            'course'      => $course,
            'lessons'     => $lessons,
            'lessonStats' => $lessonStats,
            'rows'        => $rows,
            'summary'     => $summary,
            'filters'     => $filters,
            'isAdmin'     => Attendance::isAdmin($actor),
            'flash'       => flash_get(),
            'bodyClass'   => 'page-attendance page-staff-attendance',
        ]);
    }

    /** @param array<string, string> $params */
    public function roster(array $params): Response
    {
        $actor = $this->staff();

        if ($actor === null) {
            return $this->redirect(url('login'));
        }

        $lessonId = (int) ($params['id'] ?? 0);
        $date = (string) Request::query('date', Attendance::today());

        if (!Attendance::validDate($date)) {
            $date = Attendance::today();
        }

        if (!Attendance::supports()) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $roster = Attendance::roster($actor, $lessonId, $date);

        if ($roster === null) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        if ($roster['date'] !== $date) {
            $date = (string) $roster['date'];
        }

        // Recent recorded dates for quick navigation.
        $dates = [];
        try {
            $dateRows = \App\Core\Database::fetchAll(
                'SELECT DISTINCT attendance_date FROM nv_attendance_records WHERE lesson_id = ? ORDER BY attendance_date DESC LIMIT 20',
                [$lessonId]
            );
            foreach ($dateRows as $row) {
                $dates[] = (string) $row['attendance_date'];
            }
        } catch (Throwable $exception) {
            $dates = [];
        }

        return $this->staffView('attendance.roster', [
            'roster'    => $roster,
            'lesson'    => $roster['lesson'],
            'date'      => $date,
            'dates'     => $dates,
            'isAdmin'   => Attendance::isAdmin($actor),
            'flash'     => flash_get(),
            'bodyClass' => 'page-attendance page-attendance-roster',
        ]);
    }

    /** @param array<string, string> $params */
    public function save(array $params): Response
    {
        $actor = $this->staff();

        if ($actor === null) {
            return $this->redirect(url('login'));
        }

        $lessonId = (int) ($params['id'] ?? 0);
        $date = (string) Request::post('date', Attendance::today());
        $statuses = Request::post('status', []);
        $notes = Request::post('notes', []);

        $statuses = is_array($statuses) ? $statuses : [];
        $notes = is_array($notes) ? $notes : [];

        try {
            $result = Attendance::save($actor, $lessonId, $date, $statuses, $notes);
        } catch (Throwable $exception) {
            Logger::error('attendance.save_failed', ['message' => $exception->getMessage(), 'lesson' => $lessonId]);
            flash_set('error', 'attendance.flash.save_failed');
            return $this->redirect(url('attendance/lesson/' . $lessonId) . '?date=' . rawurlencode($date));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'failed');
            $key = match ($reason) {
                'unavailable' => 'attendance.flash.unavailable',
                'forbidden'   => 'attendance.flash.forbidden',
                'validation'  => 'attendance.flash.invalid',
                default       => 'attendance.flash.save_failed',
            };
            flash_set('error', $key);
            return $this->redirect(url('attendance/lesson/' . $lessonId) . '?date=' . rawurlencode($date));
        }

        flash_set('success', 'attendance.flash.saved', ['count' => (int) ($result['saved'] ?? 0)]);
        return $this->redirect(url('attendance/lesson/' . $lessonId) . '?date=' . rawurlencode($date));
    }

    public function export(): Response
    {
        $actor = $this->staff();

        if ($actor === null) {
            return $this->redirect(url('login'));
        }

        $filters = [
            'course_id' => (int) Request::query('course_id', 0),
            'lesson_id' => (int) Request::query('lesson_id', 0),
            'status'    => (string) Request::query('status', ''),
            'search'    => (string) Request::query('search', ''),
            'from'      => (string) Request::query('from', ''),
            'to'        => (string) Request::query('to', ''),
        ];

        $courses = Attendance::manageableCourses($actor);
        $allowedCourseIds = array_map(static fn (array $c): int => (int) $c['id'], $courses);
        if ($filters['course_id'] > 0 && !in_array($filters['course_id'], $allowedCourseIds, true)) {
            $filters['course_id'] = 0;
        }

        $rows = Attendance::reportRows($actor, $filters);
        $path = tempnam(sys_get_temp_dir(), 'nv_att_');
        if ($path === false) {
            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        $handle = fopen($path, 'wb');
        if ($handle === false) {
            @unlink($path);
            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        // UTF-8 BOM so Excel opens Arabic correctly.
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, [
            __('attendance.export.date'),
            __('attendance.export.student'),
            __('attendance.export.email'),
            __('attendance.export.course'),
            __('attendance.export.lesson'),
            __('attendance.export.status'),
            __('attendance.export.notes'),
            __('attendance.export.instructor'),
        ]);

        foreach ($rows as $row) {
            $status = (string) $row['status'];
            fputcsv($handle, [
                (string) $row['attendance_date'],
                self::csvSafe(trim((string) $row['first_name'] . ' ' . (string) $row['last_name'])),
                self::csvSafe((string) $row['email']),
                self::csvSafe((string) $row['course_title']),
                self::csvSafe((string) $row['lesson_title']),
                self::csvSafe((string) __('attendance.statuses.' . $status)),
                self::csvSafe((string) ($row['notes'] ?? '')),
                self::csvSafe(trim((string) ($row['instructor_first'] ?? '') . ' ' . (string) ($row['instructor_last'] ?? ''))),
            ]);
        }
        fclose($handle);
        register_shutdown_function(static function () use ($path): void {
            @unlink($path);
        });

        $response = Response::file($path, 'text/csv; charset=UTF-8', 200, [
            'Content-Disposition' => 'attachment; filename="attendance-report-' . date('Y-m-d') . '.csv"',
            'Cache-Control'       => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag'        => 'noindex, nofollow',
        ]);

        return $this->privateResponse($response);
    }

    public function student(): Response
    {
        $user = Auth::user();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $userId = (int) ($user['id'] ?? 0);
        $history = Attendance::studentHistory($userId);

        return $this->privateResponse($this->view('student.attendance', [
            'seo'       => $this->seo(__('student.attendance.title'), __('student.attendance.lead')),
            'supported' => Attendance::supports(),
            'records'   => $history['records'],
            'summary'   => $history['summary'],
            'flash'     => flash_get(),
            'bodyClass' => 'page-student page-student-attendance',
        ]))->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private static function csvSafe(string $value): string
    {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /** @return array<string, mixed>|null */
    private function staff(): ?array
    {
        $user = Auth::user();

        if ($user === null || !Attendance::isStaff($user)) {
            return null;
        }

        return $user;
    }

    /** @param array<string, mixed> $data */
    private function staffView(string $view, array $data = [], int $status = 200): Response
    {
        return $this->privateResponse($this->view($view, $data, $status));
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
