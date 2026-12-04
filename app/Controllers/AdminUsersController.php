<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminUsers;
use App\Services\Auth;
use DateTimeImmutable;
use Throwable;

/**
 * Read-only user directory.
 *
 * Both actions are views over AdminUsers::paginate(); the controller never
 * queries the database directly and never exposes the service's internal
 * fields. Writes (profile, role, status) belong to a later step.
 */
final class AdminUsersController extends Controller
{
    private const STATUS_TONES = [
        'active'    => 'ok',
        'suspended' => 'fail',
    ];

    public function index(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $filters = $this->rawFilters();
        $result  = AdminUsers::paginate($actorId, $filters);

        if (($result['ok'] ?? false) !== true) {
            return $this->abort(403, 'errors.403');
        }

        $rolesResult = AdminUsers::filterRoles($actorId);
        if (($rolesResult['ok'] ?? false) !== true) {
            return $this->abort(403, 'errors.403');
        }

        $pagination = $this->pagination($result);
        $query      = $this->queryState($filters, $pagination['page']);

        return $this->view('admin.users.index', [
            'seo'         => $this->seo(__('admin.users.title'), __('admin.users.lead')),
            'items'       => $this->items((array) ($result['items'] ?? [])),
            'pagination'  => $pagination,
            'query'       => $query,
            'roles'       => (array) ($rolesResult['roles'] ?? []),
            'statuses'    => $this->statusOptions(),
            'summary'     => $this->summary($pagination),
            'canViewUsers'=> true,
            'bodyClass'   => 'page-admin page-admin-users',
        ])->withHeader('Cache-Control', 'no-store, private');
    }

    public function data(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.users.errors.unauthenticated'), 401);
        }

        try {
            $filters = $this->rawFilters();
            $result  = AdminUsers::paginate($actorId, $filters);

            if (($result['ok'] ?? false) !== true) {
                return $this->jsonError('forbidden', __('admin.users.errors.forbidden'), 403);
            }

            $pagination = $this->pagination($result);
            $query      = $this->queryState($filters, $pagination['page']);

            return Response::json([
                'ok'   => true,
                'data' => [
                    'items'      => $this->items((array) ($result['items'] ?? [])),
                    'pagination' => $pagination,
                    'query'      => $query,
                    'summary'    => $this->summary($pagination),
                ],
            ])->withHeader('Cache-Control', 'no-store, private')
              ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        } catch (Throwable $exception) {
            Logger::error('admin.users.data_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }
    }

    /**
     * Raw values are handed to the service, which is the single source of
     * filter validation. Non-scalars therefore become an empty result rather
     * than being silently coerced into a broader query.
     *
     * @return array<string, mixed>
     */
    private function rawFilters(): array
    {
        return [
            'search' => Request::query('q', ''),
            'role'   => Request::query('role', ''),
            'status' => Request::query('status', ''),
            'page'   => Request::query('page', 1),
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
            'per_page' => max(1, (int) ($pagination['per_page'] ?? AdminUsers::DEFAULT_PER_PAGE)),
            'total'    => max(0, (int) ($pagination['total'] ?? 0)),
            'pages'    => max(0, (int) ($pagination['pages'] ?? 0)),
        ];
    }

    /**
     * Whitelist and localize list fields. Nothing else from the service row
     * (phone, bio, role id, manageability, timestamps) leaves this method.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function items(array $items): array
    {
        $out = [];

        foreach ($items as $item) {
            $firstName = trim((string) ($item['first_name'] ?? ''));
            $lastName  = trim((string) ($item['last_name'] ?? ''));
            $name      = trim($firstName . ' ' . $lastName);
            $email     = (string) ($item['email'] ?? '');
            $status    = (string) ($item['status'] ?? '');

            if ($name === '') {
                $name = $email;
            }

            $roleLabel = locale() === 'ar'
                ? (string) ($item['role_label_ar'] ?? '')
                : (string) ($item['role_label_en'] ?? '');

            $out[] = [
                'id'         => (int) ($item['id'] ?? 0),
                'name'       => $name,
                'email'      => $email,
                'initial'    => $this->initial($firstName !== '' ? $firstName : $name),
                'role'       => $roleLabel,
                'status'     => [
                    'value' => $status,
                    'label' => $this->statusLabel($status),
                    'tone'  => self::STATUS_TONES[$status] ?? '',
                ],
                'last_login' => $this->formatDateTime($item['last_login_at'] ?? null),
                'joined'     => $this->formatDate((string) ($item['created_at'] ?? '')),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{q: string, role: string, status: string, page: int}
     */
    private function queryState(array $filters, int $page): array
    {
        return [
            'q'      => $this->scalar($filters['search'] ?? '', AdminUsers::MAX_SEARCH_LENGTH),
            'role'   => $this->scalar($filters['role'] ?? '', 50),
            'status' => $this->scalar($filters['status'] ?? '', 20),
            'page'   => $page,
        ];
    }

    private function scalar($value, int $maxLength): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        return mb_substr(trim((string) $value), 0, $maxLength);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        $options = [];

        foreach ([AdminUsers::STATUS_ACTIVE, AdminUsers::STATUS_SUSPENDED] as $status) {
            $options[] = [
                'value' => $status,
                'label' => $this->statusLabel($status),
            ];
        }

        return $options;
    }

    private function statusLabel(string $status): string
    {
        $key   = 'admin.users.status.' . $status;
        $label = __($key);

        return $label === $key ? __('admin.users.status.unknown') : $label;
    }

    /**
     * @param array{page: int, per_page: int, total: int, pages: int} $pagination
     */
    private function summary(array $pagination): string
    {
        if ($pagination['total'] === 0) {
            return __('admin.users.summary_empty');
        }

        $from = (($pagination['page'] - 1) * $pagination['per_page']) + 1;
        $to   = min($pagination['page'] * $pagination['per_page'], $pagination['total']);

        return __('admin.users.summary', [
            'from'  => $from,
            'to'    => $to,
            'count' => $pagination['total'],
        ]);
    }

    private function initial(string $name): string
    {
        $name = trim($name);

        if ($name === '') {
            return '?';
        }

        return mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8');
    }

    private function formatDateTime($value): string
    {
        $date = $this->parseDate($value);

        return $date === null ? __('admin.users.never') : $date->format('d/m/Y H:i');
    }

    private function formatDate(string $value): string
    {
        $date = $this->parseDate($value);

        return $date === null ? '' : $date->format('d/m/Y');
    }

    private function parseDate($value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable $exception) {
            return null;
        }
    }

    private function jsonError(string $code, string $message, int $status): Response
    {
        return Response::json([
            'ok'    => false,
            'error' => [
                'code'    => $code,
                'message' => $message,
            ],
        ], $status)->withHeader('Cache-Control', 'no-store, private')
          ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
