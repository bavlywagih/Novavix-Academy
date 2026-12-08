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
/** @var array<string, mixed> $student */

$prevIcon = is_rtl() ? 'chevron-right' : 'chevron-left';
$nextIcon = is_rtl() ? 'chevron-left' : 'chevron-right';
$courseUrl = url('courses/' . $course['slug']);
$hasFiles = $media['files'] !== [];
$hasInline = $media['embed_url'] !== null
    || $media['link_url'] !== null
    || $media['text'] !== ''
    || $media['invalid'];
$showStage = $hasInline || !$hasFiles;

$enrolled  = (bool) ($student['enrolled'] ?? false);
$completed = (bool) ($student['completed'] ?? false);
$progress  = is_array($student['progress'] ?? null) ? $student['progress'] : null;
$progressTotal = $progress !== null ? (int) $progress['total'] : 0;
$progressDone  = $progress !== null ? (int) $progress['completed'] : 0;
$progressPct   = $progress !== null ? (int) $progress['percent'] : 0;
$resumeFrom    = (int) ($student['position'] ?? 0);

$blocks    = is_array($lesson['blocks'] ?? null) ? $lesson['blocks'] : [];
$hasBlocks = $blocks !== [];
$firstMediaIndex = null;

$lessonImagePoster = '';

foreach ((array) ($media['files'] ?? []) as $posterFile) {
    if (is_array($posterFile)
        && (string) ($posterFile['kind'] ?? '') === 'image'
        && !empty($posterFile['thumb_url'])
    ) {
        $lessonImagePoster = (string) $posterFile['thumb_url'];
        break;
    }
}

$videoFallbackPoster = $lessonImagePoster !== ''
    ? $lessonImagePoster
    : asset('assets/img/video-poster.svg');

foreach ($blocks as $blockIndex => $block) {
    if (in_array((string) ($block['type'] ?? ''), ['youtube', 'video'], true)) {
        $firstMediaIndex = $blockIndex;
        break;
    }
}

$tracking = $enrolled
    ? [
        'complete_url' => url('student/lessons/' . (int) $lesson['id'] . '/complete'),
        'position_url' => url('student/lessons/' . (int) $lesson['id'] . '/position'),
        'csrf'         => csrf_token(),
    ]
    : null;
