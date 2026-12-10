<?php

declare(strict_types=1);

require __DIR__ . '/brand.php';

$supported = App\Core\Locale::supported();
$active    = locale();
$isDev     = is_dev();
$isIn      = App\Services\Auth::check();
$isStudent = $isIn && App\Services\Auth::hasRole('student');
$canAdmin  = $isIn && App\Services\Auth::can('admin.access');
$unread    = $isIn ? App\Services\Notifications::unread((int) App\Services\Auth::id()) : 0;
?>
<header class="site-header" id="top">
    <div class="nv-container header-inner">
        <?= nv_brand_lockup(true) ?>

        <nav class="nv-nav" aria-label="<?= e(__('common.nav_label')) ?>">
            <a class="nav-link-nv" href="<?= e(url()) ?>"><?= e(__('nav.home')) ?></a>
            <a class="nav-link-nv" href="<?= e(url('courses')) ?>"><?= e(__('nav.courses')) ?></a>
            <a class="nav-link-nv" href="<?= e(url('paths')) ?>"><?= e(__('nav.paths')) ?></a>
            <a class="nav-link-nv" href="#journey"><?= e(__('nav.journey')) ?></a>
            <a class="nav-link-nv" href="#values"><?= e(__('nav.values')) ?></a>
            <?php if ($isDev): ?>
                <a class="nav-link-nv nav-link-dev" href="<?= e(url('skeleton')) ?>"><?= e(__('nav.status')) ?></a>
            <?php endif; ?>

            <?php if ($isIn): ?>
                <?php if ($canAdmin): ?>
                    <a class="nav-link-nv" href="<?= e(url('admin')) ?>"><?= e(__('nav.admin')) ?></a>
                <?php endif; ?>
                <?php if ($isStudent): ?>
                    <a class="nav-link-nv nav-link-strong" href="<?= e(url('student')) ?>"><?= e(__('nav.learning')) ?></a>
                <?php endif; ?>
                <a class="nav-link-nv<?= $isStudent ? '' : ' nav-link-strong' ?>" href="<?= e(url('account')) ?>"><?= e(__('nav.account')) ?></a>
            <?php else: ?>
                <a class="nav-link-nv" href="<?= e(url('login')) ?>"><?= e(__('nav.login')) ?></a>
                <a class="nav-link-nv nav-link-strong" href="<?= e(url('register')) ?>"><?= e(__('nav.register')) ?></a>
            <?php endif; ?>
        </nav>

        <div class="header-controls">
            <a class="icon-btn header-search-toggle" href="<?= e(url('search')) ?>" data-search-toggle
               aria-label="<?= e(__('phase14.search.submit')) ?>" aria-expanded="false">
                <?= icon('search') ?>
            </a>
            <form class="header-search" method="get" action="<?= e(url('search')) ?>" role="search" data-header-search
                  data-search-endpoint="<?= e(url('search/data')) ?>">
                <?= icon('search', 'header-search-icon') ?>
                <input type="search" name="q" maxlength="80" autocomplete="off"
                       placeholder="<?= e(__('phase14.search.placeholder')) ?>"
                       aria-label="<?= e(__('phase14.search.placeholder')) ?>"
                       data-header-search-input>
                <button type="submit" aria-label="<?= e(__('phase14.search.submit')) ?>"><?= icon('search') ?></button>
                <div class="header-search-results" data-header-search-results hidden></div>
            </form>

            <?php if ($isIn): ?>
                <a class="icon-btn header-bell" href="<?= e(url('student/notifications')) ?>"
                   aria-label="<?= e(__('phase14.notifications.title')) ?>">
                    <?= icon('bell') ?>
                    <?php if ($unread > 0): ?>
                        <span class="header-bell-count"><?= e($unread > 99 ? '99+' : (string) $unread) ?></span>
                    <?php endif; ?>
                </a>
            <?php endif; ?>

            <div class="lang-switch" role="group" aria-label="<?= e(__('common.language')) ?>">
                <?php foreach ($supported as $code => $info): ?>
                    <a class="lang-option<?= $code === $active ? ' is-active' : '' ?>"
                       href="<?= e(switch_locale_url((string) $code)) ?>"
                       hreflang="<?= e($code) ?>" lang="<?= e($code) ?>"
                       <?= $code === $active ? 'aria-current="true"' : '' ?>>
                        <?= e($info['short']) ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <button class="icon-btn theme-toggle" type="button" data-theme-toggle
                    data-label-light="<?= e(__('common.theme_to_light')) ?>"
                    data-label-dark="<?= e(__('common.theme_to_dark')) ?>"
                    aria-label="<?= e(__('common.theme_to_light')) ?>">
                <?= icon('sun', 'theme-icon theme-icon-to-light') ?>
                <?= icon('moon', 'theme-icon theme-icon-to-dark') ?>
            </button>

            <button class="icon-btn nav-toggle" type="button" data-bs-toggle="collapse"
                    data-bs-target="#nvNav" aria-controls="nvNav" aria-expanded="false"
                    aria-label="<?= e(__('common.menu')) ?>">
                <span class="nav-bars" aria-hidden="true"><span></span><span></span><span></span></span>
            </button>
        </div>
    </div>

    <div class="collapse nv-mobile" id="nvNav">
        <nav class="nv-container mobile-nav" aria-label="<?= e(__('common.nav_label')) ?>">
            <form class="mobile-search" method="get" action="<?= e(url('search')) ?>" role="search">
                <?= icon('search', 'mobile-search-icon') ?>
                <input type="search" name="q" maxlength="80" autocomplete="off"
                       placeholder="<?= e(__('phase14.search.placeholder')) ?>"
                       aria-label="<?= e(__('phase14.search.placeholder')) ?>">
                <button type="submit"><?= e(__('phase14.search.submit')) ?></button>
            </form>
            <?php if ($isIn): ?>
                <a class="mobile-link mobile-link-bell" href="<?= e(url('student/notifications')) ?>">
                    <?= icon('bell') ?><?= e(__('phase14.notifications.title')) ?>
                    <?php if ($unread > 0): ?><span class="header-bell-count"><?= e($unread > 99 ? '99+' : (string) $unread) ?></span><?php endif; ?>
                </a>
            <?php endif; ?>
            <a class="mobile-link" href="<?= e(url()) ?>"><?= e(__('nav.home')) ?></a>
            <a class="mobile-link" href="<?= e(url('courses')) ?>"><?= e(__('nav.courses')) ?></a>
            <a class="mobile-link" href="<?= e(url('paths')) ?>"><?= e(__('nav.paths')) ?></a>
            <a class="mobile-link" href="#journey"><?= e(__('nav.journey')) ?></a>
            <a class="mobile-link" href="#values"><?= e(__('nav.values')) ?></a>
            <?php if ($isDev): ?>
                <a class="mobile-link" href="<?= e(url('skeleton')) ?>"><?= e(__('nav.status')) ?></a>
            <?php endif; ?>

            <div class="mobile-auth">
                <?php if ($isIn): ?>
                    <?php if ($canAdmin): ?>
                        <a class="mobile-link" href="<?= e(url('admin')) ?>"><?= e(__('nav.admin')) ?></a>
                    <?php endif; ?>
                    <?php if ($isStudent): ?>
                        <a class="mobile-link mobile-link-strong" href="<?= e(url('student')) ?>"><?= e(__('nav.learning')) ?></a>
                    <?php endif; ?>
                    <a class="mobile-link<?= $isStudent ? '' : ' mobile-link-strong' ?>" href="<?= e(url('account')) ?>"><?= e(__('nav.account')) ?></a>
                <?php else: ?>
                    <a class="mobile-link" href="<?= e(url('login')) ?>"><?= e(__('nav.login')) ?></a>
                    <a class="mobile-link mobile-link-strong" href="<?= e(url('register')) ?>"><?= e(__('nav.register')) ?></a>
                <?php endif; ?>
            </div>
        </nav>
    </div>
</header>
