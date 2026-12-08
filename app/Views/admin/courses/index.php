<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, status: string, level: string, page: int} $query */
/** @var array<int, array{value: string, label: string}> $statuses */
/** @var array<int, array{value: string, label: string}> $levels */
/** @var array<int, array{id: int, slug: string, title: string}> $categories */
/** @var string $summary */
/** @var bool $canViewCourses */
/** @var bool $canManageCourses */

$hasRows = $items !== [];
$baseUrl = url('admin/courses');
?>
<section class="account-page admin-courses-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'courses';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.courses.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.courses.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.courses.lead')) ?></p>
            </div>
            <div class="account-actions">
                <?php if ($canManageCourses): ?>
                    <button class="btn btn-nv"
                            type="button"
                            id="admin-course-create-open"
                            data-action="open-create">
                        <?= icon('layers', 'btn-icon') ?><?= e(__('admin.courses.create.open')) ?>
                    </button>
                <?php endif; ?>
                <a class="btn btn-ghost" href="<?= e(url('admin')) ?>">
                    <?= icon('shield', 'btn-icon') ?><?= e(__('admin.nav.dashboard')) ?>
                </a>
            </div>
        </header>

        <div class="admin-courses"
             id="admin-courses"
             data-endpoint="<?= e(url('admin/courses/data')) ?>"
             data-detail-base="<?= e(url('admin/courses')) ?>"
             data-base-url="<?= e($baseUrl) ?>"
             data-content-base="<?= e(url('admin/courses')) ?>"
             data-can-manage="<?= $canManageCourses ? '1' : '0' ?>"
             data-page="<?= (int) $pagination['page'] ?>"
             data-pages="<?= (int) $pagination['pages'] ?>"
             data-label-saving="<?= e(__('admin.courses.detail.saving')) ?>"
             data-label-loading="<?= e(__('admin.courses.detail.loading')) ?>"
             data-label-error="<?= e(__('admin.courses.error_lead')) ?>"
             data-label-uncertain="<?= e(__('admin.courses.actions.result_uncertain')) ?>"
             data-label-edit-title="<?= e(__('admin.courses.edit.title')) ?>"
             data-label-create-title="<?= e(__('admin.courses.create.title')) ?>"
             data-label-edit-submit="<?= e(__('admin.courses.detail.save')) ?>"
             data-label-create-submit="<?= e(__('admin.courses.create.submit')) ?>"
             data-label-image-none="<?= e(__('admin.courses.columns.no_image')) ?>"
             data-label-page="<?= e(__('admin.courses.pagination.page')) ?>">

            <input type="hidden"
                   id="admin-courses-csrf"
                   name="_token"
                   value="<?= e(csrf_token()) ?>">

            <div class="alert-nv admin-courses-flash"
                 id="admin-courses-flash"
                 role="status"
                 hidden></div>

            <dialog class="admin-modal admin-course-dialog"
                    id="admin-course-dialog"
                    aria-labelledby="admin-course-dialog-title">
                <form class="admin-create-form admin-course-form"
                      id="admin-course-form"
                      method="post"
                      action="<?= e($baseUrl) ?>"
                      novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-course-dialog-title" data-course-dialog-title>
                                <?= e(__('admin.courses.create.title')) ?>
                            </h2>
                            <p class="admin-modal-lead"><?= e(__('admin.courses.create.lead')) ?></p>
                        </div>
                        <button class="admin-modal-close"
                                type="button"
                                data-action="close-course"
                                aria-label="<?= e(__('admin.courses.create.close')) ?>">&times;</button>
                    </div>

                    <div class="admin-course-loading"
                         id="admin-course-loading"
                         role="status"
                         hidden>
                        <span class="admin-spinner" aria-hidden="true"></span>
                        <span><?= e(__('admin.courses.detail.loading')) ?></span>
                    </div>

                    <div class="alert-nv"
                         data-course-feedback
                         role="alert"
                         hidden></div>

                    <fieldset class="admin-course-fields" id="admin-course-fields">
                        <legend class="visually-hidden"><?= e(__('admin.courses.form.legend')) ?></legend>

                        <div class="admin-create-grid">
                            <div class="field-nv">
                                <label for="admin-course-title-ar"><?= e(__('admin.courses.form.title_ar')) ?></label>
                                <input type="text"
                                       id="admin-course-title-ar"
                                       name="title_ar"
                                       data-course-field="title_ar"
                                       maxlength="160"
                                       required>
                                <p class="field-error" data-error-for="title_ar" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-course-title-en">
                                    <?= e(__('admin.courses.form.title_en')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="text"
                                       id="admin-course-title-en"
                                       name="title_en"
                                       data-course-field="title_en"
                                       maxlength="160"
                                       dir="ltr">
                                <p class="field-error" data-error-for="title_en" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-course-slug"><?= e(__('admin.courses.form.slug')) ?></label>
                                <input type="text"
                                       id="admin-course-slug"
                                       name="slug"
                                       data-course-field="slug"
                                       maxlength="120"
                                       dir="ltr"
                                       spellcheck="false"
                                       autocomplete="off"
                                       placeholder="intro-to-web">
                                <p class="admin-create-hint"><?= e(__('admin.courses.form.slug_hint')) ?></p>
                                <p class="field-error" data-error-for="slug" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-course-level"><?= e(__('admin.courses.form.level')) ?></label>
                                <select id="admin-course-level" name="level" data-course-field="level">
                                    <?php foreach ($levels as $level): ?>
                                        <option value="<?= e($level['value']) ?>"><?= e($level['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="field-error" data-error-for="level" hidden></p>
                            </div>
                        </div>

                        <div class="admin-create-grid">
                            <div class="field-nv">
                                <label for="admin-course-summary-ar"><?= e(__('admin.courses.form.summary_ar')) ?></label>
                                <input type="text"
                                       id="admin-course-summary-ar"
                                       name="summary_ar"
                                       data-course-field="summary_ar"
                                       maxlength="300">
                                <p class="field-error" data-error-for="summary_ar" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-course-summary-en">
                                    <?= e(__('admin.courses.form.summary_en')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="text"
                                       id="admin-course-summary-en"
                                       name="summary_en"
                                       data-course-field="summary_en"
                                       maxlength="300"
                                       dir="ltr">
                                <p class="field-error" data-error-for="summary_en" hidden></p>
                            </div>
                        </div>

                        <div class="field-nv">
                            <label for="admin-course-description-ar"><?= e(__('admin.courses.form.description_ar')) ?></label>
                            <textarea id="admin-course-description-ar"
                                      name="description_ar"
                                      data-course-field="description_ar"
                                      rows="4"
                                      maxlength="5000"></textarea>
                            <p class="field-error" data-error-for="description_ar" hidden></p>
                        </div>

                        <div class="field-nv">
                            <label for="admin-course-description-en">
                                <?= e(__('admin.courses.form.description_en')) ?>
                                <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                            </label>
                            <textarea id="admin-course-description-en"
                                      name="description_en"
                                      data-course-field="description_en"
                                      rows="4"
                                      maxlength="5000"
                                      dir="ltr"></textarea>
                            <p class="field-error" data-error-for="description_en" hidden></p>
                        </div>

                        <div class="admin-create-grid admin-course-grid-3">
                            <div class="field-nv">
                                <label for="admin-course-duration">
                                    <?= e(__('admin.courses.form.duration')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="text"
                                       id="admin-course-duration"
                                       name="duration"
                                       data-course-field="duration"
                                       maxlength="60">
                                <p class="field-error" data-error-for="duration" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-course-price">
                                    <?= e(__('admin.courses.form.price')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="number"
                                       id="admin-course-price"
                                       name="price"
                                       data-course-field="price"
                                       min="0"
                                       step="0.01"
                                       inputmode="decimal">
                                <p class="field-error" data-error-for="price" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-course-discount">
                                    <?= e(__('admin.courses.form.discount_price')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="number"
                                       id="admin-course-discount"
                                       name="discount_price"
                                       data-course-field="discount_price"
                                       min="0"
                                       step="0.01"
                                       inputmode="decimal">
                                <p class="field-error" data-error-for="discount_price" hidden></p>
                            </div>
                            <?php if (\App\Services\CoursePricing::supportsDiscountDates()): ?>
                            <div class="field-nv">
                                <label for="admin-course-discount-start">
                                    <?= e(__('admin.courses.form.discount_starts_at')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="text"
                                       id="admin-course-discount-start"
                                       name="discount_starts_at"
                                       data-course-field="discount_starts_at"
                                       inputmode="numeric"
                                       maxlength="10"
                                       placeholder="dd/mm/yyyy"
                                       dir="ltr"
                                       autocomplete="off">
                                <p class="admin-create-hint"><?= e(__('admin.courses.form.discount_starts_at_hint')) ?></p>
                                <p class="field-error" data-error-for="discount_starts_at" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-course-discount-end">
                                    <?= e(__('admin.courses.form.discount_ends_at')) ?>
                                    <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                                </label>
                                <input type="text"
                                       id="admin-course-discount-end"
                                       name="discount_ends_at"
                                       data-course-field="discount_ends_at"
                                       inputmode="numeric"
                                       maxlength="10"
                                       placeholder="dd/mm/yyyy"
                                       dir="ltr"
                                       autocomplete="off">
                                <p class="admin-create-hint"><?= e(__('admin.courses.form.discount_ends_at_hint')) ?></p>
                                <p class="field-error" data-error-for="discount_ends_at" hidden></p>
                            </div>
                            <?php endif; ?>
                        </div>

                        <div class="admin-create-grid">
                            <div class="field-nv">
                                <label for="admin-course-status"><?= e(__('admin.courses.form.status')) ?></label>
                                <select id="admin-course-status" name="status" data-course-field="status">
                                    <?php foreach ($statuses as $status): ?>
                                        <option value="<?= e($status['value']) ?>"><?= e($status['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="field-error" data-error-for="status" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-course-instructor"><?= e(__('admin.courses.form.instructor')) ?></label>
                                <select id="admin-course-instructor" name="instructor_id" data-course-field="instructor_id">
                                    <option value=""><?= e(__('admin.courses.form.instructor_none')) ?></option>
                                    <?php foreach ($instructors as $instructor): ?>
                                        <option value="<?= (int) $instructor['id'] ?>"><?= e((string) $instructor['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="field-error" data-error-for="instructor_id" hidden></p>
                            </div>
                            <div class="field-nv">
                                <label for="admin-course-sort"><?= e(__('admin.courses.form.sort_order')) ?></label>
                                <input type="number"
                                       id="admin-course-sort"
                                       name="sort_order"
                                       data-course-field="sort_order"
                                       min="0"
                                       step="1"
                                       value="0"
                                       inputmode="numeric">
                                <p class="admin-create-hint"><?= e(__('admin.courses.form.sort_order_hint')) ?></p>
                                <p class="field-error" data-error-for="sort_order" hidden></p>
                            </div>
                        </div>

                        <div class="admin-course-free">
                            <label class="admin-check">
                                <input type="checkbox"
                                       name="is_free"
                                       value="1"
                                       data-course-field="is_free">
                                <span><?= e(__('admin.courses.form.is_free')) ?></span>
                            </label>
                            <span class="admin-create-hint"><?= e(__('admin.courses.form.is_free_hint')) ?></span>

                            <label class="admin-check">
                                <input type="checkbox"
                                       name="is_featured"
                                       value="1"
                                       data-course-field="is_featured">
                                <span><?= e(__('admin.courses.form.is_featured')) ?></span>
                            </label>
                            <span class="admin-create-hint"><?= e(__('admin.courses.form.is_featured_hint')) ?></span>
                        </div>

                        <div class="field-nv">
                            <label for="admin-course-categories"><?= e(__('admin.courses.form.categories')) ?></label>
                            <select id="admin-course-categories"
                                    name="category_ids[]"
                                    data-course-field="category_ids"
                                    multiple
                                    size="<?= max(4, min(8, count($categories))) ?>">
                                <?php foreach ($categories as $category): ?>
                                    <option value="<?= (int) $category['id'] ?>"><?= e((string) $category['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="admin-create-hint"><?= e(__('admin.courses.form.categories_hint')) ?></p>
                            <p class="field-error" data-error-for="category_ids" hidden></p>
                        </div>

                        <div class="field-nv admin-course-cover">
                            <label for="admin-course-cover"><?= e(__('admin.courses.form.cover')) ?></label>
                            <input type="file"
                                   id="admin-course-cover"
                                   name="cover"
                                   accept="image/jpeg,image/png,image/webp"
                                   data-course-field="cover">
                            <p class="admin-create-hint"><?= e(__('admin.courses.form.cover_hint')) ?></p>
                            <p class="field-error" data-error-for="cover" hidden></p>

                            <input type="hidden" name="cover_path" data-course-field="cover_path" value="">
                            <input type="hidden" name="image_url" data-course-field="image_url" value="">
                        </div>

                        <div class="admin-course-image-preview" data-image-preview-wrap hidden>
                            <img data-image-preview alt="" width="240" height="135">
                        </div>
                    </fieldset>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv"
                                type="submit"
                                data-role="course-submit">
                            <?= e(__('admin.courses.create.submit')) ?>
                        </button>
                        <button class="btn btn-ghost"
                                type="button"
                                data-action="close-course">
                            <?= e(__('admin.courses.create.close')) ?>
                        </button>
                    </div>
                </form>
            </dialog>

            <div class="admin-users-list" id="admin-courses-list">
                <form class="admin-filters"
                      id="admin-courses-filters"
                      method="get"
                      action="<?= e($baseUrl) ?>"
                      role="search"
                      aria-label="<?= e(__('admin.courses.filters.label')) ?>">
                    <div class="field-nv admin-filter-search">
                        <label for="admin-courses-q"><?= e(__('admin.courses.filters.search')) ?></label>
                        <input type="search"
                               id="admin-courses-q"
                               name="q"
                               value="<?= e($query['q']) ?>"
                               maxlength="100"
                               autocomplete="off"
                               spellcheck="false"
                               placeholder="<?= e(__('admin.courses.filters.search_placeholder')) ?>">
                    </div>

                    <div class="field-nv">
                        <label for="admin-courses-status"><?= e(__('admin.courses.filters.status')) ?></label>
                        <select id="admin-courses-status" name="status">
                            <option value=""><?= e(__('admin.courses.filters.all_statuses')) ?></option>
                            <?php foreach ($statuses as $status): ?>
                                <option value="<?= e($status['value']) ?>"<?= $query['status'] === $status['value'] ? ' selected' : '' ?>>
                                    <?= e($status['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field-nv">
                        <label for="admin-courses-level"><?= e(__('admin.courses.filters.level')) ?></label>
                        <select id="admin-courses-level" name="level">
                            <option value=""><?= e(__('admin.courses.filters.all_levels')) ?></option>
                            <?php foreach ($levels as $level): ?>
                                <option value="<?= e($level['value']) ?>"<?= $query['level'] === $level['value'] ? ' selected' : '' ?>>
                                    <?= e($level['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="admin-filter-actions">
                        <button class="btn btn-nv" type="submit"><?= e(__('admin.courses.filters.apply')) ?></button>
                        <a class="btn btn-ghost" id="admin-courses-clear" href="<?= e($baseUrl) ?>">
                            <?= e(__('admin.courses.filters.clear')) ?>
                        </a>
                    </div>
                </form>

                <div class="admin-results"
                     id="admin-courses-results"
                     aria-busy="false"
                     aria-live="polite">
                    <div class="admin-results-bar">
                        <p class="admin-summary" id="admin-courses-summary"><?= e($summary) ?></p>
                        <span class="admin-loading" id="admin-courses-loading" hidden>
                            <span class="admin-spinner" aria-hidden="true"></span>
                            <span><?= e(__('admin.courses.loading')) ?></span>
                        </span>
                    </div>

                    <div class="admin-state admin-state-error" id="admin-courses-error" role="alert" hidden>
                        <div>
                            <strong><?= e(__('admin.courses.error_title')) ?></strong>
                            <p id="admin-courses-error-message"><?= e(__('admin.courses.error_lead')) ?></p>
                        </div>
                        <button class="btn btn-ghost" type="button" id="admin-courses-retry">
                            <?= e(__('admin.courses.retry')) ?>
                        </button>
                    </div>

                    <div class="admin-state admin-state-empty" id="admin-courses-empty" <?= $hasRows ? 'hidden' : '' ?>>
                        <?= icon('layers', 'admin-state-icon') ?>
                        <strong><?= e(__('admin.courses.empty_title')) ?></strong>
                        <p><?= e(__('admin.courses.empty_lead')) ?></p>
                    </div>

                    <div class="admin-table-wrap" id="admin-courses-table-wrap" <?= $hasRows ? '' : 'hidden' ?>>
                        <table class="admin-table admin-courses-table">
                            <caption class="visually-hidden"><?= e(__('admin.courses.table_caption')) ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('admin.courses.columns.image')) ?></th>
                                    <th scope="col"><?= e(__('admin.courses.columns.course')) ?></th>
                                    <th scope="col"><?= e(__('admin.courses.columns.level')) ?></th>
                                    <th scope="col"><?= e(__('admin.courses.columns.instructor')) ?></th>
                                    <th scope="col"><?= e(__('admin.courses.columns.duration')) ?></th>
                                    <th scope="col"><?= e(__('admin.courses.columns.price')) ?></th>
                                    <th scope="col"><?= e(__('admin.courses.columns.status')) ?></th>
                                    <?php if ($canManageCourses): ?>
                                        <th scope="col"><?= e(__('admin.courses.columns.actions')) ?></th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody id="admin-courses-rows">
                                <?php foreach ($items as $course): ?>
                                    <tr class="admin-course-row" data-course-id="<?= (int) $course['id'] ?>">
                                        <td data-label="<?= e(__('admin.courses.columns.image')) ?>">
                                            <span class="admin-course-thumb<?= $course['cover_url'] === '' ? ' is-empty' : '' ?>" data-field="thumb">
                                                <?php if ($course['cover_url'] !== ''): ?>
                                                    <img data-field="image" src="<?= e((string) $course['cover_url']) ?>" alt="" width="96" height="54">
                                                <?php else: ?>
                                                    <?= icon('layers', 'admin-course-thumb-icon') ?>
                                                <?php endif; ?>
                                            </span>
                                        </td>
                                        <td data-label="<?= e(__('admin.courses.columns.course')) ?>">
                                            <strong class="admin-course-name" data-field="title"><?= e((string) $course['title']) ?></strong>
                                            <span class="admin-course-slug" dir="ltr" data-field="slug"><?= e((string) $course['slug']) ?></span>
                                            <span class="admin-course-categories" data-field="categories"<?= $course['categories'] === [] ? ' hidden' : '' ?>>
                                                <?php
                                                $categoryTitles = array_map(
                                                    static fn (array $category): string => (string) $category['title'],
                                                    $course['categories']
                                                );
                                                ?>
                                                <?= e(implode(' · ', $categoryTitles)) ?>
                                            </span>
                                        </td>
                                        <td data-label="<?= e(__('admin.courses.columns.level')) ?>">
                                            <span data-field="level"><?= e((string) $course['level_label']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.courses.columns.instructor')) ?>">
                                            <span data-field="instructor"><?= e((string) $course['instructor_name']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.courses.columns.duration')) ?>">
                                            <span data-field="duration"><?= e((string) $course['duration']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.courses.columns.price')) ?>">
                                            <span class="admin-course-price">
                                                <span class="admin-course-price-final" data-field="price"><?= e((string) $course['price_display']) ?></span>
                                                <s class="admin-course-price-old" data-field="price-original"<?= $course['has_discount'] ? '' : ' hidden' ?>><?= e((string) $course['price_original']) ?></s>
                                            </span>
                                        </td>
                                        <td data-label="<?= e(__('admin.courses.columns.status')) ?>">
                                            <span class="badge-nv<?= $course['status_tone'] !== '' ? ' ' . e((string) $course['status_tone']) : '' ?>" data-field="status"><?= e((string) $course['status_label']) ?></span>
                                            <?php if ($course['is_featured']): ?>
                                                <span class="badge-nv warn"><?= e(__('admin.courses.featured')) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <?php if ($canManageCourses): ?>
                                            <td data-label="<?= e(__('admin.courses.columns.actions')) ?>">
                                                <div class="admin-course-actions">
                                                    <a class="btn btn-ghost admin-course-action"
                                                       href="<?= e(url('admin/courses/' . (int) $course['id'] . '/content')) ?>">
                                                        <?= e(__('admin.courses.actions.content')) ?>
                                                    </a>
                                                    <button class="btn btn-ghost admin-course-action"
                                                            type="button"
                                                            data-action="edit"
                                                            data-course-id="<?= (int) $course['id'] ?>">
                                                        <?= e(__('admin.courses.actions.edit')) ?>
                                                    </button>
                                                    <button class="btn btn-ghost admin-course-action"
                                                            type="button"
                                                            data-action="toggle-status"
                                                            data-course-id="<?= (int) $course['id'] ?>"
                                                            data-status="<?= e((string) $course['toggle_action']) ?>">
                                                        <?= e((string) $course['toggle_label']) ?>
                                                    </button>
                                                </div>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <nav class="admin-pagination"
                         id="admin-courses-pagination"
                         aria-label="<?= e(__('admin.courses.pagination.label')) ?>"
                         <?= $pagination['pages'] > 1 ? '' : 'hidden' ?>>
                        <button class="admin-page-btn"
                                type="button"
                                id="admin-courses-prev"
                                <?= $pagination['page'] > 1 ? '' : 'disabled' ?>>
                            <?= e(__('admin.courses.pagination.prev')) ?>
                        </button>
                        <span class="admin-page-info" id="admin-courses-page-info">
                            <?= e(__('admin.courses.pagination.page', [
                                'page'  => $pagination['page'],
                                'pages' => max(1, $pagination['pages']),
                            ])) ?>
                        </span>
                        <button class="admin-page-btn"
                                type="button"
                                id="admin-courses-next"
                                <?= $pagination['page'] < $pagination['pages'] ? '' : 'disabled' ?>>
                            <?= e(__('admin.courses.pagination.next')) ?>
                        </button>
                    </nav>
                </div>
            </div>

            <template id="admin-courses-row-template">
                <tr class="admin-course-row">
                    <td data-label="<?= e(__('admin.courses.columns.image')) ?>">
                        <span class="admin-course-thumb" data-field="thumb">
                            <img data-field="image" alt="" width="96" height="54">
                            <?= icon('layers', 'admin-course-thumb-icon') ?>
                        </span>
                    </td>
                    <td data-label="<?= e(__('admin.courses.columns.course')) ?>">
                        <strong class="admin-course-name" data-field="title"></strong>
                        <span class="admin-course-slug" dir="ltr" data-field="slug"></span>
                        <span class="admin-course-categories" data-field="categories" hidden></span>
                    </td>
                    <td data-label="<?= e(__('admin.courses.columns.level')) ?>">
                        <span data-field="level"></span>
                    </td>
                    <td data-label="<?= e(__('admin.courses.columns.instructor')) ?>">
                        <span data-field="instructor"></span>
                    </td>
                    <td data-label="<?= e(__('admin.courses.columns.duration')) ?>">
                        <span data-field="duration"></span>
                    </td>
                    <td data-label="<?= e(__('admin.courses.columns.price')) ?>">
                        <span class="admin-course-price">
                            <span class="admin-course-price-final" data-field="price"></span>
                            <s class="admin-course-price-old" data-field="price-original" hidden></s>
                        </span>
                    </td>
                    <td data-label="<?= e(__('admin.courses.columns.status')) ?>">
                        <span class="badge-nv" data-field="status"></span>
                    </td>
                    <?php if ($canManageCourses): ?>
                        <td data-label="<?= e(__('admin.courses.columns.actions')) ?>">
                            <div class="admin-course-actions">
                                <a class="btn btn-ghost admin-course-action" data-action="content" href="#">
                                    <?= e(__('admin.courses.actions.content')) ?>
                                </a>
                                <button class="btn btn-ghost admin-course-action"
                                        type="button"
                                        data-action="edit">
                                    <?= e(__('admin.courses.actions.edit')) ?>
                                </button>
                                <button class="btn btn-ghost admin-course-action"
                                        type="button"
                                        data-action="toggle-status">
                                </button>
                            </div>
                        </td>
                    <?php endif; ?>
                </tr>
            </template>
        </div>
    </div>
</section>
