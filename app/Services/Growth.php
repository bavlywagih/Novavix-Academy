<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Lang;

/**
 * Shared helpers for the Phase 14 growth features.
 *
 * Every optional table is probed before use so a deployment that has not
 * applied migration 015 still renders regular pages without a 500. Reads
 * degrade to empty data; writes report "unavailable" to their caller.
 */
final class Growth
{
    public const TABLES = [
        'nv_course_reviews',
        'nv_review_reports',
        'nv_student_goals',
        'nv_achievements',
        'nv_user_achievements',
        'nv_notifications',
        'nv_course_announcements',
        'nv_course_questions',
        'nv_course_answers',
        'nv_instructor_profiles',
        'nv_lesson_notes',
        'nv_lesson_bookmarks',
    ];

    public static function available(): bool
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    public static function has(string $table): bool
    {
        return Schema::hasTable($table);
    }

    /**
     * Both language variants for persisted content. Notifications and other
     * rows are written once and rendered later in either locale.
     *
     * @param array<string, string|int> $replace
     * @return array{ar: string, en: string}
     */
    public static function translate(string $key, array $replace = []): array
    {
        return [
            'ar' => Lang::line($key, $replace, 'ar'),
            'en' => Lang::line($key, $replace, 'en'),
        ];
    }

    /**
     * Locale-aware title/body pair from a row that stores both variants.
     *
     * @param array<string, mixed> $row
     */
    public static function localize(array $row, string $field): string
    {
        $locale = locale();
        $value  = (string) ($row[$field . '_' . $locale] ?? '');

        if ($value !== '') {
            return $value;
        }

        $fallback = (string) ($row[$field . '_ar'] ?? '');

        return $fallback !== '' ? $fallback : (string) ($row[$field . '_en'] ?? '');
    }

    /**
     * Clamp an integer from user input.
     */
    public static function clampInt($raw, int $min, int $max): int
    {
        if (!is_scalar($raw) || !is_numeric((string) $raw)) {
            return $min;
        }

        return max($min, min($max, (int) $raw));
    }

    public static function isInstructor(array $user): bool
    {
        return (int) ($user['role_id'] ?? 0) > 0
            && in_array((string) ($user['role_name'] ?? ''), ['instructor', 'admin', 'super_admin'], true);
    }
}
