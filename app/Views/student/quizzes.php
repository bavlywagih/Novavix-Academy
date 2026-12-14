<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var bool $supported */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$fmtPercent = static fn ($value): string => $value === null ? '' : rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.') . '%';
?>
<section class="section student-page student-quizzes-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('quizzes.student.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('quizzes.student.title')) ?></h1>
                <p class="section-lead"><?= e(__('quizzes.student.lead')) ?></p>
            </div>
        </header>

        <?php $active = 'quizzes'; require __DIR__ . '/_nav.php'; ?>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <?php if (!$supported): ?>
            <div class="course-feedback-empty"><p><?= e(__('quizzes.student.unavailable')) ?></p></div>
        <?php elseif ($items === []): ?>
            <div class="course-feedback-empty"><p><?= e(__('quizzes.student.empty')) ?></p></div>
        <?php else: ?>
            <div class="quiz-card-list">
                <?php foreach ($items as $item): ?>
                    <?php
                    $quizId = (int) $item['id'];
                    $attempts = (array) ($item['attempts'] ?? []);
                    $inProgress = $item['in_progress_attempt'] ?? null;
                    $attemptsLeft = (int) ($item['attempts_left'] ?? 0);
                    $best = $item['best_percent'] ?? null;
                    ?>
                    <article class="quiz-card" id="quiz-<?= $quizId ?>">
                        <header class="quiz-card-head">
                            <div>
                                <span class="eyebrow"><?= e((string) $item['course_title_ar']) ?></span>
                                <h2 class="quiz-card-title">
                                    <a href="<?= e(url('student/quizzes/' . $quizId)) ?>"><?= e((string) $item['title_ar']) ?></a>
                                </h2>
                            </div>
                            <?php if ($best !== null): ?>
                                <div class="quiz-card-best">
                                    <strong dir="ltr"><?= e($fmtPercent($best)) ?></strong>
                                    <span><?= e(__('quizzes.student.best_result')) ?></span>
                                </div>
                            <?php endif; ?>
                        </header>

                        <?php if ((string) $item['description'] !== ''): ?>
                            <p class="quiz-card-desc"><?= nl2br(e((string) $item['description'])) ?></p>
                        <?php endif; ?>

                        <ul class="quiz-meta-list">
                            <li><?= e(__('quizzes.student.meta.questions', ['count' => (int) $item['question_count']])) ?></li>
                            <li><?= e(__('quizzes.student.meta.score', ['score' => (int) $item['max_score']])) ?></li>
                            <li><?= e(__('quizzes.student.meta.pass', ['percent' => (int) $item['pass_percent']])) ?></li>
                            <li>
                                <?= $item['duration_minutes'] !== null
                                    ? e(__('quizzes.student.meta.duration', ['minutes' => (int) $item['duration_minutes']]))
                                    : e(__('quizzes.student.meta.no_duration')) ?>
                            </li>
                            <li><?= e(__('quizzes.student.meta.attempts', ['used' => (int) $item['attempt_count'], 'max' => (int) $item['max_attempts']])) ?></li>
                        </ul>

                        <?php if ($attempts !== []): ?>
                            <ul class="quiz-attempt-history">
                                <?php foreach ($attempts as $attempt): ?>
                                    <?php $aid = (int) $attempt['id']; ?>
                                    <li>
                                        <span><?= e(__('quizzes.student.attempt_no', ['number' => (int) $attempt['attempt_no']])) ?></span>
                                        <?php if ($attempt['status'] === 'submitted'): ?>
                                            <span dir="ltr"><?= (int) $attempt['score'] ?> / <?= (int) $attempt['max_score'] ?> (<?= e($fmtPercent($attempt['percent'])) ?>)</span>
                                            <span class="badge-nv <?= $attempt['passed'] ? 'ok' : 'fail' ?>">
                                                <?= e($attempt['passed'] ? __('quizzes.student.passed') : __('quizzes.student.failed')) ?>
                                            </span>
                                            <a class="btn btn-ghost btn-sm" href="<?= e(url('student/quizzes/' . $quizId . '/attempts/' . $aid . '/result')) ?>">
                                                <?= e(__('quizzes.student.view_result')) ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="badge-nv warn"><?= e(__('quizzes.student.in_progress')) ?></span>
                                            <a class="btn btn-ghost btn-sm" href="<?= e(url('student/quizzes/' . $quizId . '/attempts/' . $aid)) ?>">
                                                <?= e(__('quizzes.student.resume')) ?>
                                            </a>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>

                        <div class="quiz-card-actions">
                            <a class="btn btn-ghost" href="<?= e(url('student/quizzes/' . $quizId)) ?>">
                                <?= e(__('quizzes.student.details')) ?>
                            </a>
                            <?php if (is_array($inProgress)): ?>
                                <a class="btn btn-nv" href="<?= e(url('student/quizzes/' . $quizId . '/attempts/' . (int) $inProgress['id'])) ?>">
                                    <?= icon('play', 'btn-icon') ?><?= e(__('quizzes.student.resume')) ?>
                                </a>
                            <?php elseif ($attemptsLeft > 0 && (int) $item['question_count'] > 0): ?>
                                <form method="post" action="<?= e(url('student/quizzes/' . $quizId . '/start')) ?>">
                                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                                    <button class="btn btn-nv" type="submit">
                                        <?= icon('play', 'btn-icon') ?><?= e($attempts === [] ? __('quizzes.student.start') : __('quizzes.student.retake')) ?>
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="quiz-card-note"><?= e(__('quizzes.student.no_attempts_left')) ?></span>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
