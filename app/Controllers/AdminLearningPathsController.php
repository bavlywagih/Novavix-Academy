<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminCourseCategories;
use App\Services\AdminLearningPaths;
use App\Services\Auth;
use App\Services\CourseMedia;
use Throwable;

/**
 * Administrative learning paths.
 *
 * The controller forwards only whitelisted form keys. Validation,
 * authorization, course-link integrity and auditing live in
 * AdminLearningPaths, inside its own transaction.
 */
final class AdminLearningPathsController extends Controller
{
    /** @var array<int, string> */
    private const FORM_FIELDS = [
        'title_ar',
        'title_en',
        'slug',
        'summary_ar',
        'summary_en',
        'description_ar',
        'description_en',
        'level',
        'estimated_duration',
        'category_id',
        'sort_order',
        'status',
    ];

    public function index(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = AdminLearningPaths::paginate($actorId, $this->rawFilters());
        } catch (Throwable $exception) {
            Logger::error('admin.paths.index_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        $pagination = $this->pagination($result);
        $categories = AdminCourseCategories::options($actorId);

        return $this->privateResponse($this->view('admin.learning-paths.index', [
            'seo'              => $this->seo(__('admin.paths.title'), __('admin.paths.lead')),
            'items'            => (array) ($result['items'] ?? []),
            'pagination'       => $pagination,
            'query'            => $this->queryState($this->rawFilters(), $pagination['page']),
            'summary'          => $this->summary($pagination),
            'statuses'         => $this->statusOptions(),
            'levels'           => $this->levelOptions(),
            'categories'       => (array) ($categories['items'] ?? []),
            'canManagePaths'   => Auth::check() && Auth::can('courses.manage'),
            'bodyClass'        => 'page-admin page-admin-paths',
        ]));
    }

    public function data(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.paths.errors.unauthenticated'), 401);
        }

        try {
            $result = AdminLearningPaths::paginate($actorId, $this->rawFilters());

            if (($result['ok'] ?? false) !== true) {
                return $this->jsonError('forbidden', __('admin.paths.errors.forbidden'), 403);
            }

            $pagination = $this->pagination($result);

            return $this->json([
                'ok'   => true,
                'data' => [
                    'items'      => (array) ($result['items'] ?? []),
                    'pagination' => $pagination,
                    'query'      => $this->queryState($this->rawFilters(), $pagination['page']),
                    'summary'    => $this->summary($pagination),
                ],
            ]);
        } catch (Throwable $exception) {
            Logger::error('admin.paths.data_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
        }
    }

    /** @param array<string, string> $params */
    public function detail(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.paths.errors.unauthenticated'), 401);
        }

        $pathId = $this->targetId($params);
        if ($pathId === 0) {
            return $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404);
        }

        try {
            $result = AdminLearningPaths::find($actorId, $pathId);
        } catch (Throwable $exception) {
            Logger::error('admin.paths.detail_failed', [
                'actor_id' => $actorId,
                'path_id'  => $pathId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return ($result['reason'] ?? '') === 'not_found'
                ? $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404)
                : $this->jsonError('forbidden', __('admin.paths.errors.forbidden'), 403);
        }

        return $this->json(['ok' => true, 'data' => ['path' => (array) ($result['path'] ?? [])]]);
    }

    public function createAction(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.paths.errors.unauthenticated'), 401);
        }

        $input  = $this->formInput();
        $stored = null;
        $cover  = $this->coverUpload();

        if ($cover !== null) {
            $stored = CourseMedia::storePathCover($cover);

            if (($stored['ok'] ?? false) !== true) {
                return $this->jsonError(
                    'validation',
                    __('admin.paths.errors.validation'),
                    422,
                    ['image' => $this->mediaError((string) ($stored['error'] ?? ''))]
                );
            }

            $input['image_path'] = (string) ($stored['file']['path'] ?? '');
        }

