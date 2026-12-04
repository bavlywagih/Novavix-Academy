<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Locale handling. The canonical URL always carries the locale prefix
 * (/ar/..., /en/...); a cookie only powers the redirect from "/".
 */
final class Locale
{
    private static string $current = '';

    /**
     * @return array<string, array{dir: string, label: string, short: string}>
     */
    public static function supported(): array
    {
        return (array) Config::get('locales.supported', ['ar' => ['dir' => 'rtl', 'label' => 'العربية', 'short' => 'AR']]);
    }

    public static function default(): string
    {
        $default = (string) Config::get('locales.default', 'ar');

        return isset(self::supported()[$default]) ? $default : array_key_first(self::supported());
    }

    public static function current(): string
    {
        return self::$current !== '' ? self::$current : self::default();
    }

    public static function set(string $locale): void
    {
        self::$current = isset(self::supported()[$locale]) ? $locale : self::default();
    }

    public static function dir(?string $locale = null): string
    {
        $locale = $locale ?? self::current();

        return self::supported()[$locale]['dir'] ?? 'rtl';
    }

    public static function isRtl(?string $locale = null): bool
    {
        return self::dir($locale) === 'rtl';
    }

    /**
     * Split "/en/courses/php" into ["en", "/courses/php"].
     * Returns [null, $uri] when no valid locale prefix exists.
     *
     * @return array{0: string|null, 1: string}
     */
    public static function split(string $uri): array
    {
        $uri = '/' . ltrim($uri, '/');
        $parts = explode('/', ltrim($uri, '/'));

        $first = $parts[0] ?? '';

        if ($first !== '' && isset(self::supported()[$first])) {
            array_shift($parts);
            $rest = '/' . implode('/', $parts);

            return [$first, $rest === '/' ? '/' : rtrim($rest, '/')];
        }

        return [null, $uri];
    }

    /**
     * Locale used for the "/" redirect: cookie preference, then default.
     */
    public static function preferred(): string
    {
        $cookie = $_COOKIE['nv_locale'] ?? null;

        if (is_string($cookie) && isset(self::supported()[$cookie])) {
            return $cookie;
        }

        return self::default();
    }

    public static function remember(string $locale): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        setcookie('nv_locale', $locale, [
            'expires'  => time() + 31536000,
            'path'     => '/',
            'secure'   => Request::isHttps(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }
}
