<?php

declare(strict_types=1);

/** @var bool $supported */
/** @var array<int, array<string, mixed>> $courses */
/** @var array<string, mixed>|null $course */
/** @var array<int, array<string, mixed>> $lessons */
/** @var array<int, array<string, mixed>> $lessonStats */
/** @var array<int, array<string, mixed>> $rows */
/** @var array<string, mixed> $summary */
/** @var array<string, mixed> $filters */
/** @var bool $isAdmin */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$statusKey = static fn (string $s): string => 'attendance.statuses.' . $s;
$statusTone = static fn (string $s): string => match ($s) {
    'present' => 'ok',
    'absent'  => 'fail',
    'late'    => 'warn',
    'excused' => 'muted',
    default   => 'muted',
};
$pct = static fn ($value): string => $value === null ? '—' : ((int) $value) . '%';
$fmtDate = static function (?string $date): string {
    if ($date === null || $date === '') {
        return '';
    }
    $t = strtotime($date);
    return $t === false ? (string) $date : date('d/m/Y', $t);
};
$homeUrl = $isAdmin ? url('admin') : url('instructor');
$homeLabel = $isAdmin ? __('admin.nav.dashboard') : __('phase14.instructor.nav_dashboard');
$statsByLesson = [];
foreach ($lessonStats as $ls) {
    $statsByLesson[(int) $ls['id']] = $ls;
}
?>
<section class="section attendance-page">
    <div class="nv-container">
        <header class="student-page-head attendance-head">
            <div>
                <span class="eyebrow"><?= e(__('attendance.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('attendance.title')) ?></h1>
                <p class="section-lead"><?= e(__('attendance.lead')) ?></p>
            </div>
            <div class="attendance-head-actions">
                <a class="btn-nv btn-nv-ghost" href="<?= e($homeUrl) ?>"><?= e($homeLabel) ?></a>
                <?php if ($supported): ?>
                    <a class="btn-nv btn-nv-ghost" href="<?= e(url('attendance/export') . '?' . http_build_query(array_filter($filters, static fn ($v): bool => $v !== '' && $v !== 0))) ?>" data-attendance-export>
                        <?= e(__('attendance.export.button')) ?>
                    </a>
                <?php endif; ?>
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
            <?php if ($courses === []): ?>
                <div class="course-feedback-empty">
                    <p><?= e(__('attendance.no_courses')) ?></p>
                </div>
            <?php endif; ?>

            <div class="attendance-layout">
                <aside class="attendance-courses" aria-label="<?= e(__('attendance.courses_title')) ?>">
                    <h2><?= e(__('attendance.courses_title')) ?></h2>
                    <?php if ($courses === []): ?>
                        <p class="attendance-muted"><?= e(__('attendance.no_courses_hint')) ?></p>
                    <?php else: ?>
                        <ul class="attendance-course-list">
                            <?php foreach ($courses as $row): ?>
                                <?php $isCurrent = $course !== null && (int) $course['id'] === (int) $row['id']; ?>
                                <li>
                                    <a class="attendance-course-link<?= $isCurrent ? ' is-active' : '' ?>"
                                       href="<?= e(url('attendance') . '?course_id=' . (int) $row['id']) ?>">
                                        <strong><?= e((string) $row['title_ar']) ?></strong>
                                        <span><?= e(__('attendance.lessons_count', ['count' => (int) $row['attendance_lessons']])) ?>
                                            · <?= e(__('attendance.students_count', ['count' => (int) $row['students_count']])) ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </aside>

                <div class="attendance-main">
                    <?php if ($course !== null): ?>
                        <section class="attendance-card" aria-labelledby="attendance-lessons-title">
                            <header class="attendance-card-head">
                                <h2 id="attendance-lessons-title"><?= e((string) $course['title_ar']) ?></h2>
                                <p class="attendance-muted"><?= e(__('attendance.lessons_hint')) ?></p>
                            </header>
                            <?php if ($lessons === []): ?>
                                <p class="course-feedback-empty"><?= e(__('attendance.no_lessons')) ?></p>
                            <?php else: ?>
                                <div class="table-wrap">
                                    <table class="nv-table attendance-table">
                                        <thead>
                                            <tr>
                                                <th scope="col"><?= e(__('attendance.columns.lesson')) ?></th>
                                                <th scope="col"><?= e(__('attendance.columns.total')) ?></th>
                                                <th scope="col"><?= e(__('attendance.statuses.present')) ?></th>
                                                <th scope="col"><?= e(__('attendance.statuses.absent')) ?></th>
                                                <th scope="col"><?= e(__('attendance.statuses.late')) ?></th>
                                                <th scope="col"><?= e(__('attendance.statuses.excused')) ?></th>
                                                <th scope="col"><?= e(__('attendance.columns.percentage')) ?></th>
                                                <th scope="col"><?= e(__('attendance.columns.action')) ?></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($lessons as $lesson): ?>
                                                <?php
                                                    $ls = $statsByLesson[(int) $lesson['id']] ?? ['total' => 0, 'present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0];
                                                    $total = (int) $ls['total'];
                                                    $rate = $total > 0 ? (int) round(((int) $ls['present'] + (int) $ls['late']) / $total * 100) : null;
                                                ?>
                                                <tr>
                                                    <td>
                                                        <strong><?= e((string) $lesson['title_ar']) ?></strong>
                                                        <?php if (!empty($lesson['section_title'])): ?>
                                                            <small><?= e((string) $lesson['section_title']) ?></small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?= e((string) $total) ?></td>
                                                    <td><?= e((string) (int) $ls['present']) ?></td>
                                                    <td><?= e((string) (int) $ls['absent']) ?></td>
                                                    <td><?= e((string) (int) $ls['late']) ?></td>
                                                    <td><?= e((string) (int) $ls['excused']) ?></td>
                                                    <td><?= e($pct($rate)) ?></td>
                                                    <td>
                                                        <a class="btn-nv btn-nv-primary btn-nv-sm"
                                                           href="<?= e(url('attendance/lesson/' . (int) $lesson['id'])) ?>">
                                                            <?= e(__('attendance.open_roster')) ?>
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php endif; ?>

                    <section class="attendance-card" aria-labelledby="attendance-report-title">
                        <header class="attendance-card-head">
                            <h2 id="attendance-report-title"><?= e(__('attendance.report_title')) ?></h2>
                        </header>

                        <form class="attendance-filters" method="get" action="<?= e(url('attendance')) ?>" data-attendance-filters>
                            <input type="hidden" name="course_id" value="<?= e((string) (int) ($filters['course_id'] ?? 0)) ?>" data-course-filter>
                            <label>
                                <span><?= e(__('attendance.filters.lesson')) ?></span>
                                <select name="lesson_id">
                                    <option value="0"><?= e(__('attendance.filters.all_lessons')) ?></option>
                                    <?php foreach ($lessons as $lesson): ?>
                                        <option value="<?= e((string) (int) $lesson['id']) ?>" <?= (int) ($filters['lesson_id'] ?? 0) === (int) $lesson['id'] ? 'selected' : '' ?>>
                                            <?= e((string) $lesson['title_ar']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span><?= e(__('attendance.filters.status')) ?></span>
                                <select name="status">
                                    <option value=""><?= e(__('attendance.filters.all_statuses')) ?></option>
                                    <?php foreach (\App\Services\Attendance::STATUSES as $status): ?>
                                        <option value="<?= e($status) ?>" <?= (string) ($filters['status'] ?? '') === $status ? 'selected' : '' ?>>
                                            <?= e(__($statusKey($status))) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>
                                <span><?= e(__('attendance.filters.from')) ?></span>
                                <input type="text" inputmode="numeric" placeholder="dd/mm/yyyy" dir="ltr"
                                       value="<?= e($fmtDate((string) ($filters['from'] ?? ''))) ?>" data-nv-date="from">
                                <input type="hidden" name="from" value="<?= e((string) ($filters['from'] ?? '')) ?>" data-nv-date-iso="from">
                            </label>
                            <label>
                                <span><?= e(__('attendance.filters.to')) ?></span>
                                <input type="text" inputmode="numeric" placeholder="dd/mm/yyyy" dir="ltr"
                                       value="<?= e($fmtDate((string) ($filters['to'] ?? ''))) ?>" data-nv-date="to">
                                <input type="hidden" name="to" value="<?= e((string) ($filters['to'] ?? '')) ?>" data-nv-date-iso="to">
                            </label>
                            <label class="attendance-filter-search">
                                <span><?= e(__('attendance.filters.search')) ?></span>
                                <input type="search" name="search" value="<?= e((string) ($filters['search'] ?? '')) ?>"
                                       placeholder="<?= e(__('attendance.filters.search_placeholder')) ?>">
                            </label>
                            <div class="attendance-filter-actions">
                                <button class="btn-nv btn-nv-primary btn-nv-sm" type="submit"><?= e(__('attendance.filters.apply')) ?></button>
                                <a class="btn-nv btn-nv-ghost btn-nv-sm" href="<?= e(url('attendance')) ?>"><?= e(__('attendance.filters.reset')) ?></a>
                            </div>
                        </form>

                        <?php if ($summary['total'] > 0): ?>
                            <div class="attendance-summary attendance-summary-compact">
                                <div class="attendance-stat">
                                    <span><?= e(__('attendance.columns.percentage')) ?></span>
                                    <strong><?= e($pct($summary['percentage'])) ?></strong>
                                </div>
                                <div class="attendance-stat">
                                    <span><?= e(__('attendance.statuses.present')) ?></span>
                                    <strong><?= e((string) (int) $summary['present']) ?></strong>
                                </div>
                                <div class="attendance-stat">
                                    <span><?= e(__('attendance.statuses.absent')) ?></span>
                                    <strong><?= e((string) (int) $summary['absent']) ?></strong>
                                </div>
                                <div class="attendance-stat">
                                    <span><?= e(__('attendance.statuses.late')) ?></span>
                                    <strong><?= e((string) (int) $summary['late']) ?></strong>
                                </div>
                                <div class="attendance-stat">
                                    <span><?= e(__('attendance.statuses.excused')) ?></span>
                                    <strong><?= e((string) (int) $summary['excused']) ?></strong>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if ($rows === []): ?>
                            <p class="course-feedback-empty"><?= e(__('attendance.empty_report')) ?></p>
                        <?php else: ?>
                            <div class="table-wrap">
                                <table class="nv-table attendance-table">
                                    <thead>
                                        <tr>
                                            <th scope="col"><?= e(__('attendance.export.date')) ?></th>
                                            <th scope="col"><?= e(__('attendance.export.student')) ?></th>
                                            <th scope="col"><?= e(__('attendance.export.course')) ?></th>
                                            <th scope="col"><?= e(__('attendance.export.lesson')) ?></th>
                                            <th scope="col"><?= e(__('attendance.export.status')) ?></th>
                                            <th scope="col"><?= e(__('attendance.export.notes')) ?></th>
                                            <th scope="col"><?= e(__('attendance.export.instructor')) ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($rows as $row): ?>
                                            <?php $st = (string) $row['status']; ?>
                                            <tr>
                                                <td dir="ltr"><?= e($fmtDate((string) $row['attendance_date'])) ?></td>
                                                <td>
                                                    <strong><?= e(trim((string) $row['first_name'] . ' ' . (string) $row['last_name'])) ?></strong>
                                                    <small><?= e((string) $row['email']) ?></small>
                                                </td>
                                                <td><?= e((string) $row['course_title']) ?></td>
                                                <td><?= e((string) $row['lesson_title']) ?></td>
                                                <td><span class="attendance-badge attendance-badge-<?= e($statusTone($st)) ?>"><?= e(__($statusKey($st))) ?></span></td>
                                                <td><?= e((string) ($row['notes'] ?? '')) ?></td>
                                                <td><?= e(trim((string) ($row['instructor_first'] ?? '') . ' ' . (string) ($row['instructor_last'] ?? ''))) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
