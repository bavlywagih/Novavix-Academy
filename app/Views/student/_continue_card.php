<?php

declare(strict_types=1);

/** @var array<string, mixed> $item */
$progressLabel = (string) __('student.course.progress_label', ['title' => (string) $item['title']]);
?>
<article class="student-continue-card" data-status="<?= e((string) $item['learning_status']) ?>">
    <a class="student-continue-cover" href="<?= e((string) $item['continue_url']) ?>" tabindex="-1" aria-hidden="true">
        <?php if ((string) $item['cover_url'] !== ''): ?>
            <img src="<?= e((string) $item['cover_url']) ?>" alt="" width="320" height="180" loading="lazy" decoding="async">
        <?php else: ?>
            <span class="student-course-cover-empty"><?= icon('layers') ?></span>
        <?php endif; ?>
    </a>

    <div class="student-continue-body">
        <span class="student-continue-label"><?= e(__('student.dashboard.resume_label')) ?></span>
        <h3 class="student-continue-title">
            <a href="<?= e((string) $item['course_url']) ?>"><?= e((string) $item['title']) ?></a>
        </h3>
        <?php if ((string) $item['instructor_name'] !== ''): ?>
            <p class="student-course-instructor">
                <small><?= e(__('course_public.instructor')) ?></small>
                <span><?= e((string) $item['instructor_name']) ?></span>
            </p>
        <?php endif; ?>

        <div class="student-progress" role="progressbar" aria-valuenow="<?= (int) $item['percent'] ?>"
             aria-valuemin="0" aria-valuemax="100" aria-label="<?= e($progressLabel) ?>">
            <span class="student-progress-bar" style="width: <?= (int) $item['percent'] ?>%"></span>
        </div>

        <div class="student-course-meta">
            <strong><?= (int) $item['percent'] ?>%</strong>
            <span><?= e((string) $item['progress_text']) ?></span>
        </div>

        <a class="btn btn-nv student-course-cta" href="<?= e((string) $item['continue_url']) ?>">
            <?= icon('play', 'btn-icon') ?>
            <span><?= e((string) $item['continue_label']) ?></span>
        </a>
    </div>
</article>
