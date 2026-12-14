<?php

declare(strict_types=1);

/** @var array<string, mixed> $course */
/** @var array<int, array<string, mixed>> $sections */
/** @var bool $canManage */
/** @var bool $blocksSupported */

$courseId = (int) ($course['id'] ?? 0);
$writeBase = url('admin/courses/' . $courseId);
$courseTitle = (string) ($course['title_ar'] ?? '');
$lessonCount = 0;
$blockCount = 0;

foreach ($sections as $sectionRow) {
    foreach ((array) ($sectionRow['lessons'] ?? []) as $lessonRow) {
        $lessonCount++;
        $blockCount += count((array) ($lessonRow['blocks'] ?? []));
    }
}

$labels = [
    'error' => __('admin.course_content.errors.server'),
    'selectLesson' => __('admin.course_content.empty_lead'),
    'noSections' => __('admin.course_content.no_sections'),
    'noLessons' => __('admin.course_content.no_lessons'),
    'addSection' => __('admin.course_content.add_section'),
    'addLesson' => __('admin.course_content.add_lesson'),
    'editSection' => __('admin.course_content.section.edit'),
    'createSection' => __('admin.course_content.section.create'),
    'editLesson' => __('admin.course_content.lesson.edit'),
    'createLesson' => __('admin.course_content.lesson.create'),
    'free' => __('admin.course_content.lesson.free'),
    'paid' => __('admin.course_content.lesson.paid'),
    'hidden' => __('admin.course_content.lesson.hidden'),
    'files' => __('admin.course_content.lesson.files'),
    'fileCount' => __('admin.course_content.files.count'),
    'up' => __('admin.course_content.actions.up'),
    'down' => __('admin.course_content.actions.down'),
    'edit' => __('admin.course_content.actions.edit'),
    'delete' => __('admin.course_content.actions.delete'),
    'saved' => __('admin.course_content.actions.saved'),
    'noChange' => __('admin.course_content.actions.no_change'),
    'fileUploaded' => __('admin.course_content.actions.uploaded'),
    'deleted' => __('admin.course_content.actions.deleted'),
    'confirmSection' => __('admin.course_content.section.delete_confirm'),
    'confirmLesson' => __('admin.course_content.lesson.delete_confirm'),
    'confirmFile' => __('admin.course_content.files.delete_confirm'),
    'confirmBlock' => __('admin.course_content.blocks.delete_confirm'),
    'confirmDiscard' => __('admin.course_content.blocks.unsaved_confirm'),
    'uploading' => __('admin.course_content.files.uploading'),
    'upload' => __('admin.course_content.files.upload'),
    'emptyFiles' => __('admin.course_content.files.empty'),
    'image' => __('admin.course_content.files.image'),
    'video' => __('admin.course_content.files.video'),
    'ready' => __('admin.course_content.files.ready'),
    'failed' => __('admin.course_content.files.failed'),
    'close' => __('admin.course_content.files.close'),
    'chooseFiles' => __('admin.course_content.files.choose'),
    'autoUploadHint' => __('admin.course_content.files.auto_upload'),
    'queued' => __('admin.course_content.files.queued'),
    'processing' => __('admin.course_content.files.processing'),
    'checking' => __('admin.course_content.files.checking'),
    'uploadFailed' => __('admin.course_content.files.upload_failed'),
    'retry' => __('admin.course_content.files.retry'),
    'dismiss' => __('admin.course_content.files.dismiss'),
    'activeUploads' => __('admin.course_content.files.active'),
    'failedUploads' => __('admin.course_content.files.failed_count'),
    'uploadedFiles' => __('admin.course_content.files.uploaded'),
    'libraryOpen' => __('admin.media_library.open'),
    'libraryTitle' => __('admin.media_library.title'),
    'libraryLead' => __('admin.media_library.lead'),
    'libraryUpload' => __('admin.media_library.upload'),
    'libraryUploadHint' => __('admin.media_library.upload_hint'),
    'libraryEmpty' => __('admin.media_library.empty'),
    'libraryAttach' => __('admin.media_library.attach'),
    'libraryAttached' => __('admin.media_library.attached'),
    'libraryDeleteConfirm' => __('admin.media_library.delete_confirm'),
    'libraryUnavailable' => __('admin.media_library.unavailable'),
    'libraryLoading' => __('admin.media_library.loading'),
    'libraryClose' => __('admin.media_library.close'),
    'blocksTitle' => __('admin.course_content.blocks.title'),
    'blocksLead' => __('admin.course_content.blocks.lead'),
    'blocksEmpty' => __('admin.course_content.blocks.empty'),
    'blockAdd' => __('admin.course_content.blocks.add'),
    'blockCreate' => __('admin.course_content.blocks.create'),
    'blockEdit' => __('admin.course_content.blocks.edit'),
    'blockSave' => __('admin.course_content.blocks.save'),
    'blockType' => __('admin.course_content.blocks.type'),
    'typeText' => __('admin.course_content.blocks.type_text'),
    'typeYoutube' => __('admin.course_content.blocks.type_youtube'),
    'typeVideo' => __('admin.course_content.blocks.type_video'),
    'typeImage' => __('admin.course_content.blocks.type_image'),
    'typeGallery' => __('admin.course_content.blocks.type_gallery'),
    'typeMeeting' => __('admin.course_content.blocks.type_meeting'),
    'badgeText' => __('admin.course_content.blocks.text'),
    'badgeYoutube' => __('admin.course_content.blocks.youtube'),
    'badgeVideo' => __('admin.course_content.blocks.video'),
    'badgeImage' => __('admin.course_content.blocks.image'),
    'badgeGallery' => __('admin.course_content.blocks.gallery'),
    'badgeMeeting' => __('admin.course_content.blocks.meeting'),
    'meetingProvider' => __('admin.course_content.blocks.meeting_provider'),
    'meetingChoose' => __('admin.course_content.blocks.meeting_choose'),
    'meetingUrl' => __('admin.course_content.blocks.meeting_url'),
    'meetingUrlZoom' => __('admin.course_content.blocks.meeting_url_zoom'),
    'meetingUrlMeet' => __('admin.course_content.blocks.meeting_url_meet'),
    'meetingHint' => __('admin.course_content.blocks.meeting_hint'),
    'blockHidden' => __('admin.course_content.blocks.hidden'),
    'blockSaved' => __('admin.course_content.blocks.saved'),
    'titleAr' => __('admin.course_content.blocks.title_ar'),
    'bodyAr' => __('admin.course_content.blocks.body_ar'),
    'youtubeUrl' => __('admin.course_content.blocks.youtube_url'),
    'youtubeHint' => __('admin.course_content.blocks.youtube_hint'),
    'chooseVideo' => __('admin.course_content.blocks.choose_video'),
    'chooseImages' => __('admin.course_content.blocks.choose_images'),
    'noFiles' => __('admin.course_content.blocks.no_files'),
    'captionAr' => __('admin.course_content.blocks.caption_ar'),
    'visible' => __('admin.course_content.blocks.visible'),
    'imageHelp' => __('admin.course_content.blocks.image_help'),
    'insertImage' => __('admin.course_content.blocks.insert_image'),
    'blocksUnavailable' => __('admin.course_content.blocks.unavailable'),
    'blockUploadVideo' => __('admin.course_content.blocks.upload_video'),
    'blockUploadImages' => __('admin.course_content.blocks.upload_images'),
    'blockInlineUploading' => __('admin.course_content.blocks.inline_uploading'),
    'blockInlineReady' => __('admin.course_content.blocks.inline_ready'),
    'blockInlineFailed' => __('admin.course_content.blocks.inline_failed'),
    'lessonSave' => __('admin.course_content.lesson.save'),
    'lessonSaving' => __('admin.course_content.lesson.saving'),
    'lessonSaved' => __('admin.course_content.lesson.saved'),
    'lessonDirty' => __('admin.course_content.lesson.dirty'),
    'lessonMeta' => __('admin.course_content.lesson.meta'),
    'statusDraft' => __('admin.courses.status.draft'),
    'statusPublished' => __('admin.courses.status.published'),
    'statusArchived' => __('admin.courses.status.archived'),
    'sectionsCount' => __('admin.course_content.stats.sections'),
    'lessonsCount' => __('admin.course_content.stats.lessons'),
    'blocksCount' => __('admin.course_content.stats.blocks'),
    'updated' => __('admin.course_content.stats.updated'),
    'lessonTitleAr' => __('admin.course_content.lesson.title_ar'),
    'lessonDescAr' => __('admin.course_content.lesson.description_ar'),
    'duration' => __('admin.course_content.lesson.duration'),
    'isFree' => __('admin.course_content.lesson.is_free'),
    'isVisible' => __('admin.course_content.lesson.is_visible'),
];
?>
<section class="account-page admin-courses-page admin-content-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'courses';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head builder-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.course_content.title')) ?></span>
                <h1 class="section-title"><?= e($courseTitle) ?></h1>
                <p class="section-lead"><?= e(__('admin.course_content.lead')) ?></p>
                <div class="builder-stats">
                    <span class="badge-nv <?= (string) ($course['status'] ?? '') === 'published' ? 'ok' : 'warn' ?>"
                          data-course-status><?= e(__('admin.courses.status.' . (string) ($course['status'] ?? 'draft'))) ?></span>
                    <span><strong data-stat-sections><?= count($sections) ?></strong> <?= e(__('admin.course_content.stats.sections')) ?></span>
                    <span><strong data-stat-lessons><?= $lessonCount ?></strong> <?= e(__('admin.course_content.stats.lessons')) ?></span>
                    <span><strong data-stat-blocks><?= $blockCount ?></strong> <?= e(__('admin.course_content.stats.blocks')) ?></span>
                    <?php if (!empty($course['updated_at'])): ?>
                        <?php $updatedTs = strtotime((string) $course['updated_at']); ?>
                        <span><?= e(__('admin.course_content.stats.updated')) ?>
                            <time datetime="<?= e((string) $course['updated_at']) ?>" dir="ltr"><?= e($updatedTs !== false ? date('d/m/Y H:i', $updatedTs) : (string) $course['updated_at']) ?></time>
                        </span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url('admin/courses/' . $courseId . '/students')) ?>">
                    <?= e(__('course_students.title')) ?>
                </a>
                <a class="btn btn-ghost" href="<?= e(url('admin/courses')) ?>">
                    <?= e(__('admin.course_content.back')) ?>
                </a>
                <?php if ((string) ($course['status'] ?? '') === 'published'): ?>
                    <a class="btn btn-ghost" target="_blank" rel="noopener"
                       href="<?= e(url('courses/' . (string) ($course['slug'] ?? ''))) ?>">
                        <?= e(__('admin.courses.actions.preview')) ?>
                    </a>
                <?php endif; ?>
            </div>
        </header>

        <div class="admin-course-content builder"
             id="admin-course-content"
             data-course-id="<?= $courseId ?>"
             data-data-url="<?= e(url('admin/courses/' . $courseId . '/content/data')) ?>"
             data-write-base="<?= e($writeBase) ?>"
             data-csrf="<?= e(csrf_token()) ?>"
             data-can-manage="<?= $canManage ? '1' : '0' ?>"
             data-blocks-supported="<?= $blocksSupported ? '1' : '0' ?>"
             data-library-url="<?= e(url('admin/media-library/data')) ?>"
             data-library-upload-url="<?= e(url('admin/media-library')) ?>"
             data-labels="<?= e((string) json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">

            <div class="alert-nv admin-courses-flash" id="admin-course-content-flash" role="status" hidden></div>

            <div class="admin-state admin-state-error" id="admin-content-error" role="alert" hidden>
                <div>
                    <strong><?= e(__('admin.courses.error_title')) ?></strong>
                    <p id="admin-content-error-message"><?= e(__('admin.courses.error_lead')) ?></p>
                </div>
                <button class="btn btn-ghost" type="button" id="admin-content-retry">
                    <?= e(__('admin.courses.retry')) ?>
                </button>
            </div>

            <div class="admin-loading builder-loading" id="admin-content-loading" hidden>
                <span class="admin-spinner" aria-hidden="true"></span>
                <span><?= e(__('admin.courses.loading')) ?></span>
            </div>

            <div class="builder-grid">
                <aside class="builder-sidebar" aria-label="<?= e(__('admin.course_content.sections')) ?>">
                    <div class="builder-sidebar-head">
                        <strong><?= e(__('admin.course_content.sections')) ?></strong>
                        <?php if ($canManage): ?>
                            <button class="btn btn-nv btn-sm" type="button" data-action="add-section">
                                <?= icon('layers', 'btn-icon') ?><?= e(__('admin.course_content.add_section')) ?>
                            </button>
                        <?php endif; ?>
                    </div>
                    <div class="builder-section-list" id="admin-content-sections"></div>
                    <p class="builder-sidebar-empty" id="admin-content-empty" hidden>
                        <?= e(__('admin.course_content.no_sections')) ?>
                    </p>
                </aside>

                <section class="builder-main" aria-live="polite">
                    <div class="builder-placeholder" id="builder-placeholder">
                        <?= icon('layers', 'admin-state-icon') ?>
                        <strong><?= e(__('admin.course_content.blocks.title')) ?></strong>
                        <p><?= e(__('admin.course_content.empty_lead')) ?></p>
                    </div>

                    <div class="builder-lesson" id="builder-lesson" hidden>
                        <header class="builder-lesson-head">
                            <div>
                                <span class="eyebrow" data-lesson-section></span>
                                <h2 class="builder-lesson-title" data-lesson-title></h2>
                                <div class="builder-lesson-badges">
                                    <span class="badge-nv" data-lesson-free></span>
                                    <span class="badge-nv warn" data-lesson-hidden hidden><?= e(__('admin.course_content.lesson.hidden')) ?></span>
                                    <span class="badge-nv" data-lesson-blocks-count></span>
                                </div>
                            </div>
                            <?php if ($canManage): ?>
                                <div class="account-actions">
                                    <?php /* Legacy lesson-files entry: kept only as an internal
                                             regression hook; uploads now happen inside blocks. */ ?>
                                    <button class="btn btn-ghost" type="button" data-action="lesson-files" hidden>
                                        <?= e(__('admin.course_content.lesson.files')) ?>
                                    </button>
                                    <span class="admin-upload-badge" data-upload-badge aria-live="polite" hidden></span>
                                    <button class="btn btn-ghost admin-danger" type="button" data-action="lesson-delete">
                                        <?= e(__('admin.course_content.actions.delete')) ?>
                                    </button>
                                </div>
                            <?php endif; ?>
                        </header>

                        <?php if ($canManage): ?>
                            <form class="builder-lesson-form" id="builder-lesson-form" novalidate>
                                <div class="builder-form-head">
                                    <strong><?= e(__('admin.course_content.lesson.meta')) ?></strong>
                                    <div class="builder-save-status">
                                        <span class="builder-status" data-lesson-status hidden></span>
                                        <button class="btn btn-nv" type="submit" data-role="lesson-save">
                                            <?= e(__('admin.course_content.lesson.save')) ?>
                                        </button>
                                    </div>
                                </div>
                                <div class="builder-field-grid">
                                    <div class="field-nv">
                                        <label for="builder-title-ar"><?= e(__('admin.course_content.lesson.title_ar')) ?></label>
                                        <input type="text" id="builder-title-ar" name="title_ar" data-lesson-field="title_ar" maxlength="160" required>
                                        <p class="field-error" data-error-for="title_ar" hidden></p>
                                    </div>
                                    <div class="field-nv">
                                        <label for="builder-desc-ar"><?= e(__('admin.course_content.lesson.description_ar')) ?></label>
                                        <input type="text" id="builder-desc-ar" name="description_ar" data-lesson-field="description_ar" maxlength="1000">
                                    </div>
                                </div>
                                <div class="builder-inline-row">
                                    <div class="field-nv builder-duration">
                                        <label for="builder-duration"><?= e(__('admin.course_content.lesson.duration')) ?></label>
                                        <input type="number" id="builder-duration" name="duration_seconds" data-lesson-field="duration_seconds" min="0" step="1" inputmode="numeric">
                                        <p class="field-error" data-error-for="duration_seconds" hidden></p>
                                    </div>
                                    <label class="admin-check">
                                        <input type="checkbox" name="is_free" value="1" data-lesson-field="is_free">
                                        <span><?= e(__('admin.course_content.lesson.is_free')) ?></span>
                                    </label>
                                    <label class="admin-check">
                                        <input type="checkbox" name="is_visible" value="1" data-lesson-field="is_visible">
                                        <span><?= e(__('admin.course_content.lesson.is_visible')) ?></span>
                                    </label>
                                </div>
                                <div class="field-nv">
                                    <label for="builder-attendance-mode"><?= e(__('admin.course_content.lesson.attendance_mode')) ?></label>
                                    <select id="builder-attendance-mode" name="attendance_mode" data-lesson-field="attendance_mode">
                                        <option value="none"><?= e(__('admin.course_content.lesson.attendance_none')) ?></option>
                                        <option value="manual"><?= e(__('admin.course_content.lesson.attendance_manual')) ?></option>
                                    </select>
                                    <p class="field-error" data-error-for="attendance_mode" hidden></p>
                                </div>
                                <div class="alert-nv" data-lesson-feedback role="alert" hidden></div>
                                <input type="hidden" name="content" value="" data-lesson-field="content">
                                <input type="hidden" name="content_type" value="text" data-lesson-field="content_type">
                            </form>
                        <?php endif; ?>

                        <div class="builder-blocks">
                            <div class="builder-blocks-head">
                                <div>
                                    <strong><?= e(__('admin.course_content.blocks.title')) ?></strong>
                                    <p><?= e(__('admin.course_content.blocks.lead')) ?></p>
                                </div>
                                <?php if ($canManage && $blocksSupported): ?>
                                    <div class="builder-add-block">
                                        <label class="visually-hidden" for="builder-block-type"><?= e(__('admin.course_content.blocks.type')) ?></label>
                                        <select id="builder-block-type">
                                            <option value="text"><?= e(__('admin.course_content.blocks.type_text')) ?></option>
                                            <option value="youtube"><?= e(__('admin.course_content.blocks.type_youtube')) ?></option>
                                            <option value="video"><?= e(__('admin.course_content.blocks.type_video')) ?></option>
                                            <option value="image"><?= e(__('admin.course_content.blocks.type_image')) ?></option>
                                            <option value="gallery"><?= e(__('admin.course_content.blocks.type_gallery')) ?></option>
                                            <option value="meeting"><?= e(__('admin.course_content.blocks.type_meeting')) ?></option>
                                        </select>
                                        <button class="btn btn-nv" type="button" data-action="add-block">
                                            <?= e(__('admin.course_content.blocks.add')) ?>
                                        </button>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="builder-block-list" id="builder-block-list"></div>
                            <p class="builder-blocks-empty" id="builder-blocks-empty" hidden>
                                <?= e(__('admin.course_content.blocks.empty')) ?>
                            </p>
                            <?php if (!$blocksSupported): ?>
                                <p class="admin-create-hint"><?= e(__('admin.course_content.blocks.unavailable')) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
            </div>

            <dialog class="admin-modal admin-content-dialog" id="admin-section-dialog" aria-labelledby="admin-section-dialog-title">
                <form class="admin-create-form" id="admin-section-form" method="post" novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-section-dialog-title" data-section-title>
                                <?= e(__('admin.course_content.section.create')) ?>
                            </h2>
                        </div>
                        <button class="admin-modal-close" type="button" data-action="close-section" aria-label="<?= e(__('admin.courses.create.close')) ?>">&times;</button>
                    </div>

                    <div class="alert-nv" data-section-feedback role="alert" hidden></div>

                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="section-title-ar"><?= e(__('admin.course_content.section.title_ar')) ?></label>
                            <input type="text" id="section-title-ar" name="title_ar" data-section-field="title_ar" maxlength="160" required>
                            <p class="field-error" data-error-for="title_ar" hidden></p>
                        </div>
                    </div>
                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="section-summary-ar"><?= e(__('admin.course_content.section.summary_ar')) ?></label>
                            <input type="text" id="section-summary-ar" name="summary_ar" data-section-field="summary_ar" maxlength="300">
                        </div>
                    </div>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv" type="submit" data-role="section-submit"><?= e(__('admin.course_content.section.create')) ?></button>
                        <button class="btn btn-ghost" type="button" data-action="close-section"><?= e(__('admin.courses.create.close')) ?></button>
                    </div>
                </form>
            </dialog>

            <dialog class="admin-modal admin-content-dialog" id="admin-lesson-create-dialog" aria-labelledby="admin-lesson-create-title">
                <form class="admin-create-form" id="admin-lesson-create-form" method="post" novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-lesson-create-title"><?= e(__('admin.course_content.lesson.create')) ?></h2>
                        </div>
                        <button class="admin-modal-close" type="button" data-action="close-lesson-create" aria-label="<?= e(__('admin.courses.create.close')) ?>">&times;</button>
                    </div>

                    <div class="alert-nv" data-lesson-create-feedback role="alert" hidden></div>

                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="new-lesson-title-ar"><?= e(__('admin.course_content.lesson.title_ar')) ?></label>
                            <input type="text" id="new-lesson-title-ar" name="title_ar" maxlength="160" required>
                            <p class="field-error" data-error-for="title_ar" hidden></p>
                        </div>
                    </div>
                    <div class="admin-create-grid admin-course-grid-3">
                        <div class="field-nv">
                            <label for="new-lesson-duration"><?= e(__('admin.course_content.lesson.duration')) ?></label>
                            <input type="number" id="new-lesson-duration" name="duration_seconds" min="0" step="1" inputmode="numeric">
                        </div>
                        <div class="field-nv admin-content-checks">
                            <label class="admin-check">
                                <input type="checkbox" name="is_free" value="1">
                                <span><?= e(__('admin.course_content.lesson.is_free')) ?></span>
                            </label>
                            <label class="admin-check">
                                <input type="checkbox" name="is_visible" value="1" checked>
                                <span><?= e(__('admin.course_content.lesson.is_visible')) ?></span>
                            </label>
                        </div>
                    </div>
                    <div class="field-nv">
                        <label for="new-lesson-attendance"><?= e(__('admin.course_content.lesson.attendance_mode')) ?></label>
                        <select id="new-lesson-attendance" name="attendance_mode">
                            <option value="none"><?= e(__('admin.course_content.lesson.attendance_none')) ?></option>
                            <option value="manual"><?= e(__('admin.course_content.lesson.attendance_manual')) ?></option>
                        </select>
                    </div>
                    <input type="hidden" name="content" value="">
                    <input type="hidden" name="content_type" value="text">

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv" type="submit" data-role="lesson-create-submit"><?= e(__('admin.course_content.lesson.create')) ?></button>
                        <button class="btn btn-ghost" type="button" data-action="close-lesson-create"><?= e(__('admin.courses.create.close')) ?></button>
                    </div>
                </form>
            </dialog>

            <dialog class="admin-modal admin-content-dialog admin-content-dialog-wide" id="admin-block-dialog" aria-labelledby="admin-block-dialog-title">
                <form class="admin-create-form" id="admin-block-form" method="post" novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="type" value="text" data-block-field="type">
                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-block-dialog-title"><?= e(__('admin.course_content.blocks.create')) ?></h2>
                            <p class="admin-modal-lead" data-block-type-label></p>
                        </div>
                        <button class="admin-modal-close" type="button" data-action="close-block" aria-label="<?= e(__('admin.courses.create.close')) ?>">&times;</button>
                    </div>

                    <div class="alert-nv" data-block-feedback role="alert" hidden></div>
                    <p class="admin-file-upload-hint" data-block-inline-status aria-live="polite" hidden></p>

                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="block-title-ar"><?= e(__('admin.course_content.blocks.title_ar')) ?></label>
                            <input type="text" id="block-title-ar" name="title_ar" data-block-field="title_ar" maxlength="200">
                            <p class="field-error" data-error-for="title_ar" hidden></p>
                        </div>
                    </div>

                    <div class="builder-type-panel" data-block-panel="text">
                        <div class="builder-field-grid">
                            <div class="field-nv">
                                <label for="block-body-ar"><?= e(__('admin.course_content.blocks.body_ar')) ?></label>
                                <textarea id="block-body-ar" name="body_ar" data-block-field="body_ar" rows="8"></textarea>
                                <p class="field-error" data-error-for="body_ar" hidden></p>
                                <div class="builder-insert-image">
                                    <select data-insert-image-for="body_ar"></select>
                                    <button class="btn btn-ghost btn-sm" type="button" data-action="insert-image"><?= e(__('admin.course_content.blocks.insert_image')) ?></button>
                                </div>
                            </div>
                        </div>
                        <p class="admin-create-hint"><?= e(__('admin.course_content.blocks.image_help')) ?></p>
                    </div>

                    <div class="builder-type-panel" data-block-panel="youtube" hidden>
                        <div class="field-nv">
                            <label for="block-youtube"><?= e(__('admin.course_content.blocks.youtube_url')) ?></label>
                            <input type="url" id="block-youtube" name="youtube_url" data-block-field="youtube_url" dir="ltr" placeholder="https://www.youtube.com/watch?v=…">
                            <p class="field-error" data-error-for="youtube_url" hidden></p>
                            <p class="admin-create-hint"><?= e(__('admin.course_content.blocks.youtube_hint')) ?></p>
                        </div>
                    </div>

                    <div class="builder-type-panel" data-block-panel="video" hidden>
                        <div class="field-nv">
                            <label for="block-video-file"><?= e(__('admin.course_content.blocks.choose_video')) ?></label>
                            <select id="block-video-file" name="file_id" data-block-field="file_id"></select>
                            <p class="field-error" data-error-for="file_id" hidden></p>
                            <p class="admin-create-hint" data-block-no-files hidden><?= e(__('admin.course_content.blocks.no_files')) ?></p>
                        </div>
                        <div class="admin-file-upload builder-inline-upload">
                            <label class="admin-file-pick">
                                <span class="btn btn-ghost btn-sm"><?= e(__('admin.course_content.blocks.upload_video')) ?></span>
                                <input type="file" data-block-upload="video"
                                       accept="video/mp4,video/webm,video/quicktime">
                            </label>
                            <span class="admin-file-upload-hint"><?= e(__('admin.course_content.files.auto_upload')) ?></span>
                        </div>
                    </div>

                    <div class="builder-type-panel" data-block-panel="image" hidden>
                        <p class="admin-create-hint" data-block-images-hint><?= e(__('admin.course_content.blocks.choose_images')) ?></p>
                        <div class="builder-image-picker" data-image-picker></div>
                        <p class="field-error" data-error-for="images" hidden></p>
                        <p class="admin-create-hint" data-block-no-files hidden><?= e(__('admin.course_content.blocks.no_files')) ?></p>
                        <div class="admin-file-upload builder-inline-upload">
                            <label class="admin-file-pick">
                                <span class="btn btn-ghost btn-sm"><?= e(__('admin.course_content.blocks.upload_images')) ?></span>
                                <input type="file" data-block-upload="image" multiple
                                       accept="image/jpeg,image/png,image/webp">
                            </label>
                            <span class="admin-file-upload-hint"><?= e(__('admin.course_content.files.auto_upload')) ?></span>
                        </div>
                    </div>

                    <div class="builder-type-panel" data-block-panel="gallery" hidden>
                        <p class="admin-create-hint"><?= e(__('admin.course_content.blocks.choose_images')) ?></p>
                        <div class="builder-image-picker" data-image-picker></div>
                        <p class="field-error" data-error-for="images" hidden></p>
                        <p class="admin-create-hint" data-block-no-files hidden><?= e(__('admin.course_content.blocks.no_files')) ?></p>
                        <div class="admin-file-upload builder-inline-upload">
                            <label class="admin-file-pick">
                                <span class="btn btn-ghost btn-sm"><?= e(__('admin.course_content.blocks.upload_images')) ?></span>
                                <input type="file" data-block-upload="image" multiple
                                       accept="image/jpeg,image/png,image/webp">
                            </label>
                            <span class="admin-file-upload-hint"><?= e(__('admin.course_content.files.auto_upload')) ?></span>
                        </div>
                    </div>

                    <div class="builder-type-panel" data-block-panel="meeting" hidden>
                        <div class="admin-create-grid">
                            <div class="field-nv">
                                <label for="block-meeting-provider"><?= e(__('admin.course_content.blocks.meeting_provider')) ?></label>
                                <select id="block-meeting-provider" name="meeting_provider" data-block-field="meeting_provider">
                                    <option value=""><?= e(__('admin.course_content.blocks.meeting_choose')) ?></option>
                                    <option value="zoom">Zoom</option>
                                    <option value="meet">Google Meet</option>
                                </select>
                                <p class="field-error" data-error-for="meeting_provider" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="block-meeting-url"><?= e(__('admin.course_content.blocks.meeting_url')) ?></label>
                                <input type="url" id="block-meeting-url" name="meeting_url"
                                       data-block-field="meeting_url" dir="ltr" disabled
                                       placeholder="<?= e(__('admin.course_content.blocks.meeting_choose')) ?>">
                                <p class="field-error" data-error-for="meeting_url" hidden></p>
                                <p class="admin-create-hint" data-meeting-hint><?= e(__('admin.course_content.blocks.meeting_hint')) ?></p>
                            </div>
                        </div>
                    </div>

                    <label class="admin-check builder-visible-check">
                        <input type="checkbox" name="is_visible" value="1" data-block-field="is_visible" checked>
                        <span><?= e(__('admin.course_content.blocks.visible')) ?></span>
                    </label>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv" type="submit" data-role="block-submit"><?= e(__('admin.course_content.blocks.save')) ?></button>
                        <button class="btn btn-ghost" type="button" data-action="close-block"><?= e(__('admin.courses.create.close')) ?></button>
                    </div>
                </form>
            </dialog>

            <dialog class="admin-modal admin-content-dialog admin-content-dialog-wide" id="admin-files-dialog" aria-labelledby="admin-files-dialog-title">
                <div class="admin-create-form">
                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-files-dialog-title"><?= e(__('admin.course_content.files.title')) ?></h2>
                            <p class="admin-modal-lead"><?= e(__('admin.course_content.files.lead')) ?></p>
                        </div>
                        <button class="admin-modal-close" type="button" data-action="close-files" aria-label="<?= e(__('admin.courses.create.close')) ?>">&times;</button>
                    </div>

                    <div class="admin-file-upload">
                        <label class="admin-file-pick" for="admin-lesson-files">
                            <span class="btn btn-nv"><?= e(__('admin.course_content.files.choose')) ?></span>
                            <input type="file" id="admin-lesson-files" name="files[]" multiple
                                   accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime">
                        </label>
                        <span class="admin-file-upload-hint"><?= e(__('admin.course_content.files.auto_upload')) ?></span>
                        <button class="btn btn-ghost" type="button" data-action="open-library"><?= e(__('admin.media_library.open')) ?></button>
                        <span class="admin-file-progress" data-file-progress aria-live="polite" hidden></span>
                    </div>

                    <div class="admin-upload-queue" data-upload-queue hidden>
                        <div class="admin-upload-queue-list" data-upload-queue-list role="list"></div>
                    </div>

                    <div class="admin-file-grid" id="admin-files-list"></div>
                    <p class="admin-file-empty" data-files-empty><?= e(__('admin.course_content.files.empty')) ?></p>

                    <div class="admin-modal-actions">
                        <button class="btn btn-ghost" type="button" data-action="close-files"><?= e(__('admin.course_content.files.close')) ?></button>
                    </div>
                </div>
            </dialog>

            <dialog class="admin-modal admin-content-dialog admin-content-dialog-wide" id="admin-library-dialog" aria-labelledby="admin-library-dialog-title">
                <div class="admin-create-form">
                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-library-dialog-title"><?= e(__('admin.media_library.title')) ?></h2>
                            <p class="admin-modal-lead"><?= e(__('admin.media_library.lead')) ?></p>
                        </div>
                        <button class="admin-modal-close" type="button" data-action="close-library" aria-label="<?= e(__('admin.media_library.close')) ?>">&times;</button>
                    </div>

                    <div class="admin-file-upload">
                        <label class="admin-file-pick" for="admin-library-files">
                            <span class="btn btn-nv"><?= e(__('admin.media_library.upload')) ?></span>
                            <input type="file" id="admin-library-files" name="files[]" multiple
                                   accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime">
                        </label>
                        <span class="admin-file-upload-hint"><?= e(__('admin.media_library.upload_hint')) ?></span>
                    </div>

                    <p class="admin-file-empty" data-library-status aria-live="polite" hidden></p>
                    <div class="admin-file-grid" id="admin-library-list"></div>
                    <p class="admin-file-empty" data-library-empty><?= e(__('admin.media_library.empty')) ?></p>

                    <div class="admin-modal-actions">
                        <button class="btn btn-ghost" type="button" data-action="close-library"><?= e(__('admin.media_library.close')) ?></button>
                    </div>
                </div>
            </dialog>

            <template id="admin-library-template">
                <figure class="admin-file-card admin-library-card">
                    <div class="admin-file-visual" data-field="visual"></div>
                    <figcaption>
                        <strong data-field="name"></strong>
                        <span data-field="meta"></span>
                        <span class="badge-nv" data-field="state"></span>
                    </figcaption>
                    <div class="admin-library-actions">
                        <button class="btn btn-nv" type="button" data-action="library-attach"><?= e(__('admin.media_library.attach')) ?></button>
                        <button class="btn btn-ghost admin-danger" type="button" data-action="library-delete"><?= e(__('admin.course_content.actions.delete')) ?></button>
                    </div>
                </figure>
            </template>

            <template id="admin-section-template">
                <div class="builder-section">
                    <div class="builder-section-row">
                        <button class="builder-section-toggle" type="button" data-action="section-toggle" aria-expanded="true">
                            <span data-field="title"></span>
                        </button>
                        <div class="builder-row-actions">
                            <button class="builder-icon-btn" type="button" data-action="section-up" title="<?= e(__('admin.course_content.actions.up')) ?>" aria-label="<?= e(__('admin.course_content.actions.up')) ?>">&uarr;</button>
                            <button class="builder-icon-btn" type="button" data-action="section-down" title="<?= e(__('admin.course_content.actions.down')) ?>" aria-label="<?= e(__('admin.course_content.actions.down')) ?>">&darr;</button>
                            <button class="builder-icon-btn" type="button" data-action="section-edit" title="<?= e(__('admin.course_content.actions.edit')) ?>" aria-label="<?= e(__('admin.course_content.actions.edit')) ?>">&#9998;</button>
                            <button class="builder-icon-btn danger" type="button" data-action="section-delete" title="<?= e(__('admin.course_content.actions.delete')) ?>" aria-label="<?= e(__('admin.course_content.actions.delete')) ?>">&times;</button>
                        </div>
                    </div>
                    <div class="builder-lesson-list" data-field="lessons"></div>
                    <p class="builder-lesson-empty" data-field="no-lessons"><?= e(__('admin.course_content.no_lessons')) ?></p>
                    <button class="builder-add-lesson" type="button" data-action="lesson-add">+ <?= e(__('admin.course_content.add_lesson')) ?></button>
                </div>
            </template>

            <template id="admin-lesson-nav-template">
                <button class="builder-lesson-nav" type="button" data-action="lesson-select">
                    <span class="builder-lesson-nav-title" data-field="title"></span>
                    <span class="builder-lesson-nav-meta">
                        <span class="badge-nv" data-field="blocks"></span>
                        <span class="badge-nv warn" data-field="hidden" hidden><?= e(__('admin.course_content.lesson.hidden')) ?></span>
                    </span>
                </button>
            </template>

            <template id="admin-block-template">
                <article class="builder-block">
                    <div class="builder-block-head">
                        <span class="badge-nv" data-field="type"></span>
                        <strong data-field="title"></strong>
                        <span class="badge-nv warn" data-field="hidden" hidden><?= e(__('admin.course_content.blocks.hidden')) ?></span>
                    </div>
                    <p class="builder-block-meta" data-field="meta"></p>
                    <div class="builder-block-actions">
                        <button class="builder-icon-btn" type="button" data-action="block-up" title="<?= e(__('admin.course_content.blocks.move_up')) ?>" aria-label="<?= e(__('admin.course_content.blocks.move_up')) ?>">&uarr;</button>
                        <button class="builder-icon-btn" type="button" data-action="block-down" title="<?= e(__('admin.course_content.blocks.move_down')) ?>" aria-label="<?= e(__('admin.course_content.blocks.move_down')) ?>">&darr;</button>
                        <button class="btn btn-ghost btn-sm" type="button" data-action="block-edit"><?= e(__('admin.course_content.actions.edit')) ?></button>
                        <button class="btn btn-ghost btn-sm admin-danger" type="button" data-action="block-delete"><?= e(__('admin.course_content.actions.delete')) ?></button>
                    </div>
                </article>
            </template>

            <template id="admin-file-template">
                <figure class="admin-file-card">
                    <div class="admin-file-visual" data-field="visual"></div>
                    <figcaption>
                        <strong data-field="name"></strong>
                        <span data-field="meta"></span>
                        <span class="badge-nv" data-field="state"></span>
                    </figcaption>
                    <button class="btn btn-ghost admin-danger" type="button" data-action="file-delete"><?= e(__('admin.course_content.actions.delete')) ?></button>
                </figure>
            </template>
        </div>
    </div>
</section>
