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
    public const PATH_PATTERN = '/^(?:submissions|resources)\/[1-9][0-9]*\/[1-9][0-9]*\/[a-f0-9]{32}\.(?:pdf|jpg|png|webp|zip|doc|docx|txt|xls|xlsx)$/';

    /** Supported extensions in canonical order. */
    public const ALLOWED_EXTENSIONS = ['pdf', 'jpg', 'png', 'webp', 'zip', 'doc', 'docx', 'xls', 'xlsx', 'txt'];

    /** @var array<string, string> */
    private const TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/zip' => 'zip',
        'application/x-zip-compressed' => 'zip',
        'application/x-zip' => 'zip',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/plain'      => 'txt',
    ];

    /**
     * Optional $policy keys: max_mb (positive int, clamped to the global
     * limit) and allowed_types (list of extensions; empty means all).
     *
     * @param array<string, mixed> $policy
     * @return array<string, mixed>
     */
    public static function store(array $file, int $assignmentId, int $userId, array $policy = []): array
    {
        return self::storeIn('submissions', $file, $assignmentId, $userId, $policy);
    }

    /**
     * Store an instructor-provided assignment attachment under the private
     * resources root. Same MIME/extension/size checks apply.
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public static function storeResource(array $file, int $assignmentId, int $userId, array $policy = []): array
    {
        return self::storeIn('resources', $file, $assignmentId, $userId, $policy);
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    private static function storeIn(string $bucket, array $file, int $assignmentId, int $userId, array $policy = []): array
    {
        if ($assignmentId <= 0 || $userId <= 0 || !in_array($bucket, ['submissions', 'resources'], true)) {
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

        $limitMb = (int) config('uploads.max_submission_mb', 20);
        $policyMb = isset($policy['max_mb']) ? (int) $policy['max_mb'] : 0;

        if ($policyMb > 0 && ($limitMb <= 0 || $policyMb < $limitMb)) {
            $limitMb = $policyMb;
        }

        $limit = $limitMb * 1024 * 1024;
        $size = (int) ($file['size'] ?? 0);

        if ($size <= 0) {
            $size = (int) @filesize($source);
        }

        if ($limit > 0 && $size > $limit) {
            return self::failure('too_large');
        }

        $mime = self::detectMime($source);
        $declared = is_scalar($file['name'] ?? null) ? strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) : '';

        // Some Windows finfo builds report ZIP files as octet-stream; accept a
        // ZIP only when the extension and the local file header both agree.
        if ($declared === 'zip' && ($mime === null || !isset(self::TYPES[$mime]) || self::TYPES[$mime] !== 'zip')) {
            $head = @file_get_contents($source, false, null, 0, 4);

            if (is_string($head) && str_starts_with($head, "PK\x03\x04")) {
                $mime = 'application/zip';
            }
        }

        if ($mime === null || !isset(self::TYPES[$mime])) {
            return self::failure('invalid_type');
        }

        $extension = self::TYPES[$mime];
        $allowed = self::normalizeTypes($policy['allowed_types'] ?? []);

        if ($allowed !== [] && !in_array($extension, $allowed, true)) {
            return self::failure('invalid_type');
        }
        $name = bin2hex(random_bytes(16));
        $relative = $bucket . '/' . $assignmentId . '/' . $userId . '/' . $name . '.' . $extension;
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

    /**
     * Canonical list of allowed extensions. Unknown tokens are dropped; an
     * empty list means every supported type is allowed.
     *
     * @param mixed $value
     * @return array<int, string>
     */
    public static function normalizeTypes($value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (!is_array($value)) {
            return [];
        }

        $picked = [];

        foreach ($value as $token) {
            if (!is_scalar($token)) {
                continue;
            }

            $token = strtolower(trim((string) $token));

            if ($token === 'jpeg') {
                $token = 'jpg';
            }

            if (in_array($token, self::ALLOWED_EXTENSIONS, true)) {
                $picked[$token] = true;
            }
        }

        return array_values(array_filter(
            self::ALLOWED_EXTENSIONS,
            static fn (string $extension): bool => isset($picked[$extension])
        ));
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
