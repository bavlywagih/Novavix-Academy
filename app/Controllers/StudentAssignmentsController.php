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
 * Student assignment workspace, submission, private file download and course
 * resource downloads. Every action is authorized inside Assignments.
 */
final class StudentAssignmentsController extends Controller
{
    public function index(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = Assignments::studentList($actorId);
        } catch (Throwable $exception) {
            Logger::error('student.assignments.index_failed', ['message' => $exception->getMessage()]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        return $this->privateResponse($this->view('student.assignments', [
            'seo'        => $this->seo(__('student.assignments.title'), __('student.assignments.lead')),
            'items'      => (array) ($result['items'] ?? []),
            'supported'  => (bool) ($result['supported'] ?? false),
            'flash'      => flash_get(),
            'bodyClass'  => 'page-student page-student-assignments',
        ]));
    }

    /** @param array<string, string> $params */
    public function submit(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $assignmentId = $this->id($params, 'id');

        try {
            $result = Assignments::submit(
                $actorId,
                $assignmentId,
                self::uploadedFiles(),
                [
                    'text_answer' => Request::post('text_answer', ''),
                    'link_url'    => Request::post('link_url', ''),
                ]
            );
        } catch (Throwable $exception) {
            Logger::error('student.assignments.submit_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'student.assignments.flash.upload_failed');

            return $this->redirect(url('student/assignments'));
        }

        if (($result['ok'] ?? false) !== true) {
            if (($result['reason'] ?? '') === 'validation') {
                $errors = (array) ($result['errors'] ?? []);
                $code = (string) (reset($errors) ?: 'upload_failed');
                $key = in_array($code, [
                    'required', 'too_many', 'closed', 'closed_late', 'too_many_attempts',
                    'resubmission_closed', 'too_large', 'invalid_type',
                    'upload_failed', 'store_failed', 'not_allowed', 'invalid_link',
                    'too_long', 'types_required', 'unavailable', 'zip_not_allowed',
                    'invalid_zip', 'zip_too_many_files', 'zip_unsafe_path',
                    'zip_dangerous_file', 'zip_too_large', 'zip_unavailable',
                ], true) ? $code : 'upload_failed';
                flash_set('error', 'student.assignments.flash.' . $key);
            } else {
                flash_set('error', 'student.assignments.flash.not_found');
            }

            return $this->redirect(url('student/assignments') . '#assignment-' . $assignmentId);
        }

        flash_set('success', 'student.assignments.flash.submitted');
        return $this->redirect(url('student/assignments') . '#assignment-' . $assignmentId);
    }

    /** @param array<string, string> $params */
    public function deleteSubmission(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $submissionId = $this->id($params, 'submissionId');

        try {
            $result = Assignments::deleteSubmission($actorId, $submissionId);
        } catch (Throwable $exception) {
            Logger::error('student.assignments.delete_submission_failed', ['message' => $exception->getMessage()]);
            flash_set('error', 'student.assignments.flash.delete_failed');

            return $this->redirect(url('student/assignments'));
        }

        if (($result['ok'] ?? false) !== true) {
            $code = (string) (((array) ($result['errors'] ?? []))['submission'] ?? '');
            $key = in_array($code, ['graded_locked', 'locked', 'not_latest'], true)
                ? $code
                : 'delete_failed';
            flash_set('error', 'student.assignments.flash.' . $key);
        } else {
            flash_set('success', 'student.assignments.flash.deleted');
        }

        return $this->redirect(url('student/assignments'));
    }

    /** @param array<string, string> $params */
    public function file(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $asset = Assignments::fileForServing($actorId, $this->id($params, 'fileId'));

        if ($asset === null) {
            return Response::html('', 404)
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        }

        return $this->serve($asset);
    }

    /** @param array<string, string> $params */
    public function resource(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $asset = Assignments::resourceForServing(
            $actorId,
            $this->id($params, 'assignmentId'),
            $this->id($params, 'resourceId')
        );

        if ($asset === null) {
            return Response::html('', 404)
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        }

        return $this->serve($asset);
    }

    /** @param array{path: string, mime: string, name: string} $asset */
    private function serve(array $asset): Response
    {
        $name = SubmissionMedia::downloadName($asset['name']);
        $inline = in_array($asset['mime'], ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true);

        return Response::file($asset['path'], $asset['mime'])
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader(
                'Content-Disposition',
                ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"'
            );
    }

    /** @return array<int, array<string, mixed>> */
    private static function uploadedFiles(): array
    {
        if (!isset($_FILES['files']) || !is_array($_FILES['files'])) {
            return [];
        }

        $files = $_FILES['files'];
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

        return array_slice($items, 0, Assignments::MAX_FILES);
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
