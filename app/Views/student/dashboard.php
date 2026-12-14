<?php

declare(strict_types=1);

/** @var string $active */
/** @var string $firstName */
/** @var string $fullName */
/** @var array{courses: array<int, array<string, mixed>>, continue: array<int, array<string, mixed>>, activity: array<int, array<string, mixed>>, last_activity: array<string, mixed>|null, stats: array{courses: int, in_progress_courses: int, completed_courses: int, completed_lessons: int, total_lessons: int, percent: int}} $dashboard */
/** @var array{pending: int, review: int, paid: int, enrolled: int} $ordersSummary */
/** @var array{projects: int, files: int, last_project: array<string, mixed>|null, last_file: array<string, mixed>|null} $codeLab */
/** @var array{supported: bool, upcoming: array<int, array<string, mixed>>, grades: array<int, array<string, mixed>>} $assignmentsDashboard */
/** @var array{unread: int, items: array<int, array<string, mixed>>} $notifications */

$stats = $dashboard['stats'];
$lastActivity = $dashboard['last_activity'] ?? null;
$ordersSummary = $ordersSummary ?? ['pending' => 0, 'review' => 0, 'paid' => 0, 'enrolled' => 0];
$hasOrders = ((int) $ordersSummary['pending'] + (int) $ordersSummary['review'] + (int) $ordersSummary['paid']) > 0;
$codeLab = $codeLab ?? ['available' => true, 'projects' => 0, 'files' => 0, 'last_project' => null, 'last_file' => null];
$labAvailable = $codeLab['available'] ?? true;
$labLastFile = $codeLab['last_file'] ?? null;
$labLastProject = $codeLab['last_project'] ?? null;
$hasCourses = $dashboard['courses'] !== [];
$myCourses = array_slice($dashboard['courses'], 0, 6);
$assignmentsDashboard = $assignmentsDashboard ?? ['supported' => false, 'upcoming' => [], 'grades' => []];
$notifications = $notifications ?? ['unread' => 0, 'items' => []];
$quizzesDashboard = $quizzesDashboard ?? ['supported' => false, 'available' => [], 'results' => []];
$timelineRecent = $timelineRecent ?? [];
$timelineTotal = (int) ($timelineTotal ?? 0);
$timelineIcon = static function (string $type): string {
    return match ($type) {
        'lesson_completed', 'course_completed' => 'check',
        'lesson_watched' => 'play',
        'assignment_submitted', 'assignment_graded' => 'receipt',
        'quiz_submitted' => 'target',
        'course_enrolled' => 'layers',
        'certificate_issued' => 'award',
        'note_added' => 'book',
        'bookmark_added' => 'bookmark',
        default => 'clock',
    };
};
$localizedRow = static function (array $row, string $field): string {
    return (string) ($row[$field . '_ar'] ?? '');
};
$fmtDateTime = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
$fmtScore = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
$noticeIcon = static function (string $type): string {
    return match ($type) {
        'assignment' => 'receipt',
        'grade'      => 'award',
        'announcement' => 'bell',
        'answer'     => 'bot',
        'achievement', 'course_completed' => 'award',
        'review_reply', 'purchase_update' => 'message',
        'purchase_request' => 'receipt',
        default      => 'bell',
    };
};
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

        <?php if ((int) $notifications['unread'] > 0 || $notifications['items'] !== []): ?>
            <section class="student-block student-notice-block" aria-labelledby="student-notice-title">
                <header class="student-block-head">
                    <div>
                        <h2 id="student-notice-title" class="section-title"><?= e(__('student.dashboard.notifications_title')) ?></h2>
                        <p class="section-lead"><?= e(__('student.dashboard.notifications_lead')) ?></p>
                    </div>
                    <a class="student-block-link" href="<?= e(url('student/notifications')) ?>">
                        <span><?= e(__('student.dashboard.notifications_all')) ?></span>
                        <?= icon('arrow-left', 'btn-icon') ?>
                    </a>
                </header>
                <div class="student-notice-row">
                    <span class="student-notice-badge<?= (int) $notifications['unread'] > 0 ? ' is-unread' : '' ?>">
                        <?= icon('bell') ?>
                        <strong><?= (int) $notifications['unread'] ?></strong>
                        <span><?= e(__('student.dashboard.notifications_unread')) ?></span>
                    </span>
                    <ul class="student-mini-list student-notice-list">
                        <?php foreach ($notifications['items'] as $notice): ?>
                            <li class="student-mini-item">
                                <span class="student-mini-icon"><?= icon($noticeIcon((string) $notice['type'])) ?></span>
                                <div class="student-mini-copy">
                                    <span class="student-mini-title<?= $notice['read_at'] === null ? ' is-unread' : '' ?>">
                                        <?= e($localizedRow($notice, 'title')) ?>
                                    </span>
                                    <time class="student-mini-meta" dir="ltr" datetime="<?= e(str_replace(' ', 'T', (string) $notice['created_at'])) ?>">
                                        <?= e($fmtDateTime($notice['created_at'])) ?>
                                    </time>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($hasOrders): ?>
            <section class="student-block student-orders-summary" aria-labelledby="student-orders-summary-title">
                <header class="student-block-head">
                    <div>
                        <h2 id="student-orders-summary-title" class="section-title"><?= e(__('student.orders.title')) ?></h2>
                        <p class="section-lead"><?= e(__('student.orders.lead')) ?></p>
                    </div>
                    <a class="student-block-link" href="<?= e(url('student/orders')) ?>">
                        <span><?= e(__('student.orders.view')) ?></span>
                        <?= icon('arrow-left', 'btn-icon') ?>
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

        <section class="student-block" aria-labelledby="student-lab-title">
            <header class="student-block-head">
                <div>
                    <h2 id="student-lab-title" class="section-title"><?= e(__('code_lab.dashboard.title')) ?></h2>
                    <p class="section-lead"><?= e(__('code_lab.dashboard.lead')) ?></p>
                </div>
                <a class="student-block-link" href="<?= e(url('code-lab')) ?>">
                    <span><?= e(__('code_lab.dashboard.open')) ?></span>
                    <?= icon('arrow-left', 'btn-icon') ?>
                </a>
            </header>
            <div class="student-stats">
                <div class="student-stat">
                    <span class="student-stat-icon"><?= icon('terminal') ?></span>
                    <strong><?= (int) $codeLab['projects'] ?></strong>
                    <span><?= e(__('code_lab.dashboard.projects')) ?></span>
                </div>
                <div class="student-stat">
                    <span class="student-stat-icon"><?= icon('code') ?></span>
                    <strong><?= (int) $codeLab['files'] ?></strong>
                    <span><?= e(__('code_lab.dashboard.files')) ?></span>
                </div>
                <div class="student-stat">
                    <span class="student-stat-icon"><?= icon('clock') ?></span>
                    <strong class="student-lab-last" dir="ltr"><?= $labLastFile !== null ? e((string) $labLastFile['path']) : '—' ?></strong>
                    <span><?= e(__('code_lab.dashboard.last_file')) ?></span>
                </div>
            </div>
            <?php if (!$labAvailable): ?>
                <p class="student-muted"><?= e(__('code_lab.dashboard.unavailable')) ?></p>
            <?php elseif ($labLastFile === null): ?>
                <p class="student-muted"><?= e(__('code_lab.dashboard.empty')) ?></p>
            <?php elseif ($labLastProject !== null): ?>
                <p class="student-last-activity">
                    <span><?= e((string) $labLastProject['name']) ?></span>
                </p>
            <?php endif; ?>
        </section>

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
                <div class="student-stat">
                    <span class="student-stat-icon"><?= icon('clock') ?></span>
                    <strong><?= (int) max(0, (int) $stats['total_lessons'] - (int) $stats['completed_lessons']) ?></strong>
                    <span><?= e(__('phase24.dashboard.remaining_lessons')) ?></span>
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

            <?php if ($assignmentsDashboard['supported']): ?>
                <div class="student-dashboard-split">
                    <section class="student-block student-split-panel" aria-labelledby="student-upcoming-title">
                        <header class="student-block-head">
                            <div>
                                <h2 id="student-upcoming-title" class="section-title"><?= e(__('student.dashboard.upcoming_title')) ?></h2>
                                <p class="section-lead"><?= e(__('student.dashboard.upcoming_lead')) ?></p>
                            </div>
                            <a class="student-block-link" href="<?= e(url('student/assignments')) ?>">
                                <span><?= e(__('student.dashboard.upcoming_all')) ?></span>
                                <?= icon('arrow-left', 'btn-icon') ?>
                            </a>
                        </header>
                        <?php if ($assignmentsDashboard['upcoming'] === []): ?>
                            <p class="student-muted"><?= e(__('student.dashboard.upcoming_empty')) ?></p>
                        <?php else: ?>
                            <ul class="student-mini-list">
                                <?php foreach ($assignmentsDashboard['upcoming'] as $assignment): ?>
                                    <li class="student-mini-item">
                                        <span class="student-mini-icon"><?= icon('receipt') ?></span>
                                        <div class="student-mini-copy">
                                            <a class="student-mini-title" href="<?= e(url('student/assignments') . '#assignment-' . (int) $assignment['id']) ?>">
                                                <?= e($localizedRow($assignment, 'title')) ?>
                                            </a>
                                            <span class="student-mini-meta">
                                                <a href="<?= e(url('courses/' . (string) $assignment['slug'])) ?>"><?= e($localizedRow($assignment, 'course_title')) ?></a>
                                                <span aria-hidden="true">·</span>
                                                <?= e(__('student.assignments.due')) ?>:
                                                <?= e($assignment['due_at'] === null ? __('student.assignments.no_due') : $fmtDateTime($assignment['due_at'])) ?>
                                            </span>
                                        </div>
                                        <span class="badge-nv warn"><?= e(__('student.dashboard.upcoming_badge')) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>

                    <section class="student-block student-split-panel" aria-labelledby="student-grades-title">
                        <header class="student-block-head">
                            <div>
                                <h2 id="student-grades-title" class="section-title"><?= e(__('student.dashboard.grades_title')) ?></h2>
                                <p class="section-lead"><?= e(__('student.dashboard.grades_lead')) ?></p>
                            </div>
                        </header>
                        <?php if ($assignmentsDashboard['grades'] === []): ?>
                            <p class="student-muted"><?= e(__('student.dashboard.grades_empty')) ?></p>
                        <?php else: ?>
                            <ul class="student-mini-list">
                                <?php foreach ($assignmentsDashboard['grades'] as $grade): ?>
                                    <li class="student-mini-item">
                                        <span class="student-mini-icon"><?= icon('award') ?></span>
                                        <div class="student-mini-copy">
                                            <a class="student-mini-title" href="<?= e(url('student/assignments') . '#assignment-' . (int) $grade['assignment_id']) ?>">
                                                <?= e($localizedRow($grade, 'title')) ?>
                                            </a>
                                            <span class="student-mini-meta">
                                                <a href="<?= e(url('courses/' . (string) $grade['slug'])) ?>"><?= e($localizedRow($grade, 'course_title')) ?></a>
                                                <?php if ($grade['graded_at'] !== null): ?>
                                                    <span aria-hidden="true">·</span>
                                                    <time dir="ltr" datetime="<?= e(str_replace(' ', 'T', (string) $grade['graded_at'])) ?>"><?= e($fmtDateTime($grade['graded_at'])) ?></time>
                                                <?php endif; ?>
                                            </span>
                                        </div>
                                        <span class="student-mini-score" dir="ltr">
                                            <?= e($fmtScore($grade['best_score'])) ?> / <?= e($fmtScore($grade['max_score'])) ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                </div>
            <?php endif; ?>

            <?php if (($quizzesDashboard['supported'] ?? false) && ($quizzesDashboard['available'] !== [] || $quizzesDashboard['results'] !== [])): ?>
                <div class="student-dashboard-split">
                    <section class="student-block student-split-panel" aria-labelledby="student-quizzes-title">
                        <header class="student-block-head">
                            <div>
                                <h2 id="student-quizzes-title" class="section-title"><?= e(__('phase24.dashboard.quizzes_title')) ?></h2>
                                <p class="section-lead"><?= e(__('phase24.dashboard.quizzes_lead')) ?></p>
                            </div>
                            <a class="student-block-link" href="<?= e(url('student/quizzes')) ?>">
                                <span><?= e(__('phase24.dashboard.quizzes_all')) ?></span>
                                <?= icon('arrow-left', 'btn-icon') ?>
                            </a>
                        </header>
                        <?php if ($quizzesDashboard['available'] === []): ?>
                            <p class="student-muted"><?= e(__('phase24.dashboard.quizzes_empty')) ?></p>
                        <?php else: ?>
                            <ul class="student-mini-list">
                                <?php foreach ($quizzesDashboard['available'] as $quiz): ?>
                                    <li class="student-mini-item">
                                        <span class="student-mini-icon"><?= icon('target') ?></span>
                                        <div class="student-mini-copy">
                                            <a class="student-mini-title" href="<?= e((string) $quiz['url']) ?>"><?= e((string) $quiz['title_ar']) ?></a>
                                            <span class="student-mini-meta">
                                                <?= e((string) $quiz['course_title_ar']) ?>
                                                <span aria-hidden="true">·</span>
                                                <?= e(__('phase24.dashboard.quiz_remaining', ['count' => (int) $quiz['attempts_left']])) ?>
                                            </span>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                        <?php if ($quizzesDashboard['results'] !== []): ?>
                            <ul class="student-mini-list student-quiz-results">
                                <?php foreach ($quizzesDashboard['results'] as $quizResult): ?>
                                    <li class="student-mini-item">
                                        <span class="student-mini-icon"><?= icon('chart') ?></span>
                                        <div class="student-mini-copy">
                                            <a class="student-mini-title" href="<?= e((string) $quizResult['url']) ?>"><?= e((string) $quizResult['title_ar']) ?></a>
                                            <span class="student-mini-meta">
                                                <?= e($fmtDateTime($quizResult['submitted_at'])) ?>
                                                <?php if ($quizResult['passed'] !== null): ?>
                                                    <span aria-hidden="true">·</span>
                                                    <?= e(__($quizResult['passed'] ? 'phase24.dashboard.quiz_passed' : 'phase24.dashboard.quiz_failed')) ?>
                                                <?php endif; ?>
                                            </span>
                                        </div>
                                        <span class="student-mini-score" dir="ltr"><?= e($fmtScore($quizResult['percent'])) ?>%</span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>

                    <section class="student-block student-split-panel" aria-labelledby="student-timeline-title">
                        <header class="student-block-head">
                            <div>
                                <h2 id="student-timeline-title" class="section-title"><?= e(__('phase24.timeline.title')) ?></h2>
                                <p class="section-lead"><?= e(__('phase24.dashboard.timeline_lead')) ?></p>
                            </div>
                            <a class="student-block-link" href="<?= e(url('student/activity')) ?>">
                                <span><?= e(__('phase24.dashboard.timeline_all')) ?></span>
                                <?= icon('arrow-left', 'btn-icon') ?>
                            </a>
                        </header>
                        <?php if ($timelineRecent === []): ?>
                            <p class="student-muted"><?= e(__('phase24.timeline.empty')) ?></p>
                        <?php else: ?>
                            <ul class="student-mini-list">
                                <?php foreach ($timelineRecent as $event): ?>
                                    <li class="student-mini-item">
                                        <span class="student-mini-icon"><?= icon($timelineIcon((string) $event['type'])) ?></span>
                                        <div class="student-mini-copy">
                                            <a class="student-mini-title" href="<?= e((string) $event['url']) ?>"><?= e((string) $event['title']) ?></a>
                                            <span class="student-mini-meta">
                                                <?= e(__('phase24.timeline.events.' . (string) $event['type'])) ?>
                                                <?php if ((string) $event['course_title'] !== ''): ?>
                                                    <span aria-hidden="true">·</span>
                                                    <?= e((string) $event['course_title']) ?>
                                                <?php endif; ?>
                                            </span>
                                        </div>
                                        <time class="student-mini-meta" dir="ltr" datetime="<?= e(str_replace(' ', 'T', (string) $event['occurred_at'])) ?>"><?= e($fmtDateTime($event['occurred_at'])) ?></time>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                </div>
            <?php endif; ?>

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
                        <?= icon('arrow-left', 'btn-icon') ?>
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

