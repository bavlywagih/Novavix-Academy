<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Per-session CSRF token. Rotated after privilege changes (login, logout,
 * password reset) by calling regenerate().
 */
final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['_csrf'];
    }

    public static function validate(?string $token): bool
    {
        if (!is_string($token) || $token === '' || empty($_SESSION['_csrf'])) {
            return false;
        }

        return hash_equals((string) $_SESSION['_csrf'], $token);
    }

    public static function requestToken(): ?string
    {
        $field = (string) Config::get('security.csrf_field', '_token');

        $token = $_POST[$field] ?? null;
        if ($token === null) {
            $token = Request::header((string) Config::get('security.csrf_header', 'X-CSRF-Token'));
        }

        return is_string($token) ? $token : null;
    }

    public static function check(): bool
    {
        return self::validate(self::requestToken());
    }

    public static function regenerate(): void
    {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
}
