<?php

declare(strict_types=1);

/** @var array<string, mixed> $certificate */

require __DIR__ . '/../partials/brand.php';

$academy = (string) ($certificate['academy'] ?? setting('brand.name', 'Novavix Academy'));
$verify  = (string) ($certificate['verification_url'] ?? '');
?>
<div class="certificate-stage">
    <article class="certificate-sheet" dir="<?= e(text_dir()) ?>" lang="<?= e(locale()) ?>">
        <div class="certificate-frame" aria-hidden="true"></div>

        <header class="certificate-head">
            <div class="certificate-brand">
                <?= nv_logo_mark(54, 'certificate-mark') ?>
                <span class="certificate-brand-text" dir="ltr">
                    <span class="certificate-brand-word">NOVAVIX</span>
                    <span class="certificate-brand-sub">ACADEMY</span>
                </span>
            </div>
            <p class="certificate-academy"><?= e($academy) ?></p>
        </header>

        <div class="certificate-body">
            <p class="certificate-kicker"><?= e(__('certificate.sheet.title')) ?></p>
            <p class="certificate-presented"><?= e(__('certificate.sheet.presented')) ?></p>
            <h1 class="certificate-name" dir="auto"><?= e((string) $certificate['student_name']) ?></h1>
            <p class="certificate-completed"><?= e(__('certificate.sheet.completed')) ?></p>
            <h2 class="certificate-course" dir="auto"><?= e((string) $certificate['course_title']) ?></h2>

            <?php if ((string) ($certificate['instructor'] ?? '') !== ''): ?>
                <p class="certificate-instructor">
                    <?= e(__('certificate.sheet.instructor')) ?>:
                    <strong><?= e((string) $certificate['instructor']) ?></strong>
                </p>
            <?php endif; ?>
        </div>

        <footer class="certificate-foot<?= $verify !== '' ? ' has-qr' : '' ?>">
            <div class="certificate-meta">
                <span><?= e(__('certificate.sheet.issued')) ?></span>
                <strong dir="ltr"><?= e((string) $certificate['issued_label']) ?></strong>
            </div>

            <div class="certificate-sign">
                <span class="certificate-sign-line" aria-hidden="true"></span>
                <strong><?= e($academy) ?></strong>
                <small><?= e(__('certificate.sheet.signature_role')) ?></small>
            </div>

            <?php if ($verify !== ''): ?>
                <div class="certificate-qr">
                    <div class="certificate-qr-box"
                         data-certificate-qr="<?= e($verify) ?>"
                         role="img"
                         aria-label="<?= e(__('certificate.sheet.qr_alt')) ?>"></div>
                    <span class="certificate-qr-caption"><?= e(__('certificate.sheet.scan')) ?></span>
                </div>
            <?php endif; ?>

            <div class="certificate-meta is-end">
                <span><?= e(__('certificate.sheet.number')) ?></span>
                <strong dir="ltr"><?= e((string) $certificate['number']) ?></strong>
            </div>
        </footer>
    </article>
</div>
