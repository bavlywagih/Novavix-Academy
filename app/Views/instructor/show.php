<?php

declare(strict_types=1);

/** @var array<string, mixed> $profile */
/** @var string $headline */

$localizedProfile = static function (string $field): string {
    $ar = (string) ($profile['profile'][$field . '_ar'] ?? '');
    $en = (string) ($profile['profile'][$field . '_en'] ?? '');

    return locale() === 'ar' ? $ar : ($en !== '' ? $en : $ar);
};
$specialties = $localizedProfile('specialties');
$experience  = $localizedProfile('experience');
$specialtyList = array_values(array_filter(array_map(
    static fn (string $part): string => trim($part),
    preg_split('/[,،\n]+/u', $specialties) ?: []
)));
$courseCount = (int) ($profile['course_count'] ?? 0);
$pathCount   = count((array) ($profile['paths'] ?? []));
?>
<section class="section instructor-public">
    <div class="nv-container">
        <header class="instructor-hero">
            <span class="instructor-avatar" aria-hidden="true"><?= e((string) $profile['initials']) ?></span>
            <div class="instructor-hero-body">
                <span class="eyebrow"><?= e(__('phase14.instructor.public_eyebrow')) ?></span>
                <h1 class="section-title"><?= e((string) $profile['name']) ?></h1>
                <?php if ($headline !== ''): ?>
                    <p class="instructor-headline"><?= e($headline) ?></p>
                <?php endif; ?>
                <?php if ((string) $profile['bio'] !== ''): ?>
                    <p class="section-lead"><?= e((string) $profile['bio']) ?></p>
                <?php endif; ?>
                <?php if ($specialtyList !== []): ?>
                    <div class="instructor-chips">
                        <?php foreach ($specialtyList as $specialty): ?>
                            <span class="badge-nv"><?= e($specialty) ?></span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <dl class="instructor-stats">
                    <div>
                        <dt><?= e(__('phase14.instructor.public_courses')) ?></dt>
                        <dd><?= e((string) $courseCount) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('phase14.instructor.metrics.students')) ?></dt>
                        <dd><?= e((string) (int) $profile['students']) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('phase14.instructor.metrics.rating')) ?></dt>
                        <dd>
                            <?php if ($profile['rating'] === null): ?>
                                <?= e(__('phase14.common.not_available')) ?>
                            <?php else: ?>
                                <?= e(number_format((float) $profile['rating']['average'], 1)) ?>
                                <small>(<?= e((string) (int) $profile['rating']['count']) ?>)</small>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div>
                        <dt><?= e(__('phase14.instructor.public_paths')) ?></dt>
                        <dd><?= e((string) $pathCount) ?></dd>
                    </div>
                </dl>
            </div>
        </header>

        <?php if ($experience !== ''): ?>
            <section class="workspace-section" aria-labelledby="instructor-experience-title">
                <header class="workspace-section-head">
                    <h2 id="instructor-experience-title"><?= e(__('phase14.instructor.public_experience')) ?></h2>
                </header>
                <p class="instructor-experience"><?= nl2br(e($experience)) ?></p>
            </section>
        <?php endif; ?>

        <section class="workspace-section" aria-labelledby="instructor-public-courses-title">
            <header class="workspace-section-head">
                <h2 id="instructor-public-courses-title"><?= e(__('phase14.instructor.public_courses')) ?></h2>
            </header>
            <?php if ((array) $profile['courses'] === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.instructor.no_courses')) ?></p>
            <?php else: ?>
                <div class="course-grid">
                    <?php foreach ((array) $profile['courses'] as $item): ?>
                        <?php require __DIR__ . '/../courses/_card.php'; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <?php if ((array) $profile['paths'] !== []): ?>
            <section class="workspace-section" aria-labelledby="instructor-public-paths-title">
                <header class="workspace-section-head">
                    <h2 id="instructor-public-paths-title"><?= e(__('phase14.instructor.public_paths')) ?></h2>
                </header>
                <ul class="workspace-list">
                    <?php foreach ((array) $profile['paths'] as $path): ?>
                        <li>
                            <a href="<?= e((string) $path['url']) ?>">
                                <span class="workspace-list-title"><?= e((string) $path['title']) ?></span>
                                <small><?= e((string) (int) $path['count']) ?> <?= e(__('phase14.instructor.courses_short')) ?></small>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</section>
