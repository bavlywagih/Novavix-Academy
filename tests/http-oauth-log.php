<?php

declare(strict_types=1);

/**
 * Phase 2 — real HTTP OAuth callback log redaction.
 *
 * This test talks to the running app over HTTP (not CLI), seeds a single-use
 * OAuth state in the PHP session, and completes the callback with a malformed
 * local state (no verifier) so no request ever reaches Google. The resulting
 * auth.google_failed event must not contain the code, state, nonce or any
 * token/secret query values.
 *
 * Run: php tests/http-oauth-log.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;

$base = rtrim((string) Config::get('app.url', ''), '/');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$jar       = NV_BASE_PATH . '/storage/temp/http-oauth-log-' . getmypid() . '.txt';
$logFile   = NV_BASE_PATH . '/storage/logs/app-' . date('Y-m-d') . '.log';
$sessionId = null;
$suffix    = bin2hex(random_bytes(10));

$code    = 'oauth-code-' . $suffix;
$state   = 'oauth-state-' . $suffix;
$nonce   = 'oauth-nonce-' . $suffix;
$access  = 'oauth-access-' . $suffix;
$secret  = 'oauth-client-secret-' . $suffix;

$results = [];

function oauthLogCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function oauthLogExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @return array{status: int, body: string, headers: array<string, string>}
 */
function oauthLogHttp(string $base, string $jar, string $path): array
{
    $ch      = curl_init($base . $path);
    $headers = [];

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => ['Accept: text/html'],
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $name  = strtolower(trim($parts[0]));
                $value = trim($parts[1]);

                $headers[$name] = $name === 'set-cookie' && isset($headers[$name])
                    ? $headers[$name] . ' | ' . $value
                    : $value;
            }

            return strlen($line);
        },
    ]);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $headers];
}

@unlink($jar);

try {
    // Establish a real browser-like session, then seed the pending OAuth state
    // into that same session file from CLI. The callback itself is HTTP.
    $login = oauthLogHttp($base, $jar, '/en/login');
    oauthLogExpect($login['status'] === 200, 'login page status ' . $login['status']);

    $cookieHeader = (string) ($login['headers']['set-cookie'] ?? '');
    // CLI never reaches the web-only session_name() call in bootstrap, so read
    // the configured name explicitly. It must match the cookie the app sets.
    $sessionName  = (string) Config::get('security.session_name', 'nv_session');

    if (preg_match('/' . preg_quote($sessionName, '/') . '=([A-Za-z0-9,-]+)/', $cookieHeader, $match) === 1) {
        $sessionId = $match[1];
    } elseif (is_file($jar) && preg_match('/\b' . preg_quote($sessionName, '/') . '\s+([A-Za-z0-9,-]+)/', (string) file_get_contents($jar), $match) === 1) {
        $sessionId = $match[1];
    }

    oauthLogExpect($sessionId !== null && $sessionId !== '', 'HTTP session cookie not found');

    session_write_close();
    session_name($sessionName);
    session_id($sessionId);
    oauthLogExpect(@session_start(), 'could not seed the HTTP session');

    $_SESSION = [
        '_oauth_google' => [
            'state'      => $state,
            'mode'       => 'login',
            'user_id'    => null,
            'locale'     => 'en',
            'next'       => null,
            'created_at' => time(),
            // Deliberately no verifier: complete() returns "malformed" before
            // any token-endpoint request. This keeps the test fully offline.
        ],
    ];
    session_write_close();

    $offset = is_file($logFile) ? (int) filesize($logFile) : 0;

    $query = http_build_query([
        'code'          => $code,
        'state'         => $state,
        'nonce'         => $nonce,
        'access_token'  => $access,
        'client_secret' => $secret,
    ], '', '&', PHP_QUERY_RFC3986);

    $callback = oauthLogHttp($base, $jar, '/en/auth/google/callback?' . $query);

    oauthLogCheck('Real HTTP OAuth callback reaches the authenticated route safely', static function () use ($callback): string {
        oauthLogExpect($callback['status'] === 302, 'callback status ' . $callback['status']);
        $location = (string) ($callback['headers']['location'] ?? '');
        oauthLogExpect(str_ends_with($location, '/en/login'), 'callback location ' . $location);

        return '302 -> /en/login';
    });

    $logContents = '';
    $logChunk    = '';
    if (is_file($logFile)) {
        $contents    = file_get_contents($logFile);
        $logContents = is_string($contents) ? $contents : '';
        $logChunk    = substr($logContents, $offset);
    }

    $event = null;
    foreach (preg_split('/\R/', $logChunk) ?: [] as $line) {
        $record = json_decode($line, true);
        if (is_array($record)
            && ($record['message'] ?? '') === 'auth.google_failed'
            && str_contains((string) ($record['uri'] ?? ''), '/auth/google/callback')
        ) {
            $event = $record;
            break;
        }
    }

    oauthLogCheck('The callback still writes an operational event', static function () use ($event): string {
        oauthLogExpect(is_array($event), 'auth.google_failed was not logged');

        return 'auth.google_failed present';
    });

    oauthLogCheck('Code, state, nonce, tokens and client secret never reach the log', static function () use ($logContents, $code, $state, $nonce, $access, $secret): string {
        $leaks = [];
        foreach ([
            'authorization code' => $code,
            'state'              => $state,
            'nonce'              => $nonce,
            'access token'       => $access,
            'client secret'      => $secret,
        ] as $label => $value) {
            if ($value !== '' && str_contains($logContents, $value)) {
                $leaks[] = $label;
            }
        }

        oauthLogExpect($leaks === [], 'leaked: ' . implode(', ', $leaks));

        return 'no query values in the log';
    });

    oauthLogCheck('The logged URI contains the path only', static function () use ($event): string {
        oauthLogExpect(is_array($event), 'event missing');
        $uri = (string) ($event['uri'] ?? '');
        oauthLogExpect($uri !== '', 'uri empty');
        oauthLogExpect(!str_contains($uri, '?') && !str_contains($uri, '#'), 'query/fragment in uri: ' . $uri);
        oauthLogExpect(str_contains($uri, '/en/auth/google/callback'), 'callback path missing: ' . $uri);

        return $uri;
    });
} finally {
    // Remove the seeded session and the temporary cookie jar. No log lines or
    // database rows are deleted by this test.
    try {
        if ($sessionId !== null && $sessionId !== '') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            session_id($sessionId);
            if (@session_start()) {
                $_SESSION = [];
                session_destroy();
            }
        }
    } catch (Throwable $exception) {
        // Best-effort cleanup only.
    }

    @unlink($jar);
}

$passed = 0;
foreach ($results as $row) {
    if ($row['ok']) {
        $passed++;
        echo '  [ok]   ' . $row['name'] . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '') . PHP_EOL;
    } else {
        echo '  [FAIL] ' . $row['name'] . ' — ' . $row['detail'] . PHP_EOL;
    }
}

echo PHP_EOL . $passed . '/' . count($results) . ' HTTP OAuth log checks passed.' . PHP_EOL;
exit($passed === count($results) ? 0 : 1);
