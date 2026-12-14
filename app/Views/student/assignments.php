<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var bool $supported */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$title = static fn (array $row): string => (string) ($row['title_ar'] ?? '');
$courseTitle = static fn (array $row): string => (string) ($row['course_title_ar'] ?? '');
$instructions = static fn (array $row): string => (string) ($row['instructions_ar'] ?? '');
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
$num = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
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
            <div class="student-assignment-list">
                <?php foreach ($items as $item): ?>
                    <?php
                    $assignmentId = (int) ($item['id'] ?? 0);
                    $attempts = (array) ($item['attempts'] ?? []);
                    $bestScore = $item['best_score'] ?? null;
                    $canSubmit = (bool) ($item['can_submit'] ?? false);
                    $isOpen = (bool) ($item['is_open'] ?? false);
                    $attemptCount = (int) ($item['attempt_count'] ?? count($attempts));
                    $allowedTypes = (array) ($item['allowed_types'] ?? []);
                    $maxFileMb = $item['max_file_mb'] ?? null;
                    $allowResubmission = (bool) ($item['allow_resubmission'] ?? true);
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
                    $acceptAttr = $allowedTypes === []
                        ? ''
                        : '.' . implode(',.', $allowedTypes);
                    ?>
                    <article class="student-assignment-card" id="assignment-<?= $assignmentId ?>">
                        <header class="student-assignment-head">
                            <div>
                                <span class="eyebrow"><?= e($courseTitle($item)) ?></span>
                                <h2 class="student-assignment-title"><?= e($title($item)) ?></h2>
                            </div>
                            <div class="student-assignment-grade">
                                <?php if ($bestScore !== null): ?>
                                    <span class="student-assignment-grade-value" dir="ltr">
                                        <?= e($num($bestScore)) ?> / <?= e($num($item['max_score'] ?? 0)) ?>
                                    </span>
                                    <span class="student-assignment-grade-label"><?= e(__('student.assignments.best_grade')) ?></span>
                                <?php else: ?>
                                    <span class="student-assignment-grade-value">—</span>
                                    <span class="student-assignment-grade-label"><?= e(__('student.assignments.no_grade')) ?></span>
                                <?php endif; ?>
                            </div>
                        </header>

                        <p class="student-assignment-due">
                            <strong><?= e(__('student.assignments.due')) ?>:</strong>
                            <span dir="ltr"><?= e($fmtDate($item['due_at'] ?? null) ?: __('student.assignments.no_due')) ?></span>
                            <?php if (!$isOpen): ?>
                                <span class="badge-nv fail"><?= e(__('student.assignments.closed')) ?></span>
                            <?php endif; ?>
                        </p>

                        <?php if ($instructions($item) !== ''): ?>
                            <div class="student-assignment-instructions">
                                <?= nl2br(e($instructions($item))) ?>
                            </div>
                        <?php endif; ?>

                        <?php if ((string) ($item['best_feedback'] ?? '') !== ''): ?>
                            <div class="student-assignment-feedback">
                                <strong><?= e(__('student.assignments.feedback')) ?>:</strong>
                                <?= nl2br(e((string) $item['best_feedback'])) ?>
                            </div>
                        <?php endif; ?>

                        <div class="student-assignment-attempts">
                            <h3 class="student-assignment-subtitle">
                                <?= e(__('student.assignments.attempts')) ?>
                                <span dir="ltr">(<?= $attemptCount ?>/<?= (int) \App\Services\Assignments::MAX_ATTEMPTS ?>)</span>
                                <?php if (!$allowResubmission): ?>
                                    <span class="badge-nv warn"><?= e(__('student.assignments.single_attempt')) ?></span>
                                <?php endif; ?>
                            </h3>

                            <?php if ($attempts === []): ?>
                                <p class="student-assignment-empty"><?= e(__('student.assignments.no_attempts')) ?></p>
                            <?php else: ?>
                                <ul class="student-assignment-attempt-list">
                                    <?php foreach ($attempts as $attempt): ?>
                                        <li>
                                            <div>
                                                <strong><?= e(__('student.assignments.attempt_no', ['number' => (int) ($attempt['attempt_no'] ?? 0)])) ?></strong>
                                                <span dir="ltr"><?= e($fmtDate($attempt['submitted_at'] ?? null)) ?></span>
                                            </div>
                                            <div>
                                                <?php if ($attempt['score'] !== null): ?>
                                                    <span class="badge-nv ok" dir="ltr"><?= e($num($attempt['score'])) ?></span>
                                                <?php else: ?>
                                                    <span class="badge-nv warn"><?= e(__('student.assignments.pending_grade')) ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <ul class="student-assignment-files">
                                                <?php foreach ((array) ($attempt['files'] ?? []) as $file): ?>
                                                    <li>
                                                        <a href="<?= e((string) ($file['url'] ?? '')) ?>" target="_blank" rel="noopener">
                                                            <?= e((string) ($file['original_name'] ?? '')) ?>
                                                        </a>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                            <?php if ((string) ($attempt['feedback'] ?? '') !== ''): ?>
                                                <p class="student-assignment-feedback"><?= nl2br(e((string) $attempt['feedback'])) ?></p>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>

                        <?php if ($canSubmit): ?>
                            <form class="student-assignment-submit"
                                  method="post"
                                  action="<?= e(url('student/assignments/' . $assignmentId . '/submit')) ?>"
                                  enctype="multipart/form-data">
                                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                <div class="field-nv">
                                    <label for="assignment-files-<?= $assignmentId ?>">
                                        <?= e(__('student.assignments.files_label')) ?>
                                    </label>
                                    <input type="file"
                                           id="assignment-files-<?= $assignmentId ?>"
                                           name="files[]"
                                           multiple
                                           <?php if ($acceptAttr !== ''): ?>accept="<?= e($acceptAttr) ?>"<?php endif; ?>
                                           required>
                                    <span class="admin-create-hint"><?= e($filesHint) ?></span>
                                </div>
                                <button class="btn btn-nv" type="submit">
                                    <?= icon('upload', 'btn-icon') ?><?= e(__('student.assignments.submit')) ?>
                                </button>
                            </form>
                        <?php elseif (!$isOpen): ?>
                            <p class="student-assignment-closed"><?= e(__('student.assignments.closed_lead')) ?></p>
                        <?php elseif (!$allowResubmission && $attemptCount > 0): ?>
                            <p class="student-assignment-closed"><?= e(__('student.assignments.resubmission_closed')) ?></p>
                        <?php elseif ($attemptCount >= \App\Services\Assignments::MAX_ATTEMPTS): ?>
                            <p class="student-assignment-closed"><?= e(__('student.assignments.attempts_limit')) ?></p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
