<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, status: string, method: string, sort: string, page: int} $query */
/** @var array<string, mixed> $summary */
/** @var array<int, array{value: string, label: string}> $statuses */
/** @var array<int, array<string, mixed>> $methods */
/** @var bool $canReview */

$hasRows  = $items !== [];
$baseUrl  = url('admin/orders');

$dateLabel = static function (?string $value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime($value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};

$reviewable  = ['payment_submitted', 'under_review'];
$cancellable = ['pending_payment', 'payment_submitted', 'under_review', 'rejected'];

$statusOptions = [
    ''                  => __('admin.orders.filters.all_statuses'),
    'pending_payment'   => __('admin.orders.status.pending_payment'),
    'payment_submitted' => __('admin.orders.status.payment_submitted'),
    'under_review'      => __('admin.orders.status.under_review'),
    'paid'              => __('admin.orders.status.paid'),
    'rejected'          => __('admin.orders.status.rejected'),
    'cancelled'         => __('admin.orders.status.cancelled'),
    'refunded'          => __('admin.orders.status.refunded'),
];
?>
<section class="account-page admin-orders-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'orders';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.orders.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.orders.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.orders.lead')) ?></p>
            </div>
            <div class="account-actions">
                <?php if (\App\Services\Auth::check() && \App\Services\Auth::can('settings.manage')): ?>
                    <a class="btn btn-ghost" href="<?= e(url('admin/payment-methods')) ?>">
                        <?= icon('wallet', 'btn-icon') ?><?= e(__('admin.nav.payment_methods')) ?>
                    </a>
                <?php endif; ?>
            </div>
        </header>

        <div class="admin-orders"
             id="admin-orders"
             data-endpoint="<?= e(url('admin/orders/data')) ?>"
             data-detail-base="<?= e($baseUrl) ?>"
             data-action-base="<?= e($baseUrl) ?>"
             data-can-review="<?= $canReview ? '1' : '0' ?>"
             data-label-loading="<?= e(__('admin.orders.loading')) ?>"
             data-label-summary="<?= e(__('admin.orders.summary', ['from' => ':from', 'to' => ':to', 'total' => ':total'])) ?>"
             data-label-summary-empty="<?= e(__('admin.orders.summary_empty')) ?>"
             data-label-error="<?= e(__('admin.orders.error_lead')) ?>"
             data-label-page="<?= e(__('admin.orders.pagination.page', ['page' => ':page', 'pages' => ':pages'])) ?>"
             data-label-not-provided="<?= e(__('admin.orders.not_provided')) ?>"
             data-label-details-loading="<?= e(__('admin.orders.details.loading')) ?>"
             data-label-no-proofs="<?= e(__('admin.orders.details.no_proofs')) ?>"
             data-label-no-events="<?= e(__('admin.orders.details.no_events')) ?>"
             data-label-view-proof="<?= e(__('admin.orders.details.view_proof')) ?>"
             data-label-enrollment-active="<?= e(__('admin.orders.details.enrollment_active')) ?>"
             data-label-enrollment-completed="<?= e(__('admin.orders.details.enrollment_completed')) ?>"
             data-label-enrollment-none="<?= e(__('admin.orders.details.enrollment_none')) ?>"
             data-label-provider-transaction="<?= e(__('admin.orders.details.provider_transaction')) ?>"
             data-label-provider-status="<?= e(__('admin.orders.details.provider_status')) ?>"
             data-label-provider-failure="<?= e(__('admin.orders.details.provider_failure')) ?>"
             data-provider-status-initiated="<?= e(__('admin.orders.details.provider_statuses.initiated')) ?>"
             data-provider-status-pending="<?= e(__('admin.orders.details.provider_statuses.pending')) ?>"
             data-provider-status-paid="<?= e(__('admin.orders.details.provider_statuses.paid')) ?>"
             data-provider-status-failed="<?= e(__('admin.orders.details.provider_statuses.failed')) ?>"
             data-label-reason-required="<?= e(__('admin.orders.errors.reason_required')) ?>"
             data-label-approve-done="<?= e(__('admin.orders.actions.approve_done')) ?>"
             data-label-reject-done="<?= e(__('admin.orders.actions.reject_done')) ?>"
             data-label-cancel-done="<?= e(__('admin.orders.actions.cancel_done')) ?>"
             data-label-uncertain="<?= e(__('admin.orders.actions.result_uncertain')) ?>"
             data-label-approve-confirm="<?= e(__('admin.orders.approve.confirm')) ?>"
             data-label-cancel-confirm="<?= e(__('admin.orders.cancel.lead')) ?>"
             data-col-number="<?= e(__('admin.orders.columns.number')) ?>"
             data-col-student="<?= e(__('admin.orders.columns.student')) ?>"
             data-col-course="<?= e(__('admin.orders.columns.course')) ?>"
             data-col-method="<?= e(__('admin.orders.columns.method')) ?>"
             data-col-amount="<?= e(__('admin.orders.columns.amount')) ?>"
             data-col-status="<?= e(__('admin.orders.columns.status')) ?>"
             data-col-created="<?= e(__('admin.orders.columns.created')) ?>"
             data-col-actions="<?= e(__('admin.orders.columns.actions')) ?>"
             data-label-details="<?= e(__('admin.orders.actions.details')) ?>"
             data-label-approve="<?= e(__('admin.orders.actions.approve')) ?>"
             data-label-reject="<?= e(__('admin.orders.actions.reject')) ?>"
             data-label-cancel="<?= e(__('admin.orders.actions.cancel')) ?>"
             data-status-pending="<?= e(__('admin.orders.status.pending_payment')) ?>"
             data-status-submitted="<?= e(__('admin.orders.status.payment_submitted')) ?>"
             data-status-review="<?= e(__('admin.orders.status.under_review')) ?>"
             data-status-paid="<?= e(__('admin.orders.status.paid')) ?>"
             data-status-rejected="<?= e(__('admin.orders.status.rejected')) ?>"
             data-status-cancelled="<?= e(__('admin.orders.status.cancelled')) ?>"
             data-status-refunded="<?= e(__('admin.orders.status.refunded')) ?>"
             data-proof-pending="<?= e(__('admin.orders.proof_status.pending')) ?>"
             data-proof-approved="<?= e(__('admin.orders.proof_status.approved')) ?>"
             data-proof-rejected="<?= e(__('admin.orders.proof_status.rejected')) ?>"
             data-event-created="<?= e(__('admin.orders.events.created')) ?>"
             data-event-proof-submitted="<?= e(__('admin.orders.events.proof_submitted')) ?>"
             data-event-proof-resubmitted="<?= e(__('admin.orders.events.proof_resubmitted')) ?>"
             data-event-approved="<?= e(__('admin.orders.events.approved')) ?>"
             data-event-rejected="<?= e(__('admin.orders.events.rejected')) ?>"
             data-event-cancelled="<?= e(__('admin.orders.events.cancelled')) ?>"
             data-event-refunded="<?= e(__('admin.orders.events.refunded')) ?>">

            <input type="hidden" id="admin-orders-csrf" name="_token" value="<?= e(csrf_token()) ?>">

            <div class="alert-nv admin-orders-flash" id="admin-orders-flash" role="status" hidden></div>

            <div class="admin-order-stats" aria-label="<?= e(__('admin.orders.title')) ?>">
                <div class="admin-order-stat">
                    <span><?= e(__('admin.orders.stats.total')) ?></span>
                    <strong data-summary="total"><?= (int) ($summary['total'] ?? 0) ?></strong>
                </div>
                <div class="admin-order-stat tone-pending_payment">
                    <span><?= e(__('admin.orders.stats.pending')) ?></span>
                    <strong data-summary="pending"><?= (int) ($summary['pending'] ?? 0) ?></strong>
                </div>
                <div class="admin-order-stat tone-payment_submitted">
                    <span><?= e(__('admin.orders.stats.review')) ?></span>
                    <strong data-summary="review"><?= (int) ($summary['review'] ?? 0) ?></strong>
                </div>
                <div class="admin-order-stat tone-paid">
                    <span><?= e(__('admin.orders.stats.paid')) ?></span>
                    <strong data-summary="paid"><?= (int) ($summary['paid'] ?? 0) ?></strong>
                </div>
                <div class="admin-order-stat tone-rejected">
                    <span><?= e(__('admin.orders.stats.rejected')) ?></span>
                    <strong data-summary="rejected"><?= (int) ($summary['rejected'] ?? 0) ?></strong>
                </div>
                <div class="admin-order-stat is-money">
                    <span><?= e(__('admin.orders.stats.amount_paid')) ?></span>
                    <strong data-summary="amount_paid"><?= e((string) ($summary['amount_paid_display'] ?? '')) ?></strong>
                </div>
                <div class="admin-order-stat is-money">
                    <span><?= e(__('admin.orders.stats.amount_review')) ?></span>
                    <strong data-summary="amount_review"><?= e((string) ($summary['amount_review_display'] ?? '')) ?></strong>
                </div>
            </div>

            <div class="admin-users-list" id="admin-orders-list">
                <form class="admin-filters admin-order-filters"
                      id="admin-orders-filters"
                      method="get"
                      action="<?= e($baseUrl) ?>"
                      role="search"
                      aria-label="<?= e(__('admin.orders.filters.label')) ?>">
                    <div class="field-nv admin-filter-search">
                        <label for="admin-orders-q"><?= e(__('admin.orders.filters.search')) ?></label>
                        <input type="search"
                               id="admin-orders-q"
                               name="q"
                               value="<?= e($query['q']) ?>"
                               maxlength="100"
                               autocomplete="off"
                               spellcheck="false"
                               placeholder="<?= e(__('admin.orders.filters.search_placeholder')) ?>">
                    </div>

                    <div class="field-nv">
                        <label for="admin-orders-status"><?= e(__('admin.orders.filters.status')) ?></label>
                        <select id="admin-orders-status" name="status">
                            <?php foreach ($statusOptions as $value => $label): ?>
                                <option value="<?= e($value) ?>"<?= $query['status'] === $value ? ' selected' : '' ?>>
                                    <?= e($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field-nv">
                        <label for="admin-orders-method"><?= e(__('admin.orders.filters.method')) ?></label>
                        <select id="admin-orders-method" name="method">
                            <option value=""><?= e(__('admin.orders.filters.all_methods')) ?></option>
                            <?php foreach ($methods as $method): ?>
                                <option value="<?= (int) $method['id'] ?>"<?= $query['method'] === (string) $method['id'] ? ' selected' : '' ?>>
                                    <?= e((string) $method['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field-nv">
                        <label for="admin-orders-sort"><?= e(__('admin.orders.filters.sort')) ?></label>
                        <select id="admin-orders-sort" name="sort">
                            <option value="desc"<?= $query['sort'] === 'desc' ? ' selected' : '' ?>><?= e(__('admin.orders.filters.sort_desc')) ?></option>
                            <option value="asc"<?= $query['sort'] === 'asc' ? ' selected' : '' ?>><?= e(__('admin.orders.filters.sort_asc')) ?></option>
                        </select>
                    </div>

                    <div class="admin-filter-actions">
                        <button class="btn btn-nv" type="submit"><?= e(__('admin.orders.filters.apply')) ?></button>
                        <a class="btn btn-ghost" id="admin-orders-clear" href="<?= e($baseUrl) ?>">
                            <?= e(__('admin.orders.filters.clear')) ?>
                        </a>
                    </div>
                </form>

                <div class="admin-results"
                     id="admin-orders-results"
                     aria-busy="false"
                     aria-live="polite">
                    <div class="admin-results-bar">
                        <p class="admin-summary" id="admin-orders-summary">
                            <?= (int) $pagination['total'] > 0
                                ? e(__('admin.orders.summary', [
                                    'from'  => (($pagination['page'] - 1) * $pagination['per_page']) + 1,
                                    'to'    => min($pagination['total'], $pagination['page'] * $pagination['per_page']),
                                    'total' => $pagination['total'],
                                ]))
                                : e(__('admin.orders.summary_empty')) ?>
                        </p>
                        <span class="admin-loading" id="admin-orders-loading" hidden>
                            <span class="admin-spinner" aria-hidden="true"></span>
                            <span><?= e(__('admin.orders.loading')) ?></span>
                        </span>
                    </div>

                    <div class="admin-state admin-state-error" id="admin-orders-error" role="alert" hidden>
                        <div>
                            <strong><?= e(__('admin.orders.error_title')) ?></strong>
                            <p id="admin-orders-error-message"><?= e(__('admin.orders.error_lead')) ?></p>
                        </div>
                        <button class="btn btn-ghost" type="button" id="admin-orders-retry">
                            <?= e(__('admin.orders.retry')) ?>
                        </button>
                    </div>

                    <div class="admin-state admin-state-empty" id="admin-orders-empty" <?= $hasRows ? 'hidden' : '' ?>>
                        <?= icon('credit-card', 'admin-state-icon') ?>
                        <strong><?= e(__('admin.orders.empty_title')) ?></strong>
                        <p><?= e(__('admin.orders.empty_lead')) ?></p>
                    </div>

                    <div class="admin-table-wrap" id="admin-orders-table-wrap" <?= $hasRows ? '' : 'hidden' ?>>
                        <table class="admin-table admin-orders-table">
                            <caption class="visually-hidden"><?= e(__('admin.orders.table_caption')) ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('admin.orders.columns.number')) ?></th>
                                    <th scope="col"><?= e(__('admin.orders.columns.student')) ?></th>
                                    <th scope="col"><?= e(__('admin.orders.columns.course')) ?></th>
                                    <th scope="col"><?= e(__('admin.orders.columns.method')) ?></th>
                                    <th scope="col"><?= e(__('admin.orders.columns.amount')) ?></th>
                                    <th scope="col"><?= e(__('admin.orders.columns.status')) ?></th>
                                    <th scope="col"><?= e(__('admin.orders.columns.created')) ?></th>
                                    <th scope="col"><?= e(__('admin.orders.columns.actions')) ?></th>
                                </tr>
                            </thead>
                            <tbody id="admin-orders-rows">
                                <?php foreach ($items as $order): ?>
                                    <?php
                                    $status = (string) $order['status'];
                                    $isReviewable = in_array($status, $reviewable, true);
                                    $isCancellable = in_array($status, $cancellable, true);
                                    ?>
                                    <tr class="admin-order-row" data-order-id="<?= (int) $order['id'] ?>" data-status="<?= e($status) ?>">
                                        <td data-label="<?= e(__('admin.orders.columns.number')) ?>">
                                            <strong class="admin-order-number" dir="ltr"><?= e((string) $order['number']) ?></strong>
                                        </td>
                                        <td data-label="<?= e(__('admin.orders.columns.student')) ?>">
                                            <span class="admin-order-student"><?= e((string) $order['student']['name']) ?></span>
                                            <small class="admin-order-email" dir="ltr"><?= e((string) $order['student']['email']) ?></small>
                                        </td>
                                        <td data-label="<?= e(__('admin.orders.columns.course')) ?>">
                                            <span><?= e((string) $order['course']['title']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.orders.columns.method')) ?>">
                                            <span><?= e((string) $order['method_name']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.orders.columns.amount')) ?>" dir="ltr">
                                            <?= e((string) $order['amount_display']) ?>
                                        </td>
                                        <td data-label="<?= e(__('admin.orders.columns.status')) ?>">
                                            <span class="badge-nv order-status-badge tone-<?= e($status) ?>"><?= e((string) $order['status_label']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.orders.columns.created')) ?>" dir="ltr">
                                            <?= e($dateLabel((string) $order['created_at'])) ?>
                                        </td>
                                        <td data-label="<?= e(__('admin.orders.columns.actions')) ?>">
                                            <div class="admin-row-actions">
                                                <button class="btn btn-ghost btn-sm" type="button"
                                                        data-action="order-details" data-id="<?= (int) $order['id'] ?>">
                                                    <?= e(__('admin.orders.actions.details')) ?>
                                                </button>
                                                <?php if ($canReview && $isReviewable): ?>
                                                    <button class="btn btn-ghost btn-sm" type="button"
                                                            data-action="order-approve-open" data-id="<?= (int) $order['id'] ?>"
                                                            data-number="<?= e((string) $order['number']) ?>">
                                                        <?= e(__('admin.orders.actions.approve')) ?>
                                                    </button>
                                                    <button class="btn btn-ghost btn-sm admin-danger-btn" type="button"
                                                            data-action="order-reject-open" data-id="<?= (int) $order['id'] ?>"
                                                            data-number="<?= e((string) $order['number']) ?>">
                                                        <?= e(__('admin.orders.actions.reject')) ?>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if ($canReview && $isCancellable): ?>
                                                    <button class="btn btn-ghost btn-sm admin-danger-btn" type="button"
                                                            data-action="order-cancel-open" data-id="<?= (int) $order['id'] ?>"
                                                            data-number="<?= e((string) $order['number']) ?>">
                                                        <?= e(__('admin.orders.actions.cancel')) ?>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <nav class="admin-pagination"
                         id="admin-orders-pagination"
                         aria-label="<?= e(__('admin.orders.pagination.label')) ?>"
                         <?= $hasRows && $pagination['pages'] > 1 ? '' : 'hidden' ?>>
                        <button class="btn btn-ghost btn-sm" type="button" id="admin-orders-prev"
                                data-page="prev" <?= $pagination['page'] <= 1 ? 'disabled' : '' ?>>
                            <?= e(__('admin.orders.pagination.prev')) ?>
                        </button>
                        <span id="admin-orders-page-label">
                            <?= e(__('admin.orders.pagination.page', [
                                'page'  => $pagination['page'],
                                'pages' => max(1, $pagination['pages']),
                            ])) ?>
                        </span>
                        <button class="btn btn-ghost btn-sm" type="button" id="admin-orders-next"
                                data-page="next" <?= $pagination['page'] >= $pagination['pages'] ? 'disabled' : '' ?>>
                            <?= e(__('admin.orders.pagination.next')) ?>
                        </button>
                    </nav>
                </div>
            </div>

            <dialog class="admin-modal admin-order-dialog" id="admin-order-detail"
                    aria-labelledby="admin-order-detail-title">
                <div class="admin-modal-head">
                    <div>
                        <h2 class="auth-card-title" id="admin-order-detail-title"><?= e(__('admin.orders.details.title')) ?></h2>
                        <p class="admin-modal-lead"><?= e(__('admin.orders.details.lead')) ?></p>
                    </div>
                    <button class="admin-modal-close" type="button" data-action="order-detail-close"
                            aria-label="<?= e(__('admin.orders.details.close')) ?>">&times;</button>
                </div>

                <div class="admin-order-loading" data-detail-loading role="status" hidden>
                    <span class="admin-spinner" aria-hidden="true"></span>
                    <span><?= e(__('admin.orders.details.loading')) ?></span>
                </div>

                <div class="alert-nv" data-detail-feedback role="alert" hidden></div>

                <dl class="admin-order-detail-grid" data-detail-content hidden>
                    <div>
                        <dt><?= e(__('admin.orders.details.number')) ?></dt>
                        <dd data-detail="number" dir="ltr"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.student')) ?></dt>
                        <dd data-detail="student"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.email')) ?></dt>
                        <dd data-detail="email" dir="ltr"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.course')) ?></dt>
                        <dd data-detail="course"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.amount')) ?></dt>
                        <dd data-detail="amount" dir="ltr"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.discount')) ?></dt>
                        <dd data-detail="discount" dir="ltr"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.coupon')) ?></dt>
                        <dd data-detail="coupon"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.method')) ?></dt>
                        <dd data-detail="method"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.status')) ?></dt>
                        <dd><span class="badge-nv" data-detail="status"></span></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.created')) ?></dt>
                        <dd data-detail="created" dir="ltr"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.paid_at')) ?></dt>
                        <dd data-detail="paid_at" dir="ltr"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.orders.details.enrollment')) ?></dt>
                        <dd data-detail="enrollment"></dd>
                    </div>
                </dl>

                <div class="admin-order-detail-section" data-detail-proofs-wrap hidden>
                    <h3><?= e(__('admin.orders.details.proofs')) ?></h3>
                    <ul class="admin-order-proofs" data-detail="proofs"></ul>
                </div>

                <div class="admin-order-detail-section" data-detail-events-wrap hidden>
                    <h3><?= e(__('admin.orders.details.events')) ?></h3>
                    <ul class="admin-order-events" data-detail="events"></ul>
                </div>

                <div class="admin-modal-actions" data-detail-actions hidden>
                    <button class="btn btn-nv" type="button" data-detail-action="approve">
                        <?= e(__('admin.orders.actions.approve')) ?>
                    </button>
                    <button class="btn btn-ghost admin-danger-btn" type="button" data-detail-action="reject">
                        <?= e(__('admin.orders.actions.reject')) ?>
                    </button>
                    <button class="btn btn-ghost admin-danger-btn" type="button" data-detail-action="cancel">
                        <?= e(__('admin.orders.actions.cancel')) ?>
                    </button>
                    <button class="btn btn-ghost" type="button" data-action="order-detail-close">
                        <?= e(__('admin.orders.details.close')) ?>
                    </button>
                </div>
            </dialog>

            <dialog class="admin-modal admin-order-dialog" id="admin-order-approve"
                    aria-labelledby="admin-order-approve-title">
                <div class="admin-modal-head">
                    <div>
                        <h2 class="auth-card-title" id="admin-order-approve-title"><?= e(__('admin.orders.actions.approve')) ?></h2>
                        <p class="admin-modal-lead" data-approve-lead></p>
                    </div>
                    <button class="admin-modal-close" type="button" data-action="order-approve-close"
                            aria-label="<?= e(__('admin.orders.details.close')) ?>">&times;</button>
                </div>

                <div class="alert-nv" data-approve-feedback role="alert" hidden></div>

                <div class="admin-modal-actions">
                    <button class="btn btn-nv" type="button" data-approve-submit><?= e(__('admin.orders.actions.approve')) ?></button>
                    <button class="btn btn-ghost" type="button" data-action="order-approve-close"><?= e(__('admin.orders.reject.cancel')) ?></button>
                </div>
            </dialog>

            <dialog class="admin-modal admin-order-dialog" id="admin-order-reject"
                    aria-labelledby="admin-order-reject-title">
                <form class="admin-order-reject-form" id="admin-order-reject-form" method="post" action="" novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-order-reject-title"><?= e(__('admin.orders.reject.title')) ?></h2>
                            <p class="admin-modal-lead"><?= e(__('admin.orders.reject.lead')) ?></p>
                        </div>
                        <button class="admin-modal-close" type="button" data-action="order-reject-close"
                                aria-label="<?= e(__('admin.orders.reject.cancel')) ?>">&times;</button>
                    </div>

                    <div class="alert-nv" data-reject-feedback role="alert" hidden></div>

                    <div class="field-nv">
                        <label for="admin-order-reason"><?= e(__('admin.orders.reject.reason')) ?></label>
                        <textarea id="admin-order-reason" name="reason" rows="4" minlength="3" maxlength="500" required></textarea>
                        <p class="admin-create-hint"><?= e(__('admin.orders.reject.hint')) ?></p>
                        <p class="field-error" data-reject-error hidden></p>
                    </div>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv admin-danger-btn" type="submit" data-reject-submit>
                            <?= e(__('admin.orders.reject.submit')) ?>
                        </button>
                        <button class="btn btn-ghost" type="button" data-action="order-reject-close">
                            <?= e(__('admin.orders.reject.cancel')) ?>
                        </button>
                    </div>
                </form>
            </dialog>

            <dialog class="admin-modal admin-order-dialog" id="admin-order-cancel"
                    aria-labelledby="admin-order-cancel-title">
                <div class="admin-modal-head">
                    <div>
                        <h2 class="auth-card-title" id="admin-order-cancel-title"><?= e(__('admin.orders.cancel.title')) ?></h2>
                        <p class="admin-modal-lead" data-cancel-lead></p>
                    </div>
                    <button class="admin-modal-close" type="button" data-action="order-cancel-close"
                            aria-label="<?= e(__('admin.orders.details.close')) ?>">&times;</button>
                </div>

                <div class="alert-nv" data-cancel-feedback role="alert" hidden></div>

                <div class="admin-modal-actions">
                    <button class="btn btn-nv admin-danger-btn" type="button" data-cancel-submit>
                        <?= e(__('admin.orders.cancel.submit')) ?>
                    </button>
                    <button class="btn btn-ghost" type="button" data-action="order-cancel-close">
                        <?= e(__('admin.orders.reject.cancel')) ?>
                    </button>
                </div>
            </dialog>
        </div>
    </div>
</section>
