<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;

/**
 * Database-backed login throttling. Failures are counted per email+IP, with a
 * wider IP ceiling so rotating addresses cannot brute-force one account.
 */
final class LoginThrottle
{
    public static function tooMany(string $email, string $ip): bool
    {
        $max     = max(1, (int) Config::get('security.login_max_attempts', 5));
        $minutes = max(1, (int) Config::get('security.login_lockout_minutes', 15));
        $window  = 'DATE_SUB(NOW(), INTERVAL ' . $minutes . ' MINUTE)';

        $emailIp = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_login_attempts
             WHERE email = ? AND ip = ? AND success = 0 AND attempted_at >= ' . $window,
            [$email, $ip]
        );

        if ($emailIp >= $max) {
            return true;
        }

        $ipCount = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_login_attempts
             WHERE ip = ? AND success = 0 AND attempted_at >= ' . $window,
            [$ip]
        );

        return $ipCount >= $max * 3;
    }

    public static function record(string $email, string $ip, bool $success): void
    {
        $agent = mb_substr((string) Request::header('User-Agent'), 0, 255);

        Database::execute(
            'INSERT INTO nv_login_attempts (email, ip, user_agent, success) VALUES (?, ?, ?, ?)',
            [$email, $ip, $agent, $success ? 1 : 0]
        );

        // Keep the table small without adding a scheduled job.
        if (random_int(1, 50) === 1) {
            Database::execute('DELETE FROM nv_login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
        }
    }

    public static function clearFailures(string $email, string $ip): void
    {
        Database::execute(
            'UPDATE nv_login_attempts SET success = 1
             WHERE email = ? AND ip = ? AND success = 0',
            [$email, $ip]
        );
    }
}
