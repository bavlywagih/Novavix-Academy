<?php

declare(strict_types=1);

/** @var array<string, string> $old */
/** @var array<string, string> $errors */
/** @var string $next */

$old    = $old ?? ['first_name' => '', 'last_name' => '', 'email' => ''];
$errors = $errors ?? [];
$next   = $next ?? '';
$nextQuery = $next !== '' ? '?next=' . rawurlencode($next) : '';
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

            <a class="google-btn" href="<?= e(url('auth/google') . $nextQuery) ?>">
                <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">
                    <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.54-.19-2.27H12v4.51h6.47a5.53 5.53 0 0 1-2.4 3.63v3h3.88c2.27-2.09 3.54-5.17 3.54-8.87z"/>
                    <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.88-3c-1.08.72-2.45 1.16-4.05 1.16-3.13 0-5.78-2.11-6.73-4.96H1.29v3.09A11.99 11.99 0 0 0 12 24z"/>
                    <path fill="#FBBC05" d="M5.27 14.29A7.2 7.2 0 0 1 4.89 12c0-.8.14-1.57.38-2.29V6.62H1.29A12 12 0 0 0 0 12c0 1.94.46 3.77 1.29 5.38l3.98-3.09z"/>
                    <path fill="#EA4335" d="M12 4.75c1.76 0 3.34.6 4.58 1.79l3.44-3.44C17.95 1.19 15.24 0 12 0 7.31 0 3.25 2.69 1.29 6.62l3.98 3.09C6.22 6.86 8.87 4.75 12 4.75z"/>
                </svg>
                <span><?= e(__('auth.google.continue')) ?></span>
            </a>

            <div class="auth-divider"><span><?= e(__('auth.google.or')) ?></span></div>

            <form method="post" action="<?= e(url('register')) ?>" class="auth-form" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="next" value="<?= e($next) ?>">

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
                <a href="<?= e(url('login') . $nextQuery) ?>"><?= e(__('auth.register.login')) ?></a>
            </p>
        </div>
    </div>
</section>
