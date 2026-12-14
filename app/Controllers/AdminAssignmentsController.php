<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Assignments;
use App\Services\Auth;
use App\Services\SubmissionMedia;
use Throwable;

/**
 * Admin assignment management, editing and grading. Reads need admin.access +
 * courses.view; writes need courses.manage and are re-authorized in the
 * service under row locks.
 */
class AdminAssignmentsController extends Controller
{
    protected function area(): string
    {
        return "admin";
    }

    protected function basePath(): string
    {
        return "admin/assignments";
    }

    public function index(): Response
    {
        return $this->renderIndex();
    }

    public function create(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $input = $this->postedInput(true);

        try {
            $result = Assignments::create($actorId, $input, self::uploadedResources());
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.create_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            if (($result['reason'] ?? '') === 'validation') {
                return $this->renderIndex(
                    $this->messages((array) ($result['errors'] ?? [])),
                    $this->oldValues()
                );
            }

            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        flash_set('success', 'admin.assignments.flash.created');
        return $this->redirect(url($this->basePath()));
    }

    /** @param array<string, string> $params */
    public function update(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $assignmentId = $this->id($params, 'id');

        try {
            $result = Assignments::update($actorId, $assignmentId, $this->postedInput(false), self::uploadedResources());
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.update_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            if (($result['reason'] ?? '') === 'validation') {
                return $this->renderDetail(
                    $assignmentId,
                    $this->messages((array) ($result['errors'] ?? [])),
                    $this->oldValues()
                );
            }

            return $this->privateResponse($this->abort(
                ($result['reason'] ?? '') === 'not_found' ? 404 : 403,
                ($result['reason'] ?? '') === 'not_found' ? 'errors.404' : 'errors.403'
            ));
        }

        flash_set('success', 'admin.assignments.flash.updated');
        return $this->redirect(url($this->basePath() . '/' . $assignmentId));
    }

    /** @param array<string, string> $params */
    public function detail(array $params): Response
    {
        return $this->renderDetail($this->id($params, 'id'));
    }

    /** @param array<string, string> $params */
    public function grade(array $params): Response
    {
        $actorId = Auth::id();
        $assignmentId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::grade(
                $actorId,
                $this->id($params, 'submissionId'),
                Request::post('score', ''),
                (string) Request::post('feedback', '')
            );
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.grade_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            if (($result['reason'] ?? '') === 'validation') {
                $messages = $this->messages((array) ($result['errors'] ?? []));
                flash_set('error', 'admin.assignments.flash.invalid_score', ['message' => reset($messages) ?: '']);
            } else {
                flash_set('error', 'admin.assignments.flash.grade_failed');
            }

            return $this->redirect(url($this->basePath() . '/' . $assignmentId));
        }

        flash_set('success', 'admin.assignments.flash.graded');
        return $this->redirect(url($this->basePath() . '/' . $assignmentId));
    }

    /** @param array<string, string> $params */
    public function review(array $params): Response
    {
        $actorId = Auth::id();
        $assignmentId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::markUnderReview($actorId, $this->id($params, 'submissionId'));
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.review_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'admin.assignments.flash.action_failed');

