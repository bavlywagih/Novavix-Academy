<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminCourseCategories;
use App\Services\AdminCourses;
use App\Services\Auth;
use App\Services\CourseMedia;
use App\Services\CoursePricing;
use Throwable;

/**
 * Course catalogue and administrative writes.
 *
 * Read actions are views over AdminCourses; write actions forward only the
 * whitelisted form keys. The controller never
 * queries the database directly and never decides authorization: AdminCourses
 * and AdminPolicy own every read and write rule.
 */
final class AdminCoursesController extends Controller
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
        'duration',
        'price',
        'discount_price',
        'discount_starts_at',
        'discount_ends_at',
        'is_free',
        'is_featured',
        'instructor_id',
        'sort_order',
        'image_url',
        'cover_path',
        'status',
    ];

    public function index(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $filters = $this->rawFilters();

        try {
            $result = AdminCourses::paginate($actorId, $filters);
        } catch (Throwable $exception) {
            Logger::error('admin.courses.index_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        $pagination = $this->pagination($result);
        $query      = $this->queryState($filters, $pagination['page']);
        $instructorsResult = AdminCourses::instructors($actorId);
        $categoriesResult  = AdminCourseCategories::options($actorId);

        return $this->privateResponse($this->view('admin.courses.index', [
            'seo'               => $this->seo(__('admin.courses.title'), __('admin.courses.lead')),
            'items'             => $this->items((array) ($result['items'] ?? [])),
            'pagination'        => $pagination,
            'query'             => $query,
            'summary'           => $this->summary($pagination),
            'statuses'          => $this->statusOptions(),
            'levels'            => $this->levelOptions(),
            'instructors'       => (array) ($instructorsResult['items'] ?? []),
            'categories'        => (array) ($categoriesResult['items'] ?? []),
            'canViewCourses'    => true,
            'canManageCourses'  => Auth::check() && Auth::can('courses.manage'),
            'bodyClass'         => 'page-admin page-admin-courses',
        ]));
    }

    /**
     * JSON list for in-page refreshing.
     */
    public function data(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.courses.errors.unauthenticated'), 401);
        }

        try {
            $filters = $this->rawFilters();
            $result  = AdminCourses::paginate($actorId, $filters);

            if (($result['ok'] ?? false) !== true) {
                return $this->jsonError('forbidden', __('admin.courses.errors.forbidden'), 403);
            }

            $pagination = $this->pagination($result);
            $query      = $this->queryState($filters, $pagination['page']);

            return $this->json([
                'ok'   => true,
                'data' => [
                    'items'      => $this->items((array) ($result['items'] ?? [])),
                    'pagination' => $pagination,
                    'query'      => $query,
                    'summary'    => $this->summary($pagination),
                ],
            ]);
        } catch (Throwable $exception) {
            Logger::error('admin.courses.data_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.courses.errors.server'), 500);
        }
    }

    /**
     * Full course payload used to populate the edit dialog.
     *
     * @param array<string, string> $params
     */
    public function detail(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.courses.errors.unauthenticated'), 401);
        }

        $courseId = $this->targetId($params);
        if ($courseId === 0) {
            return $this->jsonError('not_found', __('admin.courses.errors.not_found'), 404);
        }

        try {
            $result = AdminCourses::find($actorId, $courseId);
        } catch (Throwable $exception) {
            Logger::error('admin.courses.detail_failed', [
                'actor_id'  => $actorId,
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.courses.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'not_found') {
                return $this->jsonError('not_found', __('admin.courses.errors.not_found'), 404);
            }

            return $this->jsonError('forbidden', __('admin.courses.errors.forbidden'), 403);
        }

        return $this->json([
            'ok'   => true,
            'data' => ['course' => (array) ($result['course'] ?? [])],
        ]);
    }

    public function createAction(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.courses.errors.unauthenticated'), 401);
        }

        $input = $this->formInput();
        $stored = null;
        $cover = $this->coverUpload();

        if ($cover !== null) {
            $stored = CourseMedia::storeCourseCover($cover);

            if (($stored['ok'] ?? false) !== true) {
                return $this->jsonError(
                    'validation',
                    __('admin.courses.errors.validation'),
                    422,
                    ['cover' => $this->mediaError((string) ($stored['error'] ?? ''))]
                );
            }

            $input['cover_path'] = (string) ($stored['file']['path'] ?? '');
        }

        try {
            $result = AdminCourses::create($actorId, $input);
        } catch (Throwable $exception) {
            if ($stored !== null) {
                CourseMedia::deleteStored((string) ($stored['file']['path'] ?? ''), null);
            }

            Logger::error('admin.courses.create_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.courses.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            if ($stored !== null) {
                CourseMedia::deleteStored((string) ($stored['file']['path'] ?? ''), null);
            }

            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'changed' => true,
                'action'  => 'course.create',
                'id'      => (int) ($result['id'] ?? 0),
            ],
            'message' => (string) __('admin.courses.actions.created'),
        ], 201);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.courses.errors.unauthenticated'), 401);
        }

        $courseId = $this->targetId($params);
        if ($courseId === 0) {
            return $this->jsonError('not_found', __('admin.courses.errors.not_found'), 404);
        }

        $input  = $this->formInput();
        $stored = null;
        $oldCover = null;
        $cover  = $this->coverUpload();

        if ($cover !== null) {
            $current = AdminCourses::find($actorId, $courseId);

            if (($current['ok'] ?? false) === true) {
                $oldCover = $current['course']['cover_path'] ?? null;
            }

            $stored = CourseMedia::storeCourseCover($cover);

            if (($stored['ok'] ?? false) !== true) {
                return $this->jsonError(
                    'validation',
                    __('admin.courses.errors.validation'),
                    422,
                    ['cover' => $this->mediaError((string) ($stored['error'] ?? ''))]
                );
            }

            $input['cover_path'] = (string) ($stored['file']['path'] ?? '');
        }

        try {
            $result = AdminCourses::update(
                $actorId,
                $courseId,
                $input
            );
        } catch (Throwable $exception) {
            if ($stored !== null) {
                CourseMedia::deleteStored((string) ($stored['file']['path'] ?? ''), null);
            }

            Logger::error('admin.courses.update_failed', [
                'actor_id'  => $actorId,
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.courses.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            if ($stored !== null) {
                CourseMedia::deleteStored((string) ($stored['file']['path'] ?? ''), null);
            }

            return $this->writeFailure($result);
        }

        if ($stored !== null && is_string($oldCover) && $oldCover !== ''
            && $oldCover !== (string) ($stored['file']['path'] ?? '')
        ) {
            CourseMedia::deleteStored($oldCover, null);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'changed' => (bool) ($result['changed'] ?? false),
                'action'  => 'course.update',
                'id'      => $courseId,
            ],
            'message' => (bool) ($result['changed'] ?? false)
                ? (string) __('admin.courses.actions.updated')
                : (string) __('admin.courses.actions.no_change'),
        ]);
    }

    /**
     * Publish, unpublish or archive a course.
     *
     * @param array<string, string> $params
     */
    public function statusAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.courses.errors.unauthenticated'), 401);
        }

        $courseId = $this->targetId($params);
        if ($courseId === 0) {
            return $this->jsonError('not_found', __('admin.courses.errors.not_found'), 404);
        }

        $status = Request::post('status', '');

        try {
            $result = AdminCourses::setStatus(
                $actorId,
                $courseId,
                is_string($status) ? $status : ''
            );
        } catch (Throwable $exception) {
            Logger::error('admin.courses.status_failed', [
                'actor_id'  => $actorId,
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.courses.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'changed' => (bool) ($result['changed'] ?? false),
                'action'  => 'course.status.update',
                'id'      => $courseId,
            ],
            'message' => (bool) ($result['changed'] ?? false)
                ? (string) __('admin.courses.actions.status_updated')
                : (string) __('admin.courses.actions.no_change'),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function coverUpload(): ?array
    {
        if (!isset($_FILES['cover']) || !is_array($_FILES['cover'])) {
            return null;
        }

        $file = $_FILES['cover'];

        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        return $file;
    }

    private function mediaError(string $code): string
    {
        $keys = [
            'too_large'       => 'admin.courses.errors.image_too_large',
            'invalid_type'    => 'admin.courses.errors.image_type',
            'invalid_image'   => 'admin.courses.errors.image_invalid',
            'image_too_large' => 'admin.courses.errors.image_too_large',
            'webp_unavailable'=> 'admin.courses.errors.image_unsupported',
            'encode_failed'   => 'admin.courses.errors.image_failed',
        ];

        return (string) __($keys[$code] ?? 'admin.courses.errors.image_invalid');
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

        $input['category_ids'] = Request::post('category_ids', []);

        return $input;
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
            'per_page' => max(1, (int) ($pagination['per_page'] ?? AdminCourses::DEFAULT_PER_PAGE)),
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
            'q'      => $this->scalar($filters['search'] ?? '', AdminCourses::MAX_SEARCH_LENGTH),
            'status' => $this->scalar($filters['status'] ?? '', 20),
            'level'  => $this->scalar($filters['level'] ?? '', 20),
            'page'   => $page,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function items(array $items): array
    {
        return array_map(
            static fn (array $item): array => self::publicItem($item),
            $items
        );
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function publicItem(array $item): array
    {
        $status = (string) ($item['status'] ?? AdminCourses::STATUS_DRAFT);
        $level  = (string) ($item['level'] ?? AdminCourses::LEVEL_BEGINNER);
        $isFree     = (bool) ($item['is_free'] ?? false);
        $pricing    = CoursePricing::effective($item);
        $finalPrice = $pricing['amount'];
        $price      = $pricing['price'];
        $discount   = $pricing['discount_active'] ? $pricing['discount'] : null;
        $imageUrl   = self::nullableString($item['image_url'] ?? null);
        $coverUrl   = (string) ($item['cover_url'] ?? '');

        $titleAr = (string) ($item['title_ar'] ?? '');
        $titleEn = (string) ($item['title_en'] ?? '');
        $title   = locale() === 'ar' ? $titleAr : ($titleEn !== '' ? $titleEn : $titleAr);

        $summaryAr = (string) ($item['summary_ar'] ?? '');
        $summaryEn = (string) ($item['summary_en'] ?? '');
        $summary   = locale() === 'ar' ? $summaryAr : ($summaryEn !== '' ? $summaryEn : $summaryAr);

        $tones = [
            AdminCourses::STATUS_PUBLISHED => 'ok',
            AdminCourses::STATUS_DRAFT     => 'warn',
            AdminCourses::STATUS_ARCHIVED  => 'fail',
        ];

        return [
            'id'               => (int) ($item['id'] ?? 0),
            'title'            => $title,
            'title_ar'         => $titleAr,
            'title_en'         => $titleEn,
            'slug'             => (string) ($item['slug'] ?? ''),
            'summary'          => $summary,
            'level'            => $level,
            'level_label'      => self::levelLabel($level),
            'duration'         => (string) ($item['duration'] ?? ''),
            'price_display'    => $isFree
                ? (string) __('admin.courses.free')
                : ($finalPrice === null ? '' : self::money($finalPrice)),
            'price_original'   => !$isFree && $discount !== null && $price !== null ? self::money($price) : '',
            'has_discount'     => !$isFree && $discount !== null && $price !== null,
            'discount_starts_at' => (string) ($item['discount_starts_at'] ?? ''),
            'discount_ends_at'   => (string) ($item['discount_ends_at'] ?? ''),
            'is_free'          => $isFree,
            'is_featured'      => (bool) ($item['is_featured'] ?? false),
            'views_count'      => (int) ($item['views_count'] ?? 0),
            'categories'       => (array) ($item['categories'] ?? []),
            'image_url'        => $imageUrl ?? '',
            'cover_url'        => $coverUrl,
            'cover_path'       => (string) ($item['cover_path'] ?? ''),
            'instructor_id'    => (int) ($item['instructor_id'] ?? 0),
            'instructor_name'  => (string) ($item['instructor_name'] ?? ''),
            'sort_order'       => (int) ($item['sort_order'] ?? 0),
            'status'           => $status,
            'status_label'     => self::statusLabel($status),
            'status_tone'      => $tones[$status] ?? '',
            'toggle_action'    => $status === AdminCourses::STATUS_PUBLISHED
                ? AdminCourses::STATUS_DRAFT
                : AdminCourses::STATUS_PUBLISHED,
            'toggle_label'     => $status === AdminCourses::STATUS_PUBLISHED
                ? (string) __('admin.courses.actions.unpublish')
                : (string) __('admin.courses.actions.publish'),
        ];
    }

    private static function money(string $value): string
    {
        return number_format((float) $value, 2, '.', ',');
    }

    private static function levelLabel(string $level): string
    {
        return (string) __('admin.courses.levels.' . $level);
    }

    private static function statusLabel(string $status): string
    {
        return (string) __('admin.courses.status.' . $status);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        $options = [];

        foreach (AdminCourses::STATUSES as $status) {
            $options[] = [
                'value' => $status,
                'label' => self::statusLabel($status),
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function levelOptions(): array
    {
        $options = [];

        foreach (AdminCourses::LEVELS as $level) {
            $options[] = [
                'value' => $level,
                'label' => self::levelLabel($level),
            ];
        }

        return $options;
    }

    /**
     * @param array{page: int, per_page: int, total: int, pages: int} $pagination
     */
    private function summary(array $pagination): string
    {
        return (string) __('admin.courses.summary', [
            'from'  => $pagination['total'] === 0 ? 0 : (($pagination['page'] - 1) * $pagination['per_page']) + 1,
            'to'    => min($pagination['total'], $pagination['page'] * $pagination['per_page']),
            'total' => $pagination['total'],
        ]);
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

    /**
     * @param mixed $value
     */
    private function scalar($value, int $maxLength): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $value = trim((string) $value);

        return mb_substr($value, 0, $maxLength);
    }

    /**
     * @param mixed $value
     */
    private static function nullableString($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) $value;

        return $value === '' ? null : $value;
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
            return $this->jsonError('not_found', __('admin.courses.errors.not_found'), 404);
        }

        if ($reason === 'stale_session') {
            return $this->jsonError('stale_session', __('admin.courses.errors.stale_session'), 409);
        }

        if ($reason === 'invalid_state') {
            return $this->jsonError('invalid_state', __('admin.courses.errors.invalid_state'), 409);
        }

        if ($reason === 'validation') {
            return $this->jsonError(
                'validation',
                __('admin.courses.errors.validation'),
                422,
                $this->validationFields((array) ($result['errors'] ?? []))
            );
        }

        if ($reason === 'forbidden') {
            return $this->jsonError('forbidden', __('admin.courses.errors.forbidden_manage'), 403);
        }

        return $this->jsonError('server_error', __('admin.courses.errors.server'), 500);
    }

    /**
     * @param array<string, mixed> $errors
     * @return array<string, string>
     */
    private function validationFields(array $errors): array
    {
        $codes = [
            'required'                => 'admin.courses.errors.required',
            'too_long'                => 'admin.courses.errors.too_long',
            'slug_format'             => 'admin.courses.errors.slug_format',
            'slug_taken'              => 'admin.courses.errors.slug_taken',
            'price_format'            => 'admin.courses.errors.price_format',
            'discount_price'          => 'admin.courses.errors.discount_price',
            'discount_without_price'  => 'admin.courses.errors.discount_without_price',
            'discount_date_without_discount' => 'admin.courses.errors.discount_date_without_discount',
            'date_format'             => 'admin.courses.errors.date_format',
            'date_order'              => 'admin.courses.errors.date_order',
            'invalid_option'          => 'admin.courses.errors.invalid_option',
            'url_format'              => 'admin.courses.errors.image_url',
            'image_format'            => 'admin.courses.errors.image_invalid',
            'invalid_order'           => 'admin.courses.errors.invalid_order',
            'invalid_instructor'      => 'admin.courses.errors.invalid_instructor',
        ];

        $fields = [];

        foreach ($errors as $field => $code) {
            $key = $codes[(string) $code] ?? 'admin.courses.errors.validation';

            if ((string) $field === 'image_url') {
                $key = 'admin.courses.errors.image_url';
            }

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
