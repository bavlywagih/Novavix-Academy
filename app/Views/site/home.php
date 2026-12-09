<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $categories */
/** @var array{courses: int, lessons: int, students: int, instructors: int, views: int} $stats */
/** @var array<string, array<int, array<string, mixed>>> $rails */
/** @var array<int, array<string, mixed>> $paths */
/** @var bool $hasCourses */

$categories  = is_array($categories ?? null) ? $categories : [];
$stats       = is_array($stats ?? null) ? $stats : [];
$rails       = is_array($rails ?? null) ? $rails : [];
$paths       = is_array($paths ?? null) ? $paths : [];
$hasCourses  = (bool) ($hasCourses ?? false);

$railMeta = [
    'featured' => ['eyebrow' => 'home.rails.featured.eyebrow', 'title' => 'home.rails.featured.title', 'lead' => 'home.rails.featured.lead'],
    'newest'   => ['eyebrow' => 'home.rails.newest.eyebrow', 'title' => 'home.rails.newest.title', 'lead' => 'home.rails.newest.lead'],
    'views'    => ['eyebrow' => 'home.rails.views.eyebrow', 'title' => 'home.rails.views.title', 'lead' => 'home.rails.views.lead'],
    'free'     => ['eyebrow' => 'home.rails.free.eyebrow', 'title' => 'home.rails.free.title', 'lead' => 'home.rails.free.lead'],
];

$statMeta = [
    ['key' => 'courses', 'icon' => 'layers', 'label' => 'home.stats.courses'],
    ['key' => 'lessons', 'icon' => 'play', 'label' => 'home.stats.lessons'],
    ['key' => 'students', 'icon' => 'users', 'label' => 'home.stats.students'],
    ['key' => 'instructors', 'icon' => 'award', 'label' => 'home.stats.instructors'],
];
?>
<section class="home-hero" aria-labelledby="home-hero-title">
    <div class="home-hero-bg" aria-hidden="true"></div>

    <div class="nv-container home-hero-inner">
        <span class="eyebrow"><?= e(__('home.education.eyebrow')) ?></span>

        <h1 id="home-hero-title" class="home-hero-title">
            <?= e(__('home.education.title_1')) ?>
            <span class="grad-text"><?= e(__('home.education.title_2')) ?></span>
        </h1>

        <p class="home-hero-lead"><?= e(__('home.education.lead')) ?></p>

        <form class="home-search" method="get" action="<?= e(url('courses')) ?>" role="search">
            <div class="field-nv home-search-field">
                <label for="home-q"><?= e(__('home.education.search_label')) ?></label>
                <input type="search" id="home-q" name="q" maxlength="<?= (int) \App\Services\AdminCourses::MAX_SEARCH_LENGTH ?>"
                       placeholder="<?= e(__('home.education.search_placeholder')) ?>" autocomplete="off">
            </div>

            <div class="field-nv home-search-select">
                <label for="home-category"><?= e(__('home.education.category_label')) ?></label>
                <select id="home-category" name="category">
                    <option value=""><?= e(__('home.education.all_categories')) ?></option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= e($category['slug']) ?>"><?= e($category['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <button class="btn btn-nv home-search-submit" type="submit">
                <?= e(__('home.education.search_button')) ?>
            </button>
        </form>

        <div class="home-hero-actions">
            <a class="btn btn-ghost" href="<?= e(url('courses')) ?>"><?= e(__('home.education.browse')) ?></a>
            <a class="home-hero-link" href="#home-categories">
                <?= e(__('home.education.categories_link')) ?>
                <?= icon('arrow-down', 'btn-icon') ?>
            </a>
        </div>
    </div>
</section>