        try {
            $result = AdminLearningPaths::create($actorId, $input);
        } catch (Throwable $exception) {
            if ($stored !== null) {
                CourseMedia::deleteStored((string) ($stored['file']['path'] ?? ''));
            }

            Logger::error('admin.paths.create_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            if ($stored !== null) {
                CourseMedia::deleteStored((string) ($stored['file']['path'] ?? ''));
            }

            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'changed' => true,
                'action'  => 'learning_path.create',
                'id'      => (int) ($result['id'] ?? 0),
            ],
            'message' => (string) __('admin.paths.actions.created'),
        ], 201);
    }

    /** @param array<string, string> $params */
    public function updateAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.paths.errors.unauthenticated'), 401);
        }

        $pathId = $this->targetId($params);
        if ($pathId === 0) {
            return $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404);
        }

        $input    = $this->formInput();
        $stored   = null;
        $oldImage = null;
        $cover    = $this->coverUpload();

        if ($cover !== null) {
            $current = AdminLearningPaths::find($actorId, $pathId);

            if (($current['ok'] ?? false) === true) {
                $oldImage = (string) (($current['path']['image_path'] ?? '') ?: '');
            }

            $stored = CourseMedia::storePathCover($cover);

            if (($stored['ok'] ?? false) !== true) {
                return $this->jsonError(
                    'validation',
                    __('admin.paths.errors.validation'),
                    422,
                    ['image' => $this->mediaError((string) ($stored['error'] ?? ''))]
                );
            }

            $input['image_path'] = (string) ($stored['file']['path'] ?? '');
        }

        try {
            $result = AdminLearningPaths::update($actorId, $pathId, $input);
        } catch (Throwable $exception) {
            if ($stored !== null) {
                CourseMedia::deleteStored((string) ($stored['file']['path'] ?? ''));
            }

            Logger::error('admin.paths.update_failed', [
                'actor_id' => $actorId,
                'path_id'  => $pathId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            if ($stored !== null) {
                CourseMedia::deleteStored((string) ($stored['file']['path'] ?? ''));
            }

            return $this->writeFailure($result);
        }

        if ($stored !== null && $oldImage !== null && $oldImage !== ''
            && $oldImage !== (string) ($stored['file']['path'] ?? '')
        ) {
            CourseMedia::deleteStored($oldImage);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'changed' => (bool) ($result['changed'] ?? false),
                'action'  => 'learning_path.update',
                'id'      => $pathId,
            ],
            'message' => (bool) ($result['changed'] ?? false)
                ? (string) __('admin.paths.actions.updated')
                : (string) __('admin.paths.actions.no_change'),
        ]);
    }

    /** @param array<string, string> $params */
    public function statusAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.paths.errors.unauthenticated'), 401);
        }

        $pathId = $this->targetId($params);
        if ($pathId === 0) {
            return $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404);
        }

        $status = Request::post('status', '');

        try {
            $result = AdminLearningPaths::setStatus($actorId, $pathId, is_string($status) ? $status : '');
        } catch (Throwable $exception) {
            Logger::error('admin.paths.status_failed', [
                'actor_id' => $actorId,
                'path_id'  => $pathId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'changed' => (bool) ($result['changed'] ?? false),
                'action'  => 'learning_path.status.update',
                'id'      => $pathId,
            ],
            'message' => (bool) ($result['changed'] ?? false)
                ? (string) __('admin.paths.actions.status_updated')
                : (string) __('admin.paths.actions.no_change'),
        ]);
    }

    /** @param array<string, string> $params */
    public function courses(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $pathId = $this->targetId($params);
        if ($pathId === 0) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        try {
            $result = AdminLearningPaths::manage($actorId, $pathId);
        } catch (Throwable $exception) {
            Logger::error('admin.paths.courses_failed', [
                'actor_id' => $actorId,
                'path_id'  => $pathId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            return $this->privateResponse($this->abort($reason === 'not_found' ? 404 : 403, 'errors.404'));
        }

        return $this->privateResponse($this->view('admin.learning-paths.courses', [
            'seo'            => $this->seo(__('admin.paths.courses.title'), __('admin.paths.courses.lead')),
            'path'           => (array) ($result['path'] ?? []),
            'linked'         => (array) ($result['linked'] ?? []),
            'available'      => (array) ($result['available'] ?? []),
            'canManagePaths' => Auth::check() && Auth::can('courses.manage'),
            'bodyClass'      => 'page-admin page-admin-path-courses',
        ]));
    }

    /** @param array<string, string> $params */
    public function coursesData(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.paths.errors.unauthenticated'), 401);
        }

        $pathId = $this->targetId($params);
        if ($pathId === 0) {
            return $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404);
        }

        $search = Request::query('q', '');

        try {
            $result = AdminLearningPaths::manage(
                $actorId,
                $pathId,
                is_string($search) ? $search : ''
            );
        } catch (Throwable $exception) {
            Logger::error('admin.paths.course_data_failed', [
                'actor_id' => $actorId,
                'path_id'  => $pathId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return ($result['reason'] ?? '') === 'not_found'
                ? $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404)
                : $this->jsonError('forbidden', __('admin.paths.errors.forbidden'), 403);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'path'      => (array) ($result['path'] ?? []),
                'linked'    => (array) ($result['linked'] ?? []),
                'available' => (array) ($result['available'] ?? []),
            ],
        ]);
    }

    /** @param array<string, string> $params */
    public function addCoursesAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.paths.errors.unauthenticated'), 401);
        }

        $pathId = $this->targetId($params);
        if ($pathId === 0) {
            return $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404);
        }

        try {
            $result = AdminLearningPaths::addCourses(
                $actorId,
                $pathId,
                Request::post('course_ids', [])
            );
        } catch (Throwable $exception) {
            Logger::error('admin.paths.add_courses_failed', [
                'actor_id' => $actorId,
                'path_id'  => $pathId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'changed' => (bool) ($result['changed'] ?? false),
                'added'   => (int) ($result['added'] ?? 0),
                'id'      => $pathId,
            ],
            'message' => (bool) ($result['changed'] ?? false)
                ? (string) __('admin.paths.courses.added')
                : (string) __('admin.paths.actions.no_change'),
        ]);
    }

    /** @param array<string, string> $params */
    public function removeCourseAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.paths.errors.unauthenticated'), 401);
        }

        $pathId   = $this->targetId($params);
        $courseId = $this->positiveId((string) ($params['courseId'] ?? ''));

        if ($pathId === 0 || $courseId === 0) {
            return $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404);
        }

        try {
            $result = AdminLearningPaths::removeCourse($actorId, $pathId, $courseId);
        } catch (Throwable $exception) {
            Logger::error('admin.paths.remove_course_failed', [
                'actor_id'  => $actorId,
                'path_id'   => $pathId,
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'changed' => (bool) ($result['changed'] ?? false),
                'id'      => $pathId,
            ],
            'message' => (bool) ($result['changed'] ?? false)
                ? (string) __('admin.paths.courses.removed')
                : (string) __('admin.paths.actions.no_change'),
        ]);
    }

    /** @param array<string, string> $params */
    public function orderCoursesAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.paths.errors.unauthenticated'), 401);
        }

        $pathId = $this->targetId($params);
        if ($pathId === 0) {
            return $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404);
        }

        try {
            $result = AdminLearningPaths::reorderCourses(
                $actorId,
                $pathId,
                Request::post('course_ids', [])
            );
        } catch (Throwable $exception) {
            Logger::error('admin.paths.order_courses_failed', [
                'actor_id' => $actorId,
                'path_id'  => $pathId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'changed' => (bool) ($result['changed'] ?? false),
                'id'      => $pathId,
            ],
            'message' => (bool) ($result['changed'] ?? false)
                ? (string) __('admin.paths.courses.reordered')
                : (string) __('admin.paths.actions.no_change'),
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

        $input['image_path'] = Request::post('image_path', '');

        if ((string) Request::post('remove_image', '') === '1') {
            $input['image_path'] = '';
        }

        return $input;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function coverUpload(): ?array
    {
        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            return null;
        }

        $file = $_FILES['image'];

        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        return $file;
    }

    private function mediaError(string $code): string
    {
        $keys = [
            'too_large'        => 'admin.courses.errors.image_too_large',
            'invalid_type'     => 'admin.courses.errors.image_type',
            'invalid_image'    => 'admin.courses.errors.image_invalid',
            'image_too_large'  => 'admin.courses.errors.image_too_large',
            'webp_unavailable' => 'admin.courses.errors.image_unsupported',
            'encode_failed'    => 'admin.courses.errors.image_failed',
        ];

        return (string) __($keys[$code] ?? 'admin.courses.errors.image_invalid');
    }

    /**
     * @return array<string, string>
     */
    private function rawFilters(): array
    {
        return [
            'search' => Request::query('q', ''),
            'status' => Request::query('status', ''),
            'level'  => Request::query('level', ''),
            'page'   => Request::query('page', '1'),
        ];
    }

    /**
     * @param array<string, mixed> $result
     * @return array{page: int, per_page: int, total: int, pages: int}
     */
    private function pagination(array $result): array
    {
        $pagination = (array) ($result['pagination'] ?? []);

        return [
            'page'     => max(1, (int) ($pagination['page'] ?? 1)),
            'per_page' => max(1, (int) ($pagination['per_page'] ?? AdminLearningPaths::DEFAULT_PER_PAGE)),
            'total'    => max(0, (int) ($pagination['total'] ?? 0)),
            'pages'    => max(0, (int) ($pagination['pages'] ?? 0)),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{q: string, status: string, level: string, page: int}
     */
    private function queryState(array $filters, int $page): array
    {
        return [
            'q'      => $this->scalar($filters['search'] ?? '', AdminLearningPaths::MAX_SEARCH_LENGTH),
            'status' => $this->scalar($filters['status'] ?? '', 20),
            'level'  => $this->scalar($filters['level'] ?? '', 20),
            'page'   => max(1, $page),
        ];
    }

    /**
     * @param array{page: int, per_page: int, total: int, pages: int} $pagination
     */
    private function summary(array $pagination): string
    {
        return (string) __('admin.paths.summary', [
            'from'  => $pagination['total'] === 0 ? 0 : (($pagination['page'] - 1) * $pagination['per_page']) + 1,
            'to'    => min($pagination['total'], $pagination['page'] * $pagination['per_page']),
            'total' => $pagination['total'],
        ]);
    }

    /** @return array<int, array{value: string, label: string}> */
    private function statusOptions(): array
    {
        $options = [];

        foreach (AdminLearningPaths::STATUSES as $status) {
            $options[] = [
                'value' => $status,
                'label' => (string) __('admin.courses.status.' . $status),
            ];
        }

        return $options;
    }

    /** @return array<int, array{value: string, label: string}> */
    private function levelOptions(): array
    {
        $options = [];

        foreach (AdminLearningPaths::LEVELS as $level) {
            $options[] = [
                'value' => $level,
                'label' => (string) __('admin.courses.levels.' . $level),
            ];
        }

        return $options;
    }

    /**
     * @param array<string, string> $params
     */
    private function targetId(array $params): int
    {
        return $this->positiveId((string) ($params['id'] ?? ''));
    }

    private function positiveId(string $raw): int
    {
        return preg_match('/^[1-9][0-9]{0,9}$/', $raw) === 1 ? (int) $raw : 0;
    }

    /**
     * @param mixed $value
     */
    private function scalar($value, int $maxLength): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        return mb_substr(trim((string) $value), 0, $maxLength);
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
            return $this->jsonError('not_found', __('admin.paths.errors.not_found'), 404);
        }

        if ($reason === 'stale_session') {
            return $this->jsonError('stale_session', __('admin.paths.errors.stale_session'), 409);
        }

        if ($reason === 'validation') {
            return $this->jsonError(
                'validation',
                __('admin.paths.errors.validation'),
                422,
                $this->validationFields((array) ($result['errors'] ?? []))
            );
        }

        if ($reason === 'forbidden') {
            return $this->jsonError('forbidden', __('admin.paths.errors.forbidden_manage'), 403);
        }

        return $this->jsonError('server_error', __('admin.paths.errors.server'), 500);
    }

    /**
     * @param array<string, mixed> $errors
     * @return array<string, string>
     */
    private function validationFields(array $errors): array
    {
        $codes = [
            'required'         => 'admin.courses.errors.required',
            'too_long'         => 'admin.courses.errors.too_long',
            'slug_format'      => 'admin.courses.errors.slug_format',
            'slug_taken'       => 'admin.courses.errors.slug_taken',
            'invalid_option'   => 'admin.courses.errors.invalid_option',
            'invalid_order'    => 'admin.courses.errors.invalid_order',
        ];

        $fields = [];

        foreach ($errors as $field => $code) {
            $key = $codes[(string) $code] ?? 'admin.courses.errors.validation';
            $fields[(string) $field] = (string) __($key);
        }

        return $fields;
    }

    /** @param array<string, mixed> $payload */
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
        $error = ['code' => $code, 'message' => $message];

        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return $this->json(['ok' => false, 'error' => $error], $status);
    }
}
