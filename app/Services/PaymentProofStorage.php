<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Private storage for manual payment receipts.
 *
 * Files live outside the web root:
 *   storage/private/uploads/orders/{orderId}/proofs/{32hex}.{ext}
 *
 * Only PDF, JPEG, PNG and WebP are accepted, the real MIME type is checked
 * with finfo, and the stored name is generated so the original client name
 * can never influence the path. Nothing is converted or resized: a receipt is
 * evidence and must stay byte-for-byte what the student uploaded.
 */
final class PaymentProofStorage
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** @var array<string, string> mime => extension */
    public const ALLOWED = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
    ];

    private const ROOT = 'storage/private/uploads';

    public static function pathPattern(): string
    {
        return '/^orders\/[1-9][0-9]{0,15}\/proofs\/[a-f0-9]{32}\.(?:pdf|jpg|png|webp)$/';
    }

    public static function storageRoot(): string
    {
        return NV_BASE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::ROOT);
    }

    /**
     * Resolve a relative proof path to an absolute file that really lives
     * inside private upload storage.
     */
    public static function absolutePath(string $relative): ?string
    {
        $relative = trim(str_replace('\\', '/', $relative));

        if ($relative === '' || preg_match(self::pathPattern(), $relative) !== 1) {
            return null;
        }

        $absolute = self::storageRoot() . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $realRoot = realpath(self::storageRoot());
        $realFile = realpath($absolute);

        if (!$realRoot || !$realFile
            || !str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $realFile;
    }

    /**
     * Validate and store one uploaded receipt for an order.
     *
     * @param array<string, mixed> $file One entry of $_FILES.
     * @return array<string, mixed>
     *   ['ok' => true, 'file' => ['path','mime','size','original_name']]
     *   or ['ok' => false, 'error' => string]
     */
    public static function store(int $orderId, array $file): array
    {
        if ($orderId <= 0) {
            return ['ok' => false, 'error' => 'invalid_order'];
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($error === UPLOAD_ERR_NO_FILE) {
            return ['ok' => false, 'error' => 'required'];
        }

        if ($error !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => $error === UPLOAD_ERR_INI_SIZE
                || $error === UPLOAD_ERR_FORM_SIZE
                ? 'too_large'
                : 'upload_failed'];
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);

        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['ok' => false, 'error' => 'upload_failed'];
        }

        if ($size <= 0) {
            return ['ok' => false, 'error' => 'invalid_type'];
        }

        if ($size > self::MAX_BYTES) {
            return ['ok' => false, 'error' => 'too_large'];
        }

        $mime = self::detectMime($tmp);

        if ($mime === null || !isset(self::ALLOWED[$mime])) {
            return ['ok' => false, 'error' => 'invalid_type'];
        }

        $extension = self::ALLOWED[$mime];
        $directory = self::directoryFor($orderId);

        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
            return ['ok' => false, 'error' => 'storage_failed'];
        }

        try {
            $name = bin2hex(random_bytes(16));
        } catch (\Throwable $exception) {
            return ['ok' => false, 'error' => 'storage_failed'];
        }

        $relative = 'orders/' . $orderId . '/proofs/' . $name . '.' . $extension;
        $absolute = $directory . DIRECTORY_SEPARATOR . $name . '.' . $extension;

        if (!@move_uploaded_file($tmp, $absolute)) {
            return ['ok' => false, 'error' => 'storage_failed'];
        }

        @chmod($absolute, 0640);

        if (self::absolutePath($relative) === null) {
            @unlink($absolute);

            return ['ok' => false, 'error' => 'storage_failed'];
        }

        return [
            'ok'   => true,
            'file' => [
                'path'          => $relative,
                'mime'          => $mime,
                'size'          => $size,
                'original_name' => self::originalName((string) ($file['name'] ?? '')),
            ],
        ];
    }

    public static function delete(string $relative): void
    {
        $absolute = self::absolutePath($relative);

        if ($absolute !== null && is_file($absolute)) {
            @unlink($absolute);
        }
    }

    private static function detectMime(string $path): ?string
    {
        if (class_exists(\finfo::class)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime  = $finfo->file($path);

            return is_string($mime) && $mime !== '' ? $mime : null;
        }

        if (function_exists('mime_content_type')) {
            $mime = mime_content_type($path);

            return is_string($mime) && $mime !== '' ? $mime : null;
        }

        return null;
    }

    private static function directoryFor(int $orderId): string
    {
        return self::storageRoot() . DIRECTORY_SEPARATOR . 'orders'
            . DIRECTORY_SEPARATOR . $orderId
            . DIRECTORY_SEPARATOR . 'proofs';
    }

    private static function originalName(string $name): string
    {
        $name = str_replace(["\r", "\n", "\0"], '', $name);
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name));

        if ($name === '') {
            $name = 'receipt';
        }

        return mb_substr($name, 0, 180);
    }
}
