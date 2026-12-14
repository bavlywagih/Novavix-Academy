<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $lastLessons */
/** @var array<int, array<string, mixed>> $history */
/** @var array<int, array<string, mixed>> $notes */
/** @var array<int, array<string, mixed>> $bookmarks */
/** @var array<int, array<string, mixed>> $resources */
/** @var array<int, array<string, mixed>> $lessons */
/** @var array<string, mixed>|null $goal */
/** @var array<string, mixed> $goalProgress */
/** @var array<int, array<string, mixed>> $achievements */
/** @var int $earnedCount */
/** @var array<int, array<string, mixed>> $notifications */
/** @var int $unread */
/** @var array<string, mixed> $lab */

$localized = static function (array $row, string $field): string {
    return (string) ($row[$field . '_ar'] ?? '');
};
$lessonUrl = static fn (array $row): string => url('courses/' . (string) ($row['slug'] ?? '') . '/lesson/' . (int) ($row['lesson_id'] ?? $row['id'] ?? 0));
$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y', strtotime((string) $date)) : '';
$goalPercent = (int) ($goalProgress['minutes_percent'] ?? 0);
?>
<section class="section student-workspace">
    <div class="nv-container">
        <?php require __DIR__ . '/_nav.php'; ?>

        <header class="student-page-head">
            <span class="eyebrow"><?= e(__('phase14.workspace.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('phase14.workspace.title')) ?></h1>
            <p class="section-lead"><?= e(__('phase14.workspace.lead')) ?></p>
        </header>

        <div class="workspace-grid">
            <article class="workspace-card">
                <header>
                    <span class="workspace-card-icon"><?= icon('target') ?></span>
                    <h2><?= e(__('phase14.workspace.goal_card')) ?></h2>
                </header>
                <?php if ($goal === null): ?>
                    <p><?= e(__('phase14.workspace.goal_empty')) ?></p>
                    <a class="btn btn-ghost btn-sm" href="<?= e(url('student/goals')) ?>"><?= e(__('phase14.goals.set')) ?></a>
                <?php else: ?>
                    <p class="workspace-big"><?= e((string) $goalPercent) ?>%</p>
                    <div class="student-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= e((string) $goalPercent) ?>">
                        <span style="width: <?= e((string) $goalPercent) ?>%"></span>
                    </div>
                    <small><?= e(__('phase14.goals.this_week', ['lessons' => (int) $goalProgress['lessons'], 'minutes' => (int) $goalProgress['minutes']])) ?></small>
                    <a class="btn btn-ghost btn-sm" href="<?= e(url('student/goals')) ?>"><?= e(__('phase14.workspace.manage_goal')) ?></a>
                <?php endif; ?>
            </article>

            <article class="workspace-card">
                <header>
                    <span class="workspace-card-icon"><?= icon('award') ?></span>
                    <h2><?= e(__('phase14.workspace.achievements_card')) ?></h2>
                </header>
                <p class="workspace-big"><?= e((string) $earnedCount) ?></p>
                <p><?= e(__('phase14.workspace.achievements_lead')) ?></p>
                <div class="workspace-achievement-row">
                    <?php foreach ($achievements as $achievement): ?>
                        <span class="achievement-pill" title="<?= e($localized($achievement, 'title')) ?>">
                            <?= icon((string) ($achievement['icon'] ?? 'award')) ?>
                        </span>
                    <?php endforeach; ?>
                </div>
                <a class="btn btn-ghost btn-sm" href="<?= e(url('student/achievements')) ?>"><?= e(__('phase14.workspace.view_achievements')) ?></a>
            </article>

            <article class="workspace-card">
                <header>
                    <span class="workspace-card-icon"><?= icon('bell') ?></span>
                    <h2><?= e(__('phase14.workspace.notifications_card')) ?></h2>
                </header>
                <p class="workspace-big"><?= e((string) $unread) ?></p>
                <p><?= e(__('phase14.workspace.notifications_lead')) ?></p>
                <a class="btn btn-ghost btn-sm" href="<?= e(url('student/notifications')) ?>"><?= e(__('phase14.workspace.open_notifications')) ?></a>
            </article>

            <article class="workspace-card">
                <header>
                    <span class="workspace-card-icon"><?= icon('terminal') ?></span>
                    <h2><?= e(__('phase14.workspace.lab_card')) ?></h2>
                </header>
                <p class="workspace-big"><?= e((string) (int) ($lab['projects'] ?? 0)) ?></p>
                <?php if ((bool) ($lab['available'] ?? false)): ?>
                    <p><?= e(__('phase14.workspace.lab_lead')) ?></p>
                    <a class="btn btn-ghost btn-sm" href="<?= e(url('code-lab')) ?>"><?= e(__('phase14.workspace.open_lab')) ?></a>
                <?php else: ?>
                    <p><?= e(__('phase14.workspace.lab_unavailable')) ?></p>
                <?php endif; ?>
            </article>
        </div>

        <div class="workspace-columns">
            <section class="workspace-section" aria-labelledby="workspace-last-title">
                <header class="workspace-section-head">
                    <h2 id="workspace-last-title"><?= e(__('phase14.workspace.last_lessons')) ?></h2>
                </header>
                <?php if ($lastLessons === []): ?>
                    <p class="course-feedback-empty"><?= e(__('phase14.workspace.no_lessons')) ?></p>
                <?php else: ?>
                    <ul class="workspace-list">
                        <?php foreach ($lastLessons as $row): ?>
                            <li>
                                <a href="<?= e($lessonUrl($row)) ?>">
                                    <span class="workspace-list-title"><?= e($localized($row, 'title')) ?></span>
                                    <small><?= e($localized($row, 'course_title')) ?></small>
                                </a>
                                <span class="badge-nv <?= $row['completed_at'] !== null ? 'ok' : 'warn' ?>">
                                    <?= e($row['completed_at'] !== null ? __('phase14.workspace.done') : __('phase14.workspace.in_progress')) ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <section class="workspace-section" aria-labelledby="workspace-history-title">
                <header class="workspace-section-head">
                    <h2 id="workspace-history-title"><?= e(__('phase14.workspace.history')) ?></h2>
                </header>
                <?php if ($history === []): ?>
                    <p class="course-feedback-empty"><?= e(__('phase14.workspace.no_history')) ?></p>
                <?php else: ?>
                    <ul class="workspace-list workspace-history">
                        <?php foreach ($history as $row): ?>
                            <li>
                                <a href="<?= e($lessonUrl($row)) ?>"><?= e($localized($row, 'title')) ?></a>
                                <time datetime="<?= e((string) $row['updated_at']) ?>"><?= e($fmtDate($row['updated_at'])) ?></time>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        </div>

        <section class="workspace-section" id="notes" aria-labelledby="workspace-notes-title">
            <header class="workspace-section-head">
                <h2 id="workspace-notes-title"><?= e(__('phase14.workspace.notes')) ?></h2>
            </header>
            <?php if (\App\Services\Study::notesAvailable()): ?>
                <form class="feedback-form feedback-form-compact" method="post" action="<?= e(url('student/workspace/notes')) ?>">
                    <?= csrf_field() ?>
                    <label class="form-label" for="note-lesson"><?= e(__('phase14.workspace.note_lesson')) ?></label>
                    <select class="form-select" id="note-lesson" name="lesson_id" required>
                        <?php foreach ($lessons as $lesson): ?>
                            <option value="<?= (int) $lesson['id'] ?>">
                                <?= e($localized($lesson, 'course_title') . ' — ' . $localized($lesson, 'title')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <label class="form-label" for="note-body"><?= e(__('phase14.workspace.note_body')) ?></label>
                    <textarea class="form-control" id="note-body" name="body" rows="3" maxlength="2000" required></textarea>
                    <button class="btn btn-nv btn-sm" type="submit"><?= e(__('phase14.workspace.save_note')) ?></button>
                </form>
                <?php if ($notes === []): ?>
                    <p class="course-feedback-empty"><?= e(__('phase14.workspace.no_notes')) ?></p>
                <?php else: ?>
                    <div class="note-list">
                        <?php foreach ($notes as $note): ?>
                            <article class="note-card">
                                <header>
                                    <a href="<?= e(url('courses/' . (string) $note['slug'] . '/lesson/' . (int) $note['lesson_id'])) ?>">
                                        <?= e($localized($note, 'title')) ?>
                                    </a>
                                    <small><?= e($localized($note, 'course_title')) ?> · <?= e($fmtDate($note['updated_at'])) ?></small>
                                </header>
                                <p><?= nl2br(e((string) $note['body'])) ?></p>
                                <form method="post" action="<?= e(url('student/workspace/notes/' . (int) $note['id'] . '/delete')) ?>" data-confirm="<?= e(__('phase14.workspace.note_delete_confirm')) ?>">
                                    <?= csrf_field() ?>
                                    <button class="btn btn-ghost btn-sm" type="submit"><?= icon('trash', 'btn-icon') ?><?= e(__('phase14.workspace.delete')) ?></button>
                                </form>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <p class="course-feedback-empty"><?= e(__('phase14.common.unavailable')) ?></p>
            <?php endif; ?>
        </section>

        <section class="workspace-section" id="bookmarks" aria-labelledby="workspace-bookmarks-title">
            <header class="workspace-section-head">
                <h2 id="workspace-bookmarks-title"><?= e(__('phase14.workspace.bookmarks')) ?></h2>
            </header>
            <?php if (!\App\Services\Study::bookmarksAvailable()): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.common.unavailable')) ?></p>
            <?php elseif ($bookmarks === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.workspace.no_bookmarks')) ?></p>
            <?php else: ?>
                <ul class="workspace-list">
                    <?php foreach ($bookmarks as $bookmark): ?>
                        <li>
                            <a href="<?= e($lessonUrl($bookmark)) ?>">
                                <span class="workspace-list-title"><?= e($localized($bookmark, 'title')) ?></span>
                                <small><?= e($localized($bookmark, 'course_title')) ?></small>
                            </a>
                            <form method="post" action="<?= e(url('student/workspace/bookmarks')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="lesson_id" value="<?= (int) $bookmark['lesson_id'] ?>">
                                <button class="btn btn-ghost btn-sm" type="submit"><?= icon('bookmark', 'btn-icon') ?><?= e(__('phase14.workspace.remove')) ?></button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="workspace-section" aria-labelledby="workspace-resources-title">
            <header class="workspace-section-head">
                <h2 id="workspace-resources-title"><?= e(__('phase14.workspace.resources')) ?></h2>
            </header>
            <?php if ($resources === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.workspace.no_resources')) ?></p>
            <?php else: ?>
                <ul class="workspace-list">
                    <?php foreach ($resources as $resource): ?>
                        <li>
                            <a href="<?= e(url('media/lesson-file/' . (int) $resource['id'])) ?>" target="_blank" rel="noopener">
                                <span class="workspace-list-title"><?= e((string) $resource['original_name']) ?></span>
                                <small><?= e($localized($resource, 'title')) ?></small>
                            </a>
                            <?php
                            $kind = strtolower((string) ($resource['kind'] ?? ''));
                            $kindKey = 'phase14.workspace.kind_' . $kind;
                            $kindLabel = $kind === '' ? '' : (string) __($kindKey);
                            if ($kindLabel === $kindKey) {
                                $kindLabel = strtoupper($kind);
                            }
                            ?>
                            <span class="badge-nv"><?= e($kindLabel) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="workspace-section" aria-labelledby="workspace-notifications-title">
            <header class="workspace-section-head">
                <h2 id="workspace-notifications-title"><?= e(__('phase14.workspace.notifications')) ?></h2>
                <a class="link-btn" href="<?= e(url('student/notifications')) ?>"><?= e(__('phase14.workspace.view_all')) ?></a>
            </header>
            <?php if ($notifications === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.notifications.empty')) ?></p>
            <?php else: ?>
                <ul class="workspace-list">
                    <?php foreach ($notifications as $notification): ?>
                        <li class="<?= $notification['read_at'] === null ? 'is-unread' : '' ?>">
                            <span>
                                <span class="workspace-list-title"><?= e($localized($notification, 'title')) ?></span>
                                <small><?= e($localized($notification, 'body')) ?></small>
                            </span>
                            <time datetime="<?= e((string) $notification['created_at']) ?>"><?= e($fmtDate($notification['created_at'])) ?></time>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
</section>
