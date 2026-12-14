<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, pages: int, total: int} $pagination */
/** @var array<string, int> $counts */
/** @var string $status */
/** @var string $search */
/** @var bool $available */

$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y H:i', strtotime((string) $date)) : '';
$full    = static fn (array $row, string $prefix): string => trim((string) ($row[$prefix . '_first'] ?? '') . ' ' . (string) ($row[$prefix . '_last'] ?? ''));
$stars   = static function (int $score): string {
    return str_repeat('★', max(0, min(5, $score))) . str_repeat('☆', max(0, 5 - max(0, min(5, $score))));
};
$queryArgs = static fn (array $extra): string => (string) http_build_query(array_filter($extra, static fn ($value): bool => $value !== null && $value !== ''));
$pageUrl   = static fn (int $page): string => url('admin/instructor-ratings') . '?' . $queryArgs([
    'status' => $status,
    'q'      => $search,
    'page'   => $page,
]);
$tabUrl = static fn (string $key): string => url('admin/instructor-ratings') . '?' . $queryArgs([
    'status' => $key === 'all' ? null : $key,
    'q'      => $search,
]);
$tabs = [
    'all'       => 'phase21.admin.ratings_tab_all',
    'published' => 'phase21.admin.ratings_tab_published',
    'hidden'    => 'phase21.admin.ratings_tab_hidden',
];
?>
<section class="account-page admin-growth-page admin-ratings-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'instructor-ratings';
        require __DIR__ . '/partials/nav.php';
        ?>

        <header class="account-head">
            <div>
                <span class="eyebrow"><?= e(__('phase14.admin.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('phase21.admin.ratings_title')) ?></h1>
                <p class="section-lead"><?= e(__('phase21.admin.ratings_lead')) ?></p>
            </div>
        </header>

        <?php if (!$available): ?>
            <div class="course-feedback-empty"><p><?= e(__('phase14.common.unavailable')) ?></p></div>
        <?php else: ?>
            <nav class="admin-filter-tabs" aria-label="<?= e(__('phase21.admin.ratings_filters')) ?>">
                <?php foreach ($tabs as $key => $label): ?>
                    <a class="admin-filter-tab<?= $status === $key ? ' is-active' : '' ?>"
                       href="<?= e($tabUrl($key)) ?>"
                       <?= $status === $key ? 'aria-current="page"' : '' ?>>
                        <?= e(__($label)) ?>
                        <span class="admin-filter-count"><?= e((string) (int) ($counts[$key] ?? 0)) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <form class="admin-filters admin-ratings-filters" method="get"
                  action="<?= e(url('admin/instructor-ratings')) ?>" role="search"
                  aria-label="<?= e(__('phase21.admin.ratings_filters')) ?>">
                <input type="hidden" name="status" value="<?= e($status) ?>">
                <div class="field-nv admin-filter-search">
                    <label for="admin-ratings-q"><?= e(__('phase21.admin.ratings_search')) ?></label>
                    <input type="search" id="admin-ratings-q" name="q" value="<?= e($search) ?>"
                           maxlength="100" autocomplete="off" spellcheck="false"
                           placeholder="<?= e(__('phase21.admin.ratings_search_placeholder')) ?>">
                </div>
                <div class="admin-filter-actions">
                    <button class="btn btn-nv" type="submit"><?= e(__('phase21.admin.ratings_apply')) ?></button>
                    <?php if ($search !== ''): ?>
                        <a class="btn btn-ghost" href="<?= e(url('admin/instructor-ratings') . ($status === 'all' ? '' : '?status=' . $status)) ?>">
                            <?= e(__('phase21.admin.ratings_clear')) ?>
                        </a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($items === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase21.admin.ratings_empty')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="nv-table admin-ratings-table">
                        <caption class="visually-hidden"><?= e(__('phase21.admin.ratings_table_caption')) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('phase21.admin.ratings_col_instructor')) ?></th>
                                <th scope="col"><?= e(__('phase21.admin.ratings_col_student')) ?></th>
                                <th scope="col"><?= e(__('phase21.admin.ratings_col_rating')) ?></th>
                                <th scope="col"><?= e(__('phase21.admin.ratings_col_body')) ?></th>
                                <th scope="col"><?= e(__('phase21.admin.ratings_col_date')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.review.status')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.review.actions')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <?php $isVisible = (string) $item['status'] === 'published'; ?>
                                <tr>
                                    <td>
                                        <strong><?= e($full($item, 'instructor')) ?></strong>
                                        <span class="admin-table-sub">#<?= (int) $item['instructor_id'] ?></span>
                                    </td>
                                    <td>
                                        <strong><?= e($full($item, 'student')) ?></strong>
                                        <span class="admin-table-sub">
                                            <?= e(__('phase21.admin.ratings_shared', ['count' => (int) ($item['shared_courses'] ?? 0)])) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="review-stars" aria-label="<?= (string) (int) $item['rating'] ?>">
                                            <?= e($stars((int) $item['rating'])) ?>
                                        </span>
                                    </td>
                                    <td class="admin-review-body">
                                        <?= trim((string) ($item['body'] ?? '')) !== ''
                                            ? e(mb_strimwidth((string) $item['body'], 0, 160, '…'))
                                            : '—' ?>
                                    </td>
                                    <td><?= e($fmtDate($item['created_at'])) ?></td>
                                    <td>
                                        <span class="badge-nv <?= $isVisible ? 'ok' : 'warn' ?>">
                                            <?= e($isVisible
                                                ? __('phase14.admin.filters.published')
                                                : __('phase14.admin.filters.hidden')) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <form class="admin-ratings-form" method="post"
                                              action="<?= e(url('admin/instructor-ratings/' . (int) $item['id'] . '/status')) ?>"
                                              data-guard-submit>
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="status" value="<?= $isVisible ? 'hidden' : 'published' ?>">
                                            <input type="hidden" name="return_status" value="<?= e($status) ?>">
                                            <input type="hidden" name="return_q" value="<?= e($search) ?>">
                                            <button class="btn btn-ghost btn-sm" type="submit">
                                                <?= e($isVisible
                                                    ? __('phase14.admin.review.hide')
                                                    : __('phase21.admin.ratings_restore')) ?>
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
