<?php

declare(strict_types=1);

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Lang;
use App\Core\Locale;
use App\Core\Request;
use App\Core\Settings;

if (!function_exists('config')) {
    /**
     * @param mixed $default
     * @return mixed
     */
    function config(string $key, $default = null)
    {
        return Config::get($key, $default);
    }
}

if (!function_exists('e')) {
    /**
     * Escape any value for HTML output.
     *
     * @param mixed $value
     */
    function e($value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('__')) {
    /**
     * Translate a dot-notation key for the active locale.
     *
     * @param array<string, string|int> $replace
     */
    function __(string $key, array $replace = []): string
    {
        return Lang::line($key, $replace);
    }
}

if (!function_exists('lang_array')) {
    /**
     * @return array<int|string, mixed>
     */
    function lang_array(string $key): array
    {
        return Lang::array($key);
    }
}

if (!function_exists('setting')) {
    /**
     * @param mixed $default
     * @return mixed
     */
    function setting(string $key, $default = null)
    {
        return Settings::get($key, $default);
    }
}

if (!function_exists('locale')) {
    function locale(): string
    {
        return Locale::current();
    }
}

if (!function_exists('text_dir')) {
    function text_dir(): string
    {
        return Locale::dir();
    }
}

if (!function_exists('is_rtl')) {
    function is_rtl(): bool
    {
        return Locale::isRtl();
    }
}

if (!function_exists('base_url')) {
    function base_url(): string
    {
        return Request::baseUrl();
    }
}

if (!function_exists('url')) {
    /**
     * Locale-aware URL builder: url('courses') => /base/ar/courses
     */
    function url(string $path = '', ?string $locale = null): string
    {
        $locale = $locale ?? Locale::current();
        $path   = ltrim($path, '/');

        return base_url() . '/' . $locale . ($path === '' ? '' : '/' . $path);
    }
}

if (!function_exists('switch_locale_url')) {
    /**
     * URL of the current page in another locale, preserving the query string.
     */
    function switch_locale_url(string $locale): string
    {
        // Error pages rendered during a POST/PUT/DELETE cannot link back to the
        // same path (it is not a GET route), so fall back to the locale home.
        if (!in_array(Request::method(), ['GET', 'HEAD'], true)) {
            return base_url() . '/' . $locale;
        }

        [, $rest] = Locale::split(Request::path());
        $rest     = '/' . ltrim($rest, '/');
        $target   = $rest === '/' ? '/' . $locale : '/' . $locale . $rest;
        $query    = (string) ($_SERVER['QUERY_STRING'] ?? '');

        return base_url() . $target . ($query !== '' ? '?' . $query : '');
    }
}

if (!function_exists('flash_set')) {
    /**
     * Store a one-request flash message (translation key + replacements).
     *
     * @param array<string, string|int> $replace
     */
    function flash_set(string $type, string $key, array $replace = []): void
    {
        $_SESSION['_flash'] = [
            'type'    => $type,
            'key'     => $key,
            'replace' => $replace,
        ];
    }
}

if (!function_exists('flash_get')) {
    /**
     * @return array{type: string, key: string, replace: array<string, string|int>}|null
     */
    function flash_get(): ?array
    {
        $flash = $_SESSION['_flash'] ?? null;
        unset($_SESSION['_flash']);

        if (!is_array($flash) || !isset($flash['type'], $flash['key'])) {
            return null;
        }

        return [
            'type'    => (string) $flash['type'],
            'key'     => (string) $flash['key'],
            'replace' => is_array($flash['replace'] ?? null) ? $flash['replace'] : [],
        ];
    }
}

if (!function_exists('safe_next_path')) {
    /**
     * Accept only same-site, locale-prefixed paths for post-login redirects.
     */
    function safe_next_path(?string $path): ?string
    {
        $path = trim((string) $path);

        if ($path === '' || strlen($path) > 2048) {
            return null;
        }

        if ($path[0] !== '/' || substr($path, 0, 2) === '//') {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $path) === 1 || stripos($path, '%5c') !== false) {
            return null;
        }

        $pathOnly = parse_url($path, PHP_URL_PATH);
        if (!is_string($pathOnly)) {
            return null;
        }

        [$locale] = Locale::split($pathOnly);

        return $locale === null ? null : $path;
    }
}

