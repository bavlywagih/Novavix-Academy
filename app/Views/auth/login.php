<?php

declare(strict_types=1);

/** @var array<string, string> $old */
/** @var array<string, string> $errors */
/** @var string $next */

$old    = $old ?? ['email' => ''];
$errors = $errors ?? [];
$next   = $next ?? '';
?>
<section class="auth-page">
    <div class="nv-container auth-shell">
        <div class="auth-copy">
            <span class="eyebrow">Novavix Academy</span>
            <h1 class="section-title"><?= e(__('auth.login.title')) ?></h1>
            <p class="section-lead"><?= e(__('auth.login.lead')) ?></p>
        </div>

        <div class="auth-card">
            <?php require __DIR__ . '/../partials/form-errors.php'; ?>

            <form method="post" action="<?= e(url('login')) ?>" class="auth-form" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="next" value="<?= e($next) ?>">

                <div class="field-nv">
                    <label for="email"><?= e(__('auth.fields.email')) ?></label>
                    <input id="email" name="email" type="email" value="<?= e($old['email'] ?? '') ?>"
                           autocomplete="email" inputmode="email" required
                           <?= isset($errors['email']) ? 'aria-invalid="true"' : '' ?>>
                </div>

                <div class="field-nv">
                    <label for="password"><?= e(__('auth.fields.password')) ?></label>
                    <input id="password" name="password" type="password"
                           autocomplete="current-password" required
                           <?= isset($errors['password']) ? 'aria-invalid="true"' : '' ?>>
                </div>

                <div class="auth-inline">
                    <a href="<?= e(url('forgot-password')) ?>"><?= e(__('auth.login.forgot')) ?></a>
                </div>

                <button class="btn btn-nv auth-submit" type="submit"><?= e(__('auth.login.submit')) ?></button>
            </form>

            <p class="auth-switch">
                <?= e(__('auth.login.no_account')) ?>
                <a href="<?= e(url('register')) ?>"><?= e(__('auth.login.register')) ?></a>
            </p>

            <a class="auth-back" href="<?= e(url()) ?>"><?= icon('home', 'btn-icon') ?><?= e(__('auth.login.back_home')) ?></a>
        </div>
    </div>
</section>
