<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminCommerce;
use App\Services\Auth;
use App\Services\CouponService;
use App\Services\OrderService;
use Throwable;

/**
 * Administrative commerce overview.
 *
 * Reads need admin.access + orders.review. Confirmed revenue is computed from
 * paid orders only; the page links to the order table for review actions.
 */
final class AdminCommerceController extends Controller
{
    public function index(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $filters = [
            'search' => Request::query('q', ''),
            'status' => Request::query('status', ''),
            'method' => Request::query('method', ''),
        ];

        try {
            $result = AdminCommerce::dashboard($actorId, $filters);
        } catch (Throwable $exception) {
            Logger::error('admin.commerce.index_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        return $this->privateResponse($this->view('admin.commerce.index', [
            'seo'        => $this->seo(
                __('admin.commerce.title'),
                __('admin.commerce.lead')
            ),
            'summary'    => (array) ($result['summary'] ?? []),
            'best'       => (array) ($result['best'] ?? []),
            'recent'     => (array) ($result['recent'] ?? []),
            'methods'    => (array) ($result['methods'] ?? []),
            'filters'    => [
                'q'      => is_scalar($filters['search']) ? trim((string) $filters['search']) : '',
                'status' => is_scalar($filters['status']) ? strtolower(trim((string) $filters['status'])) : '',
                'method' => is_scalar($filters['method']) ? trim((string) $filters['method']) : '',
            ],
            'statuses'   => $this->statusOptions(),
            'couponsAvailable' => CouponService::available(),
            'bodyClass'  => 'page-admin page-admin-commerce',
        ]));
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @return array<int, array{value: string, label: string}> */
    private function statusOptions(): array
    {
        $options = [];

        foreach (OrderService::STATUSES as $status) {
            $options[] = [
                'value' => $status,
                'label' => (string) __('admin.orders.status.' . $status),
            ];
        }

        return $options;
    }
}
