<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Response;
use App\Services\Auth;

/**
 * JSON role gate for AJAX endpoints that use the HTML role middleware
 * elsewhere. Unauthenticated calls get 401, other roles get 403, and both
 * bodies are machine-readable. Business checks (course ownership and
 * permissions) remain in the service.
 */
final class ApiRoleGate
{
    /** @var array<int, string> */
    private array $roles;

    /**
     * @param array<int, string> $roles
     */
    public function __construct(array $roles)
    {
        $this->roles = array_values($roles);
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(array $params, callable $next): Response
    {
        if (!Auth::check()) {
            return $this->reject('unauthenticated', __('admin.users.errors.unauthenticated'), 401);
        }

        if (!Auth::hasRole($this->roles)) {
            return $this->reject('forbidden', __('admin.users.errors.forbidden'), 403);
        }

        return $next();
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
