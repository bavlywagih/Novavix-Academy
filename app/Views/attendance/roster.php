<?php

declare(strict_types=1);

/** @var array<string, mixed> $roster */
/** @var array<string, mixed> $lesson */
/** @var string $date */
/** @var array<int, string> $dates */
/** @var bool $isAdmin */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$students = (array) ($roster['students'] ?? []);
$stats = (array) ($roster['stats'] ?? []);
$fmtDate = static function (string $value): string {
    $t = strtotime($value);
    return $t === false ? $value : date('d/m/Y', $t);
};
$statuses = \App\Services\Attendance::STATUSES;
$backUrl = url('attendance') . '?course_id=' . (int) $lesson['course_id'];
?>
<section class="section attendance-page">
    <div class="nv-container">
        <header class="student-page-head attendance-head">
            <div>
                <span class="eyebrow"><?= e(__('attendance.roster.eyebrow')) ?></span>
                <h1 class="section-title"><?= e((string) $lesson['title_ar']) ?></h1>
                <p class="section-lead"><?= e((string) $lesson['course_title']) ?> · <?= e(__('attendance.roster.date_label')) ?>: <span dir="ltr"><?= e($fmtDate($date)) ?></span></p>
            </div>
            <div class="attendance-head-actions">
                <a class="btn-nv btn-nv-ghost" href="<?= e($backUrl) ?>"><?= e(__('attendance.roster.back')) ?></a>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <div class="attendance-card attendance-date-card">
            <form class="attendance-date-form" method="get" action="<?= e(url('attendance/lesson/' . (int) $lesson['id'])) ?>" data-attendance-date-form>
                <label>
                    <span><?= e(__('attendance.roster.date_label')) ?></span>
                    <span class="attendance-date-input">
                        <input type="text" inputmode="numeric" placeholder="dd/mm/yyyy" dir="ltr"
                               value="<?= e($fmtDate($date)) ?>" data-nv-date="roster">
                        <input type="hidden" name="date" value="<?= e($date) ?>" data-nv-date-iso="roster">
                        <button class="btn-nv btn-nv-ghost btn-nv-sm" type="submit"><?= e(__('attendance.roster.open_date')) ?></button>
                    </span>
                </label>
            </form>
            <?php if ($dates !== []): ?>
                <div class="attendance-recent-dates">
                    <span><?= e(__('attendance.roster.recent_dates')) ?>:</span>
                    <?php foreach ($dates as $d): ?>
                        <a class="attendance-date-chip<?= $d === $date ? ' is-active' : '' ?>" href="<?= e(url('attendance/lesson/' . (int) $lesson['id']) . '?date=' . rawurlencode($d)) ?>" dir="ltr"><?= e($fmtDate($d)) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="attendance-summary attendance-summary-compact">
            <div class="attendance-stat">
                <span><?= e(__('attendance.statuses.present')) ?></span>
                <strong data-stat="present"><?= e((string) (int) ($stats['present'] ?? 0)) ?></strong>
            </div>
            <div class="attendance-stat">
                <span><?= e(__('attendance.statuses.absent')) ?></span>
                <strong data-stat="absent"><?= e((string) (int) ($stats['absent'] ?? 0)) ?></strong>
            </div>
            <div class="attendance-stat">
                <span><?= e(__('attendance.statuses.late')) ?></span>
                <strong data-stat="late"><?= e((string) (int) ($stats['late'] ?? 0)) ?></strong>
            </div>
            <div class="attendance-stat">
                <span><?= e(__('attendance.statuses.excused')) ?></span>
                <strong data-stat="excused"><?= e((string) (int) ($stats['excused'] ?? 0)) ?></strong>
            </div>
            <div class="attendance-stat">
                <span><?= e(__('attendance.roster.unrecorded')) ?></span>
                <strong data-stat="unrecorded"><?= e((string) (int) ($stats['unrecorded'] ?? 0)) ?></strong>
            </div>
        </div>

        <?php if ($students === []): ?>
            <div class="course-feedback-empty">
                <p><?= e(__('attendance.roster.no_students')) ?></p>
            </div>
        <?php else: ?>
            <form method="post" action="<?= e(url('attendance/lesson/' . (int) $lesson['id'] . '/save')) ?>" data-attendance-form novalidate>
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="date" value="<?= e($date) ?>">

                <div class="attendance-toolbar">
                    <div class="attendance-bulk">
                        <button class="btn-nv btn-nv-ghost btn-nv-sm" type="button" data-attendance-bulk="present"><?= e(__('attendance.roster.all_present')) ?></button>
                        <button class="btn-nv btn-nv-ghost btn-nv-sm" type="button" data-attendance-bulk="absent"><?= e(__('attendance.roster.all_absent')) ?></button>
                        <button class="btn-nv btn-nv-ghost btn-nv-sm" type="button" data-attendance-bulk="clear"><?= e(__('attendance.roster.clear_all')) ?></button>
                    </div>
                    <span class="attendance-save-state" data-attendance-state role="status" aria-live="polite"><?= e(__('attendance.roster.state_saved')) ?></span>
                    <button class="btn-nv btn-nv-primary" type="submit" data-attendance-save><?= e(__('attendance.roster.save')) ?></button>
                </div>

                <div class="table-wrap">
                    <table class="nv-table attendance-table attendance-roster-table">
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('attendance.columns.student')) ?></th>
                                <th scope="col"><?= e(__('attendance.columns.status')) ?></th>
                                <th scope="col"><?= e(__('attendance.columns.notes')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($students as $student): ?>
                                <?php
                                    $sid = (int) $student['id'];
                                    $name = trim((string) $student['first_name'] . ' ' . (string) $student['last_name']);
                                    $current = (string) ($student['status'] ?? '');
                                    $initials = mb_substr($name, 0, 1, 'UTF-8');
                                ?>
                                <tr data-student-row="<?= e((string) $sid) ?>">
                                    <td>
                                        <span class="attendance-student">
                                            <span class="attendance-avatar" aria-hidden="true"><?= e($initials) ?></span>
                                            <span>
                                                <strong><?= e($name) ?></strong>
                                                <small><?= e((string) $student['email']) ?></small>
                                                <?php if (!empty($student['record_id'])): ?>
                                                    <small class="attendance-recorded-meta">
                                                        <?= e(__('attendance.roster.recorded_at')) ?>:
                                                        <span dir="ltr"><?= e(date('d/m/Y H:i', strtotime((string) $student['recorded_at']))) ?></span>
                                                    </small>
                                                <?php endif; ?>
                                            </span>
                                        </span>
                                    </td>
                                    <td>
                                        <select name="status[<?= e((string) $sid) ?>]" class="attendance-status-select" aria-label="<?= e(__('attendance.columns.status')) ?> — <?= e($name) ?>" data-attendance-status>
                                            <option value=""><?= e(__('attendance.roster.not_recorded')) ?></option>
                                            <?php foreach ($statuses as $status): ?>
                                                <option value="<?= e($status) ?>" <?= $current === $status ? 'selected' : '' ?>>
                                                    <?= e(__('attendance.statuses.' . $status)) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td>
                                        <input type="text" name="notes[<?= e((string) $sid) ?>]" maxlength="255"
                                               value="<?= e((string) ($student['notes'] ?? '')) ?>"
                                               placeholder="<?= e(__('attendance.roster.notes_placeholder')) ?>"
                                               aria-label="<?= e(__('attendance.columns.notes')) ?> — <?= e($name) ?>" data-attendance-note>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="attendance-save-bar">
                    <span class="attendance-save-state" data-attendance-state-bottom role="status" aria-live="polite"><?= e(__('attendance.roster.state_saved')) ?></span>
                    <button class="btn-nv btn-nv-primary" type="submit"><?= e(__('attendance.roster.save')) ?></button>
                    <a class="btn-nv btn-nv-ghost" href="<?= e($backUrl) ?>"><?= e(__('attendance.roster.back')) ?></a>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>
