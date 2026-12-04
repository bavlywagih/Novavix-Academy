<?php

declare(strict_types=1);

/** @var string $roleLabel */
/** @var array<int, string> $permissions */
?>
<section class="account-page">
    <div class="nv-container account-shell">
        <header class="account-head">
            <div>
                <span class="eyebrow">Novavix Academy</span>
                <h1 class="section-title"><?= e(__('auth.admin.title')) ?></h1>
                <p class="section-lead"><?= e(__('auth.admin.lead')) ?></p>
            </div>
            <a class="btn btn-ghost" href="<?= e(url('account')) ?>"><?= icon('users', 'btn-icon') ?><?= e(__('auth.admin.back')) ?></a>
        </header>

        <div class="account-grid">
            <section class="auth-card">
                <h2 class="auth-card-title"><?= e(__('auth.admin.role')) ?></h2>
                <p class="admin-role"><?= e($roleLabel) ?></p>
                <div class="alert-nv ok" role="status">
                    <strong><?= e(__('auth.admin.phase')) ?></strong>
                </div>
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
