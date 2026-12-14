<?php

declare(strict_types=1);

/**
 * @var array<int, array<string, mixed>> $courses
 * @var int $selectedId
 * @var array<string, mixed>|null $selectedCourse
 * @var array{title: string, description: string, noindex: bool} $override
 * @var array{default_title: string, default_description: string, og_image: string, effective_title: string, effective_description: string} $site
 * @var array{type: string, key: string, replace: array<string, string|int>}|null $flash
 */
?>
<section class="account-page admin-seo-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'seo';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.seo.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.seo.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.seo.lead')) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url('admin')) ?>">
                    <?= icon('shield', 'btn-icon') ?><?= e(__('admin.nav.dashboard')) ?>
                </a>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'] ?? [])) ?>
            </div>
        <?php endif; ?>

        <div class="admin-seo-grid">
            <section class="admin-seo-card" aria-labelledby="seo-site-title">
                <h2 class="account-card-title" id="seo-site-title"><?= e(__('admin.seo.site_title')) ?></h2>
                <p class="admin-create-hint"><?= e(__('admin.seo.site_hint')) ?></p>
                <form method="post" action="<?= e(url('admin/seo/site')) ?>" class="admin-seo-form">
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <div class="field-nv">
                        <label for="seo-default-title"><?= e(__('admin.seo.default_title')) ?></label>
                        <input type="text" id="seo-default-title" name="default_title"
                               value="<?= e((string) $site['default_title']) ?>" maxlength="120"
                               placeholder="<?= e((string) $site['effective_title']) ?>">
                        <p class="admin-create-hint"><?= e(__('admin.seo.default_title_hint')) ?></p>
                    </div>
                    <div class="field-nv">
                        <label for="seo-default-description"><?= e(__('admin.seo.default_description')) ?></label>
                        <textarea id="seo-default-description" name="default_description" rows="3" maxlength="320"
                                  placeholder="<?= e((string) $site['effective_description']) ?>"><?= e((string) $site['default_description']) ?></textarea>
                        <p class="admin-create-hint"><?= e(__('admin.seo.default_description_hint')) ?></p>
                    </div>
                    <div class="field-nv">
                        <label for="seo-og-image"><?= e(__('admin.seo.og_image')) ?></label>
                        <input type="text" id="seo-og-image" name="og_image" dir="ltr"
                               value="<?= e((string) $site['og_image']) ?>" maxlength="255"
                               placeholder="https://... أو /assets/...">
                        <p class="admin-create-hint"><?= e(__('admin.seo.og_image_hint')) ?></p>
                    </div>
                    <button class="btn btn-nv" type="submit"><?= e(__('admin.seo.save')) ?></button>
                </form>
            </section>

            <section class="admin-seo-card" aria-labelledby="seo-course-title">
                <h2 class="account-card-title" id="seo-course-title"><?= e(__('admin.seo.course_title')) ?></h2>
                <p class="admin-create-hint"><?= e(__('admin.seo.course_hint')) ?></p>

                <form method="get" action="<?= e(url('admin/seo')) ?>" class="admin-seo-course-picker">
                    <div class="field-nv">
                        <label for="seo-course-picker"><?= e(__('admin.seo.choose_course')) ?></label>
                        <select id="seo-course-picker" name="course_id" onchange="this.form.submit()">
                            <?php foreach ($courses as $course): ?>
                                <option value="<?= (int) $course['id'] ?>" <?= (int) $course['id'] === $selectedId ? 'selected' : '' ?>>
                                    <?= e((string) $course['title_ar']) ?> (#<?= (int) $course['id'] ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <noscript><button class="btn btn-ghost" type="submit"><?= e(__('admin.seo.choose')) ?></button></noscript>
                </form>

                <?php if ($selectedCourse === null): ?>
                    <p class="admin-empty-state"><?= e(__('admin.seo.no_courses')) ?></p>
                <?php else: ?>
                    <form method="post" action="<?= e(url('admin/seo/course')) ?>" class="admin-seo-form">
                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="course_id" value="<?= (int) $selectedId ?>">
                        <p class="admin-seo-current">
                            <strong><?= e((string) $selectedCourse['title_ar']) ?></strong>
                            <span dir="ltr">/<?= e((string) $selectedCourse['slug']) ?></span>
                        </p>
                        <div class="field-nv">
                            <label for="seo-course-title-input"><?= e(__('admin.seo.override_title')) ?></label>
                            <input type="text" id="seo-course-title-input" name="title"
                                   value="<?= e((string) $override['title']) ?>" maxlength="120"
                                   placeholder="<?= e((string) $selectedCourse['title_ar']) ?>">
                            <p class="admin-create-hint"><?= e(__('admin.seo.override_title_hint')) ?></p>
                        </div>
                        <div class="field-nv">
                            <label for="seo-course-description"><?= e(__('admin.seo.override_description')) ?></label>
                            <textarea id="seo-course-description" name="description" rows="3" maxlength="320"
                                      placeholder="<?= e(__('admin.seo.override_description_hint')) ?>"><?= e((string) $override['description']) ?></textarea>
                            <p class="admin-create-hint"><?= e(__('admin.seo.override_description_hint')) ?></p>
                        </div>
                        <div class="field-nv">
                            <input type="hidden" name="noindex" value="0">
                            <label class="admin-seo-check">
                                <input type="checkbox" name="noindex" value="1" <?= $override['noindex'] ? 'checked' : '' ?>>
                                <span><?= e(__('admin.seo.course_noindex')) ?></span>
                            </label>
                            <p class="admin-create-hint"><?= e(__('admin.seo.course_noindex_hint')) ?></p>
                        </div>
                        <button class="btn btn-nv" type="submit"><?= e(__('admin.seo.save')) ?></button>
                    </form>
                <?php endif; ?>
            </section>
        </div>
    </div>
</section>
