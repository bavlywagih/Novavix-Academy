<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Csrf;
use App\Core\Response;

/**
 * CSRF gate for every state-changing form route.
 */
final class VerifyCsrf
{
    /**
     * @param array<string, string> $params
     */
    public function __invoke(array $params, callable $next): Response
    {
        if (!Csrf::check()) {
            return Response::view('errors.419', [
                'seo' => [
                    'title'       => __('errors.419_title') . ' — ' . (string) setting('brand.name', 'Novavix Academy'),
                    'description' => __('errors.419_lead'),
                    'canonical'   => page_url(),
                    'robots'      => 'noindex,nofollow',
                ],
                'bodyClass' => 'page-error',
            ], 419);
        }

        return $next();
    }
}
