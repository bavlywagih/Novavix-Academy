<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\Quizzes;
use Throwable;

/**
 * Shared quiz authoring and results controller for both the admin area and
 * the instructor area. Subclasses only pick the URL prefix, view shell and
 * active navigation item; every authorization decision is repeated inside
 * Quizzes using the session actor and course ownership.
 */
abstract class QuizManagementController extends Controller
{
    abstract protected function area(): string;

    abstract protected function basePath(): string;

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

        $input = $this->quizInput();

        try {
            $result = Quizzes::create($actorId, $input);
        } catch (Throwable $exception) {
            Logger::error('quizzes.create_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            if (($result['reason'] ?? '') === 'validation') {
                return $this->renderIndex($this->messages((array) ($result['errors'] ?? [])), $input);
            }

            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        flash_set('success', 'quizzes.flash.created');
        return $this->redirect(url($this->basePath() . '/' . (int) $result['id']));
    }

    /** @param array<string, string> $params */
    public function show(array $params): Response
    {
        return $this->renderManage($this->id($params, 'id'));
    }

    /** @param array<string, string> $params */
    public function update(array $params): Response
    {
        $actorId = Auth::id();
        $quizId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $input = $this->quizInput();

        try {
            $result = Quizzes::update($actorId, $quizId, $input);
        } catch (Throwable $exception) {
            Logger::error('quizzes.update_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'validation') {
                return $this->renderManage($quizId, $this->messages((array) ($result['errors'] ?? [])), $input);
            }

            return $this->privateResponse($this->abort($reason === 'not_found' ? 404 : 403, $reason === 'not_found' ? 'errors.404' : 'errors.403'));
        }

        flash_set('success', 'quizzes.flash.updated');
        return $this->redirect(url($this->basePath() . '/' . $quizId));
    }

    /** @param array<string, string> $params */
    public function status(array $params): Response
    {
        $actorId = Auth::id();
        $quizId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $published = (string) Request::post('published', '0') === '1';

        try {
            $result = Quizzes::setPublished($actorId, $quizId, $published);
        } catch (Throwable $exception) {
            Logger::error('quizzes.status_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'validation') {
                $errors = (array) ($result['errors'] ?? []);
                $code = (string) (reset($errors) ?: 'invalid');
                flash_set('error', 'quizzes.errors.' . $code);
                return $this->redirect(url($this->basePath() . '/' . $quizId));
            }

            return $this->privateResponse($this->abort($reason === 'not_found' ? 404 : 403, $reason === 'not_found' ? 'errors.404' : 'errors.403'));
        }

        flash_set('success', $published ? 'quizzes.flash.published' : 'quizzes.flash.unpublished');
        return $this->redirect(url($this->basePath() . '/' . $quizId));
    }

    /** @param array<string, string> $params */
    public function delete(array $params): Response
    {
        $actorId = Auth::id();
        $quizId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Quizzes::delete($actorId, $quizId);
        } catch (Throwable $exception) {
            Logger::error('quizzes.delete_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');
            return $this->privateResponse($this->abort($reason === 'not_found' ? 404 : 403, $reason === 'not_found' ? 'errors.404' : 'errors.403'));
        }

