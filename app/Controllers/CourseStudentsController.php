<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\CourseStudents;
use Throwable;

/**
 * Course-scoped student management for admins and instructors.
 *
 * The route role gate is only a coarse filter. Every method resolves the exact
 * course again and asks CourseStudents::canView(), so a hand-crafted URL can
 * never read another instructor's course, a student account can never reach
 * the data, and an admin without courses.view is rejected on both the page and
 * the JSON endpoints.
 */
final class CourseStudentsController extends Controller
{
    /** @param array<string, string> $params */
    public function index(array $params): Response
    {
        $courseId = $this->courseId($params);

        if ($courseId === 0) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $course = CourseStudents::course($courseId);

        if ($course === null) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $user = Auth::user();

        if (!CourseStudents::canView($courseId, $user)) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        $filters = $this->filters();
        $area = $this->area();
        $base = $area . '/courses/' . $courseId;

        return $this->privateView('course-students.index', [
            'seo'        => $this->seo(__('course_students.title'), __('course_students.lead')),
            'active'     => $area === 'admin' ? 'courses' : 'instructor',
            'course'     => $course,
            'area'       => $area,
            'base'       => $base,
            'filters'    => $filters,
            'list'       => CourseStudents::list($courseId, $filters),
            'dashboard'  => CourseStudents::dashboard(
                $courseId,
                $filters['days'],
                $filters['low'],
                $filters['near']
            ),
            'bodyClass'  => 'page-course-students page-' . $area . '-course-students',
        ]);
    }

    /** @param array<string, string> $params */
    public function data(array $params): Response
    {
        $courseId = $this->courseId($params);

        if ($courseId === 0) {
            return $this->jsonError('not_found', __('course_students.errors.not_found'), 404);
        }

        $course = CourseStudents::course($courseId);

        if ($course === null) {
            return $this->jsonError('not_found', __('course_students.errors.not_found'), 404);
        }

        if (!CourseStudents::canView($courseId, Auth::user())) {
            return $this->jsonError('forbidden', __('course_students.errors.forbidden'), 403);
        }

        $filters = $this->filters();
        $list = CourseStudents::list($courseId, $filters);

        return $this->json([
            'ok'         => true,
            'course'     => ['id' => $course['id'], 'title' => $course['title']],
            'filters'    => $filters,
            'list'       => $list,
            'dashboard'  => CourseStudents::dashboard(
                $courseId,
                $filters['days'],
                $filters['low'],
                $filters['near']
            ),
        ]);
    }