if (!function_exists('asset')) {
    /**
     * Versioned asset URL (cache busting on every release).
     */
    function asset(string $path): string
    {
        $version = (string) config('app.version', '1');
        $relative = ltrim($path, '/');
        $absolute = NV_BASE_PATH . '/' . $relative;

        // Cache-bust per file so UI fixes reach browsers even when the
        // application version stays pinned. Missing files keep the app version.
        if (is_file($absolute)) {
            $version .= '-' . (string) filemtime($absolute);
        }

        return base_url() . '/' . $relative . '?v=' . rawurlencode($version);
    }
}

if (!function_exists('page_url')) {
    function page_url(): string
    {
        return base_url() . Request::path();
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        return Csrf::token();
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        return '<input type="hidden" name="' . e((string) config('security.csrf_field', '_token'))
            . '" value="' . e(csrf_token()) . '">';
    }
}

if (!function_exists('csp_nonce')) {
    /**
     * Per-request CSP nonce, generated once and reused in headers and markup.
     */
    function csp_nonce(): string
    {
        static $nonce = null;

        if ($nonce === null) {
            $nonce = base64_encode(random_bytes(18));
        }

        return $nonce;
    }
}

if (!function_exists('is_dev')) {
    function is_dev(): bool
    {
        return config('app.env') === 'local' || (bool) config('app.debug');
    }
}

if (!function_exists('is_installed')) {
    function is_installed(): bool
    {
        return is_file(NV_BASE_PATH . '/config/config.local.php')
            && is_file(NV_BASE_PATH . '/install.lock');
    }
}

if (!function_exists('version')) {
    function version(): string
    {
        return (string) config('app.version', '0.0.0');
    }
}

if (!function_exists('format_bytes')) {
    function format_bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $power = min($power, count($units) - 1);

        return round($bytes / (1024 ** $power), 2) . ' ' . $units[$power];
    }
}

if (!function_exists('ini_bytes')) {
    function ini_bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }

        $unit = strtolower((string) substr($value, -1));
        $number = (int) $value;

        switch ($unit) {
            case 'g':
                $number *= 1024;
                // no break
            case 'm':
                $number *= 1024;
                // no break
            case 'k':
                $number *= 1024;
        }

        return $number;
    }
}

