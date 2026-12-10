<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Read-only study workspace data for one student: recent lessons, notes,
 * bookmarks, history and downloadable resources. Optional tables degrade to
 * empty lists on deployments that have not applied migration 015.
 */
final class Study
{
    public const MAX_NOTE = 2000;

    public static function notesAvailable(): bool
    {
        return Schema::hasTable('nv_lesson_notes');
    }

    public static function bookmarksAvailable(): bool
    {
        return Schema::hasTable('nv_lesson_bookmarks');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function lastLessons(int $userId, int $limit = 5): array
    {
        if ($userId <= 0 || !Schema::hasTable('nv_lesson_progress')) {
            return [];
        }

        try {
            return Database::fetchAll(
                'SELECT p.lesson_id, p.course_id, p.position_seconds, p.completed_at, p.updated_at,
                        l.title_ar, l.title_en, l.duration_seconds,
                        c.slug, c.title_ar AS course_title_ar, c.title_en AS course_title_en,
                        c.is_free AS course_is_free, l.is_free AS lesson_is_free
                 FROM nv_lesson_progress p
                 INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
                 INNER JOIN nv_courses c ON c.id = p.course_id AND c.status = "published"
                 WHERE p.user_id = ?
                 ORDER BY p.updated_at DESC
                 LIMIT ' . max(1, min(20, $limit)),
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function notes(int $userId, int $limit = 20): array
    {
        if ($userId <= 0 || !self::notesAvailable()) {
            return [];
        }

        try {
            return Database::fetchAll(
                'SELECT n.*, l.title_ar, l.title_en, c.slug,
                        c.title_ar AS course_title_ar, c.title_en AS course_title_en
                 FROM nv_lesson_notes n
                 INNER JOIN nv_course_lessons l ON l.id = n.lesson_id
                 INNER JOIN nv_courses c ON c.id = l.course_id
                 WHERE n.user_id = ?
                 ORDER BY n.updated_at DESC, n.id DESC
                 LIMIT ' . max(1, min(50, $limit)),
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    public static function addNote(int $userId, int $lessonId, $body): array
    {
        if ($userId <= 0 || $lessonId <= 0 || !self::notesAvailable()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $body = is_scalar($body) ? trim((string) $body) : '';
        $body = mb_substr($body, 0, self::MAX_NOTE);

        if ($body === '') {
            return ['ok' => false, 'error' => 'empty'];
        }

        if (!self::canStudyLesson($userId, $lessonId)) {
            return ['ok' => false, 'error' => 'not_enrolled'];
        }

        try {
            Database::execute(
                'INSERT INTO nv_lesson_notes (user_id, lesson_id, body) VALUES (?, ?, ?)',
                [$userId, $lessonId, $body]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true, 'id' => Database::lastInsertId()];
    }

    public static function deleteNote(int $userId, int $noteId): bool
    {
        if ($userId <= 0 || $noteId <= 0 || !self::notesAvailable()) {
            return false;
        }

        try {
            return Database::execute(
                'DELETE FROM nv_lesson_notes WHERE id = ? AND user_id = ?',
                [$noteId, $userId]
            ) > 0;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function bookmarks(int $userId, int $limit = 30): array
    {
        if ($userId <= 0 || !self::bookmarksAvailable()) {
            return [];
        }

        try {
            return Database::fetchAll(
                'SELECT b.lesson_id, b.created_at, l.title_ar, l.title_en, l.duration_seconds,
                        c.slug, c.title_ar AS course_title_ar, c.title_en AS course_title_en
                 FROM nv_lesson_bookmarks b
                 INNER JOIN nv_course_lessons l ON l.id = b.lesson_id AND l.is_visible = 1
                 INNER JOIN nv_courses c ON c.id = l.course_id AND c.status = "published"
                 WHERE b.user_id = ?
                 ORDER BY b.created_at DESC
                 LIMIT ' . max(1, min(100, $limit)),
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    /**
     * @return array{ok: bool, bookmarked?: bool, error?: string}
     */
    public static function toggleBookmark(int $userId, int $lessonId): array
    {
        if ($userId <= 0 || $lessonId <= 0 || !self::bookmarksAvailable()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        if (!self::canStudyLesson($userId, $lessonId)) {
            return ['ok' => false, 'error' => 'not_enrolled'];
        }

        try {
            $exists = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_lesson_bookmarks WHERE user_id = ? AND lesson_id = ?',
                [$userId, $lessonId]
            );

            if ($exists > 0) {
                Database::execute(
                    'DELETE FROM nv_lesson_bookmarks WHERE user_id = ? AND lesson_id = ?',
                    [$userId, $lessonId]
                );

                return ['ok' => true, 'bookmarked' => false];
            }

            Database::execute(
                'INSERT IGNORE INTO nv_lesson_bookmarks (user_id, lesson_id) VALUES (?, ?)',
                [$userId, $lessonId]
            );

            return ['ok' => true, 'bookmarked' => true];
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }
    }

    public static function isBookmarked(int $userId, int $lessonId): bool
    {
        if ($userId <= 0 || $lessonId <= 0 || !self::bookmarksAvailable()) {
            return false;
        }

        try {
            return (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_lesson_bookmarks WHERE user_id = ? AND lesson_id = ?',
                [$userId, $lessonId]
            ) > 0;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * Files attached to lessons of courses the student is enrolled in.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function resources(int $userId, int $limit = 12): array
    {
        if ($userId <= 0 || !Schema::hasTable('nv_course_lesson_files')) {
            return [];
        }

        try {
            return Database::fetchAll(
                'SELECT f.id, f.original_name, f.mime, f.kind, f.size_bytes, f.created_at,
                        l.title_ar, l.title_en, c.slug
                 FROM nv_course_lesson_files f
                 INNER JOIN nv_course_lessons l ON l.id = f.lesson_id
                 INNER JOIN nv_courses c ON c.id = f.course_id
                 INNER JOIN nv_course_enrollments e
                   ON e.course_id = f.course_id AND e.user_id = ? AND e.status IN ("active", "completed")
                 WHERE f.state = "ready"
                 ORDER BY f.created_at DESC, f.id DESC
                 LIMIT ' . max(1, min(30, $limit)),
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    /**
     * Lessons available for a note/bookmark picker (enrolled courses only).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function enrolledLessons(int $userId, int $limit = 300): array
    {
        if ($userId <= 0) {
            return [];
        }

        try {
            return Database::fetchAll(
                'SELECT l.id, l.title_ar, l.title_en, c.slug,
                        c.title_ar AS course_title_ar, c.title_en AS course_title_en
                 FROM nv_course_lessons l
                 INNER JOIN nv_courses c ON c.id = l.course_id AND c.status = "published"
                 INNER JOIN nv_course_enrollments e
                   ON e.course_id = c.id AND e.user_id = ? AND e.status IN ("active", "completed")
                 WHERE l.is_visible = 1
                 ORDER BY c.sort_order ASC, l.sort_order ASC, l.id ASC
                 LIMIT ' . max(1, min(500, $limit)),
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    private static function canStudyLesson(int $userId, int $lessonId): bool
    {
        try {
            return (int) Database::scalar(
                'SELECT COUNT(*)
                 FROM nv_course_lessons l
                 INNER JOIN nv_course_enrollments e ON e.course_id = l.course_id
                 WHERE l.id = ? AND l.is_visible = 1 AND e.user_id = ?
                   AND e.status IN ("active", "completed")',
                [$lessonId, $userId]
            ) > 0;
        } catch (Throwable $exception) {
            return false;
        }
    }
}
