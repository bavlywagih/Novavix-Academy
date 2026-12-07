<?php

declare(strict_types=1);

/** @var array<string, mixed> $item */

$arrow = is_rtl() ? 'arrow-left' : 'arrow-up-right';
?>
<article class="path-card">
    <a class="path-card-cover" href="<?= e($item['url']) ?>" tabindex="-1" aria-hidden="true">
        <?php if ($item['image_url'] !== ''): ?>
            <img src="<?= e($item['image_url']) ?>" alt="" width="640" height="360" loading="lazy" decoding="async">
        <?php else: ?>
            <span class="path-card-cover-empty"><?= icon('route') ?></span>
        <?php endif; ?>
        <?php if ($item['level_label'] !== ''): ?>
            <span class="path-card-level"><?= e($item['level_label']) ?></span>
        <?php endif; ?>
    </a>

    <div class="path-card-body">
        <?php if ($item['category'] !== null): ?>
            <span class="path-card-category">
                <?= icon($item['category']['icon'], 'path-card-category-icon') ?>
                <span><?= e($item['category']['title']) ?></span>
            </span>
        <?php endif; ?>

        <h2 class="path-card-title">
            <a href="<?= e($item['url']) ?>"><?= e($item['title']) ?></a>
        </h2>

        <?php if ($item['summary'] !== ''): ?>
            <p class="path-card-summary"><?= e($item['summary']) ?></p>
        <?php endif; ?>

        <ul class="path-card-meta">
            <li><?= icon('layers', 'path-meta-icon') ?><?= e(__('paths.course_count', ['count' => (int) $item['courses_count']])) ?></li>
            <?php if ($item['duration_label'] !== ''): ?>
                <li><?= icon('clock', 'path-meta-icon') ?><?= e($item['duration_label']) ?></li>
            <?php endif; ?>
        </ul>

        <div class="path-card-foot">
            <a class="path-card-link" href="<?= e($item['url']) ?>">
                <span><?= e(__('paths.explore')) ?></span>
                <?= icon($arrow, 'path-card-arrow') ?>
            </a>
        </div>
    </div>
</article>
