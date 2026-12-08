<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var bool $canManage */

$hasItems = $items !== [];
$baseUrl  = url('admin/payment-methods');
?>
<section class="account-page admin-payment-methods-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'payment-methods';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.payment_methods.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.payment_methods.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.payment_methods.lead')) ?></p>
            </div>
            <div class="account-actions">
                <?php if ($canManage): ?>
                    <button class="btn btn-nv" type="button" data-action="payment-method-create">
                        <?= icon('plus', 'btn-icon') ?><?= e(__('admin.payment_methods.add')) ?>
                    </button>
                <?php endif; ?>
            </div>
        </header>

        <div class="admin-payment-methods"
             id="admin-payment-methods"
             data-endpoint="<?= e(url('admin/payment-methods/data')) ?>"
             data-base="<?= e($baseUrl) ?>"
             data-can-manage="<?= $canManage ? '1' : '0' ?>"
             data-label-name="<?= e(__('admin.payment_methods.columns.name')) ?>"
             data-label-slug="<?= e(__('admin.payment_methods.columns.slug')) ?>"
             data-label-status="<?= e(__('admin.payment_methods.columns.status')) ?>"
             data-label-order="<?= e(__('admin.payment_methods.columns.order')) ?>"
             data-label-actions="<?= e(__('admin.payment_methods.columns.actions')) ?>"
             data-label-active="<?= e(__('admin.payment_methods.status.active')) ?>"
             data-label-inactive="<?= e(__('admin.payment_methods.status.inactive')) ?>"
             data-label-edit="<?= e(__('admin.payment_methods.actions.edit')) ?>"
             data-label-activate="<?= e(__('admin.payment_methods.actions.activate')) ?>"
             data-label-deactivate="<?= e(__('admin.payment_methods.actions.deactivate')) ?>"
             data-label-edit-title="<?= e(__('admin.payment_methods.actions.edit_title')) ?>"
             data-label-create-title="<?= e(__('admin.payment_methods.actions.create_title')) ?>"
             data-label-created="<?= e(__('admin.payment_methods.actions.created')) ?>"
             data-label-updated="<?= e(__('admin.payment_methods.actions.updated')) ?>"
             data-label-no-change="<?= e(__('admin.payment_methods.actions.no_change')) ?>"
             data-label-uncertain="<?= e(__('admin.payment_methods.actions.result_uncertain')) ?>"
             data-label-error="<?= e(__('admin.payment_methods.errors.server')) ?>"
             data-label-required="<?= e(__('admin.payment_methods.errors.required')) ?>"
             data-label-saving="<?= e(__('admin.payment_methods.actions.saving')) ?>"
             data-label-close="<?= e(__('admin.payment_methods.actions.close')) ?>">

            <input type="hidden" id="admin-payment-methods-csrf" name="_token" value="<?= e(csrf_token()) ?>">

            <div class="alert-nv admin-payment-methods-flash" id="admin-payment-methods-flash" role="status" hidden></div>

            <p class="admin-payment-methods-note"><?= icon('shield') ?> <?= e(__('admin.payment_methods.provider_note')) ?></p>

            <div class="admin-state admin-state-empty" id="admin-payment-methods-empty" <?= $hasItems ? 'hidden' : '' ?>>
                <?= icon('wallet', 'admin-state-icon') ?>
                <strong><?= e(__('admin.payment_methods.empty_title')) ?></strong>
                <p><?= e(__('admin.payment_methods.empty_lead')) ?></p>
            </div>

            <div class="admin-table-wrap" id="admin-payment-methods-table-wrap" <?= $hasItems ? '' : 'hidden' ?>>
                <table class="admin-table admin-payment-methods-table">
                    <caption class="visually-hidden"><?= e(__('admin.payment_methods.table_caption')) ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('admin.payment_methods.columns.name')) ?></th>
                            <th scope="col"><?= e(__('admin.payment_methods.columns.slug')) ?></th>
                            <th scope="col"><?= e(__('admin.payment_methods.columns.status')) ?></th>
                            <th scope="col"><?= e(__('admin.payment_methods.columns.order')) ?></th>
                            <th scope="col"><?= e(__('admin.payment_methods.columns.actions')) ?></th>
                        </tr>
                    </thead>
                    <tbody id="admin-payment-methods-rows">
                        <?php foreach ($items as $method): ?>
                            <?php $isActive = (bool) $method['is_active']; ?>
                            <tr class="admin-payment-method-row" data-method-id="<?= (int) $method['id'] ?>" data-active="<?= $isActive ? '1' : '0' ?>">
                                <td data-label="<?= e(__('admin.payment_methods.columns.name')) ?>">
                                    <strong><?= e((string) $method['name']) ?></strong>
                                    <?php if ((string) $method['name_en'] !== '' && (string) $method['name_en'] !== (string) $method['name']): ?>
                                        <small class="admin-payment-method-alt" dir="ltr"><?= e((string) $method['name_en']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td data-label="<?= e(__('admin.payment_methods.columns.slug')) ?>">
                                    <code class="admin-payment-method-slug" dir="ltr"><?= e((string) $method['slug']) ?></code>
                                </td>
                                <td data-label="<?= e(__('admin.payment_methods.columns.status')) ?>">
                                    <span class="badge-nv <?= $isActive ? 'ok' : 'warn' ?>" data-method-status>
                                        <?= e($isActive ? __('admin.payment_methods.status.active') : __('admin.payment_methods.status.inactive')) ?>
                                    </span>
                                </td>
                                <td data-label="<?= e(__('admin.payment_methods.columns.order')) ?>" dir="ltr">
                                    <?= (int) $method['sort_order'] ?>
                                </td>
                                <td data-label="<?= e(__('admin.payment_methods.columns.actions')) ?>">
                                    <?php if ($canManage): ?>
                                        <div class="admin-row-actions">
                                            <button class="btn btn-ghost btn-sm" type="button"
                                                    data-action="payment-method-edit" data-id="<?= (int) $method['id'] ?>">
                                                <?= e(__('admin.payment_methods.actions.edit')) ?>
                                            </button>
                                            <button class="btn btn-ghost btn-sm" type="button"
                                                    data-action="payment-method-toggle"
                                                    data-id="<?= (int) $method['id'] ?>"
                                                    data-active="<?= $isActive ? '0' : '1' ?>">
                                                <?= e($isActive ? __('admin.payment_methods.actions.deactivate') : __('admin.payment_methods.actions.activate')) ?>
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <dialog class="admin-modal admin-payment-method-dialog" id="admin-payment-method-dialog"
                    aria-labelledby="admin-payment-method-dialog-title">
                <form class="admin-payment-method-form" id="admin-payment-method-form" method="post" action="" novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="id" value="0" data-method-field="id">

                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-payment-method-dialog-title">
                                <?= e(__('admin.payment_methods.actions.create_title')) ?>
                            </h2>
                            <p class="admin-modal-lead"><?= e(__('admin.payment_methods.actions.dialog_lead')) ?></p>
                        </div>
                        <button class="admin-modal-close" type="button" data-action="payment-method-close"
                                aria-label="<?= e(__('admin.payment_methods.actions.close')) ?>">&times;</button>
                    </div>

                    <div class="alert-nv" data-method-feedback role="alert" hidden></div>

                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="pm-name-ar"><?= e(__('admin.payment_methods.form.name_ar')) ?></label>
                            <input type="text" id="pm-name-ar" name="name_ar" data-method-field="name_ar" maxlength="120" required>
                            <p class="field-error" data-error-for="name_ar" hidden></p>
                        </div>
                        <div class="field-nv">
                            <label for="pm-name-en">
                                <?= e(__('admin.payment_methods.form.name_en')) ?>
                                <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                            </label>
                            <input type="text" id="pm-name-en" name="name_en" data-method-field="name_en" maxlength="120" dir="ltr">
                            <p class="field-error" data-error-for="name_en" hidden></p>
                        </div>
                        <div class="field-nv">
                            <label for="pm-slug"><?= e(__('admin.payment_methods.form.slug')) ?></label>
                            <input type="text" id="pm-slug" name="slug" data-method-field="slug"
                                   maxlength="40" pattern="[a-z][a-z0-9-]{1,39}" dir="ltr" required>
                            <p class="admin-create-hint"><?= e(__('admin.payment_methods.form.slug_hint')) ?></p>
                            <p class="field-error" data-error-for="slug" hidden></p>
                        </div>
                        <div class="field-nv">
                            <label for="pm-sort"><?= e(__('admin.payment_methods.form.sort_order')) ?></label>
                            <input type="number" id="pm-sort" name="sort_order" data-method-field="sort_order"
                                   min="0" max="999999" step="1" value="0" inputmode="numeric">
                            <p class="admin-create-hint"><?= e(__('admin.payment_methods.form.sort_order_hint')) ?></p>
                            <p class="field-error" data-error-for="sort_order" hidden></p>
                        </div>
                    </div>

                    <div class="field-nv">
                        <label for="pm-instructions-ar">
                            <?= e(__('admin.payment_methods.form.instructions_ar')) ?>
                            <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                        </label>
                        <textarea id="pm-instructions-ar" name="instructions_ar" data-method-field="instructions_ar" rows="3" maxlength="2000"></textarea>
                        <p class="admin-create-hint"><?= e(__('admin.payment_methods.form.instructions_hint')) ?></p>
                        <p class="field-error" data-error-for="instructions_ar" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="pm-instructions-en">
                            <?= e(__('admin.payment_methods.form.instructions_en')) ?>
                            <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                        </label>
                        <textarea id="pm-instructions-en" name="instructions_en" data-method-field="instructions_en" rows="3" maxlength="2000" dir="ltr"></textarea>
                        <p class="field-error" data-error-for="instructions_en" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="pm-details-ar">
                            <?= e(__('admin.payment_methods.form.details_ar')) ?>
                            <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                        </label>
                        <textarea id="pm-details-ar" name="details_ar" data-method-field="details_ar" rows="2" maxlength="2000"></textarea>
                        <p class="admin-create-hint"><?= e(__('admin.payment_methods.form.details_hint')) ?></p>
                        <p class="field-error" data-error-for="details_ar" hidden></p>
                    </div>

                    <div class="field-nv">
                        <label for="pm-details-en">
                            <?= e(__('admin.payment_methods.form.details_en')) ?>
                            <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                        </label>
                        <textarea id="pm-details-en" name="details_en" data-method-field="details_en" rows="2" maxlength="2000" dir="ltr"></textarea>
                        <p class="field-error" data-error-for="details_en" hidden></p>
                    </div>

                    <label class="admin-check">
                        <input type="checkbox" name="is_active" value="1" data-method-field="is_active" checked>
                        <span><?= e(__('admin.payment_methods.form.is_active')) ?></span>
                    </label>
                    <p class="admin-create-hint"><?= e(__('admin.payment_methods.form.is_active_hint')) ?></p>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv" type="submit" data-method-submit>
                            <?= e(__('admin.payment_methods.actions.save')) ?>
                        </button>
                        <button class="btn btn-ghost" type="button" data-action="payment-method-close">
                            <?= e(__('admin.payment_methods.actions.close')) ?>
                        </button>
                    </div>
                </form>
            </dialog>
        </div>
    </div>
</section>
