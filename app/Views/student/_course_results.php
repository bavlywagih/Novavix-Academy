<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, filter: string, page: int} $query */
/** @var array{all: int, in_progress: int, not_started: int, completed: int} $counts */
/** @var int $enrolledTotal */

$filters = [
    ['key' => 'all',         'label' => 'student.courses.filter_all',         'count' => (int) $counts['all']],
    ['key' => 'in_progress', 'label' => 'student.courses.filter_progress',    'count' => (int) $counts['in_progress']],
    ['key' => 'not_started', 'label' => 'student.courses.filter_not_started', 'count' => (int) $counts['not_started']],
    ['key' => 'completed',   'label' => 'student.courses.filter_completed',   'count' => (int) $counts['completed']],
];

$pageUrl = static function (int $page) use ($query): string {
    $params = [];

    if ($query['q'] !== '') {
        $params['q'] = $query['q'];
    }

    if ($query['filter'] !== 'all') {
        $params['filter'] = $query['filter'];
    }

    if ($page > 1) {
        $params['page'] = $page;
    }

    $queryString = http_build_query($params);

    return url('student/courses') . ($queryString === '' ? '' : '?' . $queryString);
};

$filterUrl = static function (string $filter) use ($query): string {
    $params = [];

    if ($query['q'] !== '') {
        $params['q'] = $query['q'];
    }

    if ($filter !== 'all') {
        $params['filter'] = $filter;
    }

    $queryString = http_build_query($params);

    return url('student/courses') . ($queryString === '' ? '' : '?' . $queryString);
};

$isFiltered = $query['q'] !== '' || $query['filter'] !== 'all';

$prevIcon = is_rtl() ? 'chevron-right' : 'chevron-left';
$nextIcon = is_rtl() ? 'chevron-left' : 'chevron-right';
?>
<div class="student-filters" role="group" aria-label="<?= e(__('student.courses.filters_label')) ?>" data-course-filters>
    <?php foreach ($filters as $filter): ?>
        <?php $active = $filter['key'] === $query['filter']; ?>
        <a class="student-filter<?= $active ? ' is-active' : '' ?>"
           href="<?= e($filterUrl($filter['key'])) ?>"
           data-course-filter="<?= e($filter['key']) ?>"
           aria-pressed="<?= $active ? 'true' : 'false' ?>">
            <span><?= e(__($filter['label'])) ?></span>
            <span class="student-filter-count"><?= (int) $filter['count'] ?></span>
        </a>
    <?php endforeach; ?>
</div>

<?php if ($pagination['total'] > 0): ?>
    <p class="student-filter-summary" data-course-summary aria-live="polite">
        <?= e(__('student.courses.showing', ['shown' => count($items), 'total' => (int) $pagination['total']])) ?>
    </p>

    <div class="student-course-grid" data-course-list>
        <?php foreach ($items as $item): ?>
            <?= \App\Core\View::render('student._course_card', ['item' => $item]) ?>
        <?php endforeach; ?>
    </div>

    <?php if ((int) $pagination['pages'] > 1): ?>
        <nav class="student-pagination" aria-label="<?= e(__('student.courses.pagination_label')) ?>">
            <?php if ((int) $pagination['page'] > 1): ?>
                <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] - 1)) ?>" data-course-page>
                    <?= icon($prevIcon, 'student-page-icon') ?>
                    <span><?= e(__('student.courses.prev')) ?></span>
                </a>
            <?php endif; ?>

            <?php
            $start = max(1, (int) $pagination['page'] - 2);
            $end   = min((int) $pagination['pages'], $start + 4);
            $start = max(1, $end - 4);
            ?>

            <?php for ($page = $start; $page <= $end; $page++): ?>
                <?php if ($page === (int) $pagination['page']): ?>
                    <span class="student-page-link is-active" aria-current="page"><?= $page ?></span>
                <?php else: ?>
                    <a class="student-page-link" href="<?= e($pageUrl($page)) ?>" data-course-page
                       aria-label="<?= e(__('student.courses.page', ['page' => $page, 'pages' => (int) $pagination['pages']])) ?>"><?= $page ?></a>
                <?php endif; ?>
            <?php endfor; ?>

            <?php if ((int) $pagination['page'] < (int) $pagination['pages']): ?>
                <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] + 1)) ?>" data-course-page>
                    <span><?= e(__('student.courses.next')) ?></span>
                    <?= icon($nextIcon, 'student-page-icon') ?>
                </a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php elseif ($enrolledTotal > 0): ?>
    <div class="student-empty student-empty-compact" data-course-filter-empty>
        <span class="student-empty-icon"><?= icon('search') ?></span>
        <h2><?= e(__('student.courses.no_results')) ?></h2>
        <p><?= e(__('student.courses.no_results_lead')) ?></p>
        <?php if ($isFiltered): ?>
            <div class="student-empty-actions">
                <a class="btn btn-ghost" href="<?= e(url('student/courses')) ?>" data-course-reset>
                    <?= e(__('student.courses.clear')) ?>
                </a>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>
