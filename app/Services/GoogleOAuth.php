<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Google OpenID Connect Authorization Code flow (with PKCE).
 *
 * Responsibilities:
 *   - build the authorization URL and keep state, nonce and PKCE verifier in
 *     the session for a single callback;
 *   - exchange the authorization code at Google's token endpoint;
 *   - fetch Google's JWKS (cached on disk) and verify the ID token.
 *
 * Access tokens and ID tokens are never stored and never logged. Only the
 * verified identity (provider subject, email, names) leaves this service.
 */
final class GoogleOAuth
{
    private const SESSION_KEY = '_oauth_google';

    /** @var callable(string, string, array<int, string>, ?string): array{status: int, body: string} */
    private $http;

    /** @var array<string, mixed> */
    private array $config;

    private string $cacheFile;

    /**
     * @param callable(string, string, array<int, string>, ?string): array{status: int, body: string}|null $http
     * @param array<string, mixed>|null $config Override for tests only.
     */
    public function __construct(?callable $http = null, ?array $config = null, ?string $cacheFile = null)
    {
        $base = \App\Core\Config::get('google', []);
        $this->config = array_replace(is_array($base) ? $base : [], $config ?? []);
        $this->http = $http ?? [$this, 'curlRequest'];
        $this->cacheFile = $cacheFile ?? NV_BASE_PATH . '/storage/cache/google_jwks.json';
    }

    public function configured(): bool
    {
        return $this->clientId() !== ''
            && $this->clientSecret() !== ''
            && $this->redirectUri() !== ''
            && $this->endpoint('auth_endpoint') !== ''
            && $this->endpoint('token_endpoint') !== ''
            && $this->endpoint('jwks_uri') !== '';
    }

    /**
     * Begin a flow. Mode is "login" or "link" (link also needs a local user).
     *
     * @return array{ok: true, url: string}|array{ok: false, reason: string}
     */
    public function start(string $mode, string $locale, ?string $next = null, ?int $userId = null): array
    {
        if (!$this->configured()) {
            return ['ok' => false, 'reason' => 'config'];
        }

        if (!in_array($mode, ['login', 'link'], true)) {
            return ['ok' => false, 'reason' => 'config'];
        }

        if ($mode === 'link' && ($userId === null || $userId <= 0)) {
            return ['ok' => false, 'reason' => 'config'];
        }

        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = self::base64UrlEncode(random_bytes(64));
        $challenge = self::base64UrlEncode(hash('sha256', $verifier, true));

        $_SESSION[self::SESSION_KEY] = [
            'state'      => $state,
            'nonce'      => $nonce,
            'verifier'   => $verifier,
            'mode'       => $mode,
            'user_id'    => $userId,
            'locale'     => $locale,
            'next'       => $next,
            'created_at' => time(),
        ];

        $query = http_build_query([
            'client_id'             => $this->clientId(),
            'redirect_uri'          => $this->redirectUri(),
            'response_type'         => 'code',
            'scope'                 => 'openid email profile',
            'state'                 => $state,
            'nonce'                 => $nonce,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
            'prompt'                => 'select_account',
            'access_type'           => 'online',
        ], '', '&', PHP_QUERY_RFC3986);

        return ['ok' => true, 'url' => $this->endpoint('auth_endpoint') . '?' . $query];
    }

    /**
     * Consume and validate the state returned by Google. The session entry is
     * removed immediately so it can only be used once.
     *
     * @return array{ok: true, state: array<string, mixed>}|array{ok: false, reason: string}
     */
    public function consumeState(string $state): array
    {
        $stored = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);

        if (!is_array($stored) || $state === '') {
            return ['ok' => false, 'reason' => 'state'];
        }

        $expected = $stored['state'] ?? null;
        if (!is_string($expected) || $expected === '' || !hash_equals($expected, $state)) {
            return ['ok' => false, 'reason' => 'state'];
        }

        $createdAt = (int) ($stored['created_at'] ?? 0);
        $ttl = max(1, (int) ($this->config['state_ttl_minutes'] ?? 15)) * 60;
        if ($createdAt <= 0 || time() - $createdAt > $ttl) {
            return ['ok' => false, 'reason' => 'state_expired'];
        }

