<?php

declare(strict_types=1);
?>
<section class="error-page">
    <div class="nv-container error-inner">
        <span class="error-code" aria-hidden="true">404</span>
        <h1 class="error-title"><?= e(__('errors.404_title')) ?></h1>
        <p class="error-lead"><?= e(__('errors.404_lead')) ?></p>
        <div class="error-actions">
            <a class="btn btn-nv" href="<?= e(url()) ?>"><?= icon('home', 'btn-icon') ?><?= e(__('common.back_home')) ?></a>
        </div>
    </div>
</section>
