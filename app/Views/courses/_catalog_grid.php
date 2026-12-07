<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, level: string, category: string, price: string, duration: string, sort: string, page: int} $query */
/** @var string $summary */
/** @var bool $loadError */

$filtered = $query['q'] !== ''
    || $query['level'] !== ''
    || $query['category'] !== ''
    || $query['price'] !== ''
    || $query['duration'] !== ''
    || $query['sort'] !== '';
$prevIcon = is_rtl() ? 'chevron-right' : 'chevron-left';
$nextIcon = is_rtl() ? 'chevron-left' : 'chevron-right';

$pageUrl = static function (int $page) use ($query): string {
    $params = [];

    foreach (['q', 'level', 'category', 'price', 'duration', 'sort'] as $key) {
        if ($query[$key] !== '') {
            $params[$key] = $query[$key];
        }
    }

    if ($page > 1) {
        $params['page'] = $page;
    }

    $queryString = http_build_query($params);

    return url('courses') . ($queryString === '' ? '' : '?' . $queryString);
};
?>
<?php if ($loadError): ?>
    <div class="catalog-empty" role="alert">
        <h2><?= e(__('course_catalog.error_title')) ?></h2>
        <p><?= e(__('course_catalog.error_lead')) ?></p>
    </div>
<?php elseif ($items === []): ?>
    <div class="catalog-empty">
        <h2><?= e(__($filtered ? 'course_catalog.empty_title' : 'course_catalog.empty_all_title')) ?></h2>
        <p><?= e(__($filtered ? 'course_catalog.empty_lead' : 'course_catalog.empty_all_lead')) ?></p>
        <?php if ($filtered): ?>
            <a class="btn btn-ghost" href="<?= e(url('courses')) ?>"><?= e(__('course_catalog.reset')) ?></a>
        <?php endif; ?>
    </div>
<?php else: ?>
    <p class="catalog-summary" role="status"><?= e($summary) ?></p>

    <div class="catalog-grid">
        <?php foreach ($items as $item): ?>
            <article class="course-card">
                <a class="course-card-cover" href="<?= e($item['url']) ?>" tabindex="-1" aria-hidden="true">
                    <?php if ($item['cover_url'] !== ''): ?>
                        <img src="<?= e($item['cover_url']) ?>" alt="" width="480" height="270" loading="lazy" decoding="async">
                    <?php else: ?>
                        <span class="course-card-cover-empty"><?= icon('layers') ?></span>
                    <?php endif; ?>
                    <?php if ($item['is_free']): ?>
                        <span class="course-card-free-badge"><?= e($item['free_label']) ?></span>
                    <?php endif; ?>
                    <?php if ($item['is_featured']): ?>
                        <span class="course-card-featured-badge"><?= e($item['featured_label']) ?></span>
                    <?php endif; ?>
                </a>

                <div class="course-card-body">
                    <?php if ($item['categories'] !== []): ?>
                        <div class="course-card-chips">
                            <?php foreach ($item['categories'] as $category): ?>
                                <a class="course-chip" href="<?= e($category['url']) ?>">
                                    <?= icon($category['icon'], 'course-chip-icon') ?>
                                    <span><?= e($category['title']) ?></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="course-card-top">
                        <span class="badge-nv"><?= e($item['level_label']) ?></span>
                        <?php if ($item['total_time'] !== ''): ?>
                            <span class="course-card-duration"><?= e($item['total_time']) ?></span>
                        <?php elseif ($item['duration'] !== ''): ?>
                            <span class="course-card-duration"><?= e($item['duration']) ?></span>
                        <?php endif; ?>
                    </div>

                    <h2 class="course-card-title">
                        <a href="<?= e($item['url']) ?>"><?= e($item['title']) ?></a>
                    </h2>

                    <?php if ($item['summary'] !== ''): ?>
                        <p class="course-card-summary"><?= e($item['summary']) ?></p>
                    <?php endif; ?>

                    <?php if ($item['instructor_name'] !== ''): ?>
                        <p class="course-card-instructor">
                            <small><?= e($item['instructor_label']) ?></small>
                            <span><?= e($item['instructor_name']) ?></span>
                        </p>
                    <?php endif; ?>

                    <?php if ($item['lessons_label'] !== '' || $item['views_label'] !== ''): ?>
                        <div class="course-card-meta">
                            <?php if ($item['lessons_label'] !== ''): ?>
                                <span><?= icon('play', 'course-meta-icon') ?><?= e($item['lessons_label']) ?></span>
                            <?php endif; ?>
                            <?php if ($item['views_label'] !== ''): ?>
                                <span><?= icon('chart', 'course-meta-icon') ?><?= e($item['views_label']) ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="course-card-foot">
                        <span class="course-card-price<?= $item['is_free'] ? ' is-free' : '' ?>">
                            <?php if ($item['price_display'] !== ''): ?>
                                <strong><?= e($item['price_display']) ?></strong>
                            <?php endif; ?>
                            <?php if ($item['price_original'] !== ''): ?>
                                <s><?= e($item['price_original']) ?></s>
                            <?php endif; ?>
                        </span>
                        <a class="btn btn-ghost course-card-link" href="<?= e($item['url']) ?>">
                            <?= e($item['details_label']) ?>
                        </a>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?php if ($pagination['pages'] > 1): ?>
        <nav class="catalog-pagination" aria-label="<?= e(__('course_catalog.pagination')) ?>">
            <?php if ($pagination['page'] > 1): ?>
                <a class="catalog-page-link" href="<?= e($pageUrl($pagination['page'] - 1)) ?>" data-catalog-page>
                    <?= icon($prevIcon, 'catalog-page-icon') ?>
                    <span><?= e(__('course_catalog.previous')) ?></span>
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
                          aria-label="<?= e(__('course_catalog.page', ['page' => $page])) ?>">
                        <?= $page ?>
                    </span>
                <?php else: ?>
                    <a class="catalog-page-link" href="<?= e($pageUrl($page)) ?>" data-catalog-page
                       aria-label="<?= e(__('course_catalog.page', ['page' => $page])) ?>">
                        <?= $page ?>
                    </a>
                <?php endif; ?>
            <?php endfor; ?>

            <?php if ($pagination['page'] < $pagination['pages']): ?>
                <a class="catalog-page-link" href="<?= e($pageUrl($pagination['page'] + 1)) ?>" data-catalog-page>
                    <span><?= e(__('course_catalog.next')) ?></span>
                    <?= icon($nextIcon, 'catalog-page-icon') ?>
                </a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>
