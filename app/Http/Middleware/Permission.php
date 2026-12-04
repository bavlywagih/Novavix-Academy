<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Response;
use App\Services\Auth;

/**
 * Server-side permission gate. A missing permission always yields 403,
 * regardless of what the interface shows.
 */
final class Permission
{
    public function __construct(private string $permission)
    {
    }

    /**
     * @param array<string, string> $params
     */
    public function __invoke(array $params, callable $next): Response
    {
        if (!Auth::can($this->permission)) {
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
