<?php

declare(strict_types=1);

/** @var Throwable|null $exception */
$exception = $exception ?? null;
?>
<section class="error-page">
    <div class="nv-container error-inner">
        <span class="error-code" aria-hidden="true">500</span>
        <h1 class="error-title"><?= e(__('errors.500_title')) ?></h1>
        <p class="error-lead"><?= e(__('errors.500_lead')) ?></p>
        <div class="error-actions">
            <a class="btn btn-nv" href="<?= e(url()) ?>"><?= icon('home', 'btn-icon') ?><?= e(__('common.back_home')) ?></a>
        </div>

        <?php if (defined('NV_REQUEST_ID')): ?>
            <p class="error-ref mono" dir="ltr"><?= e(__('errors.reference', ['id' => NV_REQUEST_ID])) ?></p>
        <?php endif; ?>

        <?php // Local development only: production must never expose a trace, even if debug is misconfigured. ?>
        <?php if ($exception instanceof Throwable && config('app.env') === 'local'): ?>
            <div class="debug-panel">
                <h2><?= e(__('errors.500_debug')) ?></h2>
                <p class="mono"><?= e(get_class($exception)) ?>: <?= e($exception->getMessage()) ?></p>
                <p class="mono"><?= e($exception->getFile()) ?>:<?= e((string) $exception->getLine()) ?></p>
                <pre class="mono" dir="ltr"><?= e($exception->getTraceAsString()) ?></pre>
            </div>
        <?php endif; ?>
    </div>
</section>
