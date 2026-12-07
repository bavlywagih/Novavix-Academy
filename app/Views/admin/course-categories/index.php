<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array<int, string> $iconOptions */
/** @var bool $canViewCourses */
/** @var bool $canManageCourses */

$hasRows = $items !== [];
$baseUrl = url('admin/course-categories');
?>
<section class="account-page admin-categories-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'categories';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.categories.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.categories.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.categories.lead')) ?></p>
            </div>
            <div class="account-actions">
                <?php if ($canManageCourses): ?>
                    <button class="btn btn-nv" type="button" id="admin-category-create-open" data-action="open-create">
                        <?= icon('target', 'btn-icon') ?><?= e(__('admin.categories.create.open')) ?>
                    </button>
                <?php endif; ?>
                <a class="btn btn-ghost" href="<?= e(url('admin/courses')) ?>">
                    <?= icon('layers', 'btn-icon') ?><?= e(__('admin.nav.courses')) ?>
                </a>
            </div>
        </header>

        <div class="admin-categories"
             id="admin-categories"
             data-endpoint="<?= e(url('admin/course-categories/data')) ?>"
             data-base-url="<?= e($baseUrl) ?>"
             data-can-manage="<?= $canManageCourses ? '1' : '0' ?>"
             data-label-saved="<?= e(__('admin.categories.actions.saved')) ?>"
             data-label-deleted="<?= e(__('admin.categories.actions.deleted')) ?>"
             data-label-error="<?= e(__('admin.categories.errors.server')) ?>"
             data-label-uncertain="<?= e(__('admin.categories.actions.result_uncertain')) ?>"
             data-label-delete-confirm="<?= e(__('admin.categories.delete_confirm')) ?>"
             data-label-active="<?= e(__('admin.categories.status.active')) ?>"
             data-label-inactive="<?= e(__('admin.categories.status.inactive')) ?>"
             data-label-count="<?= e(__('admin.categories.columns.count')) ?>"
             data-label-title="<?= e(__('admin.categories.columns.category')) ?>"
             data-label-slug="<?= e(__('admin.categories.columns.slug')) ?>"
             data-label-status="<?= e(__('admin.categories.columns.status')) ?>"
             data-label-sort="<?= e(__('admin.categories.columns.sort')) ?>"
             data-label-edit="<?= e(__('admin.categories.actions.edit')) ?>"
             data-label-delete="<?= e(__('admin.categories.actions.delete')) ?>"
             data-label-create-title="<?= e(__('admin.categories.create.title')) ?>"
             data-label-edit-title="<?= e(__('admin.categories.edit.title')) ?>"
             data-label-create-submit="<?= e(__('admin.categories.create.submit')) ?>"
             data-label-edit-submit="<?= e(__('admin.categories.edit.submit')) ?>"
             data-label-none="<?= e(__('admin.categories.empty_title')) ?>">

            <input type="hidden" id="admin-categories-csrf" name="_token" value="<?= e(csrf_token()) ?>">

            <div class="alert-nv admin-courses-flash" id="admin-categories-flash" role="status" hidden></div>

            <dialog class="admin-modal admin-course-dialog" id="admin-category-dialog" aria-labelledby="admin-category-dialog-title">
                <form class="admin-create-form" id="admin-category-form" method="post" action="<?= e($baseUrl) ?>" novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="id" value="">

                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-category-dialog-title" data-category-dialog-title>
                                <?= e(__('admin.categories.create.title')) ?>
                            </h2>
                            <p class="admin-modal-lead"><?= e(__('admin.categories.create.lead')) ?></p>
                        </div>
                        <button class="admin-modal-close" type="button" data-action="close-category"
                                aria-label="<?= e(__('admin.categories.create.close')) ?>">&times;</button>
                    </div>

                    <div class="alert-nv" data-category-feedback role="alert" hidden></div>

                    <fieldset class="admin-course-fields">
                        <legend class="visually-hidden"><?= e(__('admin.categories.form.legend')) ?></legend>

                        <div class="admin-create-grid">
                            <div class="field-nv">
                                <label for="admin-category-title-ar"><?= e(__('admin.categories.form.title_ar')) ?></label>
                                <input type="text" id="admin-category-title-ar" name="title_ar" data-category-field="title_ar"
                                       maxlength="<?= (int) \App\Services\AdminCourseCategories::MAX_TITLE_LENGTH ?>" required>
                                <p class="field-error" data-error-for="title_ar" hidden></p>
                            </div>

                            <div class="field-nv">
                                <label for="admin-category-title-en"><?= e(__('admin.categories.form.title_en')) ?></label>
                                <input type="text" id="admin-category-title-en" name="title_en" data-category-field="title_en"
                                       maxlength="<?= (int) \App\Services\AdminCourseCategories::MAX_TITLE_LENGTH ?>">
                                <p class="field-error" data-error-for="title_en" hidden></p>
                            </div>

                            <div class="field-nv">
                                <label for="admin-category-slug"><?= e(__('admin.categories.form.slug')) ?></label>
                                <input type="text" id="admin-category-slug" name="slug" data-category-field="slug"
                                       dir="ltr" maxlength="<?= (int) \App\Services\AdminCourseCategories::MAX_SLUG_LENGTH ?>"
                                       pattern="[a-z0-9]+(?:-[a-z0-9]+)*" required>
                                <p class="admin-create-hint"><?= e(__('admin.categories.form.slug_hint')) ?></p>
                                <p class="field-error" data-error-for="slug" hidden></p>
                            </div>

                            <div class="field-nv">
                                <label for="admin-category-icon"><?= e(__('admin.categories.form.icon')) ?></label>
                                <select id="admin-category-icon" name="icon" data-category-field="icon">
                                    <?php foreach ($iconOptions as $iconName): ?>
                                        <option value="<?= e($iconName) ?>"><?= e($iconName) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="field-error" data-error-for="icon" hidden></p>
                            </div>

                            <div class="field-nv">
                                <label for="admin-category-description-ar"><?= e(__('admin.categories.form.description_ar')) ?></label>
                                <input type="text" id="admin-category-description-ar" name="description_ar"
                                       data-category-field="description_ar"
                                       maxlength="<?= (int) \App\Services\AdminCourseCategories::MAX_DESCRIPTION_LENGTH ?>">
                                <p class="field-error" data-error-for="description_ar" hidden></p>
                            </div>

                            <div class="field-nv">
                                <label for="admin-category-description-en"><?= e(__('admin.categories.form.description_en')) ?></label>
                                <input type="text" id="admin-category-description-en" name="description_en"
                                       data-category-field="description_en"
                                       maxlength="<?= (int) \App\Services\AdminCourseCategories::MAX_DESCRIPTION_LENGTH ?>">
                                <p class="field-error" data-error-for="description_en" hidden></p>
                            </div>

                            <div class="field-nv">
                                <label for="admin-category-sort"><?= e(__('admin.categories.form.sort_order')) ?></label>
                                <input type="number" id="admin-category-sort" name="sort_order" data-category-field="sort_order"
                                       min="0" max="<?= (int) \App\Services\AdminCourseCategories::MAX_SORT_ORDER ?>" step="1">
                                <p class="admin-create-hint"><?= e(__('admin.categories.form.sort_order_hint')) ?></p>
                                <p class="field-error" data-error-for="sort_order" hidden></p>
                            </div>
                        </div>

                        <label class="check-nv admin-course-toggle">
                            <input type="checkbox" name="is_active" value="1" data-category-field="is_active" checked>
                            <span><?= e(__('admin.categories.form.is_active')) ?></span>
                        </label>
                    </fieldset>

                    <div class="admin-modal-actions">
                        <button class="btn btn-ghost" type="button" data-action="close-category"><?= e(__('admin.categories.create.close')) ?></button>
                        <button class="btn btn-nv" type="submit" data-category-submit>
                            <?= e(__('admin.categories.create.submit')) ?>
                        </button>
                    </div>
                </form>
            </dialog>

            <div class="admin-table-wrap" <?= $hasRows ? '' : 'hidden' ?> id="admin-categories-table-wrap">
                <table class="admin-table admin-courses-table">
                    <caption class="visually-hidden"><?= e(__('admin.categories.table_caption')) ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('admin.categories.columns.category')) ?></th>
                            <th scope="col"><?= e(__('admin.categories.columns.slug')) ?></th>
                            <th scope="col"><?= e(__('admin.categories.columns.count')) ?></th>
                            <th scope="col"><?= e(__('admin.categories.columns.status')) ?></th>
                            <th scope="col"><?= e(__('admin.categories.columns.sort')) ?></th>
                            <?php if ($canManageCourses): ?>
                                <th scope="col"><?= e(__('admin.categories.columns.actions')) ?></th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="admin-categories-rows">
                        <?php foreach ($items as $category): ?>
                            <tr class="admin-course-row" data-category-id="<?= (int) $category['id'] ?>"
                                data-title-ar="<?= e((string) $category['title_ar']) ?>"
                                data-title-en="<?= e((string) $category['title_en']) ?>"
                                data-slug="<?= e((string) $category['slug']) ?>"
                                data-description-ar="<?= e((string) $category['description_ar']) ?>"
                                data-description-en="<?= e((string) $category['description_en']) ?>"
                                data-icon="<?= e((string) $category['icon']) ?>"
                                data-sort-order="<?= (int) $category['sort_order'] ?>"
                                data-is-active="<?= $category['is_active'] ? '1' : '0' ?>">
                                <td data-label="<?= e(__('admin.categories.columns.category')) ?>">
                                    <span class="admin-category-name">
                                        <?= icon((string) $category['icon'], 'admin-category-icon') ?>
                                        <span>
                                            <strong data-field="title"><?= e((string) $category['title']) ?></strong>
                                            <?php if ($category['description'] !== ''): ?>
                                                <small data-field="description"><?= e((string) $category['description']) ?></small>
                                            <?php endif; ?>
                                        </span>
                                    </span>
                                </td>
                                <td data-label="<?= e(__('admin.categories.columns.slug')) ?>">
                                    <span class="admin-course-slug" dir="ltr" data-field="slug"><?= e((string) $category['slug']) ?></span>
                                </td>
                                <td data-label="<?= e(__('admin.categories.columns.count')) ?>">
                                    <span data-field="count"><?= (int) $category['courses_count'] ?></span>
                                </td>
                                <td data-label="<?= e(__('admin.categories.columns.status')) ?>">
                                    <span class="badge-nv <?= $category['is_active'] ? 'ok' : 'warn' ?>" data-field="status">
                                        <?= e($category['is_active'] ? __('admin.categories.status.active') : __('admin.categories.status.inactive')) ?>
                                    </span>
                                </td>
                                <td data-label="<?= e(__('admin.categories.columns.sort')) ?>">
                                    <span data-field="sort"><?= (int) $category['sort_order'] ?></span>
                                </td>
                                <?php if ($canManageCourses): ?>
                                    <td data-label="<?= e(__('admin.categories.columns.actions')) ?>">
                                        <div class="admin-course-actions">
                                            <button class="btn btn-ghost admin-course-action" type="button"
                                                    data-action="edit" data-category-id="<?= (int) $category['id'] ?>">
                                                <?= e(__('admin.categories.actions.edit')) ?>
                                            </button>
                                            <button class="btn btn-ghost admin-course-action" type="button"
                                                    data-action="delete" data-category-id="<?= (int) $category['id'] ?>">
                                                <?= e(__('admin.categories.actions.delete')) ?>
                                            </button>
                                        </div>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="catalog-empty" id="admin-categories-empty" <?= $hasRows ? 'hidden' : '' ?>>
                <h2><?= e(__('admin.categories.empty_title')) ?></h2>
                <p><?= e(__('admin.categories.empty_lead')) ?></p>
            </div>
        </div>
    </div>
</section>
