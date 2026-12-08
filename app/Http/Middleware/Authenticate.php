<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;

/**
 * Redirect guests to the localized login page and remember where they were.
 */
final class Authenticate
{
    /**
     * @param array<string, string> $params
     */
    public function __invoke(array $params, callable $next): Response
    {
        if (!Auth::check()) {
            if (Request::isAjax()) {
                return Response::json([
                    'ok'    => false,
                    'error' => ['code' => 'guest', 'message' => (string) __('student.errors.guest')],
                ], 401)
                    ->withHeader('Cache-Control', 'no-store, private')
                    ->withHeader('X-Robots-Tag', 'noindex, nofollow');
            }

            $target = Request::path();
            $query  = (string) ($_SERVER['QUERY_STRING'] ?? '');

            if ($query !== '') {
                $target .= '?' . $query;
            }

            return Response::redirect(url('login') . '?next=' . rawurlencode($target));
        }

        return $next();
    }
}
