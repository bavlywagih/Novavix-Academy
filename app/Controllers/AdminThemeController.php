<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Services\Auth;
use App\Services\ThemeManager;
use DateTimeImmutable;
use Throwable;

/**
 * Phase 27 — admin theme manager (settings.manage only, CSRF on writes).
 * Schedule datetimes are interpreted in Africa/Cairo local time.
 */
final class AdminThemeController extends Controller
{
    public function index(): Response
    {
        if (!Auth::check()) {
            return $this->redirect(url('login'));
        }

        $supported = ThemeManager::supports();
        $themes = $supported ? ThemeManager::adminCatalog() : [];
        $current = $supported ? ThemeManager::current() : [
            'key' => 'base', 'source' => 'default', 'preview' => false, 'is_festive' => false,
            'title' => '', 'now' => '', 'timezone' => ThemeManager::TIMEZONE,
        ];

        return $this->privateResponse($this->view('admin.themes.index', [
            'seo'       => $this->seo(__('admin.themes.title'), __('admin.themes.lead')),
            'supported' => $supported,
            'themes'    => $themes,
            'current'   => $current,
            'flash'     => flash_get(),
            'bodyClass' => 'page-admin page-admin-themes',
        ]));
    }

    public function save(): Response
    {
        if (!Auth::check()) {
            return $this->redirect(url('login'));
        }
        if (!ThemeManager::supports()) {
            flash_set('error', 'admin.themes.errors.unavailable');
            return $this->redirect(url('admin/themes'));
        }

        $themeId = (int) Request::post('theme_id', 0);
        $title = trim((string) Request::post('title_ar', ''));
        $description = trim((string) Request::post('description_ar', ''));
        $isEnabled = (string) Request::post('is_enabled', '0') === '1';
        $startsRaw = trim((string) Request::post('starts_at', ''));
        $endsRaw = trim((string) Request::post('ends_at', ''));

        if ($themeId <= 0 || $title === '' || mb_strlen($title) > 120 || mb_strlen($description) > 300) {
            flash_set('error', 'admin.themes.errors.invalid');
            return $this->redirect(url('admin/themes'));
        }

        try {
            $row = Database::fetch('SELECT id, is_base FROM nv_themes WHERE id = ? LIMIT 1', [$themeId]);
        } catch (Throwable $exception) {
            $row = null;
        }
        if ($row === null) {
            flash_set('error', 'admin.themes.errors.not_found');
            return $this->redirect(url('admin/themes'));
        }

        $starts = self::parseLocal($startsRaw);
        $ends = self::parseLocal($endsRaw);
        if ($starts === false || $ends === false) {
            flash_set('error', 'admin.themes.errors.invalid_date');
            return $this->redirect(url('admin/themes'));
        }
        if ($starts !== null && $ends !== null && $ends < $starts) {
            flash_set('error', 'admin.themes.errors.invalid_range');
            return $this->redirect(url('admin/themes'));
        }

        $isBase = (int) $row['is_base'] === 1;
        if ($isBase) {
            // The base theme is always available, never scheduled.
            $isEnabled = true;
            $starts = null;
            $ends = null;
        }

        try {
            Database::execute(
                'UPDATE nv_themes
                 SET title_ar = ?, description_ar = ?, is_enabled = ?, starts_at = ?, ends_at = ?
                 WHERE id = ?',
                [$title, $description, $isEnabled ? 1 : 0, $starts, $ends, $themeId]
            );
        } catch (Throwable $exception) {
            flash_set('error', 'admin.themes.errors.save_failed');
            return $this->redirect(url('admin/themes'));
        }

        flash_set('success', 'admin.themes.flash.saved');
        return $this->redirect(url('admin/themes'));
    }

    public function activate(): Response
    {
        if (!Auth::check()) {
            return $this->redirect(url('login'));
        }
        if (!ThemeManager::supports()) {
            flash_set('error', 'admin.themes.errors.unavailable');
            return $this->redirect(url('admin/themes'));
        }
        $themeId = (int) Request::post('theme_id', 0);
        try {
            $row = Database::fetch('SELECT id, theme_key, is_base, is_enabled FROM nv_themes WHERE id = ? LIMIT 1', [$themeId]);
        } catch (Throwable $exception) {
            $row = null;
        }
        if ($row === null) {
            flash_set('error', 'admin.themes.errors.not_found');
            return $this->redirect(url('admin/themes'));
        }
        if ((int) $row['is_base'] === 1) {
            try {
                Settings::set('theme.active_key', '', 'string', 'theme', 'المظهر المفعّل');
            } catch (Throwable $exception) {
                flash_set('error', 'admin.themes.errors.save_failed');
                return $this->redirect(url('admin/themes'));
            }
            flash_set('success', 'admin.themes.flash.base_restored');
            return $this->redirect(url('admin/themes'));
        }
        if ((int) $row['is_enabled'] !== 1) {
            flash_set('error', 'admin.themes.errors.disabled_theme');
            return $this->redirect(url('admin/themes'));
        }
        try {
            Settings::set('theme.active_key', (string) $row['theme_key'], 'string', 'theme', 'المظهر المفعّل');
        } catch (Throwable $exception) {
            flash_set('error', 'admin.themes.errors.save_failed');
            return $this->redirect(url('admin/themes'));
        }
        flash_set('success', 'admin.themes.flash.activated');
        return $this->redirect(url('admin/themes'));
    }

    public function deactivate(): Response
    {
        if (!Auth::check()) {
            return $this->redirect(url('login'));
        }
        try {
            Settings::set('theme.active_key', '', 'string', 'theme', 'المظهر المفعّل');
        } catch (Throwable $exception) {
            flash_set('error', 'admin.themes.errors.save_failed');
            return $this->redirect(url('admin/themes'));
        }
        flash_set('success', 'admin.themes.flash.deactivated');
        return $this->redirect(url('admin/themes'));
    }

    /**
     * Accepts HTML datetime-local (Y-m-d\TH:i) or plain Y-m-d H:i[:s] in Cairo.
     * Empty => null. Invalid => false.
     *
     * @return string|null|false
     */
    private static function parseLocal(string $value)
    {
        if ($value === '') {
            return null;
        }
        $tz = ThemeManager::timezone();
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $value, $tz);
            if ($dt instanceof DateTimeImmutable) {
                $errors = DateTimeImmutable::getLastErrors();
                if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                    return $dt->format('Y-m-d H:i:s');
                }
            }
        }

        return false;
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
