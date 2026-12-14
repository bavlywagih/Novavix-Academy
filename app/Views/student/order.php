<?php

declare(strict_types=1);

/** @var string $active */
/** @var array<string, mixed> $order */
/** @var bool $mockEnabled */

$statusKey   = (string) $order['status'];
$payments    = (array) ($order['payments'] ?? []);
$events      = (array) ($order['events'] ?? []);
$payment     = $payments === [] ? null : $payments[count($payments) - 1];
$allProofs   = [];

foreach ($payments as $attempt) {
    foreach ((array) ($attempt['proofs'] ?? []) as $proof) {
        $proof['payment_status'] = (string) $attempt['status'];
        $allProofs[] = $proof;
    }
}

$latestProof     = $allProofs === [] ? null : $allProofs[count($allProofs) - 1];
$rejectionReason = null;

foreach (array_reverse($allProofs) as $proof) {
    if ((string) ($proof['rejection_reason'] ?? '') !== '') {
        $rejectionReason = (string) $proof['rejection_reason'];
        break;
    }
}

$dateLabel = static function (?string $value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime($value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};

$enrollmentStatus = (string) ($order['enrollment_status'] ?? '');
$enrollmentKey    = match ($enrollmentStatus) {
    'active'    => 'student.orders.enrollment_active',
    'completed' => 'student.orders.enrollment_completed',
    default     => 'student.orders.enrollment_none',
};

$eventLabel = static function (string $event): string {
    $key = 'student.orders.events.' . $event;

    return __($key) === $key ? $event : __($key);
};

$proofStatusTone = static fn (string $status): string => match ($status) {
    'approved' => 'ok',
    'rejected' => 'warn',
    default    => 'muted',
};
$viewer = \App\Services\Auth::user() ?? [];
$invoiceCustomer = trim((string) ($viewer['first_name'] ?? '') . ' ' . (string) ($viewer['last_name'] ?? ''));
$invoiceData = [
    'number'       => (string) $order['number'],
    'status'       => (string) $order['status_label'],
    'course'       => (string) $order['course']['title'],
    'amount'       => (string) $order['amount_display'],
    'currency'     => (string) ($order['currency'] ?? 'EGP'),
    'coupon_code'  => (string) ($order['coupon']['code'] ?? ''),
    'discount'     => (string) ($order['coupon']['discount_display'] ?? ''),
    'method'       => (string) ($order['method_name'] ?? ''),
    'created_at'   => $dateLabel((string) $order['created_at']),
    'paid_at'      => $dateLabel((string) ($order['paid_at'] ?? '')),
    'customer'     => $invoiceCustomer !== '' ? $invoiceCustomer : (string) ($viewer['email'] ?? ''),
    'email'        => (string) ($viewer['email'] ?? ''),
    'brand'        => (string) setting('brand.name', 'Novavix Academy'),
    'labels'       => [
        'title'    => __('student.invoice.title'),
        'number'   => __('student.orders.number'),
        'status'   => __('student.invoice.status'),
        'customer' => __('student.invoice.customer'),
        'email'    => __('student.invoice.email'),
        'course'   => __('student.invoice.course'),
        'method'   => __('student.orders.method'),
        'created'  => __('student.orders.created_at'),
        'paid'     => __('student.orders.paid_at'),
        'coupon'   => __('student.orders.coupon'),
        'total'    => __('student.invoice.total'),
        'discount' => __('student.invoice.discount'),
        'date'     => __('student.invoice.invoice_date'),
        'footer'   => __('student.invoice.footer'),
    ],
];
?>
<section class="section student-page student-order-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('student.orders.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('student.orders.detail_title')) ?></h1>
                <p class="section-lead"><?= e(__('student.orders.detail_lead')) ?></p>
            </div>
            <div class="student-hero-actions">
                <a class="btn btn-ghost" href="<?= e(url('student/orders')) ?>">
                    <?= icon('arrow-left', 'btn-icon') ?><?= e(__('student.orders.back')) ?>
                </a>
            </div>
        </header>

        <?php require __DIR__ . '/_nav.php'; ?>

        <div class="order-detail-layout"
             id="student-order"
             data-order-id="<?= (int) $order['id'] ?>"
             data-endpoint="<?= e(url('student/orders/' . (int) $order['id'])) ?>"
             data-proof-endpoint="<?= e(url('student/orders/' . (int) $order['id'] . '/proof')) ?>"
             data-cancel-endpoint="<?= e(url('student/orders/' . (int) $order['id'] . '/cancel')) ?>"
             <?= $mockEnabled ? 'data-mock-endpoint="' . e(url('student/orders/' . (int) $order['id'] . '/mock-pay')) . '"' : '' ?>
             data-status="<?= e($statusKey) ?>"
             data-label-review="<?= e(__('student.orders.status.payment_submitted')) ?>"
             data-label-cancelled="<?= e(__('student.orders.status.cancelled')) ?>"
             data-label-proof-sent="<?= e(__('student.orders.proof_sent')) ?>"
             data-label-cancelled-toast="<?= e(__('student.orders.cancelled')) ?>"
             data-label-error="<?= e(__('student.errors.server')) ?>"
             data-label-required="<?= e(__('student.errors.proof_required')) ?>"
             data-label-uploading="<?= e(__('student.orders.proof_uploading')) ?>"
             data-label-canceling="<?= e(__('student.orders.canceling')) ?>"
             data-label-proof-pending="<?= e(__('student.orders.proof_status.pending')) ?>"
             data-label-uncertain="<?= e(__('admin.orders.actions.result_uncertain')) ?>"
             data-invoice="<?= e(json_encode($invoiceData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>"
             data-invoice-label="<?= e(__('student.invoice.save_png')) ?>"
             data-invoice-error="<?= e(__('student.invoice.error')) ?>">

            <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

            <div class="alert-nv" id="student-order-flash" role="status" hidden></div>

            <div class="order-detail-main">
                <article class="order-summary-card status-<?= e($statusKey) ?>">
                    <div class="order-summary-head">
                        <div>
                            <span class="order-summary-label"><?= e(__('student.orders.number')) ?></span>
                            <strong class="order-summary-number" dir="ltr"><?= e((string) $order['number']) ?></strong>
                        </div>
                        <span class="badge-nv order-status-badge tone-<?= e($statusKey) ?>" data-order-status-badge>
                            <?= e((string) $order['status_label']) ?>
                        </span>
                    </div>

                    <h2 class="order-summary-course">
                        <a href="<?= e((string) $order['course']['url']) ?>"><?= e((string) $order['course']['title']) ?></a>
                    </h2>

                    <dl class="order-summary-grid">
                        <div>
                            <dt><?= e(__('student.orders.amount')) ?></dt>
                            <dd class="order-summary-amount"><?= e((string) $order['amount_display']) ?></dd>
                        </div>
                        <?php if (!empty($order['coupon']['code'])): ?>
                            <div>
                                <dt><?= e(__('student.orders.coupon')) ?></dt>
                                <dd>
                                    <span dir="ltr"><?= e((string) $order['coupon']['code']) ?></span>
                                    <?php if (!empty($order['coupon']['discount_display'])): ?>
                                        <small class="checkout-discount-note">
                                            − <?= e((string) $order['coupon']['discount_display']) ?>
                                        </small>
                                    <?php endif; ?>
                                </dd>
                            </div>
                        <?php endif; ?>
                        <?php if ((string) $order['method_name'] !== ''): ?>
                            <div>
                                <dt><?= e(__('student.orders.method')) ?></dt>
                                <dd><?= e((string) $order['method_name']) ?></dd>
                            </div>
                        <?php endif; ?>
                        <div>
                            <dt><?= e(__('student.orders.created_at')) ?></dt>
                            <dd dir="ltr"><?= e($dateLabel((string) $order['created_at'])) ?></dd>
                        </div>
                        <?php if ((string) ($order['paid_at'] ?? '') !== ''): ?>
                            <div>
                                <dt><?= e(__('student.orders.paid_at')) ?></dt>
                                <dd dir="ltr"><?= e($dateLabel((string) $order['paid_at'])) ?></dd>
                            </div>
                        <?php endif; ?>
                    </dl>

                    <p class="order-enrollment-note"><?= icon($enrollmentStatus === 'none' ? 'lock' : 'check') ?> <?= e(__($enrollmentKey)) ?></p>

                    <?php if ($enrollmentStatus === 'active' || $enrollmentStatus === 'completed'): ?>
                        <a class="btn btn-nv" href="<?= e((string) $order['course']['url']) ?>">
                            <?= icon('play', 'btn-icon') ?><?= e(__('student.orders.open_course')) ?>
                        </a>
                    <?php endif; ?>

                    <?php if ($rejectionReason !== null && in_array($statusKey, ['rejected'], true)): ?>
                        <div class="order-rejection" role="alert">
                            <strong><?= e(__('student.orders.rejection_title')) ?></strong>
                            <p><?= e($rejectionReason) ?></p>
                        </div>
                    <?php endif; ?>

                    <div class="order-actions-row">
                        <button class="btn btn-ghost btn-sm" type="button" data-invoice-export>
                            <?= icon('receipt', 'btn-icon') ?><?= e(__('student.invoice.save_png')) ?>
                        </button>
                    </div>

                    <?php if ((bool) $order['can_cancel']): ?>
                        <div class="order-summary-actions">
                            <button class="btn btn-ghost btn-sm admin-danger-btn"
                                    type="button"
                                    data-order-cancel
                                    data-confirm="<?= e(__('student.orders.cancel_confirm')) ?>">
                                <?= e(__('student.orders.cancel')) ?>
                            </button>
                        </div>
                    <?php endif; ?>
                </article>

                <?php if ($payment !== null): ?>
                    <section class="order-payment-card" aria-labelledby="order-payment-title">
                        <h2 id="order-payment-title" class="order-section-title"><?= e(__('student.orders.payment_title')) ?></h2>

                        <?php if ((string) $payment['instructions'] !== ''): ?>
                            <p class="order-payment-instructions"><?= nl2br(e((string) $payment['instructions'])) ?></p>
                        <?php else: ?>
                            <p class="student-muted"><?= e(__('student.orders.no_instructions')) ?></p>
                        <?php endif; ?>

                        <?php if ((string) $payment['details'] !== ''): ?>
                            <div class="order-payment-details">
                                <strong><?= e(__('student.orders.payment_details')) ?></strong>
                                <p dir="auto"><?= nl2br(e((string) $payment['details'])) ?></p>
                            </div>
                        <?php endif; ?>

                        <?php if ($mockEnabled && (string) $payment['provider'] === 'mock'
                            && in_array($statusKey, ['pending_payment', 'payment_submitted', 'under_review', 'rejected'], true)): ?>
                            <div class="order-mock-panel" role="note">
                                <strong><?= e(__('student.orders.mock_title')) ?></strong>
                                <p><?= e(__('student.orders.mock_lead')) ?></p>
                                <div class="order-summary-actions">
                                    <button class="btn btn-ghost btn-sm" type="button"
                                            data-mock-pay data-status="paid">
                                        <?= e(__('student.orders.mock_success')) ?>
                                    </button>
                                    <button class="btn btn-ghost btn-sm" type="button"
                                            data-mock-pay data-status="failed">
                                        <?= e(__('student.orders.mock_fail')) ?>
                                    </button>
                                </div>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </div>

            <aside class="order-detail-side">
                <section class="order-proof-card" aria-labelledby="order-proof-title">
                    <h2 id="order-proof-title" class="order-section-title"><?= e(__('student.orders.proof_title')) ?></h2>

                    <?php if ($allProofs === []): ?>
                        <p class="student-muted" id="student-proof-empty"><?= e(__('student.orders.proof_empty')) ?></p>
                        <ul class="order-proof-list" id="student-proof-list" hidden></ul>
                    <?php else: ?>
                        <p class="student-muted" id="student-proof-empty" hidden><?= e(__('student.orders.proof_empty')) ?></p>
                        <ul class="order-proof-list" id="student-proof-list">
                            <?php foreach ($allProofs as $proof): ?>
                                <?php $proofStatus = (string) $proof['review_status']; ?>
                                <li class="order-proof-item">
                                    <a class="order-proof-link"
                                       href="<?= e((string) $proof['url']) ?>"
                                       target="_blank"
                                       rel="noopener noreferrer">
                                        <?= icon('receipt', 'btn-icon') ?>
                                        <span dir="auto"><?= e((string) $proof['name']) ?></span>
                                    </a>
                                    <span class="badge-nv <?= e($proofStatusTone($proofStatus)) ?>">
                                        <?= e(__('student.orders.proof_status.' . $proofStatus)) ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php if ((bool) $order['can_submit_proof']): ?>
                        <form class="order-proof-form"
                              id="student-proof-form"
                              method="post"
                              action="<?= e(url('student/orders/' . (int) $order['id'] . '/proof')) ?>"
                              enctype="multipart/form-data"
                              novalidate>
                            <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                            <?php if ($allProofs !== []): ?>
                                <p class="admin-create-hint"><?= e(__('student.orders.proof_reupload_note')) ?></p>
                            <?php endif; ?>

                            <label class="order-proof-label" for="student-proof-file"><?= e(__('student.orders.proof_upload')) ?></label>
                            <input type="file"
                                   id="student-proof-file"
                                   name="proof"
                                   accept="application/pdf,image/jpeg,image/png,image/webp"
                                   required>
                            <p class="admin-create-hint"><?= e(__('student.orders.proof_note')) ?></p>
                            <p class="field-error" data-proof-error hidden></p>

                            <button class="btn btn-nv" type="submit" data-proof-submit>
                                <?= icon('upload', 'btn-icon') ?>
                                <span data-proof-label><?= e(__('student.orders.proof_submit')) ?></span>
                            </button>
                        </form>
                    <?php endif; ?>
                </section>

                <section class="order-events-card" aria-labelledby="order-events-title">
                    <h2 id="order-events-title" class="order-section-title"><?= e(__('student.orders.events_title')) ?></h2>

                    <?php if ($events === []): ?>
                        <p class="student-muted"><?= e(__('student.orders.events_empty')) ?></p>
                    <?php else: ?>
                        <ol class="order-timeline">
                            <?php foreach ($events as $event): ?>
                                <li class="order-timeline-item">
                                    <span class="order-timeline-dot" aria-hidden="true"></span>
                                    <div>
                                        <strong><?= e($eventLabel((string) $event['event'])) ?></strong>
                                        <time dir="ltr" datetime="<?= e(str_replace(' ', 'T', (string) $event['created_at'])) ?>">
                                            <?= e($dateLabel((string) $event['created_at'])) ?>
                                        </time>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>
                </section>
            </aside>

            <dialog class="admin-modal student-order-cancel-dialog" id="student-order-cancel-dialog"
                    aria-labelledby="student-order-cancel-title">
                <div class="admin-modal-head">
                    <div>
                        <h2 class="auth-card-title" id="student-order-cancel-title"><?= e(__('student.orders.cancel')) ?></h2>
                        <p class="admin-modal-lead"><?= e(__('student.orders.cancel_confirm')) ?></p>
                    </div>
                    <button class="admin-modal-close" type="button" data-order-cancel-close
                            aria-label="<?= e(__('student.orders.close')) ?>">&times;</button>
                </div>
                <div class="admin-modal-actions">
                    <button class="btn btn-ghost admin-danger-btn" type="button" data-order-cancel-confirm>
                        <?= e(__('student.orders.cancel')) ?>
                    </button>
                    <button class="btn btn-ghost" type="button" data-order-cancel-close>
                        <?= e(__('student.orders.close')) ?>
                    </button>
                </div>
            </dialog>
        </div>
    </div>
</section>
