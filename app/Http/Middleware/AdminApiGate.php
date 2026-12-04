<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Response;
use App\Services\Auth;

/**
 * JSON gate for read-only admin API endpoints.
 *
 * HTML middleware redirects or renders an error page, which an AJAX client
 * cannot consume. This gate keeps the same server-side checks (authentication,
 * admin role, permissions) but always answers with a structured JSON body.
 * Controllers and services still perform their own authorization; this layer
 * only guarantees a safe transport-level rejection.
 */
final class AdminApiGate
{
    /** @var array<int, string> */
    private array $permissions;

    /**
     * @param array<int, string> $permissions
     */
    public function __construct(array $permissions = ['admin.access'])
    {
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
            return $this->reject('forbidden', __('admin.users.errors.forbidden'), 403);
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
        ], $status)->withHeader('Cache-Control', 'no-store, private');
    }
}
