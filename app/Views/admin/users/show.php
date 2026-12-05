<?php

declare(strict_types=1);

/** @var array<string, mixed> $user */
/** @var bool $canViewUsers */

$status = (array) ($user['status'] ?? []);
$tone   = (string) ($status['tone'] ?? '');
$phone  = $user['phone'] ?? null;
$bio    = $user['bio'] ?? null;
$arrow  = is_rtl() ? '→' : '←';
?>
<section class="account-page admin-users-page admin-detail-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'users';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <div class="admin-detail">
            <a class="admin-detail-back" href="<?= e(url('admin/users')) ?>">
                <span aria-hidden="true"><?= e($arrow) ?></span>
                <?= e(__('admin.users.detail.back')) ?>
            </a>

            <article class="auth-card admin-detail-head">
                <span class="admin-user-avatar admin-detail-avatar" aria-hidden="true">
                    <?= e((string) ($user['initial'] ?? '?')) ?>
                </span>
                <div class="admin-detail-identity">
                    <h1 class="section-title admin-detail-title" tabindex="-1">
                        <?= e((string) ($user['name'] ?? '')) ?>
                    </h1>
                    <div class="admin-detail-badges">
                        <span class="badge-nv"><?= e((string) ($user['role'] ?? '')) ?></span>
                        <span class="badge-nv<?= $tone !== '' ? ' ' . e($tone) : '' ?>">
                            <?= e((string) ($status['label'] ?? '')) ?>
                        </span>
                    </div>
                </div>
            </article>

            <div class="admin-detail-grid">
                <section class="auth-card admin-detail-card">
                    <h2 class="auth-card-title"><?= e(__('admin.users.detail.contact')) ?></h2>
                    <dl class="admin-detail-list">
                        <div class="admin-detail-row">
                            <dt><?= e(__('admin.users.columns.user')) ?></dt>
                            <dd dir="ltr">
                                <a class="admin-detail-email"
                                   href="mailto:<?= e((string) ($user['email'] ?? '')) ?>">
                                    <?= e((string) ($user['email'] ?? '')) ?>
                                </a>
                            </dd>
                        </div>

                        <div class="admin-detail-row">
                            <dt><?= e(__('admin.users.detail.phone')) ?></dt>
                            <dd>
                                <?php if ($phone === null): ?>
                                    <span class="admin-detail-empty"><?= e(__('admin.users.detail.not_provided')) ?></span>
                                <?php else: ?>
                                    <span dir="ltr"><?= e((string) $phone) ?></span>
                                <?php endif; ?>
                            </dd>
                        </div>

                        <div class="admin-detail-row admin-detail-row-block">
                            <dt><?= e(__('admin.users.detail.bio')) ?></dt>
                            <dd class="admin-detail-bio"><?php if ($bio === null): ?><span class="admin-detail-empty"><?= e(__('admin.users.detail.not_provided')) ?></span><?php else: ?><?= e((string) $bio) ?><?php endif; ?></dd>
                        </div>
                    </dl>
                </section>

                <section class="auth-card admin-detail-card">
                    <h2 class="auth-card-title"><?= e(__('admin.users.detail.account')) ?></h2>
                    <dl class="admin-detail-list">
                        <div class="admin-detail-row">
                            <dt><?= e(__('admin.users.columns.role')) ?></dt>
                            <dd><?= e((string) ($user['role'] ?? '')) ?></dd>
                        </div>
                        <div class="admin-detail-row">
                            <dt><?= e(__('admin.users.columns.status')) ?></dt>
                            <dd><?= e((string) ($status['label'] ?? '')) ?></dd>
                        </div>
                        <div class="admin-detail-row">
                            <dt><?= e(__('admin.users.columns.joined')) ?></dt>
                            <dd class="admin-date"><?= e((string) ($user['joined'] ?? '')) ?></dd>
                        </div>
                        <div class="admin-detail-row">
                            <dt><?= e(__('admin.users.columns.last_login')) ?></dt>
                            <dd class="admin-date"><?= e((string) ($user['last_login'] ?? '')) ?></dd>
                        </div>
                    </dl>
                </section>
            </div>
        </div>
    </div>
</section>
