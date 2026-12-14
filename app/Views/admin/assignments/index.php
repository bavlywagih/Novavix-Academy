<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array<int, array<string, mixed>> $courses */
/** @var bool $supported */
/** @var array<string, string> $errors */
/** @var array<string, mixed> $old */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */
/** @var bool $canManage */
/** @var string $area */
/** @var string $base */

$area = $area ?? "admin";
$base = $base ?? "admin/assignments";
$isAdmin = $area === "admin";
$supportsPolicy = (bool) ($supportsPolicy ?? false);
$globalMaxFileMb = max(1, (int) ($globalMaxFileMb ?? 20));
$oldTypes = $supportsPolicy
    ? \App\Services\SubmissionMedia::normalizeTypes($old['allowed_types'] ?? [])
    : [];
$oldMaxMb = (string) ($old['max_file_mb'] ?? '');
$oldResubmission = array_key_exists('allow_resubmission', $old)
    ? (string) $old['allow_resubmission']
    : '1';
$fileTypeLabel = static fn (string $extension): string => (string) __('admin.assignments.file_types.' . $extension);

$title = static fn (array $row): string => (string) ($row['title_ar'] ?? '');
$courseTitle = static fn (array $row): string => (string) ($row['course_title_ar'] ?? '');
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
$oldValue = static fn (string $key, string $default = ''): string => (string) ($old[$key] ?? $default);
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
                <h1 class="section-title"><?= e(__('admin.assignments.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.assignments.lead')) ?></p>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <?php if (!$supported): ?>
            <div class="course-feedback-empty"><p><?= e(__('admin.assignments.unavailable')) ?></p></div>
        <?php else: ?>
            <?php if ($canManage && $courses !== []): ?>
                <form class="admin-create-form admin-assignment-form"
                      id="admin-assignment-form"
                      method="post"
                      action="<?= e(url($base)) ?>"
                      novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title"><?= e(__('admin.assignments.form.title')) ?></h2>
                            <p class="admin-modal-lead"><?= e(__('admin.assignments.form.lead')) ?></p>
                        </div>
                    </div>

                    <?php if ($hasErrors): ?>
                        <div class="alert-nv error" role="alert">
                            <?= e(__('admin.assignments.form.errors_lead')) ?>
                        </div>
                    <?php endif; ?>

                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="admin-assignment-course"><?= e(__('admin.assignments.form.course')) ?></label>
                            <select id="admin-assignment-course" name="course_id">
                                <option value=""><?= e(__('admin.assignments.form.choose_course')) ?></option>
                                <?php foreach ($courses as $course): ?>
                                    <?php $courseId = (int) ($course['id'] ?? 0); ?>
                                    <option value="<?= (int) $courseId ?>"
                                        <?= (string) $courseId === $oldValue('course_id') ? 'selected' : '' ?>>
                                        <?= e($courseTitle($course)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (isset($errors['course_id'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['course_id']) ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="field-nv">
                            <label for="admin-assignment-title-ar"><?= e(__('admin.assignments.form.title_ar')) ?></label>
                            <input type="text"
                                   id="admin-assignment-title-ar"
                                   name="title_ar"
                                   maxlength="160"
                                   value="<?= e($oldValue('title_ar')) ?>"
                                   required>
                            <?php if (isset($errors['title_ar'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['title_ar']) ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="field-nv">
                            <label for="admin-assignment-max-score"><?= e(__('admin.assignments.form.max_score')) ?></label>
                            <input type="text"
                                   id="admin-assignment-max-score"
                                   name="max_score"
                                   inputmode="decimal"
                                   dir="ltr"
                                   value="<?= e($oldValue('max_score', '100')) ?>">
                            <?php if (isset($errors['max_score'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['max_score']) ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="field-nv">
                            <label for="admin-assignment-due"><?= e(__('admin.assignments.form.due_at')) ?></label>
                            <input type="text"
                                   id="admin-assignment-due"
                                   name="due_at"
                                   dir="ltr"
                                   placeholder="dd/mm/yyyy hh:mm"
                                   value="<?= e($oldValue('due_at')) ?>">
                            <span class="admin-create-hint"><?= e(__('admin.assignments.form.due_hint')) ?></span>
                            <?php if (isset($errors['due_at'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['due_at']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="field-nv">
                        <label for="admin-assignment-instructions-ar"><?= e(__('admin.assignments.form.instructions_ar')) ?></label>
                        <textarea id="admin-assignment-instructions-ar"
                                  name="instructions_ar"
                                  rows="4"><?= e($oldValue('instructions_ar')) ?></textarea>
                        <?php if (isset($errors['instructions_ar'])): ?>
                            <span class="field-error" role="alert"><?= e($errors['instructions_ar']) ?></span>
                        <?php endif; ?>
                    </div>

                    <?php if ($supportsPolicy): ?>
                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <fieldset class="admin-assignment-types">
                                <legend><?= e(__('admin.assignments.form.allowed_types')) ?></legend>
                                <span class="admin-create-hint"><?= e(__('admin.assignments.form.allowed_types_hint')) ?></span>
                                <div class="admin-assignment-type-grid">
                                    <?php foreach (\App\Services\SubmissionMedia::ALLOWED_EXTENSIONS as $extension): ?>
                                        <label class="check-nv">
                                            <input type="checkbox"
                                                   name="allowed_types[]"
                                                   value="<?= e($extension) ?>"
                                                   <?= in_array($extension, $oldTypes, true) ? 'checked' : '' ?>>
                                            <span><?= e($fileTypeLabel($extension)) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <?php if (isset($errors['allowed_types'])): ?>
                                    <span class="field-error" role="alert"><?= e($errors['allowed_types']) ?></span>
                                <?php endif; ?>
                            </fieldset>
                        </div>

                        <div class="field-nv">
                            <label for="admin-assignment-max-file-mb"><?= e(__('admin.assignments.form.max_file_mb')) ?></label>
                            <input type="text"
                                   id="admin-assignment-max-file-mb"
                                   name="max_file_mb"
                                   inputmode="numeric"
                                   dir="ltr"
                                   placeholder="<?= (int) $globalMaxFileMb ?>"
                                   value="<?= e($oldMaxMb) ?>">
                            <span class="admin-create-hint">
                                <?= e(__('admin.assignments.form.max_file_mb_hint', ['max' => $globalMaxFileMb])) ?>
                            </span>
                            <?php if (isset($errors['max_file_mb'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['max_file_mb']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="field-nv">
                        <input type="hidden" name="allow_resubmission" value="0">
                        <label class="check-nv">
                            <input type="checkbox"
                                   name="allow_resubmission"
                                   value="1"
                                   <?= $oldResubmission === '1' ? 'checked' : '' ?>>
                            <span><?= e(__('admin.assignments.form.allow_resubmission')) ?></span>
                        </label>
                        <span class="admin-create-hint"><?= e(__('admin.assignments.form.allow_resubmission_hint')) ?></span>
                    </div>
                    <?php endif; ?>

                    <label class="check-nv">
                        <input type="checkbox"
                               name="is_published"
                               value="1"
                               <?= $hasErrors ? ((string) ($old['is_published'] ?? '0') === '1' ? 'checked' : '') : 'checked' ?>>
                        <span><?= e(__('admin.assignments.form.is_published')) ?></span>
                    </label>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv" type="submit">
                            <?= icon('plus', 'btn-icon') ?><?= e(__('admin.assignments.form.submit')) ?>
                        </button>
                    </div>
                </form>
            <?php endif; ?>

            <?php if ($items === []): ?>
                <p class="course-feedback-empty"><?= e(__('admin.assignments.empty')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="nv-table admin-assignment-table">
                        <caption class="visually-hidden"><?= e(__('admin.assignments.table_caption')) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('admin.assignments.columns.title')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.course')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.due')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.status')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.submissions')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.pending')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.actions')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <?php $assignmentId = (int) ($item['id'] ?? 0); ?>
                                <tr>
                                    <td>
                                        <a href="<?= e(url($base . '/' . $assignmentId)) ?>">
                                            <?= e($title($item)) ?>
                                        </a>
                                    </td>
                                    <td><?= e($courseTitle($item)) ?></td>
                                    <td dir="ltr">
                                        <?= e($fmtDate($item['due_at'] ?? null) ?: __('admin.assignments.no_due')) ?>
                                    </td>
                                    <td>
                                        <span class="badge-nv <?= (int) ($item['is_published'] ?? 0) === 1 ? 'ok' : 'warn' ?>">
                                            <?= e((int) ($item['is_published'] ?? 0) === 1
                                                ? __('admin.assignments.published')
                                                : __('admin.assignments.draft')) ?>
                                        </span>
                                    </td>
                                    <td><?= (int) ($item['submission_count'] ?? 0) ?></td>
                                    <td><?= (int) ($item['pending_count'] ?? 0) ?></td>
                                    <td >
                                        <a class="btn btn-ghost"
                                           href="<?= e(url($base . '/' . $assignmentId)) ?>">
                                            <?= e(__('admin.assignments.open')) ?>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
