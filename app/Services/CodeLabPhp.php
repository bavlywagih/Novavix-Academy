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

    /** @return array<string, mixed> */
    public static function config(): array
    {
        $enabled = false;
        try {
            $enabled = (bool) setting('php_runner.enabled', false);
        } catch (\Throwable $exception) {
            $enabled = false;
        }

        $endpoint = '';
        try {
            $endpoint = trim((string) setting('php_runner.endpoint', ''));
        } catch (\Throwable $exception) {
            $endpoint = '';
        }

        if ($endpoint === '') {
            $endpoint = (string) (self::configValue('code_lab.php_runner_url') ?? '');
        }

        $timeout = self::clampInt(self::settingSafe('php_runner.timeout_seconds', self::TIMEOUT_SECONDS), 1, 30, self::TIMEOUT_SECONDS);
        $memory = self::clampInt(self::settingSafe('php_runner.memory_mb', 64), 16, 512, 64);
        $output = self::clampInt(self::settingSafe('php_runner.output_bytes', self::MAX_OUTPUT_BYTES), 512, 100000, self::MAX_OUTPUT_BYTES);
        $version = trim((string) self::settingSafe('php_runner.php_version', '8.0'));

        if (preg_match('/^\d+\.\d+$/', $version) !== 1) {
            $version = '8.0';
        }

        return [
            'enabled'        => $enabled,
            'endpoint'       => self::sanitizeUrl($endpoint),
            'timeout'        => $timeout,
            'memory_mb'      => $memory,
            'output_bytes'   => $output,
            'php_version'    => $version,
            'has_token'      => self::runnerToken() !== '',
        ];
    }

    /**
     * @return array{available: bool, reason: string}
     */
    public static function status(): array
    {
        $config = self::config();

        if (!$config['enabled']) {
            return ['available' => false, 'reason' => 'disabled'];
        }

        if ($config['endpoint'] === null || !$config['has_token']) {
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

        $config = self::config();

        if (strlen($code) > self::MAX_CODE_BYTES) {
            throw new \RuntimeException('too_long');
        }

        if (strpos($code, '<?php') === false) {
            $code = "<?php\n" . $code;
        }

        $payload = json_encode([
            'language' => 'php',
            'code'     => $code,
            'php_version' => $config['php_version'],
            'limits'   => [
                'timeout_seconds' => $config['timeout'],
                'memory_mb'       => $config['memory_mb'],
                'output_bytes'    => $config['output_bytes'],
                'network'          => false,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        $context = stream_context_create([
            'http' => [
                'method'          => 'POST',
                'header'          => "Content-Type: application/json\r\n"
                    . "Accept: application/json\r\n"
                    . 'Authorization: Bearer ' . self::runnerToken() . "\r\n",
                'content'         => (string) $payload,
                'timeout'         => (int) $config['timeout'] + 2,
                'ignore_errors'   => true,
                'follow_location' => 0,
            ],
        ]);

        $raw = @file_get_contents((string) $config['endpoint'], false, $context);

        if ($raw === false || $raw === '') {
            Logger::warning('code_lab.php_runner_unreachable');
            throw new \RuntimeException('unavailable');
        }

        $decoded = json_decode(substr($raw, 0, (int) $config['output_bytes'] * 8), true);

        if (!is_array($decoded)) {
            Logger::warning('code_lab.php_runner_bad_response');
            throw new \RuntimeException('server');
        }

        $output = isset($decoded['output']) && is_scalar($decoded['output']) ? (string) $decoded['output'] : '';
        $stderr = isset($decoded['stderr']) && is_scalar($decoded['stderr']) ? (string) $decoded['stderr'] : '';
        $exit = isset($decoded['exit_code']) && is_numeric($decoded['exit_code']) ? (int) $decoded['exit_code'] : 0;

        return [
            'output' => self::cleanOutput($output, (int) $config['output_bytes']),
            'stderr' => self::cleanOutput($stderr, (int) $config['output_bytes']),
            'exit'   => $exit,
        ];
    }

    private static function cleanOutput(string $value, int $limit): string
    {
        // Never echo filesystem paths into the browser.
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace('/[A-Za-z]:\\\\[^\s"\'<>]+/', '[path]', $value);
        $value = (string) preg_replace('#/(?:var|home|srv|etc|usr|opt)/[^\s"\'<>]+#', '[path]', $value);

        if (strlen($value) > $limit) {
            $value = substr($value, 0, $limit) . "\n…";
        }

        return $value;
    }

    private static function sanitizeUrl(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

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
        $token = self::configValue('code_lab.php_runner_token');

        return is_string($token) ? trim($token) : '';
    }

    /** @return mixed */
    private static function configValue(string $key)
    {
        try {
            return config($key, null);
        } catch (\Throwable $exception) {
            return null;
        }
    }

    /** @return mixed */
    private static function settingSafe(string $key, $default)
    {
        try {
            return setting($key, $default);
        } catch (\Throwable $exception) {
            return $default;
        }
    }

    private static function clampInt($value, int $min, int $max, int $fallback): int
    {
        if (!is_numeric($value)) {
            return $fallback;
        }

        $int = (int) $value;

        return $int < $min ? $min : ($int > $max ? $max : $int);
    }
}
