<?php

declare(strict_types=1);

/** @var array<string, mixed> $assignment */
/** @var array<int, array<string, mixed>> $attempts */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */
/** @var bool $canManage */

$title = locale() === 'ar'
    ? (string) ($assignment['title_ar'] ?? '')
    : ((string) ($assignment['title_en'] ?? '') !== ''
        ? (string) $assignment['title_en']
        : (string) ($assignment['title_ar'] ?? ''));
$courseTitle = locale() === 'ar'
    ? (string) ($assignment['course_title_ar'] ?? '')
    : ((string) ($assignment['course_title_en'] ?? '') !== ''
        ? (string) $assignment['course_title_en']
        : (string) ($assignment['course_title_ar'] ?? ''));
$instructions = locale() === 'ar'
    ? (string) ($assignment['instructions_ar'] ?? '')
    : ((string) ($assignment['instructions_en'] ?? '') !== ''
        ? (string) $assignment['instructions_en']
        : (string) ($assignment['instructions_ar'] ?? ''));
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
$assignmentId = (int) ($assignment['id'] ?? 0);
$statusLabel = static fn (string $status): string => __('admin.assignments.status.' . $status);
?>
<section class="account-page admin-assignments-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'assignments';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.assignments.eyebrow')) ?></span>
                <h1 class="section-title"><?= e($title) ?></h1>
                <p class="section-lead"><?= e($courseTitle) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url('admin/assignments')) ?>">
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
                <span dir="ltr"><?= e(rtrim(rtrim(number_format((float) ($assignment['max_score'] ?? 0), 2, '.', ''), '0'), '.')) ?></span>
            </p>
            <p>
                <strong><?= e(__('admin.assignments.columns.status')) ?>:</strong>
                <span class="badge-nv <?= (int) ($assignment['is_published'] ?? 0) === 1 ? 'ok' : 'warn' ?>">
                    <?= e((int) ($assignment['is_published'] ?? 0) === 1
                        ? __('admin.assignments.published')
                        : __('admin.assignments.draft')) ?>
                </span>
            </p>
        </div>

        <?php if ($instructions !== ''): ?>
            <div class="admin-assignment-instructions">
                <h2 class="section-title"><?= e(__('admin.assignments.form.instructions')) ?></h2>
                <p><?= nl2br(e($instructions)) ?></p>
            </div>
        <?php endif; ?>

        <?php if ($attempts === []): ?>
            <p class="course-feedback-empty"><?= e(__('admin.assignments.no_attempts')) ?></p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="nv-table admin-assignment-table">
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
                            ?>
                            <tr>
                                <td>
                                    <strong><?= e((string) ($attempt['student_name'] ?? '')) ?></strong>
                                    <br>
                                    <small dir="ltr"><?= e((string) ($attempt['email'] ?? '')) ?></small>
                                </td>
                                <td>
                                    <?= (int) ($attempt['attempt_no'] ?? 0) ?>
                                    <span class="badge-nv <?= (string) ($attempt['status'] ?? '') === 'graded' ? 'ok' : 'warn' ?>">
                                        <?= e($statusLabel((string) ($attempt['status'] ?? 'submitted'))) ?>
                                    </span>
                                </td>
                                <td dir="ltr"><?= e($fmtDate($attempt['submitted_at'] ?? null)) ?></td>
                                <td>
                                    <?php if (($attempt['files'] ?? []) === []): ?>
                                        <span class="muted"><?= e(__('admin.assignments.no_files')) ?></span>
                                    <?php else: ?>
                                        <ul class="admin-assignment-files">
                                            <?php foreach ((array) $attempt['files'] as $file): ?>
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
                                              action="<?= e(url('admin/assignments/' . $assignmentId . '/submissions/' . $submissionId . '/grade')) ?>">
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
                  action="<?= e(url('admin/assignments/' . $assignmentId . '/delete')) ?>"
                  data-confirm="<?= e(__('admin.assignments.delete_confirm')) ?>">
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <button class="btn btn-ghost" type="submit">
                    <?= icon('trash', 'btn-icon') ?><?= e(__('admin.assignments.delete')) ?>
                </button>
            </form>
        <?php endif; ?>

        <script nonce="<?= e(csp_nonce()) ?>">
            document.querySelectorAll('form[data-confirm]').forEach(function (form) {
                form.addEventListener('submit', function (event) {
                    if (!window.confirm(form.getAttribute('data-confirm'))) {
                        event.preventDefault();
                    }
                });
            });
        </script>
    </div>
</section>
