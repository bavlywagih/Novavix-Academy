<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Private course media pipeline.
 *
 * Files never live under the public document root. Course covers are WebP
 * files under storage/private/uploads/courses/covers. Lesson media is grouped
 * by course and lesson:
 *
 *   storage/private/uploads/courses/{course}/lessons/{lesson}/images
 *   storage/private/uploads/courses/{course}/lessons/{lesson}/videos
 *   storage/private/uploads/courses/{course}/lessons/{lesson}/thumbs
 *
 * Images are re-encoded to WebP with GD and get a 400px preview. Uploaded
 * videos are converted to WebM with ffmpeg when it is available; if conversion
 * fails the original upload is kept and served instead.
 */
final class CourseMedia
{
    public const COVER_PATH_PATTERN = '/^courses\/covers\/[a-f0-9]{32}\.webp$/';
    public const PATH_COVER_PATH_PATTERN = '/^paths\/covers\/[a-f0-9]{32}\.webp$/';
    public const LESSON_PATH_PATTERN = '/^courses\/[1-9][0-9]*\/lessons\/[1-9][0-9]*\/(?:images|videos|thumbs)\/[a-f0-9]{32}\.(?:webp|mp4|mov|webm)$/';
    public const LIBRARY_PATH_PATTERN = '/^library\/(?:images|videos|thumbs)\/[a-f0-9]{32}\.(?:webp|mp4|mov|webm)$/';

    private const STORAGE_ROOT = 'storage/private/uploads';
    private const THUMB_WIDTH = 400;
    private const MAX_PIXELS = 30000000;

