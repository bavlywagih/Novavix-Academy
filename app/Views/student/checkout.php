<?php

declare(strict_types=1);

/** @var string $active */
/** @var array<string, mixed> $course */
/** @var array<int, array<string, mixed>> $methods */

$hasMethods = $methods !== [];
$available  = (bool) $course['available'] && $hasMethods;
?>
<section class="section student-page student-checkout-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('student.checkout.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('student.checkout.title')) ?></h1>
                <p class="section-lead"><?= e(__('student.checkout.lead')) ?></p>
            </div>
            <div class="student-hero-actions">
                <a class="btn btn-ghost" href="<?= e(url('courses/' . (string) $course['slug'])) ?>">
                    <?= icon('arrow-left', 'btn-icon') ?><?= e(__('student.checkout.back')) ?>
                </a>
            </div>
        </header>

        <?php require __DIR__ . '/_nav.php'; ?>

        <div class="checkout-layout">
            <section class="checkout-main" aria-labelledby="checkout-methods-title">
                <?php if (!$course['available']): ?>
                    <div class="student-empty checkout-unavailable">
                        <span class="student-empty-icon"><?= icon('credit-card') ?></span>
                        <h2><?= e(__('student.checkout.unavailable_title')) ?></h2>
                        <p><?= e(__('student.checkout.unavailable_lead')) ?></p>
                        <div class="student-empty-actions">
                            <a class="btn btn-ghost" href="<?= e(url('courses/' . (string) $course['slug'])) ?>">
                                <?= e(__('student.checkout.back')) ?>
                            </a>
                        </div>
                    </div>
                <?php elseif (!$hasMethods): ?>
                    <section class="checkout-request" aria-labelledby="checkout-request-title">
                        <div class="student-empty checkout-unavailable">
                            <span class="student-empty-icon"><?= icon('wallet') ?></span>
                            <h2 id="checkout-request-title"><?= e(__('student.checkout.no_methods_title')) ?></h2>
                            <p><?= e(__('student.checkout.no_methods_lead')) ?></p>
                        </div>
                        <?php if (!($requestsAvailable ?? false)): ?>
                            <p class="form-hint"><?= e(__('student.checkout.request_errors.unavailable')) ?></p>
                        <?php elseif (($myRequest ?? null) !== null): ?>
                            <?php
                            // The enquiry moves under staff hands, so the page has to
                            // say which stage it reached instead of a generic wait.
                            $requestStatus = (string) ($myRequest['status'] ?? 'new');
                            $requestKeys   = [
                                'new'       => ['student.checkout.request_pending', 'clock'],
                                'contacted' => ['student.checkout.request_contacted', 'message'],
                                'closed'    => ['student.checkout.request_closed', 'check'],
                            ];
                            [$requestKey, $requestIcon] = $requestKeys[$requestStatus] ?? $requestKeys['new'];
                            $requestWhen = strtotime((string) ($myRequest['created_at'] ?? ''));
                            ?>
                            <div class="checkout-request-pending is-<?= e($requestStatus) ?>" role="status">
                                <?= icon($requestIcon, 'checkout-request-icon') ?>
                                <p><?= e(__($requestKey)) ?></p>
                                <?php if ($requestWhen !== false): ?>
                                    <span class="checkout-request-date"><?= e(date('d/m/Y H:i', $requestWhen)) ?></span>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <form class="checkout-request-form" method="post" action="<?= e(url('student/purchase-requests')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="slug" value="<?= e((string) $course['slug']) ?>">
                                <h3><?= e(__('student.checkout.request_title')) ?></h3>
                                <p class="form-hint"><?= e(__('student.checkout.request_lead')) ?></p>
                                <div class="form-field">
                                    <label class="form-label" for="checkout-request-phone"><?= e(__('student.checkout.request_phone')) ?></label>
                                    <input class="form-control" type="tel" id="checkout-request-phone" name="phone"
                                           inputmode="tel" autocomplete="tel" maxlength="40" required
                                           aria-describedby="checkout-request-phone-hint">
                                    <span class="form-hint" id="checkout-request-phone-hint"><?= e(__('student.checkout.request_phone_hint')) ?></span>
                                </div>
                                <div class="form-field">
                                    <label class="form-label" for="checkout-request-note"><?= e(__('student.checkout.request_note')) ?></label>
                                    <textarea class="form-control" id="checkout-request-note" name="note" rows="3"
                                              maxlength="1000" placeholder="<?= e(__('student.checkout.request_note_placeholder')) ?>"></textarea>
                                </div>
                                <button class="btn btn-nv" type="submit"><?= e(__('student.checkout.request_submit')) ?></button>
                            </form>
                        <?php endif; ?>
                        <p class="checkout-request-back">
                            <a class="link-btn" href="<?= e(url('courses/' . (string) $course['slug'])) ?>"><?= e(__('student.checkout.back')) ?></a>
                        </p>
                    </section>
                <?php else: ?>
                    <form class="checkout-form"
                          id="student-checkout-form"
                          method="post"
                          action="<?= e(url('student/orders')) ?>"
                          data-endpoint="<?= e(url('student/orders')) ?>"
                          data-coupon-endpoint="<?= e(url('student/orders/coupon')) ?>"
                          data-error="<?= e(__('student.errors.server')) ?>"
                          data-label-required="<?= e(__('student.errors.method_required')) ?>"
                          data-label-coupon-applied="<?= e(__('student.checkout.coupon_applied')) ?>"
                          data-label-coupon-removed="<?= e(__('student.checkout.coupon_removed')) ?>"
                          data-label-coupon-checking="<?= e(__('student.checkout.coupon_checking')) ?>"
                          data-base-total="<?= e((string) $course['amount_display']) ?>"
                          novalidate>
                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="slug" value="<?= e((string) $course['slug']) ?>">
                        <input type="hidden" name="course_id" value="<?= (int) $course['id'] ?>">

                        <h2 id="checkout-methods-title" class="section-title checkout-section-title">
                            <?= e(__('student.checkout.method')) ?>
                        </h2>
                        <p class="section-lead"><?= e(__('student.checkout.method_lead')) ?></p>

                        <div class="checkout-methods" role="radiogroup"
                             aria-label="<?= e(__('student.checkout.choose')) ?>">
                            <?php foreach ($methods as $index => $method): ?>
                                <label class="checkout-method">
                                    <input type="radio"
                                           name="payment_method_id"
                                           value="<?= (int) $method['id'] ?>"
                                           <?= $index === 0 ? 'checked' : '' ?>>
                                    <span class="checkout-method-body">
                                        <span class="checkout-method-name">
                                            <?= e((string) $method['name']) ?>
                                            <?php if ((string) $method['provider'] === 'mock'): ?>
                                                <span class="checkout-method-tag"><?= e(__('student.checkout.test_provider')) ?></span>
                                            <?php endif; ?>
                                        </span>
                                        <?php if ((string) $method['instructions'] !== ''): ?>
                                            <span class="checkout-method-instructions"><?= nl2br(e((string) $method['instructions'])) ?></span>
                                        <?php endif; ?>
                                        <?php if ((string) $method['details'] !== ''): ?>
                                            <span class="checkout-method-details">
                                                <strong><?= e(__('student.checkout.details')) ?>:</strong>
                                                <span dir="auto"><?= nl2br(e((string) $method['details'])) ?></span>
                                            </span>
                                        <?php endif; ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>

                        <div class="checkout-coupon">
                            <label class="checkout-coupon-label" for="checkout-coupon-code">
                                <?= e(__('student.checkout.coupon')) ?>
                            </label>
                            <div class="checkout-coupon-row">
                                <input class="checkout-coupon-input"
                                       id="checkout-coupon-code"
                                       name="coupon_code"
                                       type="text"
                                       inputmode="text"
                                       autocomplete="off"
                                       maxlength="40"
                                       dir="ltr"
                                       placeholder="<?= e(__('student.checkout.coupon_placeholder')) ?>"
                                       data-coupon-input>
                                <button class="btn btn-ghost" type="button" data-coupon-apply>
                                    <?= e(__('student.checkout.coupon_apply')) ?>
                                </button>
                                <button class="btn btn-ghost" type="button" data-coupon-remove hidden>
                                    <?= e(__('student.checkout.coupon_remove')) ?>
                                </button>
                            </div>
                            <p class="checkout-coupon-status" data-coupon-status role="status" hidden></p>
                        </div>

                        <p class="checkout-note"><?= icon('shield') ?> <?= e(__('student.checkout.note')) ?></p>

                        <div class="checkout-actions">
                            <button class="btn btn-nv" type="submit" data-checkout-submit>
                                <?= icon('credit-card', 'btn-icon') ?><?= e(__('student.checkout.submit')) ?>
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            </section>

            <aside class="checkout-side" aria-labelledby="checkout-summary-title">
                <h2 id="checkout-summary-title" class="checkout-side-title"><?= e(__('student.checkout.summary')) ?></h2>

                <?php if ((string) $course['cover_url'] !== ''): ?>
                    <img class="checkout-cover"
                         src="<?= e((string) $course['cover_url']) ?>"
                         alt=""
                         loading="lazy"
                         width="640" height="360">
                <?php endif; ?>

                <h3 class="checkout-course-title"><?= e((string) $course['title']) ?></h3>
                <?php if ((string) $course['summary'] !== ''): ?>
                    <p class="checkout-course-summary"><?= e((string) $course['summary']) ?></p>
                <?php endif; ?>

                <dl class="checkout-totals">
                    <?php if ($course['discount_active'] && $course['price'] !== null): ?>
                        <div>
                            <dt><?= e(__('student.checkout.price')) ?></dt>
                            <dd><del><?= e((string) $course['price_display']) ?></del></dd>
                        </div>
                        <?php if ((string) ($course['discount_until'] ?? '') !== ''): ?>
                            <div>
                                <dt><?= e(__('student.checkout.discount')) ?></dt>
                                <dd class="checkout-discount-note"><?= e(__('course_public.discount_until', ['date' => (string) $course['discount_until']])) ?></dd>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                    <div class="checkout-total-row" data-checkout-base-row hidden>
                        <dt><?= e(__('student.checkout.price')) ?></dt>
                        <dd><del data-checkout-base><?= e((string) $course['amount_display']) ?></del></dd>
                    </div>
                    <div class="checkout-total-row checkout-coupon-total" data-checkout-discount-row hidden>
                        <dt><?= e(__('student.checkout.coupon_discount')) ?></dt>
                        <dd data-checkout-discount></dd>
                    </div>
                    <div class="checkout-total-row">
                        <dt><?= e(__('student.checkout.total')) ?></dt>
                        <dd data-checkout-total><?= e((string) $course['amount_display']) ?></dd>
                    </div>
                </dl>
            </aside>
        </div>
    </div>
</section>
