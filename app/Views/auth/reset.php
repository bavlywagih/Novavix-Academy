<?php

declare(strict_types=1);

/** @var string $token */
/** @var bool $invalid */
/** @var array<string, string> $errors */

$token   = (string) ($token ?? '');
$invalid = (bool) ($invalid ?? false);
$errors  = $errors ?? [];
?>
<section class="auth-page">
    <div class="nv-container auth-shell auth-shell-narrow">
        <div class="auth-copy">
            <span class="eyebrow">Novavix Academy</span>
            <h1 class="section-title">
                <?= e($invalid ? __('auth.reset.invalid_title') : __('auth.reset.title')) ?>
            </h1>
            <p class="section-lead">
                <?= e($invalid ? __('auth.reset.invalid_lead') : __('auth.reset.lead')) ?>
            </p>
        </div>

        <div class="auth-card">
            <?php require __DIR__ . '/../partials/form-errors.php'; ?>

            <?php if ($invalid): ?>
                <div class="auth-actions">
                    <a class="btn btn-nv" href="<?= e(url('forgot-password')) ?>"><?= e(__('auth.reset.request_new')) ?></a>
                </div>
            <?php else: ?>
                <div class="auth-actions" id="reset-missing" hidden>
                    <p class="section-lead"><?= e(__('auth.reset.invalid_lead')) ?></p>
                    <a class="btn btn-nv" href="<?= e(url('forgot-password')) ?>"><?= e(__('auth.reset.request_new')) ?></a>
                </div>

                <form id="reset-form" method="post" action="<?= e(url('reset-password')) ?>" class="auth-form" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" id="reset-token" name="token" value="<?= e($token) ?>">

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

                <noscript>
                    <p class="section-lead"><?= e(__('auth.reset.invalid_lead')) ?></p>
                </noscript>

                <script nonce="<?= e(csp_nonce()) ?>">
                    (function () {
                        var input = document.getElementById('reset-token');
                        var form = document.getElementById('reset-form');
                        var missing = document.getElementById('reset-missing');

                        if (!input || !form) {
                            return;
                        }

                        var hash = window.location.hash || '';
                        var match = /(?:^#|&)token=([a-f0-9]{64})$/.exec(hash);

                        if (input.value === '' && match) {
                            input.value = match[1];

                            // Keep the fragment when switching language, then
                            // remove it from the visible address/history.
                            var links = document.querySelectorAll('.lang-option');
                            for (var i = 0; i < links.length; i++) {
                                links[i].href += hash;
                            }

                            if (window.history && window.history.replaceState) {
                                window.history.replaceState(null, '', window.location.pathname + window.location.search);
                            }
                        } else if (input.value === '') {
                            form.hidden = true;
                            if (missing) {
                                missing.hidden = false;
                            }
                        }
                    })();
                </script>
            <?php endif; ?>

            <a class="auth-back" href="<?= e(url('login')) ?>"><?= e(__('auth.reset.back')) ?></a>
        </div>
    </div>
</section>
