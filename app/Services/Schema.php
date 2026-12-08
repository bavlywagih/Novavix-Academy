<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Read-only capability checks for optional schema.
 *
 * The local runtime database is intentionally held at the last approved
 * migration, while newer features are developed against the isolated test
 * database. Controllers and services must therefore be able to answer whether
 * a table or column exists instead of assuming it does and turning every page
 * that touches it into a 500.
 *
 * Results are cached per request. This class never writes and never exposes
 * schema details to end users.
 */
final class Schema
{
    /** @var array<string, bool> */
    private static array $tables = [];

    /** @var array<string, bool> */
    private static array $columns = [];

    public static function hasTable(string $table): bool
    {
        if ($table === '') {
            return false;
        }

        if (array_key_exists($table, self::$tables)) {
            return self::$tables[$table];
        }

        $found = Database::scalar(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );

        return self::$tables[$table] = (int) $found > 0;
    }

    public static function hasColumn(string $table, string $column): bool
    {
        if ($table === '' || $column === '') {
            return false;
        }

        $key = $table . '.' . $column;

        if (array_key_exists($key, self::$columns)) {
            return self::$columns[$key];
        }

        $found = Database::scalar(
            'SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column]
        );

        return self::$columns[$key] = (int) $found > 0;
    }

    public static function hasAnyTable(string ...$tables): bool
    {
        foreach ($tables as $table) {
            if (!self::hasTable($table)) {
                return false;
            }
        }

        return $tables !== [];
    }

    /**
     * Invalidate cached answers. Used by tests that toggle fixtures; runtime
     * requests never need it because the schema cannot change mid-request.
     */
    public static function reset(): void
    {
        self::$tables = [];
        self::$columns = [];
    }
}
