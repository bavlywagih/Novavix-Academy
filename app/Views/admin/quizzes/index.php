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

$isAdmin = $area === 'admin';
$oldValue = static function (string $key, string $default = '') use ($old): string {
    $value = $old[$key] ?? $default;
    return is_scalar($value) ? (string) $value : $default;
};
$hasErrors = $errors !== [];
?>
<section class="<?= $isAdmin ? 'account-page' : 'section' ?> admin-quizzes-page instructor-quizzes-page">
    <div class="nv-container<?= $isAdmin ? ' admin-shell' : '' ?>">
        <?php if ($isAdmin): ?>
            <?php $active = 'quizzes'; require __DIR__ . '/../partials/nav.php'; ?>
        <?php else: ?>
            <?php $active = 'quizzes'; require __DIR__ . '/../../instructor/_nav.php'; ?>
        <?php endif; ?>

        <header class="<?= $isAdmin ? 'account-head admin-users-head' : 'student-hero' ?>">
            <div>
                <span class="eyebrow"><?= e(__('quizzes.admin.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('quizzes.admin.title')) ?></h1>
                <p class="section-lead"><?= e(__('quizzes.admin.lead')) ?></p>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <?php if (!$supported): ?>
            <div class="course-feedback-empty"><p><?= e(__('quizzes.admin.unavailable')) ?></p></div>
        <?php else: ?>
            <?php if ($canManage && $courses !== []): ?>
                <form class="admin-create-form quiz-settings-form"
                      method="post"
                      action="<?= e(url($base)) ?>"
                      novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                    <h2 class="auth-card-title"><?= e(__('quizzes.admin.form.create_title')) ?></h2>

                    <?php if ($hasErrors): ?>
                        <div class="alert-nv error" role="alert"><?= e(__('quizzes.admin.form.errors_lead')) ?></div>
                    <?php endif; ?>

                    <div class="admin-create-grid">
                        <div class="field-nv">
                            <label for="quiz-course"><?= e(__('quizzes.admin.form.course')) ?></label>
                            <select id="quiz-course" name="course_id" required>
                                <option value=""><?= e(__('quizzes.admin.form.choose_course')) ?></option>
                                <?php foreach ($courses as $course): ?>
                                    <option value="<?= (int) $course['id'] ?>" <?= (string) $course['id'] === $oldValue('course_id') ? 'selected' : '' ?>>
                                        <?= e((string) $course['title_ar']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (isset($errors['course_id'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['course_id']) ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="field-nv">
                            <label for="quiz-title"><?= e(__('quizzes.admin.form.title_ar')) ?></label>
                            <input type="text" id="quiz-title" name="title_ar" maxlength="160"
                                   value="<?= e($oldValue('title_ar')) ?>" required>
                            <?php if (isset($errors['title_ar'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['title_ar']) ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="field-nv">
                            <label for="quiz-duration"><?= e(__('quizzes.admin.form.duration')) ?></label>
                            <input type="number" id="quiz-duration" name="duration_minutes" min="1" max="300"
                                   inputmode="numeric" dir="ltr" value="<?= e($oldValue('duration_minutes')) ?>"
                                   placeholder="<?= e(__('quizzes.admin.form.duration_hint')) ?>">
                            <?php if (isset($errors['duration_minutes'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['duration_minutes']) ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="field-nv">
                            <label for="quiz-attempts"><?= e(__('quizzes.admin.form.max_attempts')) ?></label>
                            <input type="number" id="quiz-attempts" name="max_attempts" min="1" max="20"
                                   inputmode="numeric" dir="ltr" value="<?= e($oldValue('max_attempts', '3')) ?>">
                            <?php if (isset($errors['max_attempts'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['max_attempts']) ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="field-nv">
                            <label for="quiz-pass"><?= e(__('quizzes.admin.form.pass_percent')) ?></label>
                            <input type="number" id="quiz-pass" name="pass_percent" min="0" max="100"
                                   inputmode="numeric" dir="ltr" value="<?= e($oldValue('pass_percent', '50')) ?>">
                            <?php if (isset($errors['pass_percent'])): ?>
                                <span class="field-error" role="alert"><?= e($errors['pass_percent']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="field-nv">
                        <label for="quiz-description"><?= e(__('quizzes.admin.form.description')) ?></label>
                        <textarea id="quiz-description" name="description" rows="3"><?= e($oldValue('description')) ?></textarea>
                        <?php if (isset($errors['description'])): ?>
                            <span class="field-error" role="alert"><?= e($errors['description']) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="quiz-check-row">
                        <label class="check-nv">
                            <input type="checkbox" name="show_answers" value="1" <?= $hasErrors ? ($oldValue('show_answers') === '1' ? 'checked' : '') : 'checked' ?>>
                            <span><?= e(__('quizzes.admin.form.show_answers')) ?></span>
                        </label>
                        <label class="check-nv">
                            <input type="checkbox" name="is_published" value="1" <?= $oldValue('is_published') === '1' ? 'checked' : '' ?>>
                            <span><?= e(__('quizzes.admin.form.is_published')) ?></span>
                        </label>
                    </div>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv" type="submit">
                            <?= icon('plus', 'btn-icon') ?><?= e(__('quizzes.admin.form.create_submit')) ?>
                        </button>
                    </div>
                </form>
            <?php endif; ?>

            <?php if ($items === []): ?>
                <p class="course-feedback-empty"><?= e(__('quizzes.admin.empty')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="nv-table quiz-admin-table">
                        <caption class="visually-hidden"><?= e(__('quizzes.admin.table_caption')) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('quizzes.admin.columns.title')) ?></th>
                                <th scope="col"><?= e(__('quizzes.admin.columns.course')) ?></th>
                                <th scope="col"><?= e(__('quizzes.admin.columns.questions')) ?></th>
                                <th scope="col"><?= e(__('quizzes.admin.columns.score')) ?></th>
                                <th scope="col"><?= e(__('quizzes.admin.columns.attempts')) ?></th>
                                <th scope="col"><?= e(__('quizzes.admin.columns.status')) ?></th>
                                <th scope="col"><?= e(__('quizzes.admin.columns.actions')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <?php $quizId = (int) $item['id']; ?>
                                <tr>
                                    <td>
                                        <a href="<?= e(url($base . '/' . $quizId)) ?>"><?= e((string) $item['title_ar']) ?></a>
                                    </td>
                                    <td><?= e((string) $item['course_title_ar']) ?></td>
                                    <td><?= (int) $item['question_count'] ?></td>
                                    <td dir="ltr"><?= (int) $item['max_score'] ?></td>
                                    <td><?= (int) $item['submitted_count'] ?></td>
                                    <td>
                                        <span class="badge-nv <?= $item['is_published'] ? 'ok' : 'warn' ?>">
                                            <?= e($item['is_published'] ? __('quizzes.admin.published') : __('quizzes.admin.draft')) ?>
                                        </span>
                                    </td>
                                    <td class="quiz-row-actions">
                                        <a class="btn btn-ghost" href="<?= e(url($base . '/' . $quizId)) ?>"><?= e(__('quizzes.admin.open')) ?></a>
                                        <a class="btn btn-ghost" href="<?= e(url($base . '/' . $quizId . '/results')) ?>"><?= e(__('quizzes.admin.results')) ?></a>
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
