<?php

declare(strict_types=1);

/** @var array<string, mixed> $report */
/** @var string $name */

$metrics  = (array) ($report['metrics'] ?? []);
$courses  = (array) ($report['courses'] ?? []);
$activity = (array) ($report['activity'] ?? []);
$localized = static fn (array $row): string => (string) ($row['title_ar'] ?? '');
$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y', strtotime((string) $date)) : '';
$value = static fn (string $key, string $fallback = '—'): string => array_key_exists($key, $metrics) && $metrics[$key] !== null
    ? (string) $metrics[$key]
    : $fallback;
?>
<section class="section instructor-dashboard">
    <div class="nv-container">
        <?php require __DIR__ . '/_nav.php'; ?>

        <header class="student-page-head">
            <span class="eyebrow"><?= e(__('phase14.instructor.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('phase14.instructor.hello', ['name' => $name !== '' ? $name : __('phase14.instructor.default_name')])) ?></h1>
            <p class="section-lead"><?= e(__('phase14.instructor.lead')) ?></p>
        </header>

        <div class="metric-grid">
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.metrics.courses')) ?></span>
                <strong><?= e($value('courses')) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.metrics.students')) ?></span>
                <strong><?= e($value('students')) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.metrics.completions')) ?></span>
                <strong><?= e($value('completions')) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.metrics.questions')) ?></span>
                <strong><?= e($value('open_questions', __('phase14.common.not_available'))) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.metrics.reviews')) ?></span>
                <strong><?= e($value('reviews', __('phase14.common.not_available'))) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.metrics.rating')) ?></span>
                <strong><?= e($metrics['avg_rating'] !== null ? (string) $metrics['avg_rating'] : __('phase14.common.not_available')) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.metrics.announcements')) ?></span>
                <strong><?= e($value('announcements', __('phase14.common.not_available'))) ?></strong>
            </article>
        </div>

        <?php if (isset($insights)): ?>
            <?php $insightsScope = 'instructor'; require __DIR__ . '/../partials/learning_insights.php'; ?>
        <?php endif; ?>

        <section class="workspace-section" aria-labelledby="instructor-courses-title">
            <header class="workspace-section-head">
                <h2 id="instructor-courses-title"><?= e(__('phase14.instructor.courses')) ?></h2>
            </header>
            <?php if ($courses === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.instructor.no_courses')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="nv-table">
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('phase14.instructor.table.course')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.table.status')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.table.students')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.table.completions')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.table.progress')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.table.questions')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.table.rating')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.table.actions')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courses as $course): ?>
                                <tr>
                                    <td>
                                        <a href="<?= e(url('courses/' . (string) $course['slug'])) ?>"><?= e($localized($course)) ?></a>
                                        <small><?= e((string) (int) $course['lesson_count']) ?> <?= e(__('phase14.instructor.lessons_short')) ?></small>
                                    </td>
                                    <td><span class="badge-nv <?= (string) $course['status'] === 'published' ? 'ok' : '' ?>"><?= e(__('phase14.instructor.status.' . (string) $course['status'], [])) ?></span></td>
                                    <td><?= e((string) (int) $course['students']) ?></td>
                                    <td><?= e((string) (int) $course['completions']) ?></td>
                                    <td>
                                        <div class="student-progress student-progress-sm" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= e((string) (int) $course['progress']) ?>">
                                            <span style="width: <?= e((string) (int) $course['progress']) ?>%"></span>
                                        </div>
                                        <small><?= e((string) (int) $course['progress']) ?>%</small>
                                    </td>
                                    <td><?= e((string) (int) $course['open_questions']) ?></td>
                                    <td><?= e($course['avg_rating'] !== null ? (string) $course['avg_rating'] : '—') ?></td>
                                    <td>
                                        <a class="link-btn" href="<?= e(url('instructor/courses/' . (int) $course['id'] . '/announcements')) ?>">
                                            <?= e(__('phase14.instructor.manage_announcements')) ?>
                                        </a>
                                        <a class="link-btn" href="<?= e(url('instructor/courses/' . (int) $course['id'] . '/students')) ?>">
                                            <?= e(__('course_students.title')) ?>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="workspace-section" aria-labelledby="instructor-activity-title">
            <header class="workspace-section-head">
                <h2 id="instructor-activity-title"><?= e(__('phase14.instructor.activity')) ?></h2>
            </header>
            <?php if ($activity === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.instructor.no_activity')) ?></p>
            <?php else: ?>
                <ul class="workspace-list activity-list">
                    <?php foreach ($activity as $row): ?>
                        <li>
                            <span class="activity-dot activity-dot-<?= e((string) $row['type']) ?>"></span>
                            <span>
                                <span class="workspace-list-title"><?= e((string) $row['text']) ?></span>
                                <small>
                                    <?= e($row['type'] === 'question' ? __('phase14.instructor.new_question') : __('phase14.instructor.new_enrollment')) ?>
                                    · <?= e((string) $row['course']) ?>
                                </small>
                            </span>
                            <time datetime="<?= e((string) $row['date']) ?>"><?= e($fmtDate($row['date'])) ?></time>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
</section>
