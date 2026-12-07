<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminUsers;
use App\Services\Auth;
use App\Services\PasswordReset;
use DateTimeImmutable;
use Throwable;

/**
 * User directory and administrative writes.
 *
 * Read actions are views over AdminUsers; write actions are thin transport
 * adapters that pass Auth::id() and the route target to the service. The
 * controller never queries the database directly, never writes a row and never
 * decides authorization: AdminUsers/AdminPolicy own every write rule.
 */
final class AdminUsersController extends Controller
{
    private const STATUS_TONES = [
        'active'    => 'ok',
        'suspended' => 'fail',
    ];

    /**
     * The HTTP profile contract requires these keys explicitly. An empty
     * string is a submitted value; a missing key is rejected before the
     * service can interpret it as an empty value.
     */
    private const PROFILE_FIELDS = ['first_name', 'last_name', 'phone', 'bio'];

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

        // Roles the signed-in actor may assign. The list is computed by the
        // policy/service layer (super_admin is never included) and rendered
        // server-side, so the browser never supplies its own role choices.
        $assignableResult = AdminUsers::assignableRoles($actorId);
        $assignableRoles  = ($assignableResult['ok'] ?? false) === true
            ? (array) ($assignableResult['roles'] ?? [])
            : [];

        $pagination = $this->pagination($result);
        $query      = $this->queryState($filters, $pagination['page']);

