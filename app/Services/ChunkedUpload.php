<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use Throwable;

/**
 * Resumable chunked uploads for large lesson videos.
 *
 * A client asks for a random token, uploads ordered chunks (4 MB each) and then
 * asks the server to assemble them. The token is bound to the actor, course,
 * lesson and original file name so another account cannot inject chunks. The
 * finished file is handed to the normal lesson-media pipeline, which still
 * performs MIME validation and WebM conversion.
 */
final class ChunkedUpload
{
    public const MAX_CHUNK_BYTES = 4194304;
    public const MAX_TOTAL_BYTES = 209715200;
    public const MAX_CHUNKS      = 512;
    public const TTL_SECONDS    = 86400;

    private const TOKEN_PATTERN = '/^[a-f0-9]{32}$/';

    public static function root(): string
    {
        return NV_BASE_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR
            . 'temp' . DIRECTORY_SEPARATOR . 'chunk-uploads';
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function init(int $actorId, int $courseId, int $lessonId, array $input): array
    {
        $name = self::cleanName($input['name'] ?? '');
        $size = (int) ($input['size'] ?? 0);
        $mime = trim((string) ($input['type'] ?? ''));

        if ($name === '' || $size <= 0 || $size > self::MAX_TOTAL_BYTES || $lessonId <= 0) {
            return ['ok' => false, 'error' => 'invalid'];
        }

        self::purgeExpired();

        try {
            $token = bin2hex(random_bytes(16));
            $dir   = self::root() . DIRECTORY_SEPARATOR . $token;

            if (!@mkdir($dir, 0770, true) && !is_dir($dir)) {
                return ['ok' => false, 'error' => 'storage'];
            }

            $meta = [
                'actor'      => $actorId,
                'course'     => $courseId,
                'lesson'     => $lessonId,
                'name'       => $name,
                'size'       => $size,
                'type'       => $mime,
                'chunks'     => max(1, (int) ceil($size / self::MAX_CHUNK_BYTES)),
                'created_at' => time(),
            ];

            if (file_put_contents($dir . DIRECTORY_SEPARATOR . 'meta.json', json_encode($meta)) === false) {
                self::removeDir($dir);

                return ['ok' => false, 'error' => 'storage'];
            }

            return ['ok' => true, 'token' => $token, 'chunk_size' => self::MAX_CHUNK_BYTES];
        } catch (Throwable $exception) {
            Logger::error('chunked_upload.init_failed', ['message' => $exception->getMessage()]);

            return ['ok' => false, 'error' => 'server'];
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $file one $_FILES entry
     * @return array<string, mixed>
     */
    public static function chunk(int $actorId, int $courseId, int $lessonId, array $input, array $file): array
    {
        $meta = self::meta($actorId, $courseId, $lessonId, (string) ($input['token'] ?? ''));

        if ($meta === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $index = (int) ($input['index'] ?? -1);

        if ($index < 0 || $index >= (int) $meta['chunks']) {
            return ['ok' => false, 'error' => 'index'];
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        $trusted = PHP_SAPI === 'cli' && (string) config('app.env', '') === 'testing' && is_file($tmp);

        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || (int) ($file['size'] ?? 0) <= 0
            || (int) $file['size'] > self::MAX_CHUNK_BYTES
            || (!is_uploaded_file($tmp) && !$trusted)
        ) {
            return ['ok' => false, 'error' => 'chunk'];
        }

        $dir = self::dirFor((string) $input['token']);

        if ($dir === null
            || !self::moveChunk($tmp, $dir . DIRECTORY_SEPARATOR . $index . '.part')
        ) {
            return ['ok' => false, 'error' => 'storage'];
        }

        return ['ok' => true, 'index' => $index, 'chunks' => (int) $meta['chunks']];
    }

    /**
     * Assemble the chunks and register the file through the existing pipeline.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function complete(int $actorId, int $courseId, int $lessonId, array $input): array
    {
        $token = (string) ($input['token'] ?? '');
        $meta  = self::meta($actorId, $courseId, $lessonId, $token);

        if ($meta === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $dir = self::dirFor($token);

        if ($dir === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $assembled = $dir . DIRECTORY_SEPARATOR . 'assembled';

        try {
            $out = fopen($assembled, 'wb');

            if ($out === false) {
                return ['ok' => false, 'error' => 'storage'];
            }

            $total = 0;

            for ($index = 0; $index < (int) $meta['chunks']; $index++) {
                $part = $dir . DIRECTORY_SEPARATOR . $index . '.part';

                if (!is_file($part)) {
                    fclose($out);
                    @unlink($assembled);

                    return ['ok' => false, 'error' => 'incomplete'];
                }

                $in = fopen($part, 'rb');

                if ($in === false) {
                    fclose($out);

                    return ['ok' => false, 'error' => 'storage'];
                }

                while (!feof($in)) {
                    $buffer = fread($in, 1048576);

                    if ($buffer === false) {
                        break;
                    }

                    $total += strlen($buffer);
                    fwrite($out, $buffer);
                }

                fclose($in);
            }

            fclose($out);

            if ($total <= 0 || $total > self::MAX_TOTAL_BYTES || $total !== (int) $meta['size']) {
                @unlink($assembled);

                return ['ok' => false, 'error' => 'incomplete'];
            }

            $result = AdminCourseContent::uploadFiles($actorId, $courseId, $lessonId, [[
                'name'     => (string) $meta['name'],
                'type'     => (string) $meta['type'],
                'tmp_name' => $assembled,
                'error'    => UPLOAD_ERR_OK,
                'size'     => $total,
            ]], true);

            if (($result['ok'] ?? false) === true) {
                self::removeDir($dir);
            }

            return $result;
        } catch (Throwable $exception) {
            Logger::error('chunked_upload.complete_failed', [
                'actor_id' => $actorId,
                'course_id' => $courseId,
                'message'  => $exception->getMessage(),
            ]);

            return ['ok' => false, 'error' => 'server'];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function meta(int $actorId, int $courseId, int $lessonId, string $token): ?array
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        $dir = self::dirFor($token);

        if ($dir === null) {
            return null;
        }

        $raw = @file_get_contents($dir . DIRECTORY_SEPARATOR . 'meta.json');
        $meta = $raw === false ? null : json_decode($raw, true);

        if (!is_array($meta)
            || (int) ($meta['actor'] ?? 0) !== $actorId
            || (int) ($meta['course'] ?? 0) !== $courseId
            || (int) ($meta['lesson'] ?? 0) !== $lessonId
            || (int) ($meta['chunks'] ?? 0) < 1
            || (int) ($meta['chunks'] ?? 0) > self::MAX_CHUNKS
        ) {
            return null;
        }

        return $meta;
    }

    private static function dirFor(string $token): ?string
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        $dir = self::root() . DIRECTORY_SEPARATOR . $token;

        return is_dir($dir) ? $dir : null;
    }

    private static function moveChunk(string $source, string $destination): bool
    {
        if (is_uploaded_file($source)) {
            return @move_uploaded_file($source, $destination);
        }

        return @copy($source, $destination);
    }

    private static function cleanName($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $name = basename(str_replace('\\', '/', trim((string) $value)));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';

        return mb_substr($name, 0, 180);
    }

    private static function purgeExpired(): void
    {
        $root = self::root();

        if (!is_dir($root)) {
            return;
        }

        foreach ((array) glob($root . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) as $dir) {
            $meta = @file_get_contents($dir . DIRECTORY_SEPARATOR . 'meta.json');
            $data = $meta === false ? null : json_decode($meta, true);
            $created = is_array($data) ? (int) ($data['created_at'] ?? 0) : 0;

            if ($created <= 0 || $created + self::TTL_SECONDS < time()) {
                self::removeDir($dir);
            }
        }
    }

    private static function removeDir(string $dir): void
    {
        foreach ((array) glob($dir . DIRECTORY_SEPARATOR . '*') as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        @rmdir($dir);
    }
}
