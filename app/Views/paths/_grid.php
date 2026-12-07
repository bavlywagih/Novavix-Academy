<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, level: string, category: string, sort: string, page: int} $query */
/** @var string $summary */
/** @var bool $loadError */

$filtered = $query['q'] !== ''
    || $query['level'] !== ''
    || $query['category'] !== ''
    || ($query['sort'] !== '' && $query['sort'] !== 'default');
$prevIcon = is_rtl() ? 'chevron-right' : 'chevron-left';
$nextIcon = is_rtl() ? 'chevron-left' : 'chevron-right';

$pageUrl = static function (int $page) use ($query): string {
    $params = [];

    foreach (['q', 'level', 'category', 'sort'] as $key) {
        if ($query[$key] !== '' && $query[$key] !== 'default') {
            $params[$key] = $query[$key];
        }
    }

    if ($page > 1) {
        $params['page'] = $page;
    }

    $queryString = http_build_query($params);

    return url('paths') . ($queryString === '' ? '' : '?' . $queryString);
};
?>
<?php if ($loadError): ?>
    <div class="catalog-empty" role="alert">
        <h2><?= e(__('paths.error_title')) ?></h2>
        <p><?= e(__('paths.error_lead')) ?></p>
        <button class="btn btn-ghost" type="button" data-paths-retry><?= e(__('paths.retry')) ?></button>
    </div>
<?php elseif ($items === []): ?>
    <div class="catalog-empty paths-empty">
        <span class="paths-empty-icon" aria-hidden="true"><?= icon('route') ?></span>
        <h2><?= e(__($filtered ? 'paths.empty_title' : 'paths.empty_all_title')) ?></h2>
        <p><?= e(__($filtered ? 'paths.empty_lead' : 'paths.empty_all_lead')) ?></p>
        <?php if ($filtered): ?>
            <a class="btn btn-ghost" href="<?= e(url('paths')) ?>"><?= e(__('paths.reset')) ?></a>
        <?php else: ?>
            <a class="btn btn-ghost" href="<?= e(url('courses')) ?>"><?= e(__('paths.browse_courses')) ?></a>
        <?php endif; ?>
    </div>
<?php else: ?>
    <p class="catalog-summary" role="status"><?= e($summary) ?></p>

    <div class="paths-grid">
        <?php foreach ($items as $item): ?>
            <?= \App\Core\View::render('paths._card', ['item' => $item]) ?>
        <?php endforeach; ?>
    </div>

    <?php if ($pagination['pages'] > 1): ?>
        <nav class="catalog-pagination" aria-label="<?= e(__('paths.pagination')) ?>">
            <?php if ($pagination['page'] > 1): ?>
                <a class="catalog-page-link" href="<?= e($pageUrl($pagination['page'] - 1)) ?>" data-paths-page>
                    <?= icon($prevIcon, 'catalog-page-icon') ?>
                    <span><?= e(__('paths.previous')) ?></span>
                </a>
            <?php endif; ?>

            <?php
            $start = max(1, $pagination['page'] - 2);
            $end   = min($pagination['pages'], $start + 4);
            $start = max(1, $end - 4);
            ?>

            <?php for ($page = $start; $page <= $end; $page++): ?>
                <?php if ($page === $pagination['page']): ?>
                    <span class="catalog-page-link is-active" aria-current="page"
                          aria-label="<?= e(__('paths.page', ['page' => $page])) ?>">
                        <?= $page ?>
                    </span>
                <?php else: ?>
                    <a class="catalog-page-link" href="<?= e($pageUrl($page)) ?>" data-paths-page
                       aria-label="<?= e(__('paths.page', ['page' => $page])) ?>">
                        <?= $page ?>
                    </a>
                <?php endif; ?>
            <?php endfor; ?>

            <?php if ($pagination['page'] < $pagination['pages']): ?>
                <a class="catalog-page-link" href="<?= e($pageUrl($pagination['page'] + 1)) ?>" data-paths-page>
                    <span><?= e(__('paths.next')) ?></span>
                    <?= icon($nextIcon, 'catalog-page-icon') ?>
                </a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>
