<?php

declare(strict_types=1);

/** @var bool $supported */
/** @var array<int, array<string, mixed>> $records */
/** @var array<string, mixed> $summary */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$active = 'attendance';
require __DIR__ . '/_nav.php';
$fmtDate = static function (?string $value): string {
    if ($value === null || $value === '') {
        return '';
    }
    $t = strtotime($value);
    return $t === false ? (string) $value : date('d/m/Y', $t);
};
$statusKey = static fn (string $s): string => 'attendance.statuses.' . $s;
$statusTone = static fn (string $s): string => match ($s) {
    'present' => 'ok',
    'absent'  => 'fail',
    'late'    => 'warn',
    'excused' => 'muted',
    default   => 'muted',
};
$pct = static fn ($value): string => $value === null ? '—' : ((int) $value) . '%';
?>
<section class="section student-page student-attendance-page">
    <div class="nv-container">
        <header class="student-hero">
            <div class="student-hero-copy">
                <span class="eyebrow"><?= e(__('student.attendance.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('student.attendance.title')) ?></h1>
                <p class="section-lead"><?= e(__('student.attendance.lead')) ?></p>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <?php if (!$supported): ?>
            <div class="course-feedback-empty"><p><?= e(__('attendance.unavailable')) ?></p></div>
        <?php else: ?>
            <div class="attendance-summary">
                <div class="attendance-stat attendance-stat-main">
                    <span><?= e(__('student.attendance.summary.percentage')) ?></span>
                    <strong><?= e($pct($summary['percentage'] ?? null)) ?></strong>
                    <small><?= e(__('student.attendance.summary.total', ['count' => (int) ($summary['total'] ?? 0)])) ?></small>
                </div>
                <div class="attendance-stat">
                    <span><?= e(__('attendance.statuses.present')) ?></span>
                    <strong><?= e((string) (int) ($summary['present'] ?? 0)) ?></strong>
                </div>
                <div class="attendance-stat">
                    <span><?= e(__('attendance.statuses.absent')) ?></span>
                    <strong><?= e((string) (int) ($summary['absent'] ?? 0)) ?></strong>
                </div>
                <div class="attendance-stat">
                    <span><?= e(__('attendance.statuses.late')) ?></span>
                    <strong><?= e((string) (int) ($summary['late'] ?? 0)) ?></strong>
                </div>
                <div class="attendance-stat">
                    <span><?= e(__('attendance.statuses.excused')) ?></span>
                    <strong><?= e((string) (int) ($summary['excused'] ?? 0)) ?></strong>
                </div>
            </div>

            <?php if (!empty($summary['courses'])): ?>
                <section class="attendance-card" aria-labelledby="student-attendance-courses-title">
                    <header class="attendance-card-head">
                        <h2 id="student-attendance-courses-title"><?= e(__('student.attendance.by_course')) ?></h2>
                    </header>
                    <div class="table-wrap">
                        <table class="nv-table attendance-table">
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('attendance.export.course')) ?></th>
                                    <th scope="col"><?= e(__('attendance.columns.percentage')) ?></th>
                                    <th scope="col"><?= e(__('attendance.statuses.present')) ?></th>
                                    <th scope="col"><?= e(__('attendance.statuses.absent')) ?></th>
                                    <th scope="col"><?= e(__('attendance.statuses.late')) ?></th>
                                    <th scope="col"><?= e(__('attendance.statuses.excused')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ((array) $summary['courses'] as $course): ?>
                                    <tr>
                                        <td><strong><?= e((string) $course['title_ar']) ?></strong></td>
                                        <td><?= e($pct($course['percentage'] ?? 0)) ?></td>
                                        <td><?= e((string) (int) $course['present']) ?></td>
                                        <td><?= e((string) (int) $course['absent']) ?></td>
                                        <td><?= e((string) (int) $course['late']) ?></td>
                                        <td><?= e((string) (int) $course['excused']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>

            <section class="attendance-card" aria-labelledby="student-attendance-log-title">
                <header class="attendance-card-head">
                    <h2 id="student-attendance-log-title"><?= e(__('student.attendance.log_title')) ?></h2>
                </header>
                <?php if ($records === []): ?>
                    <div class="course-feedback-empty">
                        <p><?= e(__('student.attendance.empty')) ?></p>
                    </div>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="nv-table attendance-table">
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('attendance.export.date')) ?></th>
                                    <th scope="col"><?= e(__('attendance.export.course')) ?></th>
                                    <th scope="col"><?= e(__('attendance.export.lesson')) ?></th>
                                    <th scope="col"><?= e(__('attendance.export.status')) ?></th>
                                    <th scope="col"><?= e(__('attendance.export.instructor')) ?></th>
                                    <th scope="col"><?= e(__('attendance.export.notes')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($records as $row): ?>
                                    <?php $st = (string) $row['status']; ?>
                                    <tr>
                                        <td dir="ltr"><?= e($fmtDate((string) $row['attendance_date'])) ?></td>
                                        <td><?= e((string) $row['course_title']) ?></td>
                                        <td><?= e((string) $row['lesson_title']) ?></td>
                                        <td><span class="attendance-badge attendance-badge-<?= e($statusTone($st)) ?>"><?= e(__($statusKey($st))) ?></span></td>
                                        <td><?= e(trim((string) ($row['instructor_first'] ?? '') . ' ' . (string) ($row['instructor_last'] ?? ''))) ?></td>
                                        <td><?= e((string) ($row['notes'] ?? '')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</section>
