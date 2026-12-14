<?php

declare(strict_types=1);

/** @var array<string, mixed> $result */
/** @var string $query */
/** @var string $type */
/** @var array<string, string> $filters */
/** @var array<int, string> $recent */
/** @var array<int, string> $levels */
/** @var array<int, array<string, mixed>> $categories */
/** @var bool $signedIn */

$signedIn = (bool) ($signedIn ?? false);
$groups = (array) ($result['groups'] ?? []);
$types  = [
    'all'         => __('phase14.search.types.all'),
    'courses'     => __('phase14.search.types.courses'),
    'instructors' => __('phase14.search.types.instructors'),
    'paths'       => __('phase14.search.types.paths'),
    'categories'  => __('phase14.search.types.categories'),
    'lessons'     => __('phase14.search.types.lessons'),
];

if ($signedIn) {
    $types['questions'] = __('phase14.search.types.questions');
}
$queryUrl = static function (array $overrides = []) use ($query, $type, $filters): string {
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
<section class="section search-page">
    <div class="nv-container">
        <header class="search-hero">
            <span class="eyebrow"><?= e(__('phase14.search.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('phase14.search.title')) ?></h1>
            <p class="section-lead"><?= e(__('phase14.search.lead')) ?></p>

            <form class="search-page-form" method="get" action="<?= e(url('search')) ?>" role="search" data-search-page-form
                  data-search-endpoint="<?= e(url('search/data')) ?>">
                <div class="search-input-wrap">
                    <?= icon('search', 'search-input-icon') ?>
                    <input class="form-control" type="search" name="q" value="<?= e($query) ?>" maxlength="80"
                           placeholder="<?= e(__('phase14.search.placeholder')) ?>"
                           aria-label="<?= e(__('phase14.search.placeholder')) ?>"
                           autocomplete="off" data-search-input>
                    <input type="hidden" name="type" value="<?= e($type) ?>">
                </div>
                <button class="btn btn-nv" type="submit"><?= e(__('phase14.search.submit')) ?></button>
            </form>

            <div class="search-filters">
                <form method="get" action="<?= e(url('search')) ?>" class="search-filter-form">
                    <input type="hidden" name="q" value="<?= e($query) ?>">
                    <input type="hidden" name="type" value="<?= e($type) ?>">
                    <label>
                        <span><?= e(__('phase14.search.filters.category')) ?></span>
                        <select class="form-select form-select-sm" name="category">
                            <option value=""><?= e(__('phase14.search.filters.any')) ?></option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= e((string) $category['slug']) ?>" <?= ($filters['category'] ?? '') === (string) $category['slug'] ? 'selected' : '' ?>>
                                    <?= e((string) $category['title']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>
                        <span><?= e(__('phase14.search.filters.level')) ?></span>
                        <select class="form-select form-select-sm" name="level">
                            <option value=""><?= e(__('phase14.search.filters.any')) ?></option>
                            <?php foreach ($levels as $level): ?>
                                <option value="<?= e($level) ?>" <?= ($filters['level'] ?? '') === $level ? 'selected' : '' ?>>
                                    <?= e(__('admin.courses.levels.' . $level)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>
                        <span><?= e(__('phase14.search.filters.price')) ?></span>
                        <select class="form-select form-select-sm" name="price">
                            <option value=""><?= e(__('phase14.search.filters.any')) ?></option>
                            <option value="free" <?= ($filters['price'] ?? '') === 'free' ? 'selected' : '' ?>><?= e(__('course_catalog.price_free')) ?></option>
                            <option value="paid" <?= ($filters['price'] ?? '') === 'paid' ? 'selected' : '' ?>><?= e(__('course_catalog.price_paid')) ?></option>
                        </select>
                    </label>
                    <label>
                        <span><?= e(__('phase14.search.filters.duration')) ?></span>
                        <select class="form-select form-select-sm" name="duration">
                            <option value=""><?= e(__('phase14.search.filters.any')) ?></option>
                            <option value="short" <?= ($filters['duration'] ?? '') === 'short' ? 'selected' : '' ?>><?= e(__('course_catalog.duration_short')) ?></option>
                            <option value="medium" <?= ($filters['duration'] ?? '') === 'medium' ? 'selected' : '' ?>><?= e(__('course_catalog.duration_medium')) ?></option>
                            <option value="long" <?= ($filters['duration'] ?? '') === 'long' ? 'selected' : '' ?>><?= e(__('course_catalog.duration_long')) ?></option>
                        </select>
                    </label>
                    <div class="search-filter-actions">
                        <button class="btn btn-ghost btn-sm" type="submit"><?= e(__('phase14.search.filters.apply')) ?></button>
                        <a class="btn btn-ghost btn-sm" href="<?= e(url('search') . ($query !== '' ? '?q=' . rawurlencode($query) : '')) ?>"><?= e(__('phase14.search.filters.reset')) ?></a>
                    </div>
                </form>
            </div>

            <?php if ($recent !== []): ?>
                <div class="search-recent">
                    <span><?= e(__('phase14.search.recent')) ?></span>
                    <?php foreach ($recent as $term): ?>
                        <a class="search-recent-chip" href="<?= e(url('search') . '?q=' . rawurlencode($term)) ?>"><?= e($term) ?></a>
                    <?php endforeach; ?>
                    <form method="post" action="<?= e(url('search/recent/clear')) ?>">
                        <?= csrf_field() ?>
                        <button class="link-btn" type="submit"><?= e(__('phase14.search.clear_recent')) ?></button>
                    </form>
                </div>
            <?php endif; ?>
        </header>

        <nav class="search-tabs" aria-label="<?= e(__('phase14.search.types_label')) ?>">
            <?php foreach ($types as $key => $label): ?>
                <?php $count = $key === 'all'
                    ? array_sum(array_map(static fn (array $group): int => (int) ($group['total'] ?? 0), $groups))
                    : (int) ($groups[$key]['total'] ?? 0); ?>
                <a class="search-tab<?= $type === $key ? ' is-active' : '' ?>"
                   href="<?= e($queryUrl(['type' => $key, 'page' => ''])) ?>"
                   <?= $type === $key ? 'aria-current="page"' : '' ?>>
                    <?= e((string) $label) ?>
                    <?php if ($query !== ''): ?><span class="search-tab-count"><?= e((string) $count) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="search-results" data-search-results>
            <?php require __DIR__ . '/_results.php'; ?>
        </div>
    </div>
</section>
