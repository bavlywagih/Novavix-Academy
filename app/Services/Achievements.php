<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use Throwable;

/**
 * Achievement definitions are stored as data and awards are written once per
 * student. Evaluation is idempotent; opening a page cannot grant anything.
 */
final class Achievements
{
    public static function available(): bool
    {
        return Schema::hasTable('nv_achievements') && Schema::hasTable('nv_user_achievements');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function definitions(): array
    {
        if (!self::available()) {
            return [];
        }

        try {
            return Database::fetchAll('SELECT * FROM nv_achievements ORDER BY sort_order, id');
        } catch (Throwable $exception) {
            return [];
        }
    }

    /**
     * Award every achievement whose condition is now met. Returns only the
     * rows granted by this call so callers can show a single toast.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function evaluate(int $userId): array
    {
        if ($userId <= 0 || !self::available()) {
            return [];
        }

        try {
            $metrics = self::metrics($userId);
            $awarded = [];

            foreach (self::definitions() as $definition) {
                $key       = (string) $definition['condition_key'];
                $threshold = max(1, (int) $definition['threshold']);

                if (!array_key_exists($key, $metrics) || (int) $metrics[$key] < $threshold) {
                    continue;
                }

                $inserted = Database::execute(
                    'INSERT IGNORE INTO nv_user_achievements (user_id, achievement_id) VALUES (?, ?)',
                    [$userId, (int) $definition['id']]
                );

                if ($inserted <= 0) {
                    continue;
                }

                $awarded[] = $definition;

                Notifications::notify(
                    $userId,
                    'achievement',
                    'phase14.notifications.achievement_title',
                    ['title' => Growth::localize($definition, 'title')],
                    'phase14.notifications.achievement_body',
                    ['title' => Growth::localize($definition, 'title'), 'text' => Growth::localize($definition, 'description')],
                    url('student/achievements'),
                    'achievement.' . (string) $definition['slug']
                );
            }

            return $awarded;
        } catch (Throwable $exception) {
            Logger::warning('achievements.evaluate_failed', ['user_id' => $userId]);

            return [];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function forUser(int $userId): array
    {
        if ($userId <= 0 || !self::available()) {
            return [];
        }

        try {
            $rows = Database::fetchAll(
                'SELECT a.*, ua.awarded_at
                 FROM nv_achievements a
                 LEFT JOIN nv_user_achievements ua
                   ON ua.achievement_id = a.id AND ua.user_id = ?
                 ORDER BY a.sort_order, a.id',
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }

        $earned = 0;

        foreach ($rows as $row) {
            if ($row['awarded_at'] !== null) {
                $earned++;
            }
        }

        foreach ($rows as &$row) {
            $row['earned'] = $row['awarded_at'] !== null;
        }
        unset($row);

        return $rows;
    }

    public static function earnedCount(int $userId): int
    {
        if ($userId <= 0 || !self::available()) {
            return 0;
        }

        try {
            return (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_user_achievements WHERE user_id = ?',
                [$userId]
            );
        } catch (Throwable $exception) {
            return 0;
        }
    }

    /**
     * @return array<string, int>
     */
    private static function metrics(int $userId): array
    {
        $metrics = [
            'courses_started'   => 0,
            'lessons_completed' => 0,
            'courses_completed' => 0,
            'paths_completed'   => 0,
            'learning_streak'   => 0,
            'lab_projects'      => 0,
        ];

        if (Schema::hasTable('nv_course_enrollments')) {
            $metrics['courses_started'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_enrollments WHERE user_id = ?',
                [$userId]
            );
            $metrics['courses_completed'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_enrollments WHERE user_id = ? AND completed_at IS NOT NULL',
                [$userId]
            );
        }

        if (Schema::hasTable('nv_lesson_progress')) {
            $metrics['lessons_completed'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_lesson_progress WHERE user_id = ? AND completed_at IS NOT NULL',
                [$userId]
            );
            $metrics['learning_streak'] = self::streak($userId);
        }

        if (Schema::hasTable('nv_learning_paths') && Schema::hasTable('nv_learning_path_courses')) {
            $metrics['paths_completed'] = (int) Database::scalar(
                'SELECT COUNT(*)
                 FROM nv_learning_paths p
                 WHERE p.status = "published"
                   AND EXISTS (SELECT 1 FROM nv_learning_path_courses pc WHERE pc.path_id = p.id)
                   AND NOT EXISTS (
                       SELECT 1
                       FROM nv_learning_path_courses pc
                       WHERE pc.path_id = p.id
                         AND (
                             SELECT COUNT(*) FROM nv_course_lessons l
                             WHERE l.course_id = pc.course_id AND l.is_visible = 1
                         ) > (
                             SELECT COUNT(*) FROM nv_lesson_progress pr
                             INNER JOIN nv_course_lessons l2
                               ON l2.id = pr.lesson_id AND l2.is_visible = 1
                             WHERE pr.user_id = ? AND pr.course_id = pc.course_id
                               AND pr.completed_at IS NOT NULL
                         )
                   )',
                [$userId]
            );
        }

        if (Schema::hasTable('nv_lab_projects')) {
            $metrics['lab_projects'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_lab_projects WHERE user_id = ?',
                [$userId]
            );
        }

        return $metrics;
    }

    /**
     * Consecutive learning days ending today or yesterday. A gap of more than
     * one day ends the streak.
     */
    private static function streak(int $userId): int
    {
        try {
            $rows = Database::fetchAll(
                'SELECT DISTINCT DATE(updated_at) AS day
                 FROM nv_lesson_progress
                 WHERE user_id = ? AND updated_at >= DATE_SUB(CURDATE(), INTERVAL 120 DAY)
                 ORDER BY day DESC',
                [$userId]
            );
        } catch (Throwable $exception) {
            return 0;
        }

        if ($rows === []) {
            return 0;
        }

        $days = array_map(static fn (array $row): string => (string) $row['day'], $rows);
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));

        if ($days[0] !== $today && $days[0] !== $yesterday) {
            return 0;
        }

        $streak = 1;
        $cursor = $days[0];

        for ($i = 1, $count = count($days); $i < $count; $i++) {
            $expected = date('Y-m-d', strtotime($cursor . ' -1 day'));

            if ($days[$i] !== $expected) {
                break;
            }

            $streak++;
            $cursor = $days[$i];
        }

        return $streak;
    }
}
