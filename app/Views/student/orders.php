<?php

declare(strict_types=1);

/** @var string $active */
/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{pending: int, review: int, paid: int, enrolled: int} $summary */
/** @var array{status: string} $query */

$hasItems = $items !== [];
$baseUrl  = url('student/orders');
$statuses = [
    ''                  => __('student.orders.filter_all'),
    'pending_payment'   => __('student.orders.status.pending_payment'),
    'payment_submitted' => __('student.orders.status.payment_submitted'),
    'under_review'      => __('student.orders.status.under_review'),
    'paid'              => __('student.orders.status.paid'),
    'rejected'          => __('student.orders.status.rejected'),
    'cancelled'         => __('student.orders.status.cancelled'),
];

$dateLabel = static function (?string $value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime($value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};

$pageUrl = static function (int $page) use ($baseUrl, $query): string {
    $params = [];

    if ($query['status'] !== '') {
        $params['status'] = $query['status'];
    }

    if ($page > 1) {
        $params['page'] = $page;
    }

    return $params === [] ? $baseUrl : $baseUrl . '?' . http_build_query($params);
};
?>
<section class="section student-page student-orders-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('student.orders.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('student.orders.title')) ?></h1>
                <p class="section-lead"><?= e(__('student.orders.lead')) ?></p>
            </div>
            <div class="student-hero-actions">
                <a class="btn btn-ghost" href="<?= e(url('courses')) ?>">
                    <?= icon('layers', 'btn-icon') ?><?= e(__('student.orders.browse')) ?>
                </a>
            </div>
        </header>

        <?php require __DIR__ . '/_nav.php'; ?>

        <div class="student-order-stats" aria-label="<?= e(__('student.orders.summary.label')) ?>">
            <div class="student-stat">
                <span class="student-stat-icon"><?= icon('clock') ?></span>
                <strong><?= (int) $summary['pending'] ?></strong>
                <span><?= e(__('student.orders.summary.pending')) ?></span>
            </div>
            <div class="student-stat">
                <span class="student-stat-icon"><?= icon('receipt') ?></span>
                <strong><?= (int) $summary['review'] ?></strong>
                <span><?= e(__('student.orders.summary.review')) ?></span>
            </div>
            <div class="student-stat">
                <span class="student-stat-icon"><?= icon('credit-card') ?></span>
                <strong><?= (int) $summary['paid'] ?></strong>
                <span><?= e(__('student.orders.summary.paid')) ?></span>
            </div>
            <div class="student-stat">
                <span class="student-stat-icon"><?= icon('layers') ?></span>
                <strong><?= (int) $summary['enrolled'] ?></strong>
                <span><?= e(__('student.orders.summary.enrolled')) ?></span>
            </div>
        </div>

        <?php if (!$hasItems && $query['status'] === ''): ?>
            <div class="student-empty">
                <span class="student-empty-icon"><?= icon('receipt') ?></span>
                <h2><?= e(__('student.orders.empty_title')) ?></h2>
                <p><?= e(__('student.orders.empty_lead')) ?></p>
                <div class="student-empty-actions">
                    <a class="btn btn-nv" href="<?= e(url('courses')) ?>">
                        <?= icon('layers', 'btn-icon') ?><?= e(__('student.orders.browse')) ?>
                    </a>
                </div>
            </div>
        <?php else: ?>
            <nav class="student-orders-filters" aria-label="<?= e(__('student.orders.filters_label')) ?>">
                <?php foreach ($statuses as $value => $label): ?>
                    <a class="student-orders-filter<?= $query['status'] === $value ? ' is-active' : '' ?>"
                       href="<?= e($value === '' ? $baseUrl : $baseUrl . '?status=' . rawurlencode($value)) ?>"
                       <?= $query['status'] === $value ? 'aria-current="page"' : '' ?>>
                        <?= e($label) ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if (!$hasItems): ?>
                <p class="student-muted"><?= e(__('student.orders.empty_title')) ?></p>
            <?php else: ?>
                <div class="student-orders-list" aria-label="<?= e(__('student.orders.list_label')) ?>">
                    <?php foreach ($items as $order): ?>
                        <?php
                        $statusKey  = (string) $order['status'];
                        $amountText = (string) $order['amount_display'];
                        $methodName = (string) $order['method_name'];
                        ?>
                        <article class="student-order-card status-<?= e($statusKey) ?>">
                            <div class="student-order-card-head">
                                <div class="student-order-card-id">
                                    <span class="student-order-number" dir="ltr" lang="en"><?= e((string) $order['number']) ?></span>
                                    <span class="badge-nv order-status-badge tone-<?= e($statusKey) ?>"><?= e((string) $order['status_label']) ?></span>
                                </div>
                                <time class="student-order-date" dir="ltr" datetime="<?= e(str_replace(' ', 'T', (string) $order['created_at'])) ?>">
                                    <?= e($dateLabel((string) $order['created_at'])) ?>
                                </time>
                            </div>

                            <h2 class="student-order-course">
                                <a href="<?= e((string) $order['course']['url']) ?>"><?= e((string) $order['course']['title']) ?></a>
                            </h2>

                            <dl class="student-order-meta">
                                <div>
                                    <dt><?= e(__('student.orders.amount')) ?></dt>
                                    <dd class="student-order-amount"><?= e($amountText) ?></dd>
                                </div>
                                <?php if ($methodName !== ''): ?>
                                    <div>
                                        <dt><?= e(__('student.orders.method')) ?></dt>
                                        <dd><?= e($methodName) ?></dd>
                                    </div>
                                <?php endif; ?>
                            </dl>

                            <div class="student-order-actions">
                                <a class="btn btn-nv btn-sm" href="<?= e((string) $order['url']) ?>">
                                    <?= icon('receipt', 'btn-icon') ?><?= e(__('student.orders.view')) ?>
                                </a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?php if ((int) $pagination['pages'] > 1): ?>
                    <nav class="student-orders-pagination" aria-label="<?= e(__('student.orders.pagination_label')) ?>">
                        <?php if ((int) $pagination['page'] > 1): ?>
                            <a class="btn btn-ghost btn-sm" href="<?= e($pageUrl((int) $pagination['page'] - 1)) ?>">
                                <?= e(__('student.orders.prev')) ?>
                            </a>
                        <?php endif; ?>
                        <span><?= e(__('student.orders.page', ['page' => (int) $pagination['page'], 'pages' => (int) $pagination['pages']])) ?></span>
                        <?php if ((int) $pagination['page'] < (int) $pagination['pages']): ?>
                            <a class="btn btn-ghost btn-sm" href="<?= e($pageUrl((int) $pagination['page'] + 1)) ?>">
                                <?= e(__('student.orders.next')) ?>
                            </a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
