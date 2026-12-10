<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Private student submission files. Documents are kept in their original
 * format for grading; only the storage name changes. Nothing is served by the
 * web server, and every download goes through an ownership check.
 */
final class SubmissionMedia
{
    private const STORAGE_ROOT = 'storage/private/uploads';
    public const PATH_PATTERN = '/^submissions\/[1-9][0-9]*\/[1-9][0-9]*\/[a-f0-9]{32}\.(?:pdf|jpg|png|webp|zip|doc|docx|txt|xls|xlsx)$/';

    /** @var array<string, string> */
    private const TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/zip' => 'zip',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/plain'      => 'txt',
    ];

    /** @return array<string, mixed> */
    public static function store(array $file, int $assignmentId, int $userId): array
    {
        if ($assignmentId <= 0 || $userId <= 0) {
            return self::failure('invalid_target');
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($error !== UPLOAD_ERR_OK) {
            return self::failure(
                $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                    ? 'too_large'
                    : 'upload_failed'
            );
        }

        $source = (string) ($file['tmp_name'] ?? '');

        if ($source === '' || !is_file($source) || !self::isTrustedUpload($source)) {
            return self::failure('upload_failed');
        }

        $limit = (int) config('uploads.max_submission_mb', 20) * 1024 * 1024;
        $size = (int) ($file['size'] ?? 0);

        if ($size <= 0) {
            $size = (int) @filesize($source);
        }

        if ($limit > 0 && $size > $limit) {
            return self::failure('too_large');
        }

        $mime = self::detectMime($source);

        if ($mime === null || !isset(self::TYPES[$mime])) {
            return self::failure('invalid_type');
        }

        $extension = self::TYPES[$mime];
        $name = bin2hex(random_bytes(16));
        $relative = 'submissions/' . $assignmentId . '/' . $userId . '/' . $name . '.' . $extension;
        $absolute = self::storageRoot() . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);

        self::ensureDirectory(dirname($absolute));

        if (!self::moveUploaded($source, $absolute)
            || !is_file($absolute)
            || (int) filesize($absolute) <= 0
        ) {
            @unlink($absolute);

            return self::failure('store_failed');
        }

        return [
            'ok'   => true,
            'file' => [
                'original_name' => self::originalName($file),
                'path'          => $relative,
                'mime'          => $mime,
                'size_bytes'    => (int) filesize($absolute),
            ],
        ];
    }

    public static function isPath(string $path): bool
    {
        return preg_match(self::PATH_PATTERN, $path) === 1;
    }

    public static function absolutePath(string $relative): ?string
    {
        $relative = trim(str_replace('\\', '/', $relative));

        if (!self::isPath($relative)) {
            return null;
        }

        $root = self::storageRoot();
        $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $realRoot = realpath($root);
        $realFile = realpath($absolute);

        if (!$realRoot || !$realFile
            || !str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $realFile;
    }

    public static function deleteStored(?string $path): void
    {
        if (!is_string($path) || $path === '') {
            return;
        }

        $absolute = self::absolutePath($path);

        if ($absolute !== null && is_file($absolute)) {
            @unlink($absolute);
        }
    }

    public static function downloadName(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._\- \x{0600}-\x{06FF}]/u', '_', $name);

        return is_string($clean) && trim($clean) !== '' ? trim($clean) : 'submission';
    }

    private static function storageRoot(): string
    {
        return NV_BASE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::STORAGE_ROOT);
    }

    private static function detectMime(string $path): ?string
    {
        if (!function_exists('finfo_open')) {
            return null;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            return null;
        }

        $mime = finfo_file($finfo, $path);
        finfo_close($finfo);

        return is_string($mime) && $mime !== '' ? strtolower(trim($mime)) : null;
    }

    private static function originalName(array $file): string
    {
        $name = is_scalar($file['name'] ?? null) ? (string) $file['name'] : '';
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = is_string($name) ? trim($name) : '';

        if ($name === '') {
            return 'submission';
        }

        return mb_substr($name, 0, 190);
    }

    private static function isTrustedUpload(string $path): bool
    {
        if (is_uploaded_file($path)) {
            return true;
        }

        return PHP_SAPI === 'cli' && (string) config('app.env') === 'testing' && is_file($path);
    }

    private static function moveUploaded(string $source, string $destination): bool
    {
        if (is_uploaded_file($source)) {
            return @move_uploaded_file($source, $destination);
        }

        return @rename($source, $destination);
    }

    private static function ensureDirectory(string $path): void
    {
        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }
    }

    /** @return array{ok: false, error: string} */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'error' => $reason];
    }
}
