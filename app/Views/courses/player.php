<?php

declare(strict_types=1);

/** @var array<string, mixed> $course */
/** @var array<string, mixed> $lesson */
/** @var string $sectionTitle */
/** @var array<string, mixed> $media */
/** @var int $position */
/** @var int $total */
/** @var array<string, mixed>|null $previous */
/** @var array<string, mixed>|null $next */

$prevIcon = is_rtl() ? 'chevron-right' : 'chevron-left';
$nextIcon = is_rtl() ? 'chevron-left' : 'chevron-right';
$courseUrl = url('courses/' . $course['slug']);
$hasFiles = $media['files'] !== [];
$hasInline = $media['embed_url'] !== null
    || $media['link_url'] !== null
    || $media['text'] !== ''
    || $media['invalid'];
$showStage = $hasInline || !$hasFiles;
?>
<section class="section course-player">
    <div class="nv-container">
        <nav class="course-breadcrumb" aria-label="<?= e(__('course_public.eyebrow')) ?>">
            <a href="<?= e(url('courses')) ?>"><?= e(__('course_catalog.title')) ?></a>
            <span aria-hidden="true">/</span>
            <a href="<?= e($courseUrl) ?>"><?= e($course['title']) ?></a>
            <span aria-hidden="true">/</span>
            <span><?= e($lesson['title']) ?></span>
        </nav>

        <header class="course-player-head">
            <span class="eyebrow"><?= e(__('course_public.player')) ?></span>
            <h1 class="section-title"><?= e($lesson['title']) ?></h1>

            <div class="course-player-meta">
                <span class="badge-nv ok"><?= e(__('course_public.free')) ?></span>
                <?php if ($sectionTitle !== ''): ?>
                    <span><?= e(__('course_public.section')) ?>: <strong><?= e($sectionTitle) ?></strong></span>
                <?php endif; ?>
                <?php if ($lesson['duration_label'] !== ''): ?>
                    <span><?= e(__('course_public.duration')) ?>: <strong><?= e($lesson['duration_label']) ?></strong></span>
                <?php endif; ?>
                <?php if ($total > 0): ?>
                    <span><?= e(__('course_public.lesson_of', ['current' => $position, 'total' => $total])) ?></span>
                <?php endif; ?>
            </div>

            <?php if ($lesson['description'] !== ''): ?>
                <p class="course-player-lead"><?= e($lesson['description']) ?></p>
            <?php endif; ?>
        </header>

        <?php if ($showStage): ?>
        <div class="course-player-stage<?= $media['type'] === 'video' && $media['embed_url'] !== null ? ' is-video' : ($media['type'] === 'text' ? ' is-text' : '') ?>">
            <?php if ($media['type'] === 'video'): ?>
                <?php if ($media['embed_url'] !== null): ?>
                    <iframe src="<?= e($media['embed_url']) ?>"
                            title="<?= e($lesson['title']) ?>"
                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                            referrerpolicy="strict-origin-when-cross-origin"
                            allowfullscreen loading="lazy"></iframe>
                <?php elseif ($media['invalid']): ?>
                    <p class="course-player-empty" role="alert"><?= e(__('course_public.invalid_video')) ?></p>
                <?php else: ?>
                    <p class="course-player-empty"><?= e(__('course_public.no_content')) ?></p>
                <?php endif; ?>
            <?php elseif ($media['type'] === 'link'): ?>
                <?php if ($media['link_url'] !== null): ?>
                    <p class="course-player-link">
                        <a class="btn btn-nv" href="<?= e($media['link_url']) ?>" target="_blank" rel="noopener noreferrer">
                            <?= icon('arrow-up-right', 'btn-icon') ?><?= e(__('course_public.open_link')) ?>
                        </a>
                    </p>
                <?php elseif ($media['invalid']): ?>
                    <p class="course-player-empty" role="alert"><?= e(__('course_public.invalid_link')) ?></p>
                <?php else: ?>
                    <p class="course-player-empty"><?= e(__('course_public.no_content')) ?></p>
                <?php endif; ?>
            <?php elseif ($media['text'] !== ''): ?>
                <p class="course-player-text"><?= nl2br(e($media['text'])) ?></p>
            <?php else: ?>
                <p class="course-player-empty"><?= e(__('course_public.no_content')) ?></p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($media['embed_url'] !== null): ?>
            <p class="course-player-notice"><?= e(__('course_public.video_notice')) ?></p>
        <?php endif; ?>

        <?php if ($hasFiles): ?>
            <section class="course-player-files" aria-labelledby="course-player-files-title">
                <h2 id="course-player-files-title"><?= e(__('course_public.files')) ?></h2>
                <div class="course-files">
                    <?php foreach ($media['files'] as $file): ?>
                        <?php if ((string) $file['kind'] === 'image'): ?>
                            <a href="<?= e((string) $file['url']) ?>" target="_blank" rel="noopener noreferrer">
                                <img src="<?= e((string) $file['url']) ?>" alt="<?= e((string) $file['name']) ?>" loading="lazy">
                            </a>
                        <?php else: ?>
                            <video controls preload="metadata" playsinline>
                                <source src="<?= e((string) $file['url']) ?>" type="<?= e((string) $file['mime']) ?>">
                            </video>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <nav class="course-player-nav" aria-label="<?= e(__('course_public.player')) ?>">
            <div class="course-player-nav-side">
                <?php if ($previous !== null): ?>
                    <a class="course-player-step" href="<?= e($previous['watch_url']) ?>">
                        <?= icon($prevIcon, 'course-player-step-icon') ?>
                        <span>
                            <small><?= e(__('course_public.previous_lesson')) ?></small>
                            <strong><?= e($previous['title']) ?></strong>
                        </span>
                    </a>
                <?php endif; ?>
            </div>

            <a class="btn btn-ghost course-player-back" href="<?= e($courseUrl) ?>">
                <?= e(__('course_public.back_to_course')) ?>
            </a>

            <div class="course-player-nav-side is-end">
                <?php if ($next !== null): ?>
                    <a class="course-player-step" href="<?= e($next['watch_url']) ?>">
                        <span>
                            <small><?= e(__('course_public.next_lesson')) ?></small>
                            <strong><?= e($next['title']) ?></strong>
                        </span>
                        <?= icon($nextIcon, 'course-player-step-icon') ?>
                    </a>
                <?php endif; ?>
            </div>
        </nav>
    </div>
</section>
