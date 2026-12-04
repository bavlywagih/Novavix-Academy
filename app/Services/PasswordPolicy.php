<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;

/**
 * Shared password rules and hashing. Argon2id is used when available.
 */
final class PasswordPolicy
{
    public static function error(string $password): ?string
    {
        $min = max(8, (int) Config::get('security.password_min_length', 8));

        if (mb_strlen($password) < $min || mb_strlen($password) > 128) {
            return 'password';
        }

        if (preg_match('/\p{L}/u', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            return 'password';
        }

        return null;
    }

    public static function hash(string $password): string
    {
        $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $hash      = password_hash($password, $algorithm);

        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Password hashing failed.');
        }

        return $hash;
    }

    public static function needsRehash(string $hash): bool
    {
        $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;

        return password_needs_rehash($hash, $algorithm);
    }
}