        return $this->view('admin.users.index', [
            'seo'             => $this->seo(__('admin.users.title'), __('admin.users.lead')),
            'items'           => $this->items((array) ($result['items'] ?? [])),
            'pagination'      => $pagination,
            'query'           => $query,
            'roles'           => (array) ($rolesResult['roles'] ?? []),
            'assignableRoles' => $assignableRoles,
            'statuses'        => $this->statusOptions(),
            'summary'         => $this->summary($pagination),
            'canViewUsers'    => true,
            'canViewCourses'  => Auth::can('courses.view'),
            'canManageUsers'  => ($assignableResult['ok'] ?? false) === true,
            'bodyClass'       => 'page-admin page-admin-users',
        ])->withHeader('Cache-Control', 'no-store, private')
          ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Full detail page for direct visits (links, refresh, no JavaScript).
     *
     * @param array<string, string> $params
     */
    public function show(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $targetId = $this->targetId($params);
        if ($targetId === 0) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        try {
            $result = AdminUsers::find($actorId, $targetId);
        } catch (Throwable $exception) {
            Logger::error('admin.users.show_failed', [
                'actor_id' => $actorId,
                'target_id' => $targetId,
                'message' => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'not_found') {
                return $this->privateResponse($this->abort(404, 'errors.404'));
            }

            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        $user = $this->detailUser((array) ($result['user'] ?? []));
        if ($user === null) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        return $this->privateResponse($this->view('admin.users.show', [
            'seo'          => $this->seo(
                $user['name'],
                __('admin.users.detail.seo_description', ['name' => $user['name']])
            ),
            'user'         => $user,
            'canViewUsers' => true,
            'canViewCourses' => Auth::can('courses.view'),
            'bodyClass'    => 'page-admin page-admin-user-detail',
        ]));
    }

    /**
     * JSON payload for the in-page detail layer.
     *
     * @param array<string, string> $params
     */
    public function detail(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.users.errors.unauthenticated'), 401);
        }

        $targetId = $this->targetId($params);
        if ($targetId === 0) {
            return $this->jsonError('not_found', __('admin.users.detail.not_found_lead'), 404);
        }

        try {
            $result = AdminUsers::find($actorId, $targetId);
        } catch (Throwable $exception) {
            Logger::error('admin.users.detail_failed', [
                'actor_id' => $actorId,
                'target_id' => $targetId,
                'message' => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'not_found') {
                return $this->jsonError('not_found', __('admin.users.detail.not_found_lead'), 404);
            }

            return $this->jsonError('forbidden', __('admin.users.errors.forbidden'), 403);
        }

        $user = $this->detailUser((array) ($result['user'] ?? []));
        if ($user === null) {
            return $this->jsonError('not_found', __('admin.users.detail.not_found_lead'), 404);
        }

        return Response::json([
            'ok'   => true,
            'data' => ['user' => $user],
        ])->withHeader('Cache-Control', 'no-store, private')
          ->withHeader('X-Robots-Tag', 'noindex, nofollow');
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
     * Create a student account and return its one-time setup link exactly once.
     */
    public function createAction(): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.users.errors.unauthenticated'), 401);
        }

        // Only these four keys are forwarded. A client-supplied role, role_id,
        // password or status has no path to the service or the database.
        $input = [
            'first_name' => Request::post('first_name', ''),
            'last_name'  => Request::post('last_name', ''),
            'email'      => Request::post('email', ''),
            'phone'      => Request::post('phone', ''),
        ];

        try {
            $result = AdminUsers::createStudent($actorId, $input);
        } catch (Throwable $exception) {
            Logger::error('admin.users.create_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        $user = $this->detailUser((array) ($result['user'] ?? []));
        $setup = $this->setupPayload((array) ($result['setup'] ?? []));

        if ($user === null || $setup === null) {
            Logger::error('admin.users.create_response_invalid', [
                'actor_id' => $actorId,
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        return Response::json([
            'ok'   => true,
            'data' => [
                'changed' => true,
                'action'  => 'user.create',
                'user'    => $user,
                'setup'   => $setup,
            ],
            'message' => (string) __('admin.users.actions.created'),
        ], 201)->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Re-issue the one-time setup link for an existing active student.
     *
     * @param array<string, string> $params
     */
    public function setupLinkAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.users.errors.unauthenticated'), 401);
        }

        $targetId = $this->targetId($params);
        if ($targetId === 0) {
            return $this->jsonError('not_found', __('admin.users.detail.not_found_lead'), 404);
        }

        try {
            $result = AdminUsers::issueSetupLink($actorId, $targetId);
        } catch (Throwable $exception) {
            Logger::error('admin.users.setup_link_failed', [
                'actor_id'  => $actorId,
                'target_id' => $targetId,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        $user  = $this->detailUser((array) ($result['user'] ?? []));
        $setup = $this->setupPayload((array) ($result['setup'] ?? []));

        if ($user === null || $setup === null) {
            Logger::error('admin.users.setup_link_response_invalid', [
                'actor_id'  => $actorId,
                'target_id' => $targetId,
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        return Response::json([
            'ok'   => true,
            'data' => [
                'changed' => true,
                'action'  => 'user.setup_link_issued',
                'user'    => $user,
                'setup'   => $setup,
            ],
            'message' => (string) __('admin.users.actions.setup_link_issued'),
        ])->withHeader('Cache-Control', 'no-store, private')
          ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Update the four editable profile fields of one user.
     *
     * @param array<string, string> $params
     */
    public function updateProfileAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.users.errors.unauthenticated'), 401);
        }

        $targetId = $this->targetId($params);
        if ($targetId === 0) {
            return $this->jsonError('not_found', __('admin.users.detail.not_found_lead'), 404);
        }

        $missing = $this->missingProfileFields();
        if ($missing !== []) {
            return $this->jsonError(
                'validation',
                __('admin.users.errors.validation'),
                422,
                $missing
            );
        }

        // Raw values are handed to the service, which rejects non-scalars as
        // validation errors. Only these four keys are forwarded: e-mail, role,
        // status and password fields in the body have no path to the service.
        $profile = [
            'first_name' => Request::post('first_name', ''),
            'last_name'  => Request::post('last_name', ''),
            'phone'      => Request::post('phone', ''),
            'bio'        => Request::post('bio', ''),
        ];

        try {
            $result = AdminUsers::updateProfile($actorId, $targetId, $profile);
        } catch (Throwable $exception) {
            Logger::error('admin.users.profile_update_failed', [
                'actor_id'  => $actorId,
                'target_id' => $targetId,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->writeSuccess(
            $actorId,
            $targetId,
            'profile.update',
            (bool) ($result['changed'] ?? false),
            __('admin.users.actions.profile_saved')
        );
    }

    /**
     * Change one user's role through the policy-checked service.
     *
     * @param array<string, string> $params
     */
    public function updateRoleAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.users.errors.unauthenticated'), 401);
        }

        $targetId = $this->targetId($params);
        if ($targetId === 0) {
            return $this->jsonError('not_found', __('admin.users.detail.not_found_lead'), 404);
        }

        $role = Request::post('role', '');

        if (!is_scalar($role)) {
            return $this->jsonError('invalid_role', __('admin.users.errors.invalid_role'), 422);
        }

        try {
            $result = AdminUsers::changeRole($actorId, $targetId, (string) $role);
        } catch (Throwable $exception) {
            Logger::error('admin.users.role_update_failed', [
                'actor_id'  => $actorId,
                'target_id' => $targetId,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->writeSuccess(
            $actorId,
            $targetId,
            'role.update',
            (bool) ($result['changed'] ?? false),
            __('admin.users.actions.role_updated')
        );
    }

    /**
     * Suspend or activate one user through the policy-checked service.
     *
     * @param array<string, string> $params
     */
    public function updateStatusAction(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.users.errors.unauthenticated'), 401);
        }

        $targetId = $this->targetId($params);
        if ($targetId === 0) {
            return $this->jsonError('not_found', __('admin.users.detail.not_found_lead'), 404);
        }

        $status = Request::post('status', '');

        if (!is_scalar($status)
            || !in_array((string) $status, [
                AdminUsers::STATUS_ACTIVE,
                AdminUsers::STATUS_SUSPENDED,
            ], true)
        ) {
            return $this->jsonError('validation', __('admin.users.errors.invalid_status'), 422);
        }

        $status = (string) $status;
        $action = $status === AdminUsers::STATUS_ACTIVE ? 'status.activate' : 'status.suspend';
        $message = $status === AdminUsers::STATUS_ACTIVE
            ? __('admin.users.actions.activated')
            : __('admin.users.actions.suspended');

        try {
            $result = $status === AdminUsers::STATUS_ACTIVE
                ? AdminUsers::activate($actorId, $targetId)
                : AdminUsers::suspend($actorId, $targetId);
        } catch (Throwable $exception) {
            Logger::error('admin.users.status_update_failed', [
                'actor_id'  => $actorId,
                'target_id' => $targetId,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->writeFailure($result);
        }

        return $this->writeSuccess(
            $actorId,
            $targetId,
            $action,
            (bool) ($result['changed'] ?? false),
            $message
        );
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
     * Accept only a canonical positive integer id. Everything else is a 404,
     * including "0", signs, decimals and oversized values.
     *
     * @param array<string, string> $params
     */
    private function targetId(array $params): int
    {
        $value = $params['id'] ?? null;

        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,9}$/', $value) !== 1) {
            return 0;
        }

        $id = (int) $value;

        return $id > 0 ? $id : 0;
    }

    /**
     * Presence is checked against the raw POST keys, not against their values:
     * "phone=" is an explicit empty value, while an omitted "phone" key is an
     * incomplete payload.
     *
     * @return array<string, string>
     */
    private function missingProfileFields(): array
    {
        $fields = [];

        foreach (self::PROFILE_FIELDS as $field) {
            if (!array_key_exists($field, $_POST)) {
                $fields[$field] = (string) __('auth.errors.required');
            }
        }

        return $fields;
    }

    private function privateResponse(Response $response): Response
    {
        return $response->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Whitelist the detail fields that may leave the service. Role ids, session
     * data, manageability and updated_at stay internal.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null
     */
    private function detailUser(array $item): ?array
    {
        $id = (int) ($item['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }

        $firstName = trim((string) ($item['first_name'] ?? ''));
        $lastName  = trim((string) ($item['last_name'] ?? ''));
        $name      = trim($firstName . ' ' . $lastName);
        $email     = (string) ($item['email'] ?? '');
        $status    = (string) ($item['status'] ?? '');
        $brand     = (string) setting('brand.name', 'Novavix Academy');

        if ($name === '') {
            $name = $email;
        }

        $roleLabel = locale() === 'ar'
            ? (string) ($item['role_label_ar'] ?? '')
            : (string) ($item['role_label_en'] ?? '');

        return [
            'id'         => $id,
            'name'       => $name,
            'first_name' => $firstName,
            'last_name'  => $lastName,
            'initial'    => $this->initial($firstName !== '' ? $firstName : $name),
            'email'      => $email,
            'phone'      => $this->optionalString($item['phone'] ?? null),
            'bio'        => $this->optionalString($item['bio'] ?? null),
            'role'       => $roleLabel,
            'role_name'  => (string) ($item['role_name'] ?? ''),
            'manageable' => (bool) ($item['manageable'] ?? false),
            'status'     => [
                'value' => $status,
                'label' => $this->statusLabel($status),
                'tone'  => self::STATUS_TONES[$status] ?? '',
            ],
            'last_login' => $this->formatDateTime($item['last_login_at'] ?? null),
            'joined'     => $this->formatDate((string) ($item['created_at'] ?? '')),
            'title'      => $name . ' — ' . $brand,
        ];
    }

    /**
     * Build the one-time setup payload. The raw token exists only in this
     * response; it is never read back from the database by the controller.
     *
     * @param array<string, mixed> $setup
     * @return array{link: string, expires_at: string, expires_in_minutes: int}|null
     */
    private function setupPayload(array $setup): ?array
    {
        $token = $setup['token'] ?? null;

        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        $minutes = (int) ($setup['expires_in_minutes'] ?? 0);

        if ($minutes <= 0) {
            return null;
        }

        return [
            'link'               => PasswordReset::link($token),
            'expires_at'         => $this->formatDateTime($setup['expires_at'] ?? null),
            'expires_in_minutes' => $minutes,
        ];
    }

    /**
     * @param mixed $value
     */
    private function optionalString($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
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

    /**
     * Build a success response from the committed write and a fresh, whitelisted
     * read. The service returns no user payload, so the controller reads the
     * public representation after the transaction commits.
     *
     * @param mixed $message
     */
    private function writeSuccess(
        int $actorId,
        int $targetId,
        string $action,
        bool $changed,
        $message
    ): Response {
        try {
            $result = AdminUsers::find($actorId, $targetId);
        } catch (Throwable $exception) {
            Logger::error('admin.users.write_readback_failed', [
                'actor_id'  => $actorId,
                'target_id' => $targetId,
                'action'    => $action,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        $user = (($result['ok'] ?? false) === true)
            ? $this->detailUser((array) ($result['user'] ?? []))
            : null;

        if ($user === null) {
            Logger::error('admin.users.write_readback_missing', [
                'actor_id'  => $actorId,
                'target_id' => $targetId,
                'action'    => $action,
            ]);

            return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
        }

        return Response::json([
            'ok'   => true,
            'data' => [
                'changed' => $changed,
                'action'  => $action,
                'user'    => $user,
            ],
            'message' => $changed
                ? (string) $message
                : (string) __('admin.users.actions.no_change'),
        ])->withHeader('Cache-Control', 'no-store, private')
          ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Map a failed service write to the transport contract. Messages stay
     * generic and never carry SQL, exception text or internal identifiers.
     *
     * @param array<string, mixed> $result
     */
    private function writeFailure(array $result): Response
    {
        $reason = (string) ($result['reason'] ?? '');

        if ($reason === 'not_found') {
            return $this->jsonError('not_found', __('admin.users.detail.not_found_lead'), 404);
        }

        if ($reason === 'stale_session') {
            return $this->jsonError('stale_session', __('admin.users.errors.stale_session'), 409);
        }

        if ($reason === 'invalid_state') {
            return $this->jsonError('invalid_state', __('admin.users.errors.invalid_state'), 409);
        }

        if ($reason === 'validation') {
            return $this->jsonError(
                'validation',
                __('admin.users.errors.validation'),
                422,
                $this->validationFields((array) ($result['errors'] ?? []))
            );
        }

        if ($reason === 'invalid_role') {
            return $this->jsonError('invalid_role', __('admin.users.errors.invalid_role'), 422);
        }

        if ($reason === 'forbidden') {
            return $this->jsonError('forbidden', __('admin.users.errors.forbidden_manage'), 403);
        }

        return $this->jsonError('server_error', __('admin.users.errors.server'), 500);
    }

    /**
     * Localize the service's field error codes for the JSON payload.
     *
     * @param array<string, mixed> $errors
     * @return array<string, string>
     */
    private function validationFields(array $errors): array
    {
        $keys = [
            'name'        => 'auth.errors.name',
            'phone'       => 'auth.errors.phone',
            'bio'         => 'auth.errors.bio',
            'email'       => 'auth.errors.email',
            'email_taken' => 'auth.errors.email_taken',
        ];

        $fields = [];

        foreach ($errors as $field => $code) {
            $key = $keys[(string) $code] ?? 'auth.errors.generic';

            $fields[(string) $field] = (string) __($key);
        }

        return $fields;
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

        return Response::json([
            'ok'    => false,
            'error' => $error,
        ], $status)->withHeader('Cache-Control', 'no-store, private')
          ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
