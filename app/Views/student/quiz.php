<?php

declare(strict_types=1);

/** @var array<string, mixed> $quiz */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$quizId = (int) ($quiz['id'] ?? 0);
$attempts = (array) ($quiz['attempts'] ?? []);
$inProgress = $quiz['in_progress_attempt'] ?? null;
$attemptsLeft = (int) ($quiz['attempts_left'] ?? 0);
$fmtPercent = static fn ($value): string => $value === null ? '' : rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.') . '%';
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
?>
<section class="section student-page student-quizzes-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e((string) ($quiz['course_title_ar'] ?? '')) ?></span>
                <h1 class="section-title"><?= e((string) ($quiz['title_ar'] ?? '')) ?></h1>
                <p class="section-lead"><?= e(__('quizzes.student.details_lead')) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url('student/quizzes')) ?>">
                    <?= icon('arrow-left', 'btn-icon') ?><?= e(__('quizzes.student.back')) ?>
                </a>
            </div>
        </header>

        <?php $active = 'quizzes'; require __DIR__ . '/_nav.php'; ?>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <div class="quiz-detail-card">
            <?php if ((string) ($quiz['description'] ?? '') !== ''): ?>
                <p class="quiz-card-desc"><?= nl2br(e((string) $quiz['description'])) ?></p>
            <?php endif; ?>

            <ul class="quiz-meta-list">
                <li><?= e(__('quizzes.student.meta.questions', ['count' => (int) ($quiz['question_count'] ?? 0)])) ?></li>
                <li><?= e(__('quizzes.student.meta.score', ['score' => (int) ($quiz['max_score'] ?? 0)])) ?></li>
                <li><?= e(__('quizzes.student.meta.pass', ['percent' => (int) ($quiz['pass_percent'] ?? 0)])) ?></li>
                <li>
                    <?= $quiz['duration_minutes'] !== null
                        ? e(__('quizzes.student.meta.duration', ['minutes' => (int) $quiz['duration_minutes']]))
                        : e(__('quizzes.student.meta.no_duration')) ?>
                </li>
                <li><?= e(__('quizzes.student.meta.attempts', ['used' => (int) ($quiz['attempt_count'] ?? 0), 'max' => (int) ($quiz['max_attempts'] ?? 0)])) ?></li>
            </ul>

            <div class="quiz-card-actions">
                <?php if (is_array($inProgress)): ?>
                    <a class="btn btn-nv" href="<?= e(url('student/quizzes/' . $quizId . '/attempts/' . (int) $inProgress['id'])) ?>">
                        <?= icon('play', 'btn-icon') ?><?= e(__('quizzes.student.resume')) ?>
                    </a>
                <?php elseif ($attemptsLeft > 0 && (int) ($quiz['question_count'] ?? 0) > 0): ?>
                    <form method="post" action="<?= e(url('student/quizzes/' . $quizId . '/start')) ?>"
                          <?= $quiz['duration_minutes'] !== null ? 'data-confirm="' . e(__('quizzes.student.start_confirm', ['minutes' => (int) $quiz['duration_minutes']])) . '"' : '' ?>>
                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                        <button class="btn btn-nv" type="submit">
                            <?= icon('play', 'btn-icon') ?><?= e($attempts === [] ? __('quizzes.student.start') : __('quizzes.student.retake')) ?>
                        </button>
                    </form>
                <?php else: ?>
                    <span class="quiz-card-note"><?= e(__('quizzes.student.no_attempts_left')) ?></span>
                <?php endif; ?>
            </div>
        </div>

        <h2 class="section-title quiz-section-heading"><?= e(__('quizzes.student.history_title')) ?></h2>

        <?php if ($attempts === []): ?>
            <p class="course-feedback-empty"><?= e(__('quizzes.student.no_attempts')) ?></p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="nv-table quiz-attempt-table">
                    <caption class="visually-hidden"><?= e(__('quizzes.student.history_title')) ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('quizzes.student.columns.attempt')) ?></th>
                            <th scope="col"><?= e(__('quizzes.student.columns.status')) ?></th>
                            <th scope="col"><?= e(__('quizzes.student.columns.score')) ?></th>
                            <th scope="col"><?= e(__('quizzes.student.columns.percent')) ?></th>
                            <th scope="col"><?= e(__('quizzes.student.columns.submitted')) ?></th>
                            <th scope="col"><?= e(__('quizzes.student.columns.actions')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($attempts as $attempt): ?>
                            <?php $aid = (int) $attempt['id']; ?>
                            <tr>
                                <td><?= (int) $attempt['attempt_no'] ?></td>
                                <td>
                                    <?php if ($attempt['status'] === 'submitted'): ?>
                                        <span class="badge-nv <?= $attempt['passed'] ? 'ok' : 'fail' ?>">
                                            <?= e($attempt['passed'] ? __('quizzes.student.passed') : __('quizzes.student.failed')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge-nv warn"><?= e(__('quizzes.student.in_progress')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td dir="ltr"><?= (int) $attempt['score'] ?> / <?= (int) $attempt['max_score'] ?></td>
                                <td dir="ltr"><?= e($fmtPercent($attempt['percent'])) ?></td>
                                <td dir="ltr"><?= e($fmtDate($attempt['submitted_at']) ?: '—') ?></td>
                                <td>
                                    <?php if ($attempt['status'] === 'submitted'): ?>
                                        <a class="btn btn-ghost btn-sm" href="<?= e(url('student/quizzes/' . $quizId . '/attempts/' . $aid . '/result')) ?>">
                                            <?= e(__('quizzes.student.view_result')) ?>
                                        </a>
                                    <?php else: ?>
                                        <a class="btn btn-nv btn-sm" href="<?= e(url('student/quizzes/' . $quizId . '/attempts/' . $aid)) ?>">
                                            <?= e(__('quizzes.student.resume')) ?>
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
