<?php

declare(strict_types=1);

/** @var string $active */
/** @var bool $canViewUsers */
$active       = $active ?? '';
$canViewUsers = (bool) ($canViewUsers ?? false);
?>
<nav class="admin-subnav" aria-label="<?= e(__('admin.nav.label')) ?>">
    <a class="admin-subnav-link<?= $active === 'dashboard' ? ' is-active' : '' ?>"
       href="<?= e(url('admin')) ?>"
       <?= $active === 'dashboard' ? 'aria-current="page"' : '' ?>>
        <?= icon('shield', 'admin-subnav-icon') ?>
        <span><?= e(__('admin.nav.dashboard')) ?></span>
    </a>
    <?php if ($canViewUsers): ?>
        <a class="admin-subnav-link<?= $active === 'users' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/users')) ?>"
           <?= $active === 'users' ? 'aria-current="page"' : '' ?>>
            <?= icon('users', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.users')) ?></span>
        </a>
    <?php endif; ?>
</nav>
