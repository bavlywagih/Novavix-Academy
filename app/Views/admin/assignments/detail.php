<?php

declare(strict_types=1);

/** @var array<string, mixed> $assignment */
/** @var array<int, array<string, mixed>> $attempts */
/** @var array<int, array<string, mixed>> $resources */
/** @var array<int, array<string, mixed>> $courses */
/** @var array<string, string> $errors */
/** @var array<string, mixed> $old */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */
/** @var bool $canManage */
/** @var string $area */
/** @var string $base */

$area = $area ?? "admin";
$base = $base ?? "admin/assignments";
$isAdmin = $area === "admin";
$errors = $errors ?? [];
$old = $old ?? [];
$courses = $courses ?? [];
$resources = $resources ?? [];
$exemptions = $exemptions ?? [];
$supportsOptional = (bool) ($supportsOptional ?? false);
$supportsExemptions = (bool) ($supportsExemptions ?? false);
$supportsWorkspace = (bool) ($supportsWorkspace ?? false);
$supportsPhase27 = (bool) ($supportsPhase27 ?? false);
$tasks = (array) ($assignment['tasks'] ?? []);

$title = (string) ($assignment['title_ar'] ?? '');
$courseTitle = (string) ($assignment['course_title_ar'] ?? '');
$description = (string) ($assignment['description_ar'] ?? '');
$instructions = (string) ($assignment['instructions_ar'] ?? '');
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
$num = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
$assignmentId = (int) ($assignment['id'] ?? 0);
$workflowLabel = static fn (string $status): string => __('admin.assignments.workflow.' . $status);
$supportsPolicy = (bool) ($supportsPolicy ?? false);
$policyTypes = $supportsPolicy ? (array) ($assignment['allowed_types'] ?? []) : [];
$policyMaxMb = $supportsPolicy && ($assignment['max_file_mb'] ?? null) !== null
    ? (int) $assignment['max_file_mb']
    : null;
$policyResubmission = (bool) ($assignment['allow_resubmission'] ?? true);
$globalMaxFileMb = max(1, (int) ($globalMaxFileMb ?? config('uploads.max_submission_mb', 20)));
$policyTypesLabel = $policyTypes === []
    ? __('admin.assignments.policy.all_types')
    : implode('، ', array_map(
        static fn (string $extension): string => (string) __('admin.assignments.file_types.' . $extension),
        $policyTypes
    ));
