<?php

declare(strict_types=1);

/** @var string $roleLabel */
/** @var array<int, string> $permissions */
/** @var bool $canViewUsers */
?>
<section class="account-page">
    <div class="nv-container account-shell">
        <?php
        $active = 'dashboard';
        require __DIR__ . '/partials/nav.php';
        ?>

        <header class="account-head">
            <div>
                <span class="eyebrow">Novavix Academy</span>
                <h1 class="section-title"><?= e(__('auth.admin.title')) ?></h1>
                <p class="section-lead"><?= e(__('auth.admin.lead')) ?></p>
            </div>
            <div class="account-actions">
                <?php if ($canViewUsers): ?>
                    <a class="btn btn-nv" href="<?= e(url('admin/users')) ?>"><?= icon('users', 'btn-icon') ?><?= e(__('admin.nav.users')) ?></a>
                <?php endif; ?>
                <a class="btn btn-ghost" href="<?= e(url('account')) ?>"><?= icon('users', 'btn-icon') ?><?= e(__('auth.admin.back')) ?></a>
            </div>
        </header>

        <div class="account-grid">
            <section class="auth-card">
                <h2 class="auth-card-title"><?= e(__('auth.admin.role')) ?></h2>
                <p class="admin-role"><?= e($roleLabel) ?></p>
            </section>

            <section class="auth-card">
                <h2 class="auth-card-title"><?= e(__('auth.admin.permissions')) ?></h2>
                <ul class="permission-list">
                    <?php foreach ($permissions as $permission): ?>
                        <li><?= icon('check', 'point-icon') ?><span><?= e($permission) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        </div>
    </div>
</section>
