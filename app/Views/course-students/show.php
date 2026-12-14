<?php

declare(strict_types=1);

/** @var array<string, mixed> $course */
/** @var string $area */
/** @var string $base */
/** @var array<string, mixed> $detail */
/** @var array<string, mixed> $filters */
/** @var string $active */

$student = (array) ($detail['student'] ?? []);
$participation = (array) ($detail['participation'] ?? []);
$timeline = (array) ($detail['timeline'] ?? []);
$review = $participation['review'] ?? null;
$assessment = $assessment ?? [];
$assessmentMetrics = (array) ($assessment['metrics'] ?? []);
$assessmentChecks = (array) ($assessment['checks'] ?? []);
$assessmentPolicy = (array) ($assessment['policy'] ?? []);
$assessmentOk = ($assessment['ok'] ?? false) === true;
$fmtPercentValue = static function ($value): string {
    if ($value === null || $value === '') {
        return '—';
    }

    return rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.') . '%';
};
$assessmentCheckLabels = [
    'min_progress'        => __('student.certificates.assessment.checks.min_progress'),
    'legacy_assignments'  => __('student.certificates.assessment.checks.assignments'),
    'require_assignments' => __('student.certificates.assessment.checks.require_assignments'),
    'min_assignment_avg'  => __('student.certificates.assessment.checks.min_assignment_avg'),
    'require_quizzes'     => __('student.certificates.assessment.checks.quizzes'),
    'min_quiz_avg'        => __('student.certificates.assessment.checks.min_quiz_avg'),
    'min_final_grade'     => __('student.certificates.assessment.checks.min_final_grade'),
];
$state = (string) ($student['state'] ?? 'unknown');
$courseId = (int) $course['id'];
$studentId = (int) $student['user_id'];
$isAdmin = $area === 'admin';
$studentsUrl = url($base . '/students');
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
$duration = static function (int $seconds): string {
    if ($seconds <= 0) {
        return __('course_students.duration.zero');
    }

    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);

    if ($hours > 0) {
        return __('course_students.duration.hours_minutes', [
            'hours'   => (string) $hours,
            'minutes' => (string) $minutes,
        ]);
    }

    if ($minutes > 0) {
        return __('course_students.duration.minutes', ['minutes' => (string) $minutes]);
    }

    return __('course_students.duration.seconds', ['seconds' => (string) ($seconds % 60)]);
};
$access = (string) $student['enrollment_status'];
$source = (string) $student['enrollment_source'];
$accessLabel = in_array($access, ['active', 'completed'], true)
    ? __('course_students.access.status.' . $access)
    : $access;
$sourceLabel = in_array($source, ['self', 'purchase'], true)
    ? __('course_students.access.source.' . $source)
    : $source;
