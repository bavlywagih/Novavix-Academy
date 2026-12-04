<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Csrf;
use App\Core\Response;
use App\Services\Diagnostics;

/**
 * Phase 0 diagnostics. Never exposed in production (debug must be on).
 */
final class DevController extends Controller
{
    public function index(): Response
    {
        if (!$this->allowed()) {
            return $this->notFoundResponse();
        }

        $groups = Diagnostics::run();
        $summary = ['ok' => 0, 'warn' => 0, 'fail' => 0];

        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $summary[$item['status']] = ($summary[$item['status']] ?? 0) + 1;
            }
        }

        return $this->view('dev.skeleton', [
            'seo' => [
                'title'       => __('skeleton.title') . ' — ' . (string) setting('brand.name', 'Novavix Academy'),
                'description' => __('skeleton.intro'),
                'canonical'   => page_url(),
                'robots'      => 'noindex,nofollow',
            ],
            'groups'    => $groups,
            'summary'   => $summary,
            'csrfState' => (string) ($_GET['csrf'] ?? ''),
            'bodyClass' => 'page-skeleton',
        ]);
    }

    public function testCsrf(): Response
    {
        if (!$this->allowed()) {
            return $this->notFoundResponse();
        }

        if (!Csrf::check()) {
            return $this->abort(419, 'errors.419', [
                'seo' => [
                    'title'    => __('errors.419_title'),
                    'robots'   => 'noindex,nofollow',
                    'canonical' => page_url(),
                    'description' => __('errors.419_lead'),
                ],
                'bodyClass' => 'page-error',
            ]);
        }

        return $this->redirect(url('skeleton') . '?csrf=ok');
    }

    private function allowed(): bool
    {
        return (bool) config('app.debug', false) || config('app.env') === 'local';
    }

    private function notFoundResponse(): Response
    {
        return $this->abort(404, 'errors.404', [
            'seo' => [
                'title'       => __('errors.404_title'),
                'description' => __('errors.404_lead'),
                'canonical'   => page_url(),
                'robots'      => 'noindex,follow',
            ],
            'bodyClass' => 'page-error',
        ]);
    }
}
