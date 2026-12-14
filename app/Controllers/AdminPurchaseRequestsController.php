<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\PurchaseRequests;
use Throwable;

/**
 * Staff review of course purchase enquiries.
 *
 * Reads/writes need admin.access + orders.review and a CSRF token on writes.
 * Status changes never create orders or touch course pricing.
 */
final class AdminPurchaseRequestsController extends Controller
{
    public function index(): Response
    {
        if (!PurchaseRequests::available()) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $status = strtolower(trim((string) Request::query('status', 'new')));
        $page   = max(1, (int) Request::query('page', '1'));

        try {
            $result = PurchaseRequests::adminPage($actorId, $status, $page);
        } catch (Throwable $exception) {
            Logger::error('admin.purchase_requests.index_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        return $this->privateResponse($this->view('admin.purchase-requests.index', [
            'seo'        => $this->seo(
                __('admin.purchase_requests.title'),
                __('admin.purchase_requests.lead')
            ),
            'active'     => 'purchase-requests',
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => (array) ($result['pagination'] ?? ['page' => 1, 'pages' => 0, 'total' => 0]),
            'counts'     => (array) ($result['counts'] ?? []),
            'status'     => in_array($status, PurchaseRequests::STATUSES, true) ? $status : 'new',
            'bodyClass'  => 'page-admin page-admin-purchase-requests',
        ]));
    }

    public function setStatus(array $params): Response
    {
        $id     = (int) ($params['id'] ?? 0);
        $status = strtolower((string) Request::post('status', ''));
        $note   = (string) Request::post('admin_note', '');
        $back   = strtolower((string) Request::post('return_status', 'new'));

        if (!in_array($status, PurchaseRequests::STATUSES, true)) {
            flash_set('error', 'admin.purchase_requests.errors.invalid');

            return $this->redirect(url('admin/purchase-requests') . '?status=' . rawurlencode($back));
        }

        $result = PurchaseRequests::setStatus((int) (Auth::id() ?? 0), $id, $status, $note);

        if (($result['ok'] ?? false) === true) {
            Logger::info('admin.purchase_request_updated', [
                'request_id' => $id,
                'status'     => $status,
                'actor_id'   => (int) (Auth::id() ?? 0),
            ]);
            flash_set('success', 'admin.purchase_requests.saved');
        } else {
            flash_set('error', 'admin.purchase_requests.errors.' . (string) ($result['error'] ?? 'server'));
        }

        return $this->redirect(url('admin/purchase-requests') . '?status=' . rawurlencode($back));
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
