<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $announcements */
/** @var array<string, mixed> $course */
/** @var bool $canManageCourse */
/** @var array<string, mixed> $student */

$announcements = $announcements ?? [];
$canManageCourse = (bool) ($canManageCourse ?? false);

if ($announcements === [] && !$canManageCourse) {
    return;
}

$localized = static function (array $row, string $field): string {
    return (string) (locale() === 'ar'
        ? ($row[$field . '_ar'] ?? '')
        : (($row[$field . '_en'] ?? '') !== '' ? $row[$field . '_en'] : ($row[$field . '_ar'] ?? '')));
};
$fmt = static fn ($date): string => $date !== null && $date !== ''
    ? date('d/m/Y', strtotime((string) $date))
    : '';
?>
<section class="course-feedback" id="announcements" aria-labelledby="course-announcements-title">
    <header class="course-feedback-head">
        <div>
            <h2 id="course-announcements-title" class="section-title"><?= e(__('phase14.announcements.title')) ?></h2>
            <p class="section-lead"><?= e(__('phase14.announcements.lead')) ?></p>
        </div>
        <?php if ($canManageCourse): ?>
            <a class="btn btn-ghost btn-sm" href="<?= e(url('instructor/courses/' . (int) $course['id'] . '/announcements')) ?>">
                <?= icon('pen', 'btn-icon') ?><?= e(__('phase14.announcements.manage')) ?>
            </a>
        <?php endif; ?>
    </header>

    <?php if ($announcements === []): ?>
        <p class="course-feedback-empty"><?= e(__('phase14.announcements.empty')) ?></p>
    <?php else: ?>
        <div class="announcement-list">
            <?php foreach ($announcements as $announcement): ?>
                <article class="announcement-card<?= (int) ($announcement['is_pinned'] ?? 0) === 1 ? ' is-pinned' : '' ?>">
                    <header>
                        <h3><?= e($localized($announcement, 'title')) ?></h3>
                        <?php if ((int) ($announcement['is_pinned'] ?? 0) === 1): ?>
                            <span class="badge-nv"><?= icon('pin', 'badge-icon') ?><?= e(__('phase14.announcements.pinned')) ?></span>
                        <?php endif; ?>
                        <?php if ($announcement['published_at'] === null): ?>
                            <span class="badge-nv warn"><?= e(__('phase14.announcements.draft')) ?></span>
                        <?php endif; ?>
                    </header>
                    <p><?= nl2br(e($localized($announcement, 'body'))) ?></p>
                    <footer class="announcement-meta">
                        <span><?= e($fmt($announcement['published_at'] ?? $announcement['created_at'])) ?></span>
                        <?php if (trim((string) ($announcement['first_name'] ?? '') . (string) ($announcement['last_name'] ?? '')) !== ''): ?>
                            <span><?= e(trim((string) $announcement['first_name'] . ' ' . (string) $announcement['last_name'])) ?></span>
                        <?php endif; ?>
                    </footer>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
