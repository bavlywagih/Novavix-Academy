<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\OrderService;
use Throwable;

/**
 * Administrative order review.
 *
 * Reads need admin.access + orders.review. Approve/reject/cancel are POST-only,
 * need orders.review and a CSRF token, and are re-authorized under row locks in
 * OrderService. The controller never edits prices: an order keeps the snapshot
 * it was created with.
 */
final class AdminOrdersController extends Controller
{
    public function index(): Response
    {
        if (!OrderService::available()) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = OrderService::adminPaginate($actorId, $this->rawFilters());
        } catch (Throwable $exception) {
            Logger::error('admin.orders.index_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        $pagination = $this->pagination($result);

        return $this->privateResponse($this->view('admin.orders.index', [
            'seo'        => $this->seo(__('admin.orders.title'), __('admin.orders.lead')),
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => $pagination,
            'query'      => $this->queryState($this->rawFilters(), $pagination['page']),
            'summary'    => (array) ($result['summary'] ?? []),
            'statuses'   => $this->statusOptions(),
            'methods'    => (array) ($result['methods'] ?? []),
            'canReview'  => Auth::check() && Auth::can('orders.review'),
            'bodyClass'  => 'page-admin page-admin-orders',
        ]));
    }

    public function data(): Response
    {
        if (!OrderService::available()) {
            return $this->jsonError('not_found', __('admin.orders.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.orders.errors.unauthenticated'), 401);
        }

        try {
            $result = OrderService::adminPaginate($actorId, $this->rawFilters());
        } catch (Throwable $exception) {
            Logger::error('admin.orders.data_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.orders.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->jsonError('forbidden', __('admin.orders.errors.forbidden'), 403);
        }

        $pagination = $this->pagination($result);

        return $this->json([
            'ok'   => true,
            'data' => [
                'items'      => (array) ($result['items'] ?? []),
                'pagination' => $pagination,
                'query'      => $this->queryState($this->rawFilters(), $pagination['page']),
                'summary'    => (array) ($result['summary'] ?? []),
            ],
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function detail(array $params): Response
    {
        if (!OrderService::available()) {
            return $this->jsonError('not_found', __('admin.orders.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.orders.errors.unauthenticated'), 401);
        }

        $id = $this->targetId($params);

        try {
            $result = OrderService::adminOrder($actorId, $id ?? 0);
        } catch (Throwable $exception) {
            Logger::error('admin.orders.detail_failed', [
                'actor_id' => $actorId,
                'order_id' => $id,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.orders.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'forbidden') {
                return $this->jsonError('forbidden', __('admin.orders.errors.forbidden'), 403);
            }

            return $this->jsonError('not_found', __('admin.orders.errors.not_found'), 404);
        }

        return $this->json(['ok' => true, 'data' => ['order' => $result['order']]]);
    }

    /**
     * @param array<string, string> $params
     */
    public function approveAction(array $params): Response
    {
        return $this->writeAction($params, 'approve');
    }

    /**
     * @param array<string, string> $params
     */
    public function rejectAction(array $params): Response
    {
        return $this->writeAction($params, 'reject');
    }

    /**
     * @param array<string, string> $params
     */
    public function cancelAction(array $params): Response
    {
        return $this->writeAction($params, 'cancel');
    }

    /**
     * @param array<string, string> $params
     */
    private function writeAction(array $params, string $action): Response
    {
        if (!OrderService::available()) {
            return $this->jsonError('not_found', __('admin.orders.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.orders.errors.unauthenticated'), 401);
        }

        $id = $this->targetId($params);

        if ($id === null) {
            return $this->jsonError('not_found', __('admin.orders.errors.not_found'), 404);
        }

        try {
            $result = match ($action) {
                'approve' => OrderService::approve($actorId, $id),
                'reject'  => OrderService::reject(
                    $actorId,
                    $id,
                    (string) Request::post('reason', '')
                ),
                default   => OrderService::adminCancel($actorId, $id),
            };
        } catch (Throwable $exception) {
            Logger::error('admin.orders.' . $action . '_failed', [
                'actor_id' => $actorId,
                'order_id' => $id,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.orders.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'id'      => $id,
                'status'  => (string) ($result['status'] ?? ''),
                'changed' => (bool) ($result['changed'] ?? false),
                'action'  => 'order.' . $action,
                'message' => (string) __('admin.orders.actions.' . $action . '_done'),
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function writeFailure(array $result): Response
    {
        $reason = (string) ($result['reason'] ?? 'server');
        $status = match ($reason) {
            'forbidden'       => 403,
            'not_found'       => 404,
            'invalid_state'   => 409,
            'stale_session'   => 409,
            'already_paid'    => 409,
            'amount_mismatch' => 409,
            'reason_required' => 422,
            'no_payment'      => 422,
            'no_proof'        => 422,
            default           => 500,
        };

        return $this->jsonError($reason, (string) __('admin.orders.errors.' . $reason), $status);
    }

    /**
     * @return array{q: string, status: string, method: string, sort: string, page: string}
     */
    private function rawFilters(): array
    {
        return [
            'search' => Request::query('q', ''),
            'status' => Request::query('status', ''),
            'method' => Request::query('method', ''),
            'sort'   => Request::query('sort', 'desc'),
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
            'per_page' => max(1, (int) ($pagination['per_page'] ?? 20)),
            'total'    => max(0, (int) ($pagination['total'] ?? 0)),
            'pages'    => max(0, (int) ($pagination['pages'] ?? 0)),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{q: string, status: string, method: string, sort: string, page: int}
     */
    private function queryState(array $filters, int $page): array
    {
        $search = is_scalar($filters['search'] ?? null) ? trim((string) $filters['search']) : '';
        $status = is_scalar($filters['status'] ?? null) ? strtolower(trim((string) $filters['status'])) : '';
        $method = is_scalar($filters['method'] ?? null) && preg_match('/^\d{1,15}$/', (string) $filters['method']) === 1
            ? (string) (int) $filters['method']
            : '';
        $sort = is_scalar($filters['sort'] ?? null) ? strtolower(trim((string) $filters['sort'])) : 'desc';

        if (!in_array($status, OrderService::STATUSES, true)) {
            $status = '';
        }

        if (!in_array($sort, ['asc', 'desc'], true)) {
            $sort = 'desc';
        }

        return [
            'q'      => mb_substr($search, 0, 100),
            'status' => $status,
            'method' => $method === '0' ? '' : $method,
            'sort'   => $sort,
            'page'   => max(1, $page),
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        $options = [];

        foreach (OrderService::STATUSES as $status) {
            $options[] = [
                'value' => $status,
                'label' => (string) __('student.orders.status.' . $status),
            ];
        }

        return $options;
    }

    /**
     * @param array<string, string> $params
     */
    private function targetId(array $params): ?int
    {
        $raw = (string) ($params['id'] ?? '');

        if ($raw === '' || preg_match('/^[1-9][0-9]{0,15}$/', $raw) !== 1) {
            return null;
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
