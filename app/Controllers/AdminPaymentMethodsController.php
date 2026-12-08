<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\PaymentMethodsService;
use Throwable;

/**
 * Administrative manual payment methods.
 *
 * Reads and writes need admin.access + settings.manage; writes also need a
 * CSRF token and are re-authorized under a row lock in the service. The
 * provider is always "manual"; no external gateway is configured here.
 */
final class AdminPaymentMethodsController extends Controller
{
    /** @var array<int, string> */
    private const FORM_FIELDS = [
        'slug',
        'name_ar',
        'name_en',
        'instructions_ar',
        'instructions_en',
        'details_ar',
        'details_en',
        'is_active',
        'sort_order',
    ];

    public function index(): Response
    {
        if (!PaymentMethodsService::available()) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        try {
            $result = PaymentMethodsService::list($actorId);
        } catch (Throwable $exception) {
            Logger::error('admin.payment_methods.index_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        return $this->privateResponse($this->view('admin.orders.methods', [
            'seo'        => $this->seo(
                __('admin.payment_methods.title'),
                __('admin.payment_methods.lead')
            ),
            'items'      => (array) ($result['items'] ?? []),
            'canManage'  => Auth::check() && Auth::can('settings.manage'),
            'bodyClass'  => 'page-admin page-admin-payment-methods',
        ]));
    }

    public function data(): Response
    {
        if (!PaymentMethodsService::available()) {
            return $this->jsonError('not_found', __('admin.payment_methods.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.payment_methods.errors.unauthenticated'), 401);
        }

        try {
            $result = PaymentMethodsService::list($actorId);
        } catch (Throwable $exception) {
            Logger::error('admin.payment_methods.data_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.payment_methods.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->jsonError('forbidden', __('admin.payment_methods.errors.forbidden'), 403);
        }

        return $this->json(['ok' => true, 'data' => ['items' => (array) ($result['items'] ?? [])]]);
    }

    /**
     * @param array<string, string> $params
     */
    public function detail(array $params): Response
    {
        if (!PaymentMethodsService::available()) {
            return $this->jsonError('not_found', __('admin.payment_methods.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.payment_methods.errors.unauthenticated'), 401);
        }

        $id = $this->targetId($params);

        $result = PaymentMethodsService::find($actorId, $id ?? 0);

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'forbidden') {
                return $this->jsonError('forbidden', __('admin.payment_methods.errors.forbidden'), 403);
            }

            return $this->jsonError('not_found', __('admin.payment_methods.errors.not_found'), 404);
        }

        return $this->json(['ok' => true, 'data' => ['method' => $result['method']]]);
    }

    public function createAction(): Response
    {
        if (!PaymentMethodsService::available()) {
            return $this->jsonError('not_found', __('admin.payment_methods.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.payment_methods.errors.unauthenticated'), 401);
        }

        try {
            $result = PaymentMethodsService::create($actorId, $this->formInput());
        } catch (Throwable $exception) {
            Logger::error('admin.payment_methods.create_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.payment_methods.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'id'      => (int) ($result['id'] ?? 0),
                'changed' => true,
                'message' => (string) __('admin.payment_methods.actions.created'),
            ],
        ], 201);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateAction(array $params): Response
    {
        if (!PaymentMethodsService::available()) {
            return $this->jsonError('not_found', __('admin.payment_methods.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.payment_methods.errors.unauthenticated'), 401);
        }

        $id = $this->targetId($params);

        if ($id === null) {
            return $this->jsonError('not_found', __('admin.payment_methods.errors.not_found'), 404);
        }

        try {
            $result = PaymentMethodsService::update($actorId, $id, $this->formInput());
        } catch (Throwable $exception) {
            Logger::error('admin.payment_methods.update_failed', [
                'actor_id' => $actorId,
                'method_id' => $id,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.payment_methods.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'id'      => $id,
                'changed' => (bool) ($result['changed'] ?? false),
                'message' => (bool) ($result['changed'] ?? false)
                    ? (string) __('admin.payment_methods.actions.updated')
                    : (string) __('admin.payment_methods.actions.no_change'),
            ],
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function toggleAction(array $params): Response
    {
        if (!PaymentMethodsService::available()) {
            return $this->jsonError('not_found', __('admin.payment_methods.errors.not_found'), 404);
        }

        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.payment_methods.errors.unauthenticated'), 401);
        }

        $id = $this->targetId($params);

        if ($id === null) {
            return $this->jsonError('not_found', __('admin.payment_methods.errors.not_found'), 404);
        }

        $active = in_array(
            strtolower(trim((string) Request::post('active', '0'))),
            ['1', 'true', 'on', 'yes'],
            true
        );

        try {
            $result = PaymentMethodsService::setActive($actorId, $id, $active);
        } catch (Throwable $exception) {
            Logger::error('admin.payment_methods.toggle_failed', [
                'actor_id'  => $actorId,
                'method_id' => $id,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.payment_methods.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'id'      => $id,
                'active'  => $active,
                'changed' => (bool) ($result['changed'] ?? false),
                'message' => (string) __('admin.payment_methods.actions.updated'),
            ],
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
     * @param array<string, mixed> $result
     */
    private function writeFailure(array $result): Response
    {
        $reason = (string) ($result['reason'] ?? 'server');

        if ($reason === 'forbidden') {
            return $this->jsonError('forbidden', __('admin.payment_methods.errors.forbidden'), 403);
        }

        if ($reason === 'stale_session') {
            return $this->jsonError('stale_session', __('admin.payment_methods.errors.stale_session'), 409);
        }

        if ($reason === 'not_found') {
            return $this->jsonError('not_found', __('admin.payment_methods.errors.not_found'), 404);
        }

        if ($reason === 'invalid_state') {
            return $this->jsonError('invalid_state', __('admin.payment_methods.errors.invalid_state'), 409);
        }

        if ($reason === 'validation') {
            return $this->jsonError(
                'validation',
                __('admin.payment_methods.errors.validation'),
                422,
                $this->validationFields((array) ($result['errors'] ?? []))
            );
        }

        return $this->jsonError('server_error', __('admin.payment_methods.errors.server'), 500);
    }

    /**
     * @param array<string, mixed> $errors
     * @return array<string, string>
     */
    private function validationFields(array $errors): array
    {
        $codes = [
            'required'      => 'admin.payment_methods.errors.required',
            'too_long'      => 'admin.payment_methods.errors.too_long',
            'slug_format'   => 'admin.payment_methods.errors.slug_format',
            'slug_taken'    => 'admin.payment_methods.errors.slug_taken',
            'invalid_order' => 'admin.payment_methods.errors.invalid_order',
        ];

        $fields = [];

        foreach ($errors as $field => $code) {
            $fields[(string) $field] = (string) __($codes[(string) $code]
                ?? 'admin.payment_methods.errors.validation');
        }

        return $fields;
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
    private function jsonError(string $code, string $message, int $status, array $fields = []): Response
    {
        $error = ['code' => $code, 'message' => $message];

        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return $this->json([
            'ok'    => false,
            'error' => $error,
        ], $status);
    }
}
