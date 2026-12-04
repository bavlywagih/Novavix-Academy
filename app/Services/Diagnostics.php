<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Locale;
use App\Core\Settings;
use Throwable;

/**
 * Collects environment checks for the Phase 0 skeleton diagnostics page.
 * Read-only: no writes, no side effects.
 */
final class Diagnostics
{
    /**
     * @return array<string, array{title: string, items: array<int, array{label: string, value: string, status: string, note: string}>}>
     */
    public static function run(): array
    {
        return [
            'runtime'  => ['title' => 'Runtime & extensions', 'items' => self::runtime()],
            'database' => ['title' => 'Database', 'items' => self::database()],
            'i18n'     => ['title' => 'Locales & routing', 'items' => self::i18n()],
            'security' => ['title' => 'Security', 'items' => self::security()],
            'app'      => ['title' => 'Application', 'items' => self::application()],
        ];
    }

    /**
     * @return array<int, array{label: string, value: string, status: string, note: string}>
     */
    private static function runtime(): array
    {
        $items = [];

        $items[] = self::item(
            'PHP version',
            PHP_VERSION,
            version_compare(PHP_VERSION, '8.0.0', '>=') ? 'ok' : 'fail',
            'Target: PHP 8.0+ (compatible with 8.1/8.2 hosts)'
        );

        $required = ['pdo_mysql', 'mbstring', 'openssl', 'json', 'session', 'fileinfo'];
        foreach ($required as $extension) {
            $loaded = extension_loaded($extension);
            $items[] = self::item('Extension: ' . $extension, $loaded ? 'loaded' : 'missing', $loaded ? 'ok' : 'fail');
        }

        $optional = ['gd', 'curl', 'zip', 'intl'];
        foreach ($optional as $extension) {
            $loaded = extension_loaded($extension);
            $items[] = self::item(
                'Extension: ' . $extension,
                $loaded ? 'loaded' : 'missing',
                $loaded ? 'ok' : 'warn',
                $extension === 'intl' ? 'Not required: Arabic dates are formatted internally' : 'Recommended'
            );
        }

        if (function_exists('gd_info')) {
            $gd  = gd_info();
            $webp = !empty($gd['WebP Support']);
            $items[] = self::item('GD WebP support', $webp ? 'enabled' : 'disabled', $webp ? 'ok' : 'warn', 'Needed for image conversion in Phase 3');
        }

        $upload = (string) ini_get('upload_max_filesize');
        $post   = (string) ini_get('post_max_size');
        $items[] = self::item('upload_max_filesize', $upload, 'ok');
        $items[] = self::item('post_max_size', $post, 'ok', 'Videos are limited by these values');
        $items[] = self::item('memory_limit', (string) ini_get('memory_limit'), 'ok');
        $items[] = self::item('max_execution_time', (string) ini_get('max_execution_time'), 'ok');

        $ffmpeg = MediaTool::ffmpeg();
        $version = $ffmpeg !== null ? MediaTool::version() : null;
        $items[] = self::item(
            'ffmpeg (optional)',
            $ffmpeg ?? 'not found',
            $ffmpeg !== null ? 'ok' : 'warn',
            $version ?? 'WebM conversion and video posters disabled; MP4 and YouTube still work'
        );

        $items[] = self::item('Server', (string) ($_SERVER['SERVER_SOFTWARE'] ?? 'CLI'), 'ok');
        $items[] = self::item('Timezone', date_default_timezone_get(), 'ok');

        return $items;
    }

