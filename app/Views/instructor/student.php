<?php

declare(strict_types=1);

/** @var array<string, mixed> $detail */
/** @var string $studentName */

$student   = (array) ($detail['student'] ?? []);
$courses   = (array) ($detail['courses'] ?? []);
$assignments = (array) ($detail['assignments'] ?? []);
$metrics   = (array) ($detail['metrics'] ?? []);
$localized = static function (array $row, string $field): string {
    $ar = (string) ($row[$field . '_ar'] ?? '');
    $en = (string) ($row[$field . '_en'] ?? '');

    return locale() === 'ar' ? $ar : ($en !== '' ? $en : $ar);
};
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y', $time);
};
$num = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
?>
<section class="section instructor-dashboard instructor-student">
    <div class="nv-container">
        <?php require __DIR__ . '/_nav.php'; ?>

        <header class="student-page-head">
            <span class="eyebrow"><?= e(__('phase14.instructor.student.eyebrow')) ?></span>
            <h1 class="section-title"><?= e($studentName !== '' ? $studentName : __('phase14.instructor.student.unknown')) ?></h1>
            <p class="section-lead"><?= e(__('phase14.instructor.student.lead')) ?></p>
            <p class="student-muted">
                <?= e(__('phase14.instructor.student.joined')) ?>:
                <?= e($fmtDate($student['created_at'] ?? null) ?: '—') ?>
                <span aria-hidden="true">·</span>
                <a href="<?= e(url('instructor')) ?>"><?= e(__('phase14.instructor.student.back')) ?></a>
            </p>
        </header>

        <div class="metric-grid">
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.student.metrics.courses')) ?></span>
                <strong><?= (int) ($metrics['courses'] ?? 0) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.student.metrics.completed_courses')) ?></span>
                <strong><?= (int) ($metrics['completed_courses'] ?? 0) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.student.metrics.lessons')) ?></span>
                <strong><?= (int) ($metrics['completed_lessons'] ?? 0) ?> / <?= (int) ($metrics['total_lessons'] ?? 0) ?></strong>
            </article>
            <article class="metric-card">
                <span class="metric-label"><?= e(__('phase14.instructor.student.metrics.progress')) ?></span>
                <strong><?= (int) ($metrics['percent'] ?? 0) ?>%</strong>
            </article>
        </div>

        <section class="workspace-section" aria-labelledby="instructor-student-courses-title">
            <header class="workspace-section-head">
                <h2 id="instructor-student-courses-title"><?= e(__('phase14.instructor.student.courses')) ?></h2>
            </header>
            <?php if ($courses === []): ?>
                <p class="insight-empty"><?= e(__('phase14.instructor.student.courses_empty')) ?></p>
            <?php else: ?>
                <div class="insight-table-wrap">
                    <table class="nv-table">
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('phase14.instructor.table.course')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.student.table.enrolled')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.student.table.last_activity')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.table.progress')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.student.table.status')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courses as $course): ?>
                                <tr>
                                    <td>
                                        <a class="insight-course-link" href="<?= e(url('courses/' . (string) $course['slug'])) ?>">
                                            <?= e($localized($course, 'title')) ?>
                                        </a>
                                        <small><?= (int) $course['completed_lessons'] ?> / <?= (int) $course['lesson_count'] ?></small>
                                    </td>
                                    <td><?= e($fmtDate($course['enrolled_at'] ?? null)) ?></td>
                                    <td><?= e($fmtDate($course['last_activity_at'] ?? null) ?: '—') ?></td>
                                    <td>
                                        <span class="insight-progress">
                                            <span class="student-progress student-progress-sm" role="progressbar"
                                                  aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) $course['percent'] ?>">
                                                <span style="width: <?= (int) $course['percent'] ?>%"></span>
                                            </span>
                                            <small><?= (int) $course['percent'] ?>%</small>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($course['completed_at'] !== null): ?>
                                            <span class="badge-nv ok"><?= e(__('phase14.instructor.student.status_completed')) ?></span>
                                        <?php elseif ((int) $course['percent'] > 0): ?>
                                            <span class="badge-nv warn"><?= e(__('phase14.instructor.student.status_progress')) ?></span>
                                        <?php else: ?>
                                            <span class="badge-nv"><?= e(__('phase14.instructor.student.status_not_started')) ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="workspace-section" aria-labelledby="instructor-student-assignments-title">
            <header class="workspace-section-head">
                <h2 id="instructor-student-assignments-title"><?= e(__('phase14.instructor.student.assignments')) ?></h2>
            </header>
            <?php if ($assignments === []): ?>
                <p class="insight-empty"><?= e(__('phase14.instructor.student.assignments_empty')) ?></p>
            <?php else: ?>
                <div class="insight-table-wrap">
                    <table class="nv-table">
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('phase14.insights.table.assignment')) ?></th>
                                <th scope="col"><?= e(__('phase14.insights.table.course')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.student.table.attempts')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.student.table.score')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.student.table.graded')) ?></th>
                                <th scope="col"><?= e(__('phase14.instructor.student.table.feedback')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($assignments as $assignment): ?>
                                <tr>
                                    <td><?= e($localized($assignment, 'title')) ?></td>
                                    <td>
                                        <a class="insight-course-link" href="<?= e(url('courses/' . (string) $assignment['slug'])) ?>">
                                            <?= e($localized($assignment, 'course_title')) ?>
                                        </a>
                                    </td>
                                    <td><?= (int) $assignment['attempt_count'] ?></td>
                                    <td>
                                        <?php if ($assignment['best_score'] !== null): ?>
                                            <span class="badge-nv ok" dir="ltr"><?= e($num($assignment['best_score'])) ?> / <?= e($num($assignment['max_score'])) ?></span>
                                        <?php else: ?>
                                            <span class="badge-nv warn"><?= e(__('student.assignments.pending_grade')) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($fmtDate($assignment['graded_at'] ?? null) ?: '—') ?></td>
                                    <td>
                                        <?php if ((string) ($assignment['feedback'] ?? '') !== ''): ?>
                                            <small><?= e(mb_substr((string) $assignment['feedback'], 0, 120)) ?><?= mb_strlen((string) $assignment['feedback']) > 120 ? '…' : '' ?></small>
                                        <?php else: ?>
                                            <span class="student-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
</section>
