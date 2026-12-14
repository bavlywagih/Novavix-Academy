<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, status: string} $query */
/** @var array<int, array<string, mixed>> $courses */
/** @var array<int, array<string, mixed>> $categories */

$hasRows = $items !== [];
$baseUrl = url('admin/coupons');
?>
<section class="account-page admin-coupons-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'coupons';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <div class="admin-coupons"
             id="admin-coupons"
             data-endpoint="<?= e($baseUrl) ?>"
             data-data-endpoint="<?= e(url('admin/coupons/data')) ?>"
             data-can-manage="1"
             data-label-saved="<?= e(__('admin.coupons.actions.updated')) ?>"
             data-label-created="<?= e(__('admin.coupons.actions.created')) ?>"
             data-label-toggled="<?= e(__('admin.coupons.actions.toggled')) ?>"
             data-label-no-change="<?= e(__('admin.coupons.actions.no_change')) ?>"
             data-label-error="<?= e(__('admin.coupons.errors.server')) ?>"
             data-label-uncertain="<?= e(__('admin.coupons.errors.uncertain')) ?>"
             data-label-history-empty="<?= e(__('admin.coupons.detail.no_history')) ?>"
             data-label-details-loading="<?= e(__('admin.coupons.detail.loading')) ?>"
             data-col-order="<?= e(__('admin.coupons.detail.order')) ?>"
             data-col-student="<?= e(__('admin.coupons.detail.student')) ?>"
             data-col-discount="<?= e(__('admin.coupons.detail.discount')) ?>"
             data-col-status="<?= e(__('admin.coupons.detail.status')) ?>"
             data-col-date="<?= e(__('admin.coupons.detail.date')) ?>"
             data-label-active="<?= e(__('admin.coupons.status.active')) ?>"
             data-label-inactive="<?= e(__('admin.coupons.status.inactive')) ?>"
             data-label-confirm="<?= e(__('admin.coupons.actions.confirm_toggle')) ?>">

            <header class="account-head admin-users-head">
                <div>
                    <span class="eyebrow"><?= e(__('admin.coupons.eyebrow')) ?></span>
                    <h1 class="section-title"><?= e(__('admin.coupons.title')) ?></h1>
                    <p class="section-lead"><?= e(__('admin.coupons.lead')) ?></p>
                </div>
                <div class="account-actions">
                    <button class="btn btn-nv" type="button" data-coupon-open="create">
                        <?= icon('award', 'btn-icon') ?><?= e(__('admin.coupons.actions.add')) ?>
                    </button>
                </div>
            </header>

            <input type="hidden" id="admin-coupons-csrf" name="_token" value="<?= e(csrf_token()) ?>">

            <div class="alert-nv admin-orders-flash" id="admin-coupons-flash" role="status" hidden></div>

            <div class="admin-users-list">
                <form class="admin-filters" method="get" action="<?= e($baseUrl) ?>" role="search"
                      aria-label="<?= e(__('admin.coupons.filters_label')) ?>">
                    <div class="field-nv admin-filter-search">
                        <label for="admin-coupons-q"><?= e(__('admin.coupons.filters.search')) ?></label>
                        <input type="search" id="admin-coupons-q" name="q"
                               value="<?= e($query['q']) ?>" maxlength="100"
                               autocomplete="off" spellcheck="false"
                               placeholder="<?= e(__('admin.coupons.filters.search_placeholder')) ?>">
                    </div>
                    <div class="field-nv">
                        <label for="admin-coupons-status"><?= e(__('admin.coupons.filters.status')) ?></label>
                        <select id="admin-coupons-status" name="status">
                            <option value=""><?= e(__('admin.coupons.filters.all_statuses')) ?></option>
                            <option value="active"<?= $query['status'] === 'active' ? ' selected' : '' ?>><?= e(__('admin.coupons.status.active')) ?></option>
                            <option value="inactive"<?= $query['status'] === 'inactive' ? ' selected' : '' ?>><?= e(__('admin.coupons.status.inactive')) ?></option>
                        </select>
                    </div>
                    <div class="admin-filter-actions">
                        <button class="btn btn-nv" type="submit"><?= e(__('admin.coupons.filters.apply')) ?></button>
                        <a class="btn btn-ghost" href="<?= e($baseUrl) ?>"><?= e(__('admin.coupons.filters.clear')) ?></a>
                    </div>
                </form>

                <?php if (!$hasRows): ?>
                    <div class="admin-state admin-state-empty">
                        <?= icon('award', 'admin-state-icon') ?>
                        <strong><?= e(__('admin.coupons.empty_title')) ?></strong>
                        <p><?= e(__('admin.coupons.empty_lead')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table admin-coupons-table">
                            <caption class="visually-hidden"><?= e(__('admin.coupons.table_caption')) ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('admin.coupons.columns.code')) ?></th>
                                    <th scope="col"><?= e(__('admin.coupons.columns.name')) ?></th>
                                    <th scope="col"><?= e(__('admin.coupons.columns.discount')) ?></th>
                                    <th scope="col"><?= e(__('admin.coupons.columns.uses')) ?></th>
                                    <th scope="col"><?= e(__('admin.coupons.columns.window')) ?></th>
                                    <th scope="col"><?= e(__('admin.coupons.columns.status')) ?></th>
                                    <th scope="col"><?= e(__('admin.coupons.columns.actions')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $coupon): ?>
                                    <tr data-coupon-id="<?= (int) $coupon['id'] ?>"
                                        data-coupon-active="<?= $coupon['is_active'] ? '1' : '0' ?>">
                                        <td data-label="<?= e(__('admin.coupons.columns.code')) ?>">
                                            <strong dir="ltr"><?= e((string) $coupon['code']) ?></strong>
                                        </td>
                                        <td data-label="<?= e(__('admin.coupons.columns.name')) ?>">
                                            <?= e((string) $coupon['name']) ?>
                                        </td>
                                        <td data-label="<?= e(__('admin.coupons.columns.discount')) ?>" dir="ltr">
                                            <?= e((string) $coupon['discount_label']) ?>
                                        </td>
                                        <td data-label="<?= e(__('admin.coupons.columns.uses')) ?>">
                                            <?= (int) $coupon['used_count'] ?>
                                            <?php if ((int) $coupon['reserved_count'] > 0): ?>
                                                <small>(+<?= (int) $coupon['reserved_count'] ?> <?= e(__('admin.coupons.reserved')) ?>)</small>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="<?= e(__('admin.coupons.columns.window')) ?>" dir="ltr">
                                            <?php if ((string) $coupon['starts_at'] === '' && (string) $coupon['ends_at'] === ''): ?>
                                                <?= e(__('admin.coupons.no_window')) ?>
                                            <?php else: ?>
                                                <?= e((string) $coupon['starts_at']) ?>
                                                <?= (string) $coupon['starts_at'] !== '' && (string) $coupon['ends_at'] !== '' ? ' – ' : '' ?>
                                                <?= e((string) $coupon['ends_at']) ?>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="<?= e(__('admin.coupons.columns.status')) ?>">
                                            <span class="badge-nv tone-<?= $coupon['is_active'] ? 'paid' : 'cancelled' ?>"
                                                  data-coupon-status>
                                                <?= e($coupon['is_active']
                                                    ? __('admin.coupons.status.active')
                                                    : __('admin.coupons.status.inactive')) ?>
                                            </span>
                                        </td>
                                        <td data-label="<?= e(__('admin.coupons.columns.actions')) ?>">
                                            <div class="admin-row-actions">
                                                <button class="btn btn-ghost btn-sm" type="button"
                                                        data-coupon-action="edit" data-id="<?= (int) $coupon['id'] ?>">
                                                    <?= e(__('admin.coupons.actions.edit')) ?>
                                                </button>
                                                <button class="btn btn-ghost btn-sm" type="button"
                                                        data-coupon-action="history" data-id="<?= (int) $coupon['id'] ?>">
                                                    <?= e(__('admin.coupons.actions.history')) ?>
                                                </button>
                                                <button class="btn btn-ghost btn-sm" type="button"
                                                        data-coupon-action="toggle" data-id="<?= (int) $coupon['id'] ?>">
                                                    <?= e($coupon['is_active']
                                                        ? __('admin.coupons.actions.deactivate')
                                                        : __('admin.coupons.actions.activate')) ?>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <dialog class="admin-modal" id="coupon-editor" aria-labelledby="coupon-editor-title">
            <form class="admin-create-form" id="coupon-form" method="post"
                  action="<?= e($baseUrl) ?>" data-coupon-form novalidate>
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="id" value="">

                <header class="admin-modal-head">
                    <h2 id="coupon-editor-title" data-coupon-title><?= e(__('admin.coupons.actions.add')) ?></h2>
                    <button class="btn btn-ghost btn-sm" type="button" data-coupon-close>
                        <?= e(__('admin.coupons.actions.close')) ?>
                    </button>
                </header>

                <p class="field-error" data-coupon-error hidden></p>

                <div class="admin-create-grid">
                    <div class="field-nv">
                        <label for="coupon-code"><?= e(__('admin.coupons.form.code')) ?></label>
                        <input id="coupon-code" name="code" type="text" maxlength="40" dir="ltr"
                               data-coupon-field="code" required>
                        <p class="admin-create-hint"><?= e(__('admin.coupons.form.code_hint')) ?></p>
                        <p class="field-error" data-error-for="code" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-name-ar"><?= e(__('admin.coupons.form.name_ar')) ?></label>
                        <input id="coupon-name-ar" name="name_ar" type="text" maxlength="160"
                               data-coupon-field="name_ar" required>
                        <p class="field-error" data-error-for="name_ar" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-type"><?= e(__('admin.coupons.form.discount_type')) ?></label>
                        <select id="coupon-type" name="discount_type" data-coupon-field="discount_type">
                            <option value="percent"><?= e(__('admin.coupons.form.percent')) ?></option>
                            <option value="fixed"><?= e(__('admin.coupons.form.fixed')) ?></option>
                        </select>
                        <p class="field-error" data-error-for="discount_type" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-value"><?= e(__('admin.coupons.form.discount_value')) ?></label>
                        <input id="coupon-value" name="discount_value" type="text" inputmode="decimal"
                               dir="ltr" maxlength="12" data-coupon-field="discount_value" required>
                        <p class="field-error" data-error-for="discount_value" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-min"><?= e(__('admin.coupons.form.min_order_amount')) ?></label>
                        <input id="coupon-min" name="min_order_amount" type="text" inputmode="decimal"
                               dir="ltr" maxlength="12" data-coupon-field="min_order_amount">
                        <p class="field-error" data-error-for="min_order_amount" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-starts"><?= e(__('admin.coupons.form.starts_at')) ?></label>
                        <input id="coupon-starts" name="starts_at" type="date" dir="ltr"
                               data-coupon-field="starts_at" data-date-field>
                        <p class="field-error" data-error-for="starts_at" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-ends"><?= e(__('admin.coupons.form.ends_at')) ?></label>
                        <input id="coupon-ends" name="ends_at" type="date" dir="ltr"
                               data-coupon-field="ends_at" data-date-field>
                        <p class="field-error" data-error-for="ends_at" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-max"><?= e(__('admin.coupons.form.max_uses')) ?></label>
                        <input id="coupon-max" name="max_uses" type="number" min="1" step="1"
                               dir="ltr" data-coupon-field="max_uses">
                        <p class="admin-create-hint"><?= e(__('admin.coupons.form.limit_hint')) ?></p>
                        <p class="field-error" data-error-for="max_uses" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-per-student"><?= e(__('admin.coupons.form.max_uses_per_student')) ?></label>
                        <input id="coupon-per-student" name="max_uses_per_student" type="number" min="1" step="1"
                               dir="ltr" data-coupon-field="max_uses_per_student">
                        <p class="field-error" data-error-for="max_uses_per_student" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-scope"><?= e(__('admin.coupons.form.scope')) ?></label>
                        <select id="coupon-scope" name="scope" data-coupon-field="scope">
                            <option value="all"><?= e(__('admin.coupons.form.scope_all')) ?></option>
                            <option value="courses"><?= e(__('admin.coupons.form.scope_courses')) ?></option>
                            <option value="categories"><?= e(__('admin.coupons.form.scope_categories')) ?></option>
                        </select>
                        <p class="field-error" data-error-for="scope" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="coupon-desc-ar"><?= e(__('admin.coupons.form.description_ar')) ?></label>
                        <textarea id="coupon-desc-ar" name="description_ar" rows="2" maxlength="300"
                                  data-coupon-field="description_ar"></textarea>
                    </div>
                </div>

                <fieldset class="admin-fieldset" data-scope-panel="courses" hidden>
                    <legend><?= e(__('admin.coupons.form.scope_courses_legend')) ?></legend>
                    <div class="admin-choice-grid">
                        <?php foreach ($courses as $course): ?>
                            <label class="admin-check">
                                <input type="checkbox" name="course_ids[]" value="<?= (int) $course['id'] ?>">
                                <span><?= e((string) $course['title']) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="field-error" data-error-for="course_ids" hidden></p>
                </fieldset>

                <fieldset class="admin-fieldset" data-scope-panel="categories" hidden>
                    <legend><?= e(__('admin.coupons.form.scope_categories_legend')) ?></legend>
                    <div class="admin-choice-grid">
                        <?php foreach ($categories as $category): ?>
                            <label class="admin-check">
                                <input type="checkbox" name="category_ids[]" value="<?= (int) $category['id'] ?>">
                                <span><?= e((string) $category['title']) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="field-error" data-error-for="category_ids" hidden></p>
                </fieldset>

                <label class="admin-check">
                    <input type="checkbox" name="is_active" value="1" data-coupon-field="is_active" checked>
                    <span><?= e(__('admin.coupons.form.is_active')) ?></span>
                </label>
                <p class="admin-create-hint"><?= e(__('admin.coupons.form.is_active_hint')) ?></p>

                <div class="admin-modal-actions">
                    <button class="btn btn-nv" type="submit" data-coupon-submit>
                        <?= e(__('admin.coupons.actions.save')) ?>
                    </button>
                    <button class="btn btn-ghost" type="button" data-coupon-close>
                        <?= e(__('admin.coupons.actions.close')) ?>
                    </button>
                </div>
            </form>
        </dialog>

        <dialog class="admin-modal" id="coupon-history" aria-labelledby="coupon-history-title">
            <div class="admin-create-form">
                <header class="admin-modal-head">
                    <h2 id="coupon-history-title"><?= e(__('admin.coupons.detail.title')) ?></h2>
                    <button class="btn btn-ghost btn-sm" type="button" data-coupon-close>
                        <?= e(__('admin.coupons.actions.close')) ?>
                    </button>
                </header>
                <div data-coupon-history-body>
                    <p><?= e(__('admin.coupons.detail.loading')) ?></p>
                </div>
            </div>
        </dialog>
    </div>
</section>
