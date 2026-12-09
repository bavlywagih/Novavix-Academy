<?php

declare(strict_types=1);

/** @var string $active */
/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, filter: string, page: int} $query */
/** @var array{all: int, in_progress: int, not_started: int, completed: int} $counts */
/** @var int $enrolledTotal */

$hasCourses = $enrolledTotal > 0;
?>
<section class="section student-page student-courses-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('student.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('student.courses.title')) ?></h1>
                <p class="section-lead"><?= e(__('student.courses.lead')) ?></p>
            </div>
            <div class="student-hero-actions">
                <a class="btn btn-ghost" href="<?= e(url('courses')) ?>">
                    <?= icon('layers', 'btn-icon') ?><?= e(__('student.dashboard.browse')) ?>
                </a>
            </div>
        </header>

        <?php require __DIR__ . '/_nav.php'; ?>

        <?php if (!$hasCourses): ?>
            <div class="student-empty">
                <span class="student-empty-icon"><?= icon('layers') ?></span>
                <h2><?= e(__('student.dashboard.empty_title')) ?></h2>
                <p><?= e(__('student.dashboard.empty_lead')) ?></p>
                <div class="student-empty-actions">
                    <a class="btn btn-nv" href="<?= e(url('courses')) ?>">
                        <?= icon('layers', 'btn-icon') ?><?= e(__('student.dashboard.empty_cta')) ?>
                    </a>
                </div>
            </div>
        <?php else: ?>
            <form class="student-course-search" method="get" action="<?= e(url('student/courses')) ?>" data-course-search>
                <label class="visually-hidden" for="student-course-q"><?= e(__('student.courses.search_label')) ?></label>
                <div class="student-course-search-field">
                    <?= icon('search', 'student-course-search-icon') ?>
                    <input id="student-course-q" type="search" name="q" value="<?= e((string) $query['q']) ?>"
                           placeholder="<?= e(__('student.courses.search_placeholder')) ?>" autocomplete="off"
                           maxlength="100" data-course-search-input>
                </div>
                <?php if ((string) $query['filter'] !== 'all'): ?>
                    <input type="hidden" name="filter" value="<?= e((string) $query['filter']) ?>" data-course-filter-input>
                <?php else: ?>
                    <input type="hidden" name="filter" value="all" data-course-filter-input>
                <?php endif; ?>
                <button class="btn btn-nv" type="submit"><?= e(__('student.courses.search')) ?></button>
                <a class="btn btn-ghost" href="<?= e(url('student/courses')) ?>" data-course-reset<?= (string) $query['q'] === '' ? ' hidden' : '' ?>>
                    <?= e(__('student.courses.clear')) ?>
                </a>
            </form>

            <p class="student-course-loading" data-course-loading aria-live="polite" hidden>
                <?= e(__('student.courses.loading')) ?>
            </p>

            <div class="student-course-error" role="alert" data-course-error hidden>
                <span><?= e(__('student.courses.error')) ?></span>
                <button class="btn btn-ghost" type="button" data-course-retry><?= e(__('student.courses.retry')) ?></button>
            </div>

            <div data-course-results data-endpoint="<?= e(url('student/courses/data')) ?>">
                <?= \App\Core\View::render('student._course_results', [
                    'items'         => $items,
                    'pagination'    => $pagination,
                    'query'         => $query,
                    'counts'        => $counts,
                    'enrolledTotal' => $enrolledTotal,
                ]) ?>
            </div>
        <?php endif; ?>
    </div>
</section>
