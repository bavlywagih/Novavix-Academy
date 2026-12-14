<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;

/**
 * Optional adapter for an external, isolated PHP sandbox.
 *
 * Shared hosting (including InfinityFree) cannot isolate PHP execution from
 * the academy files or database, so this application NEVER evaluates student
 * PHP itself: no eval(), no include/require and no shell_exec()/exec()/
 * proc_open()/passthru(). The default configuration is disabled and the UI
 * reports PHP as editing-only with an explicit explanation.
 *
 * To enable execution, an operator deploys a separate hardened runner service
 * (container or VM with no network, read-only filesystem, CPU/memory/time
 * limits and no access to academy files) and sets both `code_lab.php_runner_url`
 * and `code_lab.php_runner_token` in the server-only config.local.php. The
 * request is sent over HTTP with a short timeout; output is truncated and the
 * runner response is strictly treated as untrusted text.
 */
final class CodeLabPhp
{
    public const MAX_CODE_BYTES = 20000;
    public const MAX_OUTPUT_BYTES = 20000;
    public const TIMEOUT_SECONDS = 8;

    /**
     * @return array{available: bool, reason: string}
     */
    public static function status(): array
    {
        $url = self::runnerUrl();
        $token = self::runnerToken();

        if ($url === null || $token === '') {
            return ['available' => false, 'reason' => 'not_configured'];
        }

        return ['available' => true, 'reason' => 'external_runner'];
    }

    public static function isAvailable(): bool
    {
        return self::status()['available'];
    }

    /**
     * Send student PHP to the configured isolated runner.
     *
     * @return array{output: string, stderr: string, exit: int}
     */
    public static function execute(string $code): array
    {
        $status = self::status();

        if (!$status['available']) {
            throw new \RuntimeException('unavailable');
        }

        if (strlen($code) > self::MAX_CODE_BYTES) {
            throw new \RuntimeException('too_long');
        }

        if (strpos($code, '<?php') === false) {
            $code = "<?php\n" . $code;
        }

        $payload = json_encode([
            'language' => 'php',
            'code'     => $code,
            'limits'   => [
                'timeout_seconds' => self::TIMEOUT_SECONDS,
                'memory_mb'       => 64,
                'output_bytes'    => self::MAX_OUTPUT_BYTES,
                'network'         => false,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        $context = stream_context_create([
            'http' => [
                'method'          => 'POST',
                'header'          => "Content-Type: application/json\r\n"
                    . "Accept: application/json\r\n"
                    . 'Authorization: Bearer ' . self::runnerToken() . "\r\n",
                'content'         => (string) $payload,
                'timeout'         => self::TIMEOUT_SECONDS + 2,
                'ignore_errors'   => true,
                'follow_location' => 0,
            ],
        ]);

        $raw = @file_get_contents((string) self::runnerUrl(), false, $context);

        if ($raw === false || $raw === '') {
            Logger::warning('code_lab.php_runner_unreachable');
            throw new \RuntimeException('unavailable');
        }

        $decoded = json_decode(substr($raw, 0, self::MAX_OUTPUT_BYTES * 4), true);

        if (!is_array($decoded)) {
            Logger::warning('code_lab.php_runner_bad_response');
            throw new \RuntimeException('server');
        }

        $output = isset($decoded['output']) && is_scalar($decoded['output']) ? (string) $decoded['output'] : '';
        $stderr = isset($decoded['stderr']) && is_scalar($decoded['stderr']) ? (string) $decoded['stderr'] : '';
        $exit = isset($decoded['exit_code']) && is_numeric($decoded['exit_code']) ? (int) $decoded['exit_code'] : 0;

        return [
            'output' => self::cleanOutput($output),
            'stderr' => self::cleanOutput($stderr),
            'exit'   => $exit,
        ];
    }

    private static function cleanOutput(string $value): string
    {
        // Never echo filesystem paths into the browser.
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace('/[A-Za-z]:\\\\[^\s"\'<>]+/', '[path]', $value);
        $value = (string) preg_replace('#/(?:var|home|srv|etc|usr|opt)/[^\s"\'<>]+#', '[path]', $value);

        if (strlen($value) > self::MAX_OUTPUT_BYTES) {
            $value = substr($value, 0, self::MAX_OUTPUT_BYTES) . "\n…";
        }

        return $value;
    }

    private static function runnerUrl(): ?string
    {
        $value = config('code_lab.php_runner_url', null);

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);
        $parts = parse_url($value);

        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (!in_array(strtolower((string) $parts['scheme']), ['https', 'http'], true)) {
            return null;
        }

        return $value;
    }

    private static function runnerToken(): string
    {
        $token = config('code_lab.php_runner_token', '');

        return is_string($token) ? trim($token) : '';
    }
}
