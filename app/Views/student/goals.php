<?php

declare(strict_types=1);

/** @var array<string, mixed>|null $goal */
/** @var array{lessons: int, minutes: int, lessons_percent: int, minutes_percent: int, achieved: bool, week_start: string} $progress */
/** @var array<int, array<string, mixed>> $history */

$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y', strtotime((string) $date)) : '';
$targetMinutes = (int) ($goal['weekly_minutes'] ?? 0);
$targetLessons = (int) ($goal['weekly_lessons'] ?? 0);
?>
<section class="section student-goals">
    <div class="nv-container">
        <?php require __DIR__ . '/_nav.php'; ?>

        <header class="student-page-head">
            <span class="eyebrow"><?= e(__('phase14.goals.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('phase14.goals.title')) ?></h1>
            <p class="section-lead"><?= e(__('phase14.goals.lead')) ?></p>
        </header>

        <?php if (!\App\Services\Goals::available()): ?>
            <div class="course-feedback-empty"><p><?= e(__('phase14.common.unavailable')) ?></p></div>
        <?php else: ?>
            <div class="goals-grid">
                <section class="workspace-section" aria-labelledby="goal-current-title">
                    <header class="workspace-section-head">
                        <h2 id="goal-current-title"><?= e(__('phase14.goals.current')) ?></h2>
                    </header>
                    <?php if ($goal === null): ?>
                        <p class="course-feedback-empty"><?= e(__('phase14.goals.none')) ?></p>
                    <?php else: ?>
                        <p class="goals-week"><?= e(__('phase14.goals.week_of', ['date' => $fmtDate($progress['week_start'])])) ?></p>
                        <div class="goal-progress-row">
                            <span><?= e(__('phase14.goals.lessons_target')) ?></span>
                            <strong><?= e((string) $progress['lessons']) ?> / <?= e((string) $targetLessons) ?></strong>
                        </div>
                        <div class="student-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= e((string) $progress['lessons_percent']) ?>">
                            <span style="width: <?= e((string) $progress['lessons_percent']) ?>%"></span>
                        </div>
                        <div class="goal-progress-row">
                            <span><?= e(__('phase14.goals.minutes_target')) ?></span>
                            <strong><?= e((string) $progress['minutes']) ?> / <?= e((string) $targetMinutes) ?></strong>
                        </div>
                        <div class="student-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= e((string) $progress['minutes_percent']) ?>">
                            <span style="width: <?= e((string) $progress['minutes_percent']) ?>%"></span>
                        </div>
                        <p class="goals-note"><?= e(__('phase14.goals.minutes_note')) ?></p>
                        <?php if ($progress['achieved']): ?>
                            <span class="badge-nv ok"><?= e(__('phase14.goals.achieved')) ?></span>
                        <?php endif; ?>
                        <form method="post" action="<?= e(url('student/goals/stop')) ?>" data-confirm="<?= e(__('phase14.goals.stop_confirm')) ?>">
                            <?= csrf_field() ?>
                            <button class="btn btn-ghost btn-sm" type="submit"><?= e(__('phase14.goals.stop')) ?></button>
                        </form>
                    <?php endif; ?>
                </section>

                <section class="workspace-section" aria-labelledby="goal-form-title">
                    <header class="workspace-section-head">
                        <h2 id="goal-form-title"><?= e($goal === null ? __('phase14.goals.set') : __('phase14.goals.update')) ?></h2>
                    </header>
                    <form class="feedback-form feedback-form-compact" method="post" action="<?= e(url($goal === null ? 'student/goals' : 'student/goals/update')) ?>">
                        <?= csrf_field() ?>
                        <label class="form-label" for="weekly-minutes"><?= e(__('phase14.goals.minutes_label')) ?></label>
                        <input class="form-control" id="weekly-minutes" type="number" name="weekly_minutes" min="0" max="10080" value="<?= e((string) $targetMinutes) ?>">
                        <label class="form-label" for="weekly-lessons"><?= e(__('phase14.goals.lessons_label')) ?></label>
                        <input class="form-control" id="weekly-lessons" type="number" name="weekly_lessons" min="0" max="200" value="<?= e((string) $targetLessons) ?>">
                        <p class="form-help"><?= e(__('phase14.goals.form_help')) ?></p>
                        <button class="btn btn-nv btn-sm" type="submit"><?= e(__('phase14.goals.save')) ?></button>
                    </form>
                </section>
            </div>

            <section class="workspace-section" aria-labelledby="goal-history-title">
                <header class="workspace-section-head">
                    <h2 id="goal-history-title"><?= e(__('phase14.goals.history')) ?></h2>
                </header>
                <?php if ($history === []): ?>
                    <p class="course-feedback-empty"><?= e(__('phase14.goals.no_history')) ?></p>
                <?php else: ?>
                    <table class="nv-table">
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('phase14.goals.started')) ?></th>
                                <th scope="col"><?= e(__('phase14.goals.minutes')) ?></th>
                                <th scope="col"><?= e(__('phase14.goals.lessons')) ?></th>
                                <th scope="col"><?= e(__('phase14.goals.status')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($history as $row): ?>
                                <tr>
                                    <td><?= e($fmtDate($row['started_on'])) ?></td>
                                    <td><?= e((string) (int) $row['weekly_minutes']) ?></td>
                                    <td><?= e((string) (int) $row['weekly_lessons']) ?></td>
                                    <td>
                                        <?php if ((int) $row['is_active'] === 1): ?>
                                            <span class="badge-nv ok"><?= e(__('phase14.goals.active')) ?></span>
                                        <?php else: ?>
                                            <span class="badge-nv"><?= e(__('phase14.goals.status_stopped')) ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</section>
