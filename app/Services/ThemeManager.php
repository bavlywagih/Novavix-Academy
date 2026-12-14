<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Phase 27 — site theme manager.
 *
 * The effective theme is resolved on the server in Africa/Cairo time:
 *   1. manual activation (theme.active_key) when the theme is enabled;
 *   2. scheduled window of an enabled theme (starts_at <= now <= ends_at);
 *   3. the default theme (theme.default_key / base).
 *
 * Administrators with settings.manage can preview any theme for their own
 * session only (?theme_preview=key). Preview never changes site-wide state.
 */
final class ThemeManager
{
    public const TIMEZONE = 'Africa/Cairo';

    /**
     * Frontend asset registry. New themes are added as rows in nv_themes and
     * optionally registered here to ship CSS/JS.
     *
     * @var array<string, array{css: string, js: string, festive: bool}>
     */
    private const ASSETS = [
        'newyear2027' => [
            'css'     => 'assets/css/theme-2027.css',
            'js'      => 'assets/js/theme-2027.js',
            'festive' => true,
        ],
    ];

    private static ?bool $supported = null;

    public static function supports(): bool
    {
        if (self::$supported === null) {
            try {
                self::$supported = Schema::hasTable('nv_themes');
            } catch (Throwable $exception) {
                self::$supported = false;
            }
        }

        return self::$supported;
    }

