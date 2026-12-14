<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Response;
use App\Services\CourseCards;
use App\Services\CourseCatalog;
use App\Services\InstructorProfile;
use App\Services\PathCatalog;
use App\Services\Reviews;
use App\Services\Seo;
use Throwable;

final class SiteController extends Controller
{
    public function home(): Response
    {
        $brand = (string) setting('brand.name', (string) config('app.name', 'Novavix Academy'));

        $categories = [];
        $stats      = ['courses' => 0, 'lessons' => 0, 'students' => 0, 'instructors' => 0, 'views' => 0];
        $rails      = [
            'featured' => [],
            'newest'   => [],
            'views'    => [],
            'free'     => [],
        ];
        $paths      = [];
        $instructors = [];
        $reviews     = [];

        try {
            $categories = CourseCatalog::categories();
            $stats      = CourseCatalog::stats();

            foreach (['featured' => 4, 'newest' => 4, 'views' => 4, 'free' => 4] as $mode => $limit) {
                $rails[$mode] = CourseCards::map(CourseCatalog::rail($mode, $limit));
            }
        } catch (Throwable $exception) {
            Logger::error('home.catalog_failed', ['message' => $exception->getMessage()]);
        }

        try {
            $paths = PathCatalog::home(3);
        } catch (Throwable $exception) {
            Logger::error('home.paths_failed', ['message' => $exception->getMessage()]);
        }

        try {
            $instructors = InstructorProfile::featured(4);
        } catch (Throwable $exception) {
            Logger::error('home.instructors_failed', ['message' => $exception->getMessage()]);
        }

        try {
            $reviews = Reviews::homepage(3);
        } catch (Throwable $exception) {
            Logger::error('home.reviews_failed', ['message' => $exception->getMessage()]);
        }

        return $this->view('site.home', [
            'seo' => [
                'title'       => Seo::defaultTitle(),
                'description' => Seo::defaultDescription(),
                'canonical'   => page_url(),
                'robots'      => 'index,follow',
                'image'       => Seo::defaultOgImage(),
                'jsonld'      => Seo::siteSchemas(),
            ],
            'categories'   => $categories,
            'stats'        => $stats,
            'rails'        => $rails,
            'paths'        => $paths,
            'instructors'  => $instructors,
            'reviews'      => $reviews,
            'hasCourses'   => $stats['courses'] > 0,
            'bodyClass'    => 'page-home',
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
