<?php

declare(strict_types=1);

/** @var array<string, mixed> $quiz */
/** @var array<string, string> $errors */
/** @var array<string, mixed> $old */
/** @var array<string, mixed>|null $questionOld */
/** @var int $editingQuestionId */
/** @var bool $canManage */
/** @var string $area */
/** @var string $base */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$isAdmin = $area === 'admin';
$quizId = (int) ($quiz['id'] ?? 0);
$questions = (array) ($quiz['questions'] ?? []);
$stats = (array) ($quiz['stats'] ?? []);
$types = \App\Services\Quizzes::TYPES;
$oldValue = static function (string $key, string $default = '') use ($old): string {
    $value = $old[$key] ?? $default;
    return is_scalar($value) ? (string) $value : $default;
};
$oldBool = static function (string $key, bool $default = false) use ($old): bool {
    $value = $old[$key] ?? null;

    if (is_bool($value)) {
        return $value;
    }

    if (is_scalar($value)) {
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    return $default;
};
$typeLabel = static fn (string $type): string => (string) ($types[$type]['label'] ?? $type);
$hasErrors = $errors !== [];
$quizAction = url($base . '/' . $quizId);

/**
 * Render the option rows for a question form.
 *
 * @param array<int, string> $labels slot => label
 * @param int[] $correctSlots
 * @param string $type
 */
$renderChoices = static function (array $labels, array $correctSlots, string $type): string {
    $count = min(\App\Services\Quizzes::MAX_OPTIONS, max(4, count($labels)));
    $maxSlot = -1;

    foreach (array_keys($labels) as $slot) {
        $maxSlot = max($maxSlot, (int) $slot);
    }

    $maxSlot = max($maxSlot, $count - 1);
    $html = '<div class="quiz-options" data-quiz-options data-next-slot="' . ($maxSlot + 1) . '">';

    for ($slot = 0; $slot <= $maxSlot; $slot++) {
        $label = (string) ($labels[$slot] ?? '');
        $checked = in_array($slot, $correctSlots, true) ? ' checked' : '';
        $html .= '<div class="quiz-option-row" data-quiz-option>'
            . '<input type="text" name="options[' . $slot . ']" maxlength="500" value="' . e($label)
            . '" placeholder="' . e(__('quizzes.admin.form.option_placeholder')) . '" aria-label="'
            . e(__('quizzes.admin.form.option_label', ['number' => $slot + 1])) . '">'
            . '<label class="check-nv quiz-option-correct">'
            . '<input type="checkbox" name="correct[]" value="' . $slot . '" data-quiz-correct' . $checked . '>'
            . '<span>' . e(__('quizzes.admin.form.correct')) . '</span>'
            . '</label>'
            . '</div>';
    }

    $html .= '</div>'
        . '<button type="button" class="btn btn-ghost btn-sm" data-add-option' . (count($labels) >= 6 ? ' hidden' : '') . '>'
        . icon('plus', 'btn-icon') . e(__('quizzes.admin.form.add_option')) . '</button>'
        . '<p class="admin-create-hint" data-quiz-single-hint' . ($type === 'single' ? '' : ' hidden') . '>'
        . e(__('quizzes.admin.form.single_hint')) . '</p>'
        . '<p class="admin-create-hint" data-quiz-multiple-hint' . ($type === 'multiple' ? '' : ' hidden') . '>'
        . e(__('quizzes.admin.form.multiple_hint')) . '</p>';

    return $html;
};

$normalizeQuestionOld = static function (?array $input): array {
    if ($input === null || $input === []) {
        return [
            'prompt'     => '',
            'type'       => 'single',
            'points'     => '1',
            'correct_tf' => '1',
            'labels'     => [0 => '', 1 => '', 2 => '', 3 => ''],
            'correct'    => [],
        ];
    }

    $type = is_scalar($input['type'] ?? null) ? (string) $input['type'] : 'single';
    $labels = [];
    $rawOptions = $input['options'] ?? [];

    if (is_array($rawOptions)) {
        foreach ($rawOptions as $slot => $label) {
            if ((is_int($slot) || is_string($slot)) && preg_match('/^\d{1,2}$/', (string) $slot) === 1) {
                $labels[(int) $slot] = is_scalar($label) ? trim((string) $label) : '';
            }
        }
    }

    if ($labels === []) {
        $labels = [0 => '', 1 => '', 2 => '', 3 => ''];
    }

    $correct = [];

    if (is_array($input['correct'] ?? null)) {
        foreach ((array) $input['correct'] as $index) {
            if (is_int($index) || (is_string($index) && preg_match('/^\d{1,2}$/', $index) === 1)) {
                $correct[] = (int) $index;
            }
        }
    }

    $knownTypes = \App\Services\Quizzes::TYPES;

    return [
        'prompt'     => is_scalar($input['prompt'] ?? null) ? (string) $input['prompt'] : '',
        'type'       => isset($knownTypes[$type]) ? $type : 'single',
        'points'     => is_scalar($input['points'] ?? null) ? (string) $input['points'] : '1',
        'correct_tf' => (is_scalar($input['correct_tf'] ?? null) && (string) $input['correct_tf'] === '0') ? '0' : '1',
        'labels'     => $labels,
        'correct'    => array_values(array_unique($correct)),
    ];
};

$addOld = $normalizeQuestionOld($questionOld);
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
                <span class="eyebrow"><?= e((string) ($quiz['course_title_ar'] ?? '')) ?></span>
                <h1 class="section-title"><?= e((string) ($quiz['title_ar'] ?? '')) ?></h1>
                <p class="section-lead">
                    <?= e(__('quizzes.admin.manage_lead')) ?>
                </p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url($base)) ?>">
                    <?= icon('arrow-left', 'btn-icon') ?><?= e(__('quizzes.admin.back')) ?>
                </a>
                <a class="btn btn-ghost" href="<?= e(url($base . '/' . $quizId . '/results')) ?>">
                    <?= icon('chart', 'btn-icon') ?><?= e(__('quizzes.admin.results')) ?>
                </a>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <div class="quiz-stat-grid">
            <div class="quiz-stat"><span><?= e(__('quizzes.admin.stats.questions')) ?></span><strong><?= count($questions) ?></strong></div>
            <div class="quiz-stat"><span><?= e(__('quizzes.admin.stats.score')) ?></span><strong><?= (int) ($quiz['max_score'] ?? 0) ?></strong></div>
            <div class="quiz-stat"><span><?= e(__('quizzes.admin.stats.submitted')) ?></span><strong><?= (int) ($stats['submitted'] ?? 0) ?></strong></div>
            <div class="quiz-stat"><span><?= e(__('quizzes.admin.stats.passed')) ?></span><strong><?= (int) ($stats['passed'] ?? 0) ?></strong></div>
            <div class="quiz-stat">
                <span><?= e(__('quizzes.admin.stats.avg')) ?></span>
                <strong dir="ltr"><?= $stats['avg_percent'] !== null ? e((string) $stats['avg_percent']) . '%' : '—' ?></strong>
            </div>
        </div>

        <?php if ($canManage): ?>
            <form class="admin-create-form quiz-settings-form" method="post" action="<?= e($quizAction) ?>" novalidate>
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <h2 class="auth-card-title"><?= e(__('quizzes.admin.settings_title')) ?></h2>

                <?php if ($hasErrors): ?>
                    <div class="alert-nv error" role="alert"><?= e(__('quizzes.admin.form.errors_lead')) ?></div>
                <?php endif; ?>

                <div class="admin-create-grid">
                    <div class="field-nv">
                        <label for="quiz-edit-title"><?= e(__('quizzes.admin.form.title_ar')) ?></label>
                        <input type="text" id="quiz-edit-title" name="title_ar" maxlength="160" value="<?= e($oldValue('title_ar')) ?>" required>
                        <?php if (isset($errors['title_ar'])): ?><span class="field-error" role="alert"><?= e($errors['title_ar']) ?></span><?php endif; ?>
                    </div>
                    <div class="field-nv">
                        <label for="quiz-edit-duration"><?= e(__('quizzes.admin.form.duration')) ?></label>
                        <input type="number" id="quiz-edit-duration" name="duration_minutes" min="1" max="300" dir="ltr" inputmode="numeric" value="<?= e($oldValue('duration_minutes')) ?>">
                        <?php if (isset($errors['duration_minutes'])): ?><span class="field-error" role="alert"><?= e($errors['duration_minutes']) ?></span><?php endif; ?>
                    </div>
                    <div class="field-nv">
                        <label for="quiz-edit-attempts"><?= e(__('quizzes.admin.form.max_attempts')) ?></label>
                        <input type="number" id="quiz-edit-attempts" name="max_attempts" min="1" max="20" dir="ltr" inputmode="numeric" value="<?= e($oldValue('max_attempts', '3')) ?>">
                        <?php if (isset($errors['max_attempts'])): ?><span class="field-error" role="alert"><?= e($errors['max_attempts']) ?></span><?php endif; ?>
                    </div>
                    <div class="field-nv">
                        <label for="quiz-edit-pass"><?= e(__('quizzes.admin.form.pass_percent')) ?></label>
                        <input type="number" id="quiz-edit-pass" name="pass_percent" min="0" max="100" dir="ltr" inputmode="numeric" value="<?= e($oldValue('pass_percent', '50')) ?>">
                        <?php if (isset($errors['pass_percent'])): ?><span class="field-error" role="alert"><?= e($errors['pass_percent']) ?></span><?php endif; ?>
                    </div>
                </div>

                <div class="field-nv">
                    <label for="quiz-edit-description"><?= e(__('quizzes.admin.form.description')) ?></label>
                    <textarea id="quiz-edit-description" name="description" rows="3"><?= e($oldValue('description')) ?></textarea>
                    <?php if (isset($errors['description'])): ?><span class="field-error" role="alert"><?= e($errors['description']) ?></span><?php endif; ?>
                </div>

                <div class="quiz-check-row">
                    <label class="check-nv">
                        <input type="checkbox" name="show_answers" value="1" <?= $oldBool('show_answers', true) ? 'checked' : '' ?>>
                        <span><?= e(__('quizzes.admin.form.show_answers')) ?></span>
                    </label>
                    <label class="check-nv">
                        <input type="checkbox" name="is_published" value="1" <?= $oldBool('is_published', false) ? 'checked' : '' ?>>
                        <span><?= e(__('quizzes.admin.form.is_published')) ?></span>
                    </label>
                </div>

                <div class="admin-modal-actions">
                    <button class="btn btn-nv" type="submit"><?= e(__('quizzes.admin.form.save')) ?></button>
                </div>
            </form>

            <div class="quiz-danger-row">
                <form method="post" action="<?= e(url($base . '/' . $quizId . '/status')) ?>"
                      data-confirm="<?= e($quiz['is_published'] ? __('quizzes.admin.unpublish_confirm') : __('quizzes.admin.publish_confirm')) ?>">
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="published" value="<?= $quiz['is_published'] ? '0' : '1' ?>">
                    <button class="btn btn-ghost" type="submit">
                        <?= e($quiz['is_published'] ? __('quizzes.admin.unpublish') : __('quizzes.admin.publish')) ?>
                    </button>
                </form>
                <form method="post" action="<?= e(url($base . '/' . $quizId . '/delete')) ?>"
                      data-confirm="<?= e(__('quizzes.admin.delete_quiz_confirm')) ?>">
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                    <button class="btn btn-ghost" type="submit">
                        <?= icon('trash', 'btn-icon') ?><?= e(__('quizzes.admin.delete')) ?>
                    </button>
                </form>
            </div>
        <?php endif; ?>

        <h2 class="section-title quiz-section-heading"><?= e(__('quizzes.admin.questions_title')) ?></h2>

        <?php if ($questions === []): ?>
            <p class="course-feedback-empty"><?= e(__('quizzes.admin.no_questions')) ?></p>
        <?php else: ?>
            <div class="quiz-question-list">
                <?php foreach ($questions as $index => $question): ?>
                    <?php
                    $qid = (int) $question['id'];
                    $qType = (string) $question['type'];
                    $qOptions = (array) ($question['options'] ?? []);
                    $isEditing = $editingQuestionId === $qid && $questionOld !== null;
                    $editLabels = [];
                    $editCorrect = [];

                    foreach ($qOptions as $oi => $option) {
                        $editLabels[$oi] = (string) $option['label'];

                        if (!empty($option['is_correct'])) {
                            $editCorrect[] = $oi;
                        }
                    }

                    if ($isEditing) {
                        $eOld = $normalizeQuestionOld($questionOld);
                    } else {
                        $eOld = [
                            'prompt'     => (string) $question['prompt'],
                            'type'       => $qType,
                            'points'     => (string) (int) $question['points'],
                            'correct_tf' => ($qType === 'true_false' && !empty($qOptions[0]['is_correct'])) ? '1' : '0',
                            'labels'     => $editLabels,
                            'correct'    => $editCorrect,
                        ];
                    }
                    ?>
                    <article class="quiz-question-card" id="question-<?= $qid ?>">
                        <header class="quiz-question-head">
                            <div>
                                <span class="badge-nv"><?= e(__('quizzes.admin.question_no', ['number' => $index + 1])) ?></span>
                                <span class="badge-nv"><?= e($typeLabel($qType)) ?></span>
                                <span class="badge-nv" dir="ltr"><?= (int) $question['points'] ?> <?= e(__('quizzes.admin.points_short')) ?></span>
                            </div>
                            <?php if ($canManage): ?>
                                <form method="post" action="<?= e(url($base . '/' . $quizId . '/questions/' . $qid . '/delete')) ?>"
                                      data-confirm="<?= e(__('quizzes.admin.delete_question_confirm')) ?>">
                                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit">
                                        <?= icon('trash', 'btn-icon') ?><?= e(__('quizzes.admin.delete')) ?>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </header>
                        <p class="quiz-question-prompt"><?= nl2br(e((string) $question['prompt'])) ?></p>
                        <ul class="quiz-question-options">
                            <?php foreach ($qOptions as $option): ?>
                                <li class="<?= !empty($option['is_correct']) ? 'is-correct' : '' ?>">
                                    <span><?= e((string) $option['label']) ?></span>
                                    <?php if (!empty($option['is_correct'])): ?>
                                        <span class="badge-nv ok"><?= e(__('quizzes.admin.form.correct')) ?></span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>

                        <?php if ($canManage): ?>
                            <details class="quiz-question-edit" <?= $isEditing ? 'open' : '' ?>>
                                <summary><?= e(__('quizzes.admin.edit_question')) ?></summary>
                                <form method="post" action="<?= e(url($base . '/' . $quizId . '/questions/' . $qid)) ?>"
                                      class="quiz-question-form" data-quiz-question-form novalidate>
                                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                    <?php if ($isEditing && $hasErrors): ?>
                                        <div class="alert-nv error" role="alert"><?= e(__('quizzes.admin.form.errors_lead')) ?></div>
                                    <?php endif; ?>
                                    <div class="admin-create-grid">
                                        <div class="field-nv">
                                            <label for="q-type-<?= $qid ?>"><?= e(__('quizzes.admin.form.type')) ?></label>
                                            <select id="q-type-<?= $qid ?>" name="type" data-quiz-type>
                                                <?php foreach ($types as $tKey => $tMeta): ?>
                                                    <option value="<?= e($tKey) ?>" <?= $eOld['type'] === $tKey ? 'selected' : '' ?>><?= e($tMeta['label']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="field-nv">
                                            <label for="q-points-<?= $qid ?>"><?= e(__('quizzes.admin.form.points')) ?></label>
                                            <input type="number" id="q-points-<?= $qid ?>" name="points" min="1" max="100" dir="ltr" inputmode="numeric" value="<?= e($eOld['points']) ?>">
                                        </div>
                                    </div>
                                    <div class="field-nv">
                                        <label for="q-prompt-<?= $qid ?>"><?= e(__('quizzes.admin.form.prompt')) ?></label>
                                        <textarea id="q-prompt-<?= $qid ?>" name="prompt" rows="3" required><?= e($eOld['prompt']) ?></textarea>
                                    </div>
                                    <div class="field-nv" data-quiz-tf <?= $eOld['type'] === 'true_false' ? '' : 'hidden' ?>>
                                        <label for="q-tf-<?= $qid ?>"><?= e(__('quizzes.admin.form.correct_answer')) ?></label>
                                        <select id="q-tf-<?= $qid ?>" name="correct_tf">
                                            <option value="1" <?= $eOld['correct_tf'] === '1' ? 'selected' : '' ?>><?= e(__('quizzes.admin.form.true')) ?></option>
                                            <option value="0" <?= $eOld['correct_tf'] === '0' ? 'selected' : '' ?>><?= e(__('quizzes.admin.form.false')) ?></option>
                                        </select>
                                    </div>
                                    <div class="field-nv" data-quiz-choices <?= $eOld['type'] === 'true_false' ? 'hidden' : '' ?>>
                                        <label><?= e(__('quizzes.admin.form.options')) ?></label>
                                        <?= $renderChoices($eOld['labels'], $eOld['correct'], $eOld['type']) ?>
                                        <?php if ($isEditing && isset($errors['options'])): ?><span class="field-error" role="alert"><?= e($errors['options']) ?></span><?php endif; ?>
                                    </div>
                                    <?php if ($isEditing && isset($errors['prompt'])): ?><span class="field-error" role="alert"><?= e($errors['prompt']) ?></span><?php endif; ?>
                                    <div class="admin-modal-actions">
                                        <button class="btn btn-nv" type="submit"><?= e(__('quizzes.admin.form.save_question')) ?></button>
                                    </div>
                                </form>
                            </details>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($canManage): ?>
            <form class="admin-create-form quiz-question-form quiz-add-question"
                  id="quiz-add-question"
                  method="post"
                  action="<?= e(url($base . '/' . $quizId . '/questions')) ?>"
                  data-quiz-question-form
                  novalidate>
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <h2 class="auth-card-title"><?= e(__('quizzes.admin.add_question_title')) ?></h2>
                <?php if ($editingQuestionId === 0 && $questionOld !== null && $hasErrors): ?>
                    <div class="alert-nv error" role="alert"><?= e(__('quizzes.admin.form.errors_lead')) ?></div>
                <?php endif; ?>
                <div class="admin-create-grid">
                    <div class="field-nv">
                        <label for="quiz-new-type"><?= e(__('quizzes.admin.form.type')) ?></label>
                        <select id="quiz-new-type" name="type" data-quiz-type>
                            <?php foreach ($types as $tKey => $tMeta): ?>
                                <option value="<?= e($tKey) ?>" <?= $addOld['type'] === $tKey ? 'selected' : '' ?>><?= e($tMeta['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field-nv">
                        <label for="quiz-new-points"><?= e(__('quizzes.admin.form.points')) ?></label>
                        <input type="number" id="quiz-new-points" name="points" min="1" max="100" dir="ltr" inputmode="numeric" value="<?= e($addOld['points']) ?>">
                    </div>
                </div>
                <div class="field-nv">
                    <label for="quiz-new-prompt"><?= e(__('quizzes.admin.form.prompt')) ?></label>
                    <textarea id="quiz-new-prompt" name="prompt" rows="3" required><?= e($addOld['prompt']) ?></textarea>
                    <?php if ($editingQuestionId === 0 && isset($errors['prompt'])): ?><span class="field-error" role="alert"><?= e($errors['prompt']) ?></span><?php endif; ?>
                </div>
                <div class="field-nv" data-quiz-tf <?= $addOld['type'] === 'true_false' ? '' : 'hidden' ?>>
                    <label for="quiz-new-tf"><?= e(__('quizzes.admin.form.correct_answer')) ?></label>
                    <select id="quiz-new-tf" name="correct_tf">
                        <option value="1" <?= $addOld['correct_tf'] === '1' ? 'selected' : '' ?>><?= e(__('quizzes.admin.form.true')) ?></option>
                        <option value="0" <?= $addOld['correct_tf'] === '0' ? 'selected' : '' ?>><?= e(__('quizzes.admin.form.false')) ?></option>
                    </select>
                </div>
                <div class="field-nv" data-quiz-choices <?= $addOld['type'] === 'true_false' ? 'hidden' : '' ?>>
                    <label><?= e(__('quizzes.admin.form.options')) ?></label>
                    <?= $renderChoices($addOld['labels'], $addOld['correct'], $addOld['type']) ?>
                    <?php if ($editingQuestionId === 0 && isset($errors['options'])): ?><span class="field-error" role="alert"><?= e($errors['options']) ?></span><?php endif; ?>
                </div>
                <?php if ($editingQuestionId === 0 && isset($errors['type'])): ?><span class="field-error" role="alert"><?= e($errors['type']) ?></span><?php endif; ?>
                <?php if ($editingQuestionId === 0 && isset($errors['points'])): ?><span class="field-error" role="alert"><?= e($errors['points']) ?></span><?php endif; ?>
                <div class="admin-modal-actions">
                    <button class="btn btn-nv" type="submit">
                        <?= icon('plus', 'btn-icon') ?><?= e(__('quizzes.admin.form.add_question')) ?>
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>
