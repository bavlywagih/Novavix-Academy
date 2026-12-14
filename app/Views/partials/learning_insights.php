<?php

declare(strict_types=1);

/** @var array<string, mixed> $insights */
/** @var string $insightsScope */

(static function (array $insights, string $scope): void {
$isAdmin = $scope === 'admin';
$courses = (array) ($insights['courses'] ?? []);
$top     = (array) ($insights['top'] ?? []);
$behind  = (array) ($insights['behind'] ?? []);
$pending = (array) ($insights['pending'] ?? []);
$metrics = (array) ($insights['metrics'] ?? []);
$assignmentsAvailable = (bool) ($insights['assignments'] ?? false);
$na = (string) __('phase14.common.not_available');
$localized = static function (array $row, string $field): string {
    return (string) ($row[$field . '_ar'] ?? '');
};
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y', $time);
};
$studentUrl = static function (array $row) use ($isAdmin): string {
    return $isAdmin
        ? url('admin/users/' . (int) $row['user_id'])
        : url('instructor/students/' . (int) $row['user_id']);
};
$courseUrl = static function (array $row) use ($isAdmin): string {
    return $isAdmin
        ? url('admin/courses/' . (int) ($row['course_id'] ?? $row['id']) . '/content')
        : url('courses/' . (string) $row['slug']);
};
$num = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
?>
<section class="workspace-section" aria-labelledby="insights-progress-title">
    <header class="workspace-section-head">
        <h2 id="insights-progress-title"><?= e(__('phase14.insights.title')) ?></h2>
    </header>

    <div class="metric-grid">
        <article class="metric-card">
            <span class="metric-label"><?= e(__('phase14.insights.metrics.students')) ?></span>
            <strong><?= e((string) (int) ($metrics['students'] ?? 0)) ?></strong>
        </article>
        <article class="metric-card">
            <span class="metric-label"><?= e(__('phase14.insights.metrics.progress')) ?></span>
            <strong><?= e((string) (int) ($metrics['progress'] ?? 0)) ?>%</strong>
        </article>
        <article class="metric-card">
            <span class="metric-label"><?= e(__('phase14.insights.metrics.pending')) ?></span>
            <strong><?= e($assignmentsAvailable ? (string) (int) ($metrics['pending_grading'] ?? 0) : $na) ?></strong>
        </article>
        <article class="metric-card">
            <span class="metric-label"><?= e(__('phase14.insights.metrics.avg_score')) ?></span>
            <strong><?= e(($metrics['avg_score'] ?? null) === null ? $na : $num($metrics['avg_score'])) ?></strong>
        </article>
        <article class="metric-card">
            <span class="metric-label"><?= e(__('phase24.analytics.active_students')) ?></span>
            <strong><?= e((string) (int) ($metrics['active_students'] ?? 0)) ?></strong>
        </article>
        <article class="metric-card">
            <span class="metric-label"><?= e(__('phase24.analytics.avg_quiz_score')) ?></span>
            <strong><?= e(($metrics['avg_quiz_score'] ?? null) === null ? $na : $num($metrics['avg_quiz_score']) . '%') ?></strong>
        </article>
        <article class="metric-card">
            <span class="metric-label"><?= e(__('phase24.analytics.submission_rate')) ?></span>
            <strong><?= e(($metrics['submission_rate'] ?? null) === null ? $na : (int) $metrics['submission_rate'] . '%') ?></strong>
        </article>
        <article class="metric-card">
            <span class="metric-label"><?= e(__('phase24.analytics.late_students')) ?></span>
            <strong><?= e(($metrics['late_students'] ?? null) === null ? $na : (string) (int) $metrics['late_students']) ?></strong>
        </article>
    </div>

    <?php if ($courses === []): ?>
        <p class="insight-empty"><?= e(__('phase14.insights.courses_empty')) ?></p>
    <?php else: ?>
        <div class="insight-table-wrap">
            <table class="nv-table">
                <thead>
                    <tr>
                        <th scope="col"><?= e(__('phase14.insights.table.course')) ?></th>
                        <th scope="col"><?= e(__('phase14.insights.table.status')) ?></th>
                        <th scope="col"><?= e(__('phase14.insights.table.students')) ?></th>
                        <th scope="col"><?= e(__('phase14.insights.table.progress')) ?></th>
                        <th scope="col"><?= e(__('phase14.insights.table.completions')) ?></th>
                        <th scope="col"><?= e(__('phase14.insights.table.pending')) ?></th>
                        <th scope="col"><?= e(__('phase14.insights.table.avg_score')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($courses as $course): ?>
                        <tr>
                            <td>
                                <a class="insight-course-link" href="<?= e($courseUrl($course)) ?>">
                                    <?= e($localized($course, 'title')) ?>
                                </a>
                                <small><?= (int) $course['lesson_count'] ?> <?= e(__('phase14.instructor.lessons_short')) ?></small>
                            </td>
                            <td>
                                <span class="badge-nv <?= (string) $course['status'] === 'published' ? 'ok' : '' ?>">
                                    <?= e(__('phase14.instructor.status.' . (string) $course['status'], [])) ?>
                                </span>
                            </td>
                            <td><?= (int) $course['students'] ?></td>
                            <td>
                                <span class="insight-progress">
                                    <span class="student-progress student-progress-sm" role="progressbar"
                                          aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) $course['progress'] ?>">
                                        <span style="width: <?= (int) $course['progress'] ?>%"></span>
                                    </span>
                                    <small><?= (int) $course['progress'] ?>%</small>
                                </span>
                            </td>
                            <td><?= (int) $course['completions'] ?> <small>(<?= (int) $course['completion_rate'] ?>%)</small></td>
                            <td><?= $assignmentsAvailable ? (int) $course['pending_grading'] : $na ?></td>
                            <td><?= $course['avg_score'] === null ? $na : $num($course['avg_score']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<div class="insight-grid">
    <section class="workspace-section" aria-labelledby="insights-top-title">
        <header class="workspace-section-head">
            <h2 id="insights-top-title"><?= e(__('phase14.insights.top_title')) ?></h2>
        </header>
        <?php if ($top === []): ?>
            <p class="insight-empty"><?= e(__('phase14.insights.top_empty')) ?></p>
        <?php else: ?>
            <div class="insight-table-wrap">
                <table class="nv-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('phase14.insights.table.student')) ?></th>
                            <th scope="col"><?= e(__('phase14.insights.table.course')) ?></th>
                            <th scope="col"><?= e(__('phase14.insights.table.progress')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($top as $row): ?>
                            <tr>
                                <td>
                                    <a class="insight-student-name" href="<?= e($studentUrl($row)) ?>"><?= e((string) $row['name']) ?></a>
                                </td>
                                <td>
                                    <a class="insight-course-link" href="<?= e($courseUrl($row)) ?>"><?= e($localized($row, 'title')) ?></a>
                                </td>
                                <td>
                                    <span class="insight-progress">
                                        <span class="student-progress student-progress-sm" role="progressbar"
                                              aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) $row['percent'] ?>">
                                            <span style="width: <?= (int) $row['percent'] ?>%"></span>
                                        </span>
                                        <small><?= (int) $row['percent'] ?>%</small>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="workspace-section" aria-labelledby="insights-behind-title">
        <header class="workspace-section-head">
            <h2 id="insights-behind-title"><?= e(__('phase14.insights.behind_title')) ?></h2>
        </header>
        <?php if ($behind === []): ?>
            <p class="insight-empty"><?= e(__('phase14.insights.behind_empty')) ?></p>
        <?php else: ?>
            <div class="insight-table-wrap">
                <table class="nv-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('phase14.insights.table.student')) ?></th>
                            <th scope="col"><?= e(__('phase14.insights.table.course')) ?></th>
                            <th scope="col"><?= e(__('phase14.insights.table.progress')) ?></th>
                            <th scope="col"><?= e(__('phase14.insights.table.last_activity')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($behind as $row): ?>
                            <tr>
                                <td>
                                    <a class="insight-student-name" href="<?= e($studentUrl($row)) ?>"><?= e((string) $row['name']) ?></a>
                                </td>
                                <td>
                                    <a class="insight-course-link" href="<?= e($courseUrl($row)) ?>"><?= e($localized($row, 'title')) ?></a>
                                </td>
                                <td>
                                    <span class="insight-progress">
                                        <span class="student-progress student-progress-sm" role="progressbar"
                                              aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) $row['percent'] ?>">
                                            <span style="width: <?= (int) $row['percent'] ?>%"></span>
                                        </span>
                                        <small><?= (int) $row['percent'] ?>%</small>
                                    </span>
                                </td>
                                <td><small><?= e($fmtDate($row['last_seen'])) ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<div class="insight-grid">
    <section class="workspace-section" aria-labelledby="insights-viewed-title">
        <header class="workspace-section-head">
            <h2 id="insights-viewed-title"><?= e(__('phase24.analytics.most_viewed')) ?></h2>
        </header>
        <?php $mostViewed = (array) ($insights['most_viewed'] ?? []); ?>
        <?php if ($mostViewed === []): ?>
            <p class="insight-empty"><?= e(__('phase24.analytics.lessons_empty')) ?></p>
        <?php else: ?>
            <div class="insight-table-wrap">
                <table class="nv-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('phase24.analytics.lesson')) ?></th>
                            <th scope="col"><?= e(__('phase24.analytics.course')) ?></th>
                            <th scope="col"><?= e(__('phase24.analytics.viewers')) ?></th>
                            <th scope="col"><?= e(__('phase24.analytics.completions')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($mostViewed as $viewed): ?>
                            <tr>
                                <td><?= e($localized($viewed, 'title')) ?></td>
                                <td>
                                    <a class="insight-course-link" href="<?= e(url('courses/' . (string) $viewed['slug'])) ?>">
                                        <?= e($localized($viewed, 'course_title')) ?>
                                    </a>
                                </td>
                                <td><?= (int) $viewed['viewers'] ?></td>
                                <td><?= (int) $viewed['completions'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="workspace-section" aria-labelledby="insights-dropoff-title">
        <header class="workspace-section-head">
            <h2 id="insights-dropoff-title"><?= e(__('phase24.analytics.dropoff')) ?></h2>
        </header>
        <?php $dropoff = (array) ($insights['dropoff'] ?? []); ?>
        <?php if ($dropoff === []): ?>
            <p class="insight-empty"><?= e(__('phase24.analytics.dropoff_empty')) ?></p>
        <?php else: ?>
            <div class="insight-table-wrap">
                <table class="nv-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= e(__('phase24.analytics.lesson')) ?></th>
                            <th scope="col"><?= e(__('phase24.analytics.course')) ?></th>
                            <th scope="col"><?= e(__('phase24.analytics.started')) ?></th>
                            <th scope="col"><?= e(__('phase24.analytics.completed')) ?></th>
                            <th scope="col"><?= e(__('phase24.analytics.drop_percent')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dropoff as $dropped): ?>
                            <tr>
                                <td><?= e($localized($dropped, 'title')) ?></td>
                                <td>
                                    <a class="insight-course-link" href="<?= e(url('courses/' . (string) $dropped['slug'])) ?>">
                                        <?= e($localized($dropped, 'course_title')) ?>
                                    </a>
                                </td>
                                <td><?= (int) $dropped['started'] ?></td>
                                <td><?= (int) $dropped['completed'] ?></td>
                                <td><span class="badge-nv warn"><?= (int) $dropped['drop_percent'] ?>%</span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<section class="workspace-section" aria-labelledby="insights-pending-title">
    <header class="workspace-section-head">
        <h2 id="insights-pending-title"><?= e(__('phase14.insights.pending_title')) ?></h2>
    </header>
    <?php if (!$assignmentsAvailable): ?>
        <p class="insight-empty"><?= e(__('phase14.insights.pending_unavailable')) ?></p>
    <?php elseif ($pending === []): ?>
        <p class="insight-empty"><?= e(__('phase14.insights.pending_empty')) ?></p>
    <?php else: ?>
        <div class="insight-table-wrap">
            <table class="nv-table">
                <thead>
                    <tr>
                        <th scope="col"><?= e(__('phase14.insights.table.assignment')) ?></th>
                        <th scope="col"><?= e(__('phase14.insights.table.course')) ?></th>
                        <th scope="col"><?= e(__('phase14.insights.table.pending_count')) ?></th>
                        <th scope="col"><?= e(__('phase14.insights.table.due')) ?></th>
                        <th scope="col"><?= e(__('phase14.instructor.table.actions')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pending as $row): ?>
                        <tr>
                            <td><?= e($localized($row, 'title')) ?></td>
                            <td>
                                <a class="insight-course-link" href="<?= e(url('courses/' . (string) $row['slug'])) ?>">
                                    <?= e($localized($row, 'course_title')) ?>
                                </a>
                            </td>
                            <td><span class="badge-nv warn"><?= (int) $row['pending_count'] ?></span></td>
                            <td><?= e($row['due_at'] === null ? __('student.assignments.no_due') : $fmtDate($row['due_at'])) ?></td>
                            <td>
                                <?php if ($isAdmin): ?>
                                    <a class="link-btn" href="<?= e(url('admin/assignments/' . (int) $row['id'])) ?>">
                                        <?= e(__('phase14.insights.open_assignment')) ?>
                                    </a>
                                <?php else: ?>
                                    <a class="link-btn" href="<?= e(url('courses/' . (string) $row['slug'])) ?>">
                                        <?= e(__('phase14.insights.view_course')) ?>
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php })((array) ($insights ?? []), (string) ($insightsScope ?? 'admin')); ?>
