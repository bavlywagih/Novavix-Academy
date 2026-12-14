<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, pages: int, total: int} $pagination */
/** @var string $status */
/** @var bool $available */

$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y H:i', strtotime((string) $date)) : '';
$pageUrl = static fn (int $page): string => url('admin/reviews') . '?' . http_build_query([
    'status' => $status,
    'page'   => $page,
]);
$localized = static function (array $row): string {
    return (string) ($row['title_ar'] ?? '');
};
$tabs = ['all' => 'phase14.admin.filters.all', 'published' => 'phase14.admin.filters.published', 'hidden' => 'phase14.admin.filters.hidden'];
?>
<section class="account-page admin-growth-page admin-reviews-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'reviews';
        require __DIR__ . '/partials/nav.php';
        ?>

        <header class="account-head">
            <div>
                <span class="eyebrow"><?= e(__('phase14.admin.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('phase14.admin.reviews_title')) ?></h1>
                <p class="section-lead"><?= e(__('phase14.admin.reviews_lead')) ?></p>
            </div>
        </header>

        <?php if (!$available): ?>
            <div class="course-feedback-empty"><p><?= e(__('phase14.common.unavailable')) ?></p></div>
        <?php else: ?>
            <nav class="admin-filter-tabs" aria-label="<?= e(__('phase14.admin.filters.label')) ?>">
                <?php foreach ($tabs as $key => $label): ?>
                    <a class="admin-filter-tab<?= $status === $key ? ' is-active' : '' ?>"
                       href="<?= e(url('admin/reviews') . ($key === 'all' ? '' : '?status=' . $key)) ?>"
                       <?= $status === $key ? 'aria-current="page"' : '' ?>>
                        <?= e(__($label)) ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($items === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.admin.reviews_empty')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="nv-table admin-review-table">
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('phase14.admin.review.course')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.review.student')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.review.rating')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.review.body')) ?></th>
                                <th scope="col"><?= e(__('phase21.reviews.reply_column')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.review.reports')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.review.status')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.review.actions')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td>
                                        <a href="<?= e(url('courses/' . (string) $item['slug'])) ?>" target="_blank" rel="noopener">
                                            <?= e($localized($item)) ?>
                                        </a>
                                        <small><?= e($fmtDate($item['created_at'])) ?></small>
                                    </td>
                                    <td><?= e(trim((string) $item['first_name'] . ' ' . (string) $item['last_name'])) ?></td>
                                    <td><span class="review-stars" aria-label="<?= e((string) (int) $item['rating']) ?>"><?= str_repeat('★', max(1, min(5, (int) $item['rating']))) ?></span></td>
                                    <td class="admin-review-body"><?= e(mb_strimwidth((string) ($item['body'] ?? ''), 0, 160, '…')) ?></td>
                                    <td class="admin-review-reply">
                                        <?php
                                        $reply = is_array($item['reply'] ?? null) ? $item['reply'] : null;
                                        ?>
                                        <?php if ($reply !== null): ?>
                                            <p class="admin-reply-text"><?= e(mb_strimwidth((string) $reply['body'], 0, 140, '…')) ?></p>
                                        <?php endif; ?>
                                        <details class="admin-reply-editor"<?= $reply === null ? '' : ' open' ?>>
                                            <summary><?= e($reply === null
                                                ? __('phase21.reviews.reply_write')
                                                : __('phase21.reviews.reply_edit')) ?></summary>
                                            <form method="post" action="<?= e(url('reviews/' . (int) $item['id'] . '/reply')) ?>"
                                                  data-guard-submit>
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="from" value="admin">
                                                <label class="visually-hidden" for="admin-reply-<?= (int) $item['id'] ?>">
                                                    <?= e(__('phase21.reviews.reply_label')) ?>
                                                </label>
                                                <textarea class="form-control form-control-sm" id="admin-reply-<?= (int) $item['id'] ?>"
                                                          name="body" rows="2" maxlength="1000" required
                                                          placeholder="<?= e(__('phase21.reviews.reply_placeholder')) ?>"><?= e((string) ($reply['body'] ?? '')) ?></textarea>
                                                <span class="admin-reply-actions">
                                                    <button class="btn btn-nv btn-sm" type="submit">
                                                        <?= e(__('phase21.reviews.reply_save')) ?>
                                                    </button>
                                                    <?php if ($reply !== null): ?>
                                                        <button class="btn btn-ghost btn-sm is-danger" type="submit"
                                                                form="admin-reply-delete-<?= (int) $item['id'] ?>">
                                                            <?= e(__('phase21.reviews.reply_delete')) ?>
                                                        </button>
                                                    <?php endif; ?>
                                                </span>
                                            </form>
                                            <?php if ($reply !== null): ?>
                                                <form id="admin-reply-delete-<?= (int) $item['id'] ?>" method="post"
                                                      action="<?= e(url('reviews/' . (int) $item['id'] . '/reply/delete')) ?>"
                                                      data-confirm="<?= e(__('phase21.reviews.reply_delete_confirm')) ?>">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="from" value="admin">
                                                </form>
                                            <?php endif; ?>
                                        </details>
                                    </td>
                                    <td><?= e((string) (int) ($item['reports'] ?? 0)) ?></td>
                                    <td>
                                        <span class="badge-nv <?= (string) $item['status'] === 'published' ? 'ok' : 'warn' ?>">
                                            <?= e(__('phase14.admin.filters.' . (string) $item['status'])) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <form method="post" action="<?= e(url('admin/reviews/' . (int) $item['id'] . '/status')) ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="status" value="<?= (string) $item['status'] === 'published' ? 'hidden' : 'published' ?>">
                                            <button class="btn btn-ghost btn-sm" type="submit">
                                                <?= e((string) $item['status'] === 'published' ? __('phase14.admin.review.hide') : __('phase14.admin.review.publish')) ?>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ((int) $pagination['pages'] > 1): ?>
                    <nav class="student-pagination" aria-label="<?= e(__('phase14.admin.pagination')) ?>">
                        <?php if ((int) $pagination['page'] > 1): ?>
                            <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] - 1)) ?>"><?= e(__('phase14.common.previous')) ?></a>
                        <?php endif; ?>
                        <span><?= e(__('phase14.admin.page', ['page' => (int) $pagination['page'], 'pages' => (int) $pagination['pages']])) ?></span>
                        <?php if ((int) $pagination['page'] < (int) $pagination['pages']): ?>
                            <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] + 1)) ?>"><?= e(__('phase14.common.next')) ?></a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
