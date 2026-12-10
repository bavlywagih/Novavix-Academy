<?php

declare(strict_types=1);

/** @var array{id: int, slug: string, title: string} $course */
/** @var array<int, array<string, mixed>> $items */

$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y H:i', strtotime((string) $date)) : '';
?>
<section class="section instructor-announcements">
    <div class="nv-container">
        <?php require __DIR__ . '/_nav.php'; ?>

        <header class="student-page-head">
            <span class="eyebrow"><?= e(__('phase14.announcements.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('phase14.announcements.manage_title')) ?></h1>
            <p class="section-lead">
                <?= e((string) $course['title']) ?> ·
                <a class="link-btn" href="<?= e(url('courses/' . (string) $course['slug'])) ?>"><?= e(__('phase14.announcements.view_course')) ?></a>
            </p>
        </header>

        <?php if (!\App\Services\Announcements::available()): ?>
            <div class="course-feedback-empty"><p><?= e(__('phase14.common.unavailable')) ?></p></div>
        <?php else: ?>
            <div class="workspace-section">
                <header class="workspace-section-head">
                    <h2><?= e(__('phase14.announcements.new')) ?></h2>
                </header>
                <form class="feedback-form" method="post" action="<?= e(url('instructor/courses/' . (int) $course['id'] . '/announcements')) ?>">
                    <?= csrf_field() ?>
                    <div class="form-grid">
                        <div>
                            <label class="form-label" for="ann-title-ar"><?= e(__('phase14.announcements.fields.title_ar')) ?></label>
                            <input class="form-control" id="ann-title-ar" type="text" name="title_ar" maxlength="160" required>
                        </div>
                        <div>
                            <label class="form-label" for="ann-title-en"><?= e(__('phase14.announcements.fields.title_en')) ?></label>
                            <input class="form-control" id="ann-title-en" type="text" name="title_en" maxlength="160">
                        </div>
                        <div>
                            <label class="form-label" for="ann-body-ar"><?= e(__('phase14.announcements.fields.body_ar')) ?></label>
                            <textarea class="form-control" id="ann-body-ar" name="body_ar" rows="4" maxlength="2000" required></textarea>
                        </div>
                        <div>
                            <label class="form-label" for="ann-body-en"><?= e(__('phase14.announcements.fields.body_en')) ?></label>
                            <textarea class="form-control" id="ann-body-en" name="body_en" rows="4" maxlength="2000"></textarea>
                        </div>
                    </div>
                    <label class="form-check">
                        <input type="checkbox" name="is_pinned" value="1">
                        <span><?= e(__('phase14.announcements.fields.pinned')) ?></span>
                    </label>
                    <label class="form-check">
                        <input type="checkbox" name="is_published" value="1" checked>
                        <span><?= e(__('phase14.announcements.fields.published')) ?></span>
                    </label>
                    <p class="form-help"><?= e(__('phase14.announcements.publish_help')) ?></p>
                    <button class="btn btn-nv" type="submit"><?= e(__('phase14.announcements.create')) ?></button>
                </form>
            </div>

            <?php if ($items === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.announcements.empty')) ?></p>
            <?php else: ?>
                <?php foreach ($items as $item): ?>
                    <article class="workspace-section announcement-manage">
                        <header class="workspace-section-head">
                            <h2><?= e((string) $item['title_ar']) ?></h2>
                            <div class="announcement-badges">
                                <?php if ((int) $item['is_pinned'] === 1): ?>
                                    <span class="badge-nv ok"><?= e(__('phase14.announcements.pinned')) ?></span>
                                <?php endif; ?>
                                <?php if ($item['published_at'] === null): ?>
                                    <span class="badge-nv warn"><?= e(__('phase14.announcements.draft')) ?></span>
                                <?php else: ?>
                                    <span class="badge-nv"><?= e($fmtDate($item['published_at'])) ?></span>
                                <?php endif; ?>
                            </div>
                        </header>
                        <form class="feedback-form" method="post" action="<?= e(url('instructor/announcements/' . (int) $item['id'])) ?>">
                            <?= csrf_field() ?>
                            <div class="form-grid">
                                <div>
                                    <label class="form-label" for="ann-<?= (int) $item['id'] ?>-title-ar"><?= e(__('phase14.announcements.fields.title_ar')) ?></label>
                                    <input class="form-control" id="ann-<?= (int) $item['id'] ?>-title-ar" type="text" name="title_ar" maxlength="160" required value="<?= e((string) $item['title_ar']) ?>">
                                </div>
                                <div>
                                    <label class="form-label" for="ann-<?= (int) $item['id'] ?>-title-en"><?= e(__('phase14.announcements.fields.title_en')) ?></label>
                                    <input class="form-control" id="ann-<?= (int) $item['id'] ?>-title-en" type="text" name="title_en" maxlength="160" value="<?= e((string) $item['title_en']) ?>">
                                </div>
                                <div>
                                    <label class="form-label" for="ann-<?= (int) $item['id'] ?>-body-ar"><?= e(__('phase14.announcements.fields.body_ar')) ?></label>
                                    <textarea class="form-control" id="ann-<?= (int) $item['id'] ?>-body-ar" name="body_ar" rows="4" maxlength="2000" required><?= e((string) $item['body_ar']) ?></textarea>
                                </div>
                                <div>
                                    <label class="form-label" for="ann-<?= (int) $item['id'] ?>-body-en"><?= e(__('phase14.announcements.fields.body_en')) ?></label>
                                    <textarea class="form-control" id="ann-<?= (int) $item['id'] ?>-body-en" name="body_en" rows="4" maxlength="2000"><?= e((string) $item['body_en']) ?></textarea>
                                </div>
                            </div>
                            <label class="form-check">
                                <input type="checkbox" name="is_pinned" value="1" <?= (int) $item['is_pinned'] === 1 ? 'checked' : '' ?>>
                                <span><?= e(__('phase14.announcements.fields.pinned')) ?></span>
                            </label>
                            <label class="form-check">
                                <input type="checkbox" name="is_published" value="1" <?= $item['published_at'] !== null ? 'checked' : '' ?>>
                                <span><?= e(__('phase14.announcements.fields.published')) ?></span>
                            </label>
                            <div class="form-actions">
                                <button class="btn btn-ghost" type="submit"><?= e(__('phase14.announcements.update')) ?></button>
                            </div>
                        </form>
                        <form method="post" action="<?= e(url('instructor/announcements/' . (int) $item['id'] . '/delete')) ?>" data-confirm="<?= e(__('phase14.announcements.delete_confirm')) ?>">
                            <?= csrf_field() ?>
                            <button class="btn btn-ghost btn-sm" type="submit"><?= icon('trash', 'btn-icon') ?><?= e(__('phase14.announcements.delete')) ?></button>
                        </form>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
