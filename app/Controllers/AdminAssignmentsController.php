<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Assignments;
use App\Services\Auth;
use Throwable;

/**
 * Admin assignment management and grading. Reads need admin.access +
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

        try {
            $result = Assignments::create($actorId, [
                'course_id'       => Request::post('course_id', '0'),
                'title_ar'        => Request::post('title_ar', ''),
                'instructions_ar' => Request::post('instructions_ar', ''),
                'allowed_types'   => Request::post('allowed_types', []),
                'max_file_mb'     => Request::post('max_file_mb', ''),
                'allow_resubmission' => Request::post('allow_resubmission', '1'),
                'max_score'       => Request::post('max_score', '100'),
                'due_at'          => Request::post('due_at', ''),
                'is_published'    => Request::post('is_published', '0'),
            ]);
        } catch (Throwable $exception) {
            Logger::error('admin.assignments.create_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            if (($result['reason'] ?? '') === 'validation') {
                return $this->renderIndex(
                    $this->messages((array) ($result['errors'] ?? [])),
                    [
                        'course_id'       => Request::post('course_id', ''),
                        'title_ar'        => Request::post('title_ar', ''),
                        'instructions_ar' => Request::post('instructions_ar', ''),
                        'allowed_types'   => Request::post('allowed_types', []),
                        'max_file_mb'     => Request::post('max_file_mb', ''),
                        'allow_resubmission' => Request::post('allow_resubmission', '1'),
                        'max_score'       => Request::post('max_score', ''),
                        'due_at'          => Request::post('due_at', ''),
                        'is_published'    => Request::post('is_published', '0'),
                    ]
                );
            }

            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        flash_set('success', 'admin.assignments.flash.created');
        return $this->redirect(url($this->basePath()));
    }

    /** @param array<string, string> $params */
    public function detail(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::adminDetail($actorId, $this->id($params, 'id'));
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
            'flash'       => flash_get(),
            'canManage'   => $this->canManage(),
            'supportsPolicy' => Assignments::supportsPolicy(),
            'area'        => $this->area(),
            'base'        => $this->basePath(),
            'bodyClass'   => 'page-' . $this->area() . ' page-admin-assignments',
        ]));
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

        try {
            $list = Assignments::adminList($actorId);
            $courses = Assignments::courseOptions($actorId);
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
            'supported'  => (bool) ($list['supported'] ?? false),
            'errors'     => $errors,
            'old'        => $old,
            'flash'      => flash_get(),
            'canManage'  => $this->canManage(),
            'supportsPolicy' => Assignments::supportsPolicy(),
            'globalMaxFileMb' => max(1, (int) config('uploads.max_submission_mb', 20)),
            'area'       => $this->area(),
            'base'       => $this->basePath(),
            'bodyClass'  => 'page-' . $this->area() . ' page-admin-assignments',
        ]));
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

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