$positionSource = (string) ($detail['last_position_source'] ?? 'none');
$positionLesson = trim((string) ($detail['last_position_lesson'] ?? ''));
$reviewStatus = $review !== null ? (string) $review['status'] : '';
$timelineIcons = [
    'enrolled'          => '👤',
    'lesson_started'    => '▶',
    'lesson_completed'  => '✓',
    'question'          => '؟',
    'question_answered' => '↩',
    'review'            => '★',
    'course_completed'  => '🏁',
];
?>
<section class="account-page course-student-page<?= $isAdmin ? ' admin-courses-page' : ' instructor-dashboard' ?>">
    <div class="nv-container<?= $isAdmin ? ' admin-shell' : '' ?>">
        <?php if ($isAdmin): ?>
            <?php require __DIR__ . '/../admin/partials/nav.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/../instructor/_nav.php'; ?>
        <?php endif; ?>

        <header class="student-page-head course-students-head">
            <div>
                <span class="eyebrow"><?= e(__('course_students.detail.eyebrow')) ?></span>
                <h1 class="section-title"><?= e((string) $student['name']) ?></h1>
                <p class="section-lead"><?= e(__('course_students.detail.lead')) ?></p>
                <p class="student-muted">
                    <a href="<?= e($studentsUrl) ?>"><?= e($course['title']) ?></a>
                    <span aria-hidden="true">·</span>
                    <span dir="ltr"><?= e((string) $student['email']) ?></span>
                    <span aria-hidden="true">·</span>
                    <span class="cs-state cs-state-<?= e($state) ?>"><?= e(__('course_students.states.' . $state)) ?></span>
                </p>
            </div>
            <div class="account-actions course-students-actions">
                <a class="btn btn-ghost" href="<?= e($studentsUrl) ?>"><?= e(__('course_students.detail.back_list')) ?></a>
                <button class="btn btn-nv" type="button" data-cs-print>
                    <?= e(__('course_students.print')) ?>
                </button>
            </div>
        </header>

        <div class="cs-print-only">
            <h1><?= e(__('course_students.detail.print_title', ['name' => (string) $student['name'], 'course' => (string) $course['title']])) ?></h1>
            <p><?= e(__('course_students.printed_at', ['date' => date('d/m/Y H:i')])) ?></p>
        </div>

        <div class="metric-grid course-students-metrics">
            <article class="metric-card">
                <span class="metric-label"><?= e(__('course_students.detail.metrics.progress')) ?></span>
                <strong><?= e((string) (int) $student['percent']) ?>%</strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('course_students.detail.metrics.completed_lessons')) ?></span>
                <strong><?= e((string) (int) $student['completed_lessons']) ?> / <?= e((string) (int) $student['total_lessons']) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('course_students.detail.metrics.in_progress')) ?></span>
                <strong><?= e((string) (int) $student['in_progress_lessons']) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('course_students.detail.metrics.not_started')) ?></span>
                <strong><?= e((string) (int) $student['not_started_lessons']) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('course_students.detail.metrics.watch')) ?></span>
                <strong>
                    <?= e(
                        !empty($detail['watch_available']) && (int) $student['watch_rows'] > 0
                            ? $duration((int) $student['watched_seconds'])
                            : __('course_students.unavailable.short')
                    ) ?>
                </strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('course_students.detail.metrics.last_activity')) ?></span>
                <strong class="cs-metric-date">
                    <?= e($fmtDate($student['last_learning_at'] ?? null) ?: __('course_students.unavailable.short')) ?>
                </strong>
            </article>
        </div>

        <div class="course-students-grid course-students-grid-wide">
            <section class="workspace-section course-students-panel cs-assessment-panel" aria-labelledby="cs-detail-assessment">
                <header class="workspace-section-head">
                    <div>
                        <h2 id="cs-detail-assessment"><?= e(__('student.certificates.assessment.title')) ?></h2>
                        <p class="student-muted"><?= e(__('course_students.assessment.lead')) ?></p>
                    </div>
                    <?php if ($assessmentOk): ?>
                        <span class="badge-nv <?= ($assessment['eligible'] ?? false) === true ? 'ok' : 'warn' ?>">
                            <?= e(($assessment['eligible'] ?? false) === true
                                ? __('student.certificates.assessment.eligible')
                                : __('student.certificates.assessment.not_eligible')) ?>
                        </span>
                    <?php endif; ?>
                </header>
                <?php if (!$assessmentOk): ?>
                    <p class="muted"><?= e(__('course_students.assessment.unavailable')) ?></p>
                <?php else: ?>
                    <?php if (($assessment['exception'] ?? false) === true): ?>
                        <p class="student-assessment-exception"><?= e(__('student.certificates.assessment.exception_note')) ?></p>
                    <?php endif; ?>
                    <dl class="cs-detail-list">
                        <div>
                            <dt><?= e(__('student.certificates.assessment.watch')) ?></dt>
                            <dd dir="ltr"><?= e($fmtPercentValue($assessmentMetrics['progress_percent'] ?? 0)) ?></dd>
                        </div>
                        <div>
                            <dt><?= e(__('student.certificates.assessment.assignment_completion')) ?></dt>
                            <dd dir="ltr"><?= e($fmtPercentValue($assessmentMetrics['assignment_completion_percent'] ?? 0)) ?></dd>
                        </div>
                        <div>
                            <dt><?= e(__('student.certificates.assessment.assignment_average')) ?></dt>
                            <dd dir="ltr"><?= e($fmtPercentValue($assessmentMetrics['assignment_average_percent'] ?? null)) ?></dd>
                        </div>
                        <div>
                            <dt><?= e(__('student.certificates.assessment.quiz_average')) ?></dt>
                            <dd dir="ltr"><?= e($fmtPercentValue($assessmentMetrics['quiz_average_percent'] ?? null)) ?></dd>
                        </div>
                        <div>
                            <dt><?= e(__('student.certificates.assessment.final_grade')) ?></dt>
                            <dd dir="ltr"><?= e($fmtPercentValue($assessmentMetrics['final_grade_percent'] ?? null)) ?></dd>
                        </div>
                        <div>
                            <dt><?= e(__('student.certificates.assessment.weights_label')) ?></dt>
                            <dd>
                                <?= e(__('student.certificates.assessment.weights', [
                                    'lessons'     => (string) (int) ($assessmentPolicy['lessons_weight'] ?? 0),
                                    'assignments' => (string) (int) ($assessmentPolicy['assignments_weight'] ?? 0),
                                    'quizzes'     => (string) (int) ($assessmentPolicy['quizzes_weight'] ?? 0),
                                ])) ?>
                            </dd>
                        </div>
                    </dl>
                    <?php if ($assessmentChecks !== []): ?>
                        <ul class="student-assessment-checks">
                            <?php foreach ($assessmentChecks as $check): ?>
                                <?php if (($check['enforced'] ?? false) !== true) { continue; } ?>
                                <li class="<?= ($check['passed'] ?? false) === true ? 'is-met' : 'is-missing' ?>">
                                    <span><?= ($check['passed'] ?? false) === true ? '✓' : '✕' ?></span>
                                    <?= e((string) ($assessmentCheckLabels[(string) ($check['key'] ?? '')] ?? ($check['key'] ?? ''))) ?>
                                    <small dir="ltr">
                                        <?= e(is_numeric($check['actual'] ?? null) ? (string) $check['actual'] : '—') ?>
                                        / <?= e((string) ($check['threshold'] ?? 0)) ?>
                                    </small>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php endif; ?>
            </section>

            <section class="workspace-section course-students-panel" aria-labelledby="cs-detail-overview">
                <header class="workspace-section-head">
                    <h2 id="cs-detail-overview"><?= e(__('course_students.detail.overview_title')) ?></h2>
                </header>
                <dl class="cs-detail-list">
                    <div>
                        <dt><?= e(__('course_students.detail.fields.access')) ?></dt>
                        <dd><?= e($accessLabel . ' · ' . $sourceLabel) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.enrolled_at')) ?></dt>
                        <dd><?= e($fmtDate($student['enrolled_at'] ?? null) ?: __('course_students.unavailable.short')) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.completed_at')) ?></dt>
                        <dd><?= e($fmtDate($student['completed_at'] ?? null) ?: __('course_students.detail.fields.not_completed')) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.last_login')) ?></dt>
                        <dd><?= e($fmtDate($student['last_login_at'] ?? null) ?: __('course_students.unavailable.short')) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.last_learning')) ?></dt>
                        <dd><?= e($fmtDate($student['last_learning_at'] ?? null) ?: __('course_students.unavailable.short')) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.last_lesson')) ?></dt>
                        <dd><?= e(trim((string) $student['last_lesson_title']) !== '' ? (string) $student['last_lesson_title'] : __('course_students.unavailable.short')) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.last_position')) ?></dt>
                        <dd>
                            <?php if ($detail['last_position'] !== null): ?>
                                <span dir="ltr"><?= e($duration((int) $detail['last_position'])) ?></span>
                                <?php if ($positionLesson !== ''): ?>
                                    <small> · <?= e($positionLesson) ?></small>
                                <?php endif; ?>
                                <small class="cs-position-source">
                                    <?= e(__('course_students.detail.position.' . $positionSource)) ?>
                                </small>
                            <?php else: ?>
                                <?= e(__('course_students.unavailable.short')) ?>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.last_progress')) ?></dt>
                        <dd><?= e($fmtDate($student['last_progress_at'] ?? null) ?: __('course_students.unavailable.short')) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.lesson_counts')) ?></dt>
                        <dd><?= e(__('course_students.lesson_counts_full', [
                            'completed'    => (string) (int) $student['completed_lessons'],
                            'in_progress'  => (string) (int) $student['in_progress_lessons'],
                            'not_started'  => (string) (int) $student['not_started_lessons'],
                        ])) ?></dd>
                    </div>
                </dl>
                <p class="student-muted cs-detail-note"><?= e(__('course_students.detail.notes.entry_log')) ?></p>
            </section>

            <section class="workspace-section course-students-panel" aria-labelledby="cs-detail-participation">
                <header class="workspace-section-head">
                    <h2 id="cs-detail-participation"><?= e(__('course_students.detail.participation_title')) ?></h2>
                </header>
                <dl class="cs-detail-list">
                    <div>
                        <dt><?= e(__('course_students.detail.fields.questions')) ?></dt>
                        <dd><?= e((string) (int) ($participation['questions'] ?? 0)) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.answered')) ?></dt>
                        <dd><?= e((string) (int) ($participation['answered'] ?? 0)) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.answers_given')) ?></dt>
                        <dd><?= e((string) (int) ($participation['answers_given'] ?? 0)) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('course_students.detail.fields.review')) ?></dt>
                        <dd>
                            <?php if ($review !== null): ?>
                                <span class="cs-review-stars" dir="ltr"><?= e(str_repeat('★', (int) $review['rating']) . str_repeat('☆', max(0, 5 - (int) $review['rating']))) ?></span>
                                <small><?= e(__('course_students.detail.review_status.' . $reviewStatus, [])) ?></small>
                                <small> · <?= e($fmtDate($review['created_at'] ?? null)) ?></small>
                                <?php if (trim((string) $review['body']) !== ''): ?>
                                    <p class="cs-review-body"><?= nl2br(e((string) $review['body'])) ?></p>
                                <?php endif; ?>
                            <?php else: ?>
                                <?= e(__('course_students.detail.no_review')) ?>
                            <?php endif; ?>
                        </dd>
                    </div>
                </dl>
                <p class="student-muted cs-detail-note"><?= e(__('course_students.detail.notes.watch')) ?></p>
            </section>
        </div>

        <section class="workspace-section course-students-timeline" aria-labelledby="cs-timeline-title">
            <header class="workspace-section-head">
                <div>
                    <h2 id="cs-timeline-title"><?= e(__('course_students.detail.timeline_title')) ?></h2>
                    <p class="student-muted"><?= e(__('course_students.detail.timeline_lead')) ?></p>
                </div>
            </header>
            <?php if ($timeline === []): ?>
                <p class="course-feedback-empty"><?= e(__('course_students.detail.timeline_empty')) ?></p>
            <?php else: ?>
                <ol class="cs-timeline">
                    <?php foreach ($timeline as $event): ?>
                        <li class="cs-timeline-item cs-timeline-<?= e((string) $event['type']) ?>">
                            <span class="cs-timeline-mark" aria-hidden="true"><?= e($timelineIcons[(string) $event['type']] ?? '•') ?></span>
                            <div>
                                <strong><?= e((string) $event['title']) ?></strong>
                                <?php if (trim((string) $event['meta']) !== ''): ?>
                                    <p><?= e((string) $event['meta']) ?></p>
                                <?php endif; ?>
                            </div>
                            <time datetime="<?= e((string) $event['at']) ?>"><?= e($fmtDate($event['at'])) ?></time>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php if (!empty($detail['timeline_limited'])): ?>
                    <p class="student-muted"><?= e(__('course_students.detail.timeline_limited', ['shown' => (string) count($timeline), 'total' => (string) (int) $detail['timeline_total']])) ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>
</section>
