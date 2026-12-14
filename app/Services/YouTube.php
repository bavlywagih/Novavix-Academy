<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Strict YouTube URL validation for public lesson videos.
 *
 * Only well-known YouTube hosts and video URL shapes are accepted. The parsed
 * video id is used to build an embed URL on the privacy-enhanced domain, so a
 * stored value can never be rendered as an arbitrary iframe or link target.
 */
final class YouTube
{
    public const ID_PATTERN = '/^[A-Za-z0-9_-]{11}$/';

    /** @var array<int, string> Normalised host names (www. removed). */
    private const HOSTS = [
        'youtube.com',
        'm.youtube.com',
        'music.youtube.com',
        'youtube-nocookie.com',
        'youtu.be',
    ];

    /**
     * Extract a valid 11-character video id from a YouTube URL.
     */
    public static function videoId(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $url = trim($url);

        if ($url === '' || mb_strlen($url) > 2048) {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) !== 1) {
            return null;
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = preg_replace('/^www\./', '', $host) ?? $host;

        if (!in_array($host, self::HOSTS, true)) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');

        if ($host === 'youtu.be') {
            $id = trim($path, '/');

            return self::validId($id) ? $id : null;
        }

        if ($path === '/watch') {
            $query = [];
            parse_str((string) ($parts['query'] ?? ''), $query);
            $id = $query['v'] ?? '';

            return is_string($id) && self::validId($id) ? $id : null;
        }

        if (preg_match('#^/(?:embed|shorts|live|v)/([A-Za-z0-9_-]{11})/?$#', $path, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Privacy-enhanced embed URL for a valid YouTube URL, or null.
     */
    public static function embedUrl(?string $url): ?string
    {
        $id = self::videoId($url);

        if ($id === null) {
            return null;
        }

        return 'https://www.youtube-nocookie.com/embed/' . $id
            . '?rel=0&modestbranding=1&playsinline=1&enablejsapi=1&iv_load_policy=3&controls=0&hl=ar';
    }

    /**
     * Privacy-enhanced embed URL for an already validated video id.
     */
    public static function embedUrlForId(string $id): ?string
    {
        if (self::validId($id) !== true) {
            return null;
        }

        return 'https://www.youtube-nocookie.com/embed/' . $id
            . '?rel=0&modestbranding=1&playsinline=1&enablejsapi=1&iv_load_policy=3&controls=0&hl=ar';
    }

    private static function validId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * Public still image for a validated id, used as the player cover.
     *
     * Hosted on the YouTube image CDN and allowed explicitly by the CSP.
     */
    public static function thumbnailUrlForId(string $id, string $quality = 'maxresdefault'): ?string
    {
        if (self::validId($id) !== true) {
            return null;
        }

        $quality = in_array($quality, ['maxresdefault', 'sddefault', 'hqdefault'], true)
            ? $quality
            : 'hqdefault';

        return 'https://i.ytimg.com/vi/' . $id . '/' . $quality . '.jpg';
    }
}
