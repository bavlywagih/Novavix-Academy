<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\CouponService;
use Throwable;

/**
 * Administrative coupon management.
 *
 * Reads and writes need admin.access + orders.review. Writes are POST-only,
 * CSRF protected at the route layer and re-authorized under row locks in the
 * service. All discount math happens server-side.
 */
final class AdminCouponsController extends Controller
{
    public function index(): Response
    {
        if (!CouponService::available()) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $filters = [
            'search' => Request::query('q', ''),
            'status' => Request::query('status', ''),
            'page'   => Request::query('page', '1'),
        ];

        try {
            $list     = CouponService::adminList($actorId, $filters);
            $choices  = CouponService::adminChoices($actorId);
        } catch (Throwable $exception) {
            Logger::error('admin.coupons.index_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($list['ok'] ?? false) !== true || ($choices['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        $pagination = (array) ($list['pagination'] ?? []);

        return $this->privateResponse($this->view('admin.coupons.index', [
            'seo'        => $this->seo(__('admin.coupons.title'), __('admin.coupons.lead')),
            'items'      => (array) ($list['items'] ?? []),
            'pagination' => [
                'page'     => max(1, (int) ($pagination['page'] ?? 1)),
                'per_page' => max(1, (int) ($pagination['per_page'] ?? 20)),
                'total'    => max(0, (int) ($pagination['total'] ?? 0)),
                'pages'    => max(0, (int) ($pagination['pages'] ?? 0)),
            ],
            'query'      => [
                'q'      => is_scalar($filters['search']) ? mb_substr(trim((string) $filters['search']), 0, 100) : '',
                'status' => is_scalar($filters['status']) ? strtolower(trim((string) $filters['status'])) : '',
            ],
            'courses'    => (array) ($choices['courses'] ?? []),
            'categories' => (array) ($choices['categories'] ?? []),
            'bodyClass'  => 'page-admin page-admin-coupons',
        ]));
    }

    public function data(): Response
    {
        if (!CouponService::available()) {
            return $this->jsonError('not_found', __('admin.coupons.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.coupons.errors.unauthenticated'), 401);
        }

        try {
            $result = CouponService::adminList($actorId, [
                'search' => Request::query('q', ''),
                'status' => Request::query('status', ''),
                'page'   => Request::query('page', '1'),
            ]);
        } catch (Throwable $exception) {
            Logger::error('admin.coupons.data_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.coupons.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->jsonError('forbidden', __('admin.coupons.errors.forbidden'), 403);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'items'      => (array) ($result['items'] ?? []),
                'pagination' => (array) ($result['pagination'] ?? []),
            ],
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function detail(array $params): Response
    {
        if (!CouponService::available()) {
            return $this->jsonError('not_found', __('admin.coupons.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.coupons.errors.unauthenticated'), 401);
        }

        $id = $this->targetId($params);

        try {
            $result = CouponService::adminFind($actorId, $id ?? 0);
        } catch (Throwable $exception) {
            Logger::error('admin.coupons.detail_failed', [
                'actor_id' => $actorId,
                'coupon_id' => $id,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.coupons.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            $status = ($result['reason'] ?? '') === 'forbidden' ? 403 : 404;

            return $this->jsonError(
                (string) ($result['reason'] ?? 'not_found'),
                __('admin.coupons.errors.' . (($result['reason'] ?? '') === 'forbidden' ? 'forbidden' : 'not_found')),
                $status
            );
        }

        return $this->json(['ok' => true, 'data' => ['coupon' => $result['coupon']]]);
    }

    public function createAction(): Response
    {
        return $this->write(null);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateAction(array $params): Response
    {
        $id = $this->targetId($params);

        if ($id === null) {
            return $this->jsonError('not_found', __('admin.coupons.errors.not_found'), 404);
        }

        return $this->write($id);
    }

    /**
     * @param array<string, string> $params
     */
    public function toggleAction(array $params): Response
    {
        if (!CouponService::available()) {
            return $this->jsonError('not_found', __('admin.coupons.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.coupons.errors.unauthenticated'), 401);
        }

        $id = $this->targetId($params);

        if ($id === null) {
            return $this->jsonError('not_found', __('admin.coupons.errors.not_found'), 404);
        }

        try {
            $result = CouponService::toggle($actorId, $id);
        } catch (Throwable $exception) {
            Logger::error('admin.coupons.toggle_failed', [
                'actor_id'  => $actorId,
                'coupon_id' => $id,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.coupons.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->failure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'id'        => $id,
                'is_active' => (bool) ($result['is_active'] ?? false),
                'changed'   => (bool) ($result['changed'] ?? false),
                'message'   => (string) __('admin.coupons.actions.toggled'),
            ],
        ]);
    }

    private function write(?int $id): Response
    {
        if (!CouponService::available()) {
            return $this->jsonError('not_found', __('admin.coupons.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.coupons.errors.unauthenticated'), 401);
        }

        $input = [
            'code'                 => (string) Request::post('code', ''),
            'name_ar'              => (string) Request::post('name_ar', ''),
            'description_ar'       => (string) Request::post('description_ar', ''),
            'discount_type'        => (string) Request::post('discount_type', ''),
            'discount_value'       => (string) Request::post('discount_value', ''),
            'starts_at'            => (string) Request::post('starts_at', ''),
            'ends_at'              => (string) Request::post('ends_at', ''),
            'max_uses'             => (string) Request::post('max_uses', ''),
            'max_uses_per_student' => (string) Request::post('max_uses_per_student', ''),
            'min_order_amount'     => (string) Request::post('min_order_amount', ''),
            'scope'                => (string) Request::post('scope', 'all'),
            'is_active'            => (string) Request::post('is_active', '1'),
            'course_ids'           => $this->idList('course_ids'),
            'category_ids'         => $this->idList('category_ids'),
        ];

        try {
            $result = $id === null
                ? CouponService::create($actorId, $input)
                : CouponService::update($actorId, $id, $input);
        } catch (Throwable $exception) {
            Logger::error('admin.coupons.write_failed', [
                'actor_id'  => $actorId,
                'coupon_id' => $id,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.coupons.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->failure($result);
        }

        $couponId = (int) ($result['id'] ?? $id ?? 0);
        $detail = $couponId > 0 ? CouponService::adminFind($actorId, $couponId) : null;

        return $this->json([
            'ok'   => true,
            'data' => [
                'id'      => $couponId,
                'changed' => (bool) ($result['changed'] ?? true),
                'coupon'  => is_array($detail) && ($detail['ok'] ?? false) === true
                    ? $detail['coupon']
                    : null,
                'message' => (string) __($id === null
                    ? 'admin.coupons.actions.created'
                    : 'admin.coupons.actions.updated'),
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function failure(array $result): Response
    {
        $reason = (string) ($result['reason'] ?? 'server');

        if ($reason === 'validation') {
            return $this->json([
                'ok'    => false,
                'error' => [
                    'code'    => 'validation',
                    'message' => (string) __('admin.coupons.errors.validation'),
                    'fields'  => self::translateFields((array) ($result['errors'] ?? [])),
                ],
            ], 422);
        }

        $status = match ($reason) {
            'forbidden'     => 403,
            'not_found'     => 404,
            'stale_session' => 409,
            default         => 500,
        };

        return $this->jsonError($reason, (string) __('admin.coupons.errors.' . $reason), $status);
    }

    /**
     * Turn validation codes into localized field messages.
     *
     * @param array<string, mixed> $errors
     * @return array<string, string>
     */
    private static function translateFields(array $errors): array
    {
        $translated = [];

        foreach ($errors as $field => $code) {
            $key = 'admin.coupons.field_errors.' . (string) $code;
            $message = __($key);

            $translated[(string) $field] = $message === $key ? (string) $code : (string) $message;
        }

        return $translated;
    }

    /** @return array<int, int> */
    private function idList(string $key): array
    {
        $raw = $_POST[$key] ?? [];

        if (!is_array($raw)) {
            return [];
        }

        $ids = [];

        foreach ($raw as $value) {
            if (is_scalar($value) && preg_match('/^\d{1,15}$/', (string) $value) === 1) {
                $id = (int) $value;

                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }

    /** @param array<string, string> $params */
    private function targetId(array $params): ?int
    {
        $raw = (string) ($params['id'] ?? '');

        if (preg_match('/^\d{1,15}$/', $raw) !== 1) {
            return null;
        }

        $id = (int) $raw;

        return $id > 0 ? $id : null;
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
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
        $error = ['code' => $code, 'message' => $message];

        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return $this->json(['ok' => false, 'error' => $error], $status);
    }
}
