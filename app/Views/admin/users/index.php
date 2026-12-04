<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, role: string, status: string, page: int} $query */
/** @var array<int, array{id: int, name: string, label_ar: string, label_en: string}> $roles */
/** @var array<int, array{value: string, label: string}> $statuses */
/** @var string $summary */
/** @var bool $canViewUsers */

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
                <a class="btn btn-ghost" href="<?= e(url('admin')) ?>">
                    <?= icon('shield', 'btn-icon') ?><?= e(__('admin.nav.dashboard')) ?>
                </a>
            </div>
        </header>

        <div class="admin-users"
             id="admin-users"
             data-endpoint="<?= e(url('admin/users/data')) ?>"
             data-page="<?= (int) $pagination['page'] ?>"
             data-pages="<?= (int) $pagination['pages'] ?>"
             data-label-prev="<?= e(__('admin.users.pagination.prev')) ?>"
             data-label-next="<?= e(__('admin.users.pagination.next')) ?>"
             data-label-page="<?= e(__('admin.users.pagination.page')) ?>"
             data-error-default="<?= e(__('admin.users.error_lead')) ?>">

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
                                            <span class="admin-user-avatar" aria-hidden="true"><?= e((string) $user['initial']) ?></span>
                                            <span class="admin-user-identity">
                                                <strong><?= e((string) $user['name']) ?></strong>
                                                <span class="admin-user-email" dir="ltr"><?= e((string) $user['email']) ?></span>
                                            </span>
                                        </div>
                                    </td>
                                    <td data-label="<?= e(__('admin.users.columns.role')) ?>">
                                        <span class="admin-role-label"><?= e((string) $user['role']) ?></span>
                                    </td>
                                    <td data-label="<?= e(__('admin.users.columns.status')) ?>">
                                        <?php $tone = (string) ($user['status']['tone'] ?? ''); ?>
                                        <span class="badge-nv<?= $tone !== '' ? ' ' . e($tone) : '' ?>"><?= e((string) $user['status']['label']) ?></span>
                                    </td>
                                    <td data-label="<?= e(__('admin.users.columns.last_login')) ?>">
                                        <span class="admin-date"><?= e((string) $user['last_login']) ?></span>
                                    </td>
                                    <td data-label="<?= e(__('admin.users.columns.joined')) ?>">
                                        <span class="admin-date"><?= e((string) $user['joined']) ?></span>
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

            <template id="admin-users-row-template">
                <tr class="admin-user-row">
                    <td data-label="<?= e(__('admin.users.columns.user')) ?>">
                        <div class="admin-user-cell">
                            <span class="admin-user-avatar" aria-hidden="true" data-field="initial"></span>
                            <span class="admin-user-identity">
                                <strong data-field="name"></strong>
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
        </div>
    </div>
</section>
