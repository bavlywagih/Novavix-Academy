<?php

declare(strict_types=1);

/** @var array<string, mixed> $course */
/** @var array<int, array<string, mixed>> $reviews */
/** @var array{average: float, count: int, distribution: array<int, int>} $reviewSummary */
/** @var array<string, mixed>|null $ownReview */
/** @var bool $canReview */
/** @var array{page: int, pages: int, total: int} $reviewPagination */
/** @var array<string, mixed> $student */

$reviews         = $reviews ?? [];
$reviewSummary   = $reviewSummary ?? ['average' => 0.0, 'count' => 0, 'distribution' => []];
$reviewPagination = $reviewPagination ?? ['page' => 1, 'pages' => 0, 'total' => 0];
$ownReview       = $ownReview ?? null;
$canReview       = (bool) ($canReview ?? false);
$canReplyReviews = (bool) ($canReplyReviews ?? false);
$available       = \App\Services\Reviews::available();
$fmt = static fn ($date): string => $date !== null && $date !== ''
    ? date('d/m/Y', strtotime((string) $date))
    : '';
$stars = static function (float $average): string {
    $rounded = (int) round($average);

    return str_repeat('★', max(0, min(5, $rounded))) . str_repeat('☆', max(0, 5 - $rounded));
};
$pageUrl = static function (int $page) use ($course): string {
    return url('courses/' . (string) $course['slug']) . '?reviews_page=' . $page . '#reviews';
};
$total = (int) ($reviewPagination['total'] ?? 0);
?>
<section class="course-feedback" id="reviews" aria-labelledby="course-reviews-title">
    <header class="course-feedback-head">
        <div>
            <h2 id="course-reviews-title" class="section-title"><?= e(__('phase14.reviews.title')) ?></h2>
            <p class="section-lead"><?= e(__('phase14.reviews.lead')) ?></p>
        </div>
        <div class="review-summary">
            <span class="review-average" aria-hidden="true"><?= e($stars((float) $reviewSummary['average'])) ?></span>
            <strong><?= e(number_format((float) $reviewSummary['average'], 1)) ?></strong>
            <span><?= e(__('phase14.reviews.count', ['count' => (int) $reviewSummary['count']])) ?></span>
        </div>
    </header>

    <?php if (!$available): ?>
        <p class="course-feedback-empty"><?= e(__('phase14.common.unavailable')) ?></p>
    <?php else: ?>
        <?php if ((int) $reviewSummary['count'] > 0): ?>
            <div class="review-bars" aria-hidden="true">
                <?php for ($rating = 5; $rating >= 1; $rating--): ?>
                    <?php
                    $count = (int) ($reviewSummary['distribution'][$rating] ?? 0);
                    $pct   = (int) $reviewSummary['count'] > 0 ? (int) round($count * 100 / (int) $reviewSummary['count']) : 0;
                    ?>
                    <div class="review-bar-row">
                        <span><?= $rating ?>★</span>
                        <span class="review-bar"><span style="width: <?= e((string) $pct) ?>%"></span></span>
                        <span><?= e((string) $count) ?></span>
                    </div>
                <?php endfor; ?>
            </div>
        <?php endif; ?>

        <?php if ($reviews === []): ?>
            <p class="course-feedback-empty"><?= e(__('phase14.reviews.empty')) ?></p>
        <?php else: ?>
            <div class="review-list">
                <?php foreach ($reviews as $review): ?>
                    <?php
                    $name = trim((string) ($review['first_name'] ?? '') . ' ' . (string) ($review['last_name'] ?? ''));
                    $isOwn = $ownReview !== null && (int) $ownReview['id'] === (int) $review['id'];
                    ?>
                    <article class="review-card">
                        <header>
                            <span class="review-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($name !== '' ? $name : '?', 0, 1))) ?></span>
                            <div>
                                <strong><?= e($name) ?></strong>
                                <span class="review-stars" aria-label="<?= e(__('phase14.reviews.rating', ['rating' => (int) $review['rating']])) ?>">
                                    <?= e($stars((float) $review['rating'])) ?>
                                </span>
                            </div>
                            <time datetime="<?= e((string) $review['created_at']) ?>"><?= e($fmt($review['created_at'])) ?></time>
                        </header>
                        <?php if (trim((string) $review['body']) !== ''): ?>
                            <p><?= nl2br(e((string) $review['body'])) ?></p>
                        <?php endif; ?>
                        <?php
                        $reply = is_array($review['reply'] ?? null) ? $review['reply'] : null;
                        ?>
                        <?php if ($reply !== null): ?>
                            <div class="review-reply">
                                <header>
                                    <span class="review-reply-badge"><?= e((string) ($reply['author_role'] ?? '') === 'admin'
                                        ? __('phase21.reviews.reply_admin')
                                        : __('phase21.reviews.reply_instructor')) ?></span>
                                    <time datetime="<?= e((string) $reply['created_at']) ?>"><?= e($fmt($reply['created_at'])) ?></time>
                                </header>
                                <p><?= nl2br(e((string) $reply['body'])) ?></p>
                            </div>
                        <?php endif; ?>
                        <?php if ($canReplyReviews): ?>
                            <form class="review-reply-form" method="post"
                                  action="<?= e(url('reviews/' . (int) $review['id'] . '/reply')) ?>"
                                  data-guard-submit>
                                <?= csrf_field() ?>
                                <input type="hidden" name="slug" value="<?= e((string) $course['slug']) ?>">
                                <label class="form-label" for="reply-<?= (int) $review['id'] ?>">
                                    <?= e($reply !== null ? __('phase21.reviews.reply_edit') : __('phase21.reviews.reply_write')) ?>
                                </label>
                                <textarea class="form-control form-control-sm" id="reply-<?= (int) $review['id'] ?>"
                                          name="body" rows="2" maxlength="1000" required
                                          placeholder="<?= e(__('phase21.reviews.reply_placeholder')) ?>"><?= e((string) ($reply['body'] ?? '')) ?></textarea>
                                <div class="review-reply-actions">
                                    <button class="btn btn-ghost btn-sm" type="submit">
                                        <?= e($reply !== null ? __('phase21.reviews.reply_update') : __('phase21.reviews.reply_save')) ?>
                                    </button>
                                    <?php if ($reply !== null): ?>
                                        <button class="btn btn-ghost btn-sm is-danger" type="submit" form="review-reply-delete-<?= (int) $review['id'] ?>">
                                            <?= e(__('phase21.reviews.reply_delete')) ?>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </form>
                            <?php if ($reply !== null): ?>
                                <form id="review-reply-delete-<?= (int) $review['id'] ?>" method="post" class="review-reply-delete"
                                      action="<?= e(url('reviews/' . (int) $review['id'] . '/reply/delete')) ?>"
                                      data-confirm="<?= e(__('phase21.reviews.reply_delete_confirm')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="slug" value="<?= e((string) $course['slug']) ?>">
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if (!$isOwn && (bool) ($student['authenticated'] ?? false)): ?>
                            <details class="review-report">
                                <summary><?= e(__('phase14.reviews.report')) ?></summary>
                                <form method="post" action="<?= e(url('reviews/' . (int) $review['id'] . '/report')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="slug" value="<?= e((string) $course['slug']) ?>">
                                    <label class="visually-hidden" for="report-<?= (int) $review['id'] ?>"><?= e(__('phase14.reviews.report_reason')) ?></label>
                                    <input class="form-control form-control-sm" id="report-<?= (int) $review['id'] ?>" name="reason" maxlength="300" required placeholder="<?= e(__('phase14.reviews.report_reason')) ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit"><?= e(__('phase14.reviews.report_send')) ?></button>
                                </form>
                            </details>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ((int) $reviewPagination['pages'] > 1): ?>
            <nav class="feedback-pagination" aria-label="<?= e(__('phase14.reviews.pagination')) ?>">
                <?php if ((int) $reviewPagination['page'] > 1): ?>
                    <a class="student-page-link" href="<?= e($pageUrl((int) $reviewPagination['page'] - 1)) ?>" rel="prev"><?= icon('chevron-right') ?><span class="visually-hidden"><?= e(__('phase14.common.previous')) ?></span></a>
                <?php endif; ?>
                <span><?= e(__('phase14.common.page_of', ['page' => (int) $reviewPagination['page'], 'pages' => (int) $reviewPagination['pages']])) ?></span>
                <?php if ((int) $reviewPagination['page'] < (int) $reviewPagination['pages']): ?>
                    <a class="student-page-link" href="<?= e($pageUrl((int) $reviewPagination['page'] + 1)) ?>" rel="next"><?= icon('chevron-left') ?><span class="visually-hidden"><?= e(__('phase14.common.next')) ?></span></a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>

        <?php if ($canReview): ?>
            <form class="feedback-form" method="post" action="<?= e(url('courses/' . (string) $course['slug'] . '/reviews')) ?>">
                <?= csrf_field() ?>
                <h3><?= e($ownReview !== null ? __('phase14.reviews.edit_title') : __('phase14.reviews.write_title')) ?></h3>
                <div class="rating-input" role="radiogroup" aria-label="<?= e(__('phase14.reviews.rating_label')) ?>">
                    <?php for ($rating = 5; $rating >= 1; $rating--): ?>
                        <label class="rating-option">
                            <input type="radio" name="rating" value="<?= $rating ?>" <?= (int) ($ownReview['rating'] ?? 0) === $rating ? 'checked' : '' ?> required>
                            <span aria-hidden="true">★</span>
                            <span class="visually-hidden"><?= e(__('phase14.reviews.rating', ['rating' => $rating])) ?></span>
                        </label>
                    <?php endfor; ?>
                </div>
                <label class="form-label" for="review-body"><?= e(__('phase14.reviews.body')) ?></label>
                <textarea class="form-control" id="review-body" name="body" rows="4" maxlength="2000" placeholder="<?= e(__('phase14.reviews.body_placeholder')) ?>"><?= e((string) ($ownReview['body'] ?? '')) ?></textarea>
                <div class="feedback-form-actions">
                    <button class="btn btn-nv" type="submit"><?= e($ownReview !== null ? __('phase14.reviews.update') : __('phase14.reviews.submit')) ?></button>
                    <?php if ($ownReview !== null): ?>
                        <span class="form-hint"><?= e(__('phase14.reviews.own_note')) ?></span>
                    <?php endif; ?>
                </div>
            </form>
            <?php if ($ownReview !== null): ?>
                <form method="post" action="<?= e(url('reviews/' . (int) $ownReview['id'] . '/delete')) ?>" class="review-delete-form" data-confirm="<?= e(__('phase14.reviews.delete_confirm')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="slug" value="<?= e((string) $course['slug']) ?>">
                    <button class="btn btn-ghost btn-sm" type="submit"><?= icon('trash', 'btn-icon') ?><?= e(__('phase14.reviews.delete')) ?></button>
                </form>
            <?php endif; ?>
        <?php elseif ((bool) ($student['authenticated'] ?? false)): ?>
            <p class="course-feedback-empty"><?= e(__('phase14.reviews.enrolled_only')) ?></p>
        <?php else: ?>
            <p class="course-feedback-empty"><?= e(__('phase14.reviews.sign_in')) ?></p>
        <?php endif; ?>
    <?php endif; ?>
</section>
