<?php

declare(strict_types=1);

require_once __DIR__ . '/brand.php';
?>
<footer class="site-footer">
    <div class="nv-container footer-grid">
        <div class="footer-brand">
            <?= nv_brand_lockup(true, true) ?>
            <p class="footer-tag" lang="en" dir="ltr"><?= e(__('footer.tagline')) ?></p>
            <p class="footer-note"><?= e(__('footer.note')) ?></p>
        </div>

        <div class="footer-meta">
            <span class="phase-chip"><?= e(__('common.phase')) ?> 1</span>
            <p class="footer-line"><?= e(__('footer.status', ['version' => version()])) ?></p>
            <p class="footer-line"><?= e(__('footer.copyright', ['year' => date('Y')])) ?></p>
            <?php if (is_dev()): ?>
                <a class="footer-dev" href="<?= e(url('skeleton')) ?>"><?= e(__('nav.status')) ?></a>
            <?php endif; ?>
        </div>
    </div>
</footer>
