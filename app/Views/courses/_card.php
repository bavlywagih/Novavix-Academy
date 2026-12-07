<?php

declare(strict_types=1);

/** @var array<string, mixed> $item */
?>
<article class="course-card home-course-card">
    <a class="course-card-cover" href="<?= e($item['url']) ?>" tabindex="-1" aria-hidden="true">
        <?php if ($item['cover_url'] !== ''): ?>
            <img src="<?= e($item['cover_url']) ?>" alt="" width="480" height="270" loading="lazy" decoding="async">
        <?php else: ?>
            <span class="course-card-cover-empty"><?= icon('layers') ?></span>
        <?php endif; ?>
        <span class="course-card-badges">
            <?php if ($item['is_featured']): ?>
                <span class="course-card-featured"><?= e($item['featured_label']) ?></span>
            <?php endif; ?>
            <?php if ($item['is_free']): ?>
                <span class="course-card-free-badge"><?= e($item['free_label']) ?></span>
            <?php endif; ?>
        </span>
    </a>

    <div class="course-card-body">
        <?php if ($item['categories'] !== []): ?>
            <div class="course-card-chips">
                <?php foreach ($item['categories'] as $category): ?>
                    <a class="course-chip" href="<?= e($category['url']) ?>">
                        <?= icon($category['icon'], 'course-chip-icon') ?>
                        <span><?= e($category['title']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="course-card-top">
            <span class="badge-nv"><?= e($item['level_label']) ?></span>
            <?php if ($item['total_time'] !== ''): ?>
                <span class="course-card-duration"><?= e($item['total_time']) ?></span>
            <?php elseif ($item['duration'] !== ''): ?>
                <span class="course-card-duration"><?= e($item['duration']) ?></span>
            <?php endif; ?>
        </div>

        <h3 class="course-card-title">
            <a href="<?= e($item['url']) ?>"><?= e($item['title']) ?></a>
        </h3>

        <?php if ($item['summary'] !== ''): ?>
            <p class="course-card-summary"><?= e($item['summary']) ?></p>
        <?php endif; ?>

        <?php if ($item['instructor_name'] !== ''): ?>
            <p class="course-card-instructor">
                <small><?= e($item['instructor_label']) ?></small>
                <span><?= e($item['instructor_name']) ?></span>
            </p>
        <?php endif; ?>

        <div class="course-card-meta">
            <?php if ($item['lessons_label'] !== ''): ?>
                <span><?= icon('play', 'course-meta-icon') ?><?= e($item['lessons_label']) ?></span>
            <?php endif; ?>
            <?php if ($item['views_label'] !== ''): ?>
                <span><?= icon('chart', 'course-meta-icon') ?><?= e($item['views_label']) ?></span>
            <?php endif; ?>
        </div>

        <div class="course-card-foot">
            <span class="course-card-price<?= $item['is_free'] ? ' is-free' : '' ?>">
                <?php if ($item['price_display'] !== ''): ?>
                    <strong><?= e($item['price_display']) ?></strong>
                <?php endif; ?>
                <?php if ($item['price_original'] !== ''): ?>
                    <s><?= e($item['price_original']) ?></s>
                <?php endif; ?>
            </span>
            <a class="btn btn-ghost course-card-link" href="<?= e($item['url']) ?>">
                <?= e($item['details_label']) ?>
            </a>
        </div>
    </div>
</article>
