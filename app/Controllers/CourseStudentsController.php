<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\AssessmentPolicy;
use App\Services\Auth;
use App\Services\CourseStudents;
use App\Services\XlsxWriter;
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
        $format = strtolower($this->query('format')) === 'csv' ? 'csv' : 'xlsx';
        $headers = $this->exportHeaders();
        $dataRows = $this->exportDataRows($courseId, $rows);

        if ($format === 'csv') {
            $csv = $this->csv($headers, $dataRows);

            return Response::html($csv, 200, [
                'Content-Type'        => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="course-' . $courseId . '-students.csv"',
                'Cache-Control'       => 'no-store, private',
                'X-Robots-Tag'        => 'noindex, nofollow',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $courseTitle = (string) (($course['title'] ?? $course['title_ar'] ?? '') ?: ('#' . $courseId));
        $filterLines = [];

        if ($filters['q'] !== '') {
            $filterLines[] = __('course_students.export_meta.search') . ': ' . $filters['q'];
        }

        if ($filters['class'] !== 'all') {
            $filterLines[] = __('course_students.export_meta.class') . ': ' . $filters['class'];
        }

        $filterLines[] = __('course_students.export_meta.days', ['days' => (string) (int) $filters['days']]);

        $binary = XlsxWriter::build([
            'title'      => __('course_students.export_title', ['course' => $courseTitle]),
            'subtitle'   => __('course_students.academy_brand'),
            'meta'       => [
                __('course_students.export_meta.course') . ': ' . $courseTitle,
                __('course_students.export_meta.students') . ': ' . count($dataRows),
                __('course_students.export_meta.date') . ': ' . date('d/m/Y H:i'),
            ],
            'filters'    => $filterLines,
            'headers'    => $headers,
            'rows'       => $dataRows,
            'widths'     => [28, 30, 16, 22, 12, 13, 13, 26, 30, 26],
            'types'      => ['text', 'text', 'text', 'text', 'percent', 'int', 'int', 'text', 'text', 'text'],
            'sheet_name' => __('course_students.export_meta.sheet'),
            'orientation' => 'landscape',
            'freeze'     => true,
            'auto_filter' => true,
            'print_title' => true,
            'footer'     => __('course_students.export_meta.footer'),
        ]);

        $filename = 'course-' . $courseId . '-students-' . date('Y-m-d') . '.xlsx';

        return Response::html($binary, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length'      => (string) strlen($binary),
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
            'assessment' => AssessmentPolicy::assess($studentId, $courseId),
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
            'assessment' => AssessmentPolicy::assess($studentId, $courseId),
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

    /** @return array<int, string> */
    private function exportHeaders(): array
    {
        return [
            __('course_students.export.name'),
            __('course_students.export.email'),
            __('course_students.export.enrolled_at'),
            __('course_students.export.access'),
            __('course_students.export.progress'),
            __('course_students.export.completed_lessons'),
            __('course_students.export.total_lessons'),
            __('course_students.export.quiz_scores'),
            __('course_students.export.assignment_status'),
            __('course_students.export.final_result'),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<int, array{v: mixed, type: string, status?: string}>>
     */
    private function exportDataRows(int $courseId, array $rows): array
    {
        $out = [];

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

            $accessStatus = $status === 'active' ? 'success' : ($status === 'completed' ? 'info' : 'warning');
            $assessment = AssessmentPolicy::assess((int) $row['user_id'], $courseId);
            $ok = ($assessment['ok'] ?? false) === true;
            $metrics = $ok ? (array) ($assessment['metrics'] ?? []) : [];
            $eligible = $ok && ($assessment['eligible'] ?? false) === true;

            $progress = $ok ? (int) ($metrics['progress_percent'] ?? 0) : (int) ($row['percent'] ?? 0);

            $quizText = __('course_students.export_meta.no_quizzes');
            $quizStatus = 'neutral';

            if ($ok && (int) ($metrics['quizzes_total'] ?? 0) > 0) {
                $completedQuizzes = (int) ($metrics['quizzes_completed'] ?? 0);
                $totalQuizzes = (int) ($metrics['quizzes_total'] ?? 0);
                $quizText = $completedQuizzes . '/' . $totalQuizzes;
                if (($metrics['quiz_average_percent'] ?? null) !== null) {
                    $quizText .= ' • ' . __('course_students.export_meta.average') . ': '
                        . $this->percentText($metrics['quiz_average_percent']);
                }
                $quizStatus = $completedQuizzes >= $totalQuizzes ? 'info' : 'warning';
            }

            $assignText = __('course_students.export_meta.no_assignments');
            $assignStatus = 'neutral';

            if ($ok && (int) ($metrics['assignments_total'] ?? 0) > 0) {
                $completedAssign = (int) ($metrics['assignments_completed'] ?? 0);
                $totalAssign = (int) ($metrics['assignments_total'] ?? 0);
                $pending = (int) ($metrics['assignments_pending'] ?? 0);
                $assignText = $completedAssign . '/' . $totalAssign;
                if ($pending > 0) {
                    $assignText .= ' • ' . __('course_students.export_meta.pending') . ': ' . $pending;
                }
                if (($metrics['assignment_average_percent'] ?? null) !== null) {
                    $assignText .= ' • ' . __('course_students.export_meta.average') . ': '
                        . $this->percentText($metrics['assignment_average_percent']);
                }
                $assignStatus = $pending === 0 ? 'success' : 'warning';
            }

            $finalText = '—';
            $finalStatus = 'neutral';

            if ($ok && ($metrics['final_grade_percent'] ?? null) !== null) {
                $finalText = $this->percentText($metrics['final_grade_percent'])
                    . ' — ' . ($eligible
                        ? __('course_students.export_meta.eligible')
                        : __('course_students.export_meta.not_eligible'));
                $finalStatus = $eligible ? 'success' : 'danger';
            } elseif ($ok) {
                $finalText = $eligible
                    ? __('course_students.export_meta.eligible')
                    : __('course_students.export_meta.not_eligible');
                $finalStatus = $eligible ? 'success' : 'warning';
            }

            $enrolled = $row['enrolled_at'] ?? null;
            $enrolledText = '';
            if ($enrolled !== null && $enrolled !== '') {
                $time = strtotime((string) $enrolled);
                $enrolledText = $time !== false ? date('d/m/Y', $time) : '';
            }

            $out[] = [
                ['v' => (string) $row['name'], 'type' => 'text'],
                ['v' => (string) $row['email'], 'type' => 'text'],
                ['v' => $enrolledText, 'type' => 'text'],
                ['v' => $access, 'type' => 'text', 'status' => $accessStatus],
                ['v' => $progress, 'type' => 'percent'],
                ['v' => (int) ($row['completed_lessons'] ?? 0), 'type' => 'int'],
                ['v' => (int) ($row['total_lessons'] ?? 0), 'type' => 'int'],
                ['v' => $quizText, 'type' => 'text', 'status' => $quizStatus],
                ['v' => $assignText, 'type' => 'text', 'status' => $assignStatus],
                ['v' => $finalText, 'type' => 'text', 'status' => $finalStatus],
            ];
        }

        return $out;
    }

    private function percentText(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $formatted = rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.');

        return $formatted . '%';
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, array<int, array{v: mixed, type?: string, status?: string}>> $rows
     */
    private function csv(array $headers, array $rows): string
    {
        $lines = [$this->csvLine($headers)];

        foreach ($rows as $row) {
            $cells = [];

            foreach ($row as $cell) {
                $value = $cell['v'] ?? '';
                $type = (string) ($cell['type'] ?? 'text');

                if ($type === 'percent' && is_numeric($value)) {
                    $value = $this->percentText($value);
                }

                $cells[] = (string) $value;
            }

            $lines[] = $this->csvLine($cells);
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
