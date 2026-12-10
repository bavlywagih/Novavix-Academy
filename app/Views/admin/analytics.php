<?php

declare(strict_types=1);

/** @var array<string, mixed> $report */

$metrics = (array) ($report['metrics'] ?? []);
$trends  = (array) ($report['trends'] ?? []);
$series  = (array) ($report['series'] ?? ['labels' => [], 'enrollments' => [], 'completions' => []]);
$na      = (string) __('phase14.common.not_available');
$metricLabels = [
    'students'          => 'phase14.admin.metrics.students',
    'students_active'   => 'phase14.admin.metrics.students_active',
    'courses_published' => 'phase14.admin.metrics.courses_published',
    'courses_draft'     => 'phase14.admin.metrics.courses_draft',
    'enrollments'       => 'phase14.admin.metrics.enrollments',
    'completions'       => 'phase14.admin.metrics.completions',
    'lessons'           => 'phase14.admin.metrics.lessons',
    'paths'             => 'phase14.admin.metrics.paths',
    'lab_projects'      => 'phase14.admin.metrics.lab_projects',
    'open_questions'    => 'phase14.admin.metrics.open_questions',
    'reviews'           => 'phase14.admin.metrics.reviews',
    'avg_rating'        => 'phase14.admin.metrics.avg_rating',
];
$chartPayload = [
    'labels'      => array_values((array) ($series['labels'] ?? [])),
    'enrollments' => array_values((array) ($series['enrollments'] ?? [])),
    'completions' => array_values((array) ($series['completions'] ?? [])),
];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<section class="account-page admin-growth-page admin-analytics-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'analytics';
        require __DIR__ . '/partials/nav.php';
        ?>

        <header class="account-head">
            <div>
                <span class="eyebrow"><?= e(__('phase14.admin.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('phase14.admin.analytics_title')) ?></h1>
                <p class="section-lead"><?= e(__('phase14.admin.analytics_lead')) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url('admin/reviews')) ?>"><?= e(__('phase14.admin.reviews_title')) ?></a>
                <a class="btn btn-ghost" href="<?= e(url('admin/questions')) ?>"><?= e(__('phase14.admin.questions_title')) ?></a>
            </div>
        </header>

        <div class="metric-grid">
            <?php foreach ($metricLabels as $key => $label): ?>
                <?php $value = $metrics[$key] ?? null; ?>
                <article class="metric-card">
                    <span class="metric-label"><?= e(__($label)) ?></span>
                    <strong><?= e($value === null ? $na : (string) $value) ?></strong>
                </article>
            <?php endforeach; ?>
        </div>

        <?php $insightsScope = 'admin'; require __DIR__ . '/../partials/learning_insights.php'; ?>

        <section class="workspace-section" aria-labelledby="analytics-trends-title">
            <header class="workspace-section-head">
                <h2 id="analytics-trends-title"><?= e(__('phase14.admin.trends')) ?></h2>
            </header>
            <div class="table-wrap">
                <table class="nv-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('phase14.admin.period')) ?></th>
                            <th scope="col"><?= e(__('phase14.admin.metrics.students')) ?></th>
                            <th scope="col"><?= e(__('phase14.admin.metrics.enrollments')) ?></th>
                            <th scope="col"><?= e(__('phase14.admin.metrics.completions')) ?></th>
                            <th scope="col"><?= e(__('phase14.admin.metrics.reviews')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ([7, 30, 90] as $days): ?>
                            <?php $row = (array) ($trends[$days] ?? []); ?>
                            <tr>
                                <th scope="row"><?= e(__('phase14.admin.days', ['days' => $days])) ?></th>
                                <td><?= e((string) (int) ($row['new_students'] ?? 0)) ?></td>
                                <td><?= e((string) (int) ($row['enrollments'] ?? 0)) ?></td>
                                <td><?= e((string) (int) ($row['completions'] ?? 0)) ?></td>
                                <td><?= e(($row['reviews'] ?? null) === null ? $na : (string) (int) $row['reviews']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="workspace-section" aria-labelledby="analytics-chart-title">
            <header class="workspace-section-head">
                <h2 id="analytics-chart-title"><?= e(__('phase14.admin.series_title')) ?></h2>
                <div class="chart-legend">
                    <span><i class="chart-dot chart-dot-enroll"></i><?= e(__('phase14.admin.metrics.enrollments')) ?></span>
                    <span><i class="chart-dot chart-dot-complete"></i><?= e(__('phase14.admin.metrics.completions')) ?></span>
                </div>
            </header>
            <div class="analytics-chart" data-analytics-chart="<?= e(json_encode($chartPayload, $jsonFlags) ?: '{}') ?>">
                <p class="analytics-chart-fallback"><?= e(__('phase14.admin.series_note')) ?></p>
            </div>
        </section>
    </div>
</section>
