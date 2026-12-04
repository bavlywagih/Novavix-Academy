<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Read-only request access. Paths are normalised relative to the app base
 * directory so the project works from htdocs roots and subfolders alike
 * (including folders whose name contains spaces).
 */
final class Request
{
    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function isPost(): bool
    {
        return self::method() === 'POST';
    }

    public static function path(): string
    {
        $uri = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

        // SCRIPT_NAME is decoded on some servers (e.g. "Novavix Academy") while
        // REQUEST_URI stays percent-encoded, so match against both variants.
        $bases = array_values(array_unique(array_filter([
            self::basePath(),
            rawurldecode(self::basePath()),
        ])));

        usort($bases, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($bases as $base) {
            if ($base !== '' && strpos($uri, $base) === 0) {
                $uri = substr($uri, strlen($base));
                break;
            }
        }

        $uri = '/' . ltrim($uri, '/');

        // Collapse duplicate slashes without touching encoded characters.
        $uri = preg_replace('#/+#', '/', $uri) ?: '/';

        return $uri;
    }

    /**
     * URL-encoded directory of index.php, e.g. "/Novavix%20Academy".
     * Empty string when installed at the document root.
     */
    public static function basePath(): string
    {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $base   = rtrim(dirname($script), '/');

        if ($base === '.' || $base === '/') {
            return '';
        }

        return self::encodePath($base);
    }

    /**
     * Percent-encode path segments that are not already URL-safe.
     */
    private static function encodePath(string $path): string
    {
        $segments = explode('/', $path);

        foreach ($segments as $index => $segment) {
            if ($segment === '') {
                continue;
            }

            if (!preg_match("/^[A-Za-z0-9\\-._~!$&'()*+,;=:@%]*$/", $segment)) {
                $segments[$index] = rawurlencode($segment);
            }
        }

        return implode('/', $segments);
    }

    public static function baseUrl(): string
    {
        $configured = Config::get('app.url');

        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }

        $scheme = self::isHttps() ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';

        return $scheme . '://' . $host . self::basePath();
    }

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }

        if (!self::isTrustedProxy((string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
            return false;
        }

        $forwarded = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
        if ($forwarded === '') {
            return false;
        }

        // A trusted proxy may forward a comma-separated chain. The value on the
        // right was set by the proxy closest to us.
        $parts = array_map('trim', explode(',', $forwarded));
        $proto = (string) end($parts);

        return $proto === 'https';
    }

    /**
     * Client IP. Forwarding headers are only honoured when REMOTE_ADDR is one
     * of the explicitly configured trusted proxies.
     */
    public static function ip(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

        if (!self::isTrustedProxy($remote)) {
            return $remote;
        }

        $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwarded === '') {
            return $remote;
        }

        $parts = array_reverse(array_map('trim', explode(',', $forwarded)));

        foreach ($parts as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                continue;
            }

            if (self::isTrustedProxy($candidate)) {
                continue;
            }

            return $candidate;
        }

        return $remote;
    }

    private static function isTrustedProxy(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }

        $proxies = Config::get('security.trusted_proxies', []);
        if (!is_array($proxies)) {
            return false;
        }

        foreach ($proxies as $proxy) {
            if (is_string($proxy) && self::ipInCidr($ip, trim($proxy))) {
                return true;
            }
        }

        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        if ($cidr === '') {
            return false;
        }

        if ($cidr === $ip) {
            return true;
        }

        if (strpos($cidr, '/') === false) {
            return false;
        }

        [$subnet, $bits] = explode('/', $cidr, 2);

        $ipBin  = @inet_pton($ip);
        $netBin = @inet_pton(trim($subnet));

        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $bits = (int) $bits;
        $max  = strlen($ipBin) * 8;

        if ($bits < 0 || $bits > $max) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $rem   = $bits % 8;

        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }

        if ($rem > 0) {
            $mask = (0xFF << (8 - $rem)) & 0xFF;

            return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
        }

        return true;
    }

    public static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));

        return isset($_SERVER[$key]) ? (string) $_SERVER[$key] : null;
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public static function query(string $key, $default = null)
    {
        return $_GET[$key] ?? $default;
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public static function post(string $key, $default = null)
    {
        return $_POST[$key] ?? $default;
    }

    public static function string(string $key, string $default = ''): string
    {
        $value = $_POST[$key] ?? $_GET[$key] ?? $default;

        return is_string($value) ? trim($value) : $default;
    }

    public static function isAjax(): bool
    {
        return strtolower((string) self::header('X-Requested-With')) === 'xmlhttprequest';
    }
}
