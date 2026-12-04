<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Response;

final class SiteController extends Controller
{
    public function home(): Response
    {
        $brand = (string) setting('brand.name', (string) config('app.name', 'Novavix Academy'));

        return $this->view('site.home', [
            'seo' => [
                'title'       => __('meta.title', ['brand' => $brand]),
                'description' => __('meta.description'),
                'canonical'   => page_url(),
                'robots'      => 'index,follow',
                'alternates'  => [
                    'ar'          => switch_locale_url('ar'),
                    'en'          => switch_locale_url('en'),
                    'x-default'   => switch_locale_url('ar'),
                ],
            ],
            'bodyClass' => 'page-home',
        ]);
    }

    public function notFound(): Response
    {
        return $this->abort(404, 'errors.404', [
            'seo' => [
                'title'       => __('errors.404_title') . ' — ' . (string) setting('brand.name', 'Novavix Academy'),
                'description' => __('errors.404_lead'),
                'canonical'   => page_url(),
                'robots'      => 'noindex,follow',
            ],
            'bodyClass' => 'page-error',
        ]);
    }
}
