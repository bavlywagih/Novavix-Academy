<?php

declare(strict_types=1);

/** @var array<string, mixed> $result */
/** @var string $query */
/** @var string $type */
/** @var array<string, string> $filters */

$groups   = (array) ($result['groups'] ?? []);
$empty    = (bool) ($result['empty'] ?? true);
$labels   = [
    'courses'     => __('phase14.search.types.courses'),
    'instructors' => __('phase14.search.types.instructors'),
    'paths'       => __('phase14.search.types.paths'),
    'categories'  => __('phase14.search.types.categories'),
    'lessons'     => __('phase14.search.types.lessons'),
    'questions'   => __('phase14.search.types.questions'),
];
$typeKeys = $type === 'all'
    ? ['courses', 'instructors', 'paths', 'categories', 'lessons', 'questions']
    : [$type];
$baseUrl  = static function (array $overrides = []) use ($query, $type, $filters): string {
    $params = array_merge([
        'q'        => $query,
        'type'     => $type,
        'category' => $filters['category'] ?? '',
        'level'    => $filters['level'] ?? '',
        'price'    => $filters['price'] ?? '',
        'duration' => $filters['duration'] ?? '',
    ], $overrides);
    $params = array_filter($params, static fn ($value): bool => $value !== '' && $value !== null);

    return url('search') . ($params === [] ? '' : '?' . http_build_query($params));
};
?>
<?php if ($empty): ?>
    <div class="search-empty">
        <?= icon('search', 'search-empty-icon') ?>
        <h2><?= e(__('phase14.search.empty_title')) ?></h2>
        <p><?= e(__('phase14.search.empty_lead')) ?></p>
        <div class="search-empty-links">
            <a class="btn btn-ghost btn-sm" href="<?= e(url('courses')) ?>"><?= e(__('nav.courses')) ?></a>
            <a class="btn btn-ghost btn-sm" href="<?= e(url('paths')) ?>"><?= e(__('nav.paths')) ?></a>
        </div>
    </div>
<?php elseif ($query === '' && !\App\Services\Search::hasActiveFilter($filters)): ?>
    <div class="search-empty">
        <?= icon('search', 'search-empty-icon') ?>
        <h2><?= e(__('phase14.search.start_title')) ?></h2>
        <p><?= e(__('phase14.search.start_lead')) ?></p>
    </div>
<?php else: ?>
    <?php foreach ($typeKeys as $key): ?>
        <?php
        $group = (array) ($groups[$key] ?? []);
        $items = (array) ($group['items'] ?? []);
        $total = (int) ($group['total'] ?? 0);
        ?>
        <?php if ($items === []) { continue; } ?>
        <section class="search-group" aria-labelledby="search-group-<?= e($key) ?>">
            <header class="search-group-head">
                <h2 id="search-group-<?= e($key) ?>"><?= e((string) $labels[$key]) ?></h2>
                <?php if ($type === 'all' && $total > count($items)): ?>
                    <a class="link-btn" href="<?= e($baseUrl(['type' => $key])) ?>"><?= e(__('phase14.search.view_all', ['count' => $total])) ?></a>
                <?php endif; ?>
            </header>

            <div class="search-result-grid">
                <?php foreach ($items as $item): ?>
                    <?php
                    $isRating = isset($item['rating']) && is_array($item['rating']);
                    ?>
                    <article class="search-result-card">
                        <a class="search-result-media" href="<?= e((string) $item['url']) ?>" tabindex="-1" aria-hidden="true">
                            <?php if ((string) ($item['image'] ?? '') !== ''): ?>
                                <img src="<?= e((string) $item['image']) ?>" alt="" width="320" height="180" loading="lazy" decoding="async">
                            <?php elseif (($item['initial'] ?? '') !== ''): ?>
                                <span class="search-result-initial"><?= e((string) $item['initial']) ?></span>
                            <?php else: ?>
                                <span class="search-result-icon"><?= icon((string) ($item['icon'] ?? 'spark')) ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="search-result-body">
                            <span class="badge-nv"><?= e((string) $item['badge']) ?></span>
                            <h3><a href="<?= e((string) $item['url']) ?>"><?= e((string) $item['title']) ?></a></h3>
                            <?php if ($isRating && (int) $item['rating']['count'] > 0): ?>
                                <p class="search-result-rating">
                                    <span aria-hidden="true">★</span>
                                    <?= e(number_format((float) $item['rating']['average'], 1)) ?>
                                    <small>(<?= e((string) (int) $item['rating']['count']) ?>)</small>
                                </p>
                            <?php endif; ?>
                            <?php if ((string) ($item['excerpt'] ?? '') !== ''): ?>
                                <p class="search-result-excerpt"><?= e((string) $item['excerpt']) ?></p>
                            <?php endif; ?>
                            <?php if ((string) ($item['meta'] ?? '') !== ''): ?>
                                <p class="search-result-meta"><?= e((string) $item['meta']) ?></p>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($type !== 'all' && is_array($group['pagination'] ?? null)): ?>
                <?php $pagination = (array) $group['pagination']; ?>
                <?php if ((int) ($pagination['pages'] ?? 0) > 1): ?>
                    <nav class="feedback-pagination" aria-label="<?= e(__('phase14.search.pagination')) ?>">
                        <?php if ((int) $pagination['page'] > 1): ?>
                            <a class="student-page-link" href="<?= e($baseUrl(['page' => (int) $pagination['page'] - 1])) ?>" rel="prev"><?= icon('chevron-right') ?><span class="visually-hidden"><?= e(__('phase14.common.previous')) ?></span></a>
                        <?php endif; ?>
                        <span><?= e(__('phase14.common.page_of', ['page' => (int) $pagination['page'], 'pages' => (int) $pagination['pages']])) ?></span>
                        <?php if ((int) $pagination['page'] < (int) $pagination['pages']): ?>
                            <a class="student-page-link" href="<?= e($baseUrl(['page' => (int) $pagination['page'] + 1])) ?>" rel="next"><?= icon('chevron-left') ?><span class="visually-hidden"><?= e(__('phase14.common.next')) ?></span></a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
