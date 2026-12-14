<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array<int, array<string, mixed>> $courses */
/** @var array<string, mixed> $filters */
/** @var bool $supported */
/** @var array<string, string> $errors */
/** @var array<string, mixed> $old */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */
/** @var bool $canManage */
/** @var string $area */
/** @var string $base */

$area = $area ?? "admin";
$base = $base ?? "admin/assignments";
$isAdmin = $area === "admin";
$supportsPolicy = (bool) ($supportsPolicy ?? false);
$supportsWorkspace = (bool) ($supportsWorkspace ?? false);
$globalMaxFileMb = max(1, (int) ($globalMaxFileMb ?? 20));
$errors = $errors ?? [];
$old = $old ?? [];
$filters = $filters ?? ['q' => '', 'course_id' => 0, 'publish' => '', 'state' => ''];

$title = static fn (array $row): string => (string) ($row['title_ar'] ?? '');
$courseTitle = static fn (array $row): string => (string) ($row['course_title_ar'] ?? '');
$fmtDate = static function ($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    $time = strtotime((string) $value);

    return $time === false ? '' : date('d/m/Y H:i', $time);
};
$hasErrors = $errors !== [];
$unreviewedTotal = 0;
$lateTotal = 0;

foreach ($items as $item) {
    $unreviewedTotal += (int) ($item['pending_count'] ?? 0);
    $lateTotal += (int) ($item['late_count'] ?? 0);
}
?>
<section class="<?= $isAdmin ? 'account-page' : 'section' ?> admin-assignments-page instructor-assignments-page">
    <div class="nv-container<?= $isAdmin ? ' admin-shell' : '' ?>">
        <?php if ($isAdmin): ?>
            <?php $active = 'assignments'; require __DIR__ . '/../partials/nav.php'; ?>
        <?php else: ?>
            <?php $active = 'assignments'; require __DIR__ . '/../../instructor/_nav.php'; ?>
        <?php endif; ?>

        <header class="<?= $isAdmin ? 'account-head admin-users-head' : 'student-hero' ?>">
            <div>
                <span class="eyebrow"><?= e(__('admin.assignments.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.assignments.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.assignments.lead')) ?></p>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <?php if (!$supported): ?>
            <div class="course-feedback-empty"><p><?= e(__('admin.assignments.unavailable')) ?></p></div>
        <?php else: ?>
            <?php if ($canManage && $courses !== []): ?>
                <?php
                $mode = 'create';
                $formId = 'admin-assignment-form';
                $action = url($base);
                $assignment = null;
                $cancelUrl = null;
                require __DIR__ . '/_form.php';
                ?>
            <?php endif; ?>

            <div class="assign-stats" aria-label="<?= e(__('admin.assignments.stats_label')) ?>">
                <div class="assign-stat">
                    <span class="assign-stat-value"><?= count($items) ?></span>
                    <span class="assign-stat-label"><?= e(__('admin.assignments.stats.assignments')) ?></span>
                </div>
                <div class="assign-stat">
                    <span class="assign-stat-value"><?= $unreviewedTotal ?></span>
                    <span class="assign-stat-label"><?= e(__('admin.assignments.stats.unreviewed')) ?></span>
                </div>
                <div class="assign-stat">
                    <span class="assign-stat-value"><?= $lateTotal ?></span>
                    <span class="assign-stat-label"><?= e(__('admin.assignments.stats.late')) ?></span>
                </div>
            </div>

            <form class="assign-filters" method="get" action="<?= e(url($base)) ?>" role="search">
                <div class="field-nv">
                    <label for="assign-filter-q"><?= e(__('admin.assignments.filters.search')) ?></label>
                    <input type="search" id="assign-filter-q" name="q" value="<?= e((string) $filters['q']) ?>"
                           placeholder="<?= e(__('admin.assignments.filters.search_placeholder')) ?>">
                </div>
                <div class="field-nv">
                    <label for="assign-filter-course"><?= e(__('admin.assignments.columns.course')) ?></label>
                    <select id="assign-filter-course" name="course_id">
                        <option value=""><?= e(__('admin.assignments.filters.all_courses')) ?></option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?= (int) ($course['id'] ?? 0) ?>"
                                <?= (int) $filters['course_id'] === (int) ($course['id'] ?? 0) ? 'selected' : '' ?>>
                                <?= e((string) ($course['course_title_ar'] ?? $course['title_ar'] ?? '')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field-nv">
                    <label for="assign-filter-publish"><?= e(__('admin.assignments.filters.publish')) ?></label>
                    <select id="assign-filter-publish" name="publish">
                        <option value=""><?= e(__('admin.assignments.filters.all_statuses')) ?></option>
                        <option value="published" <?= (string) $filters['publish'] === 'published' ? 'selected' : '' ?>><?= e(__('admin.assignments.published')) ?></option>
                        <option value="draft" <?= (string) $filters['publish'] === 'draft' ? 'selected' : '' ?>><?= e(__('admin.assignments.draft')) ?></option>
                    </select>
                </div>
                <div class="field-nv">
                    <label for="assign-filter-state"><?= e(__('admin.assignments.filters.state')) ?></label>
                    <select id="assign-filter-state" name="state">
                        <option value=""><?= e(__('admin.assignments.filters.state_all')) ?></option>
                        <option value="unreviewed" <?= (string) $filters['state'] === 'unreviewed' ? 'selected' : '' ?>><?= e(__('admin.assignments.filters.unreviewed')) ?></option>
                        <option value="late" <?= (string) $filters['state'] === 'late' ? 'selected' : '' ?>><?= e(__('admin.assignments.filters.late')) ?></option>
                    </select>
                </div>
                <div class="assign-filters-actions">
                    <button class="btn btn-nv" type="submit"><?= e(__('admin.assignments.filters.apply')) ?></button>
                    <a class="btn btn-ghost" href="<?= e(url($base)) ?>"><?= e(__('admin.assignments.filters.reset')) ?></a>
                </div>
            </form>

            <?php if ($items === []): ?>
                <p class="course-feedback-empty"><?= e(__('admin.assignments.empty')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="nv-table admin-assignment-table">
                        <caption class="visually-hidden"><?= e(__('admin.assignments.table_caption')) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('admin.assignments.columns.title')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.course')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.due')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.status')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.submissions')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.pending')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.late')) ?></th>
                                <th scope="col"><?= e(__('admin.assignments.columns.actions')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <?php $assignmentId = (int) ($item['id'] ?? 0); ?>
                                <tr>
                                    <td>
                                        <a href="<?= e(url($base . '/' . $assignmentId)) ?>">
                                            <?= e($title($item)) ?>
                                        </a>
                                        <?php if ((int) ($item['resubmission_count'] ?? 0) > 0): ?>
                                            <span class="badge-nv warn"><?= e(__('admin.assignments.badges.resubmission')) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($courseTitle($item)) ?></td>
                                    <td dir="ltr">
                                        <?= e($fmtDate($item['due_at'] ?? null) ?: __('admin.assignments.no_due')) ?>
                                    </td>
                                    <td>
                                        <span class="badge-nv <?= (int) ($item['is_published'] ?? 0) === 1 ? 'ok' : 'warn' ?>">
                                            <?= e((int) ($item['is_published'] ?? 0) === 1
                                                ? __('admin.assignments.published')
                                                : __('admin.assignments.draft')) ?>
                                        </span>
                                    </td>
                                    <td><?= (int) ($item['submission_count'] ?? 0) ?></td>
                                    <td>
                                        <?= (int) ($item['pending_count'] ?? 0) ?>
                                        <?php if ((int) ($item['pending_count'] ?? 0) > 0): ?>
                                            <span class="badge-nv warn"><?= e(__('admin.assignments.badges.review')) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= (int) ($item['late_count'] ?? 0) ?>
                                        <?php if ((int) ($item['late_count'] ?? 0) > 0): ?>
                                            <span class="badge-nv fail"><?= e(__('admin.assignments.badges.late')) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a class="btn btn-ghost"
                                           href="<?= e(url($base . '/' . $assignmentId)) ?>">
                                            <?= e(__('admin.assignments.open')) ?>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
