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
/** @var array<string, mixed> $curriculum */
/** @var bool $isBookmarked */

$prevIcon = 'chevron-right';
$nextIcon = 'chevron-left';
$courseUrl = url('courses/' . $course['slug']);
$curriculumTotal = (int) ($curriculum['total'] ?? 0);
$curriculumDone  = (int) ($curriculum['completed'] ?? 0);
$curriculumPct   = $curriculumTotal > 0
    ? (int) round(($curriculumDone / $curriculumTotal) * 100)
    : 0;
$nextUrl = $next !== null ? (string) $next['watch_url'] : '';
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
$resumeFrom    = (int) ($student['resume'] ?? $student['position'] ?? 0);
$resumeMediaKey = (string) ($student['media_key'] ?? '');
$watchNow      = (int) ($student['watch_percent'] ?? 0);
$autoCompleteAt = (int) ($student['auto_complete_at'] ?? 90);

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
         data-watch-percent="<?= (int) ($student['watch_percent'] ?? 0) ?>"
         data-auto-complete-at="<?= (int) ($student['auto_complete_at'] ?? 90) ?>"
         data-label-watch="<?= e(__('student.player.watch_percent_label', ['percent' => ':percent'])) ?>"
         data-toast-auto-completed="<?= e(__('student.player.auto_completed_toast')) ?>"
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
         <?php endif; ?>
         data-course-id="<?= (int) $course['id'] ?>"
         data-lesson-id="<?= (int) $lesson['id'] ?>"
         data-next-url="<?= e($nextUrl) ?>"
         data-label-auto-on="<?= e(__('student.player.auto_next_on')) ?>"
         data-label-auto-off="<?= e(__('student.player.auto_next_off')) ?>"
         data-label-next-in="<?= e(__('student.player.next_in', ['seconds' => ':seconds'])) ?>"
         data-label-no-next="<?= e(__('student.player.no_next')) ?>"
         data-label-rate-unsupported="<?= e(__('student.player.playback_rate_unsupported')) ?>"
         data-label-buffering="<?= e(__('student.player.buffering')) ?>"
         data-label-curriculum-open="<?= e(__('student.player.curriculum_open')) ?>"
         data-label-curriculum-close="<?= e(__('student.player.curriculum_close')) ?>">
    <div class="nv-container">
        <nav class="course-breadcrumb" aria-label="<?= e(__('course_public.eyebrow')) ?>">
            <a href="<?= e(url('courses')) ?>"><?= e(__('course_catalog.title')) ?></a>
            <span aria-hidden="true">/</span>
            <a href="<?= e($courseUrl) ?>"><?= e($course['title']) ?></a>
            <span aria-hidden="true">/</span>
            <span><?= e($lesson['title']) ?></span>
        </nav>

        <div class="player-mobile-bar">
            <button type="button"
                    class="player-tool-btn player-mobile-curriculum-toggle"
                    data-curriculum-toggle
                    aria-controls="player-curriculum"
                    aria-expanded="false"
                    aria-label="<?= e(__('student.player.curriculum_open')) ?>">
                <?= icon('list') ?>
                <span><?= e(__('student.player.curriculum')) ?></span>
            </button>
            <div class="player-mobile-current">
                <small><?= e(__('course_public.lesson_of', ['current' => $position, 'total' => $total])) ?></small>
                <strong><?= e($lesson['title']) ?></strong>
            </div>
        </div>

        <div class="player-layout" data-player-layout>
            <div class="player-curriculum-backdrop" data-curriculum-backdrop hidden></div>

            <aside class="player-curriculum"
                   id="player-curriculum"
                   data-player-curriculum
                   tabindex="-1"
                   aria-label="<?= e(__('student.player.curriculum_label')) ?>">
                <div class="player-curriculum-head">
                    <div class="player-curriculum-title">
                        <span class="eyebrow"><?= e(__('student.player.curriculum')) ?></span>
                        <strong><?= e($course['title']) ?></strong>
                    </div>
                    <button type="button"
                            class="player-icon-btn player-curriculum-close"
                            data-curriculum-close
                            aria-label="<?= e(__('student.player.curriculum_close')) ?>">
                        <?= icon('x') ?>
                    </button>
                </div>

                <?php if ($curriculumTotal > 0): ?>
                    <div class="player-curriculum-progress">
                        <div class="player-curriculum-progress-head">
                            <span><?= e(__('student.player.curriculum_progress', ['completed' => $curriculumDone, 'total' => $curriculumTotal])) ?></span>
                            <strong><?= e((string) $curriculumPct) ?>%</strong>
                        </div>
                        <div class="player-curriculum-progress-bar"
                             role="progressbar"
                             aria-valuemin="0"
                             aria-valuemax="100"
                             aria-valuenow="<?= e((string) $curriculumPct) ?>">
                            <span style="width: <?= e((string) $curriculumPct) ?>%"></span>
                        </div>
                    </div>
                <?php endif; ?>

                <nav class="player-curriculum-sections" aria-label="<?= e(__('student.player.course_lessons')) ?>">
                    <?php foreach ((array) $curriculum['sections'] as $section): ?>
                        <?php $sectionId = (int) $section['id']; ?>
                        <section class="player-curriculum-section" data-section-id="<?= $sectionId ?>">
                            <button type="button"
                                    class="player-curriculum-section-toggle"
                                    data-curriculum-section
                                    aria-expanded="true"
                                    aria-controls="player-curriculum-section-<?= $sectionId ?>">
                                <span>
                                    <strong><?= e($section['title']) ?></strong>
                                    <small><?= e(__('student.player.lessons_count', ['count' => (int) $section['lesson_count']])) ?></small>
                                </span>
                                <?= icon('chevron-down') ?>
                            </button>

                            <ul class="player-curriculum-list"
                                id="player-curriculum-section-<?= $sectionId ?>"
                                data-curriculum-list>
                                <?php foreach ((array) $section['lessons'] as $item): ?>
                                    <?php
                                    $isCurrent   = (bool) $item['current'];
                                    $isLocked    = (bool) $item['locked'];
                                    $isCompleted = (bool) $item['completed'];
                                    $watchPct    = max(0, min(100, (int) ($item['watch_percent'] ?? 0)));
                                    $stateLabel  = $isLocked
                                        ? __('student.player.locked_lesson')
                                        : ($isCurrent
                                            ? __('student.player.current_lesson')
                                            : ($isCompleted ? __('student.player.completed_lesson') : ''));
                                    ?>
                                    <li>
                                        <a class="player-curriculum-lesson<?= $isCurrent ? ' is-current' : '' ?><?= $isCompleted ? ' is-completed' : '' ?><?= $isLocked ? ' is-locked' : '' ?>"
                                           href="<?= e($item['url']) ?>"
                                           data-curriculum-lesson
                                           data-lesson-id="<?= (int) $item['id'] ?>"
                                           <?php if ($isCurrent): ?>aria-current="page"<?php endif; ?>>
                                            <span class="player-curriculum-state" aria-hidden="true">
                                                <?php if ($isLocked): ?>
                                                    <?= icon('lock') ?>
                                                <?php elseif ($isCompleted): ?>
                                                    <?= icon('check') ?>
                                                <?php elseif ($isCurrent): ?>
                                                    <?= icon('play') ?>
                                                <?php else: ?>
                                                    <span class="player-curriculum-number"><?= (int) $item['number'] ?></span>
                                                <?php endif; ?>
                                            </span>
                                            <span class="player-curriculum-copy">
                                                <strong><?= e($item['title']) ?></strong>
                                                <small>
                                                    <?= e($item['type_label']) ?>
                                                    <?php if ($item['duration_label'] !== ''): ?>
                                                        <span aria-hidden="true">·</span>
                                                        <?= e($item['duration_label']) ?>
                                                    <?php endif; ?>
                                                </small>
                                                <?php if (!$isLocked && !$isCompleted): ?>
                                                    <?php /* Measured watching, not the playhead: the server
                                                               banks only heartbeat deltas from nv_lesson_watch. */ ?>
                                                    <span class="player-curriculum-watch"
                                                          data-lesson-watch="<?= (int) $item['id'] ?>"
                                                          style="--watch: <?= $watchPct ?>%"
                                                          <?= $watchPct > 0 ? '' : 'hidden' ?>>
                                                        <span class="player-curriculum-watch-bar"
                                                              role="progressbar"
                                                              aria-valuemin="0"
                                                              aria-valuemax="100"
                                                              aria-valuenow="<?= $watchPct ?>"
                                                              aria-label="<?= e(__('student.player.watch_percent_label', ['percent' => $watchPct])) ?>"></span>
                                                        <span class="player-curriculum-watch-value"
                                                              dir="ltr"
                                                              aria-hidden="true"><?= $watchPct ?>%</span>
                                                    </span>
                                                <?php endif; ?>
                                            </span>
                                            <?php if ($stateLabel !== ''): ?>
                                                <span class="visually-hidden"><?= e($stateLabel) ?></span>
                                            <?php endif; ?>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </section>
                    <?php endforeach; ?>
                </nav>

                <a class="player-curriculum-back" href="<?= e($courseUrl) ?>">
                    <?= e(__('course_public.back_to_course')) ?>
                </a>
            </aside>

            <div class="player-main">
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

            <?php if ($enrolled): ?>
                <div class="course-player-actions">
                    <form class="lesson-bookmark-form"
                          method="post"
                          action="<?= e(url('student/workspace/bookmarks')) ?>"
                          data-bookmark-form>
                        <?= csrf_field() ?>
                        <input type="hidden" name="lesson_id" value="<?= (int) $lesson['id'] ?>">
                        <button type="submit"
                                class="btn-ghost lesson-bookmark-btn<?= $isBookmarked ? ' is-active' : '' ?>"
                                data-bookmark-button
                                data-label-add="<?= e(__('phase14.workspace.add_bookmark')) ?>"
                                data-label-remove="<?= e(__('phase14.workspace.remove_bookmark')) ?>"
                                aria-pressed="<?= $isBookmarked ? 'true' : 'false' ?>">
                            <?= icon('bookmark', 'btn-icon') ?>
                            <span data-bookmark-label><?= e($isBookmarked ? __('phase14.workspace.remove_bookmark') : __('phase14.workspace.add_bookmark')) ?></span>
                        </button>
                        <span class="visually-hidden" role="status" data-bookmark-status></span>
                    </form>
                </div>
            <?php endif; ?>

            <?php if ($lesson['description'] !== ''): ?>
                <p class="course-player-lead"><?= e($lesson['description']) ?></p>
            <?php endif; ?>
        </header>

        <div class="player-toolbar" data-player-toolbar>
            <div class="player-toolbar-group">
                <button type="button"
                        class="player-tool-btn player-toolbar-curriculum"
                        data-curriculum-toggle
                        aria-controls="player-curriculum"
                        aria-expanded="false"
                        aria-label="<?= e(__('student.player.curriculum_open')) ?>">
                    <?= icon('list') ?>
                    <span><?= e(__('student.player.curriculum')) ?></span>
                </button>
            </div>

            <div class="player-toolbar-group">
                <label class="player-tool-field">
                    <?= icon('gauge') ?>
                    <span class="visually-hidden"><?= e(__('student.player.playback_speed')) ?></span>
                    <select data-player-speed aria-label="<?= e(__('student.player.playback_speed')) ?>">
                        <option value="0.5">0.5×</option>
                        <option value="0.75">0.75×</option>
                        <option value="1">1×</option>
                        <option value="1.25">1.25×</option>
                        <option value="1.5">1.5×</option>
                        <option value="1.75">1.75×</option>
                        <option value="2">2×</option>
                    </select>
                </label>

                <label class="player-tool-check">
                    <input type="checkbox" data-player-auto-next>
                    <span><?= e(__('student.player.auto_next')) ?></span>
                </label>
            </div>

            <div class="player-toolbar-group player-toolbar-end">
                <button type="button"
                        class="player-tool-btn"
                        data-player-theater
                        data-label-on="<?= e(__('student.player.theater_on')) ?>"
                        data-label-off="<?= e(__('student.player.theater')) ?>"
                        aria-pressed="false"
                        aria-label="<?= e(__('student.player.theater')) ?>">
                    <?= icon('theater') ?>
                    <span class="player-tool-label"><?= e(__('student.player.theater')) ?></span>
                </button>
                <button type="button"
                        class="player-tool-btn"
                        data-player-focus
                        data-label-on="<?= e(__('student.player.focus_on')) ?>"
                        data-label-off="<?= e(__('student.player.focus')) ?>"
                        aria-pressed="false"
                        aria-label="<?= e(__('student.player.focus')) ?>">
                    <?= icon('focus') ?>
                    <span class="player-tool-label"><?= e(__('student.player.focus')) ?></span>
                </button>
                <button type="button"
                        class="player-tool-btn"
                        data-player-shortcuts
                        aria-haspopup="dialog"
                        aria-label="<?= e(__('student.player.shortcuts')) ?>">
                    <?= icon('keyboard') ?>
                    <span class="player-tool-label"><?= e(__('student.player.shortcuts')) ?></span>
                </button>
            </div>
        </div>

        <p class="player-media-loading" data-media-loading hidden aria-live="polite">
            <?= e(__('student.player.buffering')) ?>
        </p>

        <div class="player-media-status" data-media-status hidden role="alert">
            <span data-media-status-text><?= e(__('student.player.video_error')) ?></span>
            <button type="button" class="btn-ghost player-retry-btn" data-media-retry>
                <?= icon('rotate', 'btn-icon') ?><?= e(__('student.player.retry')) ?>
            </button>
        </div>

        <?php if ($enrolled && $progress !== null): ?>
            <div class="lesson-progress" data-lesson-progress>
                <div class="lesson-progress-head">
                    <span><?= e(__('student.player.course_progress')) ?></span>
                    <strong><span data-lesson-progress-percent><?= e((string) $progressPct) ?></span>%</strong>
                </div>
                <div class="student-progress lesson-progress-bar">
                    <span data-lesson-progress-fill style="width: <?= e((string) $progressPct) ?>%"></span>
                </div>

                <?php /* Per-lesson watching is separate from course progress: a
                       lesson can be 40% watched while the course bar stays put. */ ?>
                <p class="lesson-watch"
                   data-lesson-watch-current
                   data-label-template="<?= e(__('student.player.watch_percent_label', ['percent' => ':percent'])) ?>"
                   <?= $watchNow > 0 ? '' : 'hidden' ?>>
                    <span class="lesson-watch-bar" aria-hidden="true" style="--watch: <?= $watchNow ?>%"></span>
                    <span data-lesson-watch-text><?= e(__('student.player.watch_percent_label', ['percent' => $watchNow])) ?></span>
                    <?php if ($autoCompleteAt > 0 && !$completed): ?>
                        <small data-lesson-watch-rule>
                            <?= e(__('student.player.auto_complete_rule', ['percent' => $autoCompleteAt])) ?>
                        </small>
                    <?php endif; ?>
                </p>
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
                    $body       = (string) ($block['body'] ?? $block['body_ar'] ?? '');
                    $bodyDir    = 'rtl';
                    $blockImages = is_array($block['images'] ?? null) ? $block['images'] : [];
                    $blockFile   = is_array($block['file'] ?? null) ? $block['file'] : null;
                    $blockKey    = 'block-' . ((int) ($block['id'] ?? 0) > 0
                        ? (int) $block['id']
                        : $blockIndex);
                    // The saved second belongs to one block: rows written before
                    // the key existed still resume in the first media block.
                    $mediaStart  = ($resumeMediaKey !== ''
                        ? $blockKey === $resumeMediaKey
                        : $blockIndex === $firstMediaIndex) ? $resumeFrom : 0;
                    ?>
                    <article class="lesson-block lesson-block-<?= e($blockType) ?>"
                             data-block-type="<?= e($blockType) ?>">
                        <?php if ($blockTitle !== ''): ?>
                            <h2 class="lesson-block-title"><?= e($blockTitle) ?></h2>
                        <?php endif; ?>

                        <?php if ($blockType === 'text' && $body !== ''): ?>
                            <div class="lesson-block-body" dir="<?= $bodyDir ?>"><?= $body ?></div>
                        <?php elseif ($blockType === 'youtube' && !empty($block['embed_url'])): ?>
                            <?php
                            $nv = [
                                'kind'      => 'youtube',
                                'title'     => (string) $lesson['title'],
                                'start'     => $mediaStart,
                                'media_key' => $blockKey,
                                'embed'     => (string) $block['embed_url'],
                                'thumb'     => \App\Services\YouTube::thumbnailUrlForId(
                                    (string) ($block['youtube_id'] ?? '')
                                ) ?? '',
                                'thumb_fallback' => \App\Services\YouTube::thumbnailUrlForId(
                                    (string) ($block['youtube_id'] ?? ''),
                                    'hqdefault'
                                ) ?? '',
                            ];
                            include __DIR__ . '/_player_media.php';
                            ?>
                        <?php elseif ($blockType === 'meeting' && !empty($block['meeting_url'])): ?>
                            <?php
                            $meetingProvider = (string) ($block['meeting_provider'] ?? '');
                            $meetingLabel = $meetingProvider === 'zoom'
                                ? __('student.player.meeting_zoom')
                                : __('student.player.meeting_meet');
                            ?>
                            <div class="lesson-meeting" data-meeting-provider="<?= e($meetingProvider) ?>">
                                <div class="lesson-meeting-info">
                                    <span class="lesson-meeting-badge"><?= e($meetingLabel) ?></span>
                                    <p class="lesson-meeting-hint"><?= e(__('student.player.meeting_hint')) ?></p>
                                </div>
                                <a class="btn btn-nv lesson-meeting-join"
                                   href="<?= e((string) $block['meeting_url']) ?>"
                                   target="_blank" rel="noopener noreferrer">
                                    <?= icon('users', 'btn-icon') ?><?= e(__('student.player.meeting_join')) ?>
                                </a>
                            </div>
                        <?php elseif ($blockType === 'video' && $blockFile !== null && (string) ($blockFile['url'] ?? '') !== ''): ?>
                            <?php
                            $nv = [
                                'kind'      => 'video',
                                'title'     => (string) $lesson['title'],
                                'start'     => $mediaStart,
                                'media_key' => $blockKey,
                                'video_url' => (string) $blockFile['url'],
                                'mime'      => (string) ($blockFile['mime'] ?? ''),
                                'poster'    => (string) (!empty($blockFile['thumb_url'])
                                    ? $blockFile['thumb_url']
                                    : $videoFallbackPoster),
                                'enrolled'  => $enrolled,
                            ];
                            include __DIR__ . '/_player_media.php';
                            ?>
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
        <div class="course-player-stage<?= $media['type'] === 'video' && $media['embed_url'] !== null ? ' is-video is-custom-player' : ($media['type'] === 'text' ? ' is-text' : '') ?>">
            <?php if ($media['type'] === 'video'): ?>
                <?php if ($media['embed_url'] !== null): ?>
                    <?php
                    $legacyKey = 'lesson-' . (int) $lesson['id'];
                    $legacyId = preg_match(
                        '#/embed/([A-Za-z0-9_-]{11})#',
                        (string) $media['embed_url'],
                        $legacyMatch
                    ) === 1 ? $legacyMatch[1] : '';
                    $nv = [
                        'kind'      => 'youtube',
                        'title'     => (string) $lesson['title'],
                        'start'     => ($resumeMediaKey === '' || $resumeMediaKey === $legacyKey)
                            ? $resumeFrom
                            : 0,
                        'media_key' => $legacyKey,
                        'embed'     => (string) $media['embed_url'],
                        'thumb'     => \App\Services\YouTube::thumbnailUrlForId($legacyId) ?? '',
                        'thumb_fallback' => \App\Services\YouTube::thumbnailUrlForId($legacyId, 'hqdefault') ?? '',
                    ];
                    include __DIR__ . '/_player_media.php';
                    ?>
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

        <div class="player-end" data-player-end hidden role="status" aria-live="polite">
            <div class="player-end-copy">
                <strong><?= e(__('student.player.end_title')) ?></strong>
                <p data-end-lead><?= e($nextUrl === '' ? __('student.player.no_next') : __('student.player.end_lead')) ?></p>
            </div>
            <div class="player-end-actions">
                <a class="btn btn-nv"
                   href="<?= e($nextUrl) ?>"
                   data-end-next
                   <?= $nextUrl === '' ? 'hidden' : '' ?>>
                    <?= icon('skip-forward', 'btn-icon') ?><?= e(__('student.player.next_now')) ?>
                </a>
                <button type="button"
                        class="btn-ghost"
                        data-end-cancel
                        <?= $nextUrl === '' ? 'hidden' : '' ?>>
                    <?= e(__('student.player.cancel_auto_next')) ?>
                </button>
            </div>
        </div>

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

        <?php
        $assignmentItems = is_array($courseAssignments['items'] ?? null) ? $courseAssignments['items'] : [];
        $assignmentIncomplete = (int) ($courseAssignments['incomplete_count'] ?? 0);
        $assignmentTotal = (int) ($courseAssignments['total_count'] ?? count($assignmentItems));
        $assignmentEnrolled = $enrolled && (bool) ($courseAssignments['enrolled'] ?? false);
        $manageUrl = (string) ($assignmentsManageUrl ?? '');
        $currentLessonId = (int) ($lesson['id'] ?? 0);
        $fmtDue = static function ($value): string {
            if ($value === null || $value === '') {
                return '';
            }
            $time = strtotime((string) $value);
            return $time === false ? '' : date('d/m/Y H:i', $time);
        };
        ?>
        <section class="course-assignments-block" id="course-assignments" aria-labelledby="course-assignments-title">
            <div class="course-assignments-head">
                <div>
                    <h2 id="course-assignments-title"><?= e(__('student.player.assignments_title')) ?></h2>
                    <p class="course-assignments-lead"><?= e(__('student.player.assignments_lead')) ?></p>
                </div>
                <div class="course-assignments-head-side">
                    <?php if ($assignmentEnrolled && $assignmentTotal > 0): ?>
                        <span class="assign-pill<?= $assignmentIncomplete > 0 ? ' is-warn' : ' is-ok' ?>">
                            <?php if ($assignmentIncomplete > 0): ?>
                                <?= e(__('student.player.assignments_incomplete', ['count' => $assignmentIncomplete])) ?>
                            <?php else: ?>
                                <?= e(__('student.player.assignments_all_done')) ?>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($manageUrl !== ''): ?>
                        <a class="btn btn-ghost btn-sm" href="<?= e($manageUrl) ?>">
                            <?= icon('list', 'btn-icon') ?><?= e(__('student.player.assignments_manage')) ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($assignmentEnrolled): ?>
                <?php if ($assignmentItems === []): ?>
                    <p class="course-assignments-empty"><?= e(__('student.player.assignments_empty')) ?></p>
                <?php else: ?>
                    <ul class="course-assignments-list" data-course-assignments>
                        <?php foreach ($assignmentItems as $item): ?>
                            <?php
                            $itemId = (int) ($item['id'] ?? 0);
                            $status = (string) ($item['workflow_status'] ?? 'not_started');
                            if (!in_array($status, ['not_started', 'in_progress', 'submitted', 'late', 'under_review', 'reviewed', 'resubmission_requested'], true)) {
                                $status = 'submitted';
                            }
                            $linked = $currentLessonId > 0 && (int) ($item['lesson_id'] ?? 0) === $currentLessonId;
                            $dueText = $fmtDue($item['due_at'] ?? null);
                            $best = $item['best_score'] ?? null;
                            $maxScore = (float) ($item['max_score'] ?? 0);
                            $bestText = $best === null
                                ? ''
                                : rtrim(rtrim(number_format((float) $best, 2, '.', ''), '0'), '.');
                            $maxText = rtrim(rtrim(number_format($maxScore, 2, '.', ''), '0'), '.');
                            $itemUrl = url('student/assignments') . '#assignment-' . $itemId;
                            $canSubmit = (bool) ($item['can_submit'] ?? false);
                            ?>
                            <li class="course-assignment-card<?= $linked ? ' is-linked' : '' ?>"
                                data-assignment-id="<?= $itemId ?>"
                                data-workflow="<?= e($status) ?>">
                                <div class="course-assignment-main">
                                    <div class="course-assignment-title-row">
                                        <strong><?= e((string) ($item['title_ar'] ?? '')) ?></strong>
                                        <span class="assign-badge" data-workflow-badge><?= e(__('student.assignments.workflow.' . $status)) ?></span>
                                        <?php if ($linked): ?>
                                            <span class="assign-pill is-linked"><?= e(__('student.player.assignments_linked')) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <dl class="course-assignment-meta">
                                        <div>
                                            <dt><?= e(__('student.player.assignments_due')) ?></dt>
                                            <dd dir="ltr"><?= e($dueText !== '' ? $dueText : __('student.player.assignments_no_due')) ?></dd>
                                        </div>
                                        <div>
                                            <dt><?= e(__('student.player.assignments_grade')) ?></dt>
                                            <dd>
                                                <?php if ($bestText !== ''): ?>
                                                    <span class="student-assignment-grade-value"><?= e($bestText . ' / ' . $maxText) ?></span>
                                                <?php else: ?>
                                                    <?= e(__('student.player.assignments_not_graded')) ?>
                                                <?php endif; ?>
                                            </dd>
                                        </div>
                                        <?php if (!empty($item['description_ar'])): ?>
                                            <div class="course-assignment-desc">
                                                <dt><?= e(__('student.assignments.description')) ?></dt>
                                                <dd><?= e((string) $item['description_ar']) ?></dd>
                                            </div>
                                        <?php endif; ?>
                                    </dl>
                                </div>
                                <div class="course-assignment-action">
                                    <a class="btn <?= $canSubmit ? 'btn-nv' : 'btn-ghost' ?> btn-sm" href="<?= e($itemUrl) ?>">
                                        <?= e($canSubmit ? __('student.player.assignments_submit') : __('student.player.assignments_open')) ?>
                                    </a>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php else: ?>
                <div class="course-assignments-cta">
                    <?php if ($student['authenticated']): ?>
                        <p><?= e(__('student.player.assignments_enroll_lead')) ?></p>
                        <?php if ($course['is_free']): ?>
                            <form method="post" action="<?= e((string) $student['enroll_url']) ?>" data-enroll-form>
                                <?= csrf_field() ?>
                                <input type="hidden" name="slug" value="<?= e($course['slug']) ?>">
                                <button class="btn btn-nv btn-sm" type="submit"><?= e(__('student.player.enroll_cta')) ?></button>
                            </form>
                        <?php else: ?>
                            <a class="btn btn-nv btn-sm" href="<?= e((string) $course['checkout_url']) ?>"><?= e(__('course_public.buy_now')) ?></a>
                        <?php endif; ?>
                    <?php else: ?>
                        <p><?= e(__('student.player.assignments_guest_lead')) ?></p>
                        <a class="btn btn-nv btn-sm" href="<?= e((string) $student['login_url']) ?>"><?= e(__('student.player.sign_in')) ?></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>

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
                                   <?php if ($enrolled): ?>data-lesson-video<?php endif; ?>
                                   data-player-video
                                   data-media-key="file-<?= (int) ($file['id'] ?? 0) ?>">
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
        </div>
    </div>

    <dialog class="player-shortcuts" data-player-shortcuts aria-labelledby="player-shortcuts-title">
        <div class="player-shortcuts-head">
            <h2 id="player-shortcuts-title"><?= e(__('student.player.shortcuts_title')) ?></h2>
            <button type="button" class="player-icon-btn" data-shortcuts-close
                    aria-label="<?= e(__('student.player.close')) ?>"><?= icon('x') ?></button>
        </div>
        <dl class="player-shortcuts-list">
            <div><dt><kbd>Space</kbd> / <kbd>K</kbd></dt><dd><?= e(__('student.player.shortcut_play')) ?></dd></div>
            <div><dt><kbd>←</kbd> / <kbd>→</kbd></dt><dd><?= e(__('student.player.shortcut_seek')) ?></dd></div>
            <div><dt><kbd>Shift</kbd> + <kbd>←</kbd> / <kbd>→</kbd></dt><dd><?= e(__('student.player.shortcut_seek_long')) ?></dd></div>
            <div><dt><kbd>↑</kbd> / <kbd>↓</kbd></dt><dd><?= e(__('student.player.shortcut_volume')) ?></dd></div>
            <div><dt><kbd>M</kbd></dt><dd><?= e(__('student.player.shortcut_mute')) ?></dd></div>
            <div><dt><kbd>F</kbd></dt><dd><?= e(__('student.player.shortcut_fullscreen')) ?></dd></div>
            <div><dt><kbd>T</kbd></dt><dd><?= e(__('student.player.shortcut_theater')) ?></dd></div>
            <div><dt><kbd>Shift</kbd> + <kbd>F</kbd></dt><dd><?= e(__('student.player.shortcut_focus')) ?></dd></div>
            <div><dt><kbd>0</kbd> / <kbd>9</kbd></dt><dd><?= e(__('student.player.shortcut_start')) ?> / <?= e(__('student.player.shortcut_ninety')) ?></dd></div>
            <div><dt><kbd>Esc</kbd></dt><dd><?= e(__('student.player.shortcut_escape')) ?></dd></div>
        </dl>
    </dialog>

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
