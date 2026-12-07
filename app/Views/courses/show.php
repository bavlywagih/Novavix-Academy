<?php

declare(strict_types=1);

/** @var array<string, mixed> $course */
/** @var array<int, array<string, mixed>> $sections */
/** @var array<string, mixed>|null $selected */
/** @var bool $lessonMissing */
/** @var array<string, mixed> $schema */
?>
<script type="application/ld+json" nonce="<?= e(csp_nonce()) ?>"><?= json_encode(
    $schema,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?></script>

<section class="section course-public">
    <div class="nv-container">
        <nav class="course-breadcrumb" aria-label="<?= e(__('course_public.eyebrow')) ?>">
            <a href="<?= e(url('/')) ?>"><?= e((string) setting('brand.name', 'Novavix Academy')) ?></a>
            <span aria-hidden="true">/</span>
            <a href="<?= e(url('courses')) ?>"><?= e(__('course_catalog.title')) ?></a>
            <span aria-hidden="true">/</span>
            <span><?= e($course['title']) ?></span>
        </nav>

        <div class="course-hero">
            <div class="course-hero-copy">
                <span class="eyebrow"><?= e(__('course_public.eyebrow')) ?></span>
                <?php if ($course['is_featured']): ?>
                    <span class="badge-nv course-featured-badge"><?= e(__('course_catalog.featured')) ?></span>
                <?php endif; ?>
                <h1 class="section-title"><?= e($course['title']) ?></h1>
                <?php if ($course['categories'] !== []): ?>
                    <div class="course-card-chips">
                        <?php foreach ($course['categories'] as $category): ?>
                            <a class="course-chip" href="<?= e($category['url']) ?>">
                                <?= icon($category['icon'], 'course-chip-icon') ?>
                                <span><?= e($category['title']) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($course['summary'] !== ''): ?>
                    <p class="section-lead"><?= e($course['summary']) ?></p>
                <?php endif; ?>

                <div class="course-meta">
                    <?php if ($course['level_label'] !== ''): ?>
                        <span><?= e(__('course_public.level')) ?>: <strong><?= e($course['level_label']) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['duration'] !== ''): ?>
                        <span><?= e(__('course_public.duration')) ?>: <strong><?= e($course['duration']) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['lessons_count'] > 0): ?>
                        <span><?= e(__('course_public.lessons')) ?>: <strong><?= e((string) $course['lessons_count']) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['total_time'] !== ''): ?>
                        <span><?= e(__('course_public.total_time')) ?>: <strong><?= e($course['total_time']) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['views_count'] > 0): ?>
                        <span><?= e(__('course_public.views')) ?>: <strong><?= e(number_format($course['views_count'])) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['price_display'] !== ''): ?>
                        <span class="course-price<?= $course['is_free'] ? ' is-free' : '' ?>">
                            <strong><?= e($course['price_display']) ?></strong>
                            <?php if ($course['price_original'] !== ''): ?>
                                <s><?= e($course['price_original']) ?></s>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>

                <?php if ($course['instructor_name'] !== ''): ?>
                    <div class="course-instructor">
                        <span class="course-avatar" aria-hidden="true"><?= e($course['instructor_initials']) ?></span>
                        <span>
                            <small><?= e(__('course_public.instructor')) ?></small>
                            <strong><?= e($course['instructor_name']) ?></strong>
                        </span>
                    </div>
                <?php endif; ?>
            </div>

            <div class="course-cover">
                <?php if ($course['cover_url'] !== ''): ?>
                    <img src="<?= e($course['cover_url']) ?>" alt="<?= e($course['title']) ?>" width="480" height="270">
                <?php else: ?>
                    <span class="course-cover-empty"><?= icon('layers') ?></span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($course['description'] !== ''): ?>
            <div class="course-description">
                <p><?= nl2br(e($course['description'])) ?></p>
            </div>
        <?php endif; ?>

        <?php if ($lessonMissing): ?>
            <div class="alert-nv error" role="alert"><?= e(__('course_public.lesson_missing')) ?></div>
        <?php endif; ?>

        <div class="course-layout">
            <aside class="course-outline" aria-labelledby="course-outline-title">
                <h2 id="course-outline-title"><?= e(__('course_public.lessons')) ?></h2>
                <p class="course-outline-note"><?= e(__('course_public.preview')) ?></p>

                <?php if ($sections === []): ?>
                    <p><?= e(__('course_public.empty')) ?></p>
                <?php endif; ?>

                <?php foreach ($sections as $section): ?>
                    <div class="course-section">
                        <h3><?= e($section['title']) ?></h3>
                        <?php if ($section['summary'] !== ''): ?>
                            <p class="course-section-summary"><?= e($section['summary']) ?></p>
                        <?php endif; ?>
                        <ol>
                            <?php foreach ($section['lessons'] as $lesson): ?>
                                <li>
                                    <a class="course-lesson-link<?= $selected !== null && (int) $selected['id'] === (int) $lesson['id'] ? ' is-active' : '' ?><?= $lesson['locked'] ? ' is-locked' : '' ?>"
                                       href="<?= e($lesson['url']) ?>">
                                        <span class="course-lesson-main">
                                            <span class="course-lesson-title"><?= e($lesson['title']) ?></span>
                                            <?php if ($lesson['description'] !== ''): ?>
                                                <small class="course-lesson-sub"><?= e($lesson['description']) ?></small>
                                            <?php endif; ?>
                                            <?php if ($lesson['duration_label'] !== ''): ?>
                                                <small class="course-lesson-duration"><?= e($lesson['duration_label']) ?></small>
                                            <?php endif; ?>
                                        </span>
                                        <?php if (!$lesson['locked']): ?>
                                            <span class="badge-nv ok"><?= e(__('course_public.free')) ?></span>
                                        <?php else: ?>
                                            <span class="course-lesson-lock" title="<?= e(__('course_public.locked_title')) ?>">
                                                <?= icon('lock') ?>
                                            </span>
                                        <?php endif; ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </div>
                <?php endforeach; ?>
            </aside>

            <div class="course-lesson-panel">
                <?php if ($selected === null): ?>
                    <p class="course-pick"><?= e(__('course_public.lessons')) ?></p>
                    <p class="course-preview-note"><?= e(__('course_public.preview')) ?></p>
                <?php elseif ($selected['locked']): ?>
                    <h2><?= e($selected['title']) ?></h2>
                    <div class="course-locked">
                        <?= icon('lock') ?>
                        <div>
                            <strong><?= e(__('course_public.locked_title')) ?></strong>
                            <p><?= e(__('course_public.locked')) ?></p>
                        </div>
                    </div>
                    <a class="btn btn-ghost" href="<?= e(url('courses')) ?>"><?= e(__('course_public.browse')) ?></a>
                <?php else: ?>
                    <h2><?= e($selected['title']) ?></h2>
                    <?php if ($selected['description'] !== ''): ?>
                        <p class="course-lesson-desc"><?= e($selected['description']) ?></p>
                    <?php endif; ?>
                    <div class="course-lesson-actions">
                        <a class="btn btn-nv" href="<?= e($selected['watch_url']) ?>">
                            <?= icon('play', 'btn-icon') ?><?= e(__('course_public.start')) ?>
                        </a>
                        <?php if ($selected['duration_label'] !== ''): ?>
                            <span class="course-lesson-duration"><?= e($selected['duration_label']) ?></span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
