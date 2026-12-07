<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminCourseCategories;
use App\Services\Auth;
use Throwable;

/**
 * Administrative course-category vocabulary.
 *
 * The controller forwards only whitelisted form keys and never decides
 * authorization; AdminCourseCategories owns both the permission checks and
 * the audit trail.
 */
final class AdminCourseCategoriesController extends Controller
{
    /** @var array<int, string> */
    private const FORM_FIELDS = [
        'title_ar',
        'title_en',
        'slug',
        'description_ar',
        'description_en',
        'icon',
        'sort_order',
        'is_active',
    ];

    public function index(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = AdminCourseCategories::list($actorId);
        } catch (Throwable $exception) {
            Logger::error('admin.categories.index_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        return $this->privateResponse($this->view('admin.course-categories.index', [
            'seo'              => $this->seo(__('admin.categories.title'), __('admin.categories.lead')),
            'items'            => (array) ($result['items'] ?? []),
            'iconOptions'      => AdminCourseCategories::ICONS,
            'canViewCourses'   => true,
            'canManageCourses' => Auth::check() && Auth::can('courses.manage'),
            'bodyClass'        => 'page-admin page-admin-categories',
        ]));
    }

    public function data(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.categories.errors.unauthenticated'), 401);
        }

        try {
            $result = AdminCourseCategories::list($actorId);

            if (($result['ok'] ?? false) !== true) {
                return $this->jsonError('forbidden', __('admin.categories.errors.forbidden'), 403);
            }

            return $this->json([
                'ok'   => true,
                'data' => ['items' => (array) ($result['items'] ?? [])],
            ]);
        } catch (Throwable $exception) {
            Logger::error('admin.categories.data_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.categories.errors.server'), 500);
        }
    }

    public function createAction(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.categories.errors.unauthenticated'), 401);
        }

        try {
            $result = AdminCourseCategories::create($actorId, $this->formInput());
        } catch (Throwable $exception) {
            Logger::error('admin.categories.create_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.categories.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'      => true,
            'data'    => ['changed' => true, 'action' => 'course_category.create', 'id' => (int) ($result['id'] ?? 0)],
            'message' => (string) __('admin.categories.actions.created'),
        ], 201);
    }

    /** @param array<string, string> $params */
    public function updateAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.categories.errors.unauthenticated'), 401);
        }

        $categoryId = $this->targetId($params);
        if ($categoryId === 0) {
            return $this->jsonError('not_found', __('admin.categories.errors.not_found'), 404);
        }

        try {
            $result = AdminCourseCategories::update($actorId, $categoryId, $this->formInput());
        } catch (Throwable $exception) {
            Logger::error('admin.categories.update_failed', [
                'actor_id'    => $actorId,
                'category_id' => $categoryId,
                'message'     => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.categories.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'      => true,
            'data'    => ['changed' => (bool) ($result['changed'] ?? false), 'action' => 'course_category.update', 'id' => $categoryId],
            'message' => (bool) ($result['changed'] ?? false)
                ? (string) __('admin.categories.actions.updated')
                : (string) __('admin.categories.actions.no_change'),
        ]);
    }

    /** @param array<string, string> $params */
    public function deleteAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.categories.errors.unauthenticated'), 401);
        }

        $categoryId = $this->targetId($params);
        if ($categoryId === 0) {
            return $this->jsonError('not_found', __('admin.categories.errors.not_found'), 404);
        }

        try {
            $result = AdminCourseCategories::delete($actorId, $categoryId);
        } catch (Throwable $exception) {
            Logger::error('admin.categories.delete_failed', [
                'actor_id'    => $actorId,
                'category_id' => $categoryId,
                'message'     => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.categories.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'      => true,
            'data'    => ['changed' => true, 'action' => 'course_category.delete', 'id' => $categoryId],
            'message' => (string) __('admin.categories.actions.deleted'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formInput(): array
    {
        $input = [];

        foreach (self::FORM_FIELDS as $field) {
            $input[$field] = Request::post($field, '');
        }

        return $input;
    }

    /**
     * @param array<string, string> $params
     */
    private function targetId(array $params): int
    {
        $raw = (string) ($params['id'] ?? '');

        if ($raw === '' || preg_match('/^[1-9][0-9]{0,9}$/', $raw) !== 1) {
            return 0;
        }

        return (int) $raw;
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * @param array<string, mixed> $result
     */
    private function writeFailure(array $result): Response
    {
        $reason = (string) ($result['reason'] ?? '');

        if ($reason === 'not_found') {
            return $this->jsonError('not_found', __('admin.categories.errors.not_found'), 404);
        }

        if ($reason === 'stale_session') {
            return $this->jsonError('stale_session', __('admin.categories.errors.stale_session'), 409);
        }

        if ($reason === 'validation') {
            return $this->jsonError(
                'validation',
                __('admin.categories.errors.validation'),
                422,
                $this->validationFields((array) ($result['errors'] ?? []))
            );
        }

        if ($reason === 'forbidden') {
            return $this->jsonError('forbidden', __('admin.categories.errors.forbidden'), 403);
        }

        return $this->jsonError('server_error', __('admin.categories.errors.server'), 500);
    }

    /**
     * @param array<string, mixed> $errors
     * @return array<string, string>
     */
    private function validationFields(array $errors): array
    {
        $codes = [
            'required'       => 'admin.categories.errors.required',
            'too_long'       => 'admin.categories.errors.too_long',
            'slug_format'    => 'admin.categories.errors.slug_format',
            'slug_taken'     => 'admin.categories.errors.slug_taken',
            'invalid_option' => 'admin.categories.errors.invalid_option',
            'invalid_order'  => 'admin.categories.errors.invalid_order',
        ];

        $fields = [];

        foreach ($errors as $field => $code) {
            $key = $codes[(string) $code] ?? 'admin.categories.errors.validation';
            $fields[(string) $field] = (string) __($key);
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $status = 200): Response
    {
        return Response::json($payload, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * @param array<string, string> $fields
     */
    private function jsonError(
        string $code,
        string $message,
        int $status,
        array $fields = []
    ): Response {
        $error = [
            'code'    => $code,
            'message' => $message,
        ];

        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return $this->json([
            'ok'    => false,
            'error' => $error,
        ], $status);
    }
}
