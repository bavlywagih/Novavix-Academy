<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Detects the ffmpeg binary once per request. WebM conversion is optional:
 * when ffmpeg is unavailable the platform keeps MP4 files untouched.
 */
final class MediaTool
{
    private static ?string $ffmpeg = null;
    private static bool $resolved = false;

    public static function ffmpeg(): ?string
    {
        if (self::$resolved) {
            return self::$ffmpeg;
        }

        self::$resolved = true;

        $configured = config('media.ffmpeg');

        if (is_string($configured) && $configured !== '') {
            if (is_file($configured)) {
                return self::$ffmpeg = $configured;
            }

            $resolved = self::resolveCommand($configured);
            if ($resolved !== null) {
                return self::$ffmpeg = $resolved;
            }
        }

        return self::$ffmpeg = self::resolveCommand('ffmpeg') ?? self::commonPath();
    }

    public static function version(): ?string
    {
        $binary = self::ffmpeg();

        if ($binary === null || !self::canExec()) {
            return null;
        }

        $output = [];
        $code   = 1;
        @exec(escapeshellarg($binary) . ' -version 2>&1', $output, $code);

        if ($code !== 0 || $output === []) {
            return null;
        }

        return trim((string) $output[0]);
    }

    public static function canExec(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return !in_array('exec', $disabled, true);
    }

    private static function resolveCommand(string $command): ?string
    {
        if (!self::canExec() || $command === '') {
            return null;
        }

        $output = [];
        $code   = 1;

        if (DIRECTORY_SEPARATOR === '\\') {
            @exec('where ' . escapeshellarg($command) . ' 2>NUL', $output, $code);
        } else {
            @exec('command -v ' . escapeshellarg($command) . ' 2>/dev/null', $output, $code);
        }

        foreach ($output as $line) {
            $line = trim($line);
            if ($line !== '' && is_file($line)) {
                return $line;
            }
        }

        return null;
    }

    private static function commonPath(): ?string
    {
        $candidates = [
            'C:/ffmpeg/bin/ffmpeg.exe',
            'C:/Program Files/ffmpeg/bin/ffmpeg.exe',
            '/usr/bin/ffmpeg',
            '/usr/local/bin/ffmpeg',
        ];

        // Apache may run under another account than the desktop user, so also
        // look through WinGet installs of every local profile.
        $roots = array_filter([
            (string) getenv('LOCALAPPDATA'),
            'C:/Users',
        ]);

        foreach ($roots as $root) {
            $pattern = $root === 'C:/Users'
                ? $root . '/*/AppData/Local/Microsoft/WinGet/Packages/Gyan.FFmpeg*/ffmpeg-*/bin/ffmpeg.exe'
                : $root . '/Microsoft/WinGet/Packages/Gyan.FFmpeg*/ffmpeg-*/bin/ffmpeg.exe';

            $matches = glob($pattern);
            if (is_array($matches)) {
                $candidates = array_merge($candidates, $matches);
            }
        }

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
