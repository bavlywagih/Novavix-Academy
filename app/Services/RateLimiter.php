<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Small database-backed sliding-window limiter for auth-adjacent actions.
 *
 * A hit is counted against an identifier (for example a normalised email) and
 * against the client IP. Callers decide which ceilings apply; an empty
 * identifier or a zero ceiling skips that dimension.
 */
final class RateLimiter
{
    public static function hit(
        string $bucket,
        string $identifier,
        string $ip,
        int $maxIdentifier,
        int $maxIp,
        int $minutes
    ): bool {
        if (self::tooMany($bucket, $identifier, $ip, $maxIdentifier, $maxIp, $minutes)) {
            return false;
        }

        self::record($bucket, $identifier, $ip);

        return true;
    }

    public static function tooMany(
        string $bucket,
        string $identifier,
        string $ip,
        int $maxIdentifier,
        int $maxIp,
        int $minutes
    ): bool {
        $minutes = max(1, $minutes);
        $window  = 'DATE_SUB(NOW(), INTERVAL ' . $minutes . ' MINUTE)';

        if ($identifier !== '' && $maxIdentifier > 0) {
            $count = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_rate_limits
                 WHERE bucket = ? AND identifier = ? AND created_at >= ' . $window,
                [$bucket, $identifier]
            );

            if ($count >= $maxIdentifier) {
                return true;
            }
        }

        if ($ip !== '' && $maxIp > 0) {
            $count = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_rate_limits
                 WHERE bucket = ? AND ip = ? AND created_at >= ' . $window,
                [$bucket, $ip]
            );

            if ($count >= $maxIp) {
                return true;
            }
        }

        return false;
    }

    public static function record(string $bucket, string $identifier, string $ip): void
    {
        Database::execute(
            'INSERT INTO nv_rate_limits (bucket, identifier, ip) VALUES (?, ?, ?)',
            [mb_substr($bucket, 0, 40), mb_substr($identifier, 0, 191), mb_substr($ip, 0, 45)]
        );

        // Keep the table small without adding a scheduled job.
        if (random_int(1, 50) === 1) {
            Database::execute('DELETE FROM nv_rate_limits WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
        }
    }

    public static function clear(string $bucket, string $identifier = '', ?string $ip = null): void
    {
        $where  = ['bucket = ?'];
        $params = [$bucket];

        if ($identifier !== '') {
            $where[]  = 'identifier = ?';
            $params[] = $identifier;
        }

        if ($ip !== null && $ip !== '') {
            $where[]  = 'ip = ?';
            $params[] = $ip;
        }

        if (count($where) === 1) {
            return;
        }

        Database::execute('DELETE FROM nv_rate_limits WHERE ' . implode(' AND ', $where), $params);
    }
}