            return $this->redirect(url($this->basePath() . '/' . $assignmentId));
        }

        if (($result['ok'] ?? false) !== true) {
            flash_set('error', ($result['reason'] ?? '') === 'forbidden'
                ? 'admin.assignments.flash.action_failed'
                : 'admin.assignments.flash.action_failed');
        } else {
            flash_set('success', 'admin.assignments.flash.under_review');
        }

        return $this->redirect(url($this->basePath() . '/' . $assignmentId));
    }

    /** @param array<string, string> $params */
    public function requestResubmission(array $params): Response
    {
        $actorId = Auth::id();
        $assignmentId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::requestResubmission(
                $actorId,
                $this->id($params, 'submissionId'),
                (string) Request::post('feedback', '')
            );
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.resubmission_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'admin.assignments.flash.action_failed');

            return $this->redirect(url($this->basePath() . '/' . $assignmentId));
        }

        if (($result['ok'] ?? false) !== true) {
            if (($result['reason'] ?? '') === 'validation') {
                $messages = $this->messages((array) ($result['errors'] ?? []));
                flash_set('error', 'admin.assignments.flash.action_failed', ['message' => reset($messages) ?: '']);
            } else {
                flash_set('error', 'admin.assignments.flash.action_failed');
            }
        } else {
            flash_set('success', 'admin.assignments.flash.resubmission_requested');
        }

        return $this->redirect(url($this->basePath() . '/' . $assignmentId));
    }

    /** @param array<string, string> $params */
    public function correction(array $params): Response
    {
        $actorId = Auth::id();
        $assignmentId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $input = [
            'score'         => Request::post('score', ''),
            'feedback'      => (string) Request::post('feedback', ''),
            'deductions'    => (string) Request::post('deductions', ''),
            'mistakes'      => (string) Request::post('mistakes', ''),
            'solutions'     => (string) Request::post('solutions', ''),
            'tips'          => (string) Request::post('tips', ''),
            'task_scores'   => is_array($_POST['task_scores'] ?? null) ? $_POST['task_scores'] : [],
            'task_feedback' => is_array($_POST['task_feedback'] ?? null) ? $_POST['task_feedback'] : [],
            'notes'         => [],
        ];

        $noteBodies = is_array($_POST['note_body'] ?? null) ? $_POST['note_body'] : [];
        $noteTasks = is_array($_POST['note_task'] ?? null) ? $_POST['note_task'] : [];

        foreach ($noteBodies as $index => $body) {
            $input['notes'][] = [
                'body'    => is_scalar($body) ? (string) $body : '',
                'task_id' => is_scalar($noteTasks[$index] ?? null) ? (string) $noteTasks[$index] : '',
            ];
        }

        // Optional dynamic notes[body][] / notes[task_id][] shape.
        $groupedNotes = $_POST['notes'] ?? null;

        if (is_array($groupedNotes)) {
            $bodies = is_array($groupedNotes['body'] ?? null) ? $groupedNotes['body'] : [];
            $tasks = is_array($groupedNotes['task_id'] ?? null) ? $groupedNotes['task_id'] : [];

            foreach ($bodies as $index => $body) {
                $input['notes'][] = [
                    'body'    => is_scalar($body) ? (string) $body : '',
                    'task_id' => is_scalar($tasks[$index] ?? null) ? (string) $tasks[$index] : '',
                ];
            }
        }

        try {
            $result = Assignments::saveCorrection($actorId, $this->id($params, 'submissionId'), $input);
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.correction_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'admin.assignments.flash.correction_failed');

            return $this->redirect(url($this->basePath() . '/' . $assignmentId));
        }

        if (($result['ok'] ?? false) !== true) {
            if (($result['reason'] ?? '') === 'validation') {
                $messages = $this->messages((array) ($result['errors'] ?? []));
                flash_set('error', 'admin.assignments.flash.correction_invalid', ['message' => reset($messages) ?: '']);
            } elseif (($result['reason'] ?? '') === 'not_found') {
                flash_set('error', 'admin.assignments.flash.correction_failed');
            } else {
                flash_set('error', 'admin.assignments.flash.correction_failed');
            }

            return $this->redirect(url($this->basePath() . '/' . $assignmentId));
        }

        flash_set('success', 'admin.assignments.flash.correction_sent');
        return $this->redirect(url($this->basePath() . '/' . $assignmentId));
    }

    /** @param array<string, string> $params */
    public function addExemption(array $params): Response
    {
        $actorId = Auth::id();
        $assignmentId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::addExemption(
                $actorId,
                $assignmentId,
                (string) Request::post('email', ''),
                (string) Request::post('reason', '')
            );
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.exemption_add_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'admin.assignments.flash.action_failed');

            return $this->redirect(url($this->basePath() . '/' . $assignmentId));
        }

        if (($result['ok'] ?? false) !== true) {
            if (($result['reason'] ?? '') === 'validation') {
                $messages = $this->messages((array) ($result['errors'] ?? []));
                flash_set('error', 'admin.assignments.flash.exemption_invalid', ['message' => reset($messages) ?: '']);
            } elseif (($result['reason'] ?? '') === 'unavailable') {
                flash_set('error', 'admin.assignments.errors.unavailable');
            } else {
                flash_set('error', 'admin.assignments.flash.action_failed');
            }
        } else {
            flash_set('success', 'admin.assignments.flash.exemption_added');
        }

        return $this->redirect(url($this->basePath() . '/' . $assignmentId));
    }

    /** @param array<string, string> $params */
    public function removeExemption(array $params): Response
    {
        $actorId = Auth::id();
        $assignmentId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::removeExemption(
                $actorId,
                $assignmentId,
                $this->id($params, 'exemptionId')
            );
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.exemption_remove_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'admin.assignments.flash.action_failed');

            return $this->redirect(url($this->basePath() . '/' . $assignmentId));
        }

        if (($result['ok'] ?? false) !== true) {
            flash_set('error', ($result['reason'] ?? '') === 'unavailable'
                ? 'admin.assignments.errors.unavailable'
                : 'admin.assignments.flash.action_failed');
        } else {
            flash_set('success', 'admin.assignments.flash.exemption_removed');
        }

        return $this->redirect(url($this->basePath() . '/' . $assignmentId));
    }

    /** @param array<string, string> $params */
    public function deleteResource(array $params): Response
    {
        $actorId = Auth::id();
        $assignmentId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::deleteResource(
                $actorId,
                $assignmentId,
                $this->id($params, 'resourceId')
            );
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.resource_delete_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'admin.assignments.flash.action_failed');

            return $this->redirect(url($this->basePath() . '/' . $assignmentId));
        }

        if (($result['ok'] ?? false) !== true) {
            flash_set('error', 'admin.assignments.flash.action_failed');
        } else {
            flash_set('success', 'admin.assignments.flash.resource_deleted');
        }

        return $this->redirect(url($this->basePath() . '/' . $assignmentId));
    }

    /** @param array<string, string> $params */
    public function delete(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::delete($actorId, $this->id($params, 'id'));
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.delete_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        flash_set('success', 'admin.assignments.flash.deleted');
        return $this->redirect(url($this->basePath()));
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, mixed> $old
     */
    private function renderIndex(array $errors = [], array $old = []): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $filters = [
            'q'         => is_scalar($_GET['q'] ?? null) ? trim((string) $_GET['q']) : '',
            'course_id' => is_scalar($_GET['course_id'] ?? null) ? (int) $_GET['course_id'] : 0,
            'publish'   => is_scalar($_GET['publish'] ?? null) ? trim((string) $_GET['publish']) : '',
            'state'     => is_scalar($_GET['state'] ?? null) ? trim((string) $_GET['state']) : '',
        ];

        try {
            $courses = Assignments::courseOptions($actorId);
            $list = Assignments::adminList($actorId, $filters);
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.index_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($list['ok'] ?? false) !== true || ($courses['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        return $this->privateResponse($this->view('admin.assignments.index', [
            'seo'        => $this->seo(__('admin.assignments.title'), __('admin.assignments.lead')),
            'items'      => (array) ($list['items'] ?? []),
            'courses'    => (array) ($courses['items'] ?? []),
            'filters'    => $filters,
            'supported'  => (bool) ($list['supported'] ?? false),
            'errors'     => $errors,
            'old'        => $old,
            'flash'      => flash_get(),
            'canManage'  => $this->canManage(),
            'supportsPolicy' => Assignments::supportsPolicy(),
            'supportsOptional' => Assignments::supportsOptional(),
            'supportsWorkspace' => Assignments::supportsWorkspace(),
            'supportsPhase27' => Assignments::supportsPhase27(),
            'globalMaxFileMb' => max(1, (int) config('uploads.max_submission_mb', 20)),
            'area'       => $this->area(),
            'base'       => $this->basePath(),
            'bodyClass'  => 'page-' . $this->area() . ' page-admin-assignments',
        ]));
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, mixed> $old
     */
    private function renderDetail(int $assignmentId, array $errors = [], array $old = []): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::adminDetail($actorId, $assignmentId);
            $courses = Assignments::courseOptions($actorId);
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.detail_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(
                ($result['reason'] ?? '') === 'not_found' ? 404 : 403,
                ($result['reason'] ?? '') === 'not_found' ? 'errors.404' : 'errors.403'
            ));
        }

        return $this->privateResponse($this->view('admin.assignments.detail', [
            'seo'         => $this->seo(__('admin.assignments.detail_title'), __('admin.assignments.lead')),
            'assignment'  => (array) ($result['assignment'] ?? []),
            'attempts'    => (array) ($result['attempts'] ?? []),
            'resources'   => (array) ($result['resources'] ?? []),
            'exemptions'  => (array) ($result['exemptions'] ?? []),
            'courses'     => (array) ($courses['items'] ?? []),
            'errors'      => $errors,
            'old'         => $old,
            'flash'       => flash_get(),
            'canManage'   => $this->canManage(),
            'supportsPolicy' => Assignments::supportsPolicy(),
            'supportsOptional' => (bool) ($result['optionalSupported'] ?? Assignments::supportsOptional()),
            'supportsExemptions' => (bool) ($result['exemptionsSupported'] ?? Assignments::supportsExemptions()),
            'supportsWorkspace' => (bool) ($result['workspace'] ?? Assignments::supportsWorkspace()),
            'supportsPhase27' => Assignments::supportsPhase27(),
            'globalMaxFileMb' => max(1, (int) config('uploads.max_submission_mb', 20)),
            'area'        => $this->area(),
            'base'        => $this->basePath(),
            'bodyClass'   => 'page-' . $this->area() . ' page-admin-assignments',
        ]));
    }

    /** @return array<string, mixed> */
    private function postedInput(bool $creating): array
    {
        $input = [
            'course_id'       => Request::post('course_id', '0'),
            'title_ar'        => Request::post('title_ar', ''),
            'instructions_ar' => Request::post('instructions_ar', ''),
            'allowed_types'   => Request::post('allowed_types', []),
            'max_file_mb'     => Request::post('max_file_mb', ''),
            'allow_resubmission' => Request::post('allow_resubmission', '1'),
            'max_score'       => Request::post('max_score', '100'),
            'due_at'          => Request::post('due_at', ''),
            'is_published'    => Request::post('is_published', '0'),
            'is_optional'     => Request::post('is_optional', '0'),
            'enforce_future'  => '1',
        ];

        $optional = [
            'description_ar', 'lesson_id', 'deadline_preset', 'due_date', 'due_time',
            'max_attempts', 'late_policy', 'allow_text', 'allow_files', 'allow_links',
            'publish_at', 'publish_date', 'publish_time', 'allow_zip', 'allow_code_lab', 'tasks_json',
        ];

        foreach ($optional as $key) {
            if (array_key_exists($key, $_POST)) {
                $input[$key] = $_POST[$key];
            }
        }

        return $input;
    }

    /** @return array<string, mixed> */
    private function oldValues(): array
    {
        $old = [];

        foreach ([
            'course_id', 'title_ar', 'description_ar', 'instructions_ar', 'allowed_types',
            'max_file_mb', 'allow_resubmission', 'max_score', 'due_at', 'is_published',
            'lesson_id', 'deadline_preset', 'due_date', 'due_time', 'max_attempts',
            'late_policy', 'allow_text', 'allow_files', 'allow_links', 'is_optional',
            'publish_at', 'publish_date', 'publish_time', 'allow_zip', 'allow_code_lab', 'tasks_json',
        ] as $key) {
            if (array_key_exists($key, $_POST)) {
                $old[$key] = $_POST[$key];
            }
        }

        return $old;
    }

    /** @return array<int, array<string, mixed>> */
    private static function uploadedResources(): array
    {
        if (!isset($_FILES['resources']) || !is_array($_FILES['resources'])) {
            return [];
        }

        $files = $_FILES['resources'];
        $names = $files['name'] ?? null;

        if (!is_array($names)) {
            return (int) ($files['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
                ? []
                : [$files];
        }

        $items = [];

        foreach (array_keys($names) as $index) {
            $item = [
                'name'     => $files['name'][$index] ?? '',
                'type'     => $files['type'][$index] ?? '',
                'tmp_name' => $files['tmp_name'][$index] ?? '',
                'error'    => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                'size'     => $files['size'][$index] ?? 0,
            ];

            if ((int) $item['error'] !== UPLOAD_ERR_NO_FILE) {
                $items[] = $item;
            }
        }

        return array_slice($items, 0, 8);
    }

    protected function canManage(): bool
    {
        if (!Auth::check()) {
            return false;
        }

        if (Auth::can('courses.manage')) {
            return true;
        }

        return (string) (Auth::user()['role_name'] ?? '') === 'instructor';
    }

    /** @param array<string, string> $errors @return array<string, string> */
    private function messages(array $errors): array
    {
        $messages = [];

        foreach ($errors as $field => $code) {
            $messages[(string) $field] = (string) __('admin.assignments.errors.' . $code);
        }

        return $messages;
    }

    /** @param array<string, string> $params */
    private function id(array $params, string $key): int
    {
        $value = (string) ($params[$key] ?? '');

        return preg_match('/^\d{1,10}$/', $value) === 1 ? (int) $value : 0;
    }

    protected function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
