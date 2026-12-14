<?php

declare(strict_types=1);

/** @var array<string, mixed> $quiz */
/** @var array<int, array<string, mixed>> $attempts */
/** @var array<string, mixed> $summary */
/** @var string $area */
/** @var string $base */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$isAdmin = $area === 'admin';
$quizId = (int) ($quiz['id'] ?? 0);
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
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
                <h1 class="section-title"><?= e(__('quizzes.admin.results_for', ['title' => (string) ($quiz['title_ar'] ?? '')])) ?></h1>
                <p class="section-lead"><?= e(__('quizzes.admin.results_lead')) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url($base . '/' . $quizId)) ?>">
                    <?= icon('arrow-left', 'btn-icon') ?><?= e(__('quizzes.admin.back_quiz')) ?>
                </a>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <div class="quiz-stat-grid">
            <div class="quiz-stat"><span><?= e(__('quizzes.admin.stats.total_attempts')) ?></span><strong><?= (int) ($summary['total'] ?? 0) ?></strong></div>
            <div class="quiz-stat"><span><?= e(__('quizzes.admin.stats.submitted')) ?></span><strong><?= (int) ($summary['submitted'] ?? 0) ?></strong></div>
            <div class="quiz-stat"><span><?= e(__('quizzes.admin.stats.passed')) ?></span><strong><?= (int) ($summary['passed'] ?? 0) ?></strong></div>
            <div class="quiz-stat">
                <span><?= e(__('quizzes.admin.stats.avg')) ?></span>
                <strong dir="ltr"><?= ($summary['avg_percent'] ?? null) !== null ? e((string) $summary['avg_percent']) . '%' : '—' ?></strong>
            </div>
            <div class="quiz-stat"><span><?= e(__('quizzes.admin.form.pass_percent')) ?></span><strong dir="ltr"><?= (int) ($quiz['pass_percent'] ?? 0) ?>%</strong></div>
        </div>

        <?php if ($attempts === []): ?>
            <p class="course-feedback-empty"><?= e(__('quizzes.admin.no_attempts')) ?></p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="nv-table quiz-results-table">
                    <caption class="visually-hidden"><?= e(__('quizzes.admin.results_caption')) ?></caption>
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('quizzes.admin.columns.student')) ?></th>
                            <th scope="col"><?= e(__('quizzes.admin.columns.attempt')) ?></th>
                            <th scope="col"><?= e(__('quizzes.admin.columns.score')) ?></th>
                            <th scope="col"><?= e(__('quizzes.admin.columns.percent')) ?></th>
                            <th scope="col"><?= e(__('quizzes.admin.columns.result')) ?></th>
                            <th scope="col"><?= e(__('quizzes.admin.columns.submitted')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($attempts as $attempt): ?>
                            <tr>
                                <td>
                                    <strong><?= e((string) $attempt['student_name']) ?></strong><br>
                                    <small dir="ltr"><?= e((string) $attempt['email']) ?></small>
                                </td>
                                <td>
                                    <?= (int) $attempt['attempt_no'] ?>
                                    <span class="badge-nv <?= (string) $attempt['status'] === 'submitted' ? 'ok' : 'warn' ?>">
                                        <?= e((string) $attempt['status'] === 'submitted' ? __('quizzes.admin.status_submitted') : __('quizzes.admin.status_in_progress')) ?>
                                    </span>
                                </td>
                                <td dir="ltr"><?= (int) $attempt['score'] ?> / <?= (int) $attempt['max_score'] ?></td>
                                <td dir="ltr"><?= e(rtrim(rtrim(number_format((float) $attempt['percent'], 1, '.', ''), '0'), '.')) ?>%</td>
                                <td>
                                    <?php if ($attempt['passed'] === null): ?>
                                        <span class="badge-nv warn">—</span>
                                    <?php elseif ($attempt['passed']): ?>
                                        <span class="badge-nv ok"><?= e(__('quizzes.student.passed')) ?></span>
                                    <?php else: ?>
                                        <span class="badge-nv fail"><?= e(__('quizzes.student.failed')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td dir="ltr"><?= e($fmtDate($attempt['submitted_at']) ?: '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