    public static function timezone(): DateTimeZone
    {
        return new DateTimeZone(self::TIMEZONE);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function catalog(): array
    {
        if (!self::supports()) {
            return [];
        }
        try {
            $rows = Database::fetchAll(
                'SELECT id, theme_key, title_ar, description_ar, is_base, is_enabled,
                        starts_at, ends_at, sort_order, updated_at
                 FROM nv_themes
                 ORDER BY sort_order ASC, id ASC'
            );
        } catch (Throwable $exception) {
            return [];
        }

        return array_map(static function (array $row): array {
            $key = (string) $row['theme_key'];
            $asset = self::ASSETS[$key] ?? null;

            return [
                'id'           => (int) $row['id'],
                'key'          => $key,
                'title'        => (string) $row['title_ar'],
                'description'  => (string) ($row['description_ar'] ?? ''),
                'is_base'      => (int) ($row['is_base'] ?? 0) === 1,
                'is_enabled'   => (int) ($row['is_enabled'] ?? 0) === 1,
                'starts_at'    => self::nullableString($row['starts_at'] ?? null),
                'ends_at'      => self::nullableString($row['ends_at'] ?? null),
                'sort_order'   => (int) ($row['sort_order'] ?? 0),
                'updated_at'   => self::nullableString($row['updated_at'] ?? null),
                'has_assets'   => $asset !== null,
                'css_url'      => $asset !== null ? asset($asset['css']) : '',
                'js_url'       => $asset !== null ? asset($asset['js']) : '',
            ];
        }, $rows);
    }

    /**
     * Resolve the effective theme for the current request, including preview.
     *
     * @return array<string, mixed>
     */
    public static function current(): array
    {
        $now = new DateTimeImmutable('now', self::timezone());
        $themes = self::catalog();
        $byKey = [];
        foreach ($themes as $theme) {
            $byKey[(string) $theme['key']] = $theme;
        }

        $previewKey = self::resolvePreviewRequest($byKey);
        if ($previewKey !== null) {
            $theme = $byKey[$previewKey];

            return self::result($theme, 'preview', $now, true);
        }

        $manualKey = '';
        try {
            $manualKey = trim((string) setting('theme.active_key', ''));
        } catch (Throwable $exception) {
            $manualKey = '';
        }
        if ($manualKey !== '' && isset($byKey[$manualKey]) && !empty($byKey[$manualKey]['is_enabled'])) {
            return self::result($byKey[$manualKey], 'manual', $now, false);
        }

        $nowStr = $now->format('Y-m-d H:i:s');
        $scheduled = null;
        foreach ($themes as $theme) {
            if (!empty($theme['is_base']) || empty($theme['is_enabled'])) {
                continue;
            }
            $starts = $theme['starts_at'];
            $ends = $theme['ends_at'];
            if ($starts !== null && $starts > $nowStr) {
                continue;
            }
            if ($ends !== null && $ends < $nowStr) {
                continue;
            }
            $scheduled = $theme;
            break;
        }
        if ($scheduled !== null) {
            return self::result($scheduled, 'scheduled', $now, false);
        }

        $defaultKey = 'base';
        try {
            $configured = trim((string) setting('theme.default_key', 'base'));
            if ($configured !== '' && isset($byKey[$configured]) && !empty($byKey[$configured]['is_enabled'])) {
                $defaultKey = $configured;
            }
        } catch (Throwable $exception) {
            // keep base
        }
        $default = $byKey[$defaultKey] ?? ($byKey['base'] ?? [
            'key' => 'base', 'title' => 'المظهر الأساسي', 'is_base' => true, 'is_enabled' => true,
            'css_url' => '', 'js_url' => '', 'has_assets' => false,
        ]);

        return self::result($default, 'default', $now, false);
    }

    /**
     * Catalogue rows with live evaluation status for the admin screen.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function adminCatalog(): array
    {
        $current = self::current();
        $themes = self::catalog();
        $now = new DateTimeImmutable('now', self::timezone());
        $nowStr = $now->format('Y-m-d H:i:s');

        foreach ($themes as &$theme) {
            $state = 'inactive';
            if (!empty($theme['is_base'])) {
                $state = !empty($theme['is_enabled']) ? 'base' : 'disabled';
            } elseif (empty($theme['is_enabled'])) {
                $state = 'disabled';
            } elseif ((string) $theme['key'] === (string) $current['key'] && $current['source'] === 'manual') {
                $state = 'active_manual';
            } elseif ((string) $theme['key'] === (string) $current['key'] && $current['source'] === 'scheduled') {
                $state = 'active_scheduled';
            } elseif (!empty($theme['starts_at']) && (string) $theme['starts_at'] > $nowStr) {
                $state = 'scheduled_future';
            } elseif (!empty($theme['ends_at']) && (string) $theme['ends_at'] < $nowStr) {
                $state = 'expired';
            }
            $theme['state'] = $state;
        }
        unset($theme);

        return $themes;
    }

    /**
     * @param array<string, array<string, mixed>> $byKey
     */
    private static function resolvePreviewRequest(array $byKey): ?string
    {
        try {
            if (!Auth::check() || !Auth::can('settings.manage')) {
                return null;
            }
        } catch (Throwable $exception) {
            return null;
        }

        $requested = isset($_GET['theme_preview']) && is_scalar($_GET['theme_preview'])
            ? strtolower(trim((string) $_GET['theme_preview']))
            : null;

        if ($requested !== null) {
            if ($requested === '' || $requested === 'off' || $requested === '0') {
                unset($_SESSION['theme_preview']);
            } elseif (preg_match('/^[a-z0-9_-]{1,50}$/', $requested) === 1 && isset($byKey[$requested])) {
                $_SESSION['theme_preview'] = $requested;
            }
        }

        $stored = isset($_SESSION['theme_preview']) && is_string($_SESSION['theme_preview'])
            ? (string) $_SESSION['theme_preview']
            : '';
        if ($stored !== '' && isset($byKey[$stored])) {
            // Stop previewing once the theme matches what is already live
            // only when explicitly exited; preview stays until exited.
            return $stored;
        }
        if ($stored !== '') {
            unset($_SESSION['theme_preview']);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $theme
     * @return array<string, mixed>
     */
    private static function result(array $theme, string $source, DateTimeImmutable $now, bool $preview): array
    {
        $key = (string) ($theme['key'] ?? 'base');
        $asset = self::ASSETS[$key] ?? null;

        return [
            'key'         => $key,
            'title'       => (string) ($theme['title'] ?? ''),
            'source'      => $source,
            'preview'     => $preview,
            'is_festive'  => $asset !== null && !empty($asset['festive']),
            'css_url'     => $asset !== null ? asset($asset['css']) : '',
            'js_url'      => $asset !== null ? asset($asset['js']) : '',
            'now'         => $now->format('Y-m-d H:i:s'),
            'timezone'    => self::TIMEZONE,
        ];
    }

    private static function nullableString($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
