<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Translation loader. Language files live in /lang and return nested arrays.
 * Missing keys fall back to the default locale, then to the key itself.
 */
final class Lang
{
    /** @var array<string, array<string, mixed>> */
    private static array $loaded = [];

    public static function load(string $locale): void
    {
        if (isset(self::$loaded[$locale])) {
            return;
        }

        $file = NV_BASE_PATH . '/lang/' . basename($locale) . '.php';
        self::$loaded[$locale] = is_file($file) ? (array) require $file : [];
    }

    /**
     * @return mixed
     */
    public static function get(string $key, ?string $locale = null)
    {
        $locale = $locale ?? Locale::current();
        self::load($locale);

        $value = self::$loaded[$locale];
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                if ($locale !== Locale::default()) {
                    return self::get($key, Locale::default());
                }

                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * @param array<string, string|int> $replace
     */
    public static function line(string $key, array $replace = [], ?string $locale = null): string
    {
        $line = self::get($key, $locale);

        if (!is_string($line)) {
            return $key;
        }

        $map = [];

        foreach ($replace as $search => $value) {
            $map[':' . $search] = (string) $value;
        }

        // strtr() matches the longest key first, so ":to" can never consume
        // the prefix of ":total" (which previously produced "1tal").
        return $map === [] ? $line : strtr($line, $map);
    }

    /**
     * @return array<int|string, mixed>
     */
    public static function array(string $key, ?string $locale = null): array
    {
        $value = self::get($key, $locale);

        return is_array($value) ? $value : [];
    }
}
