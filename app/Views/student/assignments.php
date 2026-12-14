<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var bool $supported */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$title = static fn (array $row): string => (string) ($row['title_ar'] ?? '');
$courseTitle = static fn (array $row): string => (string) ($row['course_title_ar'] ?? '');
$lessonTitle = static fn (array $row): string => (string) ($row['lesson_title_ar'] ?? '');
$description = static fn (array $row): string => (string) ($row['description_ar'] ?? '');
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
$fmtSize = static function (int $bytes): string {
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }

    return $bytes . ' B';
};
$fmtRemaining = static function (?int $seconds): string {
    if ($seconds === null) {
        return '';
    }
    $seconds = max(0, $seconds);
    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);

    if ($days > 0) {
        return (string) __('student.assignments.remaining_days_hours', ['days' => $days, 'hours' => $hours]);
    }
    if ($hours > 0) {
        return (string) __('student.assignments.remaining_hours_minutes', ['hours' => $hours, 'minutes' => $minutes]);
    }

    return (string) __('student.assignments.remaining_minutes', ['minutes' => max(1, $minutes)]);
};
$num = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
$workflowLabel = static fn (string $status): string => __('student.assignments.workflow.' . $status);
$statusLabel = static function (array $item): string {
    $workflow = (string) ($item['workflow_status'] ?? 'not_started');
    $latest = $item['latest_submission'] ?? null;
    $isOverdue = (bool) ($item['is_overdue'] ?? false);

    if ($workflow === 'reviewed' || $workflow === 'graded') {
        return (string) __('student.assignments.statuses.graded');
    }
    if ($workflow === 'under_review') {
        return (string) __('student.assignments.statuses.under_review');
    }
    if ($workflow === 'resubmission_requested') {
        return (string) __('student.assignments.statuses.resubmission');
    }
    if (is_array($latest) && (int) ($latest['is_late'] ?? 0) === 1 && $workflow !== 'under_review') {
        return (string) __('student.assignments.statuses.late');
    }
    if (is_array($latest) && (string) ($latest['submitted_at'] ?? '') !== '') {
        return (string) __('student.assignments.statuses.submitted');
    }
    if ($isOverdue) {
        return (string) __('student.assignments.statuses.not_submitted');
    }

    return (string) __('student.assignments.statuses.not_started');
};
$statusTone = static function (array $item): string {
    $workflow = (string) ($item['workflow_status'] ?? 'not_started');
    $latest = $item['latest_submission'] ?? null;

    if ($workflow === 'reviewed' || $workflow === 'graded') {
        return 'ok';
    }
    if ($workflow === 'resubmission_requested' || $workflow === 'under_review') {
        return 'fail';
    }
    if ($workflow === 'submitted' || $workflow === 'late') {
        return 'warn';
    }
    if (!is_array($latest) && (bool) ($item['is_overdue'] ?? false)) {
        return 'fail';
    }

    return 'muted';
};
$entryGroups = [
    'deduction'   => 'deductions',
    'mistake'     => 'mistakes',
    'alternative' => 'solutions',
    'tip'         => 'tips',
    'note'        => 'notes',
];
$entryLabel = static fn (string $kind): string => (string) __('student.assignments.correction.kinds.' . $kind);
$workflowBadge = static function (string $status): string {
    if ($status === 'reviewed' || $status === 'graded') {
        return 'ok';
    }
    if (in_array($status, ['late', 'resubmission_requested'], true)) {
        return 'fail';
    }

    return 'warn';
};
?>
<section class="section student-page student-assignments-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('student.assignments.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('student.assignments.title')) ?></h1>
                <p class="section-lead"><?= e(__('student.assignments.lead')) ?></p>
            </div>
        </header>

        <?php $active = 'assignments'; require __DIR__ . '/_nav.php'; ?>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <?php if (!$supported): ?>
            <div class="course-feedback-empty"><p><?= e(__('student.assignments.unavailable')) ?></p></div>
        <?php elseif ($items === []): ?>
            <div class="course-feedback-empty">
                <p><?= e(__('student.assignments.empty')) ?></p>
            </div>
        <?php else: ?>
            <div class="assignment-grid" data-assignment-grid>
                <?php foreach ($items as $item): ?>
                    <?php
                    $assignmentId = (int) ($item['id'] ?? 0);
                    $attempts = (array) ($item['attempts'] ?? []);
                    $bestScore = $item['best_score'] ?? null;
                    $canSubmit = (bool) ($item['can_submit'] ?? false);
                    $isOpen = (bool) ($item['is_open'] ?? false);
                    $isOverdue = (bool) ($item['is_overdue'] ?? false);
                    $attemptCount = (int) ($item['attempt_count'] ?? count($attempts));
                    $allowedTypes = (array) ($item['allowed_types'] ?? []);
                    $maxFileMb = $item['max_file_mb'] ?? null;
                    $allowResubmission = (bool) ($item['allow_resubmission'] ?? true);
                    $maxAttempts = (int) ($item['max_attempts'] ?? \App\Services\Assignments::MAX_ATTEMPTS);
                    $latePolicy = (string) ($item['late_policy'] ?? 'block');
                    $allowText = (bool) ($item['allow_text'] ?? true);
                    $allowFiles = (bool) ($item['allow_files'] ?? true);
                    $allowLinks = (bool) ($item['allow_links'] ?? false);
                    $allowZip = (bool) ($item['allow_zip'] ?? true);
                    $allowCodeLab = (bool) ($item['allow_code_lab'] ?? true);
                    $workflow = (string) ($item['workflow_status'] ?? 'not_started');
                    $attachments = (array) ($item['attachments'] ?? ($item['resources'] ?? []));
                    $latest = $item['latest_submission'] ?? null;
                    $canDeleteLatest = (bool) ($item['can_delete_latest'] ?? false);
                    $tasks = (array) ($item['tasks'] ?? []);
                    $tasksCount = (int) ($item['tasks_count'] ?? count($tasks));
                    $correction = $item['correction'] ?? null;
                    $displayStatus = $statusLabel($item);
                    $effectiveMaxMb = is_int($maxFileMb) && $maxFileMb > 0
                        ? $maxFileMb
                        : max(1, (int) config('uploads.max_submission_mb', 20));
                    $typeLabels = array_map(
                        static fn (string $extension): string => (string) __('admin.assignments.file_types.' . $extension),
                        $allowedTypes
                    );
                    $filesHint = __('student.assignments.files_limit', ['max' => \App\Services\Assignments::MAX_FILES]);
                    $filesHint .= ' ' . ($allowedTypes === []
                        ? __('student.assignments.all_types') . '.'
                        : __('student.assignments.types_allowed', ['types' => implode('، ', $typeLabels)]));
                    $filesHint .= ' ' . __('student.assignments.max_mb', ['mb' => $effectiveMaxMb]);
                    $acceptAttr = $allowedTypes === [] ? '' : '.' . implode(',.', $allowedTypes);
                    $remaining = $item['remaining_seconds'] ?? null;
                    $maxScore = (float) ($item['max_score'] ?? 0);
                    $zipAllowed = $allowZip && $allowFiles && ($allowedTypes === [] || in_array('zip', $allowedTypes, true));
                    $codeLabUrl = url('code-lab/assignment/' . $assignmentId);
                    $methods = array_filter([
                        $allowCodeLab ? __('student.assignments.methods.code_lab') : '',
                        $zipAllowed ? __('student.assignments.methods.zip') : '',
                        $allowText ? __('student.assignments.methods.text') : '',
                        $allowLinks ? __('student.assignments.methods.link') : '',
                        ($allowFiles && !$zipAllowed) ? __('student.assignments.methods.files') : '',
                    ]);
                    ?>
                    <article class="student-assignment-card assignment-card" id="assignment-<?= $assignmentId ?>"
                             data-assignment-card data-workflow="<?= e($workflow) ?>"
                             data-status="<?= e($displayStatus) ?>">
                        <header class="student-assignment-head">
                            <div>
                                <span class="eyebrow"><?= e($courseTitle($item)) ?></span>
                                <h2 class="student-assignment-title"><?= e($title($item)) ?></h2>
                                <div class="student-assignment-badges">
                                    <span class="badge-nv <?= e($statusTone($item)) ?>" data-workflow-badge>
                                        <?= e($displayStatus) ?>
                                    </span>
                                    <?php if ($tasksCount > 0): ?>
                                        <span class="badge-nv muted"><?= e(__('student.assignments.tasks_count', ['count' => $tasksCount])) ?></span>
                                    <?php endif; ?>
                                    <?php if (!$allowResubmission): ?>
                                        <span class="badge-nv warn"><?= e(__('student.assignments.single_attempt')) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="student-assignment-grade">
                                <?php if ($bestScore !== null): ?>
                                    <span class="student-assignment-grade-value" dir="ltr">
                                        <?= e($num($bestScore)) ?> / <?= e($num($maxScore)) ?>
                                    </span>
                                    <span class="student-assignment-grade-label"><?= e(__('student.assignments.best_grade')) ?></span>
                                <?php else: ?>
                                    <span class="student-assignment-grade-value">—</span>
                                    <span class="student-assignment-grade-label"><?= e(__('student.assignments.no_grade')) ?></span>
                                <?php endif; ?>
                            </div>
                        </header>

                        <dl class="assignment-card-meta student-assignment-meta">
                            <div>
                                <dt><?= e(__('student.assignments.course_label')) ?></dt>
                                <dd><?= e($courseTitle($item)) ?></dd>
                            </div>
                            <div>
                                <dt><?= e(__('student.assignments.lesson_label')) ?></dt>
                                <dd><?= e($lessonTitle($item) !== '' ? $lessonTitle($item) : __('student.assignments.no_lesson')) ?></dd>
                            </div>
                            <div>
                                <dt><?= e(__('student.assignments.published_at')) ?></dt>
                                <dd dir="ltr"><?= e($fmtDate($item['publish_at'] ?? ($item['created_at'] ?? null)) ?: '—') ?></dd>
                            </div>
                            <div>
                                <dt><?= e(__('student.assignments.due')) ?></dt>
                                <dd dir="ltr"><?= e($fmtDate($item['due_at'] ?? null) ?: __('student.assignments.no_due')) ?></dd>
                            </div>
                            <div>
                                <dt><?= e(__('student.assignments.max_score')) ?></dt>
                                <dd dir="ltr"><?= e($num($maxScore)) ?></dd>
                            </div>
                            <div>
                                <dt><?= e(__('student.assignments.deadline_status')) ?></dt>
                                <dd>
                                    <?php if ($isOpen): ?>
                                        <span class="badge-nv ok"><?= e(__('student.assignments.open')) ?></span>
                                        <?php if ($remaining !== null): ?>
                                            <span class="student-assignment-remaining" data-remaining>
                                                <?= e($fmtRemaining((int) $remaining)) ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge-nv fail">
                                            <?= e($latePolicy === 'allow'
                                                ? __('student.assignments.overdue_late_allowed')
                                                : __('student.assignments.closed')) ?>
                                        </span>
                                    <?php endif; ?>
                                </dd>
                            </div>
                        </dl>

                        <?php if ($description($item) !== ''): ?>
                            <p class="student-assignment-desc"><?= nl2br(e($description($item))) ?></p>
                        <?php endif; ?>

                        <?php if ($workflow === 'resubmission_requested'): ?>
                            <p class="student-assignment-closed student-assignment-resubmit-note">
                                <?= e(__('student.assignments.resubmission_requested_lead')) ?>
                            </p>
                        <?php endif; ?>

                        <div class="assignment-card-actions">
                            <button type="button" class="btn btn-nv assignment-solve-btn" data-assignment-open="<?= $assignmentId ?>">
                                <?= icon('code', 'btn-icon') ?>
                                <?= e(__('student.assignments.solve')) ?>
                            </button>
                            <?php if ($correction !== null): ?>
                                <span class="badge-nv ok"><?= e(__('student.assignments.correction.received')) ?></span>
                            <?php endif; ?>
                        </div>

                        <dialog class="assignment-dialog" id="assignment-dialog-<?= $assignmentId ?>" data-assignment-dialog="<?= $assignmentId ?>"
                                aria-labelledby="assignment-dialog-title-<?= $assignmentId ?>">
                            <div class="assignment-dialog-card">
                                <header class="assignment-dialog-head">
                                    <div>
                                        <span class="eyebrow"><?= e($courseTitle($item)) ?></span>
                                        <h2 id="assignment-dialog-title-<?= $assignmentId ?>"><?= e($title($item)) ?></h2>
                                    </div>
                                    <button type="button" class="assignment-dialog-close" data-assignment-close
                                            aria-label="<?= e(__('student.assignments.close')) ?>">
                                        <?= icon('x') ?>
                                    </button>
                                </header>

                                <div class="assignment-dialog-body">
                                    <div class="assignment-detail-grid">
                                        <div>
                                            <dt><?= e(__('student.assignments.lesson_label')) ?></dt>
                                            <dd><?= e($lessonTitle($item) !== '' ? $lessonTitle($item) : __('student.assignments.no_lesson')) ?></dd>
                                        </div>
                                        <div>
                                            <dt><?= e(__('student.assignments.published_at')) ?></dt>
                                            <dd dir="ltr"><?= e($fmtDate($item['publish_at'] ?? ($item['created_at'] ?? null)) ?: '—') ?></dd>
                                        </div>
                                        <div>
                                            <dt><?= e(__('student.assignments.due')) ?></dt>
                                            <dd dir="ltr"><?= e($fmtDate($item['due_at'] ?? null) ?: __('student.assignments.no_due')) ?></dd>
                                        </div>
                                        <div>
                                            <dt><?= e(__('student.assignments.max_score')) ?></dt>
                                            <dd dir="ltr"><?= e($num($maxScore)) ?></dd>
                                        </div>
                                        <div>
                                            <dt><?= e(__('student.assignments.columns_status')) ?></dt>
                                            <dd><span class="badge-nv <?= e($statusTone($item)) ?>"><?= e($displayStatus) ?></span></dd>
                                        </div>
                                        <div>
                                            <dt><?= e(__('student.assignments.tasks_count', ['count' => $tasksCount])) ?></dt>
                                            <dd><?= e($tasksCount > 0 ? __('student.assignments.tasks_label') : __('student.assignments.no_tasks')) ?></dd>
                                        </div>
                                    </div>

                                    <?php if ($description($item) !== ''): ?>
                                        <section class="assignment-dialog-section">
                                            <h3><?= e(__('student.assignments.required_description')) ?></h3>
                                            <p><?= nl2br(e($description($item))) ?></p>
                                        </section>
                                    <?php endif; ?>

                                    <section class="assignment-dialog-section">
                                        <h3><?= e(__('student.assignments.instructions')) ?></h3>
                                        <?php if ((string) ($item['instructions_html'] ?? '') !== ''): ?>
                                            <div class="assignment-rich"><?= (string) $item['instructions_html'] ?></div>
                                        <?php elseif ((string) ($item['instructions_ar'] ?? '') !== ''): ?>
                                            <div class="assignment-rich"><?= nl2br(e((string) $item['instructions_ar'])) ?></div>
                                        <?php else: ?>
                                            <p class="muted"><?= e(__('student.assignments.no_instructions')) ?></p>
                                        <?php endif; ?>
                                    </section>

                                    <?php if ($tasks !== []): ?>
                                        <section class="assignment-dialog-section">
                                            <h3><?= e(__('student.assignments.tasks_title')) ?> <span dir="ltr">(<?= count($tasks) ?>)</span></h3>
                                            <ol class="assignment-task-list">
                                                <?php foreach ($tasks as $taskIndex => $task): ?>
                                                    <li class="assignment-task-item">
                                                        <div class="assignment-task-head">
                                                            <strong><?= e(__('student.assignments.task_number', ['number' => $taskIndex + 1])) ?>: <?= e((string) ($task['title_ar'] ?? '')) ?></strong>
                                                            <?php if ($task['max_score'] !== null && $task['max_score'] !== ''): ?>
                                                                <span class="badge-nv muted" dir="ltr"><?= e($num($task['max_score'])) ?></span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <?php if ((string) ($task['description_html'] ?? '') !== ''): ?>
                                                            <div class="assignment-rich"><?= (string) $task['description_html'] ?></div>
                                                        <?php endif; ?>
                                                        <?php if ((array) ($task['required_list'] ?? []) !== []): ?>
                                                            <p class="assignment-task-required">
                                                                <strong><?= e(__('student.assignments.task_required_files')) ?>:</strong>
                                                                <span dir="ltr"><?= e(implode('، ', (array) $task['required_list'])) ?></span>
                                                            </p>
                                                        <?php endif; ?>
                                                        <?php if ((string) ($task['notes_html'] ?? '') !== ''): ?>
                                                            <div class="assignment-task-notes">
                                                                <strong><?= e(__('student.assignments.task_notes')) ?>:</strong>
                                                                <?= (string) $task['notes_html'] ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ol>
                                        </section>
                                    <?php endif; ?>

                                    <?php if ($attachments !== []): ?>
                                        <section class="assignment-dialog-section student-assignment-attachments">
                                            <h3><?= e(__('student.assignments.attachments')) ?></h3>
                                            <ul class="student-assignment-files">
                                                <?php foreach ($attachments as $attachment): ?>
                                                    <li>
                                                        <a href="<?= e((string) ($attachment['url'] ?? '')) ?>" target="_blank" rel="noopener">
                                                            <?= e((string) ($attachment['original_name'] ?? '')) ?>
                                                        </a>
                                                        <span class="muted" dir="ltr">(<?= e($fmtSize((int) ($attachment['size_bytes'] ?? 0))) ?>)</span>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </section>
                                    <?php endif; ?>

                                    <section class="assignment-dialog-section">
                                        <h3><?= e(__('student.assignments.methods_title')) ?></h3>
                                        <p class="assignment-methods"><?= e(implode('، ', $methods)) ?></p>
                                        <div class="assignment-submit-actions">
                                            <?php if ($allowCodeLab): ?>
                                                <?php if ($canSubmit): ?>
                                                    <a class="btn btn-nv" href="<?= e($codeLabUrl) ?>" data-code-lab-link>
                                                        <?= icon('code', 'btn-icon') ?>
                                                        <?= e(__('student.assignments.solve_code_lab')) ?>
                                                    </a>
                                                <?php else: ?>
                                                    <span class="btn btn-ghost is-disabled" aria-disabled="true">
                                                        <?= icon('code', 'btn-icon') ?>
                                                        <?= e(__('student.assignments.solve_code_lab')) ?>
                                                    </span>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                            <?php if ($zipAllowed && $canSubmit): ?>
                                                <button type="button" class="btn btn-nv" data-assignment-zip-toggle="<?= $assignmentId ?>">
                                                    <?= icon('upload', 'btn-icon') ?>
                                                    <?= e(__('student.assignments.upload_zip')) ?>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                        <p class="muted assignment-method-hint">
                                            <?= e(__('student.assignments.method_policy_hint', [
                                                'attempts' => $maxAttempts,
                                                'resubmission' => $allowResubmission
                                                    ? __('student.assignments.resubmission_yes')
                                                    : __('student.assignments.resubmission_no'),
                                            ])) ?>
                                        </p>
                                    </section>

                                    <?php if ($correction !== null && is_array($correction)): ?>
                                        <section class="assignment-dialog-section assignment-correction" data-assignment-correction>
                                            <h3><?= e(__('student.assignments.correction.title')) ?></h3>
                                            <p class="assignment-correction-meta">
                                                <span class="badge-nv ok" dir="ltr">
                                                    <?= e($num($correction['score'] ?? 0)) ?> / <?= e($num($maxScore)) ?>
                                                </span>
                                                <span><?= e(__('student.assignments.correction.attempt', ['number' => (int) ($correction['attempt_no'] ?? 0)])) ?></span>
                                                <?php if (!empty($correction['sent_at'])): ?>
                                                    <span dir="ltr"><?= e($fmtDate($correction['sent_at'])) ?></span>
                                                <?php endif; ?>
                                            </p>
                                            <?php if ((array) ($correction['submission_tasks'] ?? []) !== []): ?>
                                                <ul class="assignment-correction-tasks">
                                                    <?php foreach ((array) $correction['submission_tasks'] as $taskResult): ?>
                                                        <li>
                                                            <strong><?= e((string) ($taskResult['task_title'] ?? '')) ?></strong>
                                                            <?php if (($taskResult['score'] ?? null) !== null): ?>
                                                                <span class="badge-nv ok" dir="ltr">
                                                                    <?= e($num($taskResult['score'])) ?> /
                                                                    <?= e($num($taskResult['max_score'] ?? $maxScore)) ?>
                                                                </span>
                                                            <?php endif; ?>
                                                            <?php if ((string) ($taskResult['feedback'] ?? '') !== ''): ?>
                                                                <p><?= nl2br(e((string) $taskResult['feedback'])) ?></p>
                                                            <?php endif; ?>
                                                        </li>
                                                    <?php endforeach; ?>
                                                </ul>
                                            <?php endif; ?>
                                            <?php
                                            $grouped = [];
                                            foreach ((array) ($correction['entries'] ?? []) as $entry) {
                                                $kind = (string) ($entry['kind'] ?? 'note');
                                                $grouped[$kind][] = $entry;
                                            }
                                            ?>
                                            <?php foreach ($entryGroups as $kind => $groupKey): ?>
                                                <?php if (!empty($grouped[$kind])): ?>
                                                    <div class="assignment-correction-group" data-kind="<?= e($kind) ?>">
                                                        <h4><?= e(__('student.assignments.correction.groups.' . $groupKey)) ?></h4>
                                                        <ul>
                                                            <?php foreach ($grouped[$kind] as $entry): ?>
                                                                <li>
                                                                    <?php if (!empty($entry['task_title'])): ?>
                                                                        <span class="badge-nv muted"><?= e((string) $entry['task_title']) ?></span>
                                                                    <?php endif; ?>
                                                                    <?= nl2br(e((string) ($entry['body'] ?? ''))) ?>
                                                                </li>
                                                            <?php endforeach; ?>
                                                        </ul>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </section>
                                    <?php endif; ?>

                                    <div class="student-assignment-attempts">
                                        <h3 class="student-assignment-subtitle">
                                            <?= e(__('student.assignments.attempts')) ?>
                                            <span dir="ltr">(<?= $attemptCount ?>/<?= $maxAttempts ?>)</span>
                                        </h3>

                                        <?php if ($attempts === []): ?>
                                            <p class="student-assignment-empty"><?= e(__('student.assignments.no_attempts')) ?></p>
                                        <?php else: ?>
                                            <ul class="student-assignment-attempt-list">
                                                <?php foreach (array_reverse($attempts) as $attempt): ?>
                                                    <?php
                                                    $attemptWorkflow = (string) ($attempt['workflow_status'] ?? (string) ($attempt['status'] ?? 'submitted'));
                                                    $attemptId = (int) ($attempt['id'] ?? 0);
                                                    ?>
                                                    <li>
                                                        <div class="student-assignment-attempt-head">
                                                            <strong><?= e(__('student.assignments.attempt_no', ['number' => (int) ($attempt['attempt_no'] ?? 0)])) ?></strong>
                                                            <span dir="ltr"><?= e($fmtDate($attempt['submitted_at'] ?? null)) ?></span>
                                                            <span class="badge-nv <?= e($workflowBadge($attemptWorkflow)) ?>">
                                                                <?= e($workflowLabel($attemptWorkflow)) ?>
                                                            </span>
                                                            <?php if ((string) ($attempt['source'] ?? '') === 'code_lab'): ?>
                                                                <span class="badge-nv muted"><?= e(__('student.assignments.source_code_lab')) ?></span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="student-assignment-attempt-result">
                                                            <?php if ($attempt['score'] !== null): ?>
                                                                <span class="badge-nv ok" dir="ltr"><?= e($num($attempt['score'])) ?> / <?= e($num($maxScore)) ?></span>
                                                            <?php elseif ($attemptWorkflow === 'resubmission_requested'): ?>
                                                                <span class="badge-nv fail"><?= e(__('student.assignments.resubmission_requested')) ?></span>
                                                            <?php else: ?>
                                                                <span class="badge-nv warn"><?= e(__('student.assignments.pending_grade')) ?></span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <?php if ((string) ($attempt['text_answer'] ?? '') !== ''): ?>
                                                            <div class="student-assignment-answer">
                                                                <strong><?= e(__('student.assignments.text_answer')) ?>:</strong>
                                                                <p><?= nl2br(e((string) $attempt['text_answer'])) ?></p>
                                                            </div>
                                                        <?php endif; ?>
                                                        <?php if ((string) ($attempt['link_url'] ?? '') !== ''): ?>
                                                            <p class="student-assignment-link">
                                                                <strong><?= e(__('student.assignments.link_answer')) ?>:</strong>
                                                                <a href="<?= e((string) $attempt['link_url']) ?>" target="_blank" rel="noopener nofollow">
                                                                    <?= e((string) $attempt['link_url']) ?>
                                                                </a>
                                                            </p>
                                                        <?php endif; ?>
                                                        <?php if ((array) ($attempt['snapshot_files'] ?? []) !== []): ?>
                                                            <ul class="student-assignment-files">
                                                                <?php foreach ((array) $attempt['snapshot_files'] as $snap): ?>
                                                                    <li><code dir="ltr"><?= e((string) ($snap['path'] ?? '')) ?></code></li>
                                                                <?php endforeach; ?>
                                                            </ul>
                                                        <?php endif; ?>
                                                        <?php if ((array) ($attempt['zip_entries'] ?? []) !== []): ?>
                                                            <details class="assignment-zip-entries">
                                                                <summary><?= e(__('student.assignments.zip_contents', ['count' => count((array) $attempt['zip_entries'])])) ?></summary>
                                                                <ul>
                                                                    <?php foreach ((array) $attempt['zip_entries'] as $zipEntry): ?>
                                                                        <li><code dir="ltr"><?= e((string) ($zipEntry['name'] ?? '')) ?></code></li>
                                                                    <?php endforeach; ?>
                                                                </ul>
                                                            </details>
                                                        <?php endif; ?>
                                                        <?php if ((array) ($attempt['files'] ?? []) !== []): ?>
                                                            <ul class="student-assignment-files">
                                                                <?php foreach ((array) ($attempt['files'] ?? []) as $file): ?>
                                                                    <li>
                                                                        <a href="<?= e((string) ($file['url'] ?? '')) ?>" target="_blank" rel="noopener">
                                                                            <?= e((string) ($file['original_name'] ?? '')) ?>
                                                                        </a>
                                                                    </li>
                                                                <?php endforeach; ?>
                                                            </ul>
                                                        <?php endif; ?>
                                                        <?php if ((string) ($attempt['feedback'] ?? '') !== ''): ?>
                                                            <p class="student-assignment-feedback"><?= nl2br(e((string) $attempt['feedback'])) ?></p>
                                                        <?php endif; ?>
                                                        <?php if ($canDeleteLatest && $latest !== null && (int) ($latest['id'] ?? 0) === $attemptId): ?>
                                                            <form class="student-assignment-delete-attempt"
                                                                  method="post"
                                                                  action="<?= e(url('student/assignments/submissions/' . $attemptId . '/delete')) ?>"
                                                                  data-confirm="<?= e(__('student.assignments.delete_confirm')) ?>">
                                                                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                                                <button class="btn btn-ghost btn-sm" type="submit">
                                                                    <?= e(__('student.assignments.delete_attempt')) ?>
                                                                </button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                    </div>

                                    <?php if ($zipAllowed && $canSubmit): ?>
                                        <form class="student-assignment-submit assignment-zip-form"
                                              id="assignment-zip-form-<?= $assignmentId ?>"
                                              method="post"
                                              action="<?= e(url('student/assignments/' . $assignmentId . '/submit')) ?>"
                                              enctype="multipart/form-data"
                                              data-assign-student-form
                                              data-assignment-zip-form="<?= $assignmentId ?>"
                                              data-remove-files-label="<?= e(__('student.assignments.remove_files')) ?>"
                                              data-confirm="<?= e(__('student.assignments.submit_confirm')) ?>"
                                              hidden>
                                            <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                            <h3 class="student-assignment-subtitle"><?= e(__('student.assignments.zip_title')) ?></h3>
                                            <p class="muted"><?= e(__('student.assignments.zip_hint')) ?></p>
                                            <div class="field-nv">
                                                <label for="assignment-zip-<?= $assignmentId ?>"><?= e(__('student.assignments.zip_label')) ?></label>
                                                <input type="file"
                                                       id="assignment-zip-<?= $assignmentId ?>"
                                                       name="files[]"
                                                       accept=".zip,application/zip,application/x-zip-compressed"
                                                       data-file-input
                                                       required>
                                                <div class="student-assignment-file-list" data-file-list hidden></div>
                                            </div>
                                            <button class="btn btn-nv" type="submit">
                                                <?= icon('upload', 'btn-icon') ?><?= e(__('student.assignments.upload_zip')) ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($canSubmit && ($allowText || $allowLinks || $allowFiles)): ?>
                                        <details class="assignment-other-methods" <?= $zipAllowed ? '' : 'open' ?>>
                                            <summary><?= e(__('student.assignments.other_methods')) ?></summary>
                                            <form class="student-assignment-submit"
                                                  method="post"
                                                  action="<?= e(url('student/assignments/' . $assignmentId . '/submit')) ?>"
                                                  enctype="multipart/form-data"
                                                  data-assign-student-form
                                                  data-remove-files-label="<?= e(__('student.assignments.remove_files')) ?>"
                                                  data-confirm="<?= e(__('student.assignments.submit_confirm')) ?>">
                                                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                                <?php if ($attemptCount > 0): ?>
                                                    <p class="student-assignment-replace-hint"><?= e(__('student.assignments.replace_hint')) ?></p>
                                                <?php endif; ?>
                                                <?php if ($isOverdue && $latePolicy === 'allow'): ?>
                                                    <p class="student-assignment-late-note"><?= e(__('student.assignments.late_note')) ?></p>
                                                <?php endif; ?>

                                                <?php if ($allowText): ?>
                                                    <div class="field-nv">
                                                        <label for="assignment-text-<?= $assignmentId ?>">
                                                            <?= e(__('student.assignments.text_label')) ?>
                                                        </label>
                                                        <textarea id="assignment-text-<?= $assignmentId ?>"
                                                                  name="text_answer"
                                                                  rows="4"
                                                                  maxlength="<?= (int) \App\Services\Assignments::MAX_TEXT ?>"
                                                                  placeholder="<?= e(__('student.assignments.text_placeholder')) ?>"></textarea>
                                                    </div>
                                                <?php endif; ?>

                                                <?php if ($allowLinks): ?>
                                                    <div class="field-nv">
                                                        <label for="assignment-link-<?= $assignmentId ?>">
                                                            <?= e(__('student.assignments.link_label')) ?>
                                                        </label>
                                                        <input type="url"
                                                               id="assignment-link-<?= $assignmentId ?>"
                                                               name="link_url"
                                                               dir="ltr"
                                                               maxlength="<?= (int) \App\Services\Assignments::MAX_LINK ?>"
                                                               placeholder="https://">
                                                    </div>
                                                <?php endif; ?>

                                                <?php if ($allowFiles): ?>
                                                    <div class="field-nv">
                                                        <label for="assignment-files-<?= $assignmentId ?>">
                                                            <?= e(__('student.assignments.files_label')) ?>
                                                        </label>
                                                        <input type="file"
                                                               id="assignment-files-<?= $assignmentId ?>"
                                                               name="files[]"
                                                               multiple
                                                               data-file-input
                                                               <?php if ($acceptAttr !== ''): ?>accept="<?= e($acceptAttr) ?>"<?php endif; ?>>
                                                        <span class="admin-create-hint"><?= e($filesHint) ?></span>
                                                        <div class="student-assignment-file-list" data-file-list hidden></div>
                                                    </div>
                                                <?php endif; ?>

                                                <button class="btn btn-nv" type="submit">
                                                    <?= icon('upload', 'btn-icon') ?><?= e(__('student.assignments.submit')) ?>
                                                </button>
                                            </form>
                                        </details>
                                    <?php elseif (!$canSubmit): ?>
                                        <?php if (!$isOpen && $latePolicy !== 'allow'): ?>
                                            <p class="student-assignment-closed"><?= e(__('student.assignments.closed_lead')) ?></p>
                                        <?php elseif (!$allowResubmission && $attemptCount > 0 && $workflow !== 'resubmission_requested'): ?>
                                            <p class="student-assignment-closed"><?= e(__('student.assignments.resubmission_closed')) ?></p>
                                        <?php elseif ($attemptCount >= $maxAttempts): ?>
                                            <p class="student-assignment-closed"><?= e(__('student.assignments.attempts_limit')) ?></p>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </dialog>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
