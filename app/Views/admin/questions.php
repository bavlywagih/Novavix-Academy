<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, pages: int, total: int} $pagination */
/** @var string $status */
/** @var bool $available */

$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y H:i', strtotime((string) $date)) : '';
$pageUrl = static fn (int $page): string => url('admin/questions') . '?' . http_build_query([
    'status' => $status,
    'page'   => $page,
]);
$localized = static function (array $row): string {
    return (string) (locale() === 'ar'
        ? ($row['title_ar'] ?? '')
        : (($row['title_en'] ?? '') !== '' ? $row['title_en'] : ($row['title_ar'] ?? '')));
};
$tabs = ['open' => 'phase14.admin.filters.open', 'answered' => 'phase14.admin.filters.answered'];
?>
<section class="account-page admin-growth-page admin-questions-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'questions';
        require __DIR__ . '/partials/nav.php';
        ?>

        <header class="account-head">
            <div>
                <span class="eyebrow"><?= e(__('phase14.admin.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('phase14.admin.questions_title')) ?></h1>
                <p class="section-lead"><?= e(__('phase14.admin.questions_lead')) ?></p>
            </div>
        </header>

        <?php if (!$available): ?>
            <div class="course-feedback-empty"><p><?= e(__('phase14.common.unavailable')) ?></p></div>
        <?php else: ?>
            <nav class="admin-filter-tabs" aria-label="<?= e(__('phase14.admin.filters.label')) ?>">
                <?php foreach ($tabs as $key => $label): ?>
                    <a class="admin-filter-tab<?= $status === $key ? ' is-active' : '' ?>"
                       href="<?= e(url('admin/questions') . '?status=' . $key) ?>"
                       <?= $status === $key ? 'aria-current="page"' : '' ?>>
                        <?= e(__($label)) ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($items === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.admin.questions_empty')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="nv-table admin-question-table">
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('phase14.admin.question.title')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.question.course')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.question.student')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.question.answers')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.question.status')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.question.date')) ?></th>
                                <th scope="col"><?= e(__('phase14.admin.question.actions')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td class="admin-question-body"><?= e(mb_strimwidth((string) ($item['body'] ?? ''), 0, 120, '…')) ?></td>
                                    <td><?= e($localized($item)) ?></td>
                                    <td><?= e(trim((string) $item['first_name'] . ' ' . (string) $item['last_name'])) ?></td>
                                    <td><?= e((string) (int) ($item['answer_count'] ?? 0)) ?></td>
                                    <td>
                                        <span class="badge-nv <?= (string) $item['status'] === 'answered' ? 'ok' : 'warn' ?>">
                                            <?= e(__('phase14.admin.filters.' . ((string) $item['status'] === 'answered' ? 'answered' : 'open'))) ?>
                                        </span>
                                    </td>
                                    <td><?= e($fmtDate($item['created_at'])) ?></td>
                                    <td>
                                        <a class="link-btn" href="<?= e(url('courses/' . (string) $item['slug']) . '#questions') ?>" target="_blank" rel="noopener">
                                            <?= e(__('phase14.admin.question.view')) ?>
                                        </a>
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
