<?php

declare(strict_types=1);

namespace App\Core;

use Throwable;

/**
 * Daily JSON-line file logger. Never writes secrets: callers pass context.
 */
final class Logger
{
    /**
     * @param array<string, mixed> $context
     */
    public static function log(string $level, string $message, array $context = []): void
    {
        $directory = NV_BASE_PATH . '/storage/logs';

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return;
        }

        $record = [
            'time'    => date('c'),
            'level'   => strtoupper($level),
            'message' => $message,
            'context' => $context,
            'ip'      => PHP_SAPI === 'cli' ? 'cli' : Request::ip(),
            'uri'     => PHP_SAPI === 'cli' ? null : ($_SERVER['REQUEST_URI'] ?? null),
        ];

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($line === false) {
            return;
        }

        @file_put_contents(
            $directory . '/app-' . date('Y-m-d') . '.log',
            $line . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function error(string $message, array $context = []): void
    {
        self::log('error', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function warning(string $message, array $context = []): void
    {
        self::log('warning', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function info(string $message, array $context = []): void
    {
        self::log('info', $message, $context);
    }

    public static function exception(Throwable $exception): void
    {
        self::error($exception->getMessage(), [
            'type'  => get_class($exception),
            'file'  => $exception->getFile(),
            'line'  => $exception->getLine(),
            'trace' => $exception->getTraceAsString(),
        ]);
    }
}
