<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var int $earned */

$total  = count($items);
$pct    = $total > 0 ? (int) round($earned / $total * 100) : 0;
$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y', strtotime((string) $date)) : '';
?>
<section class="section student-achievements">
    <div class="nv-container">
        <?php require __DIR__ . '/_nav.php'; ?>

        <header class="student-page-head">
            <span class="eyebrow"><?= e(__('phase14.achievements.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('phase14.achievements.title')) ?></h1>
            <p class="section-lead"><?= e(__('phase14.achievements.lead')) ?></p>
        </header>

        <div class="achievements-summary">
            <p class="achievements-count"><?= e((string) $earned) ?> <span>/ <?= e((string) $total) ?></span></p>
            <div class="student-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= e((string) $pct) ?>">
                <span style="width: <?= e((string) $pct) ?>%"></span>
            </div>
            <small><?= e(__('phase14.achievements.progress', ['earned' => $earned, 'total' => $total])) ?></small>
        </div>

        <?php if ($items === []): ?>
            <div class="course-feedback-empty">
                <?= icon('award') ?>
                <p><?= e(__('phase14.common.unavailable')) ?></p>
            </div>
        <?php else: ?>
            <div class="achievement-grid">
                <?php foreach ($items as $item): ?>
                    <?php $isEarned = (bool) ($item['earned'] ?? false); ?>
                    <article class="achievement-card<?= $isEarned ? ' is-earned' : ' is-locked' ?>">
                        <span class="achievement-icon"><?= icon((string) ($item['icon'] ?? 'award')) ?></span>
                        <h2><?= e(\App\Services\Growth::localize($item, 'title')) ?></h2>
                        <p><?= e(\App\Services\Growth::localize($item, 'description')) ?></p>
                        <?php if ($isEarned): ?>
                            <span class="badge-nv ok"><?= e(__('phase14.achievements.earned_on', ['date' => $fmtDate($item['awarded_at'])])) ?></span>
                        <?php else: ?>
                            <span class="badge-nv"><?= e(__('phase14.achievements.locked')) ?></span>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
