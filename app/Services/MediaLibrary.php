<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Reusable private media library.
 *
 * Uploads use the same image/video pipeline as lesson media but live under
 * storage/private/uploads/library. Attaching copies the bytes into the target
 * lesson directory, so lesson deletion and library deletion are independent.
 * All reads need courses.view; all writes need courses.manage and re-check
 * authorization inside their transaction.
 */
final class MediaLibrary
{
    public const MAX_BATCH = 20;
    public const MAX_ITEMS = 500;

    /** @return array<string, mixed> */
    public static function list(int $actorUserId, string $kind = ''): array
    {
        $auth = AdminCourseContent::authorizeRead($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        if (!self::supported()) {
            return ['ok' => true, 'items' => [], 'supported' => false];
        }

        $kind = in_array($kind, ['image', 'video'], true) ? $kind : '';
        $where = $kind === '' ? '' : ' WHERE kind = ?';
        $params = $kind === '' ? [] : [$kind];

        $rows = Database::fetchAll(
            'SELECT id, kind, original_name, mime, size_bytes, width, height,
                    duration_seconds, state, error_message, created_at
             FROM nv_media_library' . $where . '
             ORDER BY id DESC
             LIMIT ' . self::MAX_ITEMS,
            $params
        );

        return [
            'ok'        => true,
            'supported' => true,
            'items'     => array_map(static fn (array $row): array => self::output($row), $rows),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<string, mixed>
     */
    public static function upload(int $actorUserId, array $files): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($files === []) {
            return self::validation(['files' => 'required']);
        }

        if (count($files) > self::MAX_BATCH) {
            return self::validation(['files' => 'too_many']);
        }

        if (!self::supported()) {
            return self::failure('unavailable');
        }

        $stored = [];

        try {
            $result = Database::transaction(static function () use ($actorUserId, $files, &$stored): array {
                $auth = AdminCourseContent::authorizeWrite($actorUserId);

                if (($auth['ok'] ?? false) !== true) {
                    return $auth;
                }

                $existing = (int) Database::scalar('SELECT COUNT(*) FROM nv_media_library');

                if ($existing + count($files) > self::MAX_ITEMS) {
                    return self::validation(['files' => 'too_many']);
                }

                $error = null;

                foreach ($files as $file) {
                    $storedFile = CourseMedia::storeLibraryFile($file);

                    if (($storedFile['ok'] ?? false) !== true) {
                        $error = (string) ($storedFile['error'] ?? 'invalid_file');
                        break;
                    }

                    $stored[] = (array) $storedFile['file'];
                }

                if ($error !== null) {
                    return self::validation(['files' => $error]);
                }

                $ids = [];

                foreach ($stored as $file) {
                    $affected = Database::execute(
                        'INSERT INTO nv_media_library
                            (kind, original_name, path, thumb_path, mime, size_bytes,
                             width, height, duration_seconds, state, error_message, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            $file['kind'],
                            $file['original_name'],
                            $file['path'],
                            $file['thumb_path'],
                            $file['mime'],
                            $file['size_bytes'],
                            $file['width'],
                            $file['height'],
                            $file['duration_seconds'],
                            $file['state'],
                            $file['error_message'],
                            $actorUserId,
                        ]
                    );

                    if ($affected !== 1) {
                        throw new RuntimeException('Media library insert affected an unexpected row count.');
                    }

                    $id = Database::lastInsertId();
                    $ids[] = $id;

                    AdminAudit::record(
                        $actorUserId,
                        AdminAudit::MEDIA_LIBRARY_UPDATE,
                        $id,
                        ['entity' => 'media_library', 'operation' => 'upload', 'entity_id' => $id]
                    );
                }

                return ['ok' => true, 'ids' => $ids];
            });
        } catch (Throwable $exception) {
            foreach ($stored as $file) {
                CourseMedia::deleteStored($file['path'], $file['thumb_path']);
            }

            throw $exception;
        }

        if (($result['ok'] ?? false) !== true) {
            foreach ($stored as $file) {
                CourseMedia::deleteStored($file['path'], $file['thumb_path']);
            }

            return $result;
        }

        return ['ok' => true, 'changed' => true, 'ids' => $result['ids']];
    }

    /** @return array<string, mixed> */
    public static function delete(int $actorUserId, int $mediaId): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::supported()) {
            return self::failure('unavailable');
        }

        $result = Database::transaction(static function () use ($actorUserId, $mediaId): array {
            $auth = AdminCourseContent::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $row = Database::fetch(
                'SELECT id, path, thumb_path FROM nv_media_library WHERE id = ? FOR UPDATE',
                [$mediaId]
            );

            if ($row === null) {
                return self::failure('not_found');
            }

            $affected = Database::execute('DELETE FROM nv_media_library WHERE id = ?', [$mediaId]);

            if ($affected !== 1) {
                throw new RuntimeException('Media library deletion affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::MEDIA_LIBRARY_UPDATE,
                $mediaId,
                ['entity' => 'media_library', 'operation' => 'delete', 'entity_id' => $mediaId]
            );

            return [
                'ok'      => true,
                'changed' => true,
                'files'   => [[
                    'path'  => (string) $row['path'],
                    'thumb' => $row['thumb_path'],
                ]],
            ];
        });

        if (($result['ok'] ?? false) === true && isset($result['files']) && is_array($result['files'])) {
            foreach ($result['files'] as $file) {
                CourseMedia::deleteStored(
                    (string) ($file['path'] ?? ''),
                    isset($file['thumb']) ? (string) $file['thumb'] : null
                );
            }
        }

        unset($result['files']);

        return $result;
    }

    /** @return array<string, mixed> */
    public static function attach(
        int $actorUserId,
        int $courseId,
        int $lessonId,
        int $mediaId
    ): array {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::supported()) {
            return self::failure('unavailable');
        }

        $copied = null;

        try {
            $result = Database::transaction(static function () use (
                $actorUserId,
                $courseId,
                $lessonId,
                $mediaId,
                &$copied
            ): array {
                $auth = AdminCourseContent::authorizeWrite($actorUserId);

                if (($auth['ok'] ?? false) !== true) {
                    return $auth;
                }

                if ($courseId <= 0 || $lessonId <= 0 || $mediaId <= 0) {
                    return self::failure('not_found');
                }

                if (Database::fetch('SELECT id FROM nv_courses WHERE id = ? FOR UPDATE', [$courseId]) === null) {
                    return self::failure('not_found');
                }

                if (Database::fetch(
                    'SELECT id FROM nv_course_lessons WHERE id = ? AND course_id = ? FOR UPDATE',
                    [$lessonId, $courseId]
                ) === null) {
                    return self::failure('not_found');
                }

                $media = Database::fetch(
                    'SELECT * FROM nv_media_library WHERE id = ? FOR UPDATE',
                    [$mediaId]
                );

                if ($media === null) {
                    return self::failure('not_found');
                }

                $existing = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_course_lesson_files WHERE lesson_id = ?',
                    [$lessonId]
                );
                $limit = max(1, (int) config('media.max_lesson_files', 24));

                if ($existing + 1 > $limit) {
                    return self::validation(['files' => 'too_many']);
                }

                $kind = (string) $media['kind'];
                $count = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_course_lesson_files WHERE lesson_id = ? AND kind = ?',
                    [$lessonId, $kind]
                );
                $kindLimit = $kind === 'image'
                    ? max(1, (int) config('media.max_lesson_images', 16))
                    : max(1, (int) config('media.max_lesson_videos', 8));

                if ($count + 1 > $kindLimit) {
                    return self::validation([
                        'files' => $kind === 'image' ? 'too_many_images' : 'too_many_videos',
                    ]);
                }

                $copy = CourseMedia::copyLibraryToLesson($media, $courseId, $lessonId);

                if (($copy['ok'] ?? false) !== true) {
                    return self::validation([
                        'files' => (string) ($copy['error'] ?? 'file_missing'),
                    ]);
                }

                $copied = (array) $copy['file'];
                $order = (int) Database::scalar(
                    'SELECT COALESCE(MAX(sort_order), 0) FROM nv_course_lesson_files WHERE lesson_id = ?',
                    [$lessonId]
                ) + 10;

                $affected = Database::execute(
                    'INSERT INTO nv_course_lesson_files
                        (course_id, lesson_id, kind, original_name, path, thumb_path,
                         mime, size_bytes, width, height, duration_seconds,
                         state, error_message, sort_order, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $courseId,
                        $lessonId,
                        $copied['kind'],
                        $copied['original_name'],
                        $copied['path'],
                        $copied['thumb_path'],
                        $copied['mime'],
                        $copied['size_bytes'],
                        $copied['width'],
                        $copied['height'],
                        $copied['duration_seconds'],
                        $copied['state'],
                        $copied['error_message'],
                        $order,
                        $actorUserId,
                    ]
                );

                if ($affected !== 1) {
                    throw new RuntimeException('Library attachment affected an unexpected row count.');
                }

                $fileId = Database::lastInsertId();

                AdminAudit::record(
                    $actorUserId,
                    AdminAudit::COURSE_CONTENT_UPDATE,
                    $courseId,
                    [
                        'entity'     => 'file',
                        'operation'  => 'attach',
                        'entity_id'  => $fileId,
                    ]
                );

                return ['ok' => true, 'changed' => true, 'id' => $fileId];
            });
        } catch (Throwable $exception) {
            if (is_array($copied)) {
                CourseMedia::deleteStored(
                    (string) ($copied['path'] ?? ''),
                    isset($copied['thumb_path']) ? (string) $copied['thumb_path'] : null
                );
            }

            throw $exception;
        }

        if (($result['ok'] ?? false) !== true && is_array($copied)) {
            CourseMedia::deleteStored(
                (string) ($copied['path'] ?? ''),
                isset($copied['thumb_path']) ? (string) $copied['thumb_path'] : null
            );
        }

        return $result;
    }

    /**
     * Admin-only preview. Lesson access is not involved because the caller has
     * already passed courses.view; the item itself is never public.
     *
     * @return array{path: string, mime: string, name: string}|null
     */
    public static function forServing(int $actorUserId, int $mediaId, bool $thumb = false): ?array
    {
        $auth = AdminCourseContent::authorizeRead($actorUserId);

        if (($auth['ok'] ?? false) !== true || !self::supported() || $mediaId <= 0) {
            return null;
        }

        $row = Database::fetch(
            'SELECT path, thumb_path, mime, original_name FROM nv_media_library WHERE id = ?',
            [$mediaId]
        );

        if ($row === null) {
            return null;
        }

        if ($thumb) {
            if ($row['thumb_path'] === null || (string) $row['thumb_path'] === '') {
                return null;
            }

            $absolute = CourseMedia::absolutePath((string) $row['thumb_path']);

            return $absolute === null ? null : [
                'path' => $absolute,
                'mime' => 'image/webp',
                'name' => 'thumb.webp',
            ];
        }

        if (!CourseMedia::isLibraryPath((string) $row['path'])) {
            return null;
        }

        $absolute = CourseMedia::absolutePath((string) $row['path']);

        return $absolute === null ? null : [
            'path' => $absolute,
            'mime' => (string) $row['mime'],
            'name' => (string) $row['original_name'],
        ];
    }

    public static function supported(): bool
    {
        try {
            return Schema::hasTable('nv_media_library');
        } catch (Throwable $exception) {
            return false;
        }
    }

    /** @param array<string, mixed> $row */
    private static function output(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);

        return [
            'id'               => $id,
            'kind'             => (string) ($row['kind'] ?? ''),
            'name'             => (string) ($row['original_name'] ?? ''),
            'mime'             => (string) ($row['mime'] ?? ''),
            'size_bytes'       => (int) ($row['size_bytes'] ?? 0),
            'width'            => $row['width'] === null ? null : (int) $row['width'],
            'height'           => $row['height'] === null ? null : (int) $row['height'],
            'duration_seconds' => $row['duration_seconds'] === null ? null : (int) $row['duration_seconds'],
            'state'            => (string) ($row['state'] ?? 'ready'),
            'error_message'    => $row['error_message'] === null ? null : (string) $row['error_message'],
            'created_at'       => (string) ($row['created_at'] ?? ''),
            'url'              => url('admin/media-library/' . $id . '/file'),
            'thumb_url'        => url('admin/media-library/' . $id . '/thumb'),
        ];
    }

    private static function assertNoActiveTransaction(): void
    {
        if (Database::connection()->inTransaction()) {
            throw new LogicException('Media library writes must own their transaction.');
        }
    }

    /** @return array<string, mixed> */
    private static function validation(array $errors): array
    {
        return ['ok' => false, 'reason' => 'validation', 'errors' => $errors];
    }

    /** @return array{ok: false, reason: string} */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
