<?php

declare(strict_types=1);

/** @var array<string, mixed> $seo */
/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, level: string, category: string, sort: string, page: int} $query */
/** @var string $summary */
/** @var array<int, array{value: string, label: string}> $levels */
/** @var array<int, array{slug: string, title: string, icon: string, paths_count: int}> $categories */
/** @var array<int, array{value: string, label: string}> $sorts */
/** @var bool $loadError */

$grid = \App\Core\View::render('paths._grid', [
    'items'      => $items,
    'pagination' => $pagination,
    'query'      => $query,
    'summary'    => $summary,
    'loadError'  => $loadError,
]);
?>
<section class="section paths-hero">
    <div class="nv-container">
        <header class="paths-hero-copy">
            <span class="eyebrow"><?= e(__('paths.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('paths.title')) ?></h1>
            <p class="section-lead"><?= e(__('paths.lead')) ?></p>
        </header>

        <form class="paths-filter-form" method="get" action="<?= e(url('paths')) ?>" data-paths-form role="search">
            <div class="paths-search-bar">
                <label class="visually-hidden" for="paths-q"><?= e(__('paths.search_label')) ?></label>
                <span class="paths-search-icon" aria-hidden="true"><?= icon('target') ?></span>
                <input type="search" id="paths-q" name="q" value="<?= e($query['q']) ?>"
                       maxlength="<?= (int) \App\Services\PathCatalog::MAX_SEARCH_LENGTH ?>"
                       placeholder="<?= e(__('paths.search_placeholder')) ?>" autocomplete="off">
                <button class="btn btn-nv paths-search-submit" type="submit">
                    <?= e(__('paths.search_button')) ?>
                </button>
            </div>

            <div class="paths-filter-row">
                <div class="field-nv paths-filter">
                    <label for="paths-category"><?= e(__('paths.category_label')) ?></label>
                    <select id="paths-category" name="category">
                        <option value=""><?= e(__('paths.all_categories')) ?></option>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?= e($category['slug']) ?>"<?= $query['category'] === $category['slug'] ? ' selected' : '' ?>>
                                <?= e($category['title']) ?> (<?= (int) $category['paths_count'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field-nv paths-filter">
                    <label for="paths-level"><?= e(__('paths.level_label')) ?></label>
                    <select id="paths-level" name="level">
                        <option value=""><?= e(__('paths.all_levels')) ?></option>
                        <?php foreach ($levels as $level): ?>
                            <option value="<?= e($level['value']) ?>"<?= $query['level'] === $level['value'] ? ' selected' : '' ?>>
                                <?= e($level['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field-nv paths-filter">
                    <label for="paths-sort"><?= e(__('paths.sort_label')) ?></label>
                    <select id="paths-sort" name="sort">
                        <?php foreach ($sorts as $sort): ?>
                            <option value="<?= e($sort['value']) ?>"<?= $query['sort'] === $sort['value'] ? ' selected' : '' ?>>
                                <?= e($sort['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="paths-filter-actions">
                    <button class="btn btn-nv paths-filter-submit" type="submit"><?= e(__('paths.apply')) ?></button>
                    <a class="btn btn-ghost" href="<?= e(url('paths')) ?>" data-paths-reset>
                        <?= e(__('paths.reset')) ?>
                    </a>
                </div>
            </div>
        </form>
    </div>
</section>

<section class="section paths-catalog">
    <div class="nv-container">
        <p class="catalog-loading" data-paths-loading hidden><?= e(__('paths.loading')) ?></p>

        <div class="catalog-error" data-paths-error hidden role="alert">
            <div>
                <strong><?= e(__('paths.error_title')) ?></strong>
                <p><?= e(__('paths.error_lead')) ?></p>
            </div>
            <button class="btn btn-ghost" type="button" data-paths-retry><?= e(__('paths.retry')) ?></button>
        </div>

        <div class="paths-results" id="paths-results" data-paths-results
             data-endpoint="<?= e(url('paths/data')) ?>" aria-busy="false">
            <?= $grid ?>
        </div>
    </div>
</section>
