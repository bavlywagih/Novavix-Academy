<?php

declare(strict_types=1);

/**
 * Shared assignment create/edit form.
 *
 * @var string $mode "create"|"edit"
 * @var string $formId
 * @var string $action
 * @var array<int, array<string, mixed>> $courses
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 * @var bool $supportsPolicy
 * @var bool $supportsWorkspace
 * @var int $globalMaxFileMb
 * @var array<string, mixed>|null $assignment
 * @var string|null $cancelUrl
 */

$mode = $mode ?? 'create';
$formId = $formId ?? 'admin-assignment-form';
$supportsPolicy = (bool) ($supportsPolicy ?? false);
$supportsOptional = (bool) ($supportsOptional ?? false);
$supportsWorkspace = (bool) ($supportsWorkspace ?? false);
$globalMaxFileMb = max(1, (int) ($globalMaxFileMb ?? 20));
$errors = $errors ?? [];
$old = $old ?? [];
$assignment = $assignment ?? null;
$cancelUrl = $cancelUrl ?? null;
$isEdit = $mode === 'edit';
$hasErrors = $errors !== [];

$source = $isEdit && $assignment !== null ? $assignment : [];
$pick = static function (string $key, $default = '') use ($old, $source) {
    if (array_key_exists($key, $old)) {
        return $old[$key];
    }
    if (array_key_exists($key, $source)) {
        return $source[$key];
    }

    return $default;
};

$oldTypes = $supportsPolicy
    ? \App\Services\SubmissionMedia::normalizeTypes($pick('allowed_types', []))
    : [];
$oldMaxMb = (string) ($pick('max_file_mb', ''));
$oldResubmission = array_key_exists('allow_resubmission', $old)
    ? (string) $old['allow_resubmission']
    : (array_key_exists('allow_resubmission', $source)
        ? ((bool) $source['allow_resubmission'] ? '1' : '0')
        : '1');
$oldAllowText = array_key_exists('allow_text', $old)
    ? (string) $old['allow_text']
    : (array_key_exists('allow_text', $source) ? ((int) $source['allow_text'] === 1 ? '1' : '0') : '1');
$oldAllowFiles = array_key_exists('allow_files', $old)
    ? (string) $old['allow_files']
    : (array_key_exists('allow_files', $source) ? ((int) $source['allow_files'] === 1 ? '1' : '0') : '1');
$oldAllowLinks = array_key_exists('allow_links', $old)
    ? (string) $old['allow_links']
    : (array_key_exists('allow_links', $source) ? ((int) $source['allow_links'] === 1 ? '1' : '0') : '0');

$oldDue = (string) ($source['due_at'] ?? '');
$oldDueDate = '';
$oldDueTime = '';

if ($oldDue !== '') {
    $ts = strtotime($oldDue);
    if ($ts !== false) {
        $oldDueDate = date('d/m/Y', $ts);
        $oldDueTime = date('H:i', $ts);
    }
}

if (array_key_exists('due_date', $old)) {
    $oldDueDate = (string) $old['due_date'];
}
if (array_key_exists('due_time', $old)) {
    $oldDueTime = (string) $old['due_time'];
}

$oldPreset = array_key_exists('deadline_preset', $old)
    ? (string) $old['deadline_preset']
    : ($oldDue !== '' ? 'custom' : 'none');
$oldPublished = array_key_exists('is_published', $old)
    ? (string) $old['is_published']
    : ($isEdit
        ? ((int) ($source['is_published'] ?? 0) === 1 ? '1' : '0')
        : ($hasErrors ? '0' : '1'));
$oldOptional = array_key_exists('is_optional', $old)
    ? (string) $old['is_optional']
    : ($isEdit
        ? ((int) ($source['is_optional'] ?? 0) === 1 ? '1' : '0')
        : '0');
$oldLesson = (string) $pick('lesson_id', '');
$supportsPhase27 = (bool) ($supportsPhase27 ?? false);
$oldPublishAt = (string) ($source['publish_at'] ?? '');
$oldPublishDate = '';
$oldPublishTime = '';
if ($oldPublishAt !== '') {
    $pts = strtotime($oldPublishAt);
    if ($pts !== false) {
        $oldPublishDate = date('d/m/Y', $pts);
        $oldPublishTime = date('H:i', $pts);
    }
}
if (array_key_exists('publish_date', $old)) { $oldPublishDate = (string) $old['publish_date']; }
if (array_key_exists('publish_time', $old)) { $oldPublishTime = (string) $old['publish_time']; }
$oldAllowZip = array_key_exists('allow_zip', $old)
    ? (string) $old['allow_zip']
    : (array_key_exists('allow_zip', $source) ? ((int) $source['allow_zip'] === 1 ? '1' : '0') : '1');
