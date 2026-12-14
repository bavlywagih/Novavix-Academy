<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Arabic-only locale handling. Public URLs are always prefixed with /ar;
 * legacy /en prefixes are redirected by the front controller before dispatch.
 */
final class Locale
{
    /**
     * @return array<string, array{dir: string, label: string, short: string}>
     */
    public static function supported(): array
    {
        return [
            'ar' => ['dir' => 'rtl', 'label' => 'العربية', 'short' => 'AR'],
        ];
    }

    public static function default(): string
    {
        return 'ar';
    }

    public static function current(): string
    {
        return 'ar';
    }

    /**
     * Kept for bootstrap/test compatibility; Arabic is the only valid value.
     */
    public static function set(string $locale): void
    {
        // Arabic-only: there is no locale state to switch.
    }

    public static function dir(): string
    {
        return 'rtl';
    }

    /**
     * Split "/ar/courses/php" into ["ar", "/courses/php"].
     * Returns [null, $uri] for unprefixed paths and legacy /en paths.
     *
     * @return array{0: string|null, 1: string}
     */
    public static function split(string $uri): array
    {
        $uri = '/' . ltrim($uri, '/');
        $parts = explode('/', ltrim($uri, '/'));

        if (($parts[0] ?? '') === 'ar') {
            array_shift($parts);
            $rest = '/' . implode('/', $parts);

            return ['ar', $rest === '/' ? '/' : rtrim($rest, '/')];
        }

        return [null, $uri];
    }
}
