<?php

declare(strict_types=1);

/** @var string $active */
/** @var string $firstName */
/** @var string $fullName */
/** @var array{courses: array<int, array<string, mixed>>, continue: array<int, array<string, mixed>>, activity: array<int, array<string, mixed>>, last_activity: array<string, mixed>|null, stats: array{courses: int, in_progress_courses: int, completed_courses: int, completed_lessons: int, total_lessons: int, percent: int}} $dashboard */
/** @var array{pending: int, review: int, paid: int, enrolled: int} $ordersSummary */

$stats = $dashboard['stats'];
$lastActivity = $dashboard['last_activity'] ?? null;
$ordersSummary = $ordersSummary ?? ['pending' => 0, 'review' => 0, 'paid' => 0, 'enrolled' => 0];
$hasOrders = ((int) $ordersSummary['pending'] + (int) $ordersSummary['review'] + (int) $ordersSummary['paid']) > 0;
$hasCourses = $dashboard['courses'] !== [];
$myCourses = array_slice($dashboard['courses'], 0, 6);
?>
<section class="section student-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('student.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('student.dashboard.greeting', ['name' => $firstName])) ?></h1>
                <p class="section-lead"><?= e(__('student.dashboard.lead')) ?></p>
                <?php if ($lastActivity !== null): ?>
                    <p class="student-last-activity">
                        <span><?= e(__('student.dashboard.last_activity')) ?>:</span>
                        <a href="<?= e((string) $lastActivity['url']) ?>"><?= e((string) $lastActivity['title']) ?></a>
                        <time dir="ltr" datetime="<?= e(str_replace(' ', 'T', (string) $lastActivity['at'])) ?>"><?= e((string) $lastActivity['at']) ?></time>
                    </p>
                <?php endif; ?>
            </div>
            <div class="student-hero-actions">
                <a class="btn btn-ghost" href="<?= e(url('courses')) ?>">
                    <?= icon('layers', 'btn-icon') ?><?= e(__('student.dashboard.browse')) ?>
                </a>
                <a class="btn btn-ghost" href="<?= e(url('student/profile')) ?>">
                    <?= icon('users', 'btn-icon') ?><?= e(__('student.nav.profile')) ?>
                </a>
            </div>
        </header>

        <?php require __DIR__ . '/_nav.php'; ?>

        <?php if ($hasOrders): ?>
            <section class="student-block student-orders-summary" aria-labelledby="student-orders-summary-title">
                <header class="student-block-head">
                    <div>
                        <h2 id="student-orders-summary-title" class="section-title"><?= e(__('student.orders.title')) ?></h2>
                        <p class="section-lead"><?= e(__('student.orders.lead')) ?></p>
                    </div>
                    <a class="student-block-link" href="<?= e(url('student/orders')) ?>">
                        <span><?= e(__('student.orders.view')) ?></span>
                        <?= icon(is_rtl() ? 'arrow-left' : 'arrow-up-right', 'btn-icon') ?>
                    </a>
                </header>
                <div class="student-stats">
                    <div class="student-stat">
                        <span class="student-stat-icon"><?= icon('clock') ?></span>
                        <strong><?= (int) $ordersSummary['pending'] ?></strong>
                        <span><?= e(__('student.orders.summary.pending')) ?></span>
                    </div>
                    <div class="student-stat">
                        <span class="student-stat-icon"><?= icon('receipt') ?></span>
                        <strong><?= (int) $ordersSummary['review'] ?></strong>
                        <span><?= e(__('student.orders.summary.review')) ?></span>
                    </div>
                    <div class="student-stat">
                        <span class="student-stat-icon"><?= icon('credit-card') ?></span>
                        <strong><?= (int) $ordersSummary['paid'] ?></strong>
                        <span><?= e(__('student.orders.summary.paid')) ?></span>
                    </div>
                    <div class="student-stat">
                        <span class="student-stat-icon"><?= icon('layers') ?></span>
                        <strong><?= (int) $ordersSummary['enrolled'] ?></strong>
                        <span><?= e(__('student.orders.summary.enrolled')) ?></span>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!$hasCourses): ?>
            <div class="student-empty">
                <span class="student-empty-icon"><?= icon('route') ?></span>
                <h2><?= e(__('student.dashboard.empty_title')) ?></h2>
                <p><?= e(__('student.dashboard.empty_lead')) ?></p>
                <div class="student-empty-actions">
                    <a class="btn btn-nv" href="<?= e(url('courses')) ?>">
                        <?= icon('layers', 'btn-icon') ?><?= e(__('student.dashboard.empty_cta')) ?>
                    </a>
                    <a class="btn btn-ghost" href="<?= e(url('paths')) ?>"><?= e(__('student.dashboard.empty_paths')) ?></a>
                </div>
            </div>
        <?php else: ?>
            <div class="student-stats">
                <div class="student-stat">
                    <span class="student-stat-icon"><?= icon('layers') ?></span>
                    <strong><?= (int) $stats['courses'] ?></strong>
                    <span><?= e(__('student.stats.courses')) ?></span>
                </div>
                <div class="student-stat">
                    <span class="student-stat-icon"><?= icon('play') ?></span>
                    <strong><?= (int) $stats['in_progress_courses'] ?></strong>
                    <span><?= e(__('student.stats.in_progress_courses')) ?></span>
                </div>
                <div class="student-stat">
                    <span class="student-stat-icon"><?= icon('award') ?></span>
                    <strong><?= (int) $stats['completed_courses'] ?></strong>
                    <span><?= e(__('student.stats.completed_courses')) ?></span>
                </div>
                <div class="student-stat">
                    <span class="student-stat-icon"><?= icon('check') ?></span>
                    <strong><?= (int) $stats['completed_lessons'] ?></strong>
                    <span><?= e(__('student.stats.completed_lessons')) ?></span>
                </div>
                <div class="student-stat student-stat-progress">
                    <span class="student-stat-icon"><?= icon('chart') ?></span>
                    <strong><?= (int) $stats['percent'] ?>%</strong>
                    <span><?= e(__('student.stats.overall')) ?></span>
                    <div class="student-progress" role="progressbar" aria-valuenow="<?= (int) $stats['percent'] ?>"
                         aria-valuemin="0" aria-valuemax="100" aria-label="<?= e(__('student.stats.overall')) ?>">
                        <span class="student-progress-bar" style="width: <?= (int) $stats['percent'] ?>%"></span>
                    </div>
                </div>
            </div>

            <?php if ($dashboard['continue'] !== []): ?>
                <section class="student-block" aria-labelledby="student-continue-title">
                    <header class="student-block-head">
                        <div>
                            <h2 id="student-continue-title" class="section-title"><?= e(__('student.dashboard.continue_title')) ?></h2>
                            <p class="section-lead"><?= e(__('student.dashboard.continue_lead')) ?></p>
                        </div>
                    </header>
                    <div class="student-continue-grid">
                        <?php foreach ($dashboard['continue'] as $item): ?>
                            <?= \App\Core\View::render('student._continue_card', ['item' => $item]) ?>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>

            <section class="student-block" aria-labelledby="student-courses-title">
                <header class="student-block-head">
                    <div>
                        <h2 id="student-courses-title" class="section-title"><?= e(__('student.dashboard.courses_title')) ?></h2>
                        <p class="section-lead"><?= e(__('student.dashboard.courses_lead')) ?></p>
                    </div>
                    <a class="student-block-link" href="<?= e(url('student/courses')) ?>">
                        <span><?= e(__('student.dashboard.all_courses')) ?></span>
                        <?= icon(is_rtl() ? 'arrow-left' : 'arrow-up-right', 'btn-icon') ?>
                    </a>
                </header>
                <div class="student-course-grid">
                    <?php foreach ($myCourses as $item): ?>
                        <?= \App\Core\View::render('student._course_card', ['item' => $item]) ?>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="student-block" aria-labelledby="student-activity-title">
                <header class="student-block-head">
                    <div>
                        <h2 id="student-activity-title" class="section-title"><?= e(__('student.dashboard.activity_title')) ?></h2>
                        <p class="section-lead"><?= e(__('student.dashboard.activity_lead')) ?></p>
                    </div>
                </header>

                <?php if ($dashboard['activity'] === []): ?>
                    <p class="student-muted"><?= e(__('student.dashboard.activity_empty')) ?></p>
                <?php else: ?>
                    <ul class="student-activity">
                        <?php foreach ($dashboard['activity'] as $activity): ?>
                            <li class="student-activity-item">
                                <span class="student-activity-icon is-<?= e((string) $activity['type']) ?>">
                                    <?= icon($activity['type'] === 'completed' ? 'check' : ($activity['type'] === 'started' ? 'route' : 'play')) ?>
                                </span>
                                <div class="student-activity-copy">
                                    <strong>
                                        <a href="<?= e((string) $activity['url']) ?>"><?= e((string) $activity['title']) ?></a>
                                    </strong>
                                    <span>
                                        <a href="<?= e((string) $activity['course_url']) ?>"><?= e((string) $activity['course_title']) ?></a>
                                        <span class="student-activity-type"><?= e((string) $activity['label']) ?></span>
                                    </span>
                                </div>
                                <time class="student-activity-time" dir="ltr" datetime="<?= e(str_replace(' ', 'T', (string) $activity['at'])) ?>"><?= e((string) $activity['at']) ?></time>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</section>
