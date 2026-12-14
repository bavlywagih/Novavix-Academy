<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;
use InvalidArgumentException;
use Throwable;

/**
 * Phase 25.3 — SEO metadata, structured data and admin customization.
 *
 * Only real site/course values are emitted. No review counts, ratings or
 * prices are invented here. Site defaults and optional per-course overrides
 * live in the existing nv_settings table (group "seo"), so no schema migration
 * is required.
 */
final class Seo
{
    public static function brand(): string
    {
        $brand = trim((string) setting('brand.name', (string) config('app.name', 'Novavix Academy')));

        return $brand !== '' ? $brand : 'Novavix Academy';
    }

    public static function defaultTitle(): string
    {
        $saved = trim((string) setting('seo.default_title', ''));

        if ($saved !== '') {
            return $saved;
        }

        return (string) __('meta.title', ['brand' => self::brand()]);
    }

    public static function defaultDescription(): string
    {
        $saved = trim((string) setting('seo.default_description', ''));

        return $saved !== '' ? $saved : (string) __('meta.description');
    }

    public static function defaultOgImage(): string
    {
        return self::normalizeImage((string) setting('seo.og_image', ''));
    }

    /**
     * @return array{title: string, description: string, noindex: bool}
     */
    public static function courseOverride(int $courseId): array
    {
        if ($courseId <= 0) {
            return ['title' => '', 'description' => '', 'noindex' => false];
        }

        return [
            'title'       => trim((string) setting('seo.course.' . $courseId . '.title', '')),
            'description' => trim((string) setting('seo.course.' . $courseId . '.description', '')),
            'noindex'     => (bool) setting('seo.course.' . $courseId . '.noindex', false),
        ];
    }

    /**
     * Apply admin-configured course overrides to a public SEO array.
     *
     * @param array<string, mixed> $seo
     * @return array<string, mixed>
     */
    public static function applyCourse(array $seo, int $courseId): array
    {
        $override = self::courseOverride($courseId);
        $brand = self::brand();

        if ($override['title'] !== '') {
            $seo['title'] = str_contains($override['title'], $brand)
                ? $override['title']
                : $override['title'] . ' — ' . $brand;
            $seo['title_override'] = true;
        }

        if ($override['description'] !== '') {
            $seo['description'] = $override['description'];
        }

        if ($override['noindex']) {
            $seo['robots'] = 'noindex,nofollow';
        }

        return $seo;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function siteSchemas(): array
    {
        $brand = self::brand();
        $base = base_url();
        $locale = locale();

        return [
            [
                '@context'    => 'https://schema.org',
                '@type'       => 'Organization',
                'name'        => $brand,
                'url'         => $base,
                'description' => self::defaultDescription(),
                'logo'        => $base . '/assets/img/favicon.svg',
            ],
            [
                '@context'        => 'https://schema.org',
                '@type'           => 'WebSite',
                'name'            => $brand,
                'url'             => $base,
                'inLanguage'      => $locale === 'en' ? 'en' : 'ar',
                'potentialAction' => [
                    '@type'       => 'SearchAction',
                    'target'      => [
                        '@type'       => 'EntryPoint',
                        'urlTemplate' => $base . '/' . $locale . '/search?q={search_term_string}',
                    ],
                    'query-input' => 'required name=search_term_string',
                ],
            ],
        ];
    }

    /**
     * @param array<int, array{name: string, url: string}> $items
     * @return array<string, mixed>
     */
    public static function breadcrumbSchema(array $items): array
    {
        $list = [];

        foreach (array_values($items) as $index => $item) {
            $list[] = [
                '@type'    => 'ListItem',
                'position' => $index + 1,
                'name'     => (string) $item['name'],
                'item'     => (string) $item['url'],
            ];
        }

        return [
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $list,
        ];
    }

    /**
     * Validate and save site-wide SEO settings.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, errors?: array<string, string>, message?: string}
     */
    public static function saveSiteSettings(array $input): array
    {
        $errors = [];
        $title = trim((string) ($input['default_title'] ?? ''));
        $description = trim((string) ($input['default_description'] ?? ''));
        $ogImage = trim((string) ($input['og_image'] ?? ''));

        if (mb_strlen($title, 'UTF-8') > 120) {
            $errors['default_title'] = 'too_long';
        }

        if (mb_strlen($description, 'UTF-8') > 320) {
            $errors['default_description'] = 'too_long';
        }

        if ($ogImage !== '' && !self::isValidImage($ogImage)) {
            $errors['og_image'] = 'invalid_url';
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        try {
            Settings::set('seo.default_title', $title, 'string', 'seo', 'SEO default title');
            Settings::set('seo.default_description', $description, 'string', 'seo', 'SEO default description');
            Settings::set('seo.og_image', $ogImage, 'string', 'seo', 'SEO default share image');
        } catch (Throwable $exception) {
            return ['ok' => false, 'errors' => ['general' => 'save_failed']];
        }

        return ['ok' => true];
    }

    /**
     * Validate and save per-course SEO overrides.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function saveCourseSeo(int $courseId, array $input): array
    {
        if ($courseId <= 0) {
            return ['ok' => false, 'errors' => ['course_id' => 'invalid']];
        }

        $errors = [];
        $title = trim((string) ($input['title'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $noindex = in_array(strtolower(trim((string) ($input['noindex'] ?? '0'))), ['1', 'true', 'on', 'yes'], true);

        if (mb_strlen($title, 'UTF-8') > 120) {
            $errors['title'] = 'too_long';
        }

        if (mb_strlen($description, 'UTF-8') > 320) {
            $errors['description'] = 'too_long';
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        try {
            Settings::set('seo.course.' . $courseId . '.title', $title, 'string', 'seo', 'Course SEO title #' . $courseId);
            Settings::set('seo.course.' . $courseId . '.description', $description, 'string', 'seo', 'Course SEO description #' . $courseId);
            Settings::set('seo.course.' . $courseId . '.noindex', $noindex, 'bool', 'seo', 'Course SEO noindex #' . $courseId);
        } catch (Throwable $exception) {
            return ['ok' => false, 'errors' => ['general' => 'save_failed']];
        }

        return ['ok' => true];
    }

    public static function normalizeImage(string $value): string
    {
        $value = trim($value);

        if ($value === '' || !self::isValidImage($value)) {
            return '';
        }

        if (str_starts_with($value, '/')) {
            return base_url() . $value;
        }

        return $value;
    }

    public static function isValidImage(string $value): bool
    {
        $value = trim($value);

        if ($value === '' || preg_match('/[\s"\'<>]/', $value) === 1) {
            return false;
        }

        if (str_starts_with($value, '/')) {
            return !str_starts_with($value, '//');
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) (parse_url($value, PHP_URL_SCHEME) ?? ''));

        return in_array($scheme, ['http', 'https'], true);
    }
}
