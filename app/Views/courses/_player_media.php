<?php

declare(strict_types=1);

/**
 * Shared lesson player shell.
 *
 * Renders the same custom controls for a YouTube lesson block, an uploaded
 * video block and the legacy single-video course stage. The actual engine is
 * chosen by kind: the official YouTube iframe bridge or a native <video>.
 *
 * @var array<string, mixed> $nv
 */

$nvKind     = (string) ($nv['kind'] ?? 'youtube');
$nvYoutube  = $nvKind === 'youtube';
$nvStart    = max(0, (int) ($nv['start'] ?? 0));
$nvMediaKey = (string) ($nv['media_key'] ?? '');
$nvTitle    = (string) ($nv['title'] ?? '');
$nvPoster   = (string) ($nv['poster'] ?? '');
$nvThumb    = (string) ($nv['thumb'] ?? '');
$nvThumbFallback = (string) ($nv['thumb_fallback'] ?? '');
$nvEnrolled = !empty($nv['enrolled']);
$nvPlay     = __('student.player.play');
?>
<div class="nv-player<?= $nvYoutube ? '' : ' is-file' ?>"
     <?= $nvYoutube ? 'data-nv-youtube' : 'data-nv-video-block' ?>
     <?= $nvYoutube ? 'data-primary-media' : '' ?>
     data-media-key="<?= e($nvMediaKey) ?>"
     data-start="<?= e((string) $nvStart) ?>"
     <?php if ($enrolled): ?>data-youtube-player<?php endif; ?>
     <?php if ($nvYoutube): ?>
     data-embed="<?= e((string) ($nv['embed'] ?? '')) ?>"
     <?php endif; ?>
     data-label-play="<?= e($nvPlay) ?>"
     data-label-pause="<?= e(__('student.player.pause')) ?>"
     data-label-mute="<?= e(__('student.player.mute')) ?>"
     data-label-unmute="<?= e(__('student.player.unmute')) ?>"
     data-label-fullscreen="<?= e(__('student.player.fullscreen')) ?>"
     data-label-exit-fullscreen="<?= e(__('student.player.exit_fullscreen')) ?>"
     data-label-loading="<?= e(__('student.player.video_loading')) ?>"
     data-label-error="<?= e(__('student.player.video_error')) ?>">
    <div class="nv-player-frame" data-nv-player-frame>
        <?php if ($nvYoutube): ?>
            <?php if ($nvThumb !== ''): ?>
                <img class="nv-player-thumb" src="<?= e($nvThumb) ?>" alt=""
                     data-nv-thumb-fallback="<?= e($nvThumbFallback) ?>"
                     decoding="async" referrerpolicy="no-referrer">
            <?php endif; ?>
            <iframe class="nv-player-iframe" data-nv-iframe hidden
                    title="<?= e($nvTitle) ?>"
                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                    referrerpolicy="strict-origin-when-cross-origin"
                    allowfullscreen></iframe>
            <?php if ($nvTitle !== ''): ?>
                <div class="nv-player-topbar" aria-hidden="true">
                    <span class="nv-player-topbar-title"><?= e($nvTitle) ?></span>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <video class="nv-player-video"
                   data-player-video
                   data-primary-media
                   data-media-key="<?= e($nvMediaKey) ?>"
                   data-start="<?= e((string) $nvStart) ?>"
                   playsinline
                   preload="metadata"
                   <?php if ($enrolled): ?>data-lesson-video<?php endif; ?>
                   <?php if ($nvPoster !== ''): ?>poster="<?= e($nvPoster) ?>"<?php endif; ?>>
                <source src="<?= e((string) ($nv['video_url'] ?? '')) ?>" type="<?= e((string) ($nv['mime'] ?? '')) ?>">
            </video>
        <?php endif; ?>
        <button type="button" class="nv-player-cover" data-nv-cover
                aria-label="<?= e($nvPlay) ?>">
            <span class="nv-player-cover-play"><?= icon('play') ?></span>
        </button>
        <div class="nv-player-loading" data-nv-loading hidden>
            <span class="nv-player-spinner" aria-hidden="true"></span>
            <span class="nv-player-loading-text"><?= e(__('student.player.video_loading')) ?></span>
        </div>
        <?php if ($nvYoutube): ?>
            <button type="button" class="nv-player-pause" data-nv-pause hidden
                    aria-label="<?= e($nvPlay) ?>">
                <span class="nv-player-pause-btn"><?= icon('play') ?></span>
            </button>
        <?php endif; ?>
        <div class="nv-player-ended" data-nv-ended hidden role="status">
            <span class="nv-player-ended-text"><?= e(__('student.player.ended')) ?></span>
            <button type="button" class="nv-player-replay" data-nv-replay>
                <?= icon('rotate', 'btn-icon') ?><?= e(__('student.player.play_again')) ?>
            </button>
        </div>
    </div>
    <div class="nv-player-controls" data-nv-controls>
        <button type="button" class="nv-player-btn" data-nv-toggle
                aria-label="<?= e($nvPlay) ?>">
            <span data-nv-toggle-icon><?= icon('play') ?></span>
        </button>
        <button type="button" class="nv-player-btn nv-player-skip" data-nv-skip="-10"
                aria-label="<?= e(__('student.player.skip_back')) ?>"
                title="<?= e(__('student.player.skip_back')) ?>">
            <?= icon('rotate', 'nv-skip-icon') ?><span class="nv-skip-num" dir="ltr">10</span>
        </button>
        <button type="button" class="nv-player-btn nv-player-skip is-forward" data-nv-skip="10"
                aria-label="<?= e(__('student.player.skip_forward')) ?>"
                title="<?= e(__('student.player.skip_forward')) ?>">
            <?= icon('rotate', 'nv-skip-icon') ?><span class="nv-skip-num" dir="ltr">10</span>
        </button>
        <div class="nv-player-seek" data-nv-seek role="slider" tabindex="0"
             aria-label="<?= e(__('student.player.video_progress')) ?>"
             aria-valuemin="0" aria-valuemax="0" aria-valuenow="0">
            <span class="nv-player-seek-fill" data-nv-fill></span>
        </div>
        <span class="nv-player-time" dir="ltr">
            <span data-nv-current>00:00</span>
            <span aria-hidden="true">/</span>
            <span data-nv-duration>00:00</span>
        </span>
        <button type="button" class="nv-player-btn" data-nv-mute
                aria-label="<?= e(__('student.player.mute')) ?>">
            <span data-nv-mute-icon><?= icon('volume') ?></span>
        </button>
        <input type="range" class="nv-player-volume" data-nv-volume
               min="0" max="100" step="1" value="100"
               aria-label="<?= e(__('student.player.volume')) ?>">
        <button type="button" class="nv-player-btn nv-player-rate" data-nv-rate
                aria-label="<?= e(__('student.player.playback_speed')) ?>"
                title="<?= e(__('student.player.playback_speed')) ?>">
            <span data-nv-rate-label dir="ltr">1×</span>
        </button>
        <button type="button" class="nv-player-btn" data-nv-fullscreen
                aria-label="<?= e(__('student.player.fullscreen')) ?>">
            <span data-nv-fullscreen-icon><?= icon('maximize') ?></span>
        </button>
    </div>
    <div class="nv-player-error" data-nv-error role="alert" hidden>
        <span><?= e(__('student.player.video_error')) ?></span>
        <button type="button" class="nv-player-retry" data-nv-retry>
            <?= icon('rotate', 'btn-icon') ?><?= e(__('student.player.retry')) ?>
        </button>
    </div>
</div>
