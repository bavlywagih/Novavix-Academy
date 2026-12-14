<?php

declare(strict_types=1);

/** @var array<string, mixed> $quiz */
/** @var array<string, mixed> $attempt */
/** @var array<int, array<string, mixed>> $questions */
/** @var int|null $deadlineTs */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$quizId = (int) ($quiz['id'] ?? 0);
$attemptId = (int) ($attempt['id'] ?? 0);
$types = \App\Services\Quizzes::TYPES;
$typeLabel = static fn (string $type): string => (string) ($types[$type]['label'] ?? $type);
?>
<section class="section student-page student-quizzes-page quiz-attempt-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e((string) ($quiz['course_title_ar'] ?? '')) ?></span>
                <h1 class="section-title"><?= e((string) ($quiz['title_ar'] ?? '')) ?></h1>
                <p class="section-lead">
                    <?= e(__('quizzes.student.attempt_lead', ['number' => (int) ($attempt['attempt_no'] ?? 1)])) ?>
                </p>
            </div>
            <div class="quiz-attempt-timer" data-quiz-timer
                 <?= $deadlineTs !== null ? 'data-deadline-ts="' . (int) $deadlineTs . '"' : 'hidden' ?>>
                <span><?= e(__('quizzes.student.time_left')) ?></span>
                <strong data-quiz-timer-value dir="ltr">--:--</strong>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <?php if ((string) ($quiz['description'] ?? '') !== ''): ?>
            <p class="quiz-card-desc"><?= nl2br(e((string) $quiz['description'])) ?></p>
        <?php endif; ?>

        <form method="post"
              class="quiz-attempt-form"
              id="quiz-attempt-form"
              action="<?= e(url('student/quizzes/' . $quizId . '/attempts/' . $attemptId . '/submit')) ?>"
              data-quiz-attempt-form
              data-confirm="<?= e(__('quizzes.student.submit_confirm')) ?>">
            <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

            <ol class="quiz-attempt-questions">
                <?php foreach ($questions as $index => $question): ?>
                    <?php $qid = (int) $question['id']; $qType = (string) $question['type']; ?>
                    <li class="quiz-attempt-question" id="attempt-q-<?= $qid ?>">
                        <div class="quiz-attempt-q-head">
                            <span class="quiz-attempt-q-number"><?= e(__('quizzes.admin.question_no', ['number' => $index + 1])) ?></span>
                            <span class="badge-nv"><?= e($typeLabel($qType)) ?></span>
                            <span class="badge-nv" dir="ltr"><?= (int) $question['points'] ?> <?= e(__('quizzes.admin.points_short')) ?></span>
                        </div>
                        <p class="quiz-question-prompt"><?= nl2br(e((string) $question['prompt'])) ?></p>
                        <div class="quiz-attempt-options">
                            <?php foreach ((array) $question['options'] as $option): ?>
                                <?php $oid = (int) $option['id']; ?>
                                <label class="quiz-attempt-option">
                                    <input type="<?= $qType === 'multiple' ? 'checkbox' : 'radio' ?>"
                                           name="q[<?= $qid ?>][]"
                                           value="<?= $oid ?>">
                                    <span><?= e((string) $option['label']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>

            <div class="quiz-attempt-actions">
                <button class="btn btn-nv" type="submit">
                    <?= icon('check', 'btn-icon') ?><?= e(__('quizzes.student.submit')) ?>
                </button>
                <p class="admin-create-hint"><?= e(__('quizzes.student.submit_hint')) ?></p>
            </div>
        </form>
    </div>
</section>
