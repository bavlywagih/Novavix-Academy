<?php

declare(strict_types=1);

/** @var bool $valid */
/** @var array<string, mixed>|null $certificate */

$certificate = $certificate ?? null;
?>
<section class="section certificate-verify-page">
    <div class="nv-container certificate-verify-wrap">
        <?php if ($valid && $certificate !== null): ?>
            <article class="certificate-verify-card is-valid">
                <span class="certificate-verify-icon"><?= icon('shield') ?></span>
                <span class="eyebrow"><?= e(__('certificate.verify.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('certificate.verify.valid_title')) ?></h1>
                <p class="section-lead"><?= e(__('certificate.verify.valid_lead')) ?></p>

                <dl class="certificate-verify-details">
                    <div>
                        <dt><?= e(__('certificate.verify.student')) ?></dt>
                        <dd><?= e((string) $certificate['student_name']) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('certificate.verify.course')) ?></dt>
                        <dd><?= e((string) $certificate['course_title']) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('certificate.verify.issued')) ?></dt>
                        <dd dir="ltr"><?= e((string) $certificate['issued_label']) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('certificate.verify.number')) ?></dt>
                        <dd dir="ltr"><?= e((string) $certificate['certificate_number']) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('certificate.verify.academy')) ?></dt>
                        <dd><?= e((string) $certificate['academy']) ?></dd>
                    </div>
                </dl>
            </article>
        <?php else: ?>
            <article class="certificate-verify-card is-invalid">
                <span class="certificate-verify-icon"><?= icon('shield') ?></span>
                <span class="eyebrow"><?= e(__('certificate.verify.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('certificate.verify.invalid_title')) ?></h1>
                <p class="section-lead"><?= e(__('certificate.verify.invalid_lead')) ?></p>
            </article>
        <?php endif; ?>

        <p class="certificate-verify-foot">
            <?php if ($valid && $certificate !== null): ?>
                <a class="btn btn-primary" href="<?= e((string) $certificate['print_url']) ?>">
                    <?= e(__('certificate.verify.print')) ?>
                </a>
            <?php endif; ?>
            <a class="btn btn-ghost" href="<?= e(url()) ?>"><?= e(__('certificate.verify.home')) ?></a>
        </p>
    </div>
</section>
