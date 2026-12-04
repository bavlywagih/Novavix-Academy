<?php

declare(strict_types=1);

/** @var array<string, string> $old */
/** @var array<string, string> $errors */

$old    = $old ?? ['first_name' => '', 'last_name' => '', 'email' => ''];
$errors = $errors ?? [];
?>
<section class="auth-page">
    <div class="nv-container auth-shell">
        <div class="auth-copy">
            <span class="eyebrow">Novavix Academy</span>
            <h1 class="section-title"><?= e(__('auth.register.title')) ?></h1>
            <p class="section-lead"><?= e(__('auth.register.lead')) ?></p>
        </div>

        <div class="auth-card">
            <?php require __DIR__ . '/../partials/form-errors.php'; ?>

            <form method="post" action="<?= e(url('register')) ?>" class="auth-form" novalidate>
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
                    <label for="email"><?= e(__('auth.fields.email')) ?></label>
                    <input id="email" name="email" type="email" value="<?= e($old['email'] ?? '') ?>"
                           autocomplete="email" inputmode="email" required
                           <?= isset($errors['email']) ? 'aria-invalid="true"' : '' ?>>
                </div>

                <div class="field-nv">
                    <label for="password"><?= e(__('auth.fields.password')) ?></label>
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

                <button class="btn btn-nv auth-submit" type="submit"><?= e(__('auth.register.submit')) ?></button>
            </form>

            <p class="auth-switch">
                <?= e(__('auth.register.have_account')) ?>
                <a href="<?= e(url('login')) ?>"><?= e(__('auth.register.login')) ?></a>
            </p>
        </div>
    </div>
</section>
