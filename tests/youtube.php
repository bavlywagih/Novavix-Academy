<?php

declare(strict_types=1);

/**
 * Phase 4 — Step 4: YouTube URL validation.
 * Run: php tests/youtube.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Services\YouTube;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function ytCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function ytExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

ytCheck('common watch and short URLs yield the same id', static function () {
    $id = 'dQw4w9WgXcQ';
    $urls = [
        'https://www.youtube.com/watch?v=' . $id,
        'http://youtube.com/watch?v=' . $id . '&t=30',
        'https://m.youtube.com/watch?v=' . $id,
        'https://music.youtube.com/watch?v=' . $id,
        'https://youtu.be/' . $id,
        'https://youtu.be/' . $id . '?t=10',
        'https://www.youtube.com/shorts/' . $id,
        'https://www.youtube.com/embed/' . $id,
        'https://www.youtube.com/live/' . $id,
        'https://www.youtube-nocookie.com/embed/' . $id,
    ];

    foreach ($urls as $url) {
        ytExpect(YouTube::videoId($url) === $id, 'rejected valid URL: ' . $url);
    }

    return count($urls) . ' forms';
});

ytCheck('the embed URL uses the privacy-enhanced host and fixed parameters', static function () {
    $embed = YouTube::embedUrl('https://youtu.be/dQw4w9WgXcQ');
    ytExpect($embed === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?rel=0&modestbranding=1&playsinline=1&enablejsapi=1&iv_load_policy=3&controls=0&hl=ar', 'embed mismatch: ' . (string) $embed);
    ytExpect(str_contains((string) $embed, 'youtube.com/watch') === false, 'embed leaked watch host');

    return 'nocookie';
});

ytCheck('non-YouTube and malformed URLs are rejected', static function () {
    $invalid = [
        '',
        '   ',
        'youtu.be/dQw4w9WgXcQ',
        '//youtu.be/dQw4w9WgXcQ',
        'javascript:alert(1)',
        'https://vimeo.com/123456',
        'https://example.com/watch?v=dQw4w9WgXcQ',
        'https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ',
        'https://notyoutube.com/watch?v=dQw4w9WgXcQ',
        'https://www.youtube.com/watch?v=short',
        'https://www.youtube.com/watch?v=',
        'https://www.youtube.com/watch',
        'https://www.youtube.com/channel/dQw4w9WgXcQ',
        'https://youtu.be/dQw4w9WgXcQ/extra',
        'https://youtu.be/abcdefghij',
        'ftp://youtube.com/watch?v=dQw4w9WgXcQ',
        'https://user:pass@youtube.com/watch?v=dQw4w9WgXcQ',
        'https://www.youtube.com/watch?v=dQw4w9WgXcQ&v=short',
    ];

    foreach ($invalid as $url) {
        ytExpect(YouTube::videoId($url) === null, 'accepted invalid URL: ' . $url);
    }

    ytExpect(YouTube::videoId(null) === null, 'accepted null');

    return count($invalid) . ' rejected';
});

ytCheck('ids are validated by exact length and allowed characters', static function () {
    ytExpect(YouTube::videoId('https://youtu.be/abcdefghij') === null, '10 characters accepted');
    ytExpect(YouTube::videoId('https://youtu.be/abcdefghijkl') === null, '12 characters accepted');
    ytExpect(YouTube::videoId('https://youtu.be/abc_def-123') === 'abc_def-123', 'valid symbols rejected');
    ytExpect(YouTube::videoId('https://youtu.be/abc+def-123') === null, 'plus accepted');

    return 'length + charset';
});

$passed = 0;
foreach ($results as $row) {
    echo ($row['ok'] ? '  [ok]   ' : '  [FAIL] ') . $row['name'] . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '') . PHP_EOL;
    $passed += $row['ok'] ? 1 : 0;
}

echo PHP_EOL . $passed . '/' . count($results) . " checks passed.\n";
exit($passed === count($results) ? 0 : 1);
