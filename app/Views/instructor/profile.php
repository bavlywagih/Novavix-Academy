<?php

declare(strict_types=1);

/** @var array<string, mixed> $own */
/** @var bool $available */

$profile = (array) ($own['profile'] ?? []);
$user    = (array) ($own['user'] ?? []);
$name    = trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? ''));
?>
<section class="section instructor-profile">
    <div class="nv-container">
        <?php require __DIR__ . '/_nav.php'; ?>

        <header class="student-page-head">
            <span class="eyebrow"><?= e(__('phase14.instructor.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('phase14.instructor.profile_title')) ?></h1>
            <p class="section-lead"><?= e(__('phase14.instructor.profile_lead')) ?></p>
        </header>

        <?php if (!$available): ?>
            <div class="course-feedback-empty"><p><?= e(__('phase14.common.unavailable')) ?></p></div>
        <?php else: ?>
            <div class="workspace-section">
                <header class="workspace-section-head">
                    <h2><?= e($name !== '' ? $name : __('phase14.instructor.default_name')) ?></h2>
                </header>
                <?php if ((string) ($user['bio'] ?? '') !== ''): ?>
                    <p><?= e((string) $user['bio']) ?></p>
                <?php endif; ?>

                <form class="feedback-form" method="post" action="<?= e(url('instructor/profile')) ?>">
                    <?= csrf_field() ?>
                    <div class="form-grid">
                        <div>
                            <label class="form-label" for="headline-ar"><?= e(__('phase14.instructor.fields.headline_ar')) ?></label>
                            <input class="form-control" id="headline-ar" type="text" name="headline_ar" maxlength="300" value="<?= e((string) ($profile['headline_ar'] ?? '')) ?>">
                        </div>
                        <div>
                            <label class="form-label" for="headline-en"><?= e(__('phase14.instructor.fields.headline_en')) ?></label>
                            <input class="form-control" id="headline-en" type="text" name="headline_en" maxlength="300" value="<?= e((string) ($profile['headline_en'] ?? '')) ?>">
                        </div>
                        <div>
                            <label class="form-label" for="specialties-ar"><?= e(__('phase14.instructor.fields.specialties_ar')) ?></label>
                            <textarea class="form-control" id="specialties-ar" name="specialties_ar" rows="3" maxlength="300"><?= e((string) ($profile['specialties_ar'] ?? '')) ?></textarea>
                            <p class="form-help"><?= e(__('phase14.instructor.fields.specialties_help')) ?></p>
                        </div>
                        <div>
                            <label class="form-label" for="specialties-en"><?= e(__('phase14.instructor.fields.specialties_en')) ?></label>
                            <textarea class="form-control" id="specialties-en" name="specialties_en" rows="3" maxlength="300"><?= e((string) ($profile['specialties_en'] ?? '')) ?></textarea>
                        </div>
                        <div>
                            <label class="form-label" for="experience-ar"><?= e(__('phase14.instructor.fields.experience_ar')) ?></label>
                            <textarea class="form-control" id="experience-ar" name="experience_ar" rows="5" maxlength="1000"><?= e((string) ($profile['experience_ar'] ?? '')) ?></textarea>
                        </div>
                        <div>
                            <label class="form-label" for="experience-en"><?= e(__('phase14.instructor.fields.experience_en')) ?></label>
                            <textarea class="form-control" id="experience-en" name="experience_en" rows="5" maxlength="1000"><?= e((string) ($profile['experience_en'] ?? '')) ?></textarea>
                        </div>
                    </div>
                    <button class="btn btn-nv" type="submit"><?= e(__('phase14.instructor.save')) ?></button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</section>
