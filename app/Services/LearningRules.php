<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Core\Settings;
use Throwable;

/**
 * Site-wide learning rules that are stored as settings (no schema change).
 *
 * The only rule today is the auto-completion threshold: how much of a lesson's
 * media a student has to actually watch before the lesson counts as complete.
 * Watched time is measured server-side from `nv_lesson_watch`, which only grows
 * through heartbeat deltas that are themselves capped and paced
 * (StudentLearning::savePosition), so a seek to the end cannot trigger this.
 *
 * 0 disables auto-completion and leaves the manual "تم الدرس" button as the only
 * way to mark a lesson done. Text-only lessons are never auto-completed.
 */
final class LearningRules
{
    public const KEY = 'learning.auto_complete_percent';

    public const DEFAULT_AUTO_COMPLETE_PERCENT = 90;

    /**
     * Percentage of watched media required to auto-complete a lesson (0–100).
     */
    public static function autoCompletePercent(): int
    {
        $value = setting(self::KEY, (string) self::DEFAULT_AUTO_COMPLETE_PERCENT);

        if (!is_numeric($value)) {
            return self::DEFAULT_AUTO_COMPLETE_PERCENT;
        }

        return max(0, min(100, (int) floor((float) $value)));
    }

    /**
     * Persist the auto-completion threshold. Requires admin.access + courses.manage,
     * the same gate as the certificate eligibility policy it is edited beside.
     *
     * @return array{ok: bool, error?: string, auto_complete_percent?: int}
     */
    public static function saveAutoCompletePercent(int $actorUserId, $input): array
    {
        $actor = AdminPolicy::actor($actorUserId);

        if ($actor === null) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        $permissions = AdminPolicy::permissions($actor);

        if (!AdminPolicy::canAccessAdmin($actor, $permissions)
            || !in_array('courses.manage', $permissions, true)
        ) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        $percent = filter_var($input, FILTER_VALIDATE_INT);

        if ($percent === false || $percent < 0 || $percent > 100) {
            return ['ok' => false, 'error' => 'threshold'];
        }

        try {
            Settings::set(
                self::KEY,
                (string) $percent,
                'int',
                'learning',
                'Percentage of a lesson video that counts as watched'
            );
        } catch (Throwable $exception) {
            Logger::error('learning_rules.save_failed', [
                'user_id' => $actorUserId,
                'message' => $exception->getMessage(),
            ]);

            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true, 'auto_complete_percent' => self::autoCompletePercent()];
    }
}
