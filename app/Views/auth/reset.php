<?php

declare(strict_types=1);

/** @var string $token */
/** @var bool $valid */
/** @var array<string, string> $errors */

$token  = $token ?? '';
$valid  = (bool) ($valid ?? false);
$errors = $errors ?? [];
?>
<section class="auth-page">
    <div class="nv-container auth-shell auth-shell-narrow">
        <div class="auth-copy">
            <span class="eyebrow">Novavix Academy</span>
            <h1 class="section-title">
                <?= e($valid ? __('auth.reset.title') : __('auth.reset.invalid_title')) ?>
            </h1>
            <p class="section-lead">
                <?= e($valid ? __('auth.reset.lead') : __('auth.reset.invalid_lead')) ?>
            </p>
        </div>

        <div class="auth-card">
            <?php require __DIR__ . '/../partials/form-errors.php'; ?>

            <?php if ($valid): ?>
                <form method="post" action="<?= e(url('reset-password')) ?>" class="auth-form" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="token" value="<?= e($token) ?>">

                    <div class="field-nv">
                        <label for="password"><?= e(__('auth.fields.new_password')) ?></label>
                        <input id="password" name="password" type="password"
                               autocomplete="new-password" required
                               <?= isset($errors['password']) ? 'aria-invalid="true"' : '' ?>>
                        <small><?= e(__('auth.register.password_hint')) ?></small>
                    </div>

                    <div class="field-nv">
                        <label for="password_confirmation"><?= e(__('auth.fields.password_confirmation')) ?></label>
                        <input id="password_confirmation" name="password_confirmation" type="password"
                               autocomplete="new-password" required
                               <?= isset($errors['password_confirmation']) ? 'aria-invalid="true"' : '' ?>>
                    </div>

                    <button class="btn btn-nv auth-submit" type="submit"><?= e(__('auth.reset.submit')) ?></button>
                </form>
            <?php else: ?>
                <div class="auth-actions">
                    <a class="btn btn-nv" href="<?= e(url('forgot-password')) ?>"><?= e(__('auth.reset.request_new')) ?></a>
                </div>
            <?php endif; ?>

            <a class="auth-back" href="<?= e(url('login')) ?>"><?= e(__('auth.reset.back')) ?></a>
        </div>
    </div>
</section>
