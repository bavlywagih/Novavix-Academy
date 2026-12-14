<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, pages: int, total: int, per_page: int} $pagination */
/** @var string $filter */
/** @var array{total: int, groups: array<string, int>, types: array<string, int>} $summary */
/** @var array<int, string> $filters */
/** @var bool $available */

$summary = $summary ?? ['total' => 0, 'groups' => [], 'types' => []];
$groups = (array) ($summary['groups'] ?? []);
$filters = $filters ?? ['all'];
$filter = $filter ?? 'all';
$pages = (int) ($pagination['pages'] ?? 0);
$currentPage = (int) ($pagination['page'] ?? 1);
$fmtDateTime = static fn ($value): string => $value !== null && $value !== ''
    ? date('d/m/Y H:i', strtotime((string) $value))
    : '';
$fmtNum = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
$filterUrl = static function (string $key): string {
    return url('student/activity') . ($key === 'all' ? '' : '?type=' . rawurlencode($key));
};
$pageUrl = static function (int $page) use ($filter): string {
    $query = [];
    if ($filter !== 'all') {
        $query['type'] = $filter;
    }
    if ($page > 1) {
        $query['page'] = $page;
    }
    return url('student/activity') . ($query !== [] ? '?' . http_build_query($query) : '');
};
$eventIcon = static function (string $type): string {
    return match ($type) {
        'lesson_completed', 'course_completed' => 'check',
        'lesson_watched' => 'play',
        'assignment_submitted', 'assignment_graded' => 'receipt',
        'quiz_submitted' => 'target',
        'course_enrolled' => 'layers',
        'certificate_issued' => 'award',
        'note_added' => 'book',
        'bookmark_added' => 'bookmark',
        default => 'clock',
    };
};
?>
<section class="section student-activity-page">
    <div class="nv-container">
        <?php require __DIR__ . '/_nav.php'; ?>

        <header class="student-page-head">
            <span class="eyebrow"><?= e(__('phase24.timeline.eyebrow')) ?></span>
            <h1 class="section-title"><?= e(__('phase24.timeline.title')) ?></h1>
            <p class="section-lead"><?= e(__('phase24.timeline.lead')) ?></p>
        </header>

        <?php if (!$available): ?>
            <div class="course-feedback-empty">
                <?= icon('clock') ?>
                <p><?= e(__('phase14.common.unavailable')) ?></p>
            </div>
        <?php else: ?>
            <nav class="timeline-filters" aria-label="<?= e(__('phase24.timeline.filters')) ?>">
                <?php foreach ($filters as $key): ?>
                    <a class="timeline-filter<?= $filter === $key ? ' is-active' : '' ?>"
                       href="<?= e($filterUrl($key)) ?>"
                       <?= $filter === $key ? 'aria-current="page"' : '' ?>>
                        <span><?= e(__('phase24.timeline.groups.' . $key)) ?></span>
                        <strong><?= e((string) (int) ($groups[$key] ?? 0)) ?></strong>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($items === []): ?>
                <div class="course-feedback-empty">
                    <?= icon('clock') ?>
                    <p><?= e(__('phase24.timeline.empty')) ?></p>
                </div>
            <?php else: ?>
                <p class="timeline-total"><?= e(__('phase24.timeline.total', ['count' => (int) ($pagination['total'] ?? 0)])) ?></p>
                <ol class="timeline-list">
                    <?php foreach ($items as $item): ?>
                        <?php
                        $type = (string) $item['type'];
                        $title = (string) $item['title'];
                        $courseTitle = (string) $item['course_title'];
                        $courseSlug = (string) $item['course_slug'];
                        $labelKey = 'phase24.timeline.events.' . $type;
                        ?>
                        <li class="timeline-item timeline-item-<?= e($type) ?>">
                            <span class="timeline-icon" aria-hidden="true"><?= icon($eventIcon($type)) ?></span>
                            <div class="timeline-copy">
                                <span class="timeline-type"><?= e(__($labelKey)) ?></span>
                                <a class="timeline-title" href="<?= e((string) $item['url']) ?>"><?= e($title) ?></a>
                                <?php if ($courseTitle !== '' && $courseSlug !== ''): ?>
                                    <a class="timeline-course" href="<?= e(url('courses/' . $courseSlug)) ?>"><?= e($courseTitle) ?></a>
                                <?php endif; ?>
                                <?php if ($type === 'assignment_submitted' && $item['attempt_no'] !== null): ?>
                                    <span class="timeline-detail"><?= e(__('phase24.timeline.details.attempt', ['attempt' => (int) $item['attempt_no']])) ?></span>
                                <?php elseif ($type === 'assignment_graded' && $item['score_value'] !== null): ?>
                                    <span class="timeline-detail" dir="ltr"><?= e($fmtNum($item['score_value'])) ?> / <?= e($fmtNum($item['max_value'] ?? 0)) ?></span>
                                <?php elseif ($type === 'quiz_submitted' && $item['percent_value'] !== null): ?>
                                    <span class="timeline-detail">
                                        <?= e(__('phase24.timeline.details.percent', ['percent' => $fmtNum($item['percent_value'])])) ?>
                                        <?php if ($item['passed'] !== null): ?>
                                            · <?= e(__($item['passed'] ? 'phase24.timeline.details.passed' : 'phase24.timeline.details.failed')) ?>
                                        <?php endif; ?>
                                    </span>
                                <?php elseif ($type === 'certificate_issued' && (string) $item['ref_text'] !== ''): ?>
                                    <span class="timeline-detail" dir="ltr"><?= e((string) $item['ref_text']) ?></span>
                                <?php endif; ?>
                            </div>
                            <time class="timeline-time" dir="ltr" datetime="<?= e(str_replace(' ', 'T', (string) $item['occurred_at'])) ?>">
                                <?= e($fmtDateTime($item['occurred_at'])) ?>
                            </time>
                        </li>
                    <?php endforeach; ?>
                </ol>

                <?php if ($pages > 1): ?>
                    <nav class="student-pagination" aria-label="<?= e(__('phase24.timeline.pagination')) ?>">
                        <?php if ($currentPage > 1): ?>
                            <a class="student-page-link" href="<?= e($pageUrl($currentPage - 1)) ?>"><?= e(__('phase14.common.previous')) ?></a>
                        <?php endif; ?>
                        <span><?= e(__('phase14.notifications.page', ['page' => $currentPage, 'pages' => $pages])) ?></span>
                        <?php if ($currentPage < $pages): ?>
                            <a class="student-page-link" href="<?= e($pageUrl($currentPage + 1)) ?>"><?= e(__('phase14.common.next')) ?></a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
