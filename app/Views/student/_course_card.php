<?php

declare(strict_types=1);

/** @var array<string, mixed> $item */
$progressLabel = (string) __('student.course.progress_label', ['title' => (string) $item['title']]);
?>
<article class="student-course-card" data-status="<?= e((string) $item['learning_status']) ?>" data-course-id="<?= (int) $item['id'] ?>">
    <a class="student-course-cover" href="<?= e((string) $item['course_url']) ?>" tabindex="-1" aria-hidden="true">
        <?php if ((string) $item['cover_url'] !== ''): ?>
            <img src="<?= e((string) $item['cover_url']) ?>" alt="" width="480" height="270" loading="lazy" decoding="async">
        <?php else: ?>
            <span class="student-course-cover-empty"><?= icon('layers') ?></span>
        <?php endif; ?>
    </a>

    <div class="student-course-body">
        <div class="student-course-top">
            <span class="badge-nv student-status is-<?= e((string) $item['learning_status']) ?>"><?= e((string) $item['status_label']) ?></span>
            <?php if ((string) $item['level_label'] !== ''): ?>
                <span class="student-course-level"><?= e((string) $item['level_label']) ?></span>
            <?php endif; ?>
        </div>

        <h3 class="student-course-title">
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
