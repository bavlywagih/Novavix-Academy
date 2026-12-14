<?php

declare(strict_types=1);

/** @var array<string, mixed> $seo */
/** @var array<string, mixed> $path */
/** @var array<int, array<string, mixed>> $courses */
/** @var array<int, array<string, mixed>> $stages */
/** @var array<string, mixed>|null $stageProgress */
/** @var string $startUrl */
/** @var string $startLabel */
/** @var int $ownedCount */
/** @var int $completedCount */

$arrow = 'arrow-left';
$description = trim((string) $path['description']);
$hasStages = is_array($stages) && $stages !== [] && is_array($stageProgress);
?>
<section class="section path-detail">
    <div class="nv-container">
        <nav class="course-breadcrumb" aria-label="<?= e(__('paths.breadcrumb_label')) ?>">
            <a href="<?= e(url('')) ?>"><?= e(__('nav.home')) ?></a>
            <?= icon('chevron-left', 'course-breadcrumb-sep') ?>
            <a href="<?= e(url('paths')) ?>"><?= e(__('nav.paths')) ?></a>
            <?= icon('chevron-left', 'course-breadcrumb-sep') ?>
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
                    <?php if ($hasStages): ?>
                        <li>
                            <span class="path-fact-label"><?= e(__('paths.stages.timeline_title')) ?></span>
                            <span class="path-fact-value"><?= (int) $stageProgress['stages_count'] ?></span>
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

        <?php if ($hasStages): ?>
            <section class="path-progress-panel" aria-labelledby="path-progress-title">
                <div class="path-progress-head">
                    <h2 id="path-progress-title"><?= e(__('paths.stages.progress_title')) ?></h2>
                    <span class="path-progress-percent">
                        <?= e(__('paths.stages.overall_percent', ['percent' => (int) $stageProgress['percent']])) ?>
                    </span>
                </div>
                <div class="student-progress path-progress-bar" role="progressbar"
                     aria-valuenow="<?= (int) $stageProgress['percent'] ?>" aria-valuemin="0" aria-valuemax="100"
                     aria-label="<?= e(__('paths.stages.progress_title')) ?>">
                    <span class="student-progress-bar" style="width: <?= (int) $stageProgress['percent'] ?>%"></span>
                </div>
                <dl class="path-progress-stats">
                    <div>
                        <dt><?= e(__('paths.stages.completed_stages')) ?></dt>
                        <dd><?= e(__('paths.stages.stages_count', [
                            'completed' => (int) $stageProgress['completed_stages'],
                            'total'     => (int) $stageProgress['stages_count'],
                        ])) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('paths.stages.current_stage')) ?></dt>
                        <dd><?= e($stageProgress['current_title'] !== '' ? (string) $stageProgress['current_title'] : __('paths.stages.none')) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('paths.stages.next_stage')) ?></dt>
                        <dd><?= e($stageProgress['next_title'] !== '' ? (string) $stageProgress['next_title'] : __('paths.stages.none')) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('paths.stages.skills_title')) ?></dt>
                        <dd><?= e(__('paths.stages.remaining_courses', ['count' => (int) $stageProgress['remaining_courses']])) ?></dd>
                    </div>
                </dl>
                <div class="path-skills">
                    <h3 class="path-skills-title"><?= e(__('paths.stages.skills_title')) ?></h3>
                    <?php if (($stageProgress['skills'] ?? []) !== []): ?>
                        <ul class="path-skills-list">
                            <?php foreach ((array) $stageProgress['skills'] as $skill): ?>
                                <li class="path-skill-chip"><?= icon('check', 'path-skill-icon') ?><?= e((string) $skill) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="path-skills-empty"><?= e(__('paths.stages.skills_empty')) ?></p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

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
        <?php if ($hasStages): ?>
            <header class="path-roadmap-head">
                <span class="eyebrow"><?= e(__('paths.stages.timeline_eyebrow')) ?></span>
                <h2 class="section-title"><?= e(__('paths.stages.timeline_title')) ?></h2>
                <p class="section-lead"><?= e(__('paths.stages.timeline_lead')) ?></p>
            </header>

            <ol class="path-stages-timeline">
                <?php foreach ($stages as $index => $stage): ?>
                    <?php
                    $stageStatus = (string) $stage['status'];
                    $statusLabel = match ($stageStatus) {
                        'completed' => __('paths.stages.status_completed'),
                        'current'   => __('paths.stages.status_current'),
                        default     => __('paths.stages.status_upcoming'),
                    };
                    ?>
                    <li class="path-stage-item is-<?= e($stageStatus) ?>" data-stage-status="<?= e($stageStatus) ?>">
                        <div class="path-stage-rail" aria-hidden="true">
                            <span class="path-stage-marker">
                                <?= $stageStatus === 'completed' ? icon('check') : (string) ($index + 1) ?>
                            </span>
                        </div>
                        <article class="path-stage-card phase27-stage-card">
                            <header class="path-stage-head">
                                <div>
                                    <span class="path-stage-eyebrow"><?= e(__('paths.stages.stage_label', ['number' => $index + 1])) ?></span>
                                    <h3 class="path-stage-title"><?= e((string) $stage['title']) ?></h3>
                                </div>
                                <span class="path-stage-badge is-<?= e($stageStatus) ?>"><?= e((string) $statusLabel) ?></span>
                            </header>

                            <?php if ((string) $stage['description'] !== ''): ?>
                                <p class="path-stage-desc"><?= e((string) $stage['description']) ?></p>
                            <?php endif; ?>

                            <?php if ((int) $stage['total_courses'] > 0): ?>
                                <div class="path-stage-progress">
                                    <div class="student-progress" role="progressbar" aria-valuenow="<?= (int) $stage['percent'] ?>"
                                         aria-valuemin="0" aria-valuemax="100"
                                         aria-label="<?= e(__('paths.stages.stage_progress', [
                                             'percent'   => (int) $stage['percent'],
                                             'completed' => (int) $stage['completed_courses'],
                                             'total'     => (int) $stage['total_courses'],
                                         ])) ?>">
                                        <span class="student-progress-bar" style="width: <?= (int) $stage['percent'] ?>%"></span>
                                    </div>
                                    <span class="path-stage-progress-label">
                                        <?= e(__('paths.stages.stage_progress', [
                                            'percent'   => (int) $stage['percent'],
                                            'completed' => (int) $stage['completed_courses'],
                                            'total'     => (int) $stage['total_courses'],
                                        ])) ?>
                                    </span>
                                </div>
                            <?php endif; ?>

                            <?php if ((array) $stage['target_skills'] !== []): ?>
                                <div class="path-stage-skills">
                                    <span class="path-stage-label"><?= e(__('paths.stages.skills_label')) ?></span>
                                    <ul class="path-skills-list">
                                        <?php foreach ((array) $stage['target_skills'] as $skill): ?>
                                            <li class="path-skill-chip"><?= e((string) $skill) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>

                            <?php if ((array) $stage['prerequisites'] !== []): ?>
                                <div class="path-stage-prereq<?= !empty($stage['blocked']) ? ' is-blocked' : '' ?>">
                                    <span class="path-stage-label"><?= e(__('paths.stages.prerequisites_label')) ?></span>
                                    <ul class="path-prereq-list">
                                        <?php foreach ((array) $stage['prerequisites'] as $prereq): ?>
                                            <li><?= e((string) $prereq) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <?php if (!empty($stage['blocked'])): ?>
                                        <p class="path-stage-warning"><?= icon('info', 'path-meta-icon') ?><?= e(__('paths.stages.prereq_warning')) ?></p>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ((array) $stage['courses'] === []): ?>
                                <p class="path-stage-empty"><?= e(__('paths.stages.no_courses')) ?></p>
                            <?php else: ?>
                                <ul class="path-stage-courses-list">
                                    <?php foreach ((array) $stage['courses'] as $course): ?>
                                        <li class="path-stage-course">
                                            <a class="path-stage-course-media" href="<?= e($course['url']) ?>" tabindex="-1" aria-hidden="true">
                                                <?php if ((string) ($course['cover_url'] ?? '') !== ''): ?>
                                                    <img src="<?= e((string) $course['cover_url']) ?>" alt="" width="160" height="90" loading="lazy" decoding="async">
                                                <?php else: ?>
                                                    <span class="path-stage-course-empty"><?= icon('play') ?></span>
                                                <?php endif; ?>
                                            </a>
                                            <div class="path-stage-course-body">
                                                <div class="path-stage-course-top">
                                                    <?php if ((string) ($course['level_label'] ?? '') !== ''): ?>
                                                        <span class="badge-nv"><?= e((string) $course['level_label']) ?></span>
                                                    <?php endif; ?>
                                                    <?php if (!empty($course['owned'])): ?>
                                                        <span class="path-step-owned"><?= e(__('paths.owned_badge')) ?></span>
                                                    <?php endif; ?>
                                                    <?php if (!empty($course['is_free'])): ?>
                                                        <span class="path-step-price is-free"><?= e(__('paths.stages.free')) ?></span>
                                                    <?php elseif ((string) ($course['price_display'] ?? '') !== ''): ?>
                                                        <span class="path-step-price"><?= e((string) $course['price_display']) ?></span>
                                                    <?php endif; ?>
                                                </div>
                                                <h4 class="path-stage-course-title">
                                                    <a href="<?= e($course['url']) ?>"><?= e((string) $course['title']) ?></a>
                                                </h4>
                                                <?php if (!empty($course['owned'])): ?>
                                                    <div class="path-stage-course-progress">
                                                        <div class="student-progress" role="progressbar"
                                                             aria-valuenow="<?= (int) $course['percent'] ?>" aria-valuemin="0" aria-valuemax="100"
                                                             aria-label="<?= e(__('student.course.progress_label', ['title' => (string) $course['title']])) ?>">
                                                            <span class="student-progress-bar" style="width: <?= (int) $course['percent'] ?>%"></span>
                                                        </div>
                                                        <span class="path-stage-course-progress-label">
                                                            <?= e((string) $course['status_label']) ?>
                                                            <span aria-hidden="true">·</span>
                                                            <?= e(__('paths.owned_progress', ['percent' => (int) $course['percent']])) ?>
                                                        </span>
                                                    </div>
                                                <?php endif; ?>
                                                <div class="path-stage-course-foot">
                                                    <div class="path-step-meta">
                                                        <?php if ((string) ($course['lessons_label'] ?? '') !== ''): ?>
                                                            <span><?= icon('play', 'path-meta-icon') ?><?= e((string) $course['lessons_label']) ?></span>
                                                        <?php endif; ?>
                                                        <?php if ((string) ($course['total_time'] ?? '') !== ''): ?>
                                                            <span><?= icon('clock', 'path-meta-icon') ?><?= e((string) $course['total_time']) ?></span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <a class="btn btn-ghost btn-sm path-step-link" href="<?= e((string) $course['continue_url']) ?>">
                                                        <?= e((string) $course['continue_label']) ?>
                                                        <?= icon($arrow, 'path-btn-icon') ?>
                                                    </a>
                                                </div>
                                            </div>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </article>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php else: ?>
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
        <?php endif; ?>
    </div>
</section>