$hasErrors = $errors !== [];
?>
<section class="<?= $isAdmin ? 'account-page' : 'section' ?> admin-assignments-page instructor-assignments-page">
    <div class="nv-container<?= $isAdmin ? ' admin-shell' : '' ?>">
        <?php if ($isAdmin): ?>
            <?php $active = 'assignments'; require __DIR__ . '/../partials/nav.php'; ?>
        <?php else: ?>
            <?php $active = 'assignments'; require __DIR__ . '/../../instructor/_nav.php'; ?>
        <?php endif; ?>

        <header class="<?= $isAdmin ? 'account-head admin-users-head' : 'student-hero' ?>">
            <div>
                <span class="eyebrow"><?= e(__('admin.assignments.eyebrow')) ?></span>
                <h1 class="section-title"><?= e($title) ?></h1>
                <p class="section-lead"><?= e($courseTitle) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url($base)) ?>">
                    <?= icon('arrow-left', 'btn-icon') ?><?= e(__('admin.assignments.back')) ?>
                </a>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <div class="admin-assignment-meta">
            <p>
                <strong><?= e(__('admin.assignments.columns.lesson')) ?>:</strong>
                <span><?= e((string) ($assignment['lesson_title_ar'] ?? '') !== '' ? (string) $assignment['lesson_title_ar'] : __('admin.assignments.form.no_lesson')) ?></span>
            </p>
            <?php if ($supportsPhase27): ?>
                <p>
                    <strong><?= e(__('admin.assignments.form.publish_date')) ?>:</strong>
                    <span dir="ltr"><?= e($fmtDate($assignment['publish_at'] ?? null) ?: '—') ?></span>
                </p>
            <?php endif; ?>
            <p>
                <strong><?= e(__('admin.assignments.columns.due')) ?>:</strong>
                <span dir="ltr"><?= e($fmtDate($assignment['due_at'] ?? null) ?: __('admin.assignments.no_due')) ?></span>
            </p>
            <p>
                <strong><?= e(__('admin.assignments.form.max_score')) ?>:</strong>
                <span dir="ltr"><?= e($num($assignment['max_score'] ?? 0)) ?></span>
            </p>
            <p>
                <strong><?= e(__('admin.assignments.columns.status')) ?>:</strong>
                <span class="badge-nv <?= (int) ($assignment['is_published'] ?? 0) === 1 ? 'ok' : 'warn' ?>">
                    <?= e((int) ($assignment['is_published'] ?? 0) === 1
                        ? __('admin.assignments.published')
                        : __('admin.assignments.draft')) ?>
                </span>
            </p>
            <?php if ($supportsOptional): ?>
                <p>
                    <strong><?= e(__('admin.assignments.form.is_optional')) ?>:</strong>
                    <span class="badge-nv <?= (int) ($assignment['is_optional'] ?? 0) === 1 ? 'warn' : 'ok' ?>">
                        <?= e((int) ($assignment['is_optional'] ?? 0) === 1
                            ? __('admin.assignments.optional_yes')
                            : __('admin.assignments.optional_no')) ?>
                    </span>
                </p>
            <?php endif; ?>
            <?php if ($supportsWorkspace): ?>
                <p>
                    <strong><?= e(__('admin.assignments.form.max_attempts')) ?>:</strong>
                    <span dir="ltr"><?= (int) ($assignment['max_attempts'] ?? 10) ?></span>
                </p>
                <p>
                    <strong><?= e(__('admin.assignments.form.late_policy')) ?>:</strong>
                    <span class="badge-nv <?= (string) ($assignment['late_policy'] ?? 'block') === 'allow' ? 'ok' : 'warn' ?>">
                        <?= e((string) ($assignment['late_policy'] ?? 'block') === 'allow'
                            ? __('admin.assignments.form.late_allow')
                            : __('admin.assignments.form.late_block')) ?>
                    </span>
                </p>
                <p>
                    <strong><?= e(__('admin.assignments.form.submission_types')) ?>:</strong>
                    <span>
                        <?= e(implode('، ', array_filter([
                            (int) ($assignment['allow_text'] ?? 1) === 1 ? __('admin.assignments.form.allow_text') : '',
                            (int) ($assignment['allow_files'] ?? 1) === 1 ? __('admin.assignments.form.allow_files') : '',
                            (int) ($assignment['allow_links'] ?? 0) === 1 ? __('admin.assignments.form.allow_links') : '',
                            ($supportsPhase27 && (int) ($assignment['allow_zip'] ?? 1) === 1) ? __('admin.assignments.form.allow_zip') : '',
                            ($supportsPhase27 && (int) ($assignment['allow_code_lab'] ?? 1) === 1) ? __('admin.assignments.form.allow_code_lab') : '',
                        ]))) ?>
                    </span>
                </p>
                <?php if ($supportsPhase27): ?>
                    <p>
                        <strong><?= e(__('admin.assignments.tasks.title')) ?>:</strong>
                        <span dir="ltr"><?= count($tasks) ?></span>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($supportsPolicy): ?>
                <p>
                    <strong><?= e(__('admin.assignments.policy.allowed_types')) ?>:</strong>
                    <span><?= e($policyTypesLabel) ?></span>
                </p>
                <p>
                    <strong><?= e(__('admin.assignments.policy.max_file_mb')) ?>:</strong>
                    <span>
                        <?= e($policyMaxMb !== null
                            ? __('admin.assignments.policy.max_file_value', ['mb' => $policyMaxMb])
                            : __('admin.assignments.policy.max_file_default', ['max' => $globalMaxFileMb])) ?>
                    </span>
                </p>
                <p>
                    <strong><?= e(__('admin.assignments.policy.resubmission')) ?>:</strong>
                    <span class="badge-nv <?= $policyResubmission ? 'ok' : 'warn' ?>">
                        <?= e($policyResubmission
                            ? __('admin.assignments.policy.resubmission_yes')
                            : __('admin.assignments.policy.resubmission_no')) ?>
                    </span>
                </p>
            <?php endif; ?>
        </div>

        <?php if ($description !== ''): ?>
            <div class="admin-assignment-instructions">
                <h2 class="section-title"><?= e(__('admin.assignments.form.description_ar')) ?></h2>
                <p><?= nl2br(e($description)) ?></p>
            </div>
        <?php endif; ?>

        <?php if ($instructions !== ''): ?>
            <div class="admin-assignment-instructions">
                <h2 class="section-title"><?= e(__('admin.assignments.form.instructions')) ?></h2>
                <?php if ((string) ($assignment['instructions_html'] ?? '') !== ''): ?>
                    <div class="assignment-rich"><?= (string) $assignment['instructions_html'] ?></div>
                <?php else: ?>
                    <p><?= nl2br(e($instructions)) ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($supportsPhase27 && $tasks !== []): ?>
            <div class="admin-assignment-instructions admin-assignment-tasks">
                <h2 class="section-title"><?= e(__('admin.assignments.tasks.title')) ?> <span dir="ltr">(<?= count($tasks) ?>)</span></h2>
                <ol class="assignment-task-list">
                    <?php foreach ($tasks as $taskIndex => $task): ?>
                        <li class="assignment-task-item">
                            <strong><?= e(__('student.assignments.task_number', ['number' => $taskIndex + 1])) ?>: <?= e((string) ($task['title_ar'] ?? '')) ?></strong>
                            <?php if ($task['max_score'] !== null && $task['max_score'] !== ''): ?>
                                <span class="badge-nv muted" dir="ltr"><?= e($num($task['max_score'])) ?></span>
                            <?php endif; ?>
                            <?php if ((string) ($task['description_html'] ?? '') !== ''): ?>
                                <div class="assignment-rich"><?= (string) $task['description_html'] ?></div>
                            <?php endif; ?>
                            <?php if ((array) ($task['required_list'] ?? []) !== []): ?>
                                <p class="muted"><strong><?= e(__('admin.assignments.tasks.field_required_files')) ?>:</strong> <span dir="ltr"><?= e(implode('، ', (array) $task['required_list'])) ?></span></p>
                            <?php endif; ?>
                            <?php if ((string) ($task['notes_html'] ?? '') !== ''): ?>
                                <div class="assignment-rich"><strong><?= e(__('admin.assignments.tasks.field_notes')) ?>:</strong> <?= (string) $task['notes_html'] ?></div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        <?php endif; ?>

        <?php if ($supportsWorkspace): ?>
            <div class="admin-assignment-resources">
                <h2 class="section-title"><?= e(__('admin.assignments.form.attachments')) ?></h2>
                <?php if ($resources === []): ?>
                    <p class="muted"><?= e(__('admin.assignments.policy.no_attachments')) ?></p>
                <?php else: ?>
                    <ul class="admin-assignment-files">
                        <?php foreach ($resources as $resource): ?>
                            <li>
                                <a href="<?= e((string) ($resource['url'] ?? '')) ?>" target="_blank" rel="noopener">
                                    <?= e((string) ($resource['original_name'] ?? '')) ?>
                                </a>
                                <span class="muted" dir="ltr">(<?= e($fmtSize((int) ($resource['size_bytes'] ?? 0))) ?>)</span>
                                <?php if ($canManage): ?>
                                    <form method="post"
                                          class="inline-form"
                                          action="<?= e(url($base . '/' . $assignmentId . '/resources/' . (int) ($resource['id'] ?? 0) . '/delete')) ?>"
                                          data-confirm="<?= e(__('admin.assignments.resource_delete_confirm')) ?>">
                                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                        <button class="btn btn-ghost btn-sm" type="submit">
                                            <?= e(__('admin.assignments.resource_delete')) ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($supportsExemptions): ?>
            <div class="admin-assignment-resources admin-assignment-exemptions">
                <h2 class="section-title"><?= e(__('admin.assignments.exemptions.title')) ?></h2>
                <p class="muted"><?= e(__('admin.assignments.exemptions.hint')) ?></p>
                <?php if ($exemptions === []): ?>
                    <p class="muted"><?= e(__('admin.assignments.exemptions.empty')) ?></p>
                <?php else: ?>
                    <ul class="admin-assignment-files admin-exemptions-list">
                        <?php foreach ($exemptions as $exemption): ?>
                            <li>
                                <strong><?= e((string) ($exemption['student_name'] ?? '')) ?></strong>
                                <span dir="ltr"><?= e((string) ($exemption['email'] ?? '')) ?></span>
                                <?php if ((string) ($exemption['reason'] ?? '') !== ''): ?>
                                    <span class="muted">— <?= e((string) $exemption['reason']) ?></span>
                                <?php endif; ?>
                                <?php if ($canManage): ?>
                                    <form method="post"
                                          class="inline-form"
                                          action="<?= e(url($base . '/' . $assignmentId . '/exemptions/' . (int) ($exemption['id'] ?? 0) . '/delete')) ?>"
                                          data-confirm="<?= e(__('admin.assignments.exemptions.remove_confirm')) ?>">
                                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                        <button class="btn btn-ghost btn-sm" type="submit">
                                            <?= e(__('admin.assignments.exemptions.remove')) ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($canManage): ?>
                    <form class="admin-assignment-exemption-form"
                          method="post"
                          action="<?= e(url($base . '/' . $assignmentId . '/exemptions')) ?>">
                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                        <div class="admin-create-grid">
                            <div class="field-nv">
                                <label for="exemption-email-<?= $assignmentId ?>">
                                    <?= e(__('admin.assignments.exemptions.email')) ?>
                                </label>
                                <input type="email"
                                       id="exemption-email-<?= $assignmentId ?>"
                                       name="email"
                                       dir="ltr"
                                       required
                                       placeholder="student@example.com">
                            </div>
                            <div class="field-nv">
                                <label for="exemption-reason-<?= $assignmentId ?>">
                                    <?= e(__('admin.assignments.exemptions.reason')) ?>
                                </label>
                                <input type="text"
                                       id="exemption-reason-<?= $assignmentId ?>"
                                       name="reason"
                                       maxlength="255">
                            </div>
                        </div>
                        <button class="btn btn-nv" type="submit">
                            <?= e(__('admin.assignments.exemptions.add')) ?>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($canManage && $courses !== []): ?>
            <details class="assign-edit-disclosure" <?= $hasErrors ? 'open' : '' ?>>
                <summary class="btn btn-ghost"><?= e(__('admin.assignments.form.edit_title')) ?></summary>
                <?php
                $mode = 'edit';
                $formId = 'admin-assignment-edit-form';
                $action = url($base . '/' . $assignmentId);
                $cancelUrl = url($base . '/' . $assignmentId);
                require __DIR__ . '/_form.php';
                ?>
            </details>
        <?php endif; ?>

        <?php if ($attempts === []): ?>
            <p class="course-feedback-empty"><?= e(__('admin.assignments.no_attempts')) ?></p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="nv-table admin-assignment-table assign-attempts-table">
                    <caption class="visually-hidden"><?= e(__('admin.assignments.attempts_caption')) ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('admin.assignments.columns.student')) ?></th>
                            <th scope="col"><?= e(__('admin.assignments.columns.attempt')) ?></th>
                            <th scope="col"><?= e(__('admin.assignments.columns.submitted')) ?></th>
                            <th scope="col"><?= e(__('admin.assignments.columns.files')) ?></th>
                            <th scope="col"><?= e(__('admin.assignments.columns.score')) ?></th>
                            <th scope="col"><?= e(__('admin.assignments.columns.actions')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($attempts as $attempt): ?>
                            <?php
                            $submissionId = (int) ($attempt['id'] ?? 0);
                            $score = $attempt['score'] === null ? '' : (string) $attempt['score'];
                            $rawStatus = (string) ($attempt['status'] ?? 'submitted');
                            $workflow = (string) ($attempt['workflow_status'] ?? $rawStatus);
                            $attemptFiles = (array) ($attempt['files'] ?? []);
                            $snapshotFiles = (array) ($attempt['snapshot_files'] ?? []);
                            $submissionTasks = (array) ($attempt['submission_tasks'] ?? []);
                            $feedbackEntries = (array) ($attempt['feedback_entries'] ?? []);
                            $attemptHistory = (array) ($attempt['history'] ?? []);
                            $zipEntries = (array) ($attempt['zip_entries'] ?? []);
                            $hasSentCorrection = !empty($attempt['correction_sent_at']);
                            ?>
                            <tr>
                                <td>
                                    <strong><?= e((string) ($attempt['student_name'] ?? '')) ?></strong>
                                    <br>
                                    <small dir="ltr"><?= e((string) ($attempt['email'] ?? '')) ?></small>
                                </td>
                                <td>
                                    <?= (int) ($attempt['attempt_no'] ?? 0) ?>
                                    <span class="badge-nv <?= $workflow === 'reviewed' || $workflow === 'graded' ? 'ok' : ($workflow === 'late' || $workflow === 'resubmission_requested' ? 'fail' : 'warn') ?>">
                                        <?= e($workflowLabel($workflow)) ?>
                                    </span>
                                    <?php if ((string) ($attempt['source'] ?? '') === 'code_lab'): ?>
                                        <span class="badge-nv muted"><?= e(__('student.assignments.source_code_lab')) ?></span>
                                    <?php endif; ?>
                                    <?php if ($hasSentCorrection): ?>
                                        <span class="badge-nv ok"><?= e(__('admin.assignments.correction.sent_badge')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td dir="ltr"><?= e($fmtDate($attempt['submitted_at'] ?? null)) ?></td>
                                <td>
                                    <?php if ((string) ($attempt['text_answer'] ?? '') !== ''): ?>
                                        <details class="assign-answer-text">
                                            <summary><?= e(__('admin.assignments.columns.text_answer')) ?></summary>
                                            <p><?= nl2br(e((string) $attempt['text_answer'])) ?></p>
                                        </details>
                                    <?php endif; ?>
                                    <?php if ((string) ($attempt['link_url'] ?? '') !== ''): ?>
                                        <p class="assign-answer-link">
                                            <a href="<?= e((string) $attempt['link_url']) ?>" target="_blank" rel="noopener nofollow">
                                                <?= e((string) $attempt['link_url']) ?>
                                            </a>
                                        </p>
                                    <?php endif; ?>
                                    <?php if ($attemptFiles !== []): ?>
                                        <ul class="admin-assignment-files">
                                            <?php foreach ($attemptFiles as $file): ?>
                                                <li>
                                                    <a href="<?= e((string) ($file['url'] ?? '')) ?>" target="_blank" rel="noopener">
                                                        <?= e((string) ($file['original_name'] ?? '')) ?>
                                                    </a>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if ($snapshotFiles !== []): ?>
                                        <details class="assign-snapshot-files" open>
                                            <summary><?= e(__('admin.assignments.correction.snapshot_files', ['count' => count($snapshotFiles)])) ?></summary>
                                            <ul class="assign-code-list">
                                                <?php foreach ($snapshotFiles as $snapFile): ?>
                                                    <li>
                                                        <strong dir="ltr"><?= e((string) ($snapFile['path'] ?? '')) ?></strong>
                                                        <span class="muted" dir="ltr">(<?= e($fmtSize((int) ($snapFile['size_bytes'] ?? 0))) ?>)</span>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </details>
                                    <?php endif; ?>
                                    <?php if ($zipEntries !== []): ?>
                                        <details class="assign-snapshot-files">
                                            <summary><?= e(__('student.assignments.zip_contents', ['count' => count($zipEntries)])) ?></summary>
                                            <ul class="assign-code-list">
                                                <?php foreach ($zipEntries as $zipEntry): ?>
                                                    <li><code dir="ltr"><?= e((string) ($zipEntry['name'] ?? '')) ?></code></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </details>
                                    <?php endif; ?>
                                    <?php if ($attemptFiles === [] && $snapshotFiles === [] && (string) ($attempt['text_answer'] ?? '') === '' && (string) ($attempt['link_url'] ?? '') === ''): ?>
                                        <span class="muted"><?= e(__('admin.assignments.no_files')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td dir="ltr"><?= e($score !== '' ? $score : '—') ?></td>
                                <td>
                                    <?php if ($canManage): ?>
                                        <button type="button" class="btn btn-nv btn-sm" data-assignment-review-open="<?= $submissionId ?>">
                                            <?= e(__('admin.assignments.correction.open')) ?>
                                        </button>
                                        <div class="assign-attempt-actions">
                                            <?php if (in_array($rawStatus, ['submitted', 'late'], true)): ?>
                                                <form method="post"
                                                      action="<?= e(url($base . '/' . $assignmentId . '/submissions/' . $submissionId . '/review')) ?>">
                                                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                                    <button class="btn btn-ghost btn-sm" type="submit">
                                                        <?= e(__('admin.assignments.actions.mark_review')) ?>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <?php if (!in_array($rawStatus, ['graded', 'resubmission_requested'], true)): ?>
                                                <details class="assign-resubmit-details">
                                                    <summary class="btn btn-ghost btn-sm">
                                                        <?= e(__('admin.assignments.actions.request_resubmission')) ?>
                                                    </summary>
                                                    <form method="post"
                                                          class="assign-resubmit-form"
                                                          action="<?= e(url($base . '/' . $assignmentId . '/submissions/' . $submissionId . '/resubmission')) ?>">
                                                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                                        <label for="resub-feedback-<?= $submissionId ?>">
                                                            <?= e(__('admin.assignments.grade.resubmission_feedback')) ?>
                                                        </label>
                                                        <textarea id="resub-feedback-<?= $submissionId ?>"
                                                                  name="feedback"
                                                                  rows="2"><?= e((string) ($attempt['feedback'] ?? '')) ?></textarea>
                                                        <button class="btn btn-nv btn-sm" type="submit">
                                                            <?= e(__('admin.assignments.grade.resubmission_submit')) ?>
                                                        </button>
                                                    </form>
                                                </details>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span dir="ltr"><?= e($score !== '' ? $score : '—') ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($canManage): ?>
                <?php foreach ($attempts as $attempt): ?>
                    <?php
                    $submissionId = (int) ($attempt['id'] ?? 0);
                    $score = $attempt['score'] === null ? '' : (string) $attempt['score'];
                    $snapshotFiles = (array) ($attempt['snapshot_files'] ?? []);
                    $submissionTasks = (array) ($attempt['submission_tasks'] ?? []);
                    $feedbackEntries = (array) ($attempt['feedback_entries'] ?? []);
                    $attemptHistory = (array) ($attempt['history'] ?? []);
                    $attemptFiles = (array) ($attempt['files'] ?? []);
                    $studentLabel = (string) ($attempt['student_name'] ?? '');
                    ?>
                    <dialog class="assignment-review-dialog" id="assignment-review-<?= $submissionId ?>" data-assignment-review-dialog="<?= $submissionId ?>"
                            aria-labelledby="assignment-review-title-<?= $submissionId ?>">
                        <div class="assignment-dialog-card assignment-review-card">
                            <header class="assignment-dialog-head">
                                <div>
                                    <span class="eyebrow"><?= e(__('admin.assignments.correction.workspace')) ?></span>
                                    <h2 id="assignment-review-title-<?= $submissionId ?>"><?= e($title) ?> — <?= e($studentLabel) ?></h2>
                                    <p class="muted">
                                        <?= e($courseTitle) ?>
                                        · <?= e((string) ($assignment['lesson_title_ar'] ?? '') ?: __('admin.assignments.form.no_lesson')) ?>
                                        · <?= e(__('student.assignments.attempt_no', ['number' => (int) ($attempt['attempt_no'] ?? 0)])) ?>
                                        · <span dir="ltr"><?= e($fmtDate($attempt['submitted_at'] ?? null)) ?></span>
                                    </p>
                                </div>
                                <button type="button" class="assignment-dialog-close" data-assignment-review-close
                                        aria-label="<?= e(__('student.assignments.close')) ?>"><?= icon('x') ?></button>
                            </header>

                            <div class="assignment-dialog-body">
                                <section class="assignment-dialog-section">
                                    <h3><?= e(__('admin.assignments.correction.student_files')) ?></h3>
                                    <?php if ($snapshotFiles !== []): ?>
                                        <p><?= e(__('admin.assignments.correction.snapshot_note')) ?></p>
                                        <?php foreach ($snapshotFiles as $snapFile): ?>
                                            <details class="assign-code-file">
                                                <summary>
                                                    <span dir="ltr"><?= e((string) ($snapFile['path'] ?? '')) ?></span>
                                                    <span class="muted" dir="ltr">(<?= e($fmtSize((int) ($snapFile['size_bytes'] ?? 0))) ?>)</span>
                                                </summary>
                                                <pre class="assign-code-preview" dir="ltr"><?= e((string) ($snapFile['content'] ?? '')) ?></pre>
                                            </details>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    <?php if ($attemptFiles !== []): ?>
                                        <ul class="admin-assignment-files">
                                            <?php foreach ($attemptFiles as $file): ?>
                                                <li>
                                                    <a href="<?= e((string) ($file['url'] ?? '')) ?>" target="_blank" rel="noopener">
                                                        <?= e((string) ($file['original_name'] ?? '')) ?>
                                                    </a>
                                                    <?php if ((string) ($file['original_name'] ?? '') !== '' && str_ends_with(strtolower((string) $file['original_name']), '.zip')): ?>
                                                        <span class="muted">— <?= e(__('admin.assignments.correction.zip_never_extracted')) ?></span>
                                                    <?php endif; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if ((string) ($attempt['text_answer'] ?? '') !== ''): ?>
                                        <div class="student-assignment-answer">
                                            <strong><?= e(__('admin.assignments.columns.text_answer')) ?>:</strong>
                                            <p><?= nl2br(e((string) $attempt['text_answer'])) ?></p>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ((string) ($attempt['link_url'] ?? '') !== ''): ?>
                                        <p><a href="<?= e((string) $attempt['link_url']) ?>" target="_blank" rel="noopener nofollow"><?= e((string) $attempt['link_url']) ?></a></p>
                                    <?php endif; ?>
                                    <?php if ($snapshotFiles === [] && $attemptFiles === [] && (string) ($attempt['text_answer'] ?? '') === '' && (string) ($attempt['link_url'] ?? '') === ''): ?>
                                        <p class="muted"><?= e(__('admin.assignments.no_files')) ?></p>
                                    <?php endif; ?>
                                </section>

                                <form class="assignment-correction-form" method="post"
                                      action="<?= e(url($base . '/' . $assignmentId . '/submissions/' . $submissionId . '/correction')) ?>"
                                      data-confirm="<?= e(__('admin.assignments.correction.confirm_send')) ?>"
                                      data-confirm-title="<?= e(__('admin.assignments.correction.confirm_title')) ?>"
                                      data-confirm-yes="<?= e(__('admin.assignments.correction.send')) ?>"
                                      data-correction-form>
                                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                                    <section class="assignment-dialog-section">
                                        <h3><?= e(__('admin.assignments.correction.task_review')) ?></h3>
                                        <?php if ($submissionTasks === []): ?>
                                            <div class="field-nv">
                                                <label><?= e(__('admin.assignments.correction.final_score')) ?></label>
                                                <input type="text" name="score" inputmode="decimal" dir="ltr" value="<?= e($score) ?>" required>
                                            </div>
                                        <?php else: ?>
                                            <div class="assignment-review-tasks">
                                                <?php foreach ($submissionTasks as $taskRow): ?>
                                                    <?php
                                                    $rowId = (int) ($taskRow['id'] ?? 0);
                                                    $rowMax = $taskRow['max_score'] !== null ? (float) $taskRow['max_score'] : (float) $assignment['max_score'];
                                                    $rowFiles = (array) ($taskRow['files'] ?? []);
                                                    ?>
                                                    <div class="assignment-review-task">
                                                        <strong><?= e((string) ($taskRow['task_title'] ?? '')) ?></strong>
                                                        <span class="muted" dir="ltr">(<?= e($num($rowMax)) ?>)</span>
                                                        <?php if ($rowFiles !== []): ?>
                                                            <ul class="assign-code-list">
                                                                <?php foreach ($rowFiles as $rowFile): ?>
                                                                    <li><code dir="ltr"><?= e((string) ($rowFile['path'] ?? '')) ?></code></li>
                                                                <?php endforeach; ?>
                                                            </ul>
                                                        <?php endif; ?>
                                                        <?php if ((string) ($taskRow['required_files'] ?? '') !== ''): ?>
                                                            <p class="muted"><strong><?= e(__('admin.assignments.tasks.field_required_files')) ?>:</strong> <span dir="ltr"><?= e((string) $taskRow['required_files']) ?></span></p>
                                                        <?php endif; ?>
                                                        <div class="admin-create-grid">
                                                            <div class="field-nv">
                                                                <label><?= e(__('admin.assignments.correction.task_score')) ?></label>
                                                                <input type="text" name="task_scores[<?= $rowId ?>]" inputmode="decimal" dir="ltr"
                                                                       value="<?= e($taskRow['score'] === null ? '' : (string) $taskRow['score']) ?>">
                                                            </div>
                                                            <div class="field-nv">
                                                                <label><?= e(__('admin.assignments.correction.task_feedback')) ?></label>
                                                                <textarea name="task_feedback[<?= $rowId ?>]" rows="2"><?= e((string) ($taskRow['feedback'] ?? '')) ?></textarea>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                            <div class="field-nv">
                                                <label><?= e(__('admin.assignments.correction.final_score')) ?></label>
                                                <input type="text" name="score" inputmode="decimal" dir="ltr" value="<?= e($score) ?>" required>
                                                <span class="admin-create-hint"><?= e(__('admin.assignments.correction.final_score_hint', ['max' => $num($assignment['max_score'] ?? 0)])) ?></span>
                                            </div>
                                        <?php endif; ?>
                                    </section>

                                    <section class="assignment-dialog-section">
                                        <h3><?= e(__('admin.assignments.correction.details_title')) ?></h3>
                                        <div class="field-nv">
                                            <label><?= e(__('admin.assignments.grade.feedback')) ?></label>
                                            <textarea name="feedback" rows="3" maxlength="2000"><?= e((string) ($attempt['feedback'] ?? '')) ?></textarea>
                                        </div>
                                        <div class="field-nv">
                                            <label><?= e(__('admin.assignments.correction.deductions')) ?></label>
                                            <textarea name="deductions" rows="2" placeholder="<?= e(__('admin.assignments.correction.lines_hint')) ?>"></textarea>
                                        </div>
                                        <div class="field-nv">
                                            <label><?= e(__('admin.assignments.correction.mistakes')) ?></label>
                                            <textarea name="mistakes" rows="2" placeholder="<?= e(__('admin.assignments.correction.lines_hint')) ?>"></textarea>
                                        </div>
                                        <div class="field-nv">
                                            <label><?= e(__('admin.assignments.correction.solutions')) ?></label>
                                            <textarea name="solutions" rows="2" placeholder="<?= e(__('admin.assignments.correction.lines_hint')) ?>"></textarea>
                                        </div>
                                        <div class="field-nv">
                                            <label><?= e(__('admin.assignments.correction.tips')) ?></label>
                                            <textarea name="tips" rows="2" placeholder="<?= e(__('admin.assignments.correction.lines_hint')) ?>"></textarea>
                                        </div>
                                        <div class="assignment-notes-editor" data-note-editor>
                                            <strong><?= e(__('admin.assignments.correction.notes_title')) ?></strong>
                                            <div data-note-rows>
                                                <?php foreach ($feedbackEntries as $entry): ?>
                                                    <?php if ((string) ($entry['kind'] ?? '') === 'note'): ?>
                                                        <div class="assignment-note-row" data-note-row>
                                                            <textarea name="note_body[]" rows="2" placeholder="<?= e(__('admin.assignments.correction.note_placeholder')) ?>"><?= e((string) ($entry['body'] ?? '')) ?></textarea>
                                                            <select name="note_task[]">
                                                                <option value=""><?= e(__('admin.assignments.correction.note_general')) ?></option>
                                                                <?php foreach ($tasks as $task): ?>
                                                                    <option value="<?= (int) $task['id'] ?>" <?= (int) ($entry['task_id'] ?? 0) === (int) $task['id'] ? 'selected' : '' ?>>
                                                                        <?= e((string) $task['title_ar']) ?>
                                                                    </option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </div>
                                                    <?php endif; ?>
                                                <?php endforeach; ?>
                                            </div>
                                            <button type="button" class="btn btn-ghost btn-sm" data-note-add>
                                                <?= icon('plus', 'btn-icon') ?><?= e(__('admin.assignments.correction.add_note')) ?>
                                            </button>
                                            <template data-note-template>
                                                <div class="assignment-note-row" data-note-row>
                                                    <textarea name="note_body[]" rows="2" placeholder="<?= e(__('admin.assignments.correction.note_placeholder')) ?>"></textarea>
                                                    <select name="note_task[]">
                                                        <option value=""><?= e(__('admin.assignments.correction.note_general')) ?></option>
                                                        <?php foreach ($tasks as $task): ?>
                                                            <option value="<?= (int) $task['id'] ?>"><?= e((string) $task['title_ar']) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                            </template>
                                        </div>
                                    </section>

                                    <div class="assignment-correction-submit">
                                        <button type="submit" class="btn btn-nv">
                                            <?= icon('check', 'btn-icon') ?>
                                            <?= e(__('admin.assignments.correction.send')) ?>
                                        </button>
                                    </div>
                                </form>

                                <?php if ($feedbackEntries !== []): ?>
                                    <section class="assignment-dialog-section">
                                        <h3><?= e(__('admin.assignments.correction.history')) ?></h3>
                                        <ul class="assignment-history-list">
                                            <?php foreach ($feedbackEntries as $entry): ?>
                                                <li>
                                                    <span class="badge-nv muted"><?= e((string) __('admin.assignments.correction.kinds.' . (string) ($entry['kind'] ?? 'note'))) ?></span>
                                                    <?= nl2br(e((string) ($entry['body'] ?? ''))) ?>
                                                    <?php if (empty($entry['is_visible'])): ?>
                                                        <span class="badge-nv warn"><?= e(__('admin.assignments.correction.not_sent')) ?></span>
                                                    <?php else: ?>
                                                        <span class="muted" dir="ltr"><?= e($fmtDate($entry['sent_at'] ?? null)) ?></span>
                                                    <?php endif; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </section>
                                <?php endif; ?>
                            </div>
                        </div>
                    </dialog>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($canManage): ?>
            <form class="admin-assignment-delete"
                  method="post"
                  action="<?= e(url($base . '/' . $assignmentId . '/delete')) ?>"
                  data-confirm="<?= e(__('admin.assignments.delete_confirm')) ?>">
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <button class="btn btn-ghost" type="submit">
                    <?= icon('trash', 'btn-icon') ?><?= e(__('admin.assignments.delete')) ?>
                </button>
            </form>
        <?php endif; ?>
    </div>
</section>
