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
            'runtime'  => ['title' => 'بيئة التشغيل والإضافات', 'items' => self::runtime()],
            'database' => ['title' => 'قاعدة البيانات', 'items' => self::database()],
            'i18n'     => ['title' => 'اللغات والمسارات', 'items' => self::i18n()],
            'security' => ['title' => 'الأمان', 'items' => self::security()],
            'app'      => ['title' => 'التطبيق', 'items' => self::application()],
        ];
    }

    /**
     * @return array<int, array{label: string, value: string, status: string, note: string}>
     */
    private static function runtime(): array
    {
        $items = [];

        $items[] = self::item(
            'إصدار PHP',
            PHP_VERSION,
            version_compare(PHP_VERSION, '8.0.0', '>=') ? 'ok' : 'fail',
            'المستهدف: PHP 8.0 أو أحدث (متوافق مع استضافات 8.1 و8.2)'
        );

        $required = ['pdo_mysql', 'mbstring', 'openssl', 'json', 'session', 'fileinfo'];
        foreach ($required as $extension) {
            $loaded = extension_loaded($extension);
            $items[] = self::item('الإضافة: ' . $extension, $loaded ? 'مفعّلة' : 'غير مفعّلة', $loaded ? 'ok' : 'fail');
        }

        $optional = ['gd', 'curl', 'zip', 'intl'];
        foreach ($optional as $extension) {
            $loaded = extension_loaded($extension);
            $items[] = self::item(
                'الإضافة: ' . $extension,
                $loaded ? 'مفعّلة' : 'غير مفعّلة',
                $loaded ? 'ok' : 'warn',
                $extension === 'intl' ? 'غير مطلوبة: تُنسّق التواريخ العربية داخليًا' : 'موصى بها'
            );
        }

        if (function_exists('gd_info')) {
            $gd  = gd_info();
            $webp = !empty($gd['WebP Support']);
            $items[] = self::item('دعم GD لصيغة WebP', $webp ? 'مفعّل' : 'معطّل', $webp ? 'ok' : 'warn', 'مطلوبة لتحويل الصور');
        }

        $upload = (string) ini_get('upload_max_filesize');
        $post   = (string) ini_get('post_max_size');
        $items[] = self::item('upload_max_filesize', $upload, 'ok');
        $items[] = self::item('post_max_size', $post, 'ok', 'حجم الفيديوهات محدود بهذه القيم');
        $items[] = self::item('memory_limit', (string) ini_get('memory_limit'), 'ok');
        $items[] = self::item('max_execution_time', (string) ini_get('max_execution_time'), 'ok');

        $ffmpeg = MediaTool::ffmpeg();
        $version = $ffmpeg !== null ? MediaTool::version() : null;
        $items[] = self::item(
            'ffmpeg (اختياري)',
            $ffmpeg ?? 'غير موجود',
            $ffmpeg !== null ? 'ok' : 'warn',
            $version ?? 'تحويل WebM وصور الفيديو معطّل؛ MP4 وYouTube يعملان'
        );

        $items[] = self::item('الخادم', (string) ($_SERVER['SERVER_SOFTWARE'] ?? 'CLI'), 'ok');
        $items[] = self::item('المنطقة الزمنية', date_default_timezone_get(), 'ok');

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
            $items[] = self::item('الاتصال', 'متصل', 'ok');
            $items[] = self::item('إصدار الخادم', (string) $version, 'ok');
            $items[] = self::item('قاعدة البيانات', (string) Database::databaseName(), 'ok');

            $charsetRow = Database::fetch("SHOW VARIABLES LIKE 'character_set_database'");
            $charsetValue = is_array($charsetRow) ? (string) ($charsetRow['Value'] ?? '') : '';
            $items[] = self::item(
                'ترميز قاعدة البيانات',
                $charsetValue !== '' ? $charsetValue : 'غير معروف',
                $charsetValue === 'utf8mb4' ? 'ok' : 'warn'
            );

            $migrations = (int) Database::scalar('SELECT COUNT(*) FROM nv_schema_migrations');
            $latest     = Database::fetch('SELECT migration, ran_at FROM nv_schema_migrations ORDER BY id DESC LIMIT 1');
            $items[] = self::item(
                'الترحيلات المطبقة',
                (string) $migrations,
                $migrations > 0 ? 'ok' : 'fail',
                $latest !== null ? (string) $latest['migration'] . ' @ ' . (string) $latest['ran_at'] : ''
            );

            $settings = (int) Database::scalar('SELECT COUNT(*) FROM nv_settings');
            $items[] = self::item('صفوف الإعدادات', (string) $settings, $settings > 0 ? 'ok' : 'warn');

            $sqlMode = Database::scalar('SELECT @@sql_mode');
            $items[] = self::item('وضع SQL', (string) $sqlMode, 'ok');
        } catch (Throwable $exception) {
            $items[] = self::item('الاتصال', $exception->getMessage(), 'fail', 'تحقق من config/config.local.php وخادم MySQL');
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
        $items[] = self::item('اللغة الحالية', $current, 'ok');
        $items[] = self::item('اتجاه النص', Locale::dir(), 'ok');
        $items[] = self::item('اللغات المدعومة', 'العربية فقط', 'ok');

        $sample = (string) \App\Core\Lang::get('footer.tagline');
        $items[] = self::item(
            'ملف الترجمة: ar',
            $sample !== '' ? $sample : 'مفقودة',
            $sample !== '' ? 'ok' : 'fail',
            'lang/ar.php'
        );

        $items[] = self::item('اختبار فصل اللغة', '/en/courses → مرفوض (الإنجليزية غير مدعومة)', Locale::split('/en/courses') === [null, '/en/courses'] ? 'ok' : 'fail');
        $items[] = self::item('تحويل اللغة الافتراضية', '/' . Locale::default(), 'ok');

        return $items;
    }

    /**
     * @return array<int, array{label: string, value: string, status: string, note: string}>
     */
    private static function security(): array
    {
        $items = [];

        $token = \App\Core\Csrf::token();
        $items[] = self::item('رمز CSRF', strlen($token) . ' حرفًا', strlen($token) === 64 ? 'ok' : 'fail', '64 حرفًا ست عشريًا (256 بت)');
        $items[] = self::item('دورة التحقق من CSRF', \App\Core\Csrf::validate($token) ? 'صالح' : 'غير صالح', \App\Core\Csrf::validate($token) ? 'ok' : 'fail');

        if (PHP_SAPI !== 'cli') {
            $params = session_get_cookie_params();
            $items[] = self::item('كوكي الجلسة HttpOnly', !empty($params['httponly']) ? 'نعم' : 'لا', !empty($params['httponly']) ? 'ok' : 'fail');
            $items[] = self::item('كوكي الجلسة SameSite', (string) ($params['samesite'] ?? 'غير محدد'), ($params['samesite'] ?? '') === 'Lax' ? 'ok' : 'warn');
            $items[] = self::item('HTTPS', \App\Core\Request::isHttps() ? 'مفعّل' : 'معطّل', \App\Core\Request::isHttps() ? 'ok' : 'warn', 'التطوير المحلي عبر HTTP؛ يجب استخدام HTTPS في الإنتاج');

            $headers = implode("\n", headers_list());
            $items[] = self::item('ترويسة CSP', stripos($headers, 'Content-Security-Policy:') !== false ? 'مُرسَلة' : 'مفقودة', stripos($headers, 'Content-Security-Policy:') !== false ? 'ok' : 'fail');
            $items[] = self::item('ترويسة X-Frame-Options', stripos($headers, 'X-Frame-Options:') !== false ? 'مُرسَلة' : 'مفقودة', stripos($headers, 'X-Frame-Options:') !== false ? 'ok' : 'fail');
            $items[] = self::item('ترويسة nosniff', stripos($headers, 'X-Content-Type-Options:') !== false ? 'مُرسَلة' : 'مفقودة', stripos($headers, 'X-Content-Type-Options:') !== false ? 'ok' : 'fail');
        }

        if (defined('PASSWORD_ARGON2ID')) {
            $items[] = self::item('توفر Argon2id', 'نعم', 'ok', 'خوارزمية تجزئة كلمات المرور المفضلة');
        } elseif (defined('PASSWORD_BCRYPT')) {
            $items[] = self::item('تجزئة كلمات المرور', 'bcrypt', 'ok');
        } else {
            $items[] = self::item('تجزئة كلمات المرور', 'غير متاحة', 'fail');
        }

        $appKey = (string) Config::get('app.key', '');
        $items[] = self::item('مفتاح التطبيق', $appKey === '' ? 'مفقودة' : strlen($appKey) . ' حرفًا', strlen($appKey) >= 32 ? 'ok' : 'warn', 'يُنشئه المثبّت ويُخزَّن في config.local.php');

        $items[] = self::item('قفل التثبيت', is_file(NV_BASE_PATH . '/install.lock') ? 'موجود' : 'مفقودة', is_file(NV_BASE_PATH . '/install.lock') ? 'ok' : 'warn');
        $items[] = self::item('ملف المثبّت', is_file(NV_BASE_PATH . '/install.php') ? 'موجود' : 'محذوف', is_file(NV_BASE_PATH . '/install.php') ? 'warn' : 'ok', 'احذف install.php بعد التثبيت في موقع الإنتاج');

        return $items;
    }

    /**
     * @return array<int, array{label: string, value: string, status: string, note: string}>
     */
    private static function application(): array
    {
        $items = [];

        $items[] = self::item('البيئة', (string) Config::get('app.env'), Config::get('app.env') === 'local' ? 'warn' : 'ok');
        $items[] = self::item('وضع التصحيح', Config::get('app.debug') ? 'مفعّل' : 'متوقف', Config::get('app.debug') ? 'warn' : 'ok', 'اضبط debug=false في الإنتاج');
        $items[] = self::item('الإصدار', version(), 'ok');
        $items[] = self::item('الرابط الأساسي', base_url(), 'ok');
        $items[] = self::item('رابط الموقع المضبوط', (string) (Config::get('app.url') ?: 'يُكتشف تلقائيًا'), 'ok');
        $items[] = self::item('المدفوعات', Config::get('features.payments') ? 'مفعّل' : 'معطّل', 'ok', 'يمكن تفعيل الدفع اليدوي من الإعدادات');
        $items[] = self::item('طلبات تسجيل الزوار', Config::get('features.guest_enrollment_requests') ? 'مفعّل' : 'معطّل', 'ok');
        $items[] = self::item('صفوف الإعدادات المخزنة', (string) count(Settings::all()), 'ok');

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
                'قابل للكتابة: ' . $label,
                !$exists ? 'مفقودة' : ($writable ? 'ok' : 'غير قابل للكتابة'),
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
