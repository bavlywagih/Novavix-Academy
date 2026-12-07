<?php

declare(strict_types=1);

/** @var array<string, mixed> $course */
/** @var array<int, array<string, mixed>> $sections */
/** @var bool $canManage */

$courseId = (int) ($course['id'] ?? 0);
$writeBase = url('admin/courses/' . $courseId);
?>
<section class="account-page admin-courses-page admin-content-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'courses';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.course_content.title')) ?></span>
                <h1 class="section-title"><?= e((string) ($course['title_ar'] ?? '')) ?></h1>
                <p class="section-lead"><?= e(__('admin.course_content.lead')) ?></p>
            </div>
            <div class="account-actions">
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

        <div class="admin-course-content"
             id="admin-course-content"
             data-course-id="<?= $courseId ?>"
             data-data-url="<?= e(url('admin/courses/' . $courseId . '/content/data')) ?>"
             data-write-base="<?= e($writeBase) ?>"
             data-csrf="<?= e(csrf_token()) ?>"
             data-can-manage="<?= $canManage ? '1' : '0' ?>"
             data-label-error="<?= e(__('admin.course_content.errors.server')) ?>"
             data-label-confirm-section="<?= e(__('admin.course_content.section.delete_confirm')) ?>"
             data-label-confirm-lesson="<?= e(__('admin.course_content.lesson.delete_confirm')) ?>"
             data-label-confirm-file="<?= e(__('admin.course_content.files.delete_confirm')) ?>"
             data-label-uploading="<?= e(__('admin.course_content.files.uploading')) ?>"
             data-label-upload="<?= e(__('admin.course_content.files.upload')) ?>"
             data-label-no-lessons="<?= e(__('admin.course_content.no_lessons')) ?>"
             data-label-no-files="<?= e(__('admin.course_content.files.empty')) ?>"
             data-label-section-create="<?= e(__('admin.course_content.section.create')) ?>"
             data-label-section-edit="<?= e(__('admin.course_content.section.edit')) ?>"
             data-label-lesson-create="<?= e(__('admin.course_content.lesson.create')) ?>"
             data-label-lesson-edit="<?= e(__('admin.course_content.lesson.edit')) ?>"
             data-label-free="<?= e(__('admin.course_content.lesson.free')) ?>"
             data-label-paid="<?= e(__('admin.course_content.lesson.paid')) ?>"
             data-label-image="<?= e(__('admin.course_content.files.image')) ?>"
             data-label-video="<?= e(__('admin.course_content.files.video')) ?>"
             data-label-ready="<?= e(__('admin.course_content.files.ready')) ?>"
             data-label-failed="<?= e(__('admin.course_content.files.failed')) ?>"
             data-label-files-count="<?= e(__('admin.course_content.files.count')) ?>">

            <div class="alert-nv admin-courses-flash" id="admin-course-content-flash" role="status" hidden></div>

            <div class="admin-content-toolbar">
                <?php if ($canManage): ?>
                    <button class="btn btn-nv" type="button" data-action="add-section">
                        <?= icon('layers', 'btn-icon') ?><?= e(__('admin.course_content.add_section')) ?>
                    </button>
                <?php endif; ?>
                <span class="admin-loading" id="admin-content-loading" hidden>
                    <span class="admin-spinner" aria-hidden="true"></span>
                    <span><?= e(__('admin.courses.loading')) ?></span>
                </span>
            </div>

            <div class="admin-state admin-state-error" id="admin-content-error" role="alert" hidden>
                <div>
                    <strong><?= e(__('admin.courses.error_title')) ?></strong>
                    <p id="admin-content-error-message"><?= e(__('admin.courses.error_lead')) ?></p>
                </div>
                <button class="btn btn-ghost" type="button" id="admin-content-retry">
                    <?= e(__('admin.courses.retry')) ?>
                </button>
            </div>

            <div class="admin-state admin-state-empty" id="admin-content-empty" hidden>
                <?= icon('layers', 'admin-state-icon') ?>
                <strong><?= e(__('admin.course_content.empty_title')) ?></strong>
                <p><?= e(__('admin.course_content.empty_lead')) ?></p>
            </div>

            <div class="admin-content-sections" id="admin-content-sections" aria-live="polite"></div>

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
                        <div class="field-nv">
                            <label for="section-title-en"><?= e(__('admin.course_content.section.title_en')) ?></label>
                            <input type="text" id="section-title-en" name="title_en" data-section-field="title_en" maxlength="160" dir="ltr">
                            <p class="field-error" data-error-for="title_en" hidden></p>
                        </div>
                    </div>
                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="section-summary-ar"><?= e(__('admin.course_content.section.summary_ar')) ?></label>
                            <input type="text" id="section-summary-ar" name="summary_ar" data-section-field="summary_ar" maxlength="300">
                        </div>
                        <div class="field-nv">
                            <label for="section-summary-en"><?= e(__('admin.course_content.section.summary_en')) ?></label>
                            <input type="text" id="section-summary-en" name="summary_en" data-section-field="summary_en" maxlength="300" dir="ltr">
                        </div>
                    </div>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv" type="submit" data-role="section-submit"><?= e(__('admin.course_content.section.create')) ?></button>
                        <button class="btn btn-ghost" type="button" data-action="close-section"><?= e(__('admin.courses.create.close')) ?></button>
                    </div>
                </form>
            </dialog>

            <dialog class="admin-modal admin-content-dialog admin-content-dialog-wide" id="admin-lesson-dialog" aria-labelledby="admin-lesson-dialog-title">
                <form class="admin-create-form" id="admin-lesson-form" method="post" novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-lesson-dialog-title" data-lesson-title>
                                <?= e(__('admin.course_content.lesson.create')) ?>
                            </h2>
                        </div>
                        <button class="admin-modal-close" type="button" data-action="close-lesson" aria-label="<?= e(__('admin.courses.create.close')) ?>">&times;</button>
                    </div>

                    <div class="alert-nv" data-lesson-feedback role="alert" hidden></div>

                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="lesson-title-ar"><?= e(__('admin.course_content.lesson.title_ar')) ?></label>
                            <input type="text" id="lesson-title-ar" name="title_ar" data-lesson-field="title_ar" maxlength="160" required>
                            <p class="field-error" data-error-for="title_ar" hidden></p>
                        </div>
                        <div class="field-nv">
                            <label for="lesson-title-en"><?= e(__('admin.course_content.lesson.title_en')) ?></label>
                            <input type="text" id="lesson-title-en" name="title_en" data-lesson-field="title_en" maxlength="160" dir="ltr">
                        </div>
                    </div>

                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="lesson-description-ar"><?= e(__('admin.course_content.lesson.description_ar')) ?></label>
                            <input type="text" id="lesson-description-ar" name="description_ar" data-lesson-field="description_ar" maxlength="1000">
                        </div>
                        <div class="field-nv">
                            <label for="lesson-description-en"><?= e(__('admin.course_content.lesson.description_en')) ?></label>
                            <input type="text" id="lesson-description-en" name="description_en" data-lesson-field="description_en" maxlength="1000" dir="ltr">
                        </div>
                    </div>

                    <div class="admin-create-grid admin-course-grid-3">
                        <div class="field-nv">
                            <label for="lesson-content-type"><?= e(__('admin.course_content.lesson.content_type')) ?></label>
                            <select id="lesson-content-type" name="content_type" data-lesson-field="content_type">
                                <option value="text"><?= e(__('admin.course_content.lesson.type_text')) ?></option>
                                <option value="video"><?= e(__('admin.course_content.lesson.type_video')) ?></option>
                                <option value="link"><?= e(__('admin.course_content.lesson.type_link')) ?></option>
                            </select>
                        </div>
                        <div class="field-nv">
                            <label for="lesson-duration"><?= e(__('admin.course_content.lesson.duration')) ?></label>
                            <input type="number" id="lesson-duration" name="duration_seconds" data-lesson-field="duration_seconds" min="0" step="1" inputmode="numeric">
                            <p class="field-error" data-error-for="duration_seconds" hidden></p>
                        </div>
                        <div class="field-nv admin-content-checks">
                            <label class="admin-check">
                                <input type="checkbox" name="is_free" value="1" data-lesson-field="is_free">
                                <span><?= e(__('admin.course_content.lesson.is_free')) ?></span>
                            </label>
                            <label class="admin-check">
                                <input type="checkbox" name="is_visible" value="1" data-lesson-field="is_visible" checked>
                                <span><?= e(__('admin.course_content.lesson.is_visible')) ?></span>
                            </label>
                        </div>
                    </div>

                    <div class="field-nv">
                        <label for="lesson-content"><?= e(__('admin.course_content.lesson.content')) ?></label>
                        <textarea id="lesson-content" name="content" data-lesson-field="content" rows="7" maxlength="100000"></textarea>
                    </div>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv" type="submit" data-role="lesson-submit"><?= e(__('admin.course_content.lesson.create')) ?></button>
                        <button class="btn btn-ghost" type="button" data-action="close-lesson"><?= e(__('admin.courses.create.close')) ?></button>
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
                        <input type="file" id="admin-lesson-files" name="files[]" multiple
                               accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime">
                        <button class="btn btn-nv" type="button" data-action="upload-files"><?= e(__('admin.course_content.files.upload')) ?></button>
                        <span class="admin-file-progress" data-file-progress hidden></span>
                    </div>
                    <p class="admin-create-hint"><?= e(__('admin.course_content.files.lead')) ?></p>

                    <div class="admin-file-grid" id="admin-files-list"></div>
                    <p class="admin-file-empty" data-files-empty><?= e(__('admin.course_content.files.empty')) ?></p>

                    <div class="admin-modal-actions">
                        <button class="btn btn-ghost" type="button" data-action="close-files"><?= e(__('admin.course_content.files.close')) ?></button>
                    </div>
                </div>
            </dialog>

            <template id="admin-section-template">
                <article class="admin-section-card">
                    <header class="admin-section-head">
                        <div>
                            <h2 class="admin-section-title" data-field="title"></h2>
                            <p class="admin-section-summary" data-field="summary"></p>
                        </div>
                        <div class="admin-content-actions">
                            <button class="btn btn-ghost" type="button" data-action="section-up"><?= e(__('admin.course_content.actions.up')) ?></button>
                            <button class="btn btn-ghost" type="button" data-action="section-down"><?= e(__('admin.course_content.actions.down')) ?></button>
                            <button class="btn btn-ghost" type="button" data-action="section-edit"><?= e(__('admin.course_content.actions.edit')) ?></button>
                            <button class="btn btn-ghost admin-danger" type="button" data-action="section-delete"><?= e(__('admin.course_content.actions.delete')) ?></button>
                            <button class="btn btn-nv" type="button" data-action="lesson-add"><?= e(__('admin.course_content.add_lesson')) ?></button>
                        </div>
                    </header>
                    <div class="admin-lesson-list" data-field="lessons"></div>
                    <p class="admin-content-empty" data-field="no-lessons"><?= e(__('admin.course_content.no_lessons')) ?></p>
                </article>
            </template>

            <template id="admin-lesson-template">
                <article class="admin-lesson-row">
                    <div class="admin-lesson-main">
                        <strong data-field="title"></strong>
                        <p data-field="description"></p>
                        <div class="admin-lesson-meta">
                            <span class="badge-nv" data-field="free"></span>
                            <span class="badge-nv warn" data-field="hidden" hidden><?= e(__('admin.course_content.lesson.hidden')) ?></span>
                            <span data-field="duration"></span>
                            <span data-field="files-count"></span>
                        </div>
                    </div>
                    <div class="admin-content-actions">
                        <button class="btn btn-ghost" type="button" data-action="lesson-up"><?= e(__('admin.course_content.actions.up')) ?></button>
                        <button class="btn btn-ghost" type="button" data-action="lesson-down"><?= e(__('admin.course_content.actions.down')) ?></button>
                        <button class="btn btn-ghost" type="button" data-action="lesson-files"><?= e(__('admin.course_content.lesson.files')) ?></button>
                        <button class="btn btn-ghost" type="button" data-action="lesson-edit"><?= e(__('admin.course_content.actions.edit')) ?></button>
                        <button class="btn btn-ghost admin-danger" type="button" data-action="lesson-delete"><?= e(__('admin.course_content.actions.delete')) ?></button>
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
