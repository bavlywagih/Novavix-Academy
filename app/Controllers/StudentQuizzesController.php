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
 * Student quiz list, attempts, submission and result review. Everything is
 * resolved from the signed-in user; attempt IDs belonging to another student
 * answer 404 and none of the student-facing views receive correct flags
 * before submission.
 */
final class StudentQuizzesController extends Controller
{
    public function index(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Quizzes::studentList($actorId);
        } catch (Throwable $exception) {
            Logger::error('student.quizzes.index_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        return $this->privateResponse($this->view('student.quizzes', [
            'seo'       => $this->seo(__('quizzes.student.title'), __('quizzes.student.lead')),
            'items'     => (array) ($result['items'] ?? []),
            'supported' => (bool) ($result['supported'] ?? false),
            'flash'     => flash_get(),
            'bodyClass' => 'page-student page-student-quizzes page-quizzes',
        ]));
    }

    /** @param array<string, string> $params */
    public function show(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $quizId = $this->id($params, 'id');

        try {
            $result = Quizzes::studentQuiz($actorId, $quizId);
        } catch (Throwable $exception) {
            Logger::error('student.quizzes.show_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');
            $status = $reason === 'unavailable' ? 503 : ($reason === 'not_found' ? 404 : 403);
            return $this->privateResponse($this->abort($status, $status === 404 ? 'errors.404' : ($status === 503 ? 'errors.500' : 'errors.403')));
        }

        return $this->privateResponse($this->view('student.quiz', [
            'seo'       => $this->seo(__('quizzes.student.title'), __('quizzes.student.lead')),
            'quiz'      => (array) ($result['quiz'] ?? []),
            'flash'     => flash_get(),
            'bodyClass' => 'page-student page-student-quizzes page-quizzes',
        ]));
    }

    /** @param array<string, string> $params */
    public function start(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $quizId = $this->id($params, 'id');

        try {
            $result = Quizzes::startAttempt($actorId, $quizId);
        } catch (Throwable $exception) {
            Logger::error('student.quizzes.start_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'quizzes.student.flash.server_error');
            return $this->redirect(url('student/quizzes/' . $quizId));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'server');
            $key = in_array($reason, ['attempt_limit', 'no_questions', 'not_found', 'forbidden', 'unavailable'], true)
                ? $reason
                : 'server_error';
            flash_set('error', 'quizzes.student.flash.' . $key);
            return $this->redirect(url('student/quizzes/' . $quizId));
        }

        return $this->redirect(url('student/quizzes/' . $quizId . '/attempts/' . (int) $result['attempt_id']));
    }

    /** @param array<string, string> $params */
    public function attempt(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $quizId = $this->id($params, 'id');
        $attemptId = $this->id($params, 'attemptId');

        try {
            $result = Quizzes::attempt($actorId, $quizId, $attemptId);
        } catch (Throwable $exception) {
            Logger::error('student.quizzes.attempt_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');
            $status = $reason === 'unavailable' ? 503 : ($reason === 'not_found' ? 404 : 403);
            return $this->privateResponse($this->abort($status, $status === 404 ? 'errors.404' : ($status === 503 ? 'errors.500' : 'errors.403')));
        }

        if (($result['submitted'] ?? false) === true) {
            return $this->redirect(url('student/quizzes/' . $quizId . '/attempts/' . $attemptId . '/result'));
        }

        if (($result['expired'] ?? false) === true) {
            flash_set('error', 'quizzes.student.flash.time_expired');
            return $this->redirect(url('student/quizzes/' . $quizId . '/attempts/' . $attemptId . '/result'));
        }

        return $this->privateResponse($this->view('student.quiz_attempt', [
            'seo'         => $this->seo(__('quizzes.student.attempt_title'), __('quizzes.student.lead')),
            'quiz'        => (array) ($result['quiz'] ?? []),
            'attempt'     => (array) ($result['attempt'] ?? []),
            'questions'   => (array) ($result['questions'] ?? []),
            'deadlineTs'  => $result['deadline_ts'] ?? null,
            'flash'       => flash_get(),
            'bodyClass'   => 'page-student page-student-quizzes page-quiz-attempt page-quizzes',
        ]));
    }

    /** @param array<string, string> $params */
    public function submit(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $quizId = $this->id($params, 'id');
        $attemptId = $this->id($params, 'attemptId');
        $answers = Request::post('q', []);

        try {
            $result = Quizzes::submitAttempt($actorId, $quizId, $attemptId, is_array($answers) ? $answers : []);
        } catch (Throwable $exception) {
            Logger::error('student.quizzes.submit_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'quizzes.student.flash.server_error');

            return $this->redirect(url('student/quizzes/' . $quizId . '/attempts/' . $attemptId));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'server');

            if ($reason === 'already_submitted') {
                return $this->redirect(url('student/quizzes/' . $quizId . '/attempts/' . $attemptId . '/result'));
            }

            $key = in_array($reason, ['not_found', 'forbidden', 'unavailable'], true) ? $reason : 'server_error';
            flash_set('error', 'quizzes.student.flash.' . $key);
            return $this->redirect(url('student/quizzes/' . $quizId));
        }

        if (($result['expired'] ?? false) === true) {
            flash_set('error', 'quizzes.student.flash.time_expired');
        } else {
            flash_set('success', 'quizzes.student.flash.submitted');
        }

        return $this->redirect(url('student/quizzes/' . $quizId . '/attempts/' . $attemptId . '/result'));
    }

    /** @param array<string, string> $params */
    public function result(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $quizId = $this->id($params, 'id');
        $attemptId = $this->id($params, 'attemptId');

        try {
            $result = Quizzes::result($actorId, $quizId, $attemptId);
        } catch (Throwable $exception) {
            Logger::error('student.quizzes.result_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');
            $status = $reason === 'unavailable' ? 503 : ($reason === 'not_found' ? 404 : 403);
            return $this->privateResponse($this->abort($status, $status === 404 ? 'errors.404' : ($status === 503 ? 'errors.500' : 'errors.403')));
        }

        if (($result['in_progress'] ?? false) === true) {
            return $this->redirect(url('student/quizzes/' . $quizId . '/attempts/' . $attemptId));
        }

        return $this->privateResponse($this->view('student.quiz_result', [
            'seo'     => $this->seo(__('quizzes.student.result_title'), __('quizzes.student.lead')),
            'quiz'    => (array) ($result['quiz'] ?? []),
            'attempt' => (array) ($result['attempt'] ?? []),
            'review'  => (array) ($result['review'] ?? []),
            'flash'   => flash_get(),
            'bodyClass' => 'page-student page-student-quizzes page-quiz-result page-quizzes',
        ]));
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
