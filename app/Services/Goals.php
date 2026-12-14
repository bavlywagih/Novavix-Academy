<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Throwable;

/**
 * Personal weekly goals. Progress is derived from completed lessons and the
 * duration of those lessons; simply opening a video never counts as watched
 * minutes. The UI labels the value as an estimate.
 */
final class Goals
{
    public const MAX_MINUTES = 10080; // one week
    public const MAX_LESSONS = 200;

    public static function available(): bool
    {
        return Schema::hasTable('nv_student_goals');
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function current(int $userId): ?array
    {
        if ($userId <= 0 || !self::available()) {
            return null;
        }

        try {
            $row = Database::fetch(
                'SELECT * FROM nv_student_goals
                 WHERE user_id = ? AND is_active = 1
                 ORDER BY started_on DESC, id DESC
                 LIMIT 1',
                [$userId]
            );
        } catch (Throwable $exception) {
            return null;
        }

        return $row;
    }

    /**
     * @return array{
     *   lessons: int,
     *   minutes: int,
     *   lessons_percent: int,
     *   minutes_percent: int,
     *   achieved: bool,
     *   week_start: string
     * }
     */
    public static function progress(int $userId, ?array $goal = null): array
    {
        $goal  = $goal ?? self::current($userId);
        $monday = date('Y-m-d', strtotime('monday this week'));

        $result = [
            'lessons'           => 0,
            'minutes'           => 0,
            'lessons_percent'   => 0,
            'minutes_percent'   => 0,
            'achieved'          => false,
            'week_start'        => $monday,
        ];

        if ($userId <= 0 || $goal === null || !Schema::hasTable('nv_lesson_progress')) {
            return $result;
        }

        try {
            $row = Database::fetch(
                'SELECT COUNT(*) AS lessons,
                        COALESCE(SUM(LEAST(COALESCE(l.duration_seconds, 0), 86400)), 0) AS seconds
                 FROM nv_lesson_progress p
                 INNER JOIN nv_course_lessons l ON l.id = p.lesson_id AND l.is_visible = 1
                 WHERE p.user_id = ? AND p.completed_at IS NOT NULL
                   AND p.completed_at >= ?',
                [$userId, $monday . ' 00:00:00']
            );
        } catch (Throwable $exception) {
            return $result;
        }

        $lessons = (int) ($row['lessons'] ?? 0);
        $minutes = (int) floor(((int) ($row['seconds'] ?? 0)) / 60);

        $result['lessons'] = $lessons;
        $result['minutes'] = $minutes;

        $targetLessons = (int) ($goal['weekly_lessons'] ?? 0);
        $targetMinutes = (int) ($goal['weekly_minutes'] ?? 0);

        $result['lessons_percent'] = $targetLessons > 0
            ? min(100, (int) round($lessons * 100 / $targetLessons))
            : 0;
        $result['minutes_percent'] = $targetMinutes > 0
            ? min(100, (int) round($minutes * 100 / $targetMinutes))
            : 0;
        $result['achieved'] = ($targetLessons <= 0 || $lessons >= $targetLessons)
            && ($targetMinutes <= 0 || $minutes >= $targetMinutes)
            && ($targetLessons > 0 || $targetMinutes > 0);

        return $result;
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public static function save(int $userId, $minutes, $lessons): array
    {
        if ($userId <= 0 || !self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $minutes = Growth::clampInt($minutes, 0, self::MAX_MINUTES);
        $lessons = Growth::clampInt($lessons, 0, self::MAX_LESSONS);

        if ($minutes <= 0 && $lessons <= 0) {
            return ['ok' => false, 'error' => 'empty'];
        }

        try {
            Database::transaction(static function () use ($userId, $minutes, $lessons): void {
                Database::execute(
                    'UPDATE nv_student_goals SET is_active = 0 WHERE user_id = ? AND is_active = 1',
                    [$userId]
                );
                Database::execute(
                    'INSERT INTO nv_student_goals (user_id, weekly_minutes, weekly_lessons, started_on, is_active)
                     VALUES (?, ?, ?, CURDATE(), 1)',
                    [$userId, $minutes, $lessons]
                );
            });
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true];
    }

    /**
     * Edit the active goal in place so its start date and history row stay
     * intact. Falls back to creating a goal when none is active.
     *
     * @return array{ok: bool, error?: string}
     */
    public static function update(int $userId, $minutes, $lessons): array
    {
        if ($userId <= 0 || !self::available()) {
            return ['ok' => false, 'error' => 'unavailable'];
        }

        $minutes = Growth::clampInt($minutes, 0, self::MAX_MINUTES);
        $lessons = Growth::clampInt($lessons, 0, self::MAX_LESSONS);

        if ($minutes <= 0 && $lessons <= 0) {
            return ['ok' => false, 'error' => 'empty'];
        }

        if (self::current($userId) === null) {
            return self::save($userId, $minutes, $lessons);
        }

        try {
            Database::transaction(static function () use ($userId, $minutes, $lessons): void {
                $goal = Database::fetch(
                    'SELECT id FROM nv_student_goals
                     WHERE user_id = ? AND is_active = 1
                     ORDER BY started_on DESC, id DESC LIMIT 1 FOR UPDATE',
                    [$userId]
                );

                if ($goal === null) {
                    Database::execute(
                        'INSERT INTO nv_student_goals (user_id, weekly_minutes, weekly_lessons, started_on, is_active)
                         VALUES (?, ?, ?, CURDATE(), 1)',
                        [$userId, $minutes, $lessons]
                    );

                    return;
                }

                Database::execute(
                    'UPDATE nv_student_goals
                     SET weekly_minutes = ?, weekly_lessons = ?, updated_at = NOW()
                     WHERE id = ? AND user_id = ?',
                    [$minutes, $lessons, (int) $goal['id'], $userId]
                );
            });
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true];
    }

    public static function stop(int $userId): bool
    {
        if ($userId <= 0 || !self::available()) {
            return false;
        }

        try {
            return Database::execute(
                'UPDATE nv_student_goals SET is_active = 0 WHERE user_id = ? AND is_active = 1',
                [$userId]
            ) >= 0;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * Recent goals including their final week progress label data.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function history(int $userId, int $limit = 6): array
    {
        if ($userId <= 0 || !self::available()) {
            return [];
        }

        try {
            return Database::fetchAll(
                'SELECT * FROM nv_student_goals
                 WHERE user_id = ?
                 ORDER BY started_on DESC, id DESC
                 LIMIT ' . max(1, min(20, $limit)),
                [$userId]
            );
        } catch (Throwable $exception) {
            return [];
        }
    }
}
