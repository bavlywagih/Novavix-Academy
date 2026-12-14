<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $categories */
/** @var array{courses: int, lessons: int, students: int, instructors: int, views: int} $stats */
/** @var array<string, array<int, array<string, mixed>>> $rails */
/** @var array<int, array<string, mixed>> $paths */
/** @var array<int, array<string, mixed>> $instructors */
/** @var array<int, array<string, mixed>> $reviews */
/** @var bool $hasCourses */
/** @var array<string, mixed> $nvTheme */

$categories  = is_array($categories ?? null) ? $categories : [];
$stats       = is_array($stats ?? null) ? $stats : [];
$rails       = is_array($rails ?? null) ? $rails : [];
$paths       = is_array($paths ?? null) ? $paths : [];
$instructors = is_array($instructors ?? null) ? $instructors : [];
$reviews     = is_array($reviews ?? null) ? $reviews : [];
$hasCourses  = (bool) ($hasCourses ?? false);
// Content views are rendered before the layout defines $nvTheme, so resolve the
// active theme here when the controller did not pass one explicitly.
$nvTheme     = is_array($nvTheme ?? null) ? $nvTheme : \App\Services\ThemeManager::current();
$nvThemeKey  = (string) ($nvTheme['key'] ?? 'base');
$nvIsFestive = $nvThemeKey === 'newyear2027';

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

$spotlight = $rails['featured'][0] ?? null;
$heroPoints = lang_array('home.hero.points');

$renderRail = static function (string $mode, array $items) use ($railMeta): void {
    if ($items === [] || !isset($railMeta[$mode])) {
        return;
    }
    ?>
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
                    <?= icon('arrow-left', 'btn-icon') ?>
                </a>
            </header>

            <div class="course-grid home-rail-grid">
                <?php foreach ($items as $item): ?>
                    <?= \App\Core\View::render('courses._card', ['item' => $item]) ?>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php
};

$stars = static function (int $rating): string {
    $rating = max(0, min(5, $rating));

    return str_repeat('★', $rating) . str_repeat('☆', 5 - $rating);
};
?>
<section class="home-hero" aria-labelledby="home-hero-title">
    <div class="home-hero-bg" aria-hidden="true"></div>

    <div class="nv-container home-hero-inner home-hero-solo">
        <div class="home-hero-copy">
            <span class="eyebrow"><?= e(__('home.education.eyebrow')) ?></span>
            <?php if ($nvIsFestive): ?>
                <span class="ny-hero-badge"><?= e(__('theme2027.hero_badge')) ?></span>
            <?php endif; ?>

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
                <a class="home-hero-link" href="#how-it-works">
                    <?= e(__('footer.how')) ?>
                    <?= icon('arrow-down', 'btn-icon') ?>
                </a>
            </div>

            <?php if ($heroPoints !== []): ?>
                <ul class="home-hero-points">
                    <?php foreach ($heroPoints as $point): ?>
                        <li><?= icon('check', 'home-point-icon') ?><span><?= e((string) $point) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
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
                        <?= icon('chevron-left', 'home-category-arrow') ?>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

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
                    <?= icon('arrow-left', 'btn-icon') ?>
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

<?php $renderRail('featured', $rails['featured'] ?? []); ?>

<?php if ($spotlight !== null): ?>
    <section class="section home-spotlight-section" aria-label="<?= e(__('home.spotlight.label')) ?>">
        <div class="nv-container">
            <aside class="home-spotlight home-spotlight-standalone" aria-labelledby="home-spotlight-title">
                <span class="eyebrow"><?= e(__('home.spotlight.label')) ?></span>
                <a class="home-spotlight-cover" href="<?= e((string) $spotlight['url']) ?>" tabindex="-1" aria-hidden="true">
                    <?php if ((string) $spotlight['cover_url'] !== ''): ?>
                        <img src="<?= e((string) $spotlight['cover_url']) ?>" alt="" width="480" height="270"
                             loading="lazy" decoding="async">
                    <?php else: ?>
                        <span class="home-spotlight-cover-empty"><?= icon('layers') ?></span>
                    <?php endif; ?>
                </a>
                <div class="home-spotlight-body">
                    <h2 id="home-spotlight-title">
                        <a href="<?= e((string) $spotlight['url']) ?>"><?= e((string) $spotlight['title']) ?></a>
                    </h2>
                    <?php if ((string) $spotlight['summary'] !== ''): ?>
                        <p><?= e((string) $spotlight['summary']) ?></p>
                    <?php endif; ?>
                    <ul class="home-spotlight-meta">
                        <?php if ((string) $spotlight['lessons_label'] !== ''): ?>
                            <li><?= icon('play', 'course-meta-icon') ?><?= e((string) $spotlight['lessons_label']) ?></li>
                        <?php endif; ?>
                        <?php if ((string) $spotlight['total_time'] !== ''): ?>
                            <li><?= icon('clock', 'course-meta-icon') ?><?= e((string) $spotlight['total_time']) ?></li>
                        <?php endif; ?>
                        <?php if ((string) $spotlight['instructor_name'] !== ''): ?>
                            <li><?= icon('users', 'course-meta-icon') ?><?= e((string) $spotlight['instructor_name']) ?></li>
                        <?php endif; ?>
                    </ul>
                    <div class="home-spotlight-foot">
                        <?php if ((string) $spotlight['price_display'] !== ''): ?>
                            <strong class="home-spotlight-price<?= $spotlight['is_free'] ? ' is-free' : '' ?>">
                                <?= e((string) $spotlight['price_display']) ?>
                            </strong>
                        <?php endif; ?>
                        <a class="btn btn-nv" href="<?= e((string) $spotlight['url']) ?>"><?= e(__('home.spotlight.cta')) ?></a>
                    </div>
                </div>
            </aside>
        </div>
    </section>
