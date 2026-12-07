<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Request;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Single-use, hashed, time-limited password reset tokens.
 *
 * Only the SHA-256 hash is stored. The raw token is placed in a URL fragment
 * inside the email so it never reaches the web server (and therefore never
 * reaches Apache access logs). It is submitted to the reset endpoint in the
 * POST body after the reset page has loaded.
 */
final class PasswordReset
{
    public static function request(string $email, string $ip = ''): void
    {
        $email = Auth::normalizeEmail($email);
        $ip    = $ip !== '' ? $ip : Request::ip();
        $max   = max(1, (int) Config::get('security.reset_request_max_attempts', 3));
        $maxIp = max(1, (int) Config::get('security.reset_request_ip_max_attempts', 10));
        $window = max(1, (int) Config::get('security.reset_request_window_minutes', 15));

        // Count every request, including unknown addresses, before looking the
        // account up. This prevents email flooding and keeps the response
        // generic for registered and unregistered addresses.
        if (!RateLimiter::hit('reset_request', $email, $ip, $max, $maxIp, $window)) {
            Logger::info('auth.password_reset_throttled', ['ip' => $ip]);

            return;
        }

        $user = Database::fetch(
            'SELECT id, first_name, email FROM nv_users WHERE email = ? AND status = ?',
            [$email, 'active']
        );

        if ($user === null) {
            // Same outward behaviour for unknown addresses.
            Logger::info('auth.password_reset_ignored', ['ip' => $ip]);

            return;
        }

        try {
            $token = self::createToken((int) $user['id'], null, $ip);
        } catch (UnexpectedValueException $exception) {
            // The account was disabled between the lookup and the user lock.
            // Keep the response generic; never send mail or create a token.
            Logger::info('auth.password_reset_ignored', ['ip' => $ip]);

            return;
        }

        $minutes = max(1, (int) Config::get('security.reset_ttl_minutes', 60));

        $sent = Mailer::send(
            (string) $user['email'],
            __('auth.mail.reset_subject'),
            __('auth.mail.reset_body', [
                'name'    => (string) $user['first_name'],
                'minutes' => $minutes,
                'link'    => self::link($token),
            ])
        );

        Logger::info('auth.password_reset_requested', [
            'user_id' => (int) $user['id'],
            'sent'    => $sent,
            'ip'      => $ip,
        ]);
    }

    /**
     * Link placed in the email. The token is a fragment, so browsers never send
     * it in the HTTP request and access logs cannot record it.
     */
    public static function link(string $token): string
    {
        return url('reset-password') . '#token=' . rawurlencode($token);
    }

    /**
     * Create a token and invalidate every earlier unused token for the user.
     * Exposed for the CLI test suite; never render its return value on the web.
     */
    public static function createToken(int $userId, ?int $ttlMinutes = null, string $ip = ''): string
    {
        $result = Database::transaction(
            static fn (): array => self::createTokenInTransaction($userId, $ttlMinutes, $ip)
        );

        return $result['token'];
    }

    /**
     * Create a token inside the caller's transaction so an administrative action
     * (for example user creation) can commit the account, the token and the
     * audit row together. The caller owns commit/rollback.
     *
     * @return array{token: string, expires_at: string, expires_in_minutes: int}
     */
    public static function createTokenInTransaction(
        int $userId,
        ?int $ttlMinutes = null,
        string $ip = ''
    ): array {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Password reset user id must be positive.');
        }

        if (!Database::connection()->inTransaction()) {
            throw new LogicException(
                'PasswordReset::createTokenInTransaction() must be called inside a transaction.'
            );
        }

        // Password reset rows are always written after the owning user row is
        // locked. This keeps every token-writing path on the same lock order as
        // PasswordReset::reset(), AdminUsers::createStudent() and
        // AdminUsers::issueSetupLink(), and rejects tokens for disabled users.
        $user = Database::fetch(
            'SELECT id, status FROM nv_users WHERE id = ? FOR UPDATE',
            [$userId]
        );

        if ($user === null || (string) $user['status'] !== 'active') {
            throw new UnexpectedValueException(
                'Password reset token target is missing or inactive.'
            );
        }

