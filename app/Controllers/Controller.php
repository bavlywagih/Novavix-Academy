<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Response;

/**
 * Base controller with tiny response helpers.
 */
abstract class Controller
{
    /**
     * @param array<string, mixed> $data
     */
    protected function view(string $view, array $data = [], int $status = 200): Response
    {
        return Response::view($view, $data, $status);
    }

    protected function redirect(string $url, int $status = 302): Response
    {
        return Response::redirect($url, $status);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function abort(int $status, string $view = 'errors.404', array $data = []): Response
    {
        return Response::view($view, $data, $status);
    }

    /**
     * @return array<string, string>
     */
    protected function seo(string $title, string $description, string $robots = 'noindex,nofollow'): array
    {
        $brand = (string) setting('brand.name', 'Novavix Academy');

        return [
            'title'       => $title . ' — ' . $brand,
            'description' => $description,
            'canonical'   => page_url(),
            'robots'      => $robots,
        ];
    }
}
