<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Request;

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

        $token   = self::createToken((int) $user['id'], null, $ip);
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
        $minutes = $ttlMinutes ?? max(1, (int) Config::get('security.reset_ttl_minutes', 60));
        $token   = bin2hex(random_bytes(32));
        $hash    = self::hashToken($token);

        Database::transaction(static function () use ($userId, $hash, $minutes, $ip): void {
            Database::execute(
                'UPDATE nv_password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL',
                [$userId]
            );

            Database::execute(
                'INSERT INTO nv_password_resets (user_id, token_hash, expires_at, ip)
                 VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ' . (int) $minutes . ' MINUTE), ?)',
                [$userId, $hash, $ip]
            );
        });

        return $token;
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
            $row = Database::fetch(
                'SELECT id, user_id
                 FROM nv_password_resets
                 WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
                 FOR UPDATE',
                [$hash]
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