    public static function storageRoot(): string
    {
        return NV_BASE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::STORAGE_ROOT);
    }

    public static function absolutePath(string $relative): ?string
    {
        $relative = trim(str_replace('\\', '/', $relative));

        if ($relative === ''
            || strpos($relative, '..') !== false
            || preg_match('#^[A-Za-z0-9_\-./]+$#', $relative) !== 1
        ) {
            return null;
        }

        $absolute = self::storageRoot() . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $realRoot = realpath(self::storageRoot());
        $realFile = realpath($absolute);

        if (!$realRoot || !$realFile
            || ($realFile !== $realRoot
                && !str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR))
        ) {
            return null;
        }

        return $realFile;
    }

    public static function coverUrl(int $courseId, ?string $path): string
    {
        if ($courseId <= 0 || $path === null || !self::isCoverPath($path)) {
            return '';
        }

        return url('media/course/' . $courseId . '/cover') . '?v=' . substr(sha1($path), 0, 10);
    }

    public static function pathCoverUrl(int $pathId, ?string $path): string
    {
        if ($pathId <= 0 || $path === null || !self::isPathCoverPath($path)) {
            return '';
        }

        return url('media/path/' . $pathId . '/cover') . '?v=' . substr(sha1($path), 0, 10);
    }

    public static function lessonFileUrl(int $fileId): string
    {
        return $fileId > 0 ? url('media/lesson/' . $fileId) : '';
    }

    public static function lessonThumbUrl(int $fileId): string
    {
        return $fileId > 0 ? url('media/thumb/' . $fileId) : '';
    }

    public static function isCoverPath(string $path): bool
    {
        return preg_match(self::COVER_PATH_PATTERN, $path) === 1;
    }

    public static function isPathCoverPath(string $path): bool
    {
        return preg_match(self::PATH_COVER_PATH_PATTERN, $path) === 1;
    }

    public static function isLessonPath(string $path): bool
    {
        return preg_match(self::LESSON_PATH_PATTERN, $path) === 1;
    }

    public static function isLibraryPath(string $path): bool
    {
        return preg_match(self::LIBRARY_PATH_PATTERN, $path) === 1;
    }

    /**
     * Validate and store a single course cover.
     *
     * @param array<string, mixed> $file One entry of $_FILES.
     * @return array<string, mixed>
     */
    public static function storeCourseCover(array $file): array
    {
        $image = self::storeImage($file, 'courses/covers', 'courses/covers/thumbs', 'cover');

        if (($image['ok'] ?? false) !== true) {
            return $image;
        }

        // A catalogue cover is a single image; no separate preview is needed.
        // Remove the generated thumbnail so it does not become an orphan.
        $thumb = (string) ($image['file']['thumb_path'] ?? '');

        if ($thumb !== '') {
            self::deleteStored($thumb);
            $image['file']['thumb_path'] = null;
        }

        return $image;
    }

    /**
     * Validate and store a learning-path cover using the same WebP pipeline.
     *
     * @param array<string, mixed> $file One entry of $_FILES.
     * @return array<string, mixed>
     */
    public static function storePathCover(array $file): array
    {
        $image = self::storeImage($file, 'paths/covers', 'paths/covers/thumbs', 'cover');

        if (($image['ok'] ?? false) !== true) {
            return $image;
        }

        $thumb = (string) ($image['file']['thumb_path'] ?? '');

        if ($thumb !== '') {
            self::deleteStored($thumb);
            $image['file']['thumb_path'] = null;
        }

        return $image;
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public static function storeLessonFile(array $file, int $courseId, int $lessonId, bool $trusted = false): array
    {
        if ($courseId <= 0 || $lessonId <= 0) {
            return self::failure('invalid_target');
        }

        $mime = self::detectMime(self::uploadedPath($file));

        if ($mime === null) {
            return self::failure('invalid_type');
        }

        $imageTypes = self::mimeList('uploads.image_types', ['image/jpeg', 'image/png', 'image/webp']);
        $videoTypes = self::mimeList('uploads.video_types', ['video/mp4', 'video/webm', 'video/quicktime']);

        if (in_array($mime, $imageTypes, true)) {
            $image = self::storeImage(
                $file,
                'courses/' . $courseId . '/lessons/' . $lessonId . '/images',
                'courses/' . $courseId . '/lessons/' . $lessonId . '/thumbs',
                'image'
            );

            if (($image['ok'] ?? false) !== true) {
                return $image;
            }

            $image['file']['kind'] = 'image';

            return $image;
        }

        if (in_array($mime, $videoTypes, true)) {
            return self::storeVideo(
                $file,
                'courses/' . $courseId . '/lessons/' . $lessonId . '/videos',
                $mime,
                $trusted
            );
        }

        return self::failure('invalid_type');
    }

    /**
     * Store one reusable library file. The image/video pipeline is identical
     * to lesson media; only the private directory differs.
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public static function storeLibraryFile(array $file): array
    {
        $mime = self::detectMime(self::uploadedPath($file));

        if ($mime === null) {
            return self::failure('invalid_type');
        }

        $imageTypes = self::mimeList('uploads.image_types', ['image/jpeg', 'image/png', 'image/webp']);
        $videoTypes = self::mimeList('uploads.video_types', ['video/mp4', 'video/webm', 'video/quicktime']);

        if (in_array($mime, $imageTypes, true)) {
            return self::storeImage($file, 'library/images', 'library/thumbs', 'image');
        }

        if (in_array($mime, $videoTypes, true)) {
            return self::storeVideo($file, 'library/videos', $mime);
        }

        return self::failure('invalid_type');
    }

    /**
     * Copy an existing library item into a lesson's private directory. The
     * copy has independent paths so deleting either side never affects the
     * other. Returns a file row ready for nv_course_lesson_files.
     *
     * @param array<string, mixed> $media
     * @return array<string, mixed>
     */
    public static function copyLibraryToLesson(array $media, int $courseId, int $lessonId): array
    {
        if ($courseId <= 0 || $lessonId <= 0) {
            return self::failure('invalid_target');
        }

        $kind = (string) ($media['kind'] ?? '');
        $sourceRel = (string) ($media['path'] ?? '');
        $thumbRel = isset($media['thumb_path']) && $media['thumb_path'] !== null
            ? (string) $media['thumb_path']
            : '';

        if (!in_array($kind, ['image', 'video'], true)
            || !self::isLibraryPath($sourceRel)
            || ($thumbRel !== '' && !self::isLibraryPath($thumbRel))
        ) {
            return self::failure('file_missing');
        }

        $source = self::absolutePath($sourceRel);
        $thumbSource = $thumbRel === '' ? null : self::absolutePath($thumbRel);

        if ($source === null || ($kind === 'image' && $thumbSource === null)) {
            return self::failure('file_missing');
        }

        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        $allowed = $kind === 'image' ? ['webp'] : ['mp4', 'mov', 'webm'];

        if (!in_array($extension, $allowed, true)) {
            return self::failure('invalid_type');
        }

        $name = bin2hex(random_bytes(16));
        $directory = 'courses/' . $courseId . '/lessons/' . $lessonId
            . ($kind === 'image' ? '/images' : '/videos');
        $rel = $directory . '/' . $name . '.' . $extension;
        $abs = self::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);

        self::ensureDirectory(dirname($abs));

        if (!@copy($source, $abs) || !is_file($abs) || (int) filesize($abs) <= 0) {
            @unlink($abs);

            return self::failure('store_failed');
        }

        $thumb = null;

        if ($kind === 'image') {
            $thumb = 'courses/' . $courseId . '/lessons/' . $lessonId . '/thumbs/' . $name . '.webp';
            $absThumb = self::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $thumb);
            self::ensureDirectory(dirname($absThumb));

            if (!@copy((string) $thumbSource, $absThumb)
                || !is_file($absThumb)
                || (int) filesize($absThumb) <= 0
            ) {
                @unlink($abs);
                @unlink($absThumb);

                return self::failure('store_failed');
            }
        }

        return [
            'ok'   => true,
            'file' => [
                'kind'             => $kind,
                'original_name'    => (string) ($media['original_name'] ?? ''),
                'path'             => $rel,
                'thumb_path'       => $thumb,
                'mime'             => (string) ($media['mime'] ?? ''),
                'size_bytes'       => (int) filesize($abs),
                'width'            => $media['width'] === null ? null : (int) $media['width'],
                'height'           => $media['height'] === null ? null : (int) $media['height'],
                'duration_seconds' => $media['duration_seconds'] === null
                    ? null
                    : (int) $media['duration_seconds'],
                'state'            => 'ready',
                'error_message'    => null,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    private static function storeImage(array $file, string $directory, string $thumbDirectory, string $kind): array
    {
        $upload = self::validateUpload($file, 'uploads.max_image_mb', 8);

        if (($upload['ok'] ?? false) !== true) {
            return $upload;
        }

        $source = (string) $upload['path'];
        $mime   = (string) $upload['mime'];
        $imageTypes = self::mimeList('uploads.image_types', ['image/jpeg', 'image/png', 'image/webp']);

        if (!in_array($mime, $imageTypes, true)) {
            return self::failure('invalid_type');
        }

        if (!function_exists('imagewebp') || (imagetypes() & IMG_WEBP) === 0) {
            return self::failure('webp_unavailable');
        }

        $info = @getimagesize($source);

        if (!is_array($info) || (int) $info[0] <= 0 || (int) $info[1] <= 0) {
            return self::failure('invalid_image');
        }

        $width  = (int) $info[0];
        $height = (int) $info[1];

        if ($width * $height > self::MAX_PIXELS) {
            return self::failure('image_too_large');
        }

        $contents = @file_get_contents($source);
        $resource = $contents === false ? false : @imagecreatefromstring($contents);

        if ($resource === false) {
            return self::failure('invalid_image');
        }

        $maxWidth = self::maxImageWidth();
        $full     = self::resize($resource, $maxWidth);
        $thumb    = self::resize($resource, self::THUMB_WIDTH);

        $name  = bin2hex(random_bytes(16));
        $rel   = $directory . '/' . $name . '.webp';
        $relT  = $thumbDirectory . '/' . $name . '.webp';
        $abs   = self::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $absT  = self::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relT);

        self::ensureDirectory(dirname($abs));
        self::ensureDirectory(dirname($absT));

        $quality = (int) config('media.webp_quality', 82);
        $quality = max(40, min(95, $quality));

        $thumbWidth  = (int) imagesx($thumb);
        $thumbHeight = (int) imagesy($thumb);

        $okFull  = imagewebp($full, $abs, $quality);
        $okThumb = imagewebp($thumb, $absT, $quality);

        self::destroy($full);
        self::destroy($thumb);

        if ($full !== $resource) {
            self::destroy($resource);
        }

        if (!$okFull || !$okThumb || !is_file($abs) || !is_file($absT)) {
            @unlink($abs);
            @unlink($absT);

            return self::failure('encode_failed');
        }

        return [
            'ok'   => true,
            'file' => [
                'kind'             => $kind,
                'original_name'    => self::originalName($file),
                'path'             => $rel,
                'thumb_path'       => $relT,
                'mime'             => 'image/webp',
                'size_bytes'       => (int) filesize($abs),
                'width'            => $thumbWidth,
                'height'           => $thumbHeight,
                'duration_seconds' => null,
                'state'            => 'ready',
                'error_message'    => null,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    private static function storeVideo(array $file, string $directory, string $mime, bool $trusted = false): array
    {
        $upload = self::validateUpload(
            $file,
            $trusted ? 'uploads.max_chunked_video_mb' : 'uploads.max_video_mb',
            $trusted ? 200 : 40,
            $trusted
        );

        if (($upload['ok'] ?? false) !== true) {
            return $upload;
        }

        $source = (string) $upload['path'];
        $extension = self::videoExtension($mime, (string) $upload['name']);
        $name = bin2hex(random_bytes(16));
        $relOriginal = $directory . '/' . $name . '.' . $extension;
        $absOriginal = self::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relOriginal);

        self::ensureDirectory(dirname($absOriginal));

        if (!self::moveUploaded($source, $absOriginal)) {
            return self::failure('store_failed');
        }

        $duration = MediaTool::probeDuration($absOriginal);
        $result = [
            'kind'             => 'video',
            'original_name'    => self::originalName($file),
            'path'             => $relOriginal,
            'thumb_path'       => null,
            'mime'             => $mime,
            'size_bytes'       => (int) filesize($absOriginal),
            'width'            => null,
            'height'           => null,
            'duration_seconds' => $duration,
            'state'            => 'ready',
            'error_message'    => null,
        ];

        if ($extension === 'webm') {
            return ['ok' => true, 'file' => $result];
        }

        if (!(bool) config('media.webm_enabled', true)) {
            $result['state'] = 'ready';
            $result['error_message'] = null;

            return ['ok' => true, 'file' => $result];
        }

        $ffmpeg = MediaTool::ffmpeg();

        if ($ffmpeg === null || !MediaTool::canExec()) {
            $result['state'] = 'failed';
            $result['error_message'] = 'ffmpeg_unavailable';

            return ['ok' => true, 'file' => $result];
        }

        $relWebm = $directory . '/' . $name . '.webm';
        $absWebm = self::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relWebm);

        $output = [];
        $code   = 1;
        $command = escapeshellarg($ffmpeg)
            . ' -y -i ' . escapeshellarg($absOriginal)
            . ' -c:v libvpx-vp9 -b:v 0 -crf 32 -deadline realtime -cpu-used 8'
            . ' -c:a libopus -b:a 96k '
            . escapeshellarg($absWebm) . ' 2>&1';

        @exec($command, $output, $code);

        if ($code !== 0 || !is_file($absWebm) || (int) filesize($absWebm) <= 0) {
            @unlink($absWebm);
            $result['state'] = 'failed';
            $result['error_message'] = 'conversion_failed';

            return ['ok' => true, 'file' => $result];
        }

        $webmDuration = MediaTool::probeDuration($absWebm);

        // Release the original only after a verified WebM exists. A failed
        // conversion above always leaves the original in place.
        @unlink($absOriginal);

        return [
            'ok'   => true,
            'file' => [
                'kind'             => 'video',
                'original_name'    => self::originalName($file),
                'path'             => $relWebm,
                'thumb_path'       => null,
                'mime'             => 'video/webm',
                'size_bytes'       => (int) filesize($absWebm),
                'width'            => null,
                'height'           => null,
                'duration_seconds' => $webmDuration ?? $duration,
                'state'            => 'ready',
                'error_message'    => null,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    private static function validateUpload(array $file, string $maxKey, int $defaultMb, bool $trusted = false): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($error !== UPLOAD_ERR_OK) {
            return self::failure($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                ? 'too_large'
                : 'upload_failed');
        }

        $path = (string) ($file['tmp_name'] ?? '');

        if ($path === '' || !is_file($path)) {
            return self::failure('upload_failed');
        }

        if (!self::isTrustedUpload($path, $trusted)) {
            return self::failure('upload_failed');
        }

        $limit = (int) config($maxKey, $defaultMb) * 1024 * 1024;
        $size  = (int) ($file['size'] ?? 0);

        if ($size <= 0) {
            $size = (int) @filesize($path);
        }

        if ($limit > 0 && $size > $limit) {
            return self::failure('too_large');
        }

        $mime = self::detectMime($path);

        if ($mime === null) {
            return self::failure('invalid_type');
        }

        return [
            'ok'   => true,
            'path' => $path,
            'mime' => $mime,
            'name' => self::originalName($file),
            'size' => $size,
        ];
    }

    private static function isTrustedUpload(string $path, bool $trusted = false): bool
    {
        if (is_uploaded_file($path)) {
            return true;
        }

        if ($trusted && is_file($path)) {
            return true;
        }

        return PHP_SAPI === 'cli' && (string) config('app.env') === 'testing' && is_file($path);
    }

    private static function moveUploaded(string $source, string $destination): bool
    {
        if (is_uploaded_file($source)) {
            return @move_uploaded_file($source, $destination);
        }

        return @copy($source, $destination);
    }

    private static function uploadedPath(array $file): string
    {
        $path = (string) ($file['tmp_name'] ?? '');

        return $path !== '' && is_file($path) ? $path : '';
    }

    private static function detectMime(string $path): ?string
    {
        if ($path === '' || !is_file($path) || !class_exists(\finfo::class)) {
            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($path);

        if (!is_string($mime)) {
            return null;
        }

        $mime = strtolower(trim(explode(';', $mime)[0]));

        return $mime === '' ? null : $mime;
    }

    /**
     * @return array<int, string>
     */
    private static function mimeList(string $key, array $default): array
    {
        $value = config($key, $default);

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : $default;
    }

    private static function maxImageWidth(): int
    {
        $widths = config('media.image_widths', [400, 900, 1600]);

        if (!is_array($widths) || $widths === []) {
            return 1600;
        }

        $max = 0;

        foreach ($widths as $width) {
            $max = max($max, (int) $width);
        }

        return max(400, min(2400, $max));
    }

    /**
     * @param resource|\GdImage $resource
     * @return resource|\GdImage
     */
    private static function resize($resource, int $maxWidth)
    {
        $width  = (int) imagesx($resource);
        $height = (int) imagesy($resource);

        if ($width <= $maxWidth) {
            $copy = imagecreatetruecolor($width, $height);
            imagealphablending($copy, false);
            imagesavealpha($copy, true);
            imagecopy($copy, $resource, 0, 0, 0, 0, $width, $height);

            return $copy;
        }

        $newWidth  = $maxWidth;
        $newHeight = max(1, (int) round($height * ($maxWidth / $width)));
        $copy      = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagecopyresampled($copy, $resource, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $copy;
    }

    /** @param resource|\GdImage $resource */
    private static function destroy($resource): void
    {
        if ($resource instanceof \GdImage || is_resource($resource)) {
            imagedestroy($resource);
        }
    }

    private static function ensureDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (!@mkdir($path, 0750, true) && !is_dir($path)) {
            throw new RuntimeException('Unable to create the private media directory.');
        }
    }

    private static function originalName(array $file): string
    {
        $name = (string) ($file['name'] ?? 'file');
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? 'file';

        return mb_substr($name === '' ? 'file' : $name, 0, 255);
    }

    private static function videoExtension(string $mime, string $name): string
    {
        if ($mime === 'video/webm') {
            return 'webm';
        }

        if ($mime === 'video/quicktime') {
            return 'mov';
        }

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return in_array($extension, ['mp4', 'mov', 'webm'], true) ? $extension : 'mp4';
    }

    /**
     * Remove a stored file and its thumbnail. Missing files are ignored.
     */
    public static function deleteStored(?string $path, ?string $thumb = null): void
    {
        foreach ([$path, $thumb] as $relative) {
            if (!is_string($relative) || $relative === '') {
                continue;
            }

            $absolute = self::absolutePath($relative);

            if ($absolute !== null && is_file($absolute)) {
                @unlink($absolute);
            }
        }
    }

    /**
     * @return array{ok: false, error: string}
     */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'error' => $reason];
    }
}
