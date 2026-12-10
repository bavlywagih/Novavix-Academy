<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use Throwable;

/**
 * Course announcements. Students only see announcements of courses they are
 * enrolled in; managers may read drafts of their own courses.
 */
final class Announcements
{
    public static function available(): bool
    {
        return Schema::hasTable('nv_course_announcements');
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function canManage(int $courseId, array $user): bool
    {
        if ($courseId <= 0 || (int) ($user['id'] ?? 0) <= 0) {
            return false;
        }

        if (in_array((string) ($user['role_name'] ?? ''), ['super_admin', 'admin'], true)) {
            return true;
        }

        if ((string) ($user['role_name'] ?? '') !== 'instructor') {
            return false;
        }

        try {
            return (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_courses
                 WHERE id = ?
                   AND (instructor_id = ? OR (instructor_id IS NULL AND created_by = ?))',
                [$courseId, (int) $user['id'], (int) $user['id']]
            ) > 0;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function forCourse(int $courseId, bool $includeDrafts = false, int $limit = 20): array
    {
        if ($courseId <= 0 || !self::available()) {
            return [];
        }

        try {
            $where = $includeDrafts ? '' : ' AND a.published_at IS NOT NULL AND a.published_at <= NOW()';

            return Database::fetchAll(
                'SELECT a.*, u.first_name, u.last_name
                 FROM nv_course_announcements a
                 LEFT JOIN nv_users u ON u.id = a.author_id
                 WHERE a.course_id = ?' . $where . '
                 ORDER BY a.is_pinned DESC, a.published_at DESC, a.id DESC
                 LIMIT ' . max(1, min(100, $limit)),
                [$courseId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $user
     * @return array{ok: bool, error?: string, id?: int}
     */
    public static function create(int $courseId, array $user, array $input): array
    {
        if (!self::available() || !self::canManage($courseId, $user)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        $titleAr = mb_substr(trim((string) ($input['title_ar'] ?? '')), 0, 160);
        $titleEn = mb_substr(trim((string) ($input['title_en'] ?? '')), 0, 160);
        $bodyAr  = mb_substr(trim((string) ($input['body_ar'] ?? '')), 0, 2000);
        $bodyEn  = mb_substr(trim((string) ($input['body_en'] ?? '')), 0, 2000);

        if ($titleAr === '' || $bodyAr === '') {
            return ['ok' => false, 'error' => 'empty'];
        }

        $pinned    = !empty($input['is_pinned']);
        $published = !empty($input['is_published']);

        try {
            Database::execute(
                'INSERT INTO nv_course_announcements
                    (course_id, author_id, title_ar, title_en, body_ar, body_en, is_pinned, published_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $courseId,
                    (int) $user['id'],
                    $titleAr,
                    $titleEn !== '' ? $titleEn : $titleAr,
                    $bodyAr,
                    $bodyEn !== '' ? $bodyEn : $bodyAr,
                    $pinned ? 1 : 0,
                    $published ? date('Y-m-d H:i:s') : null,
                ]
            );
            $id = Database::lastInsertId();
        } catch (Throwable $exception) {
            Logger::warning('announcements.create_failed', ['course_id' => $courseId]);

            return ['ok' => false, 'error' => 'server'];
        }

        if ($published && $id > 0) {
            Notifications::notifyCourse(
                $courseId,
                'announcement',
                'phase14.notifications.announcement_title',
                ['title' => $titleAr],
                'phase14.notifications.announcement_body',
                ['title' => $titleAr, 'course' => self::courseTitle($courseId)],
                url('courses/' . self::courseSlug($courseId) . '#announcements'),
                'announcement.' . $id
            );
        }

        return ['ok' => true, 'id' => $id];
    }

    /**
     * @param array<string, mixed> $user
     * @return array{ok: bool, error?: string}
     */
    public static function update(int $id, array $user, array $input): array
    {
        if (!self::available() || $id <= 0) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        try {
            $row = Database::fetch('SELECT * FROM nv_course_announcements WHERE id = ?', [$id]);
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        if ($row === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        if (!self::canManage((int) $row['course_id'], $user)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        $titleAr = mb_substr(trim((string) ($input['title_ar'] ?? '')), 0, 160);
        $titleEn = mb_substr(trim((string) ($input['title_en'] ?? '')), 0, 160);
        $bodyAr  = mb_substr(trim((string) ($input['body_ar'] ?? '')), 0, 2000);
        $bodyEn  = mb_substr(trim((string) ($input['body_en'] ?? '')), 0, 2000);

        if ($titleAr === '' || $bodyAr === '') {
            return ['ok' => false, 'error' => 'empty'];
        }

        $pinned    = !empty($input['is_pinned']);
        $published = !empty($input['is_published']);

        try {
            Database::execute(
                'UPDATE nv_course_announcements
                 SET title_ar = ?, title_en = ?, body_ar = ?, body_en = ?, is_pinned = ?,
                     published_at = CASE WHEN ? = 1 AND published_at IS NULL THEN NOW() ELSE published_at END
                 WHERE id = ?',
                [
                    $titleAr,
                    $titleEn !== '' ? $titleEn : $titleAr,
                    $bodyAr,
                    $bodyEn !== '' ? $bodyEn : $bodyAr,
                    $pinned ? 1 : 0,
                    $published ? 1 : 0,
                    $id,
                ]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true];
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function delete(int $id, array $user): array
    {
        if (!self::available() || $id <= 0) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        try {
            $row = Database::fetch('SELECT course_id FROM nv_course_announcements WHERE id = ?', [$id]);
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        if ($row === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        if (!self::canManage((int) $row['course_id'], $user)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        try {
            Database::execute('DELETE FROM nv_course_announcements WHERE id = ?', [$id]);
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true];
    }

    public static function courseSlug(int $courseId): string
    {
        try {
            return (string) Database::scalar('SELECT slug FROM nv_courses WHERE id = ?', [$courseId]);
        } catch (Throwable $exception) {
            return '';
        }
    }

    public static function courseTitle(int $courseId): string
    {
        try {
            $row = Database::fetch('SELECT title_ar, title_en FROM nv_courses WHERE id = ?', [$courseId]);
        } catch (Throwable $exception) {
            return '';
        }

        if ($row === null) {
            return '';
        }

        return locale() === 'ar'
            ? (string) $row['title_ar']
            : ((string) $row['title_en'] !== '' ? (string) $row['title_en'] : (string) $row['title_ar']);
    }
}
