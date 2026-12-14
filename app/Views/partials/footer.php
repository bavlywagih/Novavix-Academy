<?php

declare(strict_types=1);

require_once __DIR__ . '/brand.php';

$isIn      = App\Services\Auth::check();
$isStudent = $isIn && App\Services\Auth::hasRole('student');
$canAdmin  = $isIn && App\Services\Auth::can('admin.access');

$contactEmail    = trim((string) setting('contact.email', ''));
$contactPhone    = trim((string) setting('contact.phone', ''));
$contactWhatsapp = trim((string) setting('contact.whatsapp', ''));

$socialLinks = [
    'facebook'  => 'Facebook',
    'instagram' => 'Instagram',
    'youtube'   => 'YouTube',
    'linkedin'  => 'LinkedIn',
    'tiktok'    => 'TikTok',
    'github'    => 'GitHub',
];

$social = [];

foreach ($socialLinks as $key => $label) {
    $link = trim((string) setting('social.' . $key, ''));

    if ($link !== '' && preg_match('#^https?://#i', $link) === 1) {
        $social[$label] = $link;
    }
}

$phoneHref = preg_replace('/[^0-9+]/', '', $contactPhone) ?? '';
?>
<footer class="site-footer">
    <div class="nv-container footer-grid">
        <div class="footer-brand">
            <?= nv_brand_lockup(true, true) ?>
            <p class="footer-tag"><?= e(__('footer.tagline')) ?></p>
            <p class="footer-note"><?= e(__('footer.note')) ?></p>

            <?php if ($social !== []): ?>
                <div class="footer-social">
                    <span><?= e(__('footer.social')) ?></span>
                    <ul>
                        <?php foreach ($social as $label => $link): ?>
                            <li>
                                <a href="<?= e($link) ?>" target="_blank" rel="noopener noreferrer"><?= e($label) ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>

        <nav class="footer-nav" aria-label="<?= e(__('footer.explore')) ?>">
            <div class="footer-col">
                <h2><?= e(__('footer.explore')) ?></h2>
                <a href="<?= e(url()) ?>"><?= e(__('nav.home')) ?></a>
                <a href="<?= e(url('courses')) ?>"><?= e(__('footer.all_courses')) ?></a>
                <a href="<?= e(url('paths')) ?>"><?= e(__('footer.all_paths')) ?></a>
            </div>

            <div class="footer-col">
                <h2><?= e(__('footer.learn')) ?></h2>
                <a href="<?= e(url() . '#how-it-works') ?>"><?= e(__('footer.how')) ?></a>
                <a href="<?= e(url('courses') . '?price=free') ?>"><?= e(__('footer.free')) ?></a>
            </div>

            <div class="footer-col">
                <h2><?= e(__('footer.account')) ?></h2>
                <?php if ($isIn): ?>
                    <?php if ($isStudent): ?>
                        <a href="<?= e(url('student')) ?>"><?= e(__('nav.learning')) ?></a>
                    <?php endif; ?>
                    <a href="<?= e(url('account')) ?>"><?= e(__('nav.account')) ?></a>
                    <?php if ($canAdmin): ?>
                        <a href="<?= e(url('admin')) ?>"><?= e(__('nav.admin')) ?></a>
                    <?php endif; ?>
                <?php else: ?>
                    <a href="<?= e(url('login')) ?>"><?= e(__('nav.login')) ?></a>
                    <a href="<?= e(url('register')) ?>"><?= e(__('nav.register')) ?></a>
                <?php endif; ?>
            </div>

            <?php if ($contactEmail !== '' || $contactPhone !== '' || $contactWhatsapp !== ''): ?>
                <div class="footer-col footer-contact">
                    <h2><?= e(__('footer.contact')) ?></h2>
                    <?php if ($contactEmail !== ''): ?>
                        <a href="mailto:<?= e($contactEmail) ?>"><?= e($contactEmail) ?></a>
                    <?php endif; ?>
                    <?php if ($contactPhone !== ''): ?>
                        <a href="tel:<?= e($phoneHref) ?>" dir="ltr"><?= e($contactPhone) ?></a>
                    <?php endif; ?>
                    <?php if ($contactWhatsapp !== ''): ?>
                        <a href="https://wa.me/<?= e(preg_replace('/[^0-9]/', '', $contactWhatsapp) ?? '') ?>"
                           target="_blank" rel="noopener noreferrer">WhatsApp</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </nav>
    </div>

    <div class="nv-container footer-bottom">
        <p class="footer-line"><?= e(__('footer.copyright', ['year' => date('Y')])) ?></p>
        <p class="footer-line"><?= e(__('footer.status', ['version' => version()])) ?></p>
        <?php if (is_dev()): ?>
            <a class="footer-dev" href="<?= e(url('skeleton')) ?>"><?= e(__('nav.status')) ?></a>
        <?php endif; ?>
    </div>
</footer>