        $minutes = $ttlMinutes ?? max(1, (int) Config::get('security.reset_ttl_minutes', 60));
        $token   = bin2hex(random_bytes(32));
        $hash    = self::hashToken($token);

        Database::execute(
            'UPDATE nv_password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL',
            [$userId]
        );

        Database::execute(
            'INSERT INTO nv_password_resets (user_id, token_hash, expires_at, ip)
             VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ' . (int) $minutes . ' MINUTE), ?)',
            [$userId, $hash, $ip]
        );

        $expiresAt = Database::scalar(
            'SELECT expires_at FROM nv_password_resets WHERE token_hash = ?',
            [$hash]
        );

        if (!is_string($expiresAt) || $expiresAt === '') {
            throw new RuntimeException('Unable to read the generated setup token expiry.');
        }

        return [
            'token'              => $token,
            'expires_at'         => $expiresAt,
            'expires_in_minutes' => $minutes,
        ];
    }

    /**
     * Revoke every unused reset token for the user.
     *
     * Callers must already hold the user row lock in the current transaction.
     * This keeps every token write behind the same nv_users -> nv_password_resets
     * lock order used by reset() and createTokenInTransaction().
     */
    public static function invalidateUnusedForUser(int $userId): int
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Password reset user id must be positive.');
        }

        if (!Database::connection()->inTransaction()) {
            throw new LogicException(
                'PasswordReset::invalidateUnusedForUser() must be called inside a transaction.'
            );
        }

        return Database::execute(
            'UPDATE nv_password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL',
            [$userId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findValid(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return Database::fetch(
            'SELECT pr.id AS reset_id, pr.user_id, pr.expires_at,
                    u.first_name, u.last_name, u.email
             FROM nv_password_resets pr
             JOIN nv_users u ON u.id = pr.user_id
             WHERE pr.token_hash = ?
               AND pr.used_at IS NULL
               AND pr.expires_at > NOW()
               AND u.status = ?',
            [self::hashToken($token), 'active']
        );
    }

    /**
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function reset(string $token, string $password, string $confirm): array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1 || self::findValid($token) === null) {
            return ['ok' => false, 'errors' => ['token' => 'token']];
        }

        if ($password !== $confirm) {
            return ['ok' => false, 'errors' => ['password_confirmation' => 'password_confirmation']];
        }

        if (($error = PasswordPolicy::error($password)) !== null) {
            return ['ok' => false, 'errors' => ['password' => $error]];
        }

        $hash    = self::hashToken($token);
        $changed = false;

        Database::transaction(static function () use ($hash, $password, &$changed): void {
            // The token identifies the user, but the user row is locked first.
            // This non-locking read is only a lookup; the final validity check
            // below is a locking read performed after any lock wait.
            $candidate = Database::fetch(
                'SELECT user_id
                 FROM nv_password_resets
                 WHERE token_hash = ?',
                [$hash]
            );

            if ($candidate === null) {
                return;
            }

            $userId = (int) $candidate['user_id'];

            $user = Database::fetch(
                'SELECT id, status FROM nv_users WHERE id = ? FOR UPDATE',
                [$userId]
            );

            if ($user === null || (string) $user['status'] !== 'active') {
                return;
            }

            // Re-check under a locking current read. A token invalidated,
            // reissued or expired while this transaction waited on the user
            // lock must never be accepted from an older snapshot.
            $row = Database::fetch(
                'SELECT id, user_id
                 FROM nv_password_resets
                 WHERE token_hash = ?
                   AND user_id = ?
                   AND used_at IS NULL
                   AND expires_at > NOW()
                 FOR UPDATE',
                [$hash, $userId]
            );

            if ($row === null) {
                return;
            }

            Database::execute(
                'UPDATE nv_users
                 SET password_hash = ?, session_version = session_version + 1
                 WHERE id = ?',
                [PasswordPolicy::hash($password), (int) $row['user_id']]
            );

            Database::execute(
                'UPDATE nv_password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL',
                [(int) $row['user_id']]
            );

            Logger::info('auth.password_reset_completed', ['user_id' => (int) $row['user_id']]);
            $changed = true;
        });

        if (!$changed) {
            return ['ok' => false, 'errors' => ['token' => 'token']];
        }

        return ['ok' => true];
    }

    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