$oldAllowCodeLab = array_key_exists('allow_code_lab', $old)
    ? (string) $old['allow_code_lab']
    : (array_key_exists('allow_code_lab', $source) ? ((int) $source['allow_code_lab'] === 1 ? '1' : '0') : '1');
$initialTasks = [];
if (array_key_exists('tasks_json', $old)) {
    $decodedOldTasks = json_decode((string) $old['tasks_json'], true);
    $initialTasks = is_array($decodedOldTasks) ? $decodedOldTasks : [];
} elseif ($isEdit && isset($source['tasks']) && is_array($source['tasks'])) {
    foreach ($source['tasks'] as $sourceTask) {
        $initialTasks[] = [
            'id'             => (int) ($sourceTask['id'] ?? 0),
            'title_ar'       => (string) ($sourceTask['title_ar'] ?? ''),
            'description_ar' => (string) ($sourceTask['description_ar'] ?? ''),
            'required_files' => (string) ($sourceTask['required_files'] ?? ''),
            'notes_ar'       => (string) ($sourceTask['notes_ar'] ?? ''),
            'max_score'      => $sourceTask['max_score'] === null || $sourceTask['max_score'] === '' ? '' : (string) $sourceTask['max_score'],
        ];
    }
}
$tasksJsonValue = json_encode(array_values($initialTasks), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($tasksJsonValue === false) { $tasksJsonValue = '[]'; }
$oldMaxAttempts = (string) ($pick('max_attempts', \App\Services\Assignments::MAX_ATTEMPTS));
$oldLatePolicy = (string) ($pick('late_policy', 'block'));
$oldBatchSize = (int) ($pick('max_attempts', \App\Services\Assignments::MAX_ATTEMPTS));
$fileTypeLabel = static fn (string $extension): string => (string) __('admin.assignments.file_types.' . $extension);
$val = static fn (string $key, string $default = ''): string => (string) ($old[$key] ?? $default);

$presets = ['none', '24h', '48h', '3d', '5d', 'week', '2weeks', 'month', 'custom'];
$typeLabels = array_map(
    static fn (string $extension): string => (string) __('admin.assignments.form.preset_' . $extension),
    $presets
);
?>
<form class="admin-create-form admin-assignment-form assign-editor"
      id="<?= e($formId) ?>"
      method="post"
      action="<?= e($action) ?>"
      enctype="multipart/form-data"
      data-assign-form
      data-mode="<?= e($mode) ?>"
      data-preview-label="<?= e(__('admin.assignments.form.deadline_preview')) ?>"
      data-preview-none="<?= e(__('admin.assignments.form.deadline_preview_none')) ?>"
      data-preview-past="<?= e(__('admin.assignments.form.deadline_preview_past')) ?>"
      data-timezone="Africa/Cairo"
      novalidate>
    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="due_at" value="">

    <div class="admin-modal-head">
        <div>
            <h2 class="auth-card-title">
                <?= e($isEdit ? __('admin.assignments.form.edit_title') : __('admin.assignments.form.title')) ?>
            </h2>
            <p class="admin-modal-lead"><?= e(__('admin.assignments.form.lead')) ?></p>
        </div>
    </div>

    <?php if ($hasErrors): ?>
        <div class="alert-nv error" role="alert">
            <?= e(__('admin.assignments.form.errors_lead')) ?>
        </div>
    <?php endif; ?>

    <fieldset class="assign-fieldset">
        <legend><?= e(__('admin.assignments.form.section_basics')) ?></legend>
        <div class="admin-create-grid">
            <div class="field-nv">
                <label for="<?= e($formId) ?>-course"><?= e(__('admin.assignments.form.course')) ?></label>
                <select id="<?= e($formId) ?>-course" name="course_id" data-course-select required>
                    <option value=""><?= e(__('admin.assignments.form.choose_course')) ?></option>
                    <?php foreach ($courses as $course): ?>
                        <?php $courseId = (int) ($course['id'] ?? 0); ?>
                        <option value="<?= (int) $courseId ?>"
                            <?= (string) $courseId === $val('course_id', $isEdit ? (string) ($source['course_id'] ?? '') : '') ? 'selected' : '' ?>>
                            <?= e((string) ($course['course_title_ar'] ?? $course['title_ar'] ?? '')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['course_id'])): ?>
                    <span class="field-error" role="alert"><?= e($errors['course_id']) ?></span>
                <?php endif; ?>
            </div>

            <div class="field-nv">
                <label for="<?= e($formId) ?>-title-ar"><?= e(__('admin.assignments.form.title_ar')) ?></label>
                <input type="text"
                       id="<?= e($formId) ?>-title-ar"
                       name="title_ar"
                       maxlength="160"
                       value="<?= e($val('title_ar', (string) ($source['title_ar'] ?? ''))) ?>"
                       required>
                <?php if (isset($errors['title_ar'])): ?>
                    <span class="field-error" role="alert"><?= e($errors['title_ar']) ?></span>
                <?php endif; ?>
            </div>

            <?php if ($supportsWorkspace): ?>
                <div class="field-nv">
                    <label for="<?= e($formId) ?>-lesson"><?= e(__('admin.assignments.form.lesson')) ?></label>
                    <select id="<?= e($formId) ?>-lesson" name="lesson_id" data-lesson-select>
                        <option value=""><?= e(__('admin.assignments.form.no_lesson')) ?></option>
                        <?php foreach ($courses as $course): ?>
                            <?php $cid = (int) ($course['id'] ?? 0); ?>
                            <?php foreach ((array) ($course['lessons'] ?? []) as $lesson): ?>
                                <?php $lid = (int) ($lesson['id'] ?? 0); ?>
                                <option value="<?= $lid ?>"
                                        data-course="<?= $cid ?>"
                                        <?= (string) $lid === $val('lesson_id', (string) ($source['lesson_id'] ?? '')) ? 'selected' : '' ?>>
                                    <?= e((string) ($lesson['title'] ?? '')) ?>
                                </option>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </select>
                    <span class="admin-create-hint"><?= e(__('admin.assignments.form.lesson_hint')) ?></span>
                    <?php if (isset($errors['lesson_id'])): ?>
                        <span class="field-error" role="alert"><?= e($errors['lesson_id']) ?></span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="field-nv">
                <label for="<?= e($formId) ?>-max-score"><?= e(__('admin.assignments.form.max_score')) ?></label>
                <input type="text"
                       id="<?= e($formId) ?>-max-score"
                       name="max_score"
                       inputmode="decimal"
                       dir="ltr"
                       value="<?= e($val('max_score', '100')) ?>">
                <?php if (isset($errors['max_score'])): ?>
                    <span class="field-error" role="alert"><?= e($errors['max_score']) ?></span>
                <?php endif; ?>
            </div>
        </div>
    </fieldset>

    <fieldset class="assign-fieldset">
        <legend><?= e(__('admin.assignments.form.section_content')) ?></legend>
        <?php if ($supportsWorkspace): ?>
            <div class="field-nv">
                <label for="<?= e($formId) ?>-description-ar"><?= e(__('admin.assignments.form.description_ar')) ?></label>
                <textarea id="<?= e($formId) ?>-description-ar"
                          name="description_ar"
                          rows="2"
                          maxlength="5000"><?= e($val('description_ar', (string) ($source['description_ar'] ?? ''))) ?></textarea>
                <?php if (isset($errors['description_ar'])): ?>
                    <span class="field-error" role="alert"><?= e($errors['description_ar']) ?></span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="field-nv">
            <label for="<?= e($formId) ?>-instructions-ar"><?= e(__('admin.assignments.form.instructions_ar')) ?></label>
            <textarea id="<?= e($formId) ?>-instructions-ar"
                      name="instructions_ar"
                      rows="5"
                      data-assignment-rte
                      data-rte-placeholder="<?= e(__('admin.assignments.form.instructions_placeholder')) ?>"><?= e($val('instructions_ar', (string) ($source['instructions_ar'] ?? ''))) ?></textarea>
            <span class="admin-create-hint"><?= e(__('admin.assignments.form.instructions_hint')) ?></span>
            <?php if (isset($errors['instructions_ar'])): ?>
                <span class="field-error" role="alert"><?= e($errors['instructions_ar']) ?></span>
            <?php endif; ?>
        </div>
        <?php if ($supportsWorkspace): ?>
            <div class="field-nv">
                <label for="<?= e($formId) ?>-resources"><?= e(__('admin.assignments.form.attachments')) ?></label>
                <input type="file"
                       id="<?= e($formId) ?>-resources"
                       name="resources[]"
                       multiple>
                <span class="admin-create-hint"><?= e(__('admin.assignments.form.attachments_hint')) ?></span>
                <?php if (isset($errors['resources'])): ?>
                    <span class="field-error" role="alert"><?= e($errors['resources']) ?></span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </fieldset>

    <fieldset class="assign-fieldset" data-deadline-editor>
        <legend><?= e(__('admin.assignments.form.section_deadline')) ?></legend>
        <div class="admin-create-grid">
        <?php if ($supportsPhase27): ?>
            <div class="admin-create-grid">
                <div class="field-nv">
                    <label for="<?= e($formId) ?>-publish-date"><?= e(__('admin.assignments.form.publish_date')) ?></label>
                    <input type="text"
                           id="<?= e($formId) ?>-publish-date"
                           name="publish_date"
                           dir="ltr"
                           inputmode="numeric"
                           placeholder="dd/mm/yyyy"
                           maxlength="10"
                           value="<?= e($oldPublishDate) ?>">
                </div>
                <div class="field-nv">
                    <label for="<?= e($formId) ?>-publish-time"><?= e(__('admin.assignments.form.publish_time')) ?></label>
                    <input type="time"
                           id="<?= e($formId) ?>-publish-time"
                           name="publish_time"
                           dir="ltr"
                           value="<?= e($oldPublishTime) ?>">
                    <span class="admin-create-hint"><?= e(__('admin.assignments.form.publish_hint')) ?></span>
                    <?php if (isset($errors['publish_at'])): ?>
                        <span class="field-error" role="alert"><?= e($errors['publish_at']) ?></span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="field-nv">
            <label for="<?= e($formId) ?>-preset"><?= e(__('admin.assignments.form.deadline_preset')) ?></label>
                <select id="<?= e($formId) ?>-preset" name="deadline_preset" data-deadline-preset>
                    <?php foreach ($presets as $preset): ?>
                        <option value="<?= e($preset) ?>" <?= $oldPreset === $preset ? 'selected' : '' ?>>
                            <?= e(__('admin.assignments.form.preset_' . $preset)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <span class="admin-create-hint"><?= e(__('admin.assignments.form.timezone_hint')) ?></span>
                <?php if (isset($errors['due_at'])): ?>
                    <span class="field-error" role="alert"><?= e($errors['due_at']) ?></span>
                <?php endif; ?>
            </div>

            <div class="field-nv" data-deadline-custom>
                <label for="<?= e($formId) ?>-due-date"><?= e(__('admin.assignments.form.due_date')) ?></label>
                <input type="text"
                       id="<?= e($formId) ?>-due-date"
                       name="due_date"
                       dir="ltr"
                       inputmode="numeric"
                       placeholder="dd/mm/yyyy"
                       maxlength="10"
                       value="<?= e($oldDueDate) ?>">
                <label for="<?= e($formId) ?>-due-time"><?= e(__('admin.assignments.form.due_time')) ?></label>
                <input type="time"
                       id="<?= e($formId) ?>-due-time"
                       name="due_time"
                       dir="ltr"
                       value="<?= e($oldDueTime) ?>">
                <span class="admin-create-hint"><?= e(__('admin.assignments.form.due_hint')) ?></span>
            </div>
        </div>
        <p class="assign-deadline-preview" data-deadline-preview role="status" aria-live="polite"></p>
    </fieldset>

    <fieldset class="assign-fieldset">
        <legend><?= e(__('admin.assignments.form.section_submission')) ?></legend>

        <?php if ($supportsWorkspace): ?>
            <div class="field-nv">
                <strong class="assign-sublabel"><?= e(__('admin.assignments.form.submission_types')) ?></strong>
                <div class="assign-toggle-grid">
                    <div>
                        <input type="hidden" name="allow_text" value="0">
                        <label class="check-nv">
                            <input type="checkbox" name="allow_text" value="1" <?= $oldAllowText === '1' ? 'checked' : '' ?>>
                            <span><?= e(__('admin.assignments.form.allow_text')) ?></span>
                        </label>
                    </div>
                    <div>
                        <input type="hidden" name="allow_files" value="0">
                        <label class="check-nv">
                            <input type="checkbox" name="allow_files" value="1" <?= $oldAllowFiles === '1' ? 'checked' : '' ?>>
                            <span><?= e(__('admin.assignments.form.allow_files')) ?></span>
                        </label>
                    </div>
                    <div>
                        <input type="hidden" name="allow_links" value="0">
                        <label class="check-nv">
                            <input type="checkbox" name="allow_links" value="1" <?= $oldAllowLinks === '1' ? 'checked' : '' ?>>
                            <span><?= e(__('admin.assignments.form.allow_links')) ?></span>
                        </label>
                    </div>
                </div>
                <?php if (isset($errors['allow_files'])): ?>
                    <span class="field-error" role="alert"><?= e($errors['allow_files']) ?></span>
                <?php endif; ?>
                <?php if ($supportsPhase27): ?>
                    <div class="assign-toggle-grid">
                        <div>
                            <input type="hidden" name="allow_zip" value="0">
                            <label class="check-nv">
                                <input type="checkbox" name="allow_zip" value="1" <?= $oldAllowZip === '1' ? 'checked' : '' ?>>
                                <span><?= e(__('admin.assignments.form.allow_zip')) ?></span>
                            </label>
                        </div>
                        <div>
                            <input type="hidden" name="allow_code_lab" value="0">
                            <label class="check-nv">
                                <input type="checkbox" name="allow_code_lab" value="1" <?= $oldAllowCodeLab === '1' ? 'checked' : '' ?>>
                                <span><?= e(__('admin.assignments.form.allow_code_lab')) ?></span>
                            </label>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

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
                    <label for="<?= e($formId) ?>-max-file-mb"><?= e(__('admin.assignments.form.max_file_mb')) ?></label>
                    <input type="text"
                           id="<?= e($formId) ?>-max-file-mb"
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

            <?php if ($supportsWorkspace): ?>
                <div class="admin-create-grid">
                    <div class="field-nv">
                        <label for="<?= e($formId) ?>-max-attempts"><?= e(__('admin.assignments.form.max_attempts')) ?></label>
                        <input type="number"
                               id="<?= e($formId) ?>-max-attempts"
                               name="max_attempts"
                               min="1"
                               max="<?= (int) \App\Services\Assignments::MAX_ATTEMPTS ?>"
                               dir="ltr"
                               value="<?= e($oldMaxAttempts) ?>">
                        <span class="admin-create-hint"><?= e(__('admin.assignments.form.attempts_hint')) ?></span>
                        <?php if (isset($errors['max_attempts'])): ?>
                            <span class="field-error" role="alert"><?= e($errors['max_attempts']) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="field-nv">
                        <label for="<?= e($formId) ?>-late-policy"><?= e(__('admin.assignments.form.late_policy')) ?></label>
                        <select id="<?= e($formId) ?>-late-policy" name="late_policy">
                            <option value="block" <?= $oldLatePolicy === 'block' ? 'selected' : '' ?>>
                                <?= e(__('admin.assignments.form.late_block')) ?>
                            </option>
                            <option value="allow" <?= $oldLatePolicy === 'allow' ? 'selected' : '' ?>>
                                <?= e(__('admin.assignments.form.late_allow')) ?>
                            </option>
                        </select>
                        <?php if (isset($errors['late_policy'])): ?>
                            <span class="field-error" role="alert"><?= e($errors['late_policy']) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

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
    </fieldset>

    <?php if ($supportsPhase27): ?>
        <fieldset class="assign-fieldset assignment-tasks-fieldset" data-task-builder
                  data-max-score="<?= e($val('max_score', '100')) ?>"
                  data-sum-label="<?= e(__('admin.assignments.tasks.sum_label')) ?>"
                  data-sum-exceeds="<?= e(__('admin.assignments.tasks.sum_exceeds')) ?>"
                  data-task-label="<?= e(__('admin.assignments.tasks.task_label')) ?>"
                  data-title-required="<?= e(__('admin.assignments.tasks.title_required')) ?>"
                  data-score-invalid="<?= e(__('admin.assignments.tasks.score_invalid')) ?>"
                  data-score-max="<?= e(__('admin.assignments.tasks.score_max')) ?>">
            <legend><?= e(__('admin.assignments.tasks.builder_title')) ?></legend>
            <p class="admin-create-hint"><?= e(__('admin.assignments.tasks.builder_hint')) ?></p>
            <input type="hidden" name="tasks_json" value="<?= e($tasksJsonValue) ?>" data-tasks-json>
            <div class="assignment-task-builder-list" data-task-rows></div>
            <p class="field-error" data-task-error role="alert" hidden></p>
            <div class="assignment-task-builder-actions">
                <button type="button" class="btn btn-ghost btn-sm" data-task-add>
                    <?= icon('plus', 'btn-icon') ?><?= e(__('admin.assignments.tasks.add_task')) ?>
                </button>
                <span class="admin-create-hint" data-task-sum></span>
            </div>
            <template data-task-template>
                <div class="assignment-task-row" data-task-row>
                    <div class="assignment-task-row-head">
                        <strong data-task-row-title><?= e(__('admin.assignments.tasks.task_label')) ?></strong>
                        <div class="assignment-task-row-tools">
                            <button type="button" class="btn btn-ghost btn-sm" data-task-move="up" aria-label="<?= e(__('admin.assignments.tasks.move_up')) ?>">↑</button>
                            <button type="button" class="btn btn-ghost btn-sm" data-task-move="down" aria-label="<?= e(__('admin.assignments.tasks.move_down')) ?>">↓</button>
                            <button type="button" class="btn btn-ghost btn-sm" data-task-remove><?= e(__('admin.assignments.tasks.remove_task')) ?></button>
                        </div>
                    </div>
                    <input type="hidden" data-task-id>
                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label><?= e(__('admin.assignments.tasks.field_title')) ?></label>
                            <input type="text" maxlength="160" data-task-field="title_ar">
                        </div>
                        <div class="field-nv">
                            <label><?= e(__('admin.assignments.tasks.field_max_score')) ?></label>
                            <input type="text" inputmode="decimal" dir="ltr" maxlength="8" data-task-field="max_score" placeholder="<?= e(__('admin.assignments.tasks.optional')) ?>">
                        </div>
                    </div>
                    <div class="field-nv">
                        <label><?= e(__('admin.assignments.tasks.field_description')) ?></label>
                        <textarea rows="2" maxlength="5000" data-task-field="description_ar"></textarea>
                    </div>
                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label><?= e(__('admin.assignments.tasks.field_required_files')) ?></label>
                            <input type="text" dir="ltr" maxlength="500" data-task-field="required_files" placeholder="index.html, style.css">
                            <span class="admin-create-hint"><?= e(__('admin.assignments.tasks.field_required_files_hint')) ?></span>
                        </div>
                        <div class="field-nv">
                            <label><?= e(__('admin.assignments.tasks.field_notes')) ?></label>
                            <textarea rows="2" maxlength="5000" data-task-field="notes_ar"></textarea>
                        </div>
                    </div>
                </div>
            </template>
        </fieldset>
    <?php endif; ?>

    <fieldset class="assign-fieldset assign-fieldset-compact">
        <legend><?= e(__('admin.assignments.form.section_publish')) ?></legend>
        <label class="check-nv">
            <input type="checkbox"
                   name="is_published"
                   value="1"
                   <?= $oldPublished === '1' ? 'checked' : '' ?>>
            <span><?= e(__('admin.assignments.form.is_published')) ?></span>
        </label>
        <?php if ($supportsOptional): ?>
            <input type="hidden" name="is_optional" value="0">
            <label class="check-nv">
                <input type="checkbox"
                       name="is_optional"
                       value="1"
                       <?= $oldOptional === '1' ? 'checked' : '' ?>>
                <span><?= e(__('admin.assignments.form.is_optional')) ?></span>
            </label>
            <span class="admin-create-hint"><?= e(__('admin.assignments.form.is_optional_hint')) ?></span>
        <?php endif; ?>
    </fieldset>

    <div class="admin-modal-actions">
        <button class="btn btn-nv" type="submit">
            <?= icon($isEdit ? 'check' : 'plus', 'btn-icon') ?>
            <?= e($isEdit ? __('admin.assignments.form.save_edit') : __('admin.assignments.form.submit')) ?>
        </button>
        <?php if ($cancelUrl !== null): ?>
            <a class="btn btn-ghost" href="<?= e($cancelUrl) ?>">
                <?= e(__('admin.assignments.form.cancel')) ?>
            </a>
        <?php endif; ?>
    </div>
</form>
