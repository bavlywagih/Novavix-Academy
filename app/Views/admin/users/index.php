<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, role: string, status: string, page: int} $query */
/** @var array<int, array{id: int, name: string, label_ar: string, label_en: string}> $roles */
/** @var array<int, array{id: int, name: string, label_ar: string, label_en: string}> $assignableRoles */
/** @var array<int, array{value: string, label: string}> $statuses */
/** @var string $summary */
/** @var bool $canViewUsers */
/** @var bool $canManageUsers */

$pageUrl = static function (int $target) use ($query): string {
    $params = [];

    if ($query['q'] !== '') {
        $params['q'] = $query['q'];
    }
    if ($query['role'] !== '') {
        $params['role'] = $query['role'];
    }
    if ($query['status'] !== '') {
        $params['status'] = $query['status'];
    }
    if ($target > 1) {
        $params['page'] = $target;
    }

    $qs = http_build_query($params);

    return url('admin/users') . ($qs === '' ? '' : '?' . $qs);
};

$roleLabel = static function (array $role): string {
    return locale() === 'ar' ? (string) $role['label_ar'] : (string) $role['label_en'];
};

$pageStart = max(1, $pagination['page'] - 2);
$pageEnd   = min(max(1, $pagination['pages']), $pagination['page'] + 2);
$hasRows   = $items !== [];
?>
<section class="account-page admin-users-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'users';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.users.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.users.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.users.lead')) ?></p>
            </div>
            <div class="account-actions">
                <?php if ($canManageUsers): ?>
                    <button class="btn btn-nv"
                            type="button"
                            id="admin-user-create-open"
                            data-action="open-create">
                        <?= icon('users', 'btn-icon') ?><?= e(__('admin.users.create.open')) ?>
                    </button>
                <?php endif; ?>
                <a class="btn btn-ghost" href="<?= e(url('admin')) ?>">
                    <?= icon('shield', 'btn-icon') ?><?= e(__('admin.nav.dashboard')) ?>
                </a>
            </div>
        </header>

        <div class="admin-users"
             id="admin-users"
             data-endpoint="<?= e(url('admin/users/data')) ?>"
             data-detail-base="<?= e(url('admin/users')) ?>"
             data-create-endpoint="<?= e(url('admin/users')) ?>"
             data-login-url="<?= e(url('login')) ?>"
             data-detail-error="<?= e(__('admin.users.detail.error_lead')) ?>"
             data-detail-not-found="<?= e(__('admin.users.detail.not_found_lead')) ?>"
             data-detail-error-title="<?= e(__('admin.users.detail.error_title') . ' — ' . setting('brand.name', 'Novavix Academy')) ?>"
             data-detail-not-found-title="<?= e(__('admin.users.detail.not_found_title') . ' — ' . setting('brand.name', 'Novavix Academy')) ?>"
             data-detail-not-provided="<?= e(__('admin.users.detail.not_provided')) ?>"
             data-page="<?= (int) $pagination['page'] ?>"
             data-pages="<?= (int) $pagination['pages'] ?>"
             data-label-prev="<?= e(__('admin.users.pagination.prev')) ?>"
             data-label-next="<?= e(__('admin.users.pagination.next')) ?>"
             data-label-page="<?= e(__('admin.users.pagination.page')) ?>"
             data-label-saving="<?= e(__('admin.users.detail.saving')) ?>"
             data-label-verifying="<?= e(__('admin.users.detail.verifying')) ?>"
             data-label-uncertain="<?= e(__('admin.users.actions.result_uncertain')) ?>"
            data-label-not-applied="<?= e(__('admin.users.actions.result_not_applied')) ?>"
            data-label-setup-uncertain="<?= e(__('admin.users.create.setup_uncertain')) ?>"
             data-label-no-change="<?= e(__('admin.users.actions.no_change')) ?>"
             data-label-profile-saved="<?= e(__('admin.users.actions.profile_saved')) ?>"
             data-label-role-updated="<?= e(__('admin.users.actions.role_updated')) ?>"
             data-label-suspended="<?= e(__('admin.users.actions.suspended')) ?>"
             data-label-activated="<?= e(__('admin.users.actions.activated')) ?>"
             data-confirm-role="<?= e(__('admin.users.detail.confirm_role')) ?>"
             data-confirm-suspend="<?= e(__('admin.users.detail.confirm_suspend')) ?>"
             data-confirm-setup="<?= e(__('admin.users.detail.confirm_setup')) ?>"
             data-label-created="<?= e(__('admin.users.actions.created')) ?>"
             data-label-created-title="<?= e(__('admin.users.create.success_title')) ?>"
             data-label-setup-title="<?= e(__('admin.users.create.setup_title')) ?>"
             data-label-setup-issued="<?= e(__('admin.users.actions.setup_link_issued')) ?>"
             data-label-link-warning="<?= e(__('admin.users.create.link_warning')) ?>"
             data-label-expires="<?= e(__('admin.users.create.expires')) ?>"
             data-label-copied="<?= e(__('admin.users.create.copied')) ?>"
             data-label-copy-failed="<?= e(__('admin.users.create.copy_failed')) ?>"
             data-label-recovered="<?= e(__('admin.users.create.recovered_without_link')) ?>"
             data-label-existing-title="<?= e(__('admin.users.create.existing_title')) ?>"
             data-label-existing-hidden="<?= e(__('admin.users.create.hidden_filter_existing')) ?>"
             data-label-hidden-filter="<?= e(__('admin.users.create.hidden_filter')) ?>"
             data-error-default="<?= e(__('admin.users.error_lead')) ?>">

            <input type="hidden"
                   id="admin-users-csrf"
                   name="_token"
                   value="<?= e(csrf_token()) ?>">

            <dialog class="admin-modal admin-create-dialog"
                    id="admin-user-create-dialog"
                    aria-labelledby="admin-user-create-title">
                <form class="admin-create-form"
                      id="admin-user-create-form"
                      method="post"
                      action="<?= e(url('admin/users')) ?>"
                      novalidate
                      hidden>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-user-create-title">
                                <?= e(__('admin.users.create.title')) ?>
                            </h2>
                            <p class="admin-modal-lead"><?= e(__('admin.users.create.lead')) ?></p>
                        </div>
                        <button class="admin-modal-close"
                                type="button"
                                data-action="close-create"
                                aria-label="<?= e(__('admin.users.create.close')) ?>">&times;</button>
                    </div>

                    <div class="alert-nv"
                         data-create-feedback
                         role="alert"
                         hidden></div>

                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="admin-create-first-name"><?= e(__('auth.fields.first_name')) ?></label>
                            <input type="text"
                                   id="admin-create-first-name"
                                   name="first_name"
                                   data-create-field="first_name"
                                   maxlength="60"
                                   autocomplete="given-name">
                            <p class="field-error" data-create-error="first_name" hidden></p>
                        </div>
                        <div class="field-nv">
                            <label for="admin-create-last-name"><?= e(__('auth.fields.last_name')) ?></label>
                            <input type="text"
                                   id="admin-create-last-name"
                                   name="last_name"
                                   data-create-field="last_name"
                                   maxlength="60"
                                   autocomplete="family-name">
                            <p class="field-error" data-create-error="last_name" hidden></p>
                        </div>
                        <div class="field-nv">
                            <label for="admin-create-email"><?= e(__('auth.fields.email')) ?></label>
                            <input type="email"
                                   id="admin-create-email"
                                   name="email"
                                   data-create-field="email"
                                   maxlength="191"
                                   dir="ltr"
                                   autocomplete="email"
                                   spellcheck="false">
                            <p class="field-error" data-create-error="email" hidden></p>
                        </div>
                        <div class="field-nv">
                            <label for="admin-create-phone">
                                <?= e(__('auth.fields.phone')) ?>
                                <span class="admin-create-hint"><?= e(__('auth.fields.optional')) ?></span>
                            </label>
                            <input type="tel"
                                   id="admin-create-phone"
                                   name="phone"
                                   data-create-field="phone"
                                   maxlength="30"
                                   dir="ltr"
                                   autocomplete="tel">
                            <p class="field-error" data-create-error="phone" hidden></p>
                        </div>
                    </div>

                    <p class="admin-create-note">
                        <?= icon('lock', 'btn-icon') ?>
                        <span><?= e(__('admin.users.create.password_note')) ?></span>
                    </p>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv"
                                type="submit"
                                data-role="create-submit">
                            <?= e(__('admin.users.create.submit')) ?>
                        </button>
                        <button class="btn btn-ghost"
                                type="button"
                                data-action="close-create">
                            <?= e(__('admin.users.detail.cancel')) ?>
                        </button>
                    </div>
                </form>

                <div class="admin-create-success"
                     id="admin-user-create-success"
                     data-create-success
                     hidden>
                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title"
                                id="admin-user-create-success-title"
                                data-create-success-title><?= e(__('admin.users.create.success_title')) ?></h2>
                            <p class="admin-modal-lead" data-create-message></p>
                        </div>
                        <button class="admin-modal-close"
                                type="button"
                                data-action="close-create"
                                aria-label="<?= e(__('admin.users.create.close')) ?>">&times;</button>
                    </div>

                    <div class="admin-setup-link" data-setup-box>
                        <label for="admin-user-setup-link"><?= e(__('admin.users.create.link_label')) ?></label>
                        <div class="admin-setup-link-row">
                            <input type="text"
                                   id="admin-user-setup-link"
                                   data-setup-link
                                   dir="ltr"
                                   readonly
                                   spellcheck="false">
                            <button class="btn btn-ghost"
                                    type="button"
                                    data-action="copy-setup"
                                    data-copy-setup>
                                <?= e(__('admin.users.create.copy')) ?>
                            </button>
                        </div>
                        <p class="admin-setup-warning"><?= e(__('admin.users.create.link_warning')) ?></p>
                        <p class="admin-setup-expiry" data-setup-expiry></p>
                        <p class="admin-setup-copy-status"
                           data-copy-status
                           role="status"
                           hidden></p>
                    </div>

                    <p class="alert-nv admin-create-action-status"
                       data-create-action-status
                       role="alert"
                       hidden></p>

                    <p class="admin-create-filter-note"
                       data-create-filter-note
                       role="status"
                       hidden></p>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv"
                                type="button"
                                data-action="view-created">
                            <?= e(__('admin.users.create.view_user')) ?>
                        </button>
                        <button class="btn btn-ghost"
                                type="button"
                                data-action="setup-created"
                                hidden>
                            <?= e(__('admin.users.create.issue_again')) ?>
                        </button>
                        <button class="btn btn-ghost"
                                type="button"
                                data-action="close-create">
                            <?= e(__('admin.users.create.close')) ?>
                        </button>
                    </div>
                </div>
            </dialog>

            <div class="admin-users-list" id="admin-users-list">
            <form class="admin-filters"
                  id="admin-users-filters"
                  method="get"
                  action="<?= e(url('admin/users')) ?>"
                  role="search"
                  aria-label="<?= e(__('admin.users.filters.label')) ?>">
                <div class="field-nv admin-filter-search">
                    <label for="admin-users-q"><?= e(__('admin.users.filters.search')) ?></label>
                    <input type="search"
                           id="admin-users-q"
                           name="q"
                           value="<?= e($query['q']) ?>"
                           maxlength="100"
                           autocomplete="off"
                           spellcheck="false"
                           placeholder="<?= e(__('admin.users.filters.search_placeholder')) ?>">
                </div>

                <div class="field-nv">
                    <label for="admin-users-role"><?= e(__('admin.users.filters.role')) ?></label>
                    <select id="admin-users-role" name="role">
                        <option value=""><?= e(__('admin.users.filters.all_roles')) ?></option>
                        <?php foreach ($roles as $role): ?>
                            <?php $name = (string) $role['name']; ?>
                            <option value="<?= e($name) ?>"<?= $query['role'] === $name ? ' selected' : '' ?>>
                                <?= e($roleLabel($role)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field-nv">
                    <label for="admin-users-status"><?= e(__('admin.users.filters.status')) ?></label>
                    <select id="admin-users-status" name="status">
                        <option value=""><?= e(__('admin.users.filters.all_statuses')) ?></option>
                        <?php foreach ($statuses as $status): ?>
                            <option value="<?= e($status['value']) ?>"<?= $query['status'] === $status['value'] ? ' selected' : '' ?>>
                                <?= e($status['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="admin-filter-actions">
                    <button class="btn btn-nv" type="submit"><?= e(__('admin.users.filters.apply')) ?></button>
                    <a class="btn btn-ghost" id="admin-users-clear" href="<?= e(url('admin/users')) ?>">
                        <?= e(__('admin.users.filters.clear')) ?>
                    </a>
                </div>
            </form>

            <div class="admin-results"
                 id="admin-users-results"
                 aria-busy="false"
                 aria-live="polite">
                <div class="admin-results-bar">
                    <p class="admin-summary" id="admin-users-summary"><?= e($summary) ?></p>
                    <span class="admin-loading" id="admin-users-loading" hidden>
                        <span class="admin-spinner" aria-hidden="true"></span>
                        <span><?= e(__('admin.users.loading')) ?></span>
                    </span>
                </div>

                <div class="admin-state admin-state-error" id="admin-users-error" role="alert" hidden>
                    <div>
                        <strong><?= e(__('admin.users.error_title')) ?></strong>
                        <p id="admin-users-error-message"><?= e(__('admin.users.error_lead')) ?></p>
                    </div>
                    <button class="btn btn-ghost" type="button" id="admin-users-retry">
                        <?= e(__('admin.users.retry')) ?>
                    </button>
                </div>

                <div class="admin-state admin-state-empty" id="admin-users-empty" <?= $hasRows ? 'hidden' : '' ?>>
                    <?= icon('users', 'admin-state-icon') ?>
                    <strong><?= e(__('admin.users.empty_title')) ?></strong>
                    <p><?= e(__('admin.users.empty_lead')) ?></p>
                </div>

                <div class="admin-table-wrap" id="admin-users-table-wrap" <?= $hasRows ? '' : 'hidden' ?>>
                    <table class="admin-table">
                        <caption class="visually-hidden"><?= e(__('admin.users.table_caption')) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('admin.users.columns.user')) ?></th>
                                <th scope="col"><?= e(__('admin.users.columns.role')) ?></th>
                                <th scope="col"><?= e(__('admin.users.columns.status')) ?></th>
                                <th scope="col"><?= e(__('admin.users.columns.last_login')) ?></th>
                                <th scope="col"><?= e(__('admin.users.columns.joined')) ?></th>
                            </tr>
                        </thead>
                        <tbody id="admin-users-rows">
                            <?php foreach ($items as $user): ?>
                                <tr class="admin-user-row">
                                    <td data-label="<?= e(__('admin.users.columns.user')) ?>">
                                        <div class="admin-user-cell">
                                            <span class="admin-user-avatar" aria-hidden="true" data-field="initial"><?= e((string) $user['initial']) ?></span>
                                            <span class="admin-user-identity">
                                                <a class="admin-user-name"
                                                   href="<?= e(url('admin/users/' . (int) $user['id'])) ?>"
                                                   data-detail-link>
                                                    <strong data-field="name"><?= e((string) $user['name']) ?></strong>
                                                </a>
                                                <span class="admin-user-email" dir="ltr" data-field="email"><?= e((string) $user['email']) ?></span>
                                            </span>
                                        </div>
                                    </td>
                                    <td data-label="<?= e(__('admin.users.columns.role')) ?>">
                                        <span class="admin-role-label" data-field="role"><?= e((string) $user['role']) ?></span>
                                    </td>
                                    <td data-label="<?= e(__('admin.users.columns.status')) ?>">
                                        <?php $tone = (string) ($user['status']['tone'] ?? ''); ?>
                                        <span class="badge-nv<?= $tone !== '' ? ' ' . e($tone) : '' ?>" data-field="status"><?= e((string) $user['status']['label']) ?></span>
                                    </td>
                                    <td data-label="<?= e(__('admin.users.columns.last_login')) ?>">
                                        <span class="admin-date" data-field="last_login"><?= e((string) $user['last_login']) ?></span>
                                    </td>
                                    <td data-label="<?= e(__('admin.users.columns.joined')) ?>">
                                        <span class="admin-date" data-field="joined"><?= e((string) $user['joined']) ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <nav class="admin-pagination"
                     id="admin-users-pagination"
                     aria-label="<?= e(__('admin.users.pagination.label')) ?>"
                     <?= $pagination['pages'] > 1 ? '' : 'hidden' ?>>
                    <?php if ($pagination['page'] > 1): ?>
                        <a class="admin-page-btn" href="<?= e($pageUrl($pagination['page'] - 1)) ?>" rel="prev">
                            <?= e(__('admin.users.pagination.prev')) ?>
                        </a>
                    <?php else: ?>
                        <span class="admin-page-btn is-disabled" aria-disabled="true"><?= e(__('admin.users.pagination.prev')) ?></span>
                    <?php endif; ?>

                    <?php if ($pagination['pages'] > 1 && $pageStart > 1): ?>
                        <a class="admin-page-num" href="<?= e($pageUrl(1)) ?>">1</a>
                        <?php if ($pageStart > 2): ?>
                            <span class="admin-page-gap" aria-hidden="true">…</span>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php for ($p = $pageStart; $p <= $pageEnd; $p++): ?>
                        <?php if ($p === $pagination['page']): ?>
                            <span class="admin-page-num is-current" aria-current="page"><?= $p ?></span>
                        <?php else: ?>
                            <a class="admin-page-num" href="<?= e($pageUrl($p)) ?>"><?= $p ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($pagination['pages'] > 1 && $pageEnd < $pagination['pages']): ?>
                        <?php if ($pageEnd < $pagination['pages'] - 1): ?>
                            <span class="admin-page-gap" aria-hidden="true">…</span>
                        <?php endif; ?>
                        <a class="admin-page-num" href="<?= e($pageUrl($pagination['pages'])) ?>"><?= (int) $pagination['pages'] ?></a>
                    <?php endif; ?>

                    <?php if ($pagination['page'] < $pagination['pages']): ?>
                        <a class="admin-page-btn" href="<?= e($pageUrl($pagination['page'] + 1)) ?>" rel="next">
                            <?= e(__('admin.users.pagination.next')) ?>
                        </a>
                    <?php else: ?>
                        <span class="admin-page-btn is-disabled" aria-disabled="true"><?= e(__('admin.users.pagination.next')) ?></span>
                    <?php endif; ?>
                </nav>
            </div>
            </div>

            <template id="admin-users-row-template">
                <tr class="admin-user-row">
                    <td data-label="<?= e(__('admin.users.columns.user')) ?>">
                        <div class="admin-user-cell">
                            <span class="admin-user-avatar" aria-hidden="true" data-field="initial"></span>
                            <span class="admin-user-identity">
                                <a class="admin-user-name" href="#" data-detail-link data-field="detail">
                                    <strong data-field="name"></strong>
                                </a>
                                <span class="admin-user-email" dir="ltr" data-field="email"></span>
                            </span>
                        </div>
                    </td>
                    <td data-label="<?= e(__('admin.users.columns.role')) ?>">
                        <span class="admin-role-label" data-field="role"></span>
                    </td>
                    <td data-label="<?= e(__('admin.users.columns.status')) ?>">
                        <span class="badge-nv" data-field="status"></span>
                    </td>
                    <td data-label="<?= e(__('admin.users.columns.last_login')) ?>">
                        <span class="admin-date" data-field="last_login"></span>
                    </td>
                    <td data-label="<?= e(__('admin.users.columns.joined')) ?>">
                        <span class="admin-date" data-field="joined"></span>
                    </td>
                </tr>
            </template>

            <div class="admin-user-detail"
                 id="admin-user-detail"
                 role="region"
                 aria-labelledby="admin-user-detail-title"
                 hidden>
                <a class="admin-detail-back" id="admin-user-detail-back" href="<?= e(url('admin/users')) ?>">
                    <span aria-hidden="true"><?= e(is_rtl() ? '→' : '←') ?></span>
                    <?= e(__('admin.users.detail.back')) ?>
                </a>

                <div class="admin-state admin-state-loading"
                     id="admin-user-detail-loading"
                     role="status"
                     tabindex="-1"
                     hidden>
                    <span class="admin-spinner" aria-hidden="true"></span>
                    <span><?= e(__('admin.users.detail.loading')) ?></span>
                </div>

                <div class="admin-state admin-state-error"
                     id="admin-user-detail-error"
                     role="alert"
                     tabindex="-1"
                     hidden>
                    <div>
                        <strong><?= e(__('admin.users.detail.error_title')) ?></strong>
                        <p id="admin-user-detail-error-message"><?= e(__('admin.users.detail.error_lead')) ?></p>
                    </div>
                    <button class="btn btn-ghost" type="button" id="admin-user-detail-retry">
                        <?= e(__('admin.users.detail.retry')) ?>
                    </button>
                </div>

                <div id="admin-user-detail-content" hidden>
                    <article class="auth-card admin-detail-head">
                        <span class="admin-user-avatar admin-detail-avatar"
                              aria-hidden="true"
                              data-detail-field="initial"></span>
                        <div class="admin-detail-identity">
                            <h1 class="section-title admin-detail-title"
                                id="admin-user-detail-title"
                                tabindex="-1"
                                data-detail-field="name"></h1>
                            <div class="admin-detail-badges">
                                <span class="badge-nv" data-detail-field="role"></span>
                                <span class="badge-nv" data-detail-field="status"></span>
                            </div>
                        </div>
                    </article>

                    <div class="alert-nv"
                         id="admin-user-detail-feedback"
                         role="status"
                         hidden></div>

                    <div id="admin-user-detail-body"></div>
                </div>
            </div>

            <template id="admin-user-detail-template">
                <div class="admin-detail-grid">
                    <section class="auth-card admin-detail-card" data-detail-card="profile">
                        <div class="admin-detail-card-head">
                            <h2 class="auth-card-title"><?= e(__('admin.users.detail.contact')) ?></h2>
                            <button type="button"
                                    class="btn btn-ghost admin-detail-action"
                                    data-action="edit-profile">
                                <?= e(__('admin.users.detail.edit_profile')) ?>
                            </button>
                        </div>

                        <div class="admin-detail-feedback alert-nv"
                             data-feedback="profile"
                             role="status"
                             hidden></div>

                        <dl class="admin-detail-list" data-view="profile">
                            <div class="admin-detail-row">
                                <dt><?= e(__('admin.users.columns.user')) ?></dt>
                                <dd dir="ltr">
                                    <a class="admin-detail-email" href="#" data-field="email"></a>
                                </dd>
                            </div>
                            <div class="admin-detail-row">
                                <dt><?= e(__('admin.users.detail.phone')) ?></dt>
                                <dd><span dir="ltr" data-field="phone"></span></dd>
                            </div>
                            <div class="admin-detail-row admin-detail-row-block">
                                <dt><?= e(__('admin.users.detail.bio')) ?></dt>
                                <dd class="admin-detail-bio"><span data-field="bio"></span></dd>
                            </div>
                        </dl>

                        <form class="admin-detail-form"
                              data-form="profile"
                              novalidate
                              hidden>
                            <div class="admin-detail-form-grid">
                                <div class="field-nv">
                                    <label for="admin-user-first-name"><?= e(__('admin.users.detail.first_name')) ?></label>
                                    <input type="text"
                                           id="admin-user-first-name"
                                           name="first_name"
                                           data-profile-field="first_name"
                                           maxlength="60"
                                           autocomplete="given-name">
                                    <p class="field-error" data-error-for="first_name" hidden></p>
                                </div>
                                <div class="field-nv">
                                    <label for="admin-user-last-name"><?= e(__('admin.users.detail.last_name')) ?></label>
                                    <input type="text"
                                           id="admin-user-last-name"
                                           name="last_name"
                                           data-profile-field="last_name"
                                           maxlength="60"
                                           autocomplete="family-name">
                                    <p class="field-error" data-error-for="last_name" hidden></p>
                                </div>
                                <div class="field-nv">
                                    <label for="admin-user-phone"><?= e(__('admin.users.detail.phone')) ?></label>
                                    <input type="tel"
                                           id="admin-user-phone"
                                           name="phone"
                                           data-profile-field="phone"
                                           maxlength="30"
                                           autocomplete="tel">
                                    <p class="field-error" data-error-for="phone" hidden></p>
                                </div>
                            </div>

                            <div class="field-nv">
                                <label for="admin-user-bio"><?= e(__('admin.users.detail.bio')) ?></label>
                                <textarea id="admin-user-bio"
                                          name="bio"
                                          rows="4"
                                          maxlength="500"
                                          data-profile-field="bio"></textarea>
                                <p class="field-error" data-error-for="bio" hidden></p>
                            </div>

                            <div class="admin-detail-form-actions">
                                <button class="btn btn-nv"
                                        type="submit"
                                        data-role="profile-submit">
                                    <?= e(__('admin.users.detail.save')) ?>
                                </button>
                                <button class="btn btn-ghost"
                                        type="button"
                                        data-action="cancel-profile">
                                    <?= e(__('admin.users.detail.cancel')) ?>
                                </button>
                            </div>
                        </form>
                    </section>

                    <section class="auth-card admin-detail-card" data-detail-card="account">
                        <div class="admin-detail-card-head">
                            <h2 class="auth-card-title"><?= e(__('admin.users.detail.account')) ?></h2>
                        </div>

                        <div class="admin-detail-feedback alert-nv"
                             data-feedback="account"
                             role="status"
                             hidden></div>

                        <dl class="admin-detail-list" data-view="account">
                            <div class="admin-detail-row">
                                <dt><?= e(__('admin.users.columns.role')) ?></dt>
                                <dd data-field="role"></dd>
                            </div>
                            <div class="admin-detail-row">
                                <dt><?= e(__('admin.users.columns.status')) ?></dt>
                                <dd data-field="status"></dd>
                            </div>
                            <div class="admin-detail-row">
                                <dt><?= e(__('admin.users.columns.joined')) ?></dt>
                                <dd class="admin-date" data-field="joined"></dd>
                            </div>
                            <div class="admin-detail-row">
                                <dt><?= e(__('admin.users.columns.last_login')) ?></dt>
                                <dd class="admin-date" data-field="last_login"></dd>
                            </div>
                        </dl>

                        <p class="admin-detail-readonly"
                           data-role="readonly-note"
                           hidden>
                            <?= e(__('admin.users.detail.read_only')) ?>
                        </p>

                        <div class="admin-detail-actions" data-role="account-actions" hidden>
                            <?php if ($assignableRoles !== []): ?>
                                <div class="field-nv admin-detail-role">
                                    <label for="admin-user-role"><?= e(__('admin.users.columns.role')) ?></label>
                                    <select id="admin-user-role" data-role-select>
                                        <?php foreach ($assignableRoles as $role): ?>
                                            <?php $name = (string) $role['name']; ?>
                                            <option value="<?= e($name) ?>"><?= e($roleLabel($role)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <p class="field-error" data-error-for="role" hidden></p>
                                </div>
                            <?php endif; ?>

                            <div class="admin-detail-action-row">
                                <?php if ($assignableRoles !== []): ?>
                                    <button type="button"
                                            class="btn btn-nv"
                                            data-action="save-role">
                                        <?= e(__('admin.users.detail.update_role')) ?>
                                    </button>
                                <?php endif; ?>
                                <button type="button"
                                        class="btn btn-ghost admin-danger"
                                        data-action="suspend">
                                    <?= e(__('admin.users.detail.suspend')) ?>
                                </button>
                                <button type="button"
                                        class="btn btn-ghost"
                                        data-action="activate"
                                        hidden>
                                    <?= e(__('admin.users.detail.activate')) ?>
                                </button>
                                <button type="button"
                                        class="btn btn-ghost"
                                        data-action="issue-setup-link"
                                        hidden>
                                    <?= icon('lock', 'btn-icon') ?><?= e(__('admin.users.detail.issue_setup_link')) ?>
                                </button>
                            </div>
                        </div>
                    </section>
                </div>
            </template>
        </div>
    </div>
</section>
