<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Csrf;
use App\Core\Response;
use App\Services\Auth;

/**
 * JSON gate for state-changing admin API endpoints.
 *
 * It mirrors AdminApiGate (authentication, admin role, permissions) and adds a
 * CSRF check. Unlike VerifyCsrf it never renders an HTML error page, because
 * the client cannot consume one. Controllers and services still perform their
 * own authorization; this layer only guarantees a safe transport-level
 * rejection.
 */
final class AdminApiWriteGate
{
    /** @var array<int, string> */
    private array $permissions;

    /**
     * @param array<int, string> $permissions
     */
    public function __construct(array $permissions = [
        'admin.access',
        'users.view',
        'users.manage',
    ]) {
        $this->permissions = array_values($permissions);
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(array $params, callable $next): Response
    {
        if (!Auth::check()) {
            return $this->reject('unauthenticated', __('admin.users.errors.unauthenticated'), 401);
        }

        if (!Auth::hasRole(['super_admin', 'admin']) || !$this->hasPermissions()) {
            return $this->reject('forbidden', __('admin.users.errors.forbidden_manage'), 403);
        }

        if (!Csrf::check()) {
            return $this->reject('csrf', __('admin.users.errors.csrf'), 419);
        }

        return $next();
    }

    private function hasPermissions(): bool
    {
        foreach ($this->permissions as $permission) {
            if (!Auth::can($permission)) {
                return false;
            }
        }

        return true;
    }

    private function reject(string $code, string $message, int $status): Response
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