        $mode = $stored['mode'] ?? null;
        if (!in_array($mode, ['login', 'link'], true)) {
            return ['ok' => false, 'reason' => 'state'];
        }

        $userId = $stored['user_id'] ?? null;
        if ($mode === 'link' && (!is_int($userId) || $userId <= 0)) {
            return ['ok' => false, 'reason' => 'state'];
        }

        return ['ok' => true, 'state' => $stored];
    }

    /**
     * Exchange the authorization code and verify the returned ID token.
     *
     * @param array<string, mixed> $state
     * @return array{ok: true, identity: array<string, mixed>}|array{ok: false, reason: string}
     */
    public function complete(string $code, array $state): array
    {
        $verifier = $state['verifier'] ?? null;
        $nonce = $state['nonce'] ?? null;

        if ($code === '' || !is_string($verifier) || $verifier === ''
            || !is_string($nonce) || $nonce === ''
        ) {
            return ['ok' => false, 'reason' => 'malformed'];
        }

        $exchange = $this->exchange($code, $verifier);
        if (!$exchange['ok']) {
            return $exchange;
        }

        return $this->verifyIdToken($exchange['id_token'], $nonce);
    }

    /**
     * @return array{ok: true, id_token: string}|array{ok: false, reason: string}
     */
    private function exchange(string $code, string $verifier): array
    {
        $body = http_build_query([
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'client_id'     => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'redirect_uri'  => $this->redirectUri(),
            'code_verifier' => $verifier,
        ], '', '&', PHP_QUERY_RFC3986);

        $response = $this->request('POST', $this->endpoint('token_endpoint'), [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ], $body);

        if ($response['status'] !== 200 || $response['body'] === '') {
            return ['ok' => false, 'reason' => 'exchange'];
        }

        $data = json_decode($response['body'], true);
        if (!is_array($data)) {
            return ['ok' => false, 'reason' => 'exchange'];
        }

        // The access token is intentionally discarded: the identity comes from
        // the ID token and nothing here needs Google API access afterwards.
        $idToken = $data['id_token'] ?? null;
        if (!is_string($idToken) || $idToken === '') {
            return ['ok' => false, 'reason' => 'exchange'];
        }

        return ['ok' => true, 'id_token' => $idToken];
    }

    /**
     * @return array{ok: true, identity: array<string, mixed>}|array{ok: false, reason: string}
     */
    private function verifyIdToken(string $idToken, string $nonce): array
    {
        $jwks = $this->fetchJwks(false);
        if (!$jwks['ok']) {
            return $jwks;
        }

        $result = GoogleIdToken::verify($idToken, $jwks['keys'], $this->clientId(), $nonce, [
            'issuers' => $this->issuers(),
            'leeway'  => (int) ($this->config['leeway_seconds'] ?? 60),
        ]);

        // A rotated signing key is not in the cache yet: refresh once.
        if (!$result['ok'] && $result['reason'] === 'key_not_found') {
            $jwks = $this->fetchJwks(true);
            if (!$jwks['ok']) {
                return $jwks;
            }

            $result = GoogleIdToken::verify($idToken, $jwks['keys'], $this->clientId(), $nonce, [
                'issuers' => $this->issuers(),
                'leeway'  => (int) ($this->config['leeway_seconds'] ?? 60),
            ]);
        }

        return $result;
    }

    /**
     * @return array{ok: true, keys: array<int, array<string, mixed>>}|array{ok: false, reason: string}
     */
    private function fetchJwks(bool $force): array
    {
        if (!$force) {
            $cached = $this->readJwksCache();
            if ($cached !== null) {
                return $cached;
            }
        }

        $response = $this->request('GET', $this->endpoint('jwks_uri'), [
            'Accept: application/json',
        ], null);

        if ($response['status'] !== 200 || $response['body'] === '') {
            return ['ok' => false, 'reason' => 'jwks'];
        }

        $data = json_decode($response['body'], true);
        $keys = is_array($data) ? ($data['keys'] ?? null) : null;

        if (!is_array($keys) || $keys === []) {
            return ['ok' => false, 'reason' => 'jwks'];
        }

        $clean = [];
        foreach ($keys as $key) {
            if (is_array($key) && isset($key['kid'], $key['n'], $key['e'])) {
                $clean[] = $key;
            }
        }

        if ($clean === []) {
            return ['ok' => false, 'reason' => 'jwks'];
        }

        $this->writeJwksCache($clean);

        return ['ok' => true, 'keys' => $clean];
    }

    /**
     * @return array{ok: true, keys: array<int, array<string, mixed>>}|null
     */
    private function readJwksCache(): ?array
    {
        if (!is_file($this->cacheFile)) {
            return null;
        }

        try {
            $raw = file_get_contents($this->cacheFile);
        } catch (\Throwable $exception) {
            return null;
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }

        $fetchedAt = (int) ($data['fetched_at'] ?? 0);
        $ttl = max(1, (int) ($this->config['jwks_ttl_minutes'] ?? 360)) * 60;

        if ($fetchedAt <= 0 || time() - $fetchedAt > $ttl) {
            return null;
        }

        $keys = $data['keys'] ?? null;
        if (!is_array($keys) || $keys === []) {
            return null;
        }

        return ['ok' => true, 'keys' => array_values(array_filter($keys, 'is_array'))];
    }

    /**
     * @param array<int, array<string, mixed>> $keys
     */
    private function writeJwksCache(array $keys): void
    {
        $directory = dirname($this->cacheFile);

        try {
            if (!is_dir($directory)) {
                mkdir($directory, 0775, true);
            }

            $payload = json_encode([
                'fetched_at' => time(),
                'keys'       => $keys,
            ], JSON_UNESCAPED_SLASHES);

            if (!is_string($payload)) {
                return;
            }

            $temporary = $this->cacheFile . '.tmp';
            if (file_put_contents($temporary, $payload) !== false) {
                rename($temporary, $this->cacheFile);
            }
        } catch (\Throwable $exception) {
            // Caching is an optimisation; verification can continue without it.
        }
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string}
     */
    private function request(string $method, string $url, array $headers, ?string $body): array
    {
        try {
            $response = ($this->http)($method, $url, $headers, $body);
        } catch (\Throwable $exception) {
            return ['status' => 0, 'body' => ''];
        }

        if (!is_array($response)) {
            return ['status' => 0, 'body' => ''];
        }

        return [
            'status' => (int) ($response['status'] ?? 0),
            'body'   => is_string($response['body'] ?? null) ? $response['body'] : '',
        ];
    }

    /**
     * Default HTTPS transport. Redirects are disabled and TLS is verified.
     *
     * @param array<int, string> $headers
     * @return array{status: int, body: string}
     */
    private function curlRequest(string $method, string $url, array $headers, ?string $body): array
    {
        // Some shared hosts disable cURL. Missing cURL must read as a failed
        // transport (the caller shows a friendly error), never a fatal.
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => ''];
        }

        $handle = curl_init($url);
        if ($handle === false) {
            return ['status' => 0, 'body' => ''];
        }

        $timeout = max(1, (int) ($this->config['timeout_seconds'] ?? 10));

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'NovavixAcademy/' . (string) config('app.version', '1'),
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if (strtoupper($method) === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body ?? '';
        }

        curl_setopt_array($handle, $options);

        $responseBody = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return [
            'status' => $status,
            'body'   => is_string($responseBody) ? $responseBody : '',
        ];
    }

    private function clientId(): string
    {
        return trim((string) ($this->config['client_id'] ?? ''));
    }

    private function clientSecret(): string
    {
        return trim((string) ($this->config['client_secret'] ?? ''));
    }

    public function redirectUri(): string
    {
        $configured = trim((string) ($this->config['redirect_uri'] ?? ''));

        return $configured !== '' ? $configured : url('auth/google/callback', 'ar');
    }

    private function endpoint(string $key): string
    {
        return trim((string) ($this->config[$key] ?? ''));
    }

    /**
     * @return array<int, string>
     */
    private function issuers(): array
    {
        $issuers = $this->config['issuers'] ?? null;

        if (!is_array($issuers) || $issuers === []) {
            return ['https://accounts.google.com', 'accounts.google.com'];
        }

        return array_values(array_filter($issuers, 'is_string'));
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