<?php
$ratingDialogCourse = $ratingPromptCourse ?? null;
$ratingDialogInstructors = (array) ($instructorRatingPrompts ?? []);
?>
<?php if ($ratingDialogCourse !== null || $ratingDialogInstructors !== []): ?>
    <div class="rating-prompt-stack" data-rating-prompts>
        <?php if ($ratingDialogCourse !== null): ?>
            <dialog class="review-prompt" data-rating-prompt="course"
                    data-prompt-key="course-<?= (int) $ratingDialogCourse['id'] ?>"
                    aria-labelledby="rating-prompt-course-title">
                <form method="post" action="<?= e(url('courses/' . (string) $ratingDialogCourse['slug'] . '/reviews')) ?>">
                    <?= csrf_field() ?>
                    <header class="review-prompt-head">
                        <span class="eyebrow"><?= e(__('phase21.prompts.eyebrow')) ?></span>
                        <h2 id="rating-prompt-course-title"><?= e(__('phase21.prompts.course_title')) ?></h2>
                        <p><?= e(__('phase21.prompts.course_lead', ['course' => (string) $ratingDialogCourse['title_ar']])) ?></p>
                    </header>
                    <div class="rating-input" role="radiogroup" aria-label="<?= e(__('phase14.reviews.rating_label')) ?>">
                        <?php for ($score = 5; $score >= 1; $score--): ?>
                            <label class="rating-option">
                                <input type="radio" name="rating" value="<?= $score ?>">
                                <span aria-hidden="true">★</span>
                                <span class="visually-hidden"><?= e(__('phase14.reviews.rating', ['rating' => $score])) ?></span>
                            </label>
                        <?php endfor; ?>
                    </div>
                    <label class="form-label" for="rating-prompt-body"><?= e(__('phase14.reviews.body')) ?></label>
                    <textarea class="form-control" id="rating-prompt-body" name="body" rows="3" maxlength="2000"
                              placeholder="<?= e(__('phase14.reviews.body_placeholder')) ?>"></textarea>
                    <div class="review-prompt-actions">
                        <button class="btn btn-nv" type="submit"><?= e(__('phase21.prompts.submit')) ?></button>
                        <button class="btn btn-ghost" type="button" data-rating-dismiss><?= e(__('phase21.prompts.later')) ?></button>
                    </div>
                </form>
            </dialog>
        <?php endif; ?>
        <?php foreach ($ratingDialogInstructors as $promptInstructor): ?>
            <dialog class="review-prompt" data-rating-prompt="instructor"
                    data-prompt-key="instructor-<?= (int) $promptInstructor['instructor_id'] ?>"
                    aria-labelledby="rating-prompt-instructor-<?= (int) $promptInstructor['instructor_id'] ?>">
                <form method="post" action="<?= e(url('instructors/' . (int) $promptInstructor['instructor_id'] . '/rating')) ?>">
                    <?= csrf_field() ?>
                    <header class="review-prompt-head">
                        <span class="eyebrow"><?= e(__('phase21.prompts.eyebrow')) ?></span>
                        <h2 id="rating-prompt-instructor-<?= (int) $promptInstructor['instructor_id'] ?>"><?= e(__('phase21.prompts.instructor_title')) ?></h2>
                        <p><?= e(__('phase21.prompts.instructor_lead', ['name' => trim((string) $promptInstructor['first_name'] . ' ' . (string) $promptInstructor['last_name'])])) ?></p>
                    </header>
                    <div class="rating-input" role="radiogroup" aria-label="<?= e(__('phase21.instructor_rating.rating_label')) ?>">
                        <?php for ($score = 5; $score >= 1; $score--): ?>
                            <label class="rating-option">
                                <input type="radio" name="rating" value="<?= $score ?>">
                                <span aria-hidden="true">★</span>
                                <span class="visually-hidden"><?= e(__('phase14.reviews.rating', ['rating' => $score])) ?></span>
                            </label>
                        <?php endfor; ?>
                    </div>
                    <label class="form-label" for="instructor-prompt-body-<?= (int) $promptInstructor['instructor_id'] ?>"><?= e(__('phase21.instructor_rating.body')) ?></label>
                    <textarea class="form-control" id="instructor-prompt-body-<?= (int) $promptInstructor['instructor_id'] ?>" name="body"
                              rows="3" maxlength="1000" placeholder="<?= e(__('phase21.instructor_rating.body_placeholder')) ?>"></textarea>
                    <p class="form-hint"><?= e(__('phase21.instructor_rating.privacy')) ?></p>
                    <div class="review-prompt-actions">
                        <button class="btn btn-nv" type="submit"><?= e(__('phase21.prompts.submit')) ?></button>
                        <button class="btn btn-ghost" type="button" data-rating-dismiss><?= e(__('phase21.prompts.later')) ?></button>
                    </div>
                </form>
            </dialog>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
