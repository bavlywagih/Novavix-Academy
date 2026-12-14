<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, pages: int, total: int} $pagination */
/** @var array<string, int> $counts */
/** @var string $status */

$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y H:i', strtotime((string) $date)) : '';
$pageUrl = static fn (int $page): string => url('admin/purchase-requests') . '?' . http_build_query([
    'status' => $status,
    'page'   => $page,
]);
$tabs = [
    'new'       => 'admin.purchase_requests.status_new',
    'contacted' => 'admin.purchase_requests.status_contacted',
    'closed'    => 'admin.purchase_requests.status_closed',
];
$statusOptions = [
    'new'       => __('admin.purchase_requests.status_new'),
    'contacted' => __('admin.purchase_requests.status_contacted'),
    'closed'    => __('admin.purchase_requests.status_closed'),
];
?>
<section class="account-page admin-growth-page admin-purchase-requests-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'purchase-requests';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.purchase_requests.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.purchase_requests.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.purchase_requests.lead')) ?></p>
            </div>
        </header>

        <nav class="admin-filter-tabs" aria-label="<?= e(__('admin.purchase_requests.filters_label')) ?>">
            <?php foreach ($tabs as $key => $label): ?>
                <a class="admin-filter-tab<?= $status === $key ? ' is-active' : '' ?>"
                   href="<?= e(url('admin/purchase-requests') . '?status=' . $key) ?>"
                   <?= $status === $key ? 'aria-current="page"' : '' ?>>
                    <?= e(__($label)) ?>
                    <span class="admin-filter-count"><?= e((string) (int) ($counts[$key] ?? 0)) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <?php if ($items === []): ?>
            <p class="course-feedback-empty"><?= e(__('admin.purchase_requests.empty_title')) ?></p>
            <p class="admin-create-hint"><?= e(__('admin.purchase_requests.empty_lead')) ?></p>
        <?php else: ?>
            <!--
              admin-table-wrap/admin-table are the shell's own responsive table pair:
              below 640px each row becomes a labelled card instead of a 956px sheet
              that inflates the document and shifts the whole page sideways on a phone.
              data-label is what the card layout prints as the field name.
            -->
            <div class="admin-table-wrap">
                <table class="nv-table admin-table admin-purchase-table">
                    <caption class="visually-hidden"><?= e(__('admin.purchase_requests.table_caption')) ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('admin.purchase_requests.columns.student')) ?></th>
                            <th scope="col"><?= e(__('admin.purchase_requests.columns.course')) ?></th>
                            <th scope="col"><?= e(__('admin.purchase_requests.columns.phone')) ?></th>
                            <th scope="col"><?= e(__('admin.purchase_requests.columns.note')) ?></th>
                            <th scope="col"><?= e(__('admin.purchase_requests.columns.created')) ?></th>
                            <th scope="col"><?= e(__('admin.purchase_requests.columns.actions')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <?php
                            $studentName = trim((string) $item['first_name'] . ' ' . (string) $item['last_name']);
                            ?>
                            <tr id="purchase-<?= (int) $item['id'] ?>" class="admin-purchase-row">
                                <td data-label="<?= e(__('admin.purchase_requests.columns.student')) ?>">
                                    <strong><?= e($studentName) ?></strong>
                                    <span class="admin-table-sub"><?= e((string) $item['email']) ?></span>
                                </td>
                                <td data-label="<?= e(__('admin.purchase_requests.columns.course')) ?>">
                                    <a class="link-btn" href="<?= e(url('courses/' . (string) $item['course_slug'])) ?>" target="_blank" rel="noopener">
                                        <?= e((string) $item['course_title']) ?>
                                    </a>
                                </td>
                                <td data-label="<?= e(__('admin.purchase_requests.columns.phone')) ?>" dir="ltr"><a class="link-btn" href="tel:<?= e((string) $item['phone']) ?>"><?= e((string) $item['phone']) ?></a></td>
                                <td class="admin-purchase-note" data-label="<?= e(__('admin.purchase_requests.columns.note')) ?>">
                                    <?= $item['note'] !== '' ? nl2br(e((string) $item['note'])) : '—' ?>
                                </td>
                                <td data-label="<?= e(__('admin.purchase_requests.columns.created')) ?>"><?= e($fmtDate($item['created_at'])) ?></td>
                                <td data-label="<?= e(__('admin.purchase_requests.columns.actions')) ?>">
                                    <form class="admin-purchase-form" method="post" data-guard-submit
                                          action="<?= e(url('admin/purchase-requests/' . (int) $item['id'] . '/status')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="return_status" value="<?= e($status) ?>">
                                        <label class="visually-hidden" for="purchase-status-<?= (int) $item['id'] ?>"><?= e(__('admin.purchase_requests.columns.status')) ?></label>
                                        <select class="form-select form-select-sm" id="purchase-status-<?= (int) $item['id'] ?>" name="status">
                                            <?php foreach ($statusOptions as $value => $label): ?>
                                                <option value="<?= e($value) ?>" <?= (string) $item['status'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <label class="visually-hidden" for="purchase-note-<?= (int) $item['id'] ?>"><?= e(__('admin.purchase_requests.admin_note')) ?></label>
                                        <input class="form-control form-control-sm" id="purchase-note-<?= (int) $item['id'] ?>" name="admin_note"
                                               maxlength="1000" value="<?= e((string) $item['admin_note']) ?>"
                                               placeholder="<?= e(__('admin.purchase_requests.admin_note_placeholder')) ?>">
                                        <button class="btn btn-nv btn-sm" type="submit"><?= e(__('admin.purchase_requests.update')) ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ((int) $pagination['pages'] > 1): ?>
                <nav class="student-pagination" aria-label="<?= e(__('phase14.common.page_of', ['page' => (int) $pagination['page'], 'pages' => (int) $pagination['pages']])) ?>">
                    <?php if ((int) $pagination['page'] > 1): ?>
                        <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] - 1)) ?>"><?= e(__('phase14.common.previous')) ?></a>
                    <?php endif; ?>
                    <span><?= e(__('phase14.common.page_of', ['page' => (int) $pagination['page'], 'pages' => (int) $pagination['pages']])) ?></span>
                    <?php if ((int) $pagination['page'] < (int) $pagination['pages']): ?>
                        <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] + 1)) ?>"><?= e(__('phase14.common.next')) ?></a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