        flash_set('success', 'quizzes.flash.deleted');
        return $this->redirect(url($this->basePath()));
    }

    /** @param array<string, string> $params */
    public function addQuestion(array $params): Response
    {
        $actorId = Auth::id();
        $quizId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $input = $this->questionInput();

        try {
            $result = Quizzes::addQuestion($actorId, $quizId, $input);
        } catch (Throwable $exception) {
            Logger::error('quizzes.add_question_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'validation') {
                return $this->renderManage(
                    $quizId,
                    $this->messages((array) ($result['errors'] ?? [])),
                    [],
                    $input
                );
            }

            return $this->privateResponse($this->abort($reason === 'not_found' ? 404 : 403, $reason === 'not_found' ? 'errors.404' : 'errors.403'));
        }

        flash_set('success', 'quizzes.flash.question_added');
        return $this->redirect(url($this->basePath() . '/' . $quizId));
    }

    /** @param array<string, string> $params */
    public function updateQuestion(array $params): Response
    {
        $actorId = Auth::id();
        $quizId = $this->id($params, 'id');
        $questionId = $this->id($params, 'questionId');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $input = $this->questionInput();

        try {
            $result = Quizzes::updateQuestion($actorId, $quizId, $questionId, $input);
        } catch (Throwable $exception) {
            Logger::error('quizzes.update_question_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'validation') {
                return $this->renderManage(
                    $quizId,
                    $this->messages((array) ($result['errors'] ?? [])),
                    [],
                    $input,
                    $questionId
                );
            }

            return $this->privateResponse($this->abort($reason === 'not_found' ? 404 : 403, $reason === 'not_found' ? 'errors.404' : 'errors.403'));
        }

        flash_set('success', 'quizzes.flash.question_updated');
        return $this->redirect(url($this->basePath() . '/' . $quizId));
    }

    /** @param array<string, string> $params */
    public function deleteQuestion(array $params): Response
    {
        $actorId = Auth::id();
        $quizId = $this->id($params, 'id');
        $questionId = $this->id($params, 'questionId');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Quizzes::deleteQuestion($actorId, $quizId, $questionId);
        } catch (Throwable $exception) {
            Logger::error('quizzes.delete_question_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');
            return $this->privateResponse($this->abort($reason === 'not_found' ? 404 : 403, $reason === 'not_found' ? 'errors.404' : 'errors.403'));
        }

        flash_set('success', 'quizzes.flash.question_deleted');
        return $this->redirect(url($this->basePath() . '/' . $quizId));
    }

    /** @param array<string, string> $params */
    public function results(array $params): Response
    {
        $actorId = Auth::id();
        $quizId = $this->id($params, 'id');

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Quizzes::results($actorId, $quizId);
        } catch (Throwable $exception) {
            Logger::error('quizzes.results_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');
            return $this->privateResponse($this->abort($reason === 'not_found' ? 404 : 403, $reason === 'not_found' ? 'errors.404' : 'errors.403'));
        }

        return $this->privateResponse($this->view('admin.quizzes.results', [
            'seo'      => $this->seo(__('quizzes.admin.results_title'), __('quizzes.admin.lead')),
            'quiz'     => (array) ($result['quiz'] ?? []),
            'attempts' => (array) ($result['attempts'] ?? []),
            'summary'  => (array) ($result['summary'] ?? []),
            'area'     => $this->area(),
            'base'     => $this->basePath(),
            'flash'    => flash_get(),
            'bodyClass' => 'page-' . $this->area() . ' page-quizzes page-' . $this->area() . '-quizzes',
        ]));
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
            $list = Quizzes::manageList($actorId);
        } catch (Throwable $exception) {
            Logger::error('quizzes.index_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($list['ok'] ?? false) !== true) {
            $reason = (string) ($list['reason'] ?? 'forbidden');
            return $this->privateResponse($this->abort($reason === 'unavailable' ? 503 : 403, $reason === 'unavailable' ? 'errors.500' : 'errors.403'));
        }

        return $this->privateResponse($this->view('admin.quizzes.index', [
            'seo'       => $this->seo(__('quizzes.admin.title'), __('quizzes.admin.lead')),
            'items'     => (array) ($list['items'] ?? []),
            'courses'   => (array) ($list['courses'] ?? []),
            'supported' => (bool) ($list['supported'] ?? false),
            'errors'    => $errors,
            'old'       => $old,
            'flash'     => flash_get(),
            'canManage' => $this->canManage(),
            'area'      => $this->area(),
            'base'      => $this->basePath(),
            'bodyClass' => 'page-' . $this->area() . ' page-quizzes page-' . $this->area() . '-quizzes',
        ]));
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, mixed> $old
     * @param array<string, mixed>|null $questionOld
     */
    private function renderManage(
        int $quizId,
        array $errors = [],
        array $old = [],
        ?array $questionOld = null,
        int $editingQuestionId = 0
    ): Response {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Quizzes::manageQuiz($actorId, $quizId);
        } catch (Throwable $exception) {
            Logger::error('quizzes.manage_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'forbidden');
            $status = $reason === 'unavailable' ? 503 : ($reason === 'not_found' ? 404 : 403);
            return $this->privateResponse($this->abort($status, $status === 404 ? 'errors.404' : ($status === 503 ? 'errors.500' : 'errors.403')));
        }

        $quiz = (array) ($result['quiz'] ?? []);

        return $this->privateResponse($this->view('admin.quizzes.manage', [
            'seo'                => $this->seo(__('quizzes.admin.manage_title'), __('quizzes.admin.lead')),
            'quiz'               => $quiz,
            'errors'             => $errors,
            'old'                => $old !== [] ? $old : $quiz,
            'questionOld'        => $questionOld,
            'editingQuestionId'  => $editingQuestionId,
            'canManage'          => (bool) ($result['can_manage'] ?? false),
            'area'               => $this->area(),
            'base'               => $this->basePath(),
            'flash'              => flash_get(),
            'bodyClass'          => 'page-' . $this->area() . ' page-quizzes page-' . $this->area() . '-quizzes',
        ]));
    }

    /** @return array<string, mixed> */
    private function quizInput(): array
    {
        return [
            'course_id'        => $this->postString('course_id', '0'),
            'title_ar'         => $this->postString('title_ar', ''),
            'description'      => $this->postString('description', ''),
            'duration_minutes' => $this->postString('duration_minutes', ''),
            'max_attempts'     => $this->postString('max_attempts', '3'),
            'pass_percent'     => $this->postString('pass_percent', '50'),
            'show_answers'     => Request::post('show_answers', '0') ? '1' : '0',
            'is_published'     => Request::post('is_published', '0') ? '1' : '0',
        ];
    }

    /** @return array<string, mixed> */
    private function questionInput(): array
    {
        return [
            'prompt'     => $this->postString('prompt', ''),
            'type'       => $this->postString('type', 'single'),
            'points'     => $this->postString('points', '1'),
            'correct_tf' => $this->postString('correct_tf', '1'),
            'options'    => Request::post('options', []),
            'correct'    => Request::post('correct', []),
        ];
    }

    private function postString(string $key, string $default): string
    {
        $value = Request::post($key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * @param array<string, string> $errors
     * @return array<string, string>
     */
    private function messages(array $errors): array
    {
        $messages = [];

        foreach ($errors as $field => $code) {
            $messages[(string) $field] = (string) __('quizzes.errors.' . $code);
        }

        return $messages;
    }

    private function canManage(): bool
    {
        if (!Auth::check()) {
            return false;
        }

        if (Auth::can('courses.manage')) {
            return true;
        }

        return (string) (Auth::user()['role_name'] ?? '') === 'instructor';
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
