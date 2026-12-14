<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Response;
use App\Services\AdminCourses;
use Throwable;

/**
 * Public crawler endpoints.
 *
 * /robots.txt and /sitemap.xml live outside the locale prefix because search
 * engines request them from the site root. They are read-only and expose only
 * published, publicly indexable pages.
 */
final class SeoController extends Controller
{
    public function robots(): Response
    {
        $lines = [
            'User-agent: *',
            'Allow: /',
            'Disallow: /install.php',
            'Disallow: /admin',
            'Disallow: /*/admin',
            'Disallow: /*/student',
            'Disallow: /*/account',
            'Disallow: /*/login',
            'Disallow: /*/register',
            'Disallow: /*/forgot-password',
            'Disallow: /*/reset-password',
            'Disallow: /*/checkout',
            'Disallow: /*/verify/',
            'Disallow: /*/media/',
            'Sitemap: ' . base_url() . '/sitemap.xml',
        ];

        return (new Response(implode("\n", $lines) . "\n", 200, [
            'Content-Type'  => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]));
    }

    public function sitemap(): Response
    {
        $urls = [];

        foreach (array_keys((array) config('locales.supported', ['ar' => []])) as $locale) {
            $locale = (string) $locale;

            $urls[] = ['loc' => base_url() . '/' . $locale];
            $urls[] = ['loc' => base_url() . '/' . $locale . '/courses'];
            $urls[] = ['loc' => base_url() . '/' . $locale . '/paths'];
        }

        try {
            $courses = Database::fetchAll(
                'SELECT slug, updated_at FROM nv_courses WHERE status = ? ORDER BY id ASC',
                [AdminCourses::STATUS_PUBLISHED]
            );

            $paths = Database::fetchAll(
                'SELECT p.slug, p.updated_at
                 FROM nv_learning_paths p
                 WHERE p.status = ?
                   AND EXISTS (
                       SELECT 1
                       FROM nv_learning_path_courses pc
                       INNER JOIN nv_courses c ON c.id = pc.course_id
                       WHERE pc.path_id = p.id AND c.status = ?
                   )
                 ORDER BY p.id ASC',
                [AdminCourses::STATUS_PUBLISHED, AdminCourses::STATUS_PUBLISHED]
            );
        } catch (Throwable $exception) {
            // A crawler endpoint must not turn a database hiccup into a 500.
            $courses = [];
            $paths   = [];
        }

        foreach (array_keys((array) config('locales.supported', ['ar' => []])) as $locale) {
            $locale = (string) $locale;

            foreach ($courses as $course) {
                $urls[] = [
                    'loc'     => base_url() . '/' . $locale . '/courses/' . rawurlencode((string) $course['slug']),
                    'lastmod' => $this->lastmod((string) $course['updated_at']),
                ];
            }

            foreach ($paths as $path) {
                $urls[] = [
                    'loc'     => base_url() . '/' . $locale . '/paths/' . rawurlencode((string) $path['slug']),
                    'lastmod' => $this->lastmod((string) $path['updated_at']),
                ];
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($urls as $url) {
            $xml .= '  <url><loc>' . $this->xml((string) $url['loc']) . '</loc>';

            if (isset($url['lastmod']) && $url['lastmod'] !== '') {
                $xml .= '<lastmod>' . $this->xml((string) $url['lastmod']) . '</lastmod>';
            }

            $xml .= '</url>' . "\n";
        }

        $xml .= '</urlset>' . "\n";

        return (new Response($xml, 200, [
            'Content-Type'  => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]));
    }

    private function lastmod(string $value): string
    {
        $timestamp = strtotime($value);

        return $timestamp === false ? '' : gmdate('c', $timestamp);
    }

    private function xml(string $value): string
    {
        return (string) htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
