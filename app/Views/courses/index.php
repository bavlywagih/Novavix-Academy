<?php

declare(strict_types=1);

/** @var array<string, mixed> $seo */
/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, level: string, category: string, price: string, duration: string, sort: string, page: int} $query */
/** @var string $summary */
/** @var array<int, array{value: string, label: string}> $levels */
/** @var array<int, array{id: int, slug: string, title: string, icon: string, courses_count: int}> $categories */
/** @var array<int, array{value: string, label: string}> $prices */
/** @var array<int, array{value: string, label: string}> $durations */
/** @var array<int, array{value: string, label: string}> $sorts */
/** @var bool $loadError */

$grid = \App\Core\View::render('courses._catalog_grid', [
    'items'      => $items,
    'pagination' => $pagination,
    'query'      => $query,
    'summary'    => $summary,
    'loadError'  => $loadError,
]);
?>
<section class="section course-catalog">
    <div class="nv-container">
        <header class="catalog-head">
            <span class="eyebrow"><?= e(__('course_catalog.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('course_catalog.title')) ?></h1>
            <p class="section-lead"><?= e(__('course_catalog.lead')) ?></p>
        </header>

        <form class="catalog-filters" method="get" action="<?= e(url('courses')) ?>" data-catalog-form role="search">
            <div class="field-nv catalog-search">
                <label for="catalog-q"><?= e(__('course_catalog.search_label')) ?></label>
                <input type="search" id="catalog-q" name="q" value="<?= e($query['q']) ?>"
                       maxlength="<?= (int) \App\Services\AdminCourses::MAX_SEARCH_LENGTH ?>"
                       placeholder="<?= e(__('course_catalog.search_placeholder')) ?>" autocomplete="off">
            </div>
            <div class="field-nv catalog-level">
                <label for="catalog-category"><?= e(__('course_catalog.category_label')) ?></label>
                <select id="catalog-category" name="category">
                    <option value=""><?= e(__('course_catalog.all_categories')) ?></option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= e($category['slug']) ?>"<?= $query['category'] === $category['slug'] ? ' selected' : '' ?>>
                            <?= e($category['title']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field-nv catalog-level">
                <label for="catalog-level"><?= e(__('course_catalog.level_label')) ?></label>
                <select id="catalog-level" name="level">
                    <option value=""><?= e(__('course_catalog.all_levels')) ?></option>
                    <?php foreach ($levels as $level): ?>
                        <option value="<?= e($level['value']) ?>"<?= $query['level'] === $level['value'] ? ' selected' : '' ?>>
                            <?= e($level['label']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field-nv catalog-level">
                <label for="catalog-price"><?= e(__('course_catalog.price_label')) ?></label>
                <select id="catalog-price" name="price">
                    <?php foreach ($prices as $price): ?>
                        <option value="<?= e($price['value']) ?>"<?= $query['price'] === $price['value'] ? ' selected' : '' ?>>
                            <?= e($price['label']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field-nv catalog-level">
                <label for="catalog-duration"><?= e(__('course_catalog.duration_label')) ?></label>
                <select id="catalog-duration" name="duration">
                    <?php foreach ($durations as $duration): ?>
                        <option value="<?= e($duration['value']) ?>"<?= $query['duration'] === $duration['value'] ? ' selected' : '' ?>>
                            <?= e($duration['label']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field-nv catalog-level">
                <label for="catalog-sort"><?= e(__('course_catalog.sort_label')) ?></label>
                <select id="catalog-sort" name="sort">
                    <?php foreach ($sorts as $sort): ?>
                        <option value="<?= e($sort['value']) ?>"<?= $query['sort'] === $sort['value'] ? ' selected' : '' ?>>
                            <?= e($sort['label']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="catalog-filter-actions">
                <button class="btn btn-nv" type="submit"><?= e(__('course_catalog.apply')) ?></button>
                <a class="btn btn-ghost" href="<?= e(url('courses')) ?>" data-catalog-reset>
                    <?= e(__('course_catalog.reset')) ?>
                </a>
            </div>
        </form>

        <p class="catalog-loading" data-catalog-loading hidden><?= e(__('course_catalog.loading')) ?></p>

        <div class="catalog-error" data-catalog-error hidden role="alert">
            <div>
                <strong><?= e(__('course_catalog.error_title')) ?></strong>
                <p><?= e(__('course_catalog.error_lead')) ?></p>
            </div>
            <button class="btn btn-ghost" type="button" data-catalog-retry><?= e(__('course_catalog.retry')) ?></button>
        </div>

        <div class="catalog-results" id="catalog-results" data-catalog-results
             data-endpoint="<?= e(url('courses/data')) ?>" aria-busy="false">
            <?= $grid ?>
        </div>
    </div>
</section>