    /** @param array<string, string> $params */
    public function export(array $params): Response
    {
        $courseId = $this->courseId($params);

        if ($courseId === 0) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $course = CourseStudents::course($courseId);

        if ($course === null) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        if (!CourseStudents::canView($courseId, Auth::user())) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        $filters = $this->filters();
        $rows = CourseStudents::exportRows($courseId, $filters);
        $csv = $this->csv($rows);

        return Response::html($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="course-' . $courseId . '-students.csv"',
            'Cache-Control'       => 'no-store, private',
            'X-Robots-Tag'        => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string, string> $params */
    public function show(array $params): Response
    {
        $courseId = $this->courseId($params);

        if ($courseId === 0) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $studentId = $this->studentId($params);

        if ($studentId === 0) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $course = CourseStudents::course($courseId);

        if ($course === null) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        if (!CourseStudents::canView($courseId, Auth::user())) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        $detail = CourseStudents::detail($courseId, $studentId);

        if ($detail === null) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $area = $this->area();

        return $this->privateView('course-students.show', [
            'seo'        => $this->seo(
                __('course_students.detail.title', ['name' => (string) $detail['student']['name']]),
                __('course_students.detail.lead')
            ),
            'active'     => $area === 'admin' ? 'courses' : 'instructor',
            'course'     => $course,
            'area'       => $area,
            'base'       => $area . '/courses/' . $courseId,
            'detail'     => $detail,
            'filters'    => CourseStudents::normalizeFilters([]),
            'bodyClass'  => 'page-course-student page-' . $area . '-course-student',
        ]);
    }

    /** @param array<string, string> $params */
    public function detailData(array $params): Response
    {
        $courseId = $this->courseId($params);

        if ($courseId === 0) {
            return $this->jsonError('not_found', __('course_students.errors.not_found'), 404);
        }

        $studentId = $this->studentId($params);

        if ($studentId === 0) {
            return $this->jsonError('not_found', __('course_students.errors.not_found'), 404);
        }

        $course = CourseStudents::course($courseId);

        if ($course === null) {
            return $this->jsonError('not_found', __('course_students.errors.not_found'), 404);
        }

        if (!CourseStudents::canView($courseId, Auth::user())) {
            return $this->jsonError('forbidden', __('course_students.errors.forbidden'), 403);
        }

        $detail = CourseStudents::detail($courseId, $studentId);

        if ($detail === null) {
            return $this->jsonError('not_found', __('course_students.errors.not_found'), 404);
        }

        return $this->json([
            'ok'     => true,
            'course' => ['id' => $course['id'], 'title' => $course['title']],
            'detail' => $detail,
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    private function courseId(array $params): int
    {
        $raw = (string) ($params['id'] ?? '');

        if (preg_match('/^\d{1,10}$/', $raw) !== 1) {
            return 0;
        }

        $id = (int) $raw;

        return $id > 0 ? $id : 0;
    }

    /**
     * @param array<string, string> $params
     */
    private function studentId(array $params): int
    {
        $raw = (string) ($params['studentId'] ?? '');

        if (preg_match('/^\d{1,10}$/', $raw) !== 1) {
            return 0;
        }

        $id = (int) $raw;

        return $id > 0 ? $id : 0;
    }

    /**
     * @return array{q: string, class: string, sort: string, page: int, per_page: int, days: int, low: int, near: int}
     */
    private function filters(): array
    {
        return CourseStudents::normalizeFilters([
            'q'        => $this->query('q'),
            'class'    => $this->query('class'),
            'sort'     => $this->query('sort'),
            'page'     => $this->query('page'),
            'per_page' => $this->query('per_page'),
            'days'     => $this->query('days'),
            'low'      => $this->query('low'),
            'near'     => $this->query('near'),
        ]);
    }

    private function query(string $key): string
    {
        $value = Request::query($key, '');

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function area(): string
    {
        return str_starts_with(Request::path(), '/admin/') ? 'admin' : 'instructor';
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function csv(array $rows): string
    {
        $headers = [
            __('course_students.export.name'),
            __('course_students.export.email'),
            __('course_students.export.enrolled_at'),
            __('course_students.export.access'),
            __('course_students.export.state'),
            __('course_students.export.progress'),
            __('course_students.export.completed_lessons'),
            __('course_students.export.total_lessons'),
            __('course_students.export.started_unfinished'),
            __('course_students.export.not_started_lessons'),
            __('course_students.export.last_lesson'),
            __('course_students.export.last_learning'),
            __('course_students.export.watch_seconds'),
        ];

        $lines = [$this->csvLine($headers)];

        foreach ($rows as $row) {
            $status = (string) $row['enrollment_status'];
            $source = (string) $row['enrollment_source'];
            $access = in_array($status, ['active', 'completed'], true)
                ? __('course_students.access.status.' . $status)
                : $status;
            $sourceLabel = in_array($source, ['self', 'purchase'], true)
                ? __('course_students.access.source.' . $source)
                : $source;

            if ($sourceLabel !== '') {
                $access .= ' / ' . $sourceLabel;
            }

            $lines[] = $this->csvLine([
                (string) $row['name'],
                (string) $row['email'],
                $this->formatDate($row['enrolled_at'] ?? null),
                $access,
                __('course_students.states.' . (string) $row['state']),
                (string) (int) $row['percent'] . '%',
                (string) (int) $row['completed_lessons'],
                (string) (int) $row['total_lessons'],
                (string) (int) $row['in_progress_lessons'],
                (string) (int) $row['not_started_lessons'],
                (string) ($row['last_lesson_title'] ?? ''),
                $this->formatDate($row['last_learning_at'] ?? null),
                !empty($row['watch_available']) ? (string) (int) $row['watched_seconds'] : '',
            ]);
        }

        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    /**
     * @param array<int, string> $values
     */
    private function csvLine(array $values): string
    {
        $cells = [];

        foreach ($values as $value) {
            $cells[] = '"' . str_replace('"', '""', $value) . '"';
        }

        return implode(',', $cells);
    }

    private function formatDate(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            $time = strtotime((string) $value);
        } catch (Throwable $exception) {
            $time = false;
        }

        return $time !== false ? date('d/m/Y H:i', $time) : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function privateView(string $view, array $data = [], int $status = 200): Response
    {
        return $this->privateResponse($this->view($view, $data, $status));
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): Response
    {
        return Response::json($data, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function jsonError(string $code, string $message, int $status): Response
    {
        return $this->json([
            'ok'    => false,
            'error' => [
                'code'    => $code,
                'message' => $message,
            ],
        ], $status);
    }
}
