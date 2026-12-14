<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\Seo;
use Throwable;

/**
 * Phase 25.3 — admin SEO controls.
 *
 * Site-wide defaults and optional per-course overrides are stored in
 * nv_settings under the "seo" group. Empty overrides are ignored so the
 * public page falls back to its real course title/description. Courses can
 * also be marked noindex. Every write requires settings.manage + CSRF.
 */
final class AdminSeoController extends Controller
{
    public function index(): Response
    {
        if (!Auth::check()) {
            return $this->redirect(url('login'));
        }

        $courses = $this->courses();
        $selectedId = $this->courseId(Request::query('course_id', ''));

        if ($selectedId === 0 && $courses !== []) {
            $selectedId = (int) $courses[0]['id'];
        }

        $selectedCourse = null;
        foreach ($courses as $course) {
            if ((int) $course['id'] === $selectedId) {
                $selectedCourse = $course;
                break;
            }
        }

        return $this->privateResponse($this->view('admin.seo.index', [
            'seo'          => $this->seo(__('admin.seo.title'), __('admin.seo.lead')),
            'courses'      => $courses,
            'selectedId'   => $selectedCourse !== null ? $selectedId : 0,
            'selectedCourse' => $selectedCourse,
            'override'     => Seo::courseOverride($selectedCourse !== null ? $selectedId : 0),
            'site'         => [
                'default_title'       => (string) setting('seo.default_title', ''),
                'default_description' => (string) setting('seo.default_description', ''),
                'og_image'            => (string) setting('seo.og_image', ''),
                'effective_title'     => Seo::defaultTitle(),
                'effective_description' => Seo::defaultDescription(),
            ],
            'flash'        => flash_get(),
            'bodyClass'    => 'page-admin page-admin-seo',
        ]));
    }

    public function saveSite(): Response
    {
        $result = Seo::saveSiteSettings([
            'default_title'       => Request::post('default_title', ''),
            'default_description' => Request::post('default_description', ''),
            'og_image'            => Request::post('og_image', ''),
        ]);

        if (($result['ok'] ?? false) !== true) {
            $errors = (array) ($result['errors'] ?? []);
            $first = (string) (reset($errors) ?: 'too_long');
            flash_set('error', 'admin.seo.errors.' . $first);
        } else {
            flash_set('success', 'admin.seo.flash.saved');
        }

        return $this->redirect(url('admin/seo'));
    }

    public function saveCourse(): Response
    {
        $courseId = $this->courseId(Request::post('course_id', ''));
        $exists = $courseId > 0
            && Database::fetch('SELECT id FROM nv_courses WHERE id = ? LIMIT 1', [$courseId]) !== null;

        if (!$exists) {
            flash_set('error', 'admin.seo.errors.not_found');
            return $this->redirect(url('admin/seo'));
        }

        $result = Seo::saveCourseSeo($courseId, [
            'title'       => Request::post('title', ''),
            'description' => Request::post('description', ''),
            'noindex'     => Request::post('noindex', '0'),
        ]);

        if (($result['ok'] ?? false) !== true) {
            $errors = (array) ($result['errors'] ?? []);
            $first = (string) (reset($errors) ?: 'too_long');
            flash_set('error', 'admin.seo.errors.' . $first);
        } else {
            flash_set('success', 'admin.seo.flash.course_saved');
        }

        return $this->redirect(url('admin/seo') . '?course_id=' . $courseId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function courses(): array
    {
        try {
            return Database::fetchAll(
                'SELECT id, title_ar, slug, status FROM nv_courses ORDER BY id DESC LIMIT 200'
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    private function courseId(mixed $raw): int
    {
        $value = is_scalar($raw) ? trim((string) $raw) : '';

        if (preg_match('/^\d{1,10}$/', $value) !== 1) {
            return 0;
        }

        return max(0, (int) $value);
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
