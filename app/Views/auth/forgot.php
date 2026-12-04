<?php

declare(strict_types=1);

/** @var array<string, string> $old */
/** @var array<string, string> $errors */

$old    = $old ?? ['email' => ''];
$errors = $errors ?? [];
?>
<section class="auth-page">
    <div class="nv-container auth-shell auth-shell-narrow">
        <div class="auth-copy">
            <span class="eyebrow">Novavix Academy</span>
            <h1 class="section-title"><?= e(__('auth.forgot.title')) ?></h1>
            <p class="section-lead"><?= e(__('auth.forgot.lead')) ?></p>
        </div>

        <div class="auth-card">
            <?php require __DIR__ . '/../partials/form-errors.php'; ?>

            <form method="post" action="<?= e(url('forgot-password')) ?>" class="auth-form" novalidate>
                <?= csrf_field() ?>

                <div class="field-nv">
                    <label for="email"><?= e(__('auth.fields.email')) ?></label>
                    <input id="email" name="email" type="email" value="<?= e($old['email'] ?? '') ?>"
                           autocomplete="email" inputmode="email" required
                           <?= isset($errors['email']) ? 'aria-invalid="true"' : '' ?>>
                </div>

                <button class="btn btn-nv auth-submit" type="submit"><?= e(__('auth.forgot.submit')) ?></button>
            </form>

            <a class="auth-back" href="<?= e(url('login')) ?>"><?= e(__('auth.forgot.back')) ?></a>
        </div>
    </div>
</section>
