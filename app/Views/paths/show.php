<?php

declare(strict_types=1);

/** @var array<string, mixed> $seo */
/** @var array<string, mixed> $path */
/** @var array<int, array<string, mixed>> $courses */
/** @var string $startUrl */
/** @var string $startLabel */
/** @var int $ownedCount */
/** @var int $completedCount */

$arrow = is_rtl() ? 'arrow-left' : 'arrow-up-right';
$description = trim((string) $path['description']);
?>
<section class="section path-detail">
    <div class="nv-container">
        <nav class="course-breadcrumb" aria-label="<?= e(__('paths.breadcrumb_label')) ?>">
            <a href="<?= e(url('home')) ?>"><?= e(__('nav.home')) ?></a>
            <?= icon(is_rtl() ? 'chevron-left' : 'chevron-right', 'course-breadcrumb-sep') ?>
            <a href="<?= e(url('paths')) ?>"><?= e(__('nav.paths')) ?></a>
            <?= icon(is_rtl() ? 'chevron-left' : 'chevron-right', 'course-breadcrumb-sep') ?>
            <span aria-current="page"><?= e($path['title']) ?></span>
        </nav>

        <div class="path-hero">
            <div class="path-hero-copy">
                <div class="path-hero-tags">
                    <span class="eyebrow"><?= e(__('paths.eyebrow_detail')) ?></span>
                    <?php if ($path['category'] !== null): ?>
                        <span class="path-card-category">
                            <?= icon($path['category']['icon'], 'path-card-category-icon') ?>
                            <span><?= e($path['category']['title']) ?></span>
                        </span>
                    <?php endif; ?>
                </div>

                <h1 class="section-title path-title"><?= e($path['title']) ?></h1>

                <?php if ($path['summary'] !== ''): ?>
                    <p class="section-lead"><?= e($path['summary']) ?></p>
                <?php endif; ?>

                <ul class="path-facts">
                    <?php if ($path['level_label'] !== ''): ?>
                        <li>
                            <span class="path-fact-label"><?= e(__('paths.level_label')) ?></span>
                            <span class="path-fact-value"><?= e($path['level_label']) ?></span>
                        </li>
                    <?php endif; ?>
                    <li>
                        <span class="path-fact-label"><?= e(__('paths.courses_label')) ?></span>
                        <span class="path-fact-value"><?= (int) $path['courses_count'] ?></span>
                    </li>
                    <?php if ($path['duration_label'] !== ''): ?>
                        <li>
                            <span class="path-fact-label"><?= e(__('paths.duration_label')) ?></span>
                            <span class="path-fact-value"><?= e($path['duration_label']) ?></span>
                        </li>
                    <?php endif; ?>
                </ul>

                <?php if ($ownedCount > 0): ?>
                    <p class="path-owned-summary">
                        <?= icon('check', 'path-owned-icon') ?>
                        <span><?= e(__('paths.owned_summary', [
                            'owned'     => $ownedCount,
                            'total'     => (int) $path['courses_count'],
                            'completed' => $completedCount,
                        ])) ?></span>
                    </p>
                <?php endif; ?>

                <div class="path-hero-actions">
                    <a class="btn btn-nv" href="<?= e($startUrl) ?>">
                        <?= e($startLabel) ?>
                        <?= icon($arrow, 'path-btn-icon') ?>
                    </a>
                    <a class="btn btn-ghost" href="<?= e(url('paths')) ?>"><?= e(__('paths.all_paths')) ?></a>
                </div>
            </div>

            <div class="path-hero-media">
                <?php if ($path['image_url'] !== ''): ?>
                    <img src="<?= e($path['image_url']) ?>" alt="" width="960" height="540" decoding="async">
                <?php else: ?>
                    <span class="path-hero-media-empty"><?= icon('route') ?></span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($description !== ''): ?>
            <section class="path-about" aria-labelledby="path-about-title">
                <h2 id="path-about-title"><?= e(__('paths.about_title')) ?></h2>
                <div class="path-description"><?= nl2br(e($description)) ?></div>
            </section>
        <?php endif; ?>
    </div>
</section>

<section class="section path-roadmap-section">
    <div class="nv-container">
        <header class="path-roadmap-head">
            <span class="eyebrow"><?= e(__('paths.roadmap_eyebrow')) ?></span>
            <h2 class="section-title"><?= e(__('paths.roadmap_title')) ?></h2>
            <p class="section-lead"><?= e(__('paths.roadmap_lead')) ?></p>
        </header>

        <ol class="path-roadmap">
            <?php foreach ($courses as $course): ?>
                <li class="path-step">
                    <span class="path-step-marker" aria-hidden="true"></span>

                    <article class="path-step-card">
                        <a class="path-step-media" href="<?= e($course['url']) ?>" tabindex="-1" aria-hidden="true">
                            <?php if ($course['cover_url'] !== ''): ?>
                                <img src="<?= e($course['cover_url']) ?>" alt="" width="320" height="180" loading="lazy" decoding="async">
                            <?php else: ?>
                                <span class="path-step-media-empty"><?= icon('play') ?></span>
                            <?php endif; ?>
                        </a>

                        <div class="path-step-body">
                            <div class="path-step-top">
                                <?php if ($course['level_label'] !== ''): ?>
                                    <span class="badge-nv"><?= e($course['level_label']) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($course['owned'])): ?>
                                    <span class="path-step-owned"><?= e(__('paths.owned_badge')) ?></span>
                                <?php endif; ?>
                                <?php if ($course['is_free']): ?>
                                    <span class="path-step-price is-free"><?= e($course['price_display']) ?></span>
                                <?php elseif ($course['price_display'] !== ''): ?>
                                    <span class="path-step-price"><?= e($course['price_display']) ?></span>
                                <?php endif; ?>
                            </div>

                            <h3 class="path-step-title">
                                <a href="<?= e($course['url']) ?>"><?= e($course['title']) ?></a>
                            </h3>

                            <?php if ($course['summary'] !== ''): ?>
                                <p class="path-step-summary"><?= e($course['summary']) ?></p>
                            <?php endif; ?>

                            <?php if (!empty($course['owned'])): ?>
                                <div class="path-step-progress">
                                    <div class="student-progress" role="progressbar" aria-valuenow="<?= (int) $course['percent'] ?>"
                                         aria-valuemin="0" aria-valuemax="100"
                                         aria-label="<?= e(__('student.course.progress_label', ['title' => (string) $course['title']])) ?>">
                                        <span class="student-progress-bar" style="width: <?= (int) $course['percent'] ?>%"></span>
                                    </div>
                                    <span class="path-step-progress-label">
                                        <?= e((string) $course['status_label']) ?>
                                        <span aria-hidden="true">·</span>
                                        <?= e(__('paths.owned_progress', ['percent' => (int) $course['percent']])) ?>
                                    </span>
                                </div>
                            <?php endif; ?>

                            <div class="path-step-foot">
                                <div class="path-step-meta">
                                    <?php if ($course['lessons_label'] !== ''): ?>
                                        <span><?= icon('play', 'path-meta-icon') ?><?= e($course['lessons_label']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($course['total_time'] !== ''): ?>
                                        <span><?= icon('clock', 'path-meta-icon') ?><?= e($course['total_time']) ?></span>
                                    <?php endif; ?>
                                </div>
                                <a class="btn btn-ghost path-step-link" href="<?= e($course['continue_url']) ?>">
                                    <?= e($course['continue_label']) ?>
                                    <?= icon($arrow, 'path-btn-icon') ?>
                                </a>
                            </div>
                        </div>
                    </article>
                </li>
            <?php endforeach; ?>
        </ol>
    </div>
</section>