    /**
     * @return array<int, array{label: string, value: string, status: string, note: string}>
     */
    private static function database(): array
    {
        $items = [];

        try {
            $version = Database::serverVersion();
            $items[] = self::item('Connection', 'connected', 'ok');
            $items[] = self::item('Server version', (string) $version, 'ok');
            $items[] = self::item('Database', (string) Database::databaseName(), 'ok');

            $charsetRow = Database::fetch("SHOW VARIABLES LIKE 'character_set_database'");
            $charsetValue = is_array($charsetRow) ? (string) ($charsetRow['Value'] ?? '') : '';
            $items[] = self::item(
                'Database charset',
                $charsetValue !== '' ? $charsetValue : 'unknown',
                $charsetValue === 'utf8mb4' ? 'ok' : 'warn'
            );

            $migrations = (int) Database::scalar('SELECT COUNT(*) FROM nv_schema_migrations');
            $latest     = Database::fetch('SELECT migration, ran_at FROM nv_schema_migrations ORDER BY id DESC LIMIT 1');
            $items[] = self::item(
                'Applied migrations',
                (string) $migrations,
                $migrations > 0 ? 'ok' : 'fail',
                $latest !== null ? (string) $latest['migration'] . ' @ ' . (string) $latest['ran_at'] : ''
            );

            $settings = (int) Database::scalar('SELECT COUNT(*) FROM nv_settings');
            $items[] = self::item('Settings rows', (string) $settings, $settings > 0 ? 'ok' : 'warn');

            $sqlMode = Database::scalar('SELECT @@sql_mode');
            $items[] = self::item('SQL mode', (string) $sqlMode, 'ok');
        } catch (Throwable $exception) {
            $items[] = self::item('Connection', $exception->getMessage(), 'fail', 'Check config/config.local.php and MySQL');
        }

        return $items;
    }

    /**
     * @return array<int, array{label: string, value: string, status: string, note: string}>
     */
    private static function i18n(): array
    {
        $items = [];

        $current = Locale::current();
        $items[] = self::item('Current locale', $current, 'ok');
        $items[] = self::item('Text direction', Locale::dir($current), 'ok');
        $items[] = self::item('Supported locales', implode(', ', array_keys(Locale::supported())), 'ok');

        foreach (array_keys(Locale::supported()) as $code) {
            $sample = (string) \App\Core\Lang::get('footer.tagline', $code);
            $items[] = self::item(
                'Translation file: ' . $code,
                $sample !== '' ? $sample : 'missing',
                $sample !== '' ? 'ok' : 'fail',
                'lang/' . $code . '.php'
            );
        }

        $items[] = self::item('Locale split test', '/en/courses → [en, /courses]', Locale::split('/en/courses') === ['en', '/courses'] ? 'ok' : 'fail');
        $items[] = self::item('Default locale redirect', '/' . Locale::preferred(), 'ok');

        return $items;
    }

