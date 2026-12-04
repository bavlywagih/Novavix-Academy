<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use PDOException;

/**
 * Maps verified Google identities onto local accounts.
 *
 * Rules:
 *   - a Google subject always resolves to the same local user;
 *   - a new Google user is created with the student role only;
 *   - an existing local email is never auto-linked (the user must sign in
 *     with their password first and link Google from the account page);
 *   - one local user links each provider at most once.
 */
final class GoogleAccount
{
    private const PROVIDER = 'google';

    /**
     * @param array<string, mixed> $identity Verified identity from GoogleIdToken.
     * @return array{ok: true, user_id: int, created: bool}|array{ok: false, reason: string}
     */
    public static function signIn(array $identity): array
    {
        $subject = self::subject($identity);
        $email = self::email($identity);

        if ($subject === null || $email === null) {
            return ['ok' => false, 'reason' => 'identity'];
        }

        $link = self::findBySubject($subject);
        if ($link !== null) {
            $user = Database::fetch('SELECT id, status FROM nv_users WHERE id = ?', [(int) $link['user_id']]);
            if ($user === null || (string) $user['status'] !== 'active') {
                return ['ok' => false, 'reason' => 'suspended'];
            }

            Database::execute(
                'UPDATE nv_oauth_identities
                 SET email = ?, email_verified = 1, last_login_at = NOW()
                 WHERE id = ?',
                [$email, (int) $link['id']]
            );

            return ['ok' => true, 'user_id' => (int) $user['id'], 'created' => false];
        }

        if (Database::fetch('SELECT id FROM nv_users WHERE email = ?', [$email]) !== null) {
            return ['ok' => false, 'reason' => 'email_exists'];
        }

        $ip      = Request::ip();
        $max     = max(1, (int) Config::get('security.registration_max_attempts', 10));
        $minutes = max(1, (int) Config::get('security.registration_window_minutes', 60));

        if (!RateLimiter::hit('google_register', '', $ip, 0, $max, $minutes)) {
            return ['ok' => false, 'reason' => 'rate_limited'];
        }

        $roleId = (int) Database::scalar('SELECT id FROM nv_roles WHERE name = ?', ['student']);
        if ($roleId <= 0) {
            return ['ok' => false, 'reason' => 'generic'];
        }

        $names = self::names($identity);

        try {
            return Database::transaction(static function ($pdo) use ($roleId, $email, $names, $subject, $identity): array {
                // Re-check inside the transaction to close the race window.
                $check = $pdo->prepare('SELECT id FROM nv_users WHERE email = ? FOR UPDATE');
                $check->execute([$email]);
                if ($check->fetchColumn() !== false) {
                    return ['ok' => false, 'reason' => 'email_exists'];
                }

                // A Google-created account gets a random unknown password. The
                // user can set a real password later through password reset.
                $insertUser = $pdo->prepare(
                    'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $insertUser->execute([
                    $roleId,
                    $names[0],
                    $names[1],
                    $email,
                    PasswordPolicy::hash(bin2hex(random_bytes(32))),
                    'active',
                ]);

                $userId = (int) $pdo->lastInsertId();

                $insertLink = $pdo->prepare(
                    'INSERT INTO nv_oauth_identities
                        (user_id, provider, provider_subject, email, email_verified, linked_at, last_login_at)
                     VALUES (?, ?, ?, ?, 1, NOW(), NOW())'
                );
                $insertLink->execute([$userId, self::PROVIDER, $subject, $email]);

                return ['ok' => true, 'user_id' => $userId, 'created' => true];
            });
        } catch (PDOException $exception) {
            $target = self::duplicateTarget($exception);

            if ($target === 'provider_subject') {
                // Another request created the same identity concurrently.
                $existing = self::findBySubject($subject);
                if ($existing !== null) {
                    $user = Database::fetch('SELECT id, status FROM nv_users WHERE id = ?', [(int) $existing['user_id']]);
                    if ($user !== null && (string) $user['status'] === 'active') {
                        return ['ok' => true, 'user_id' => (int) $user['id'], 'created' => false];
                    }
                }

                return ['ok' => false, 'reason' => 'identity_taken'];
            }

            if ($target === 'email') {
                return ['ok' => false, 'reason' => 'email_exists'];
            }

            throw $exception;
        }
    }

    /**
     * Link Google to the currently authenticated local account.
     *
     * @param array<string, mixed> $identity
     * @return array{ok: true, already: bool}|array{ok: false, reason: string}
     */
    public static function link(int $userId, array $identity): array
    {
        $subject = self::subject($identity);
        $email = self::email($identity);

        if ($subject === null || $email === null || $userId <= 0) {
            return ['ok' => false, 'reason' => 'identity'];
        }

        $user = Database::fetch('SELECT id, status FROM nv_users WHERE id = ?', [$userId]);
        if ($user === null || (string) $user['status'] !== 'active') {
            return ['ok' => false, 'reason' => 'user_missing'];
        }

        $current = Database::fetch(
            'SELECT id, provider_subject FROM nv_oauth_identities WHERE user_id = ? AND provider = ?',
            [$userId, self::PROVIDER]
        );

        if ($current !== null) {
            if (hash_equals((string) $current['provider_subject'], $subject)) {
                return ['ok' => true, 'already' => true];
            }

            return ['ok' => false, 'reason' => 'already_linked'];
        }

        $other = self::findBySubject($subject);
        if ($other !== null) {
            if ((int) $other['user_id'] === $userId) {
                return ['ok' => true, 'already' => true];
            }

            return ['ok' => false, 'reason' => 'identity_taken'];
        }

        try {
            Database::execute(
                'INSERT INTO nv_oauth_identities
                    (user_id, provider, provider_subject, email, email_verified, linked_at)
                 VALUES (?, ?, ?, ?, 1, NOW())',
                [$userId, self::PROVIDER, $subject, $email]
            );
        } catch (PDOException $exception) {
            if (self::duplicateTarget($exception) !== null) {
                return ['ok' => false, 'reason' => 'identity_taken'];
            }

            throw $exception;
        }

        return ['ok' => true, 'already' => false];
    }

    /**
     * @return array{ok: true}|array{ok: false, reason: string}
     */
    public static function unlink(int $userId, string $currentPassword): array
    {
        $link = self::forUser($userId);
        if ($link === null) {
            return ['ok' => false, 'reason' => 'not_linked'];
        }

        $row = Database::fetch('SELECT password_hash FROM nv_users WHERE id = ?', [$userId]);
        if ($row === null || !password_verify($currentPassword, (string) $row['password_hash'])) {
            return ['ok' => false, 'reason' => 'password'];
        }

        Database::execute(
            'DELETE FROM nv_oauth_identities WHERE user_id = ? AND provider = ?',
            [$userId, self::PROVIDER]
        );

        return ['ok' => true];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function forUser(int $userId): ?array
    {
        return Database::fetch(
            'SELECT id, provider, provider_subject, email, linked_at, last_login_at
             FROM nv_oauth_identities
             WHERE user_id = ? AND provider = ?',
            [$userId, self::PROVIDER]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findBySubject(string $subject): ?array
    {
        return Database::fetch(
            'SELECT * FROM nv_oauth_identities WHERE provider = ? AND provider_subject = ?',
            [self::PROVIDER, $subject]
        );
    }

    /**
     * @param array<string, mixed> $identity
     */
    private static function subject(array $identity): ?string
    {
        $subject = $identity['subject'] ?? null;

        if (!is_string($subject) || trim($subject) === '' || mb_strlen($subject) > 191) {
            return null;
        }

        return trim($subject);
    }

    /**
     * @param array<string, mixed> $identity
     */
    private static function email(array $identity): ?string
    {
        $email = $identity['email'] ?? null;

        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || mb_strlen($email) > 191 || ($identity['email_verified'] ?? false) !== true
        ) {
            return null;
        }

        return Auth::normalizeEmail($email);
    }

    /**
     * @param array<string, mixed> $identity
     * @return array{0: string, 1: string}
     */
    private static function names(array $identity): array
    {
        $first = self::cleanName((string) ($identity['given_name'] ?? ''));
        $last = self::cleanName((string) ($identity['family_name'] ?? ''));

        if ($first === '' || $last === '') {
            $parts = preg_split('/\s+/u', trim((string) ($identity['name'] ?? ''))) ?: [];
            $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));

            if ($first === '' && $parts !== []) {
                $first = self::cleanName((string) array_shift($parts));
            }

            if ($last === '' && $parts !== []) {
                $last = self::cleanName((string) implode(' ', $parts));
            }
        }

        return [
            $first !== '' ? $first : 'Google',
            $last !== '' ? $last : 'User',
        ];
    }

    private static function cleanName(string $name): string
    {
        // Keep only characters accepted by the local profile validator.
        $name = (string) preg_replace('/[^\p{L}\p{M}\s\'’.-]/u', ' ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $name = mb_substr($name, 0, 60);

        return mb_strlen($name) >= 2 ? $name : '';
    }

    private static function duplicateTarget(PDOException $exception): ?string
    {
        if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
            return null;
        }

        $message = (string) ($exception->errorInfo[2] ?? $exception->getMessage());

        if (str_contains($message, 'uq_oauth_provider_subject')) {
            return 'provider_subject';
        }

        if (str_contains($message, 'uq_oauth_user_provider') || str_contains($message, 'fk_oauth_user')) {
            return 'user_provider';
        }

        if (str_contains($message, 'uq_users_email') || str_contains($message, 'email')) {
            return 'email';
        }

        return 'unknown';
    }
}
