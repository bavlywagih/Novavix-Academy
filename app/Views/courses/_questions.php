<?php

declare(strict_types=1);

/** @var array<string, mixed> $course */
/** @var array<int, array<string, mixed>> $questions */
/** @var array{page: int, pages: int, total: int} $questionPagination */
/** @var string $questionQuery */
/** @var bool $canAsk */
/** @var bool $canAnswer */
/** @var array<string, mixed> $student */

$questions           = $questions ?? [];
$questionPagination  = $questionPagination ?? ['page' => 1, 'pages' => 0, 'total' => 0];
$questionQuery       = (string) ($questionQuery ?? '');
$canAsk              = (bool) ($canAsk ?? false);
$canAnswer           = (bool) ($canAnswer ?? false);
$available           = \App\Services\Questions::available();
$fmt = static fn ($date): string => $date !== null && $date !== ''
    ? date('d/m/Y', strtotime((string) $date))
    : '';
$pageUrl = static function (int $page) use ($course, $questionQuery): string {
    $query = ['qa_page' => $page];

    if ($questionQuery !== '') {
        $query['qa_q'] = $questionQuery;
    }

    return url('courses/' . (string) $course['slug']) . '?' . http_build_query($query) . '#questions';
};
?>
<section class="course-feedback" id="questions" aria-labelledby="course-questions-title">
    <header class="course-feedback-head">
        <div>
            <h2 id="course-questions-title" class="section-title"><?= e(__('phase14.questions.title')) ?></h2>
            <p class="section-lead"><?= e(__('phase14.questions.lead')) ?></p>
        </div>
        <form class="feedback-search" method="get" action="<?= e(url('courses/' . (string) $course['slug'])) ?>#questions" role="search">
            <label class="visually-hidden" for="qa-search"><?= e(__('phase14.questions.search')) ?></label>
            <input class="form-control form-control-sm" id="qa-search" type="search" name="qa_q" value="<?= e($questionQuery) ?>" maxlength="80" placeholder="<?= e(__('phase14.questions.search')) ?>">
            <button class="btn btn-ghost btn-sm" type="submit"><?= icon('search', 'btn-icon') ?><span class="visually-hidden"><?= e(__('phase14.questions.search')) ?></span></button>
        </form>
    </header>

    <?php if (!$available): ?>
        <p class="course-feedback-empty"><?= e(__('phase14.common.unavailable')) ?></p>
    <?php else: ?>
        <?php if ($canAsk): ?>
            <form class="feedback-form feedback-form-compact" method="post" action="<?= e(url('courses/' . (string) $course['slug'] . '/questions')) ?>">
                <?= csrf_field() ?>
                <h3><?= e(__('phase14.questions.ask_title')) ?></h3>
                <label class="form-label" for="question-body"><?= e(__('phase14.questions.body')) ?></label>
                <textarea class="form-control" id="question-body" name="body" rows="3" minlength="5" maxlength="2000" required placeholder="<?= e(__('phase14.questions.body_placeholder')) ?>"></textarea>
                <div class="feedback-form-actions">
                    <button class="btn btn-nv" type="submit"><?= e(__('phase14.questions.ask')) ?></button>
                    <span class="form-hint"><?= e(__('phase14.questions.ask_note')) ?></span>
                </div>
            </form>
        <?php elseif ((bool) ($student['authenticated'] ?? false)): ?>
            <p class="course-feedback-empty"><?= e(__('phase14.questions.enrolled_only')) ?></p>
        <?php else: ?>
            <p class="course-feedback-empty"><?= e(__('phase14.questions.sign_in')) ?></p>
        <?php endif; ?>

        <?php if ($questions === []): ?>
            <p class="course-feedback-empty"><?= e(__('phase14.questions.empty')) ?></p>
        <?php else: ?>
            <div class="question-list">
                <?php foreach ($questions as $question): ?>
                    <?php
                    $asker = trim((string) ($question['first_name'] ?? '') . ' ' . (string) ($question['last_name'] ?? ''));
                    $lesson = locale() === 'ar'
                        ? (string) ($question['lesson_title_ar'] ?? '')
                        : ((string) ($question['lesson_title_en'] ?? '') !== ''
                            ? (string) $question['lesson_title_en']
                            : (string) ($question['lesson_title_ar'] ?? ''));
                    $answered = (string) $question['status'] === 'answered';
                    ?>
                    <article class="question-card<?= $answered ? ' is-answered' : '' ?>">
                        <header>
                            <strong><?= e($asker) ?></strong>
                            <time datetime="<?= e((string) $question['created_at']) ?>"><?= e($fmt($question['created_at'])) ?></time>
                            <?php if ($lesson !== ''): ?>
                                <span class="badge-nv"><?= icon('play', 'badge-icon') ?><?= e($lesson) ?></span>
                            <?php endif; ?>
                            <span class="badge-nv <?= $answered ? 'ok' : 'warn' ?>">
                                <?= e($answered ? __('phase14.questions.status_answered') : __('phase14.questions.status_open')) ?>
                            </span>
                        </header>
                        <p class="question-body"><?= nl2br(e((string) $question['body'])) ?></p>

                        <?php if ($question['answers'] !== []): ?>
                            <div class="answer-list">
                                <?php foreach ($question['answers'] as $answer): ?>
                                    <?php
                                    $answerer = trim((string) ($answer['first_name'] ?? '') . ' ' . (string) ($answer['last_name'] ?? ''));
                                    $isStaff = in_array((string) ($answer['role_name'] ?? ''), ['instructor', 'admin', 'super_admin'], true);
                                    ?>
                                    <div class="answer-card">
                                        <header>
                                            <strong><?= e($answerer) ?></strong>
                                            <?php if ($isStaff): ?>
                                                <span class="badge-nv ok"><?= e(__('phase14.questions.instructor')) ?></span>
                                            <?php endif; ?>
                                            <time datetime="<?= e((string) $answer['created_at']) ?>"><?= e($fmt($answer['created_at'])) ?></time>
                                        </header>
                                        <p><?= nl2br(e((string) $answer['body'])) ?></p>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($canAnswer): ?>
                            <form class="feedback-form feedback-form-compact" method="post" action="<?= e(url('questions/' . (int) $question['id'] . '/answer')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="slug" value="<?= e((string) $course['slug']) ?>">
                                <label class="form-label" for="answer-<?= (int) $question['id'] ?>"><?= e(__('phase14.questions.answer_label')) ?></label>
                                <textarea class="form-control" id="answer-<?= (int) $question['id'] ?>" name="body" rows="2" minlength="5" maxlength="2000" required></textarea>
                                <button class="btn btn-nv btn-sm" type="submit"><?= e(__('phase14.questions.answer')) ?></button>
                            </form>
                        <?php endif; ?>

                        <?php if ((bool) ($question['can_delete'] ?? false)): ?>
                            <form method="post" action="<?= e(url('questions/' . (int) $question['id'] . '/delete')) ?>" data-confirm="<?= e(__('phase14.questions.delete_confirm')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="slug" value="<?= e((string) $course['slug']) ?>">
                                <button class="btn btn-ghost btn-sm" type="submit"><?= icon('trash', 'btn-icon') ?><?= e(__('phase14.questions.delete')) ?></button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ((int) $questionPagination['pages'] > 1): ?>
            <nav class="feedback-pagination" aria-label="<?= e(__('phase14.questions.pagination')) ?>">
                <?php if ((int) $questionPagination['page'] > 1): ?>
                    <a class="student-page-link" href="<?= e($pageUrl((int) $questionPagination['page'] - 1)) ?>" rel="prev"><?= icon('chevron-right') ?><span class="visually-hidden"><?= e(__('phase14.common.previous')) ?></span></a>
                <?php endif; ?>
                <span><?= e(__('phase14.common.page_of', ['page' => (int) $questionPagination['page'], 'pages' => (int) $questionPagination['pages']])) ?></span>
                <?php if ((int) $questionPagination['page'] < (int) $questionPagination['pages']): ?>
                    <a class="student-page-link" href="<?= e($pageUrl((int) $questionPagination['page'] + 1)) ?>" rel="next"><?= icon('chevron-left') ?><span class="visually-hidden"><?= e(__('phase14.common.next')) ?></span></a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