if (!function_exists('icon')) {
    /**
     * Inline SVG icon set (stroke = currentColor, no external icon font).
     */
    function icon(string $name, string $class = ''): string
    {
        $paths = [
            'sun'        => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>',
            'moon'       => '<path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5 8.5 8.5 0 1 0 20.5 14.2Z"/>',
            'globe'      => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/>',
            'check'      => '<path d="M20 6 9 17l-5-5"/>',
            'arrow-down' => '<path d="M12 5v14M6 13l6 6 6-6"/>',
            'arrow-up-right' => '<path d="M7 17 17 7M8 7h9v9"/>',
            'code'       => '<path d="m16 18 6-6-6-6M8 6l-6 6 6 6"/>',
            'layers'     => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/><path d="m3 17 9 5 9-5"/>',
            'spark'      => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M5.6 5.6l2.8 2.8M15.6 15.6l2.8 2.8M5.6 18.4l2.8-2.8M15.6 8.4l2.8-2.8"/>',
            'shield'     => '<path d="M12 3 4.5 6v6c0 4.2 3.2 7.6 7.5 9 4.3-1.4 7.5-4.8 7.5-9V6L12 3Z"/><path d="m9 12 2 2 4-4"/>',
            'award'      => '<circle cx="12" cy="9" r="5.5"/><path d="m8.5 13.5-1.5 7 5-3 5 3-1.5-7"/>',
            'users'      => '<path d="M16 20v-1.5a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4V20"/><circle cx="9.5" cy="7.5" r="3.5"/><path d="M21 20v-1.5a4 4 0 0 0-3-3.87M16.5 4.13a4 4 0 0 1 0 7.75"/>',
            'terminal'   => '<rect x="3" y="4" width="18" height="16" rx="2.5"/><path d="m7 9 3 3-3 3M13 15h4"/>',
            'database'   => '<ellipse cx="12" cy="5.5" rx="8" ry="3"/><path d="M4 5.5v6c0 1.66 3.58 3 8 3s8-1.34 8-3v-6"/><path d="M4 11.5v6c0 1.66 3.58 3 8 3s8-1.34 8-3v-6"/>',
            'lock'       => '<rect x="4.5" y="10" width="15" height="10.5" rx="2.5"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
            'play'       => '<path d="M8.5 5.5v13L19 12 8.5 5.5Z"/>',
            'pause'      => '<rect x="7" y="5" width="3.4" height="14" rx="1"/><rect x="13.6" y="5" width="3.4" height="14" rx="1"/>',
            'volume'     => '<path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5H4Z"/><path d="M16 9.2a4 4 0 0 1 0 5.6M18.5 6.7a7.5 7.5 0 0 1 0 10.6"/>',
            'volume-x'   => '<path d="M4 9.5v5h3.5L12 18.5v-13L7.5 9.5H4Z"/><path d="m16.5 9.5 4 5M20.5 9.5l-4 5"/>',
            'maximize'   => '<path d="M8 3H3v5M16 3h5v5M21 16v5h-5M3 16v5h5"/>',
            'minimize'   => '<path d="M8 3v5H3M16 3v5h5M21 16h-5v5M3 16h5v5"/>',
            'image'      => '<rect x="3" y="4.5" width="18" height="15" rx="2.5"/><circle cx="9" cy="10" r="1.5"/><path d="m21 15.5-4.5-4.5L7 20"/>',
            'chevron-left' => '<path d="m15 18-6-6 6-6"/>',
            'chevron-right' => '<path d="m9 18 6-6-6-6"/>',
            'arrow-left' => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
            'home'       => '<path d="m3 10.5 9-7 9 7V20a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 20v-9.5Z"/><path d="M9.5 21.5v-7h5v7"/>',
            'pen'        => '<path d="M4 20h4L19 9a2.8 2.8 0 0 0-4-4L4 16v4Z"/><path d="m13.5 6.5 4 4"/>',
            'chart'      => '<path d="M4 19.5h16"/><path d="M7 16V9M12 16V4.5M17 16v-4.5"/>',
            'bot'        => '<rect x="4.5" y="7.5" width="15" height="11" rx="3"/><path d="M12 3.5v4M8.5 12h.01M15.5 12h.01M9.5 15.5h5"/>',
            'briefcase'  => '<rect x="3.5" y="7.5" width="17" height="12" rx="2.5"/><path d="M9 7.5V6a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v1.5M3.5 12.5h17"/>',
            'target'     => '<circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="12" r="4.5"/><circle cx="12" cy="12" r="1"/>',
            'route'      => '<circle cx="6" cy="6" r="2.5"/><circle cx="18" cy="18" r="2.5"/><path d="M8.5 6H14a4 4 0 0 1 0 8H9a4 4 0 0 0 0 8h6.5"/>',
            'clock'      => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
            'credit-card' => '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19"/><path d="M6 15h4"/>',
            'wallet'     => '<path d="M3.5 7.5A2.5 2.5 0 0 1 6 5h11.5A2.5 2.5 0 0 1 20 7.5v9A2.5 2.5 0 0 1 17.5 19H6a2.5 2.5 0 0 1-2.5-2.5v-9Z"/><path d="M3.5 9h17M15.5 14h2"/>',
            'receipt'    => '<path d="M6 3.5h12V21l-2-1.5-2 1.5-2-1.5L10 21l-2-1.5L6 21V3.5Z"/><path d="M9.5 8h5M9.5 12h5M9.5 16h3"/>',
            'upload'     => '<path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v3a1.5 1.5 0 0 0 1.5 1.5h13A1.5 1.5 0 0 0 20 19v-3"/>',
            'filter'     => '<path d="M3.5 5h17l-6.5 8v6l-4 2v-8L3.5 5Z"/>',
            'search'     => '<circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/>',
            'x'          => '<path d="M6 6l12 12M18 6 6 18"/>',
            'grip'       => '<circle cx="9" cy="7" r="1"/><circle cx="15" cy="7" r="1"/><circle cx="9" cy="12" r="1"/><circle cx="15" cy="12" r="1"/><circle cx="9" cy="17" r="1"/><circle cx="15" cy="17" r="1"/>',
            'plus'       => '<path d="M12 5v14M5 12h14"/>',
            'chevron-up' => '<path d="m6 15 6-6 6 6"/>',
            'chevron-down' => '<path d="m6 9 6 6 6-6"/>',
            'pin'        => '<path d="M9 4h6l-1 6 4 4H6l4-4-1-6Z"/><path d="M12 14v7"/>',
            'trash'      => '<path d="M4 7h16M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2M6.5 7l1 13h9l1-13"/><path d="M10 11v5M14 11v5"/>',
            'bell'       => '<path d="M6 9a6 6 0 0 1 12 0c0 5 2 6 2 6H4s2-1 2-6Z"/><path d="M10 19a2 2 0 0 0 4 0"/>',
            'bookmark'   => '<path d="M6.5 3.5h11V21l-5.5-4-5.5 4V3.5Z"/>',
            'star'       => '<path d="m12 3.5 2.6 5.4 5.9.8-4.3 4.1 1.1 5.9-5.3-2.9-5.3 2.9 1.1-5.9L3.5 9.7l5.9-.8L12 3.5Z"/>',
            'message'    => '<path d="M4 5h16v11H9l-5 4V5Z"/><path d="M8 9h8M8 12h5"/>',
            'flag'       => '<path d="M5.5 21V4"/><path d="M5.5 4.5h11l-2 4 2 4h-11"/>',
            'flame'      => '<path d="M12 3s5 4.5 5 9a5 5 0 0 1-10 0c0-2 1-3.5 2.5-5 .5 1.5 1.5 2.5 2.5 3 0-2-.5-4 0-7Z"/>',
            'book'       => '<path d="M4 4.5A2.5 2.5 0 0 1 6.5 2H20v17.5H6.5A2.5 2.5 0 0 0 4 22V4.5Z"/><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/>',
            'x-circle'   => '<circle cx="12" cy="12" r="8.5"/><path d="m9 9 6 6M15 9l-6 6"/>',
            'list'       => '<path d="M8 6h13M8 12h13M8 18h13"/><path d="M3.5 6h.01M3.5 12h.01M3.5 18h.01"/>',
            'gauge'      => '<path d="M4 15a8 8 0 1 1 16 0"/><path d="m12 14 4-4"/><path d="M5 19h14"/>',
            'keyboard'   => '<rect x="3" y="6" width="18" height="12" rx="2.5"/><path d="M7 10h.01M11 10h.01M15 10h.01M7 14h.01M11 14h6"/>',
            'theater'    => '<rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="M8 5v14M16 5v14"/>',
            'focus'      => '<path d="M4 9V5.5A1.5 1.5 0 0 1 5.5 4H9M15 4h3.5A1.5 1.5 0 0 1 20 5.5V9M20 15v3.5a1.5 1.5 0 0 1-1.5 1.5H15M9 20H5.5A1.5 1.5 0 0 1 4 18.5V15"/><circle cx="12" cy="12" r="2.5"/>',
            'skip-forward' => '<path d="M5 5.5v13L15 12 5 5.5Z"/><path d="M18.5 5v14"/>',
            'rotate'     => '<path d="M4 10a8 8 0 1 1 2.3 6.3"/><path d="M4 4v6h6"/>',
        ];

        $body = $paths[$name] ?? $paths['spark'];
        $classes = trim('nv-icon ' . $class);

        return '<svg class="' . e($classes) . '" width="24" height="24" viewBox="0 0 24 24" fill="none" '
            . 'stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" '
            . 'aria-hidden="true" focusable="false">' . $body . '</svg>';
    }
}
