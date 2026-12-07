<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, status: string, level: string, page: int} $query */
/** @var array<int, array{value: string, label: string}> $statuses */
/** @var array<int, array{value: string, label: string}> $levels */
/** @var array<int, array{id: int, slug: string, title: string}> $categories */
/** @var string $summary */
/** @var bool $canManagePaths */

$hasRows = $items !== [];
$baseUrl = url('admin/learning-paths');
?>
<section class="account-page admin-paths-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'paths';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.paths.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.paths.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.paths.lead')) ?></p>
            </div>
            <div class="account-actions">
                <?php if ($canManagePaths): ?>
                    <button class="btn btn-nv"
                            type="button"
                            id="admin-path-create-open"
                            data-action="open-create">
                        <?= icon('route', 'btn-icon') ?><?= e(__('admin.paths.create.open')) ?>
                    </button>
                <?php endif; ?>
            </div>
        </header>

        <div class="admin-paths"
             id="admin-paths"
             data-endpoint="<?= e(url('admin/learning-paths/data')) ?>"
             data-detail-base="<?= e(url('admin/learning-paths')) ?>"
             data-base-url="<?= e($baseUrl) ?>"
             data-content-base="<?= e(url('admin/learning-paths')) ?>"
             data-can-manage="<?= $canManagePaths ? '1' : '0' ?>"
             data-page="<?= (int) $pagination['page'] ?>"
             data-pages="<?= (int) $pagination['pages'] ?>"
             data-label-saving="<?= e(__('admin.paths.detail.saving')) ?>"
             data-label-loading="<?= e(__('admin.paths.detail.loading')) ?>"
             data-label-error="<?= e(__('admin.paths.error_lead')) ?>"
             data-label-uncertain="<?= e(__('admin.paths.actions.result_uncertain')) ?>"
             data-label-edit-title="<?= e(__('admin.paths.edit.title')) ?>"
             data-label-create-title="<?= e(__('admin.paths.create.title')) ?>"
             data-label-edit-submit="<?= e(__('admin.paths.detail.save')) ?>"
             data-label-create-submit="<?= e(__('admin.paths.create.submit')) ?>"
             data-label-image-none="<?= e(__('admin.paths.columns.no_image')) ?>"
             data-label-counts="<?= e(__('admin.paths.courses_count', ['published' => '{published}', 'total' => '{total}'])) ?>"
             data-label-page="<?= e(__('admin.paths.pagination.page')) ?>">

            <input type="hidden" id="admin-paths-csrf" name="_token" value="<?= e(csrf_token()) ?>">

            <div class="alert-nv admin-paths-flash" id="admin-paths-flash" role="status" hidden></div>

            <dialog class="admin-modal admin-path-dialog"
                    id="admin-path-dialog"
                    aria-labelledby="admin-path-dialog-title">
                <form class="admin-create-form admin-path-form"
                      id="admin-path-form"
                      method="post"
                      action="<?= e($baseUrl) ?>"
                      enctype="multipart/form-data"
                      novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="image_path" data-path-field="image_path" value="">
                    <input type="hidden" name="remove_image" data-path-field="remove_image" value="0">

                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-path-dialog-title" data-path-dialog-title>
                                <?= e(__('admin.paths.create.title')) ?>
                            </h2>
                            <p class="admin-modal-lead"><?= e(__('admin.paths.create.lead')) ?></p>
                        </div>
                        <button class="admin-modal-close"
                                type="button"
                                data-action="close-path"
                                aria-label="<?= e(__('admin.paths.create.close')) ?>">&times;</button>
                    </div>

                    <div class="admin-course-loading" id="admin-path-loading" role="status" hidden>
                        <span class="admin-spinner" aria-hidden="true"></span>
                        <span><?= e(__('admin.paths.detail.loading')) ?></span>
                    </div>

                    <div class="alert-nv" data-path-feedback role="alert" hidden></div>

                    <fieldset class="admin-course-fields" id="admin-path-fields">
                        <legend class="visually-hidden"><?= e(__('admin.paths.form.legend')) ?></legend>

                        <div class="admin-create-grid">
                            <div class="field-nv">
                                <label for="admin-path-title-ar"><?= e(__('admin.paths.form.title_ar')) ?></label>
                                <input type="text" id="admin-path-title-ar" name="title_ar"
                                       data-path-field="title_ar" maxlength="160" required>
                                <p class="field-error" data-error-for="title_ar" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-path-title-en">
                                    <?= e(__('admin.paths.form.title_en')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="text" id="admin-path-title-en" name="title_en"
                                       data-path-field="title_en" maxlength="160" dir="ltr">
                                <p class="field-error" data-error-for="title_en" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-path-slug"><?= e(__('admin.paths.form.slug')) ?></label>
                                <input type="text" id="admin-path-slug" name="slug"
                                       data-path-field="slug" maxlength="120" dir="ltr"
                                       spellcheck="false" autocomplete="off" placeholder="frontend-basics">
                                <p class="admin-create-hint"><?= e(__('admin.paths.form.slug_hint')) ?></p>
                                <p class="field-error" data-error-for="slug" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-path-level"><?= e(__('admin.paths.form.level')) ?></label>
                                <select id="admin-path-level" name="level" data-path-field="level">
                                    <?php foreach ($levels as $level): ?>
                                        <option value="<?= e($level['value']) ?>"><?= e($level['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="field-error" data-error-for="level" hidden></p>
                            </div>
                        </div>

                        <div class="admin-create-grid">
                            <div class="field-nv">
                                <label for="admin-path-summary-ar"><?= e(__('admin.paths.form.summary_ar')) ?></label>
                                <input type="text" id="admin-path-summary-ar" name="summary_ar"
                                       data-path-field="summary_ar" maxlength="300">
                                <p class="field-error" data-error-for="summary_ar" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-path-summary-en">
                                    <?= e(__('admin.paths.form.summary_en')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="text" id="admin-path-summary-en" name="summary_en"
                                       data-path-field="summary_en" maxlength="300" dir="ltr">
                                <p class="field-error" data-error-for="summary_en" hidden></p>
                            </div>
                        </div>

                        <div class="field-nv">
                            <label for="admin-path-description-ar"><?= e(__('admin.paths.form.description_ar')) ?></label>
                            <textarea id="admin-path-description-ar" name="description_ar"
                                      data-path-field="description_ar" rows="4" maxlength="5000"></textarea>
                            <p class="field-error" data-error-for="description_ar" hidden></p>
                        </div>

                        <div class="field-nv">
                            <label for="admin-path-description-en">
                                <?= e(__('admin.paths.form.description_en')) ?>
                                <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                            </label>
                            <textarea id="admin-path-description-en" name="description_en"
                                      data-path-field="description_en" rows="4" maxlength="5000" dir="ltr"></textarea>
                            <p class="field-error" data-error-for="description_en" hidden></p>
                        </div>

                        <div class="admin-create-grid admin-course-grid-3">
                            <div class="field-nv">
                                <label for="admin-path-category"><?= e(__('admin.paths.form.category')) ?></label>
                                <select id="admin-path-category" name="category_id" data-path-field="category_id">
                                    <option value=""><?= e(__('admin.paths.form.category_none')) ?></option>
                                    <?php foreach ($categories as $category): ?>
                                        <option value="<?= (int) $category['id'] ?>"><?= e((string) $category['title']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="field-error" data-error-for="category_id" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-path-duration">
                                    <?= e(__('admin.paths.form.estimated_duration')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="text" id="admin-path-duration" name="estimated_duration"
                                       data-path-field="estimated_duration" maxlength="60"
                                       placeholder="<?= e(__('admin.paths.form.estimated_placeholder')) ?>">
                                <p class="admin-create-hint"><?= e(__('admin.paths.form.estimated_hint')) ?></p>
                                <p class="field-error" data-error-for="estimated_duration" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-path-sort"><?= e(__('admin.paths.form.sort_order')) ?></label>
                                <input type="number" id="admin-path-sort" name="sort_order"
                                       data-path-field="sort_order" min="0" step="1" value="0" inputmode="numeric">
                                <p class="admin-create-hint"><?= e(__('admin.paths.form.sort_order_hint')) ?></p>
                                <p class="field-error" data-error-for="sort_order" hidden></p>
                            </div>
                        </div>

                        <div class="admin-create-grid">
                            <div class="field-nv">
                                <label for="admin-path-status"><?= e(__('admin.paths.form.status')) ?></label>
                                <select id="admin-path-status" name="status" data-path-field="status">
                                    <?php foreach ($statuses as $status): ?>
                                        <option value="<?= e($status['value']) ?>"><?= e($status['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="admin-create-hint"><?= e(__('admin.paths.form.status_hint')) ?></p>
                                <p class="field-error" data-error-for="status" hidden></p>
                            </div>
                            <div class="field-nv admin-path-cover">
                                <label for="admin-path-image"><?= e(__('admin.paths.form.image')) ?></label>
                                <input type="file" id="admin-path-image" name="image"
                                       accept="image/jpeg,image/png,image/webp" data-path-field="image">
                                <p class="admin-create-hint"><?= e(__('admin.paths.form.image_hint')) ?></p>
                                <p class="field-error" data-error-for="image" hidden></p>
                            </div>
                        </div>

                        <div class="admin-path-preview" data-path-preview-wrap hidden>
                            <img data-path-preview alt="" width="240" height="135">
                            <button class="btn btn-ghost admin-path-remove-image"
                                    type="button" data-action="remove-image">
                                <?= e(__('admin.paths.form.remove_image')) ?>
                            </button>
                        </div>
                    </fieldset>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv" type="submit" data-role="path-submit">
                            <?= e(__('admin.paths.create.submit')) ?>
                        </button>
                        <button class="btn btn-ghost" type="button" data-action="close-path">
                            <?= e(__('admin.paths.create.close')) ?>
                        </button>
                    </div>
                </form>
            </dialog>

            <div class="admin-users-list" id="admin-paths-list">
                <form class="admin-filters"
                      id="admin-paths-filters"
                      method="get"
                      action="<?= e($baseUrl) ?>"
                      role="search"
                      aria-label="<?= e(__('admin.paths.filters.label')) ?>">
                    <div class="field-nv admin-filter-search">
                        <label for="admin-paths-q"><?= e(__('admin.paths.filters.search')) ?></label>
                        <input type="search" id="admin-paths-q" name="q" value="<?= e($query['q']) ?>"
                               maxlength="100" autocomplete="off" spellcheck="false"
                               placeholder="<?= e(__('admin.paths.filters.search_placeholder')) ?>">
                    </div>
                    <div class="field-nv">
                        <label for="admin-paths-status"><?= e(__('admin.paths.filters.status')) ?></label>
                        <select id="admin-paths-status" name="status">
                            <option value=""><?= e(__('admin.paths.filters.all_statuses')) ?></option>
                            <?php foreach ($statuses as $status): ?>
                                <option value="<?= e($status['value']) ?>"<?= $query['status'] === $status['value'] ? ' selected' : '' ?>>
                                    <?= e($status['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field-nv">
                        <label for="admin-paths-level"><?= e(__('admin.paths.filters.level')) ?></label>
                        <select id="admin-paths-level" name="level">
                            <option value=""><?= e(__('admin.paths.filters.all_levels')) ?></option>
                            <?php foreach ($levels as $level): ?>
                                <option value="<?= e($level['value']) ?>"<?= $query['level'] === $level['value'] ? ' selected' : '' ?>>
                                    <?= e($level['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="admin-filter-actions">
                        <button class="btn btn-nv" type="submit"><?= e(__('admin.paths.filters.apply')) ?></button>
                        <a class="btn btn-ghost" id="admin-paths-clear" href="<?= e($baseUrl) ?>">
                            <?= e(__('admin.paths.filters.clear')) ?>
                        </a>
                    </div>
                </form>

                <div class="admin-results" id="admin-paths-results" aria-busy="false" aria-live="polite">
                    <div class="admin-results-bar">
                        <p class="admin-summary" id="admin-paths-summary"><?= e($summary) ?></p>
                        <span class="admin-loading" id="admin-paths-loading" hidden>
                            <span class="admin-spinner" aria-hidden="true"></span>
                            <span><?= e(__('admin.paths.loading')) ?></span>
                        </span>
                    </div>

                    <div class="admin-state admin-state-error" id="admin-paths-error" role="alert" hidden>
                        <div>
                            <strong><?= e(__('admin.paths.error_title')) ?></strong>
                            <p id="admin-paths-error-message"><?= e(__('admin.paths.error_lead')) ?></p>
                        </div>
                        <button class="btn btn-ghost" type="button" id="admin-paths-retry">
                            <?= e(__('admin.paths.retry')) ?>
                        </button>
                    </div>

                    <div class="admin-state admin-state-empty" id="admin-paths-empty" <?= $hasRows ? 'hidden' : '' ?>>
                        <?= icon('route', 'admin-state-icon') ?>
                        <strong><?= e(__('admin.paths.empty_title')) ?></strong>
                        <p><?= e(__('admin.paths.empty_lead')) ?></p>
                    </div>

                    <div class="admin-table-wrap" id="admin-paths-table-wrap" <?= $hasRows ? '' : 'hidden' ?>>
                        <table class="admin-table admin-paths-table">
                            <caption class="visually-hidden"><?= e(__('admin.paths.table_caption')) ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('admin.paths.columns.image')) ?></th>
                                    <th scope="col"><?= e(__('admin.paths.columns.path')) ?></th>
                                    <th scope="col"><?= e(__('admin.paths.columns.level')) ?></th>
                                    <th scope="col"><?= e(__('admin.paths.columns.category')) ?></th>
                                    <th scope="col"><?= e(__('admin.paths.columns.courses')) ?></th>
                                    <th scope="col"><?= e(__('admin.paths.columns.status')) ?></th>
                                    <?php if ($canManagePaths): ?>
                                        <th scope="col"><?= e(__('admin.paths.columns.actions')) ?></th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody id="admin-paths-rows">
                                <?php foreach ($items as $path): ?>
                                    <tr class="admin-path-row" data-path-id="<?= (int) $path['id'] ?>">
                                        <td data-label="<?= e(__('admin.paths.columns.image')) ?>">
                                            <span class="admin-course-thumb<?= $path['image_url'] === '' ? ' is-empty' : '' ?>" data-field="thumb">
                                                <?php if ($path['image_url'] !== ''): ?>
                                                    <img data-field="image" src="<?= e((string) $path['image_url']) ?>" alt="" width="96" height="54">
                                                <?php else: ?>
                                                    <?= icon('route', 'admin-course-thumb-icon') ?>
                                                <?php endif; ?>
                                            </span>
                                        </td>
                                        <td data-label="<?= e(__('admin.paths.columns.path')) ?>">
                                            <strong class="admin-course-name" data-field="title"><?= e((string) $path['title']) ?></strong>
                                            <span class="admin-course-slug" dir="ltr" data-field="slug"><?= e((string) $path['slug']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.paths.columns.level')) ?>">
                                            <span data-field="level"><?= e((string) $path['level_label']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.paths.columns.category')) ?>">
                                            <span data-field="category"><?= e((string) $path['category_title']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.paths.columns.courses')) ?>">
                                            <span class="admin-path-counts" data-field="courses">
                                                <?= e(__('admin.paths.courses_count', [
                                                    'published' => (int) $path['published_courses_count'],
                                                    'total'     => (int) $path['courses_count'],
                                                ])) ?>
                                            </span>
                                        </td>
                                        <td data-label="<?= e(__('admin.paths.columns.status')) ?>">
                                            <span class="badge-nv<?= $path['status_tone'] !== '' ? ' ' . e((string) $path['status_tone']) : '' ?>" data-field="status"><?= e((string) $path['status_label']) ?></span>
                                        </td>
                                        <?php if ($canManagePaths): ?>
                                            <td data-label="<?= e(__('admin.paths.columns.actions')) ?>">
                                                <div class="admin-course-actions">
                                                    <a class="btn btn-ghost admin-course-action"
                                                       href="<?= e(url('admin/learning-paths/' . (int) $path['id'] . '/courses')) ?>">
                                                        <?= e(__('admin.paths.actions.courses')) ?>
                                                    </a>
                                                    <button class="btn btn-ghost admin-course-action"
                                                            type="button" data-action="edit"
                                                            data-path-id="<?= (int) $path['id'] ?>">
                                                        <?= e(__('admin.paths.actions.edit')) ?>
                                                    </button>
                                                    <button class="btn btn-ghost admin-course-action"
                                                            type="button" data-action="toggle-status"
                                                            data-path-id="<?= (int) $path['id'] ?>"
                                                            data-status="<?= e((string) $path['toggle_action']) ?>">
                                                        <?= e((string) $path['toggle_label']) ?>
                                                    </button>
                                                </div>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <nav class="admin-pagination" id="admin-paths-pagination"
                         aria-label="<?= e(__('admin.paths.pagination.label')) ?>"
                         <?= $pagination['pages'] > 1 ? '' : 'hidden' ?>>
                        <button class="admin-page-btn" type="button" id="admin-paths-prev"
                                <?= $pagination['page'] > 1 ? '' : 'disabled' ?>>
                            <?= e(__('admin.paths.pagination.prev')) ?>
                        </button>
                        <span class="admin-page-info" id="admin-paths-page-info">
                            <?= e(__('admin.paths.pagination.page', [
                                'page'  => $pagination['page'],
                                'pages' => max(1, $pagination['pages']),
                            ])) ?>
                        </span>
                        <button class="admin-page-btn" type="button" id="admin-paths-next"
                                <?= $pagination['page'] < $pagination['pages'] ? '' : 'disabled' ?>>
                            <?= e(__('admin.paths.pagination.next')) ?>
                        </button>
                    </nav>
                </div>
            </div>

            <template id="admin-paths-row-template">
                <tr class="admin-path-row">
                    <td data-label="<?= e(__('admin.paths.columns.image')) ?>">
                        <span class="admin-course-thumb" data-field="thumb">
                            <img data-field="image" alt="" width="96" height="54">
                            <?= icon('route', 'admin-course-thumb-icon') ?>
                        </span>
                    </td>
                    <td data-label="<?= e(__('admin.paths.columns.path')) ?>">
                        <strong class="admin-course-name" data-field="title"></strong>
                        <span class="admin-course-slug" dir="ltr" data-field="slug"></span>
                    </td>
                    <td data-label="<?= e(__('admin.paths.columns.level')) ?>"><span data-field="level"></span></td>
                    <td data-label="<?= e(__('admin.paths.columns.category')) ?>"><span data-field="category"></span></td>
                    <td data-label="<?= e(__('admin.paths.columns.courses')) ?>"><span class="admin-path-counts" data-field="courses"></span></td>
                    <td data-label="<?= e(__('admin.paths.columns.status')) ?>">
                        <span class="badge-nv" data-field="status"></span>
                    </td>
                    <?php if ($canManagePaths): ?>
                        <td data-label="<?= e(__('admin.paths.columns.actions')) ?>">
                            <div class="admin-course-actions">
                                <a class="btn btn-ghost admin-course-action" data-action="courses" href="#">
                                    <?= e(__('admin.paths.actions.courses')) ?>
                                </a>
                                <button class="btn btn-ghost admin-course-action" type="button" data-action="edit">
                                    <?= e(__('admin.paths.actions.edit')) ?>
                                </button>
                                <button class="btn btn-ghost admin-course-action" type="button" data-action="toggle-status"></button>
                            </div>
                        </td>
                    <?php endif; ?>
                </tr>
            </template>
        </div>
    </div>
</section>
