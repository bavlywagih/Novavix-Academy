<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Public instructor profile and the instructor's own profile editor.
 *
 * Only a user who currently has at least one published course has a public
 * page. Private account data (email, phone, role internals) is never selected
 * for the public payload.
 */
final class InstructorProfile
{
    public static function available(): bool
    {
        return Schema::hasTable('nv_instructor_profiles');
    }

    /**
     * Active instructors who currently teach at least one published course.
     * Ordered by real enrolment reach, then by published-course count. Nothing
     * is padded when the academy has no published teaching yet.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function featured(int $limit = 4): array
    {
        $limit = max(1, min(8, $limit));
        $hasProfiles = self::available();

        $headline = $hasProfiles
            ? 'COALESCE(NULLIF(p.headline_ar, ""), "")'
            : '""';

        $join = $hasProfiles
            ? ' LEFT JOIN nv_instructor_profiles p ON p.user_id = u.id'
            : '';

        $group = $hasProfiles
            ? 'u.id, u.first_name, u.last_name, p.headline_ar'
            : 'u.id, u.first_name, u.last_name';

        try {
            $rows = Database::fetchAll(
                'SELECT u.id, u.first_name, u.last_name, ' . $headline . ' AS headline_ar,
                        COUNT(DISTINCT c.id) AS course_count,
                        (SELECT COUNT(DISTINCT e.user_id)
                         FROM nv_course_enrollments e
                         INNER JOIN nv_courses ec ON ec.id = e.course_id
                         WHERE ec.instructor_id = u.id AND ec.status = "published") AS students
                 FROM nv_users u
                 INNER JOIN nv_courses c ON c.instructor_id = u.id AND c.status = "published"' . $join . '
                 WHERE u.status = "active"
                 GROUP BY ' . $group . '
                 ORDER BY students DESC, course_count DESC, u.id ASC
                 LIMIT ' . $limit
            );
        } catch (Throwable $exception) {
            return [];
        }

        return array_map(static function (array $row): array {
            $name = trim((string) $row['first_name'] . ' ' . (string) $row['last_name']);

            return [
                'id'           => (int) $row['id'],
                'name'         => $name,
                'initials'     => self::initials($name),
                'headline'     => trim((string) ($row['headline_ar'] ?? '')),
                'course_count' => (int) $row['course_count'],
                'students'     => (int) $row['students'],
                'url'          => url('instructors/' . (int) $row['id']),
            ];
        }, $rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        try {
            $user = Database::fetch(
                'SELECT u.id, u.first_name, u.last_name, u.bio, u.created_at
                 FROM nv_users u
                 WHERE u.id = ? AND u.status = "active"',
                [$userId]
            );

            if ($user === null) {
                return null;
            }

            $courses = Database::fetchAll(
                'SELECT c.*,
                        (SELECT COUNT(*) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                        (SELECT COALESCE(SUM(l.duration_seconds), 0) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS total_seconds
                 FROM nv_courses c
                 WHERE c.instructor_id = ? AND c.status = "published"
                 ORDER BY c.sort_order ASC, c.id DESC',
                [$userId]
            );

            if ($courses === []) {
                return null;
            }

            $profile = ['headline_ar' => '', 'specialties_ar' => '', 'experience_ar' => ''];

            if (self::available()) {
                $row = Database::fetch('SELECT * FROM nv_instructor_profiles WHERE user_id = ?', [$userId]);

                if ($row !== null) {
                    $profile = array_merge($profile, $row);
                }
            }

            $courseIds = array_map(static fn (array $row): int => (int) $row['id'], $courses);
            $rating    = self::rating($courseIds);

            $students = (int) Database::scalar(
                'SELECT COUNT(DISTINCT e.user_id)
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id
                 WHERE c.instructor_id = ? AND c.status = "published"',
                [$userId]
            );

            return [
                'id'          => (int) $user['id'],
                'name'        => trim((string) $user['first_name'] . ' ' . (string) $user['last_name']),
                'initials'    => self::initials(trim((string) $user['first_name'] . ' ' . (string) $user['last_name'])),
                'bio'         => trim((string) ($user['bio'] ?? '')),
                'joined'      => substr((string) $user['created_at'], 0, 10),
                'profile'     => $profile,
                'courses'     => CourseCards::map($courses),
                'course_count'=> count($courses),
                'students'    => $students,
                'rating'      => $rating,
                'paths'       => self::paths($userId),
            ];
        } catch (Throwable $exception) {
            return null;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function paths(int $userId): array
    {
        try {
            $rows = Database::fetchAll(
                'SELECT p.*,
                        (SELECT COUNT(*) FROM nv_learning_path_courses pc WHERE pc.path_id = p.id) AS course_count
                 FROM nv_learning_paths p
                 WHERE p.created_by = ? AND p.status = "published"
                 ORDER BY p.sort_order ASC, p.id DESC',
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }

        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'id'      => (int) $row['id'],
                'title'   => (string) $row['title_ar'],
                'url'     => url('paths/' . (string) $row['slug']),
                'summary' => (string) $row['summary_ar'],
                'count'   => (int) $row['course_count'],
                'image'   => CourseMedia::pathCoverUrl((int) $row['id'], $row['image_path'] ?? null),
            ];
        }

        return $items;
    }

    /**
     * @param array<int, int> $courseIds
     * @return array{average: float, count: int}|null
     */
    private static function rating(array $courseIds): ?array
    {
        if ($courseIds === [] || !Schema::hasTable('nv_course_reviews')) {
            return null;
        }

        try {
            $row = Database::fetch(
                'SELECT ROUND(AVG(rating), 1) AS average, COUNT(*) AS total
                 FROM nv_course_reviews
                 WHERE status = "published"
                   AND course_id IN (' . implode(',', array_fill(0, count($courseIds), '?')) . ')',
                $courseIds
            );
        } catch (Throwable $exception) {
            return null;
        }

        $count = (int) ($row['total'] ?? 0);

        return $count > 0 ? ['average' => (float) $row['average'], 'count' => $count] : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function own(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        try {
            $user = Database::fetch(
                'SELECT id, first_name, last_name, bio FROM nv_users WHERE id = ?',
                [$userId]
            );
        } catch (Throwable $exception) {
            return null;
        }

        if ($user === null) {
            return null;
        }

        $profile = ['headline_ar' => '', 'specialties_ar' => '', 'experience_ar' => ''];

        if (self::available()) {
            try {
                $row = Database::fetch('SELECT * FROM nv_instructor_profiles WHERE user_id = ?', [$userId]);

                if ($row !== null) {
                    $profile = array_merge($profile, $row);
                }
            } catch (Throwable $exception) {
                // Keep defaults.
            }
        }

        return ['user' => $user, 'profile' => $profile];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public static function save(int $userId, array $input): array
    {
        if ($userId <= 0 || !self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $values = [];

        foreach (['headline', 'specialties'] as $field) {
            $values[$field . '_ar'] = mb_substr(
                trim((string) ($input[$field . '_ar'] ?? '')),
                0,
                300
            );
        }

        $values['experience_ar'] = mb_substr(
            trim((string) ($input['experience_ar'] ?? '')),
            0,
            1000
        );

        try {
            Database::execute(
                'INSERT INTO nv_instructor_profiles
                    (user_id, headline_ar, specialties_ar, experience_ar)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    headline_ar = VALUES(headline_ar),
                    specialties_ar = VALUES(specialties_ar),
                    experience_ar = VALUES(experience_ar)',
                [
                    $userId,
                    $values['headline_ar'],
                    $values['specialties_ar'],
                    $values['experience_ar'],
                ]
            );
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function publishedCourses(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        try {
            $rows = Database::fetchAll(
                'SELECT c.*,
                        (SELECT COUNT(*) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS lesson_count,
                        (SELECT COALESCE(SUM(l.duration_seconds), 0) FROM nv_course_lessons l
                         WHERE l.course_id = c.id AND l.is_visible = 1) AS total_seconds
                 FROM nv_courses c
                 WHERE c.instructor_id = ? AND c.status = "published"
                 ORDER BY c.sort_order ASC, c.id DESC',
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }

        return CourseCards::map($rows);
    }

    private static function initials(string $name): string
    {
        $parts   = preg_split('/\s+/u', trim($name)) ?: [];
        $letters = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            if ($part !== '') {
                $letters .= mb_substr($part, 0, 1);
            }
        }

        return $letters === '' ? '?' : mb_strtoupper($letters);
    }
}
