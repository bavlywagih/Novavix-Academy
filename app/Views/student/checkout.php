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
                    <div class="student-empty checkout-unavailable">
                        <span class="student-empty-icon"><?= icon('wallet') ?></span>
                        <h2><?= e(__('student.checkout.no_methods_title')) ?></h2>
                        <p><?= e(__('student.checkout.no_methods_lead')) ?></p>
                    </div>
                <?php else: ?>
                    <form class="checkout-form"
                          id="student-checkout-form"
                          method="post"
                          action="<?= e(url('student/orders')) ?>"
                          data-endpoint="<?= e(url('student/orders')) ?>"
                          data-error="<?= e(__('student.errors.server')) ?>"
                          data-label-required="<?= e(__('student.errors.method_required')) ?>"
                          novalidate>
                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="slug" value="<?= e((string) $course['slug']) ?>">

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
                                        <span class="checkout-method-name"><?= e((string) $method['name']) ?></span>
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
                    <div class="checkout-total-row">
                        <dt><?= e(__('student.checkout.total')) ?></dt>
                        <dd><?= e((string) $course['amount_display']) ?></dd>
                    </div>
                </dl>
            </aside>
        </div>
    </div>
</section>
