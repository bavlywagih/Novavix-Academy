<?php

declare(strict_types=1);

/** @var array<string, mixed> $course */
/** @var string $area */
/** @var string $base */
/** @var array{q: string, class: string, sort: string, page: int, per_page: int, days: int, low: int, near: int} $filters */
/** @var array<string, mixed> $list */
/** @var array<string, mixed> $dashboard */
/** @var string $active */

$available = (bool) ($list['available'] ?? false);
$items = (array) ($list['items'] ?? []);
$counts = (array) ($list['counts'] ?? []);
$metrics = (array) ($dashboard['metrics'] ?? []);
$distribution = (array) ($dashboard['distribution'] ?? []);
$thresholds = (array) ($list['thresholds'] ?? []);
$days = (int) ($filters['days'] ?? 30);
$low = (int) ($filters['low'] ?? 25);
$near = (int) ($filters['near'] ?? 80);
$courseId = (int) $course['id'];
$courseTitle = (string) $course['title'];
$isAdmin = $area === 'admin';
$studentsUrl = url($base . '/students');
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
$duration = static function (int $seconds): string {
    if ($seconds <= 0) {
        return '0';
    }

    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);

    if ($hours > 0) {
        return __('course_students.duration.hours_minutes', [
            'hours'   => (string) $hours,
            'minutes' => (string) $minutes,
        ]);
    }

    if ($minutes > 0) {
        return __('course_students.duration.minutes', ['minutes' => (string) $minutes]);
    }

    return __('course_students.duration.seconds', ['seconds' => (string) ($seconds % 60)]);
};
$accessLabel = static function (array $row): string {
    $status = (string) $row['enrollment_status'];
    $source = (string) $row['enrollment_source'];
    $statusLabel = in_array($status, ['active', 'completed'], true)
        ? __('course_students.access.status.' . $status)
        : $status;
    $sourceLabel = in_array($source, ['self', 'purchase'], true)
        ? __('course_students.access.source.' . $source)
        : $source;

    return trim($statusLabel . ' · ' . $sourceLabel, ' ·');
};
$query = array_filter([
    'q'        => (string) $filters['q'],
    'class'    => (string) $filters['class'] !== 'all' ? (string) $filters['class'] : '',
    'sort'     => (string) $filters['sort'] !== 'activity' ? (string) $filters['sort'] : '',
    'per_page' => (int) $filters['per_page'] !== 20 ? (string) $filters['per_page'] : '',
    'days'     => (int) $filters['days'] !== 30 ? (string) $filters['days'] : '',
    'low'      => (int) $filters['low'] !== 25 ? (string) $filters['low'] : '',
    'near'     => (int) $filters['near'] !== 80 ? (string) $filters['near'] : '',
], static fn (string $value): bool => $value !== '');
$exportUrl = url($base . '/students/export') . ($query !== [] ? '?' . http_build_query($query) : '');
$resetUrl = $studentsUrl;
$pageUrl = static function (int $page) use ($studentsUrl, $query): string {
    $params = $query;
    $params['page'] = $page;

    return $studentsUrl . '?' . http_build_query($params);
};
$total = (int) ($list['filtered'] ?? 0);
$firstRow = $total > 0 ? ((int) $list['page'] - 1) * (int) $list['per_page'] + 1 : 0;
$lastRow = min($total, (int) $list['page'] * (int) $list['per_page']);
$classOptions = [
    'all'             => __('course_students.filters.classes.all'),
    'active'          => __('course_students.filters.classes.active'),
    'low_activity'    => __('course_students.filters.classes.low_activity'),
    'inactive'        => __('course_students.filters.classes.inactive'),
    'not_started'     => __('course_students.filters.classes.not_started'),
    'unknown'         => __('course_students.filters.classes.unknown'),
    'completed'       => __('course_students.filters.classes.completed'),
    'in_progress'     => __('course_students.filters.classes.in_progress'),
    'low_progress'    => __('course_students.filters.classes.low_progress'),
    'near_completion' => __('course_students.filters.classes.near_completion'),
];
$sortOptions = [
    'activity'      => __('course_students.filters.sorts.activity'),
    'activity_asc'  => __('course_students.filters.sorts.activity_asc'),
    'progress_desc' => __('course_students.filters.sorts.progress_desc'),
    'progress_asc'  => __('course_students.filters.sorts.progress_asc'),
    'name'          => __('course_students.filters.sorts.name'),
    'enrolled'      => __('course_students.filters.sorts.enrolled'),
];
$chartMax = 0;
foreach ((array) ($dashboard['activity'] ?? []) as $point) {
    $chartMax = max($chartMax, (int) $point['count']);
}
$distributionLabels = [
    'zero' => __('course_students.distribution.zero'),
    'q1'   => __('course_students.distribution.q1'),
    'q2'   => __('course_students.distribution.q2'),
    'q3'   => __('course_students.distribution.q3'),
    'q4'   => __('course_students.distribution.q4'),
    'full' => __('course_students.distribution.full'),
];
$studentTotal = max(1, (int) ($metrics['students'] ?? 0));
?>
<section class="account-page course-students-page<?= $isAdmin ? ' admin-courses-page' : ' instructor-dashboard' ?>">
    <div class="nv-container<?= $isAdmin ? ' admin-shell' : '' ?>">
        <?php if ($isAdmin): ?>
            <?php require __DIR__ . '/../admin/partials/nav.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/../instructor/_nav.php'; ?>
        <?php endif; ?>

        <header class="student-page-head course-students-head">
            <div>
                <span class="eyebrow"><?= e(__('course_students.eyebrow')) ?></span>
                <h1 class="section-title"><?= e($courseTitle) ?></h1>
                <p class="section-lead"><?= e(__('course_students.lead')) ?></p>
                <p class="student-muted">
                    <?= e(__('course_students.course_status')) ?>:
                    <span class="badge-nv <?= (string) $course['status'] === 'published' ? 'ok' : 'warn' ?>">
                        <?= e(__('admin.courses.status.' . (string) $course['status'], [])) ?>
                    </span>
                    <span aria-hidden="true">·</span>
                    <?= e(__('course_students.total_label', ['count' => (string) (int) ($metrics['students'] ?? 0)])) ?>
                </p>
            </div>
            <div class="account-actions course-students-actions">
                <a class="btn btn-ghost" href="<?= e(url($isAdmin ? 'admin/courses/' . $courseId . '/content' : 'instructor')) ?>">
                    <?= e($isAdmin ? __('course_students.back_content') : __('course_students.back_dashboard')) ?>
                </a>
                <button class="btn btn-ghost" type="button" data-cs-print>
                    <?= e(__('course_students.print')) ?>
                </button>
                <a class="btn btn-nv" href="<?= e($exportUrl) ?>">
                    <?= e(__('course_students.export')) ?>
                </a>
            </div>
        </header>

        <div class="cs-print-only">
            <h1><?= e(__('course_students.print_report', ['course' => $courseTitle])) ?></h1>
            <p><?= e(__('course_students.printed_at', ['date' => date('d/m/Y H:i')])) ?></p>
        </div>

        <?php if (!$available): ?>
            <div class="admin-state admin-state-error course-students-unavailable" role="alert">
                <div>
                    <strong><?= e(__('course_students.unavailable.title')) ?></strong>
                    <p><?= e(__('course_students.unavailable.lead')) ?></p>
                </div>
            </div>
        <?php else: ?>
            <div class="metric-grid course-students-metrics">
                <article class="metric-card">
                    <span class="metric-label"><?= e(__('course_students.metrics.students')) ?></span>
                    <strong><?= e((string) (int) ($metrics['students'] ?? 0)) ?></strong>
                </article>
                <article class="metric-card">
                    <span class="metric-label"><?= e(__('course_students.metrics.active', ['days' => (string) $days])) ?></span>
                    <strong><?= e((string) (int) ($metrics['active'] ?? 0)) ?></strong>
                </article>
                <article class="metric-card">
                    <span class="metric-label"><?= e(__('course_students.metrics.inactive')) ?></span>
                    <strong><?= e((string) (int) ($metrics['inactive'] ?? 0)) ?></strong>
                </article>
                <article class="metric-card">
                    <span class="metric-label"><?= e(__('course_students.metrics.not_started')) ?></span>
                    <strong><?= e((string) (int) ($metrics['not_started'] ?? 0)) ?></strong>
                </article>
                <article class="metric-card">
                    <span class="metric-label"><?= e(__('course_students.metrics.completed')) ?></span>
                    <strong><?= e((string) (int) ($metrics['completed'] ?? 0)) ?></strong>
                </article>
                <article class="metric-card">
                    <span class="metric-label"><?= e(__('course_students.metrics.avg_progress')) ?></span>
                    <strong><?= e((string) $metrics['avg_progress']) ?>%</strong>
                </article>
            </div>

            <div class="course-students-grid">
                <section class="workspace-section course-students-panel" aria-labelledby="cs-activity-title">
                    <header class="workspace-section-head">
                        <div>
                            <h2 id="cs-activity-title"><?= e(__('course_students.activity_title')) ?></h2>
                            <p class="student-muted"><?= e(__('course_students.activity_lead', ['days' => (string) $days])) ?></p>
                        </div>
                    </header>
                    <?php $activity = (array) ($dashboard['activity'] ?? []); ?>
                    <?php if ($activity === []): ?>
                        <p class="course-feedback-empty"><?= e(__('course_students.activity_empty')) ?></p>
                    <?php else: ?>
                        <div class="cs-chart" role="img"
                             aria-label="<?= e(__('course_students.activity_chart_label', ['days' => (string) $days])) ?>">
                            <?php foreach ($activity as $point): ?>
                                <?php
                                $count = (int) $point['count'];
                                $height = $chartMax > 0 ? max(3, (int) round($count * 100 / $chartMax)) : 0;
                                ?>
                                <div class="cs-chart-col" title="<?= e((string) $point['label'] . ' — ' . (string) $count) ?>">
                                    <span class="cs-chart-value"><?= e((string) $count) ?></span>
                                    <span class="cs-chart-bar" style="height: <?= $height ?>%"></span>
                                    <small><?= e((string) $point['label']) ?></small>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="student-muted"><?= e(__('course_students.activity_note')) ?></p>
                    <?php endif; ?>
                </section>

                <section class="workspace-section course-students-panel" aria-labelledby="cs-distribution-title">
                    <header class="workspace-section-head">
                        <div>
                            <h2 id="cs-distribution-title"><?= e(__('course_students.distribution_title')) ?></h2>
                            <p class="student-muted"><?= e(__('course_students.distribution_lead')) ?></p>
                        </div>
                    </header>
                    <ul class="cs-distribution">
                        <?php foreach ($distributionLabels as $key => $label): ?>
                            <?php
                            $count = (int) ($distribution[$key] ?? 0);
                            $width = $studentTotal > 0 ? (int) round($count * 100 / $studentTotal) : 0;
                            ?>
                            <li>
                                <span class="cs-distribution-label"><?= e($label) ?></span>
                                <span class="cs-distribution-track" aria-hidden="true">
                                    <span style="width: <?= $width ?>%"></span>
                                </span>
                                <strong><?= e((string) $count) ?></strong>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="student-muted"><?= e(__('course_students.distribution_note', ['low' => (string) $low, 'near' => (string) $near])) ?></p>
                </section>
            </div>

            <section class="workspace-section course-students-rules" aria-labelledby="cs-rules-title">
                <h2 id="cs-rules-title"><?= e(__('course_students.rules_title')) ?></h2>
                <p><?= e(__('course_students.rules.line', [
                    'days'  => (string) $days,
                    'twice' => (string) ($days * 2),
                    'low'   => (string) $low,
                    'near'  => (string) $near,
                ])) ?></p>
                <p class="student-muted"><?= e(__('course_students.rules.note')) ?></p>
                <ul class="cs-rules-extra">
                    <li><?= e(__('course_students.metrics.low_activity')) ?>: <strong><?= e((string) (int) ($metrics['low_activity'] ?? 0)) ?></strong></li>
                    <li><?= e(__('course_students.metrics.unknown')) ?>: <strong><?= e((string) (int) ($metrics['unknown'] ?? 0)) ?></strong></li>
                    <li><?= e(__('course_students.metrics.started_unfinished')) ?>: <strong><?= e((string) (int) ($metrics['started_unfinished'] ?? 0)) ?></strong></li>
                    <li><?= e(__('course_students.metrics.low_progress')) ?>: <strong><?= e((string) (int) ($metrics['low_progress'] ?? 0)) ?></strong></li>
                    <li><?= e(__('course_students.metrics.near_completion')) ?>: <strong><?= e((string) (int) ($metrics['near_completion'] ?? 0)) ?></strong></li>
                </ul>
            </section>

            <div class="course-students-grid course-students-grid-wide">
                <section class="workspace-section course-students-panel" aria-labelledby="cs-lessons-title">
                    <header class="workspace-section-head">
                        <div>
                            <h2 id="cs-lessons-title"><?= e(__('course_students.lessons_title')) ?></h2>
                            <p class="student-muted"><?= e(__('course_students.lessons_lead')) ?></p>
                        </div>
                    </header>
                    <?php $lessons = (array) ($dashboard['lessons'] ?? []); ?>
                    <?php if (empty($dashboard['watch_available'])): ?>
                        <p class="course-feedback-empty"><?= e(__('course_students.watch_unavailable')) ?></p>
                    <?php elseif ($lessons === []): ?>
                        <p class="course-feedback-empty"><?= e(__('course_students.lessons_empty')) ?></p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="nv-table course-students-mini-table">
                                <thead>
                                    <tr>
                                        <th scope="col"><?= e(__('course_students.lesson_column')) ?></th>
                                        <th scope="col"><?= e(__('course_students.students_column')) ?></th>
                                        <th scope="col"><?= e(__('course_students.watch_column')) ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($lessons as $lesson): ?>
                                        <tr>
                                            <td data-label="<?= e(__('course_students.lesson_column')) ?>"><?= e((string) $lesson['title_ar']) ?></td>
                                            <td data-label="<?= e(__('course_students.students_column')) ?>"><?= e((string) (int) $lesson['students']) ?></td>
                                            <td data-label="<?= e(__('course_students.watch_column')) ?>"><?= e($duration((int) $lesson['seconds'])) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="workspace-section course-students-panel" aria-labelledby="cs-stalls-title">
                    <header class="workspace-section-head">
                        <div>
                            <h2 id="cs-stalls-title"><?= e(__('course_students.stalls_title')) ?></h2>
                            <p class="student-muted"><?= e(__('course_students.stalls_lead')) ?></p>
                        </div>
                    </header>
                    <?php $stalls = (array) ($dashboard['stalls'] ?? []); ?>
                    <?php if ($stalls === []): ?>
                        <p class="course-feedback-empty"><?= e(__('course_students.stalls_empty')) ?></p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="nv-table course-students-mini-table">
                                <thead>
                                    <tr>
                                        <th scope="col"><?= e(__('course_students.lesson_column')) ?></th>
                                        <th scope="col"><?= e(__('course_students.started_column')) ?></th>
                                        <th scope="col"><?= e(__('course_students.stalled_column')) ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($stalls as $lesson): ?>
                                        <tr>
                                            <td data-label="<?= e(__('course_students.lesson_column')) ?>"><?= e((string) $lesson['title_ar']) ?></td>
                                            <td data-label="<?= e(__('course_students.started_column')) ?>"><?= e((string) (int) $lesson['started']) ?></td>
                                            <td data-label="<?= e(__('course_students.stalled_column')) ?>"><?= e((string) (int) $lesson['stalled']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>

            <section class="workspace-section course-students-list" aria-labelledby="cs-list-title">
                <header class="workspace-section-head course-students-list-head">
                    <div>
                        <h2 id="cs-list-title"><?= e(__('course_students.list_title')) ?></h2>
                        <p class="student-muted"><?= e(__('course_students.list_lead')) ?></p>
                    </div>
                    <span class="student-muted"><?= e(__('course_students.list_count', ['count' => (string) (int) $list['filtered']])) ?></span>
                </header>

                <form class="course-students-filters" method="get" action="<?= e($studentsUrl) ?>" data-cs-filters>
                    <div class="cs-field cs-field-search">
                        <label for="cs-q"><?= e(__('course_students.filters.search')) ?></label>
                        <input type="search" id="cs-q" name="q" value="<?= e((string) $filters['q']) ?>"
                               placeholder="<?= e(__('course_students.filters.search_placeholder')) ?>"
                               maxlength="100">
                    </div>
                    <div class="cs-field">
                        <label for="cs-class"><?= e(__('course_students.filters.state')) ?></label>
                        <select id="cs-class" name="class">
                            <?php foreach ($classOptions as $value => $label): ?>
                                <option value="<?= e($value) ?>" <?= $filters['class'] === $value ? 'selected' : '' ?>>
                                    <?= e($label) ?> (<?= e((string) (int) ($counts[$value] ?? 0)) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cs-field">
                        <label for="cs-sort"><?= e(__('course_students.filters.sort')) ?></label>
                        <select id="cs-sort" name="sort">
                            <?php foreach ($sortOptions as $value => $label): ?>
                                <option value="<?= e($value) ?>" <?= $filters['sort'] === $value ? 'selected' : '' ?>>
                                    <?= e($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cs-field cs-field-number">
                        <label for="cs-days"><?= e(__('course_students.filters.days')) ?></label>
                        <input type="number" id="cs-days" name="days" min="1" max="365" step="1"
                               value="<?= $days ?>" list="cs-days-list">
                        <datalist id="cs-days-list">
                            <option value="7"></option>
                            <option value="30"></option>
                            <option value="90"></option>
                        </datalist>
                    </div>
                    <div class="cs-field cs-field-number">
                        <label for="cs-low"><?= e(__('course_students.filters.low')) ?></label>
                        <input type="number" id="cs-low" name="low" min="5" max="45" step="1" value="<?= $low ?>">
                    </div>
                    <div class="cs-field cs-field-number">
                        <label for="cs-near"><?= e(__('course_students.filters.near')) ?></label>
                        <input type="number" id="cs-near" name="near" min="55" max="95" step="1" value="<?= $near ?>">
                    </div>
                    <div class="cs-field">
                        <label for="cs-per"><?= e(__('course_students.filters.per_page')) ?></label>
                        <select id="cs-per" name="per_page">
                            <?php foreach ([20, 50, 100] as $option): ?>
                                <option value="<?= $option ?>" <?= (int) $filters['per_page'] === $option ? 'selected' : '' ?>>
                                    <?= e((string) $option) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cs-filter-actions">
                        <button class="btn btn-nv btn-sm" type="submit"><?= e(__('course_students.filters.apply')) ?></button>
                        <a class="btn btn-ghost btn-sm" href="<?= e($resetUrl) ?>"><?= e(__('course_students.filters.reset')) ?></a>
                    </div>
                </form>

                <?php if ((int) $list['total'] === 0): ?>
                    <p class="course-feedback-empty"><?= e(__('course_students.empty_students')) ?></p>
                <?php elseif ($items === []): ?>
                    <p class="course-feedback-empty"><?= e(__('course_students.empty_match')) ?></p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="nv-table course-students-table">
                            <caption class="cs-table-caption"><?= e(__('course_students.table_caption')) ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('course_students.columns.student')) ?></th>
                                    <th scope="col"><?= e(__('course_students.columns.access')) ?></th>
                                    <th scope="col"><?= e(__('course_students.columns.state')) ?></th>
                                    <th scope="col"><?= e(__('course_students.columns.progress')) ?></th>
                                    <th scope="col"><?= e(__('course_students.columns.lessons')) ?></th>
                                    <th scope="col"><?= e(__('course_students.columns.last_activity')) ?></th>
                                    <th scope="col"><?= e(__('course_students.columns.watch')) ?></th>
                                    <th scope="col"><?= e(__('course_students.columns.actions')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $row): ?>
                                    <?php
                                    $state = (string) $row['state'];
                                    $percent = (int) $row['percent'];
                                    $enrolled = $fmtDate($row['enrolled_at']);
                                    $lastActivity = $fmtDate($row['last_learning_at'] ?? null);
                                    $lastLesson = trim((string) ($row['last_lesson_title'] ?? ''));
                                    ?>
                                    <tr>
                                        <td data-label="<?= e(__('course_students.columns.student')) ?>">
                                            <div class="cs-student-cell">
                                                <span class="cs-avatar" aria-hidden="true"><?= e((string) $row['initials']) ?></span>
                                                <span>
                                                    <a href="<?= e(url($base . '/students/' . (int) $row['user_id'])) ?>">
                                                        <?= e((string) $row['name']) ?>
                                                    </a>
                                                    <small dir="ltr"><?= e((string) $row['email']) ?></small>
                                                    <small><?= e(__('course_students.enrolled_on', ['date' => $enrolled !== '' ? $enrolled : '—'])) ?></small>
                                                </span>
                                            </div>
                                        </td>
                                        <td data-label="<?= e(__('course_students.columns.access')) ?>">
                                            <span class="cs-access"><?= e($accessLabel($row)) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('course_students.columns.state')) ?>">
                                            <span class="cs-state cs-state-<?= e($state) ?>">
                                                <?= e(__('course_students.states.' . $state, [])) ?>
                                            </span>
                                            <?php if (!empty($row['completed_at'])): ?>
                                                <small><?= e($fmtDate($row['completed_at'])) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="<?= e(__('course_students.columns.progress')) ?>">
                                            <div class="student-progress student-progress-sm"
                                                 role="progressbar" aria-valuemin="0" aria-valuemax="100"
                                                 aria-valuenow="<?= $percent ?>">
                                                <span style="width: <?= $percent ?>%"></span>
                                            </div>
                                            <small><?= $percent ?>%</small>
                                            <?php if (!(bool) $row['completed'] && (int) $row['started_lessons'] > 0 && $percent < $low): ?>
                                                <span class="cs-flag"><?= e(__('course_students.flags.low_progress')) ?></span>
                                            <?php elseif (!(bool) $row['completed'] && $percent >= $near): ?>
                                                <span class="cs-flag"><?= e(__('course_students.flags.near_completion')) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="<?= e(__('course_students.columns.lessons')) ?>">
                                            <span class="cs-lesson-counts">
                                                <?= e(__('course_students.lesson_counts', [
                                                    'done'    => (string) (int) $row['completed_lessons'],
                                                    'started' => (string) (int) $row['in_progress_lessons'],
                                                    'none'    => (string) (int) $row['not_started_lessons'],
                                                ])) ?>
                                            </span>
                                            <small>
                                                <?= e($lastLesson !== '' ? __('course_students.last_lesson', ['title' => $lastLesson]) : __('course_students.no_last_lesson')) ?>
                                            </small>
                                        </td>
                                        <td data-label="<?= e(__('course_students.columns.last_activity')) ?>">
                                            <?php if ($lastActivity !== ''): ?>
                                                <time datetime="<?= e((string) $row['last_learning_at']) ?>"><?= e($lastActivity) ?></time>
                                            <?php else: ?>
                                                <span class="cs-unavailable"><?= e(__('course_students.unavailable.short')) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="<?= e(__('course_students.columns.watch')) ?>">
                                            <?php if (!empty($row['watch_available']) && (int) $row['watch_rows'] > 0): ?>
                                                <?= e($duration((int) $row['watched_seconds'])) ?>
                                            <?php else: ?>
                                                <span class="cs-unavailable"><?= e(__('course_students.unavailable.short')) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="<?= e(__('course_students.columns.actions')) ?>">
                                            <a class="link-btn" href="<?= e(url($base . '/students/' . (int) $row['user_id'])) ?>">
                                                <?= e(__('course_students.view')) ?>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <nav class="cs-pagination" aria-label="<?= e(__('course_students.pagination.label')) ?>">
                        <span class="student-muted">
                            <?= e(__('course_students.pagination.showing', [
                                'from'  => (string) $firstRow,
                                'to'    => (string) $lastRow,
                                'total' => (string) $total,
                            ])) ?>
                        </span>
                        <div class="cs-pagination-links">
                            <?php if ((int) $list['page'] > 1): ?>
                                <a class="btn btn-ghost btn-sm" href="<?= e($pageUrl((int) $list['page'] - 1)) ?>">
                                    <?= e(__('course_students.pagination.prev')) ?>
                                </a>
                            <?php endif; ?>
                            <span class="cs-page-indicator">
                                <?= e(__('course_students.pagination.page_of', [
                                    'page'  => (string) (int) $list['page'],
                                    'pages' => (string) (int) $list['pages'],
                                ])) ?>
                            </span>
                            <?php if ((int) $list['page'] < (int) $list['pages']): ?>
                                <a class="btn btn-ghost btn-sm" href="<?= e($pageUrl((int) $list['page'] + 1)) ?>">
                                    <?= e(__('course_students.pagination.next')) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </nav>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</section>
