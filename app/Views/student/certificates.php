<?php

declare(strict_types=1);

/** @var string $active */
/** @var array<int, array<string, mixed>> $items */
/** @var array<int, array<string, mixed>> $assessments */

$hasItems = $items !== [];
$assessments = $assessments ?? [];
$fmtPercent = static function ($value): string {
    if ($value === null || $value === '') {
        return '—';
    }

    return rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.') . '%';
};
$checkLabels = [
    'min_progress'       => __('student.certificates.assessment.checks.min_progress'),
    'legacy_assignments' => __('student.certificates.assessment.checks.assignments'),
    'require_assignments' => __('student.certificates.assessment.checks.require_assignments'),
    'min_assignment_avg' => __('student.certificates.assessment.checks.min_assignment_avg'),
    'require_quizzes'    => __('student.certificates.assessment.checks.quizzes'),
    'min_quiz_avg'       => __('student.certificates.assessment.checks.min_quiz_avg'),
    'min_final_grade'    => __('student.certificates.assessment.checks.min_final_grade'),
];
?>
<section class="section student-page student-certificates-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('student.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('student.certificates.title')) ?></h1>
                <p class="section-lead"><?= e(__('student.certificates.lead')) ?></p>
            </div>
            <div class="student-hero-actions">
                <a class="btn btn-ghost" href="<?= e(url('courses')) ?>">
                    <?= icon('layers', 'btn-icon') ?><?= e(__('student.certificates.explore')) ?>
                </a>
            </div>
        </header>

        <?php require __DIR__ . '/_nav.php'; ?>

        <?php if ($assessments !== []): ?>
            <section class="student-assessment-section" aria-labelledby="student-assessment-title">
                <div class="student-assessment-head">
                    <h2 id="student-assessment-title" class="section-title"><?= e(__('student.certificates.assessment.title')) ?></h2>
                    <p class="student-muted"><?= e(__('student.certificates.assessment.lead')) ?></p>
                </div>
                <div class="student-assessment-grid">
                    <?php foreach ($assessments as $assessment): ?>
                        <?php
                        $metrics = (array) ($assessment['metrics'] ?? []);
                        $checks = (array) ($assessment['checks'] ?? []);
                        $met = (array) ($assessment['conditions_met'] ?? []);
                        $remaining = (array) ($assessment['conditions_remaining'] ?? []);
                        $eligible = ($assessment['eligible'] ?? false) === true;
                        $exception = ($assessment['exception'] ?? false) === true;
                        $policy = (array) ($assessment['policy'] ?? []);
                        ?>
                        <article class="student-assessment-card">
                            <header class="student-assessment-card-head">
                                <h3><?= e((string) ($assessment['course_title'] ?? '')) ?></h3>
                                <span class="badge-nv <?= $eligible ? 'ok' : 'warn' ?>">
                                    <?= e($eligible
                                        ? __('student.certificates.assessment.eligible')
                                        : __('student.certificates.assessment.not_eligible')) ?>
                                </span>
                            </header>

                            <?php if ($exception): ?>
                                <p class="student-assessment-exception"><?= e(__('student.certificates.assessment.exception_note')) ?></p>
                            <?php endif; ?>

                            <dl class="student-assessment-metrics">
                                <div>
                                    <dt><?= e(__('student.certificates.assessment.watch')) ?></dt>
                                    <dd dir="ltr"><?= e($fmtPercent($metrics['progress_percent'] ?? 0)) ?></dd>
                                </div>
                                <div>
                                    <dt><?= e(__('student.certificates.assessment.assignment_completion')) ?></dt>
                                    <dd dir="ltr"><?= e($fmtPercent($metrics['assignment_completion_percent'] ?? 0)) ?></dd>
                                </div>
                                <div>
                                    <dt><?= e(__('student.certificates.assessment.assignment_average')) ?></dt>
                                    <dd dir="ltr"><?= e($fmtPercent($metrics['assignment_average_percent'] ?? null)) ?></dd>
                                </div>
                                <div>
                                    <dt><?= e(__('student.certificates.assessment.quiz_average')) ?></dt>
                                    <dd dir="ltr"><?= e($fmtPercent($metrics['quiz_average_percent'] ?? null)) ?></dd>
                                </div>
                                <div>
                                    <dt><?= e(__('student.certificates.assessment.final_grade')) ?></dt>
                                    <dd dir="ltr"><?= e($fmtPercent($metrics['final_grade_percent'] ?? null)) ?></dd>
                                </div>
                            </dl>

                            <p class="student-muted student-assessment-weights">
                                <?= e(__('student.certificates.assessment.weights', [
                                    'lessons'     => (string) (int) ($policy['lessons_weight'] ?? 0),
                                    'assignments' => (string) (int) ($policy['assignments_weight'] ?? 0),
                                    'quizzes'     => (string) (int) ($policy['quizzes_weight'] ?? 0),
                                ])) ?>
                            </p>

                            <?php if ($checks !== []): ?>
                                <ul class="student-assessment-checks">
                                    <?php foreach ($checks as $check): ?>
                                        <?php if (($check['enforced'] ?? false) !== true) { continue; } ?>
                                        <li class="<?= ($check['passed'] ?? false) === true ? 'is-met' : 'is-missing' ?>">
                                            <span><?= ($check['passed'] ?? false) === true ? '✓' : '✕' ?></span>
                                            <?= e((string) ($checkLabels[(string) ($check['key'] ?? '')] ?? ($check['key'] ?? ''))) ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>

                            <p class="student-assessment-summary">
                                <?= e(__('student.certificates.assessment.conditions_summary', [
                                    'met'       => (string) count($met),
                                    'remaining' => (string) count($remaining),
                                ])) ?>
                            </p>
                            <?php if ($remaining !== []): ?>
                                <p class="student-assessment-remaining">
                                    <?= e(__('student.certificates.assessment.remaining')) ?>:
                                    <?= e(implode('، ', array_map(
                                        static fn (string $key): string => (string) ($checkLabels[$key] ?? $key),
                                        $remaining
                                    ))) ?>
                                </p>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!$hasItems): ?>
            <div class="student-empty student-certificates-empty">
                <span class="student-empty-icon"><?= icon('award') ?></span>
                <h2><?= e(__('student.certificates.empty_title')) ?></h2>
                <p><?= e(__('student.certificates.empty_lead')) ?></p>
                <div class="student-empty-actions">
                    <a class="btn btn-nv" href="<?= e(url('courses')) ?>">
                        <?= icon('layers', 'btn-icon') ?><?= e(__('student.certificates.explore')) ?>
                    </a>
                </div>
            </div>
        <?php else: ?>
            <div class="student-certificate-grid" aria-label="<?= e(__('student.certificates.list_label')) ?>">
                <?php foreach ($items as $certificate): ?>
                    <?php $valid = ($certificate['status'] ?? '') === 'valid'; ?>
                    <article class="student-certificate-card<?= $valid ? '' : ' is-revoked' ?>">
                        <div class="student-certificate-top">
                            <span class="student-certificate-icon"><?= icon('award') ?></span>
                            <span class="badge-nv <?= $valid ? 'ok' : 'warn' ?>">
                                <?= e($valid ? __('student.certificates.status.valid') : __('student.certificates.status.revoked')) ?>
                            </span>
                        </div>

                        <h2 class="student-certificate-course"><?= e((string) $certificate['course_title']) ?></h2>

                        <?php if ((string) $certificate['instructor'] !== ''): ?>
                            <p class="student-certificate-instructor">
                                <?= e(__('student.certificates.instructor')) ?>:
                                <strong><?= e((string) $certificate['instructor']) ?></strong>
                            </p>
                        <?php endif; ?>

                        <dl class="student-certificate-meta">
                            <div>
                                <dt><?= e(__('student.certificates.number')) ?></dt>
                                <dd dir="ltr"><?= e((string) $certificate['number']) ?></dd>
                            </div>
                            <div>
                                <dt><?= e(__('student.certificates.issued')) ?></dt>
                                <dd dir="ltr"><?= e((string) $certificate['issued_label']) ?></dd>
                            </div>
                        </dl>

                        <?php if ($valid): ?>
                            <div class="student-certificate-actions">
                                <a class="btn btn-nv" href="<?= e((string) $certificate['view_url']) ?>">
                                    <?= icon('award', 'btn-icon') ?><?= e(__('student.certificates.view')) ?>
                                </a>
                                <a class="btn btn-ghost"
                                   href="<?= e((string) $certificate['print_url']) ?>"
                                   target="_blank"
                                   rel="noopener noreferrer">
                                    <?= icon('arrow-down', 'btn-icon') ?><?= e(__('student.certificates.print')) ?>
                                </a>
                            </div>
                        <?php else: ?>
                            <p class="student-certificate-revoked-note"><?= e(__('student.certificates.revoked_note')) ?></p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