<?php endif; ?>

<?php
foreach ($rails as $mode => $items) {
    if ($mode === 'featured') {
        continue;
    }

    $renderRail($mode, $items);
}
?>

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

<section class="section home-how" id="how-it-works" aria-labelledby="home-how-title">
    <div class="nv-container">
        <header class="section-head">
            <span class="eyebrow"><?= e(__('home.how.eyebrow')) ?></span>
            <h2 id="home-how-title" class="section-title"><?= e(__('home.how.title')) ?></h2>
            <p class="section-lead"><?= e(__('home.how.lead')) ?></p>
        </header>

        <ol class="home-how-grid">
            <?php foreach (lang_array('home.how.steps') as $index => $step): ?>
                <li class="home-how-step">
                    <span class="home-how-number" aria-hidden="true"><?= e((string) ($index + 1)) ?></span>
                    <span class="home-how-icon"><?= icon((string) ($step['icon'] ?? 'spark')) ?></span>
                    <h3><?= e((string) ($step['title'] ?? '')) ?></h3>
                    <p><?= e((string) ($step['text'] ?? '')) ?></p>
                </li>
            <?php endforeach; ?>
        </ol>

        <div class="home-how-actions">
            <?php if (!\App\Services\Auth::check()): ?>
                <a class="btn btn-nv" href="<?= e(url('register')) ?>"><?= e(__('home.how.start')) ?></a>
            <?php endif; ?>
            <a class="btn btn-ghost" href="<?= e(url('courses')) ?>"><?= e(__('home.how.browse')) ?></a>
        </div>
    </div>
</section>

<?php if ($instructors !== []): ?>
    <section class="section home-instructors" id="home-instructors" aria-labelledby="home-instructors-title">
        <div class="nv-container">
            <header class="section-head">
                <span class="eyebrow"><?= e(__('home.instructors.eyebrow')) ?></span>
                <h2 id="home-instructors-title" class="section-title"><?= e(__('home.instructors.title')) ?></h2>
                <p class="section-lead"><?= e(__('home.instructors.lead')) ?></p>
            </header>

            <div class="home-instructor-grid">
                <?php foreach ($instructors as $instructor): ?>
                    <article class="home-instructor-card">
                        <span class="home-instructor-avatar" aria-hidden="true"><?= e((string) $instructor['initials']) ?></span>
                        <div class="home-instructor-body">
                            <h3><a href="<?= e((string) $instructor['url']) ?>"><?= e((string) $instructor['name']) ?></a></h3>
                            <?php if ((string) $instructor['headline'] !== ''): ?>
                                <p><?= e((string) $instructor['headline']) ?></p>
                            <?php endif; ?>
                            <ul class="home-instructor-meta">
                                <li><?= icon('layers', 'course-meta-icon') ?><?= e(__('home.instructors.courses', ['count' => (int) $instructor['course_count']])) ?></li>
                                <li><?= icon('users', 'course-meta-icon') ?><?= e(__('home.instructors.students', ['count' => (int) $instructor['students']])) ?></li>
                            </ul>
                            <a class="home-instructor-link" href="<?= e((string) $instructor['url']) ?>">
                                <?= e(__('home.instructors.open')) ?>
                                <?= icon('arrow-left', 'btn-icon') ?>
                            </a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php if ($reviews !== []): ?>
    <section class="section home-reviews" id="home-reviews" aria-labelledby="home-reviews-title">
        <div class="nv-container">
            <header class="section-head">
                <span class="eyebrow"><?= e(__('home.reviews.eyebrow')) ?></span>
                <h2 id="home-reviews-title" class="section-title"><?= e(__('home.reviews.title')) ?></h2>
                <p class="section-lead"><?= e(__('home.reviews.lead')) ?></p>
            </header>

            <div class="home-review-grid">
                <?php foreach ($reviews as $review): ?>
                    <article class="home-review-card">
                        <header>
                            <span class="home-review-avatar" aria-hidden="true"><?= e((string) $review['initial']) ?></span>
                            <div>
                                <strong><?= e((string) $review['student']) ?></strong>
                                <span class="home-review-stars" aria-label="<?= e(__('home.reviews.rating', ['rating' => (int) $review['rating']])) ?>">
                                    <?= e($stars((int) $review['rating'])) ?>
                                </span>
                            </div>
                        </header>
                        <blockquote><?= nl2br(e((string) $review['body'])) ?></blockquote>
                        <footer>
                            <span><?= e(__('home.reviews.course', ['course' => (string) $review['course']])) ?></span>
                            <a href="<?= e((string) $review['url']) ?>"><?= e(__('home.reviews.open')) ?></a>
                        </footer>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
<?php endif; ?>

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
