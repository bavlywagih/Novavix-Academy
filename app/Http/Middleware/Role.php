<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Response;
use App\Services\Auth;

/**
 * Role gate for areas that are restricted to named system roles.
 */
final class Role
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
        if (!Auth::hasRole($this->roles)) {
            return Response::view('errors.403', [
                'seo' => [
                    'title'       => __('errors.403_title') . ' — ' . (string) setting('brand.name', 'Novavix Academy'),
                    'description' => __('errors.403_lead'),
                    'canonical'   => page_url(),
                    'robots'      => 'noindex,nofollow',
                ],
                'bodyClass' => 'page-error',
            ], 403);
        }

        return $next();
    }
}
