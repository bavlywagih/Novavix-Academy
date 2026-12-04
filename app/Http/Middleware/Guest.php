<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Response;
use App\Services\Auth;

/**
 * Keep authenticated users away from login/register screens.
 */
final class Guest
{
    /**
     * @param array<string, string> $params
     */
    public function __invoke(array $params, callable $next): Response
    {
        if (Auth::check()) {
            return Response::redirect(url('account'));
        }

        return $next();
    }
}
