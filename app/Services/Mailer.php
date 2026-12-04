<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Logger;

/**
 * Minimal mail abstraction.
 *
 * The default "log" driver writes plain-text messages to
 * storage/logs/mail-YYYY-MM-DD.log, which is blocked from the web. This keeps
 * local password-reset links usable without exposing tokens to visitors. An
 * SMTP transport can be connected here later without changing callers.
 */
final class Mailer
{
    public static function send(string $to, string $subject, string $body): bool
    {
        $driver = (string) Config::get('mail.driver', 'log');

        if ($driver === 'log') {
            return self::writeLog($to, $subject, $body, 'log');
        }

        Logger::warning('mail.transport_unavailable', ['driver' => $driver]);

        return false;
    }

    private static function writeLog(string $to, string $subject, string $body, string $transport): bool
    {
        $directory = NV_BASE_PATH . '/storage/logs';

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return false;
        }

        $record = [
            'time'      => date('c'),
            'transport' => $transport,
            'to'        => $to,
            'from'      => (string) Config::get('mail.from_email', 'no-reply@novavix.academy'),
            'subject'   => $subject,
            'body'      => $body,
        ];

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($line === false) {
            return false;
        }

        return @file_put_contents(
            $directory . '/mail-' . date('Y-m-d') . '.log',
            $line . PHP_EOL,
            FILE_APPEND | LOCK_EX
        ) !== false;
    }
}