?>
<section class="section course-player"
         data-lesson-player
         data-enrolled="<?= $enrolled ? '1' : '0' ?>"
         data-completed="<?= $completed ? '1' : '0' ?>"
         data-position="<?= e((string) $resumeFrom) ?>"
         data-duration="<?= e((string) (int) ($lesson['duration_seconds'] ?? 0)) ?>"
         data-label-complete="<?= e(__('student.player.mark_complete')) ?>"
         data-label-completed="<?= e(__('student.player.completed')) ?>"
         data-label-undo-hint="<?= e(__('student.player.undo_hint')) ?>"
         data-toast-completed="<?= e(__('student.player.completed_toast')) ?>"
         data-toast-uncompleted="<?= e(__('student.player.uncompleted_toast')) ?>"
         <?php if ($tracking !== null): ?>
         data-complete-url="<?= e($tracking['complete_url']) ?>"
         data-position-url="<?= e($tracking['position_url']) ?>"
         data-csrf="<?= e($tracking['csrf']) ?>"
         data-csrf-field="<?= e((string) config('security.csrf_field', '_token')) ?>"
         <?php endif; ?>>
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
                <?php if ($course['is_free']): ?>
                    <span class="badge-nv ok"><?= e(__('course_public.free')) ?></span>
                <?php elseif (!$enrolled && !empty($lesson['is_free'])): ?>
                    <span class="badge-nv ok"><?= e(__('course_public.free_preview_badge')) ?></span>
                <?php else: ?>
                    <span class="badge-nv ok"><?= e(__('course_public.enrolled_badge')) ?></span>
                <?php endif; ?>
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

        <?php if ($enrolled && $progress !== null): ?>
            <div class="lesson-progress" data-lesson-progress>
                <div class="lesson-progress-head">
                    <span><?= e(__('student.player.course_progress')) ?></span>
                    <strong><span data-lesson-progress-percent><?= e((string) $progressPct) ?></span>%</strong>
                </div>
                <div class="student-progress lesson-progress-bar">
                    <span data-lesson-progress-fill style="width: <?= e((string) $progressPct) ?>%"></span>
                </div>
                <div class="lesson-progress-foot">
                    <small data-lesson-progress-count
                           data-label-template="<?= e(__('student.course.completed_of', ['completed' => ':completed', 'total' => ':total'])) ?>"
                           data-total="<?= e((string) $progressTotal) ?>">
                        <?= e(__('student.course.completed_of', ['completed' => $progressDone, 'total' => $progressTotal])) ?>
                    </small>
                    <a class="lesson-progress-link" href="<?= e((string) $student['dashboard_url']) ?>"><?= e(__('student.player.dashboard')) ?></a>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($hasBlocks): ?>
            <div class="lesson-blocks" data-lesson-blocks>
                <?php foreach ($blocks as $blockIndex => $block): ?>
                    <?php
                    $blockType  = (string) ($block['type'] ?? 'text');
                    $blockTitle = trim((string) ($block['title'] ?? ''));
                    $bodyAr     = (string) ($block['body_ar'] ?? '');
                    $bodyEn     = (string) ($block['body_en'] ?? '');
                    $body       = locale() === 'ar'
                        ? ($bodyAr !== '' ? $bodyAr : $bodyEn)
                        : ($bodyEn !== '' ? $bodyEn : $bodyAr);
                    $bodyDir    = (locale() === 'ar' && $bodyAr !== '') || ($bodyEn === '' && $bodyAr !== '')
                        ? 'rtl'
                        : 'ltr';
                    $blockImages = is_array($block['images'] ?? null) ? $block['images'] : [];
                    $blockFile   = is_array($block['file'] ?? null) ? $block['file'] : null;
                    $mediaStart  = $blockIndex === $firstMediaIndex ? $resumeFrom : 0;
                    ?>
                    <article class="lesson-block lesson-block-<?= e($blockType) ?>"
                             data-block-type="<?= e($blockType) ?>">
                        <?php if ($blockTitle !== ''): ?>
                            <h2 class="lesson-block-title"><?= e($blockTitle) ?></h2>
                        <?php endif; ?>

                        <?php if ($blockType === 'text' && $body !== ''): ?>
                            <div class="lesson-block-body" dir="<?= $bodyDir ?>"><?= $body ?></div>
                        <?php elseif ($blockType === 'youtube' && !empty($block['embed_url'])): ?>
                            <div class="nv-player"
                                 data-nv-youtube
                                 data-embed="<?= e((string) $block['embed_url']) ?>"
                                 data-start="<?= e((string) $mediaStart) ?>"
                                 data-label-play="<?= e(__('student.player.play')) ?>"
                                 data-label-pause="<?= e(__('student.player.pause')) ?>"
                                 data-label-mute="<?= e(__('student.player.mute')) ?>"
                                 data-label-unmute="<?= e(__('student.player.unmute')) ?>"
                                 data-label-fullscreen="<?= e(__('student.player.fullscreen')) ?>"
                                 data-label-exit-fullscreen="<?= e(__('student.player.exit_fullscreen')) ?>"
                                 data-label-loading="<?= e(__('student.player.video_loading')) ?>"
                                 data-label-error="<?= e(__('student.player.video_error')) ?>">
                                <div class="nv-player-frame" data-nv-player-frame>
                                    <button type="button" class="nv-player-cover" data-nv-cover
                                            aria-label="<?= e(__('student.player.play')) ?>">
                                        <span class="nv-player-cover-play"><?= icon('play') ?></span>
                                        <span class="nv-player-loading" data-nv-loading hidden>
                                            <span class="nv-player-spinner" aria-hidden="true"></span>
                                            <span class="nv-player-loading-text"><?= e(__('student.player.video_loading')) ?></span>
                                        </span>
                                    </button>
                                    <iframe class="nv-player-iframe" data-nv-iframe hidden
                                            title="<?= e($lesson['title']) ?>"
                                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                                            referrerpolicy="strict-origin-when-cross-origin"
                                            allowfullscreen></iframe>
                                </div>
                                <div class="nv-player-controls" data-nv-controls hidden>
                                    <button type="button" class="nv-player-btn" data-nv-toggle
                                            aria-label="<?= e(__('student.player.play')) ?>">
                                        <span data-nv-toggle-icon><?= icon('play') ?></span>
                                    </button>
                                    <div class="nv-player-seek" data-nv-seek role="slider" tabindex="0"
                                         aria-label="<?= e(__('student.player.video_progress')) ?>"
                                         aria-valuemin="0" aria-valuemax="0" aria-valuenow="0">
                                        <span class="nv-player-seek-fill" data-nv-fill></span>
                                    </div>
                                    <span class="nv-player-time" dir="ltr">
                                        <span data-nv-current>0:00</span>
                                        <span aria-hidden="true">/</span>
                                        <span data-nv-duration>0:00</span>
                                    </span>
                                    <button type="button" class="nv-player-btn" data-nv-mute
                                            aria-label="<?= e(__('student.player.mute')) ?>">
                                        <span data-nv-mute-icon><?= icon('volume') ?></span>
                                    </button>
                                    <input type="range" class="nv-player-volume" data-nv-volume
                                           min="0" max="100" step="1" value="100"
                                           aria-label="<?= e(__('student.player.volume')) ?>">
                                    <button type="button" class="nv-player-btn" data-nv-fullscreen
                                            aria-label="<?= e(__('student.player.fullscreen')) ?>">
                                        <span data-nv-fullscreen-icon><?= icon('maximize') ?></span>
                                    </button>
                                </div>
                                <p class="nv-player-error" data-nv-error role="alert" hidden>
                                    <?= e(__('student.player.video_error')) ?>
                                </p>
                            </div>
                        <?php elseif ($blockType === 'video' && $blockFile !== null && (string) ($blockFile['url'] ?? '') !== ''): ?>
                            <div class="lesson-block-video">
                                <video controls preload="metadata" playsinline
                                       poster="<?= e((string) (!empty($blockFile['thumb_url']) ? $blockFile['thumb_url'] : $videoFallbackPoster)) ?>"
                                       <?php if ($enrolled): ?>data-lesson-video data-start="<?= e((string) $mediaStart) ?>"<?php endif; ?>>
                                    <source src="<?= e((string) $blockFile['url']) ?>" type="<?= e((string) ($blockFile['mime'] ?? '')) ?>">
                                </video>
                            </div>
                        <?php elseif (($blockType === 'image' || $blockType === 'gallery') && $blockImages !== []): ?>
                            <div class="lesson-block-images<?= count($blockImages) > 1 ? ' is-gallery' : '' ?>">
                                <?php foreach ($blockImages as $image): ?>
                                    <figure class="lesson-image">
                                        <button type="button" class="lesson-image-open"
                                                data-lesson-image
                                                data-src="<?= e((string) $image['url']) ?>"
                                                data-caption="<?= e((string) ($image['caption'] ?? '')) ?>"
                                                aria-label="<?= e(__('student.player.open_image')) ?>">
                                            <img src="<?= e((string) $image['url']) ?>"
                                                 alt="<?= e((string) ($image['caption'] !== '' ? $image['caption'] : $image['name'])) ?>"
                                                 loading="lazy" decoding="async"
                                                 width="<?= e((string) (int) ($image['width'] ?? 0)) ?>"
                                                 height="<?= e((string) (int) ($image['height'] ?? 0)) ?>">
                                        </button>
                                        <?php if (trim((string) ($image['caption'] ?? '')) !== ''): ?>
                                            <figcaption><?= e((string) $image['caption']) ?></figcaption>
                                        <?php endif; ?>
                                    </figure>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php elseif ($showStage): ?>
        <div class="course-player-stage<?= $media['type'] === 'video' && $media['embed_url'] !== null ? ' is-video' : ($media['type'] === 'text' ? ' is-text' : '') ?>">
            <?php if ($media['type'] === 'video'): ?>
                <?php if ($media['embed_url'] !== null): ?>
                    <iframe src="<?= e($media['embed_url']) ?>"
                            title="<?= e($lesson['title']) ?>"
                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                            referrerpolicy="strict-origin-when-cross-origin"
                            allowfullscreen loading="lazy"
                            <?php if ($enrolled): ?>data-youtube-player<?php endif; ?>></iframe>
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
                <div class="course-player-text" data-lesson-text><?= nl2br(e($media['text'])) ?></div>
            <?php else: ?>
                <p class="course-player-empty"><?= e(__('course_public.no_content')) ?></p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (!$hasBlocks && $media['embed_url'] !== null): ?>
            <p class="course-player-notice"><?= e(__('course_public.video_notice')) ?></p>
        <?php endif; ?>

        <?php if ($enrolled): ?>
            <div class="lesson-actions" data-lesson-actions>
                <button type="button"
                        class="btn lesson-complete-btn<?= $completed ? ' is-completed' : '' ?>"
                        data-lesson-complete
                        aria-pressed="<?= $completed ? 'true' : 'false' ?>">
                    <?= icon('check', 'btn-icon') ?>
                    <span data-lesson-complete-label><?= e($completed ? __('student.player.completed') : __('student.player.mark_complete')) ?></span>
                </button>
                <span class="lesson-actions-hint" data-lesson-complete-hint<?= $completed ? '' : ' hidden' ?>>
                    <?= e(__('student.player.undo_hint')) ?>
                </span>
            </div>
            <p class="lesson-save-error" data-lesson-error role="alert" hidden><?= e(__('student.player.save_error')) ?></p>
            <p class="student-sr" aria-live="polite" data-lesson-announce></p>
        <?php elseif ($student['authenticated']): ?>
            <div class="lesson-callout" data-lesson-callout>
                <div class="lesson-callout-copy">
                    <strong><?= e(__('student.player.enroll_title')) ?></strong>
                    <p><?= e(__('student.player.enroll_lead')) ?></p>
                </div>
                <?php if ($course['is_free']): ?>
                    <form method="post" action="<?= e((string) $student['enroll_url']) ?>" class="lesson-callout-actions" data-enroll-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="slug" value="<?= e($course['slug']) ?>">
                        <button class="btn btn-nv" type="submit"><?= e(__('student.player.enroll_cta')) ?></button>
                    </form>
                <?php else: ?>
                    <div class="lesson-callout-actions">
                        <a class="btn btn-nv" href="<?= e((string) $course['checkout_url']) ?>"><?= e(__('course_public.buy_now')) ?></a>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="lesson-callout" data-lesson-callout>
                <div class="lesson-callout-copy">
                    <strong><?= e(__('student.player.guest_title')) ?></strong>
                    <p><?= e(__('student.player.guest_lead')) ?></p>
                </div>
                <div class="lesson-callout-actions">
                    <a class="btn btn-nv" href="<?= e((string) $student['login_url']) ?>"><?= e(__('student.player.sign_in')) ?></a>
                    <a class="btn btn-ghost" href="<?= e((string) $student['register_url']) ?>"><?= e(__('student.player.create_account')) ?></a>
                </div>
            </div>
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
                            <video controls preload="metadata" playsinline
                                   poster="<?= e((string) (!empty($file['thumb_url']) ? $file['thumb_url'] : $videoFallbackPoster)) ?>"
                                   <?php if ($enrolled): ?>data-lesson-video<?php endif; ?>>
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

    <?php if ($hasBlocks): ?>
    <dialog class="nv-lightbox" data-lesson-lightbox aria-label="<?= e(__('student.player.open_image')) ?>">
        <div class="nv-lightbox-bar">
            <span class="nv-lightbox-count" data-lightbox-count dir="ltr"></span>
            <button type="button" class="nv-lightbox-btn" data-lightbox-close
                    aria-label="<?= e(__('student.player.close')) ?>"><?= icon('x') ?></button>
        </div>
        <div class="nv-lightbox-stage">
            <button type="button" class="nv-lightbox-nav is-prev" data-lightbox-prev
                    aria-label="<?= e(__('student.player.gallery_previous')) ?>"><?= icon('chevron-left') ?></button>
            <figure class="nv-lightbox-figure">
                <img data-lightbox-img alt="">
                <figcaption data-lightbox-caption></figcaption>
            </figure>
            <button type="button" class="nv-lightbox-nav is-next" data-lightbox-next
                    aria-label="<?= e(__('student.player.gallery_next')) ?>"><?= icon('chevron-right') ?></button>
        </div>
    </dialog>
    <?php endif; ?>
</section>
