<?php

declare(strict_types=1);

namespace App\Core;

use Throwable;

/**
 * Key/value site settings stored in nv_settings. Values are cached per request
 * and degrade gracefully to an empty set before the database is installed.
 */
final class Settings
{
    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $rows = [];
        try {
            $rows = Database::fetchAll(
                'SELECT setting_key, setting_value, setting_type FROM nv_settings'
            );
        } catch (Throwable $exception) {
            // Database not installed yet — fall back to defaults silently.
            return self::$cache = [];
        }

        $settings = [];
        foreach ($rows as $row) {
            $settings[(string) $row['setting_key']] = self::cast(
                (string) $row['setting_value'],
                (string) $row['setting_type']
            );
        }

        return self::$cache = $settings;
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        $all = self::all();

        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * @return mixed
     */
    private static function cast(string $value, string $type)
    {
        switch ($type) {
            case 'int':
                return (int) $value;
            case 'bool':
                return $value === '1' || strtolower($value) === 'true';
            case 'json':
                $decoded = json_decode($value, true);

                return $decoded === null ? [] : $decoded;
            default:
                return $value;
        }
    }
}
