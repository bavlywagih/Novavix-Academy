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
                        ]))) ?>
                    </span>
                </p>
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
                <p><?= nl2br(e($instructions)) ?></p>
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
                            <th scope="col"><?= e(__('admin.assignments.columns.feedback')) ?></th>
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
                            ?>
                            <tr>
                                <td>
                                    <strong><?= e((string) ($attempt['student_name'] ?? '')) ?></strong>
                                    <br>
                                    <small dir="ltr"><?= e((string) ($attempt['email'] ?? '')) ?></small>
                                </td>
                                <td>
                                    <?= (int) ($attempt['attempt_no'] ?? 0) ?>
                                    <span class="badge-nv <?= $workflow === 'reviewed' ? 'ok' : ($workflow === 'late' || $workflow === 'resubmission_requested' ? 'fail' : 'warn') ?>">
                                        <?= e($workflowLabel($workflow)) ?>
                                    </span>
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
                                    <?php if ($attemptFiles === [] && (string) ($attempt['text_answer'] ?? '') === '' && (string) ($attempt['link_url'] ?? '') === ''): ?>
                                        <span class="muted"><?= e(__('admin.assignments.no_files')) ?></span>
                                    <?php elseif ($attemptFiles !== []): ?>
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
                                </td>
                                <td colspan="2">
                                    <?php if ($canManage): ?>
                                        <form class="admin-assignment-grade"
                                              method="post"
                                              action="<?= e(url($base . '/' . $assignmentId . '/submissions/' . $submissionId . '/grade')) ?>">
                                            <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                            <label class="visually-hidden" for="admin-grade-score-<?= $submissionId ?>">
                                                <?= e(__('admin.assignments.columns.score')) ?>
                                            </label>
                                            <input type="text"
                                                   id="admin-grade-score-<?= $submissionId ?>"
                                                   name="score"
                                                   inputmode="decimal"
                                                   dir="ltr"
                                                   value="<?= e($score) ?>"
                                                   placeholder="<?= e(__('admin.assignments.grade.score')) ?>">
                                            <label class="visually-hidden" for="admin-grade-feedback-<?= $submissionId ?>">
                                                <?= e(__('admin.assignments.columns.feedback')) ?>
                                            </label>
                                            <textarea id="admin-grade-feedback-<?= $submissionId ?>"
                                                      name="feedback"
                                                      rows="2"
                                                      placeholder="<?= e(__('admin.assignments.grade.feedback')) ?>"><?= e((string) ($attempt['feedback'] ?? '')) ?></textarea>
                                            <button class="btn btn-nv" type="submit">
                                                <?= e(__('admin.assignments.grade.submit')) ?>
                                            </button>
                                        </form>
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
                                        <?php if ((string) ($attempt['feedback'] ?? '') !== ''): ?>
                                            <p><?= nl2br(e((string) $attempt['feedback'])) ?></p>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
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