    /**
     * @return array<int, array{label: string, value: string, status: string, note: string}>
     */
    private static function security(): array
    {
        $items = [];

        $token = \App\Core\Csrf::token();
        $items[] = self::item('CSRF token', strlen($token) . ' chars', strlen($token) === 64 ? 'ok' : 'fail', '64 hex characters (256 bits)');
        $items[] = self::item('CSRF round-trip', \App\Core\Csrf::validate($token) ? 'valid' : 'invalid', \App\Core\Csrf::validate($token) ? 'ok' : 'fail');

        if (PHP_SAPI !== 'cli') {
            $params = session_get_cookie_params();
            $items[] = self::item('Session cookie HttpOnly', !empty($params['httponly']) ? 'yes' : 'no', !empty($params['httponly']) ? 'ok' : 'fail');
            $items[] = self::item('Session cookie SameSite', (string) ($params['samesite'] ?? 'unset'), ($params['samesite'] ?? '') === 'Lax' ? 'ok' : 'warn');
            $items[] = self::item('HTTPS', \App\Core\Request::isHttps() ? 'enabled' : 'disabled', \App\Core\Request::isHttps() ? 'ok' : 'warn', 'Local development is HTTP; production must be HTTPS');

            $headers = implode("\n", headers_list());
            $items[] = self::item('CSP header', stripos($headers, 'Content-Security-Policy:') !== false ? 'sent' : 'missing', stripos($headers, 'Content-Security-Policy:') !== false ? 'ok' : 'fail');
            $items[] = self::item('X-Frame-Options', stripos($headers, 'X-Frame-Options:') !== false ? 'sent' : 'missing', stripos($headers, 'X-Frame-Options:') !== false ? 'ok' : 'fail');
            $items[] = self::item('nosniff header', stripos($headers, 'X-Content-Type-Options:') !== false ? 'sent' : 'missing', stripos($headers, 'X-Content-Type-Options:') !== false ? 'ok' : 'fail');
        }

        if (defined('PASSWORD_ARGON2ID')) {
            $items[] = self::item('Argon2id available', 'yes', 'ok', 'Preferred password hashing algorithm');
        } elseif (defined('PASSWORD_BCRYPT')) {
            $items[] = self::item('Password hashing', 'bcrypt', 'ok');
        } else {
            $items[] = self::item('Password hashing', 'unavailable', 'fail');
        }

        $appKey = (string) Config::get('app.key', '');
        $items[] = self::item('Application key', $appKey === '' ? 'missing' : strlen($appKey) . ' chars', strlen($appKey) >= 32 ? 'ok' : 'warn', 'Generated by the installer; stored in config.local.php');

        $items[] = self::item('Install lock', is_file(NV_BASE_PATH . '/install.lock') ? 'present' : 'missing', is_file(NV_BASE_PATH . '/install.lock') ? 'ok' : 'warn');
        $items[] = self::item('Installer file', is_file(NV_BASE_PATH . '/install.php') ? 'present' : 'removed', is_file(NV_BASE_PATH . '/install.php') ? 'warn' : 'ok', 'Delete install.php after setup for a production site');

        return $items;
    }

    /**
     * @return array<int, array{label: string, value: string, status: string, note: string}>
     */
    private static function application(): array
    {
        $items = [];

        $items[] = self::item('Environment', (string) Config::get('app.env'), Config::get('app.env') === 'local' ? 'warn' : 'ok');
        $items[] = self::item('Debug mode', Config::get('app.debug') ? 'on' : 'off', Config::get('app.debug') ? 'warn' : 'ok', 'Set debug=false in production');
        $items[] = self::item('Version', version(), 'ok');
        $items[] = self::item('Base URL', base_url(), 'ok');
        $items[] = self::item('Configured site URL', (string) (Config::get('app.url') ?: 'auto-detected'), 'ok');
        $items[] = self::item('Payments', Config::get('features.payments') ? 'enabled' : 'disabled', 'ok', 'Manual payments can be enabled from settings');
        $items[] = self::item('Guest enrollment requests', Config::get('features.guest_enrollment_requests') ? 'enabled' : 'disabled', 'ok');
        $items[] = self::item('Settings cached rows', (string) count(Settings::all()), 'ok');

        $paths = [
            'storage/logs'     => NV_BASE_PATH . '/storage/logs',
            'storage/cache'    => NV_BASE_PATH . '/storage/cache',
            'storage/temp'     => NV_BASE_PATH . '/storage/temp',
            'storage/private'  => NV_BASE_PATH . '/storage/private',
            'storage/backups'  => NV_BASE_PATH . '/storage/backups',
            'uploads/images'   => NV_BASE_PATH . '/uploads/images',
            'uploads/videos'   => NV_BASE_PATH . '/uploads/videos',
            'uploads/avatars'  => NV_BASE_PATH . '/uploads/avatars',
        ];

        foreach ($paths as $label => $path) {
            $exists   = is_dir($path);
            $writable = $exists && is_writable($path);
            $items[] = self::item(
                'Writable: ' . $label,
                !$exists ? 'missing' : ($writable ? 'ok' : 'not writable'),
                $writable ? 'ok' : 'fail'
            );
        }

        return $items;
    }

    /**
     * @return array{label: string, value: string, status: string, note: string}
     */
    private static function item(string $label, string $value, string $status, string $note = ''): array
    {
        return [
            'label'  => $label,
            'value'  => $value,
            'status' => $status,
            'note'   => $note,
        ];
    }
}
