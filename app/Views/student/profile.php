<?php

declare(strict_types=1);

/** @var string $active */
/** @var array<string, mixed> $user */
/** @var string $roleLabel */
/** @var array<string, string> $old */
/** @var array<string, string> $errors */
/** @var string $joined */

$old    = $old ?? [];
$errors = $errors ?? [];
?>
<section class="section student-page student-profile-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('student.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('student.profile.title')) ?></h1>
                <p class="section-lead"><?= e(__('student.profile.lead')) ?></p>
            </div>
            <div class="student-hero-actions">
                <a class="btn btn-ghost" href="<?= e(url('account')) ?>">
                    <?= icon('lock', 'btn-icon') ?><?= e(__('student.profile.account_link')) ?>
                </a>
            </div>
        </header>

        <?php require __DIR__ . '/_nav.php'; ?>

        <div class="student-meta">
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
                <span class="meta-label"><?= e(__('auth.account.joined')) ?></span>
                <strong dir="ltr"><?= e($joined) ?></strong>
            </div>
        </div>

        <?php require __DIR__ . '/../partials/form-errors.php'; ?>

        <div class="student-profile-grid">
            <section class="auth-card" aria-labelledby="student-profile-title">
                <h2 id="student-profile-title" class="auth-card-title"><?= e(__('student.profile.details_title')) ?></h2>
                <p class="auth-card-lead"><?= e(__('student.profile.details_lead')) ?></p>

                <form method="post" action="<?= e(url('student/profile')) ?>" class="auth-form" novalidate>
                    <?= csrf_field() ?>

                    <div class="auth-row">
                        <div class="field-nv">
                            <label for="student_first_name"><?= e(__('auth.fields.first_name')) ?></label>
                            <input id="student_first_name" name="first_name" value="<?= e($old['first_name'] ?? '') ?>"
                                   autocomplete="given-name" required
                                   <?= isset($errors['first_name']) ? 'aria-invalid="true"' : '' ?>>
                        </div>
                        <div class="field-nv">
                            <label for="student_last_name"><?= e(__('auth.fields.last_name')) ?></label>
                            <input id="student_last_name" name="last_name" value="<?= e($old['last_name'] ?? '') ?>"
                                   autocomplete="family-name" required
                                   <?= isset($errors['last_name']) ? 'aria-invalid="true"' : '' ?>>
                        </div>
                    </div>

                    <div class="field-nv">
                        <label for="student_phone"><?= e(__('auth.fields.phone')) ?> <small>(<?= e(__('auth.fields.optional')) ?>)</small></label>
                        <input id="student_phone" name="phone" type="tel" value="<?= e($old['phone'] ?? '') ?>"
                               autocomplete="tel" inputmode="tel"
                               <?= isset($errors['phone']) ? 'aria-invalid="true"' : '' ?>>
                    </div>

                    <div class="field-nv">
                        <label for="student_bio"><?= e(__('auth.fields.bio')) ?> <small>(<?= e(__('auth.fields.optional')) ?>)</small></label>
                        <textarea id="student_bio" name="bio" rows="4" maxlength="500"
                                  <?= isset($errors['bio']) ? 'aria-invalid="true"' : '' ?>><?= e($old['bio'] ?? '') ?></textarea>
                    </div>

                    <button class="btn btn-nv" type="submit"><?= e(__('auth.account.save')) ?></button>
                </form>
            </section>

            <section class="auth-card" aria-labelledby="student-password-title">
                <h2 id="student-password-title" class="auth-card-title"><?= e(__('auth.account.password_title')) ?></h2>
                <p class="auth-card-lead"><?= e(__('auth.account.password_lead')) ?></p>

                <form method="post" action="<?= e(url('student/password')) ?>" class="auth-form" novalidate>
                    <?= csrf_field() ?>

                    <div class="field-nv">
                        <label for="student_current_password"><?= e(__('auth.fields.current_password')) ?></label>
                        <input id="student_current_password" name="current_password" type="password"
                               autocomplete="current-password" required
                               <?= isset($errors['current_password']) ? 'aria-invalid="true"' : '' ?>>
                    </div>

                    <div class="field-nv">
                        <label for="student_new_password"><?= e(__('auth.fields.new_password')) ?></label>
                        <input id="student_new_password" name="new_password" type="password"
                               autocomplete="new-password" required
                               <?= isset($errors['new_password']) ? 'aria-invalid="true"' : '' ?>>
                        <small><?= e(__('auth.register.password_hint')) ?></small>
                    </div>

                    <div class="field-nv">
                        <label for="student_password_confirmation"><?= e(__('auth.fields.password_confirmation')) ?></label>
                        <input id="student_password_confirmation" name="password_confirmation" type="password"
                               autocomplete="new-password" required
                               <?= isset($errors['password_confirmation']) ? 'aria-invalid="true"' : '' ?>>
                    </div>

                    <button class="btn btn-nv" type="submit"><?= e(__('auth.account.change_password')) ?></button>
                </form>
            </section>
        </div>
    </div>
</section>
