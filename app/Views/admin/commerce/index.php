<?php

declare(strict_types=1);

/** @var array<string, mixed> $summary */
/** @var array<int, array<string, mixed>> $best */
/** @var array<int, array<string, mixed>> $recent */
/** @var array<int, array<string, mixed>> $methods */
/** @var array{q: string, status: string, method: string} $filters */
/** @var array<int, array{value: string, label: string}> $statuses */
/** @var bool $couponsAvailable */

$dateLabel = static function (?string $value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime($value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
?>
<section class="account-page admin-commerce-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'commerce';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.commerce.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.commerce.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.commerce.lead')) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-nv" href="<?= e(url('admin/orders')) ?>">
                    <?= icon('credit-card', 'btn-icon') ?><?= e(__('admin.commerce.review_orders')) ?>
                </a>
                <?php if ($couponsAvailable): ?>
                    <a class="btn btn-ghost" href="<?= e(url('admin/coupons')) ?>">
                        <?= icon('award', 'btn-icon') ?><?= e(__('admin.commerce.manage_coupons')) ?>
                    </a>
                <?php endif; ?>
            </div>
        </header>

        <div class="admin-order-stats" aria-label="<?= e(__('admin.commerce.totals_label')) ?>">
            <div class="admin-order-stat is-money">
                <span><?= e(__('admin.commerce.stats.revenue')) ?></span>
                <strong data-summary="revenue"><?= e((string) ($summary['revenue_display'] ?? '')) ?></strong>
            </div>
            <div class="admin-order-stat">
                <span><?= e(__('admin.commerce.stats.total')) ?></span>
                <strong><?= (int) ($summary['total'] ?? 0) ?></strong>
            </div>
            <div class="admin-order-stat tone-paid">
                <span><?= e(__('admin.commerce.stats.paid')) ?></span>
                <strong><?= (int) ($summary['paid'] ?? 0) ?></strong>
            </div>
            <div class="admin-order-stat tone-pending_payment">
                <span><?= e(__('admin.commerce.stats.pending')) ?></span>
                <strong><?= (int) ($summary['pending'] ?? 0) ?></strong>
            </div>
            <div class="admin-order-stat tone-rejected">
                <span><?= e(__('admin.commerce.stats.rejected')) ?></span>
                <strong><?= (int) ($summary['rejected'] ?? 0) ?></strong>
            </div>
            <div class="admin-order-stat">
                <span><?= e(__('admin.commerce.stats.paid_enrollments')) ?></span>
                <strong><?= (int) ($summary['paid_enrollments'] ?? 0) ?></strong>
            </div>
            <div class="admin-order-stat is-money">
                <span><?= e(__('admin.commerce.stats.pending_amount')) ?></span>
                <strong><?= e((string) ($summary['pending_display'] ?? '')) ?></strong>
            </div>
        </div>

        <p class="checkout-note admin-commerce-note">
            <?= icon('shield') ?> <?= e(__('admin.commerce.revenue_note')) ?>
        </p>

        <div class="admin-commerce-grid">
            <section class="admin-commerce-panel" aria-labelledby="commerce-best-title">
                <h2 class="section-title checkout-section-title" id="commerce-best-title">
                    <?= e(__('admin.commerce.best_title')) ?>
                </h2>

                <?php if ($best === []): ?>
                    <div class="admin-state admin-state-empty">
                        <?= icon('layers', 'admin-state-icon') ?>
                        <strong><?= e(__('admin.commerce.best_empty_title')) ?></strong>
                        <p><?= e(__('admin.commerce.best_empty_lead')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table">
                            <caption class="visually-hidden"><?= e(__('admin.commerce.best_caption')) ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('admin.commerce.columns.course')) ?></th>
                                    <th scope="col"><?= e(__('admin.commerce.columns.paid_orders')) ?></th>
                                    <th scope="col"><?= e(__('admin.commerce.columns.revenue')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($best as $course): ?>
                                    <tr>
                                        <td data-label="<?= e(__('admin.commerce.columns.course')) ?>">
                                            <a href="<?= e(url('courses/' . (string) $course['slug'])) ?>" target="_blank" rel="noopener">
                                                <?= e((string) $course['title']) ?>
                                            </a>
                                        </td>
                                        <td data-label="<?= e(__('admin.commerce.columns.paid_orders')) ?>">
                                            <?= (int) $course['paid_orders'] ?>
                                        </td>
                                        <td data-label="<?= e(__('admin.commerce.columns.revenue')) ?>" dir="ltr">
                                            <?= e((string) $course['revenue_display']) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="admin-commerce-panel" aria-labelledby="commerce-recent-title">
                <h2 class="section-title checkout-section-title" id="commerce-recent-title">
                    <?= e(__('admin.commerce.recent_title')) ?>
                </h2>

                <form class="admin-filters admin-commerce-filters" method="get"
                      action="<?= e(url('admin/commerce')) ?>" role="search"
                      aria-label="<?= e(__('admin.commerce.filters_label')) ?>">
                    <div class="field-nv admin-filter-search">
                        <label for="commerce-q"><?= e(__('admin.commerce.filters.search')) ?></label>
                        <input type="search" id="commerce-q" name="q"
                               value="<?= e($filters['q']) ?>" maxlength="100"
                               autocomplete="off" spellcheck="false"
                               placeholder="<?= e(__('admin.commerce.filters.search_placeholder')) ?>">
                    </div>
                    <div class="field-nv">
                        <label for="commerce-status"><?= e(__('admin.commerce.filters.status')) ?></label>
                        <select id="commerce-status" name="status">
                            <option value=""><?= e(__('admin.commerce.filters.all_statuses')) ?></option>
                            <?php foreach ($statuses as $status): ?>
                                <option value="<?= e($status['value']) ?>"<?= $filters['status'] === $status['value'] ? ' selected' : '' ?>>
                                    <?= e($status['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field-nv">
                        <label for="commerce-method"><?= e(__('admin.commerce.filters.method')) ?></label>
                        <select id="commerce-method" name="method">
                            <option value=""><?= e(__('admin.commerce.filters.all_methods')) ?></option>
                            <?php foreach ($methods as $method): ?>
                                <option value="<?= (int) $method['id'] ?>"<?= $filters['method'] === (string) $method['id'] ? ' selected' : '' ?>>
                                    <?= e((string) $method['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="admin-filter-actions">
                        <button class="btn btn-nv" type="submit"><?= e(__('admin.commerce.filters.apply')) ?></button>
                        <a class="btn btn-ghost" href="<?= e(url('admin/commerce')) ?>">
                            <?= e(__('admin.commerce.filters.clear')) ?>
                        </a>
                    </div>
                </form>

                <?php if ($recent === []): ?>
                    <div class="admin-state admin-state-empty">
                        <?= icon('credit-card', 'admin-state-icon') ?>
                        <strong><?= e(__('admin.commerce.recent_empty_title')) ?></strong>
                        <p><?= e(__('admin.commerce.recent_empty_lead')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table admin-orders-table">
                            <caption class="visually-hidden"><?= e(__('admin.commerce.recent_caption')) ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('admin.commerce.columns.number')) ?></th>
                                    <th scope="col"><?= e(__('admin.commerce.columns.student')) ?></th>
                                    <th scope="col"><?= e(__('admin.commerce.columns.course')) ?></th>
                                    <th scope="col"><?= e(__('admin.commerce.columns.amount')) ?></th>
                                    <th scope="col"><?= e(__('admin.commerce.columns.status')) ?></th>
                                    <th scope="col"><?= e(__('admin.commerce.columns.created')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent as $order): ?>
                                    <tr>
                                        <td data-label="<?= e(__('admin.commerce.columns.number')) ?>">
                                            <a href="<?= e((string) $order['url']) ?>" dir="ltr">
                                                <?= e((string) $order['number']) ?>
                                            </a>
                                        </td>
                                        <td data-label="<?= e(__('admin.commerce.columns.student')) ?>">
                                            <span><?= e((string) $order['student_name']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.commerce.columns.course')) ?>">
                                            <?= e((string) $order['course_title']) ?>
                                        </td>
                                        <td data-label="<?= e(__('admin.commerce.columns.amount')) ?>" dir="ltr">
                                            <?= e((string) $order['amount_display']) ?>
                                        </td>
                                        <td data-label="<?= e(__('admin.commerce.columns.status')) ?>">
                                            <span class="badge-nv order-status-badge tone-<?= e((string) $order['status']) ?>">
                                                <?= e((string) $order['status_label']) ?>
                                            </span>
                                        </td>
                                        <td data-label="<?= e(__('admin.commerce.columns.created')) ?>" dir="ltr">
                                            <?= e($dateLabel((string) $order['created_at'])) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </div>
</section>
