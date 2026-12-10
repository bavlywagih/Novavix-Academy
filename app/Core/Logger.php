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
     * Remove secrets from a URL or free-form string before it is persisted.
     *
     * Query/fragment parameters whose name looks sensitive are masked, as are
     * bare 64-character lowercase hex values (reset tokens). The same rules are
     * applied to context values and exception messages.
     */
    public static function redact(string $value): string
    {
        $value = (string) preg_replace_callback(
            '/([?&#])([^=&#\s]+)=([^&#\s]*)/',
            static function (array $match): string {
                return self::isSensitiveKey(urldecode($match[2]))
                    ? $match[1] . $match[2] . '=[redacted]'
                    : $match[0];
            },
            $value
        );

        $value = (string) preg_replace('/\b[a-f0-9]{64}\b/i', '[redacted]', $value);
        $value = (string) preg_replace('/(Bearer\s+)[A-Za-z0-9\-._~+\/]+=*/i', '$1[redacted]', $value);

        return $value;
    }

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
            'time'       => date('c'),
            'request_id' => defined('NV_REQUEST_ID') ? NV_REQUEST_ID : null,
            'level'      => strtoupper($level),
            'message'    => self::redact($message),
            'context'    => self::scrub($context),
            'ip'         => PHP_SAPI === 'cli' ? 'cli' : Request::ip(),
            'uri'        => self::requestPath(),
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
     * Request path only. Query strings and fragments are never persisted:
     * OAuth callbacks carry authorization codes, state and nonce values there.
     */
    private static function requestPath(): ?string
    {
        if (PHP_SAPI === 'cli') {
            return null;
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if ($uri === '') {
            return '';
        }

        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path)) {
            // Defensive fallback for malformed request targets.
            $path = (string) (preg_split('/[?#]/', $uri, 2)[0] ?? '');
        }

        return self::redact($path);
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function scrub(array $context): array
    {
        foreach ($context as $key => $value) {
            if (self::isSensitiveKey((string) $key)) {
                $context[$key] = '[redacted]';
                continue;
            }

            if (is_array($value)) {
                $context[$key] = self::scrub($value);
                continue;
            }

            if (is_string($value)) {
                $context[$key] = self::redact($value);
            }
        }

        return $context;
    }

    private static function isSensitiveKey(string $key): bool
    {
        return preg_match('/(pass|secret|token|api[_-]?key|authorization|cookie|csrf|session|trace|args)/i', $key) === 1;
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

    /**
     * Log an exception without ever persisting stack-trace arguments.
     *
     * PHP's getTraceAsString() (and getTrace()) can include function arguments.
     * Those arguments may contain passwords, reset tokens, CSRF tokens or
     * session identifiers, so they must never reach the log. We therefore build
     * frames from the safe fields only: file, line, class, type and function.
     *
     * @param array<string, mixed> $context Extra diagnostics, scrubbed by log().
     */
    public static function exception(Throwable $exception, array $context = []): void
    {
        // A caller-supplied trace/args/frames value must not reintroduce raw
        // arguments, so drop those keys before adding our safe frame list.
        unset($context['trace'], $context['args'], $context['frames']);

        self::error($exception->getMessage(), array_merge($context, [
            'type'   => get_class($exception),
            'file'   => $exception->getFile(),
            'line'   => $exception->getLine(),
            'frames' => self::traceFrames($exception),
        ]));
    }

    /**
     * @return array<int, array{file: string|null, line: int|null, class: string|null, type: string|null, function: string|null}>
     */
    private static function traceFrames(Throwable $exception): array
    {
        $frames = [];

        foreach ($exception->getTrace() as $frame) {
            $frames[] = [
                'file'     => isset($frame['file']) ? self::redact((string) $frame['file']) : null,
                'line'     => isset($frame['line']) ? (int) $frame['line'] : null,
                'class'    => isset($frame['class']) ? (string) $frame['class'] : null,
                'type'     => isset($frame['type']) ? (string) $frame['type'] : null,
                'function' => isset($frame['function']) ? (string) $frame['function'] : null,
                // Deliberately no 'args': they can contain secrets.
            ];
        }

        return $frames;
    }
}
