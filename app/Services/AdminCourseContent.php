<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use LogicException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Sections, lessons and lesson media for one course.
 *
 * Reads need courses.view; all writes need courses.manage and re-authorize
 * under row locks. Every mutation is audited in the same transaction.
 */
final class AdminCourseContent
{
    private const PERM_VIEW   = 'courses.view';
    private const PERM_MANAGE = 'courses.manage';

    public const MAX_LESSON_CONTENT = 100000;
    public const MAX_DURATION = 1000000;

    private const CONTENT_TYPES = ['text', 'video', 'link'];

    private const ATTENDANCE_MODES = ['none', 'manual'];

    private static ?bool $attendanceColumn = null;

    /** Phase 27: nv_course_lessons.attendance_mode may not exist before migration 030. */
    public static function supportsAttendance(): bool
    {
        if (self::$attendanceColumn === null) {
            try {
                self::$attendanceColumn = Schema::hasColumn('nv_course_lessons', 'attendance_mode');
            } catch (Throwable $exception) {
                self::$attendanceColumn = false;
            }
        }

        return self::$attendanceColumn;
    }

    /** @return array<string, mixed> */
    public static function tree(int $actorUserId, int $courseId): array
    {
        $auth = self::authorizeRead($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $course = self::course($courseId);

        if ($course === null) {
            return self::failure('not_found');
        }

        return [
            'ok'     => true,
            'course' => self::courseOutput($course),
            'sections' => self::sectionTree($courseId),
            'blocks_supported' => CourseBlocks::supported(),
        ];
    }

    /** @param array<string, mixed> $input */
    public static function createSection(int $actorUserId, int $courseId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        return Database::transaction(static function () use ($actorUserId, $courseId, $input): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            $values = self::normalizeSection($input);

            if (($values['ok'] ?? false) !== true) {
                return $values;
            }

            $values = $values['values'];
            $order = (int) Database::scalar(
                'SELECT COALESCE(MAX(sort_order), 0) + 10 FROM nv_course_sections WHERE course_id = ?',
                [$courseId]
            );

            $affected = Database::execute(
                'INSERT INTO nv_course_sections
                    (course_id, title_ar, summary_ar,
                     sort_order, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $courseId,
                    $values['title_ar'],
                    $values['summary_ar'],
                    $order,
                    $actorUserId,
                    $actorUserId,
                ]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Section creation affected an unexpected row count.');
            }

            $sectionId = Database::lastInsertId();

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'section', 'operation' => 'create', 'entity_id' => $sectionId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $sectionId];
        });
    }

    /** @param array<string, mixed> $input */
    public static function updateSection(int $actorUserId, int $courseId, int $sectionId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        return Database::transaction(static function () use ($actorUserId, $courseId, $sectionId, $input): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            $current = self::sectionRow($courseId, $sectionId, true);

            if ($current === null) {
                return self::failure('not_found');
            }

            $values = self::normalizeSection($input);

            if (($values['ok'] ?? false) !== true) {
                return $values;
            }

            $values = $values['values'];
            $changed = (string) $current['title_ar'] !== $values['title_ar']
                || (string) $current['summary_ar'] !== $values['summary_ar'];

            if (!$changed) {
                return ['ok' => true, 'changed' => false, 'id' => $sectionId];
            }

            $affected = Database::execute(
                'UPDATE nv_course_sections
                 SET title_ar = ?, summary_ar = ?, updated_by = ?
                 WHERE id = ? AND course_id = ?',
                [
                    $values['title_ar'],
                    $values['summary_ar'],
                    $actorUserId,
                    $sectionId,
                    $courseId,
                ]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Section update affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'section', 'operation' => 'update', 'entity_id' => $sectionId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $sectionId];
        });
    }

    public static function deleteSection(int $actorUserId, int $courseId, int $sectionId): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $result = Database::transaction(static function () use ($actorUserId, $courseId, $sectionId): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            if (self::sectionRow($courseId, $sectionId, true) === null) {
                return self::failure('not_found');
            }

            $files = self::filePathsForSection($sectionId);

            $affected = Database::execute(
                'DELETE FROM nv_course_sections WHERE id = ? AND course_id = ?',
                [$sectionId, $courseId]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Section deletion affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'section', 'operation' => 'delete', 'entity_id' => $sectionId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $sectionId, 'files' => $files];
        });

        self::deletePaths($result);
        unset($result['files']);

        return $result;
    }

    public static function moveSection(int $actorUserId, int $courseId, int $sectionId, string $direction): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $direction = strtolower(trim($direction));

        if (!in_array($direction, ['up', 'down'], true)) {
            return self::validation(['direction' => 'invalid_option']);
        }

        return Database::transaction(static function () use ($actorUserId, $courseId, $sectionId, $direction): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            $ids = Database::fetchAll(
                'SELECT id FROM nv_course_sections
                 WHERE course_id = ?
                 ORDER BY sort_order ASC, id ASC
                 FOR UPDATE',
                [$courseId]
            );
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $ids);
            $index = array_search($sectionId, $ids, true);

            if ($index === false) {
                return self::failure('not_found');
            }

            $target = $direction === 'up' ? $index - 1 : $index + 1;

            if (!isset($ids[$target])) {
                return ['ok' => true, 'changed' => false, 'id' => $sectionId];
            }

            [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];

            foreach ($ids as $position => $id) {
                Database::execute(
                    'UPDATE nv_course_sections SET sort_order = ? WHERE id = ? AND course_id = ?',
                    [($position + 1) * 10, $id, $courseId]
                );
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'section', 'operation' => 'reorder', 'entity_id' => $sectionId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $sectionId];
        });
    }

    /** @param array<string, mixed> $input */
    public static function createLesson(int $actorUserId, int $courseId, int $sectionId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        return Database::transaction(static function () use ($actorUserId, $courseId, $sectionId, $input): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            if (self::sectionRow($courseId, $sectionId, true) === null) {
                return self::failure('not_found');
            }

            $values = self::normalizeLesson($input);

            if (($values['ok'] ?? false) !== true) {
                return $values;
            }

            $values = $values['values'];
            $order  = (int) Database::scalar(
                'SELECT COALESCE(MAX(sort_order), 0) + 10
                 FROM nv_course_lessons
                 WHERE section_id = ?',
                [$sectionId]
            );

            $attendance = self::supportsAttendance();

            $sql = $attendance
                ? 'INSERT INTO nv_course_lessons
                    (course_id, section_id, title_ar, description_ar,
                     content, content_type, duration_seconds, attendance_mode,
                     sort_order, is_free, is_visible, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                : 'INSERT INTO nv_course_lessons
                    (course_id, section_id, title_ar, description_ar,
                     content, content_type, duration_seconds,
                     sort_order, is_free, is_visible, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

            $params = [
                $courseId,
                $sectionId,
                $values['title_ar'],
                $values['description_ar'],
                $values['content'],
                $values['content_type'],
                $values['duration_seconds'],
            ];

            if ($attendance) {
                $params[] = $values['attendance_mode'];
            }

            $params[] = $order;
            $params[] = $values['is_free'] ? 1 : 0;
            $params[] = $values['is_visible'] ? 1 : 0;
            $params[] = $actorUserId;
            $params[] = $actorUserId;

            $affected = Database::execute($sql, $params);

            if ($affected !== 1) {
                throw new RuntimeException('Lesson creation affected an unexpected row count.');
            }

            $lessonId = Database::lastInsertId();

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'lesson', 'operation' => 'create', 'entity_id' => $lessonId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $lessonId];
        });
    }

    /** @param array<string, mixed> $input */
    public static function updateLesson(int $actorUserId, int $courseId, int $lessonId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        return Database::transaction(static function () use ($actorUserId, $courseId, $lessonId, $input): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            $current = self::lessonRow($courseId, $lessonId, true);

            if ($current === null) {
                return self::failure('not_found');
            }

            $values = self::normalizeLesson($input);

            if (($values['ok'] ?? false) !== true) {
                return $values;
            }

            $values = $values['values'];
            $changed = false;

            foreach (['title_ar', 'description_ar', 'content_type'] as $field) {
                if ((string) ($current[$field] ?? '') !== (string) $values[$field]) {
                    $changed = true;
                }
            }

            if ((string) ($current['content'] ?? '') !== (string) ($values['content'] ?? '')) {
                $changed = true;
            }

            $oldDuration = $current['duration_seconds'] === null ? null : (int) $current['duration_seconds'];

            if ($oldDuration !== $values['duration_seconds']) {
                $changed = true;
            }

            if ((int) $current['is_free'] !== ($values['is_free'] ? 1 : 0)
                || (int) $current['is_visible'] !== ($values['is_visible'] ? 1 : 0)
            ) {
                $changed = true;
            }

            $attendance = self::supportsAttendance();

            if ($attendance
                && (string) ($current['attendance_mode'] ?? 'none') !== (string) $values['attendance_mode']
            ) {
                $changed = true;
            }

            if (!$changed) {
                return ['ok' => true, 'changed' => false, 'id' => $lessonId];
            }

            if ($attendance) {
                $affected = Database::execute(
                    'UPDATE nv_course_lessons
                     SET title_ar = ?, description_ar = ?,
                         content = ?, content_type = ?, duration_seconds = ?, attendance_mode = ?,
                         is_free = ?, is_visible = ?, updated_by = ?
                     WHERE id = ? AND course_id = ?',
                    [
                        $values['title_ar'],
                        $values['description_ar'],
                        $values['content'],
                        $values['content_type'],
                        $values['duration_seconds'],
                        $values['attendance_mode'],
                        $values['is_free'] ? 1 : 0,
                        $values['is_visible'] ? 1 : 0,
                        $actorUserId,
                        $lessonId,
                        $courseId,
                    ]
                );
            } else {
                $affected = Database::execute(
                    'UPDATE nv_course_lessons
                     SET title_ar = ?, description_ar = ?,
                         content = ?, content_type = ?, duration_seconds = ?, is_free = ?,
                         is_visible = ?, updated_by = ?
                     WHERE id = ? AND course_id = ?',
                    [
                        $values['title_ar'],
                        $values['description_ar'],
                        $values['content'],
                        $values['content_type'],
                        $values['duration_seconds'],
                        $values['is_free'] ? 1 : 0,
                        $values['is_visible'] ? 1 : 0,
                        $actorUserId,
                        $lessonId,
                        $courseId,
                    ]
                );
            }

            if ($affected !== 1) {
                throw new RuntimeException('Lesson update affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'lesson', 'operation' => 'update', 'entity_id' => $lessonId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $lessonId];
        });
    }

    public static function deleteLesson(int $actorUserId, int $courseId, int $lessonId): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $result = Database::transaction(static function () use ($actorUserId, $courseId, $lessonId): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            if (self::lessonRow($courseId, $lessonId, true) === null) {
                return self::failure('not_found');
            }

            $files = self::filePathsForLesson($lessonId);

            $affected = Database::execute(
                'DELETE FROM nv_course_lessons WHERE id = ? AND course_id = ?',
                [$lessonId, $courseId]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Lesson deletion affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'lesson', 'operation' => 'delete', 'entity_id' => $lessonId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $lessonId, 'files' => $files];
        });

        self::deletePaths($result);
        unset($result['files']);

        return $result;
    }

    public static function moveLesson(int $actorUserId, int $courseId, int $lessonId, string $direction): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $direction = strtolower(trim($direction));

        if (!in_array($direction, ['up', 'down'], true)) {
            return self::validation(['direction' => 'invalid_option']);
        }

        return Database::transaction(static function () use ($actorUserId, $courseId, $lessonId, $direction): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            $lesson = self::lessonRow($courseId, $lessonId, true);

            if ($lesson === null) {
                return self::failure('not_found');
            }

            $sectionId = (int) $lesson['section_id'];
            $ids = Database::fetchAll(
                'SELECT id FROM nv_course_lessons
                 WHERE section_id = ?
                 ORDER BY sort_order ASC, id ASC
                 FOR UPDATE',
                [$sectionId]
            );
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $ids);
            $index = array_search($lessonId, $ids, true);

            if ($index === false) {
                return self::failure('not_found');
            }

            $target = $direction === 'up' ? $index - 1 : $index + 1;

            if (!isset($ids[$target])) {
                return ['ok' => true, 'changed' => false, 'id' => $lessonId];
            }

            [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];

            foreach ($ids as $position => $id) {
                Database::execute(
                    'UPDATE nv_course_lessons SET sort_order = ? WHERE id = ? AND section_id = ?',
                    [($position + 1) * 10, $id, $sectionId]
                );
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'lesson', 'operation' => 'reorder', 'entity_id' => $lessonId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $lessonId];
        });
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<string, mixed>
     */
    public static function uploadFiles(int $actorUserId, int $courseId, int $lessonId, array $files, bool $trusted = false): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($files === []) {
            return self::validation(['files' => 'required']);
        }

        $stored = [];

        try {
            $result = Database::transaction(static function () use (
                $actorUserId,
                $courseId,
                $lessonId,
                $files,
                $trusted,
                &$stored
            ): array {
                $auth = self::authorizeWrite($actorUserId);

                if (($auth['ok'] ?? false) !== true) {
                    return $auth;
                }

                if (!self::lockCourse($courseId)) {
                    return self::failure('not_found');
                }

                if (self::lessonRow($courseId, $lessonId, true) === null) {
                    return self::failure('not_found');
                }

                $existing = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_course_lesson_files WHERE lesson_id = ?',
                    [$lessonId]
                );
                $limit = max(1, (int) config('media.max_lesson_files', 24));

                if ($existing + count($files) > $limit) {
                    return self::validation(['files' => 'too_many']);
                }

                $imageCount = (int) Database::scalar(
                    "SELECT COUNT(*) FROM nv_course_lesson_files WHERE lesson_id = ? AND kind = 'image'",
                    [$lessonId]
                );
                $videoCount = (int) Database::scalar(
                    "SELECT COUNT(*) FROM nv_course_lesson_files WHERE lesson_id = ? AND kind = 'video'",
                    [$lessonId]
                );
                $imageLimit = max(1, (int) config('media.max_lesson_images', 16));
                $videoLimit = max(1, (int) config('media.max_lesson_videos', 8));

                $error = null;

                foreach ($files as $file) {
                    $storedFile = CourseMedia::storeLessonFile($file, $courseId, $lessonId, $trusted);

                    if (($storedFile['ok'] ?? false) !== true) {
                        $error = (string) ($storedFile['error'] ?? 'invalid_file');
                        break;
                    }

                    $stored[] = (array) $storedFile['file'];

                    if ((string) $storedFile['file']['kind'] === 'image') {
                        $imageCount++;

                        if ($imageCount > $imageLimit) {
                            $error = 'too_many_images';
                            break;
                        }
                    } elseif ((string) $storedFile['file']['kind'] === 'video') {
                        $videoCount++;

                        if ($videoCount > $videoLimit) {
                            $error = 'too_many_videos';
                            break;
                        }
                    }
                }

                if ($error !== null) {
                    return self::validation(['files' => $error]);
                }

                $order = (int) Database::scalar(
                    'SELECT COALESCE(MAX(sort_order), 0)
                     FROM nv_course_lesson_files
                     WHERE lesson_id = ?',
                    [$lessonId]
                );
                $ids = [];

                foreach ($stored as $file) {
                    $order += 10;
                    $affected = Database::execute(
                        'INSERT INTO nv_course_lesson_files
                            (course_id, lesson_id, kind, original_name, path, thumb_path,
                             mime, size_bytes, width, height, duration_seconds,
                             state, error_message, sort_order, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            $courseId,
                            $lessonId,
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
                            $order,
                            $actorUserId,
                        ]
                    );

                    if ($affected !== 1) {
                        throw new RuntimeException('Lesson file creation affected an unexpected row count.');
                    }

                    $fileId = Database::lastInsertId();
                    $ids[] = $fileId;

                    AdminAudit::record(
                        $actorUserId,
                        AdminAudit::COURSE_CONTENT_UPDATE,
                        $courseId,
                        ['entity' => 'file', 'operation' => 'upload', 'entity_id' => $fileId]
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

    public static function deleteFile(int $actorUserId, int $courseId, int $fileId): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $result = Database::transaction(static function () use ($actorUserId, $courseId, $fileId): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (!self::lockCourse($courseId)) {
                return self::failure('not_found');
            }

            $file = Database::fetch(
                'SELECT id, path, thumb_path FROM nv_course_lesson_files
                 WHERE id = ? AND course_id = ?
                 FOR UPDATE',
                [$fileId, $courseId]
            );

            if ($file === null) {
                return self::failure('not_found');
            }

            $affected = Database::execute(
                'DELETE FROM nv_course_lesson_files WHERE id = ? AND course_id = ?',
                [$fileId, $courseId]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Lesson file deletion affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::COURSE_CONTENT_UPDATE,
                $courseId,
                ['entity' => 'file', 'operation' => 'delete', 'entity_id' => $fileId]
            );

            return [
                'ok'      => true,
                'changed' => true,
                'id'      => $fileId,
                'files'   => [['path' => (string) $file['path'], 'thumb' => $file['thumb_path']]],
            ];
        });

        self::deletePaths($result);
        unset($result['files']);

        return $result;
    }

    /**
     * Canonical slug of the published course that owns a visible lesson.
     *
     * Used only to recover a stale course slug in a lesson URL. A lesson from
     * a draft/archived course, a hidden lesson or a lesson without a section is
     * deliberately unresolved so the caller keeps returning a real 404.
     */
    public static function publishedSlugForLesson(int $lessonId): ?string
    {
        if ($lessonId <= 0) {
            return null;
        }

        try {
            $slug = Database::scalar(
                'SELECT c.slug
                 FROM nv_course_lessons l
                 INNER JOIN nv_course_sections s ON s.id = l.section_id AND s.course_id = l.course_id
                 INNER JOIN nv_courses c ON c.id = l.course_id
                 WHERE l.id = ? AND l.is_visible = 1 AND c.status = ?
                 LIMIT 1',
                [$lessonId, AdminCourses::STATUS_PUBLISHED]
            );
        } catch (Throwable $exception) {
            return null;
        }

        return is_string($slug) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1
            ? $slug
            : null;
    }

    /**
     * Public course content. Paid lesson bodies are never selected into the
     * response; a selected paid lesson only receives its locked flag.
     *
     * @return array<string, mixed>
     */
    public static function publicTree(string $slug, ?int $selectedLessonId, int $userId = 0): array
    {
        $courseResult = AdminCourses::publicBySlug($slug);

        if (($courseResult['ok'] ?? false) !== true) {
            return $courseResult;
        }

        $course = (array) $courseResult['course'];
        $courseId = (int) $course['id'];
        $courseFree = (bool) $course['is_free'];
        $enrolled = !$courseFree
            && $userId > 0
            && StudentLearning::hasActiveEnrollment($userId, $courseId);

        $sections = Database::fetchAll(
            'SELECT id, title_ar, summary_ar, sort_order
             FROM nv_course_sections
             WHERE course_id = ?
             ORDER BY sort_order ASC, id ASC',
            [$courseId]
        );

        $lessonRows = Database::fetchAll(
            'SELECT id, section_id, title_ar, description_ar,
                    content, content_type, duration_seconds,
                    sort_order, is_free
             FROM nv_course_lessons
             WHERE course_id = ? AND is_visible = 1
             ORDER BY sort_order ASC, id ASC',
            [$courseId]
        );

        $bySection = [];

        foreach ($lessonRows as $row) {
            $bySection[(int) $row['section_id']][] = $row;
        }

        $blocksByLesson = CourseBlocks::publicForCourse($courseId);

        $selected = null;
        $output = [];

        foreach ($sections as $section) {
            $sectionId = (int) $section['id'];
            $lessons = [];

            foreach ($bySection[$sectionId] ?? [] as $row) {
                $lessonId = (int) $row['id'];
                $isFree = (int) $row['is_free'] === 1 || $courseFree;
                $unlocked = $isFree || $enrolled;
                $lesson = [
                    'id'               => $lessonId,
                    'title_ar'         => (string) $row['title_ar'],
                    'description_ar'   => (string) $row['description_ar'],
                    'content_type'     => (string) $row['content_type'],
                    'duration_seconds' => $row['duration_seconds'] === null ? null : (int) $row['duration_seconds'],
                    'is_free'          => $isFree,
                    'locked'           => !$unlocked,
                    'content'          => null,
                    'files'            => [],
                    'blocks'           => [],
                ];

                if ($unlocked) {
                    $lesson['content'] = $row['content'] === null ? null : (string) $row['content'];
                    $lesson['files']   = self::filesForLesson($lessonId);
                    $lesson['blocks']  = $blocksByLesson[$lessonId] ?? [];
                }

                if ($selectedLessonId !== null && $selectedLessonId === $lessonId) {
                    $selected = $lesson;
                }

                $lessons[] = $lesson;
            }

            $output[] = [
                'id'         => $sectionId,
                'title_ar'   => (string) $section['title_ar'],
                'summary_ar' => (string) $section['summary_ar'],
                'lessons'    => $lessons,
            ];
        }

        return [
            'ok'       => true,
            'course'   => $course,
            'sections' => $output,
            'selected' => $selected,
            'enrolled' => $enrolled,
            'lesson_missing' => $selectedLessonId !== null && $selected === null,
        ];
    }

    /**
     * Resolve a lesson file for streaming. Admins with courses.view may see
     * everything; guests only published courses, visible lessons and either a
     * free lesson or a free course.
     *
     * @return array{path: string, mime: string, name: string}|null
     */
    public static function lessonFileForServing(int $fileId, int $actorUserId): ?array
    {
        return self::lessonAssetForServing($fileId, $actorUserId, false);
    }

    /**
     * @return array{path: string, mime: string, name: string}|null
     */
    public static function lessonThumbForServing(int $fileId, int $actorUserId): ?array
    {
        return self::lessonAssetForServing($fileId, $actorUserId, true);
    }

    /**
     * @return array{path: string, mime: string, name: string}|null
     */
    private static function lessonAssetForServing(int $fileId, int $actorUserId, bool $thumb): ?array
    {
        if ($fileId <= 0) {
            return null;
        }

        $row = Database::fetch(
            'SELECT f.path, f.thumb_path, f.mime, f.original_name, f.course_id,
                    l.is_visible, l.is_free, c.status, c.is_free AS course_free
             FROM nv_course_lesson_files f
             INNER JOIN nv_course_lessons l ON l.id = f.lesson_id
             INNER JOIN nv_courses c ON c.id = f.course_id
             WHERE f.id = ?',
            [$fileId]
        );

        if ($row === null) {
            return null;
        }

        $admin = self::hasAdminView($actorUserId);

        if (!$admin) {
            $enrolled = $actorUserId > 0
                && StudentLearning::hasActiveEnrollment($actorUserId, (int) $row['course_id']);

            if ((string) $row['status'] !== 'published'
                || (int) $row['is_visible'] !== 1
                || (!$enrolled
                    && (int) $row['is_free'] !== 1
                    && (int) $row['course_free'] !== 1)
            ) {
                return null;
            }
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

        $absolute = CourseMedia::absolutePath((string) $row['path']);

        if ($absolute === null) {
            return null;
        }

        return [
            'path' => $absolute,
            'mime' => (string) $row['mime'],
            'name' => (string) $row['original_name'],
        ];
    }

    /**
     * @return array{path: string, mime: string, name: string}|null
     */
    public static function coverForServing(int $courseId, int $actorUserId): ?array
    {
        if ($courseId <= 0) {
            return null;
        }

        $row = Database::fetch(
            'SELECT image_path, status FROM nv_courses WHERE id = ?',
            [$courseId]
        );

        if ($row === null || !CourseMedia::isCoverPath((string) ($row['image_path'] ?? ''))) {
            return null;
        }

        if ((string) $row['status'] !== 'published' && !self::hasAdminView($actorUserId)) {
            return null;
        }

        $absolute = CourseMedia::absolutePath((string) $row['image_path']);

        if ($absolute === null) {
            return null;
        }

        return ['path' => $absolute, 'mime' => 'image/webp', 'name' => 'cover.webp'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function course(int $courseId): ?array
    {
        if ($courseId <= 0) {
            return null;
        }

        return Database::fetch(
            'SELECT c.id, c.title_ar, c.slug, c.status, c.is_free,
                    c.image_path, c.instructor_id, c.updated_at,
                    i.first_name AS instructor_first_name,
                    i.last_name AS instructor_last_name
             FROM nv_courses c
             LEFT JOIN nv_users i ON i.id = c.instructor_id
             WHERE c.id = ?',
            [$courseId]
        );
    }

    /** @param array<string, mixed> $course */
    private static function courseOutput(array $course): array
    {
        $id = (int) $course['id'];

        return [
            'id'              => $id,
            'title_ar'        => (string) $course['title_ar'],
            'slug'            => (string) $course['slug'],
            'status'          => (string) $course['status'],
            'is_free'         => (int) $course['is_free'] === 1,
            'updated_at'      => (string) ($course['updated_at'] ?? ''),
            'instructor_name' => trim(
                (string) ($course['instructor_first_name'] ?? '') . ' '
                . (string) ($course['instructor_last_name'] ?? '')
            ),
            'cover_url'       => CourseMedia::coverUrl($id, $course['image_path'] ?? null),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function sectionTree(int $courseId): array
    {
        $blocksByLesson = CourseBlocks::editorForCourse($courseId);

        $sections = Database::fetchAll(
            'SELECT id, title_ar, summary_ar, sort_order
             FROM nv_course_sections
             WHERE course_id = ?
             ORDER BY sort_order ASC, id ASC',
            [$courseId]
        );

        $lessons = Database::fetchAll(
            'SELECT id, section_id, title_ar, description_ar,
                    content, content_type, duration_seconds,'
            . (self::supportsAttendance() ? ' attendance_mode,' : '')
            . ' sort_order, is_free, is_visible
             FROM nv_course_lessons
             WHERE course_id = ?
             ORDER BY sort_order ASC, id ASC',
            [$courseId]
        );

        $files = Database::fetchAll(
            'SELECT id, lesson_id, kind, original_name, path, thumb_path, mime, size_bytes,
                    width, height, duration_seconds, state, error_message
             FROM nv_course_lesson_files
             WHERE course_id = ?
             ORDER BY sort_order ASC, id ASC',
            [$courseId]
        );

        $filesByLesson = [];

        foreach ($files as $file) {
            $filesByLesson[(int) $file['lesson_id']][] = self::fileOutput($file);
        }

        $lessonsBySection = [];

        foreach ($lessons as $lesson) {
            $lessonId = (int) $lesson['id'];
            $lessonsBySection[(int) $lesson['section_id']][] = [
                'id'               => $lessonId,
                'section_id'       => (int) $lesson['section_id'],
                'title_ar'         => (string) $lesson['title_ar'],
                'description_ar'   => (string) $lesson['description_ar'],
                'content'          => $lesson['content'] === null ? '' : (string) $lesson['content'],
                'content_type'     => (string) $lesson['content_type'],
                'duration_seconds' => $lesson['duration_seconds'] === null ? null : (int) $lesson['duration_seconds'],
                'attendance_mode'  => (string) ($lesson['attendance_mode'] ?? 'none'),
                'is_free'          => (int) $lesson['is_free'] === 1,
                'is_visible'       => (int) $lesson['is_visible'] === 1,
                'files'            => $filesByLesson[$lessonId] ?? [],
                'blocks'           => $blocksByLesson[$lessonId] ?? [],
            ];
        }

        $output = [];

        foreach ($sections as $section) {
            $sectionId = (int) $section['id'];
            $output[] = [
                'id'         => $sectionId,
                'title_ar'   => (string) $section['title_ar'],
                'summary_ar' => (string) $section['summary_ar'],
                'lessons'    => $lessonsBySection[$sectionId] ?? [],
            ];
        }

        return $output;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function filesForLesson(int $lessonId): array
    {
        $rows = Database::fetchAll(
            'SELECT id, lesson_id, kind, original_name, path, thumb_path, mime, size_bytes,
                    width, height, duration_seconds, state, error_message
             FROM nv_course_lesson_files
             WHERE lesson_id = ?
             ORDER BY sort_order ASC, id ASC',
            [$lessonId]
        );

        return array_map(static fn (array $row): array => self::fileOutput($row), $rows);
    }

    /** @param array<string, mixed> $file */
    private static function fileOutput(array $file): array
    {
        $id = (int) $file['id'];

        return [
            'id'               => $id,
            'kind'             => (string) $file['kind'],
            'name'             => (string) $file['original_name'],
            'mime'             => (string) $file['mime'],
            'size_bytes'       => (int) $file['size_bytes'],
            'width'            => $file['width'] === null ? null : (int) $file['width'],
            'height'           => $file['height'] === null ? null : (int) $file['height'],
            'duration_seconds' => $file['duration_seconds'] === null ? null : (int) $file['duration_seconds'],
            'state'            => (string) $file['state'],
            'error_message'    => (string) ($file['error_message'] ?? ''),
            'url'              => CourseMedia::lessonFileUrl($id),
            'thumb_url'        => ($file['thumb_path'] ?? null) !== null && (string) $file['thumb_path'] !== ''
                ? CourseMedia::lessonThumbUrl($id)
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function normalizeSection(array $input): array
    {
        $errors = [];
        $titleAr = self::scalar($input['title_ar'] ?? '');
        $summaryAr = self::scalar($input['summary_ar'] ?? '');

        if ($titleAr === '') {
            $errors['title_ar'] = 'required';
        } elseif (mb_strlen($titleAr) > 160) {
            $errors['title_ar'] = 'too_long';
        }

        if (mb_strlen($summaryAr) > 300) {
            $errors['summary_ar'] = 'too_long';
        }

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok' => true,
            'values' => [
                'title_ar'   => $titleAr,
                'summary_ar' => $summaryAr,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function normalizeLesson(array $input): array
    {
        $errors = [];
        $titleAr = self::scalar($input['title_ar'] ?? '');
        $descAr = self::scalar($input['description_ar'] ?? '');
        $content = self::scalar($input['content'] ?? '');
        $type = strtolower(self::scalar($input['content_type'] ?? 'text'));
        $duration = self::normalizeDuration($input['duration_seconds'] ?? '');
        $attendanceMode = strtolower(self::scalar($input['attendance_mode'] ?? 'none'));

        if ($attendanceMode === '') {
            $attendanceMode = 'none';
        }

        if (!in_array($attendanceMode, self::ATTENDANCE_MODES, true)) {
            $errors['attendance_mode'] = 'invalid_option';
        }

        if ($titleAr === '') {
            $errors['title_ar'] = 'required';
        } elseif (mb_strlen($titleAr) > 160) {
            $errors['title_ar'] = 'too_long';
        }

        if (mb_strlen($descAr) > 1000) {
            $errors['description_ar'] = 'too_long';
        }

        if (mb_strlen($content) > self::MAX_LESSON_CONTENT) {
            $errors['content'] = 'too_long';
        }

        if ($type === '') {
            $type = 'text';
        }

        if (!in_array($type, self::CONTENT_TYPES, true)) {
            $errors['content_type'] = 'invalid_option';
        }

        // Video bodies must be YouTube links. URLs that point anywhere else are
        // rejected at the boundary; non-URL legacy values are judged by the
        // public player, which never renders an untrusted address.
        if ($type === 'video'
            && $content !== ''
            && preg_match('#^[a-z][a-z0-9+.-]*://#i', $content) === 1
            && YouTube::videoId($content) === null
        ) {
            $errors['content'] = 'invalid_video';
        }

        if ($duration === false) {
            $errors['duration_seconds'] = 'invalid_duration';
        }

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok' => true,
            'values' => [
                'title_ar'         => $titleAr,
                'description_ar'   => $descAr,
                'content'          => $content === '' ? null : $content,
                'content_type'     => $type,
                'duration_seconds' => $duration,
                'attendance_mode'  => $attendanceMode,
                'is_free'          => self::truthy($input['is_free'] ?? false),
                'is_visible'       => self::truthy($input['is_visible'] ?? true),
            ],
        ];
    }

    /**
     * @param mixed $value
     * @return int|null|false
     */
    private static function normalizeDuration($value)
    {
        if ($value === null) {
            return null;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{1,7}$/', $value) !== 1) {
            return false;
        }

        $seconds = (int) $value;

        return $seconds <= self::MAX_DURATION ? $seconds : false;
    }

    private static function sectionRow(int $courseId, int $sectionId, bool $lock): ?array
    {
        return Database::fetch(
            'SELECT * FROM nv_course_sections
             WHERE id = ? AND course_id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$sectionId, $courseId]
        );
    }

    private static function lessonRow(int $courseId, int $lessonId, bool $lock): ?array
    {
        return Database::fetch(
            'SELECT * FROM nv_course_lessons
             WHERE id = ? AND course_id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$lessonId, $courseId]
        );
    }

    /**
     * @return array<int, array{path: string, thumb: ?string}>
     */
    private static function filePathsForSection(int $sectionId): array
    {
        $rows = Database::fetchAll(
            'SELECT f.path, f.thumb_path
             FROM nv_course_lesson_files f
             INNER JOIN nv_course_lessons l ON l.id = f.lesson_id
             WHERE l.section_id = ?',
            [$sectionId]
        );

        return self::mapPaths($rows);
    }

    /**
     * @return array<int, array{path: string, thumb: ?string}>
     */
    private static function filePathsForLesson(int $lessonId): array
    {
        $rows = Database::fetchAll(
            'SELECT path, thumb_path FROM nv_course_lesson_files WHERE lesson_id = ?',
            [$lessonId]
        );

        return self::mapPaths($rows);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{path: string, thumb: ?string}>
     */
    private static function mapPaths(array $rows): array
    {
        return array_map(static fn (array $row): array => [
            'path'  => (string) $row['path'],
            'thumb' => $row['thumb_path'] === null ? null : (string) $row['thumb_path'],
        ], $rows);
    }

    /** @param array<string, mixed> $result */
    private static function deletePaths(array $result): void
    {
        if (($result['ok'] ?? false) !== true || !isset($result['files']) || !is_array($result['files'])) {
            return;
        }

        foreach ($result['files'] as $file) {
            if (is_array($file) && isset($file['path'])) {
                CourseMedia::deleteStored(
                    (string) $file['path'],
                    isset($file['thumb']) ? (string) $file['thumb'] : null
                );
            }
        }
    }

    private static function lockCourse(int $courseId): bool
    {
        if ($courseId <= 0) {
            return false;
        }

        return Database::fetch(
            'SELECT id FROM nv_courses WHERE id = ? FOR UPDATE',
            [$courseId]
        ) !== null;
    }

    private static function hasAdminView(int $actorUserId): bool
    {
        if ($actorUserId <= 0) {
            return false;
        }

        $auth = self::authorizeRead($actorUserId);

        return ($auth['ok'] ?? false) === true;
    }

    /** @return array<string, mixed> */
    public static function authorizeRead(int $actorUserId): array
    {
        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $actor = AdminPolicy::actor($actorUserId);

        if ($actor === null) {
            return self::failure('forbidden');
        }

        $permissions = AdminPolicy::permissions($actor);

        if (!AdminPolicy::canAccessAdmin($actor, $permissions)
            || !in_array(self::PERM_VIEW, $permissions, true)
        ) {
            return self::failure('forbidden');
        }

        return ['ok' => true];
    }

    /** @return array<string, mixed> */
    public static function authorizeWrite(int $actorUserId): array
    {
        $context = AdminPolicy::lockWriteContext($actorUserId);
        $actor = $context['actor'];

        if ($actor === null || $context['actor_role'] === null) {
            return self::failure('forbidden');
        }

        $sessionVersion = self::sessionVersion();

        if ($sessionVersion === null || $sessionVersion !== (int) $actor['session_version']) {
            return self::failure('stale_session');
        }

        if (!AdminPolicy::canAccessAdmin($actor, $context['permissions'])
            || !in_array(self::PERM_MANAGE, $context['permissions'], true)
        ) {
            return self::failure('forbidden');
        }

        return ['ok' => true];
    }

    private static function sessionVersion(): ?int
    {
        if (!isset($_SESSION['auth_session_version'])) {
            return null;
        }

        $version = $_SESSION['auth_session_version'];

        return is_int($version) && $version > 0 ? $version : null;
    }

    private static function assertNoActiveTransaction(): void
    {
        if (Database::connection()->inTransaction()) {
            throw new LogicException('Course content writes must own their transaction.');
        }
    }

    /** @param mixed $value */
    private static function scalar($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param mixed $value */
    private static function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value)
            && in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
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