<section class="home-stats-section" aria-label="<?= e(__('home.stats.label')) ?>">
    <div class="nv-container home-stats">
        <?php foreach ($statMeta as $stat): ?>
            <div class="home-stat">
                <span class="home-stat-icon"><?= icon($stat['icon']) ?></span>
                <strong class="home-stat-value"><?= e(number_format((int) ($stats[$stat['key']] ?? 0))) ?></strong>
                <span class="home-stat-label"><?= e(__($stat['label'])) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<section class="section home-categories" id="home-categories" aria-labelledby="home-categories-title">
    <div class="nv-container">
        <header class="section-head">
            <span class="eyebrow"><?= e(__('home.categories.eyebrow')) ?></span>
            <h2 id="home-categories-title" class="section-title"><?= e(__('home.categories.title')) ?></h2>
            <p class="section-lead"><?= e(__('home.categories.lead')) ?></p>
        </header>

        <?php if ($categories === []): ?>
            <p class="section-lead"><?= e(__('home.categories.empty')) ?></p>
        <?php else: ?>
            <div class="home-category-grid">
                <?php foreach ($categories as $category): ?>
                    <a class="home-category-card" href="<?= e(url('courses') . '?category=' . rawurlencode($category['slug'])) ?>">
                        <span class="home-category-icon"><?= icon($category['icon']) ?></span>
                        <span class="home-category-body">
                            <strong><?= e($category['title']) ?></strong>
                            <small><?= e(__('home.categories.count', ['count' => (int) $category['courses_count']])) ?></small>
                        </span>
                        <?= icon(is_rtl() ? 'chevron-left' : 'chevron-right', 'home-category-arrow') ?>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="section home-features" id="home-features" aria-labelledby="home-features-title">
    <div class="nv-container">
        <header class="section-head">
            <span class="eyebrow"><?= e(__('home.features.eyebrow')) ?></span>
            <h2 id="home-features-title" class="section-title"><?= e(__('home.features.title')) ?></h2>
            <p class="section-lead"><?= e(__('home.features.lead')) ?></p>
        </header>

        <div class="home-feature-grid">
            <?php foreach (lang_array('home.features.items') as $feature): ?>
                <article class="home-feature-card">
                    <span class="home-feature-icon"><?= icon((string) ($feature['icon'] ?? 'spark')) ?></span>
                    <h3><?= e((string) ($feature['title'] ?? '')) ?></h3>
                    <p><?= e((string) ($feature['text'] ?? '')) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<?php if (!$hasCourses): ?>
    <section class="section home-empty" aria-labelledby="home-empty-title">
        <div class="nv-container">
            <div class="catalog-empty">
                <h2 id="home-empty-title"><?= e(__('home.empty.title')) ?></h2>
                <p><?= e(__('home.empty.lead')) ?></p>
                <a class="btn btn-nv" href="<?= e(url('courses')) ?>"><?= e(__('home.education.browse')) ?></a>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php if ($paths !== []): ?>
    <section class="section home-paths" id="home-paths" aria-labelledby="home-paths-title">
        <div class="nv-container">
            <header class="section-head home-rail-head">
                <div>
                    <span class="eyebrow"><?= e(__('home.paths.eyebrow')) ?></span>
                    <h2 id="home-paths-title" class="section-title"><?= e(__('home.paths.title')) ?></h2>
                    <p class="section-lead"><?= e(__('home.paths.lead')) ?></p>
                </div>
                <a class="home-rail-more" href="<?= e(url('paths')) ?>">
                    <span><?= e(__('home.paths.all')) ?></span>
                    <?= icon(is_rtl() ? 'arrow-left' : 'arrow-up-right', 'btn-icon') ?>
                </a>
            </header>

            <div class="paths-grid home-paths-grid">
                <?php foreach ($paths as $item): ?>
                    <?= \App\Core\View::render('paths._card', ['item' => $item]) ?>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php foreach ($rails as $mode => $items): ?>
    <?php if ($items === [] || !isset($railMeta[$mode])) { continue; } ?>
    <section class="section home-rail home-rail-<?= e($mode) ?>" aria-labelledby="home-rail-<?= e($mode) ?>">
        <div class="nv-container">
            <header class="section-head home-rail-head">
                <div>
                    <span class="eyebrow"><?= e(__($railMeta[$mode]['eyebrow'])) ?></span>
                    <h2 id="home-rail-<?= e($mode) ?>" class="section-title"><?= e(__($railMeta[$mode]['title'])) ?></h2>
                    <p class="section-lead"><?= e(__($railMeta[$mode]['lead'])) ?></p>
                </div>
                <a class="home-rail-more" href="<?= e(url('courses')) ?>">
                    <span><?= e(__('home.rails.all')) ?></span>
                    <?= icon(is_rtl() ? 'arrow-left' : 'arrow-up-right', 'btn-icon') ?>
                </a>
            </header>

            <div class="course-grid home-rail-grid">
                <?php foreach ($items as $item): ?>
                    <?= \App\Core\View::render('courses._card', ['item' => $item]) ?>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
<?php endforeach; ?>

<section class="section home-cta" aria-labelledby="home-cta-title">
    <div class="nv-container">
        <div class="home-cta-panel">
            <span class="eyebrow"><?= e(__('home.cta.eyebrow')) ?></span>
            <h2 id="home-cta-title" class="section-title"><?= e(__('home.cta.title')) ?></h2>
            <p class="section-lead"><?= e(__('home.cta.lead')) ?></p>
            <div class="home-cta-actions">
                <a class="btn btn-nv" href="<?= e(url('courses')) ?>">
                    <?= icon('layers', 'btn-icon') ?><?= e(__('home.cta.primary')) ?>
                </a>
                <a class="btn btn-ghost" href="<?= e(url('paths')) ?>">
                    <?= icon('route', 'btn-icon') ?><?= e(__('home.cta.secondary')) ?>
                </a>
            </div>
        </div>
    </div>
</section>
