<?php

declare(strict_types=1);

/** @var string $active */
/** @var array<int, array<string, mixed>> $items */

$filters = [
    ['key' => 'all',        'label' => 'student.courses.filter_all'],
    ['key' => 'in_progress','label' => 'student.courses.filter_progress'],
    ['key' => 'not_started','label' => 'student.courses.filter_not_started'],
    ['key' => 'completed',  'label' => 'student.courses.filter_completed'],
];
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

        <?php if ($items === []): ?>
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
            <div class="student-filters" role="group" aria-label="<?= e(__('student.courses.filters_label')) ?>"
                 data-course-filters data-summary-template="<?= e(__('student.courses.showing')) ?>">
                <?php foreach ($filters as $filter): ?>
                    <button class="student-filter<?= $filter['key'] === 'all' ? ' is-active' : '' ?>" type="button"
                            data-course-filter="<?= e($filter['key']) ?>"
                            aria-pressed="<?= $filter['key'] === 'all' ? 'true' : 'false' ?>">
                        <?= e(__($filter['label'])) ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <p class="student-filter-summary" data-course-summary aria-live="polite">
                <?= e(__('student.courses.showing', ['shown' => count($items), 'total' => count($items)])) ?>
            </p>

            <div class="student-course-grid" data-course-list>
                <?php foreach ($items as $item): ?>
                    <?= \App\Core\View::render('student._course_card', ['item' => $item]) ?>
                <?php endforeach; ?>
            </div>

            <p class="student-muted student-filter-empty" data-course-filter-empty hidden>
                <?= e(__('student.courses.filter_empty')) ?>
            </p>
        <?php endif; ?>
    </div>
</section>
