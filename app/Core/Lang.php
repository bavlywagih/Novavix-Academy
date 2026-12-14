<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Arabic translation loader. Language data lives in /lang/ar.php and returns a
 * nested array. Missing keys return the key itself.
 */
final class Lang
{
    /** @var array<string, array<string, mixed>> */
    private static array $loaded = [];

    public static function load(string $locale = 'ar'): void
    {
        if (isset(self::$loaded['ar'])) {
            return;
        }

        $file = NV_BASE_PATH . '/lang/ar.php';
        self::$loaded['ar'] = is_file($file) ? (array) require $file : [];
    }

    /**
     * @return mixed
     */
    public static function get(string $key, ?string $locale = null)
    {
        self::load();

        $value = self::$loaded['ar'];
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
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
