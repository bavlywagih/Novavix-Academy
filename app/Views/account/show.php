<?php

declare(strict_types=1);

/** @var array<string, mixed> $user */
/** @var array{name: string, label_ar: string, label_en: string} $role */
/** @var string $roleLabel */
/** @var string $statusLabel */
/** @var array<string, string> $old */
/** @var array<string, string> $errors */
/** @var bool $canAdmin */
/** @var string $joined */
/** @var array<string, mixed>|null $google */
/** @var bool $googleConfigured */

$old    = $old ?? [];
$errors = $errors ?? [];
$google = $google ?? null;
$googleConfigured = $googleConfigured ?? false;
?>
<section class="account-page">
    <div class="nv-container account-shell">
        <header class="account-head">
            <div>
                <span class="eyebrow"><?= e(__('auth.account.title')) ?></span>
                <h1 class="section-title"><?= e(__('auth.account.title')) ?></h1>
                <p class="section-lead"><?= e(__('auth.account.lead')) ?></p>
            </div>

            <div class="account-actions">
                <?php if ($canAdmin): ?>
                    <a class="btn btn-ghost" href="<?= e(url('admin')) ?>"><?= icon('shield', 'btn-icon') ?><?= e(__('auth.account.admin_link')) ?></a>
                <?php endif; ?>
                <form method="post" action="<?= e(url('logout')) ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <button class="btn btn-ghost" type="submit"><?= icon('lock', 'btn-icon') ?><?= e(__('auth.account.logout')) ?></button>
                </form>
            </div>
        </header>

        <?php require __DIR__ . '/../partials/form-errors.php'; ?>

        <div class="account-meta">
            <div>
                <span class="meta-label"><?= e(__('auth.fields.email')) ?></span>
                <strong dir="ltr"><?= e((string) $user['email']) ?></strong>
                <small><?= e(__('auth.account.email_note')) ?></small>
            </div>
            <div>
                <span class="meta-label"><?= e(__('auth.account.role')) ?></span>
                <strong><?= e($roleLabel) ?></strong>
            </div>
            <div>
                <span class="meta-label"><?= e(__('auth.account.status')) ?></span>
                <span class="badge-nv <?= (string) $user['status'] === 'active' ? 'ok' : 'fail' ?>"><?= e($statusLabel) ?></span>
            </div>
            <div>
                <span class="meta-label"><?= e(__('auth.account.joined')) ?></span>
                <strong dir="ltr"><?= e($joined) ?></strong>
            </div>
        </div>

        <div class="account-grid">
            <section class="auth-card" aria-labelledby="profile-title">
                <h2 id="profile-title" class="auth-card-title"><?= e(__('auth.account.profile_title')) ?></h2>
                <p class="auth-card-lead"><?= e(__('auth.account.profile_lead')) ?></p>

                <form method="post" action="<?= e(url('account/profile')) ?>" class="auth-form" novalidate>
                    <?= csrf_field() ?>

                    <div class="auth-row">
                        <div class="field-nv">
                            <label for="first_name"><?= e(__('auth.fields.first_name')) ?></label>
                            <input id="first_name" name="first_name" value="<?= e($old['first_name'] ?? '') ?>"
                                   autocomplete="given-name" required
                                   <?= isset($errors['first_name']) ? 'aria-invalid="true"' : '' ?>>
                        </div>
                        <div class="field-nv">
                            <label for="last_name"><?= e(__('auth.fields.last_name')) ?></label>
                            <input id="last_name" name="last_name" value="<?= e($old['last_name'] ?? '') ?>"
                                   autocomplete="family-name" required
                                   <?= isset($errors['last_name']) ? 'aria-invalid="true"' : '' ?>>
                        </div>
                    </div>

                    <div class="field-nv">
                        <label for="phone"><?= e(__('auth.fields.phone')) ?> <small>(<?= e(__('auth.fields.optional')) ?>)</small></label>
                        <input id="phone" name="phone" type="tel" value="<?= e($old['phone'] ?? '') ?>"
                               autocomplete="tel" inputmode="tel"
                               <?= isset($errors['phone']) ? 'aria-invalid="true"' : '' ?>>
                    </div>

                    <div class="field-nv">
                        <label for="bio"><?= e(__('auth.fields.bio')) ?> <small>(<?= e(__('auth.fields.optional')) ?>)</small></label>
                        <textarea id="bio" name="bio" rows="4" maxlength="500"
                                  <?= isset($errors['bio']) ? 'aria-invalid="true"' : '' ?>><?= e($old['bio'] ?? '') ?></textarea>
                    </div>

                    <button class="btn btn-nv" type="submit"><?= e(__('auth.account.save')) ?></button>
                </form>
            </section>

            <section class="auth-card" aria-labelledby="password-title">
                <h2 id="password-title" class="auth-card-title"><?= e(__('auth.account.password_title')) ?></h2>
                <p class="auth-card-lead"><?= e(__('auth.account.password_lead')) ?></p>

                <form method="post" action="<?= e(url('account/password')) ?>" class="auth-form" novalidate>
                    <?= csrf_field() ?>

                    <div class="field-nv">
                        <label for="current_password"><?= e(__('auth.fields.current_password')) ?></label>
                        <input id="current_password" name="current_password" type="password"
                               autocomplete="current-password" required
                               <?= isset($errors['current_password']) ? 'aria-invalid="true"' : '' ?>>
                    </div>

                    <div class="field-nv">
                        <label for="new_password"><?= e(__('auth.fields.new_password')) ?></label>
                        <input id="new_password" name="new_password" type="password"
                               autocomplete="new-password" required
                               <?= isset($errors['new_password']) ? 'aria-invalid="true"' : '' ?>>
                        <small><?= e(__('auth.register.password_hint')) ?></small>
                    </div>

                    <div class="field-nv">
                        <label for="password_confirmation"><?= e(__('auth.fields.password_confirmation')) ?></label>
                        <input id="password_confirmation" name="password_confirmation" type="password"
                               autocomplete="new-password" required
                               <?= isset($errors['password_confirmation']) ? 'aria-invalid="true"' : '' ?>>
                    </div>

                    <button class="btn btn-nv" type="submit"><?= e(__('auth.account.change_password')) ?></button>
                </form>
            </section>

            <section class="auth-card account-card-wide" aria-labelledby="google-title">
                <h2 id="google-title" class="auth-card-title"><?= e(__('auth.google.account_title')) ?></h2>
                <p class="auth-card-lead"><?= e(__('auth.google.account_lead')) ?></p>

                <?php if ($google !== null): ?>
                    <div class="google-account-status">
                        <span class="badge-nv ok"><?= e(__('auth.google.linked')) ?></span>
                        <strong dir="ltr"><?= e((string) ($google['email'] ?? $user['email'])) ?></strong>
                    </div>
                    <p class="google-account-meta">
                        <?= e(__('auth.google.linked_on')) ?>:
                        <span dir="ltr"><?= e(date('Y-m-d', strtotime((string) $google['linked_at']))) ?></span>
                    </p>

                    <form method="post" action="<?= e(url('account/google/unlink')) ?>" class="auth-form google-unlink" novalidate>
                        <?= csrf_field() ?>

                        <div class="field-nv">
                            <label for="google_current_password"><?= e(__('auth.fields.current_password')) ?></label>
                            <input id="google_current_password" name="current_password" type="password"
                                   autocomplete="current-password" required>
                        </div>

                        <button class="btn btn-ghost" type="submit"><?= e(__('auth.google.unlink')) ?></button>
                        <small><?= e(__('auth.google.unlink_hint')) ?></small>
                    </form>
                <?php elseif ($googleConfigured): ?>
                    <div class="google-account-status">
                        <span class="badge-nv warn"><?= e(__('auth.google.not_linked')) ?></span>
                    </div>
                    <form method="post" action="<?= e(url('account/google/link')) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <button class="btn btn-nv" type="submit"><?= e(__('auth.google.link')) ?></button>
                    </form>
                <?php else: ?>
                    <div class="google-account-status">
                        <span class="badge-nv warn"><?= e(__('auth.google.not_linked')) ?></span>
                    </div>
                    <p class="google-account-meta"><?= e(__('auth.google.errors.not_configured')) ?></p>
                <?php endif; ?>
            </section>
        </div>
    </div>
</section>
