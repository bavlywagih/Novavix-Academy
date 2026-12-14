<?php

declare(strict_types=1);

/** @var array<string, mixed> $quiz */
/** @var array<string, mixed> $attempt */
/** @var array<int, array<string, mixed>> $review */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$quizId = (int) ($quiz['id'] ?? 0);
$passed = !empty($attempt['passed']);
$showAnswers = !empty($quiz['show_answers']);
$fmtPercent = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.') . '%';
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
?>
<section class="section student-page student-quizzes-page quiz-result-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e((string) ($quiz['course_title_ar'] ?? '')) ?></span>
                <h1 class="section-title"><?= e((string) ($quiz['title_ar'] ?? '')) ?></h1>
                <p class="section-lead"><?= e(__('quizzes.student.result_lead')) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url('student/quizzes/' . $quizId)) ?>">
                    <?= icon('arrow-left', 'btn-icon') ?><?= e(__('quizzes.student.back_quiz')) ?>
                </a>
                <a class="btn btn-ghost" href="<?= e(url('student/quizzes')) ?>"><?= e(__('quizzes.student.back')) ?></a>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <div class="quiz-result-card <?= $passed ? 'is-passed' : 'is-failed' ?>">
            <span class="badge-nv <?= $passed ? 'ok' : 'fail' ?>">
                <?= e($passed ? __('quizzes.student.passed') : __('quizzes.student.failed')) ?>
            </span>
            <strong class="quiz-result-score" dir="ltr">
                <?= (int) ($attempt['score'] ?? 0) ?> / <?= (int) ($attempt['max_score'] ?? 0) ?>
            </strong>
            <span class="quiz-result-percent" dir="ltr"><?= e($fmtPercent($attempt['percent'] ?? 0)) ?></span>
            <p class="quiz-result-meta">
                <?= e(__('quizzes.student.attempt_no', ['number' => (int) ($attempt['attempt_no'] ?? 1)])) ?>
                · <?= e(__('quizzes.student.meta.pass', ['percent' => (int) ($quiz['pass_percent'] ?? 0)])) ?>
                <?php if ((string) ($attempt['submitted_at'] ?? '') !== ''): ?>
                    · <span dir="ltr"><?= e($fmtDate($attempt['submitted_at'])) ?></span>
                <?php endif; ?>
            </p>
        </div>

        <h2 class="section-title quiz-section-heading"><?= e(__('quizzes.student.review_title')) ?></h2>

        <?php if (!$showAnswers): ?>
            <p class="course-feedback-empty"><?= e(__('quizzes.student.answers_hidden')) ?></p>
        <?php elseif ($review === []): ?>
            <p class="course-feedback-empty"><?= e(__('quizzes.student.review_empty')) ?></p>
        <?php else: ?>
            <ol class="quiz-review-list">
                <?php foreach ($review as $index => $row): ?>
                    <li class="quiz-review-item <?= !empty($row['is_correct']) ? 'is-correct' : 'is-wrong' ?>">
                        <div class="quiz-review-head">
                            <span class="quiz-attempt-q-number"><?= e(__('quizzes.admin.question_no', ['number' => $index + 1])) ?></span>
                            <span class="badge-nv <?= !empty($row['is_correct']) ? 'ok' : 'fail' ?>">
                                <?= e(!empty($row['is_correct']) ? __('quizzes.student.correct') : __('quizzes.student.wrong')) ?>
                            </span>
                            <span class="badge-nv" dir="ltr">
                                <?= (int) ($row['points_awarded'] ?? 0) ?> / <?= (int) ($row['points'] ?? 0) ?>
                            </span>
                        </div>
                        <p class="quiz-question-prompt"><?= nl2br(e((string) $row['prompt'])) ?></p>
                        <p class="quiz-review-answer">
                            <strong><?= e(__('quizzes.student.your_answer')) ?>:</strong>
                            <?= ($row['selected_labels'] ?? []) !== []
                                ? e(implode('، ', array_map('strval', (array) $row['selected_labels'])))
                                : e(__('quizzes.student.no_answer')) ?>
                        </p>
                        <?php if (empty($row['is_correct'])): ?>
                            <p class="quiz-review-answer">
                                <strong><?= e(__('quizzes.student.correct_answer')) ?>:</strong>
                                <?= e(implode('، ', array_map('strval', (array) ($row['correct_labels'] ?? [])))) ?>
                            </p>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </div>
</section>
