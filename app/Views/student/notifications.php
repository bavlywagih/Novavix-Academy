<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, pages: int, total: int} $pagination */
/** @var int $unread */
/** @var array<int, string> $types */
/** @var string $type */
/** @var string $status */

$types = $types ?? [];
$type = $type ?? '';
$status = $status ?? 'all';
$typeLabels = [
    'assignment' => 'phase24.notifications.types.assignment',
    'grade' => 'phase24.notifications.types.grade',
    'quiz' => 'phase24.notifications.types.quiz',
    'announcement' => 'phase24.notifications.types.announcement',
    'answer' => 'phase24.notifications.types.answer',
    'certificate' => 'phase24.notifications.types.certificate',
    'course_completed' => 'phase24.notifications.types.course_completed',
    'enrollment' => 'phase24.notifications.types.enrollment',
    'achievement' => 'phase24.notifications.types.achievement',
    'path' => 'phase24.notifications.types.path',
    'review_reply' => 'phase24.notifications.types.review_reply',
    'purchase_request' => 'phase24.notifications.types.purchase_request',
    'purchase_update' => 'phase24.notifications.types.purchase_update',
    'general' => 'phase24.notifications.types.general',
];
$typeLabel = static fn (string $key): string => __($typeLabels[$key] ?? 'phase24.notifications.types.other');

$localized = static function (array $row, string $field): string {
    return (string) ($row[$field . '_ar'] ?? '');
};
$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y H:i', strtotime((string) $date)) : '';
$filterQuery = static function (int $page = 1) use ($type, $status): array {
    $query = [];
    if ($status !== 'all') {
        $query['status'] = $status;
    }
    if ($type !== '') {
        $query['type'] = $type;
    }
    if ($page > 1) {
        $query['page'] = $page;
    }
    return $query;
};
$pageUrl = static function (int $page) use ($filterQuery): string {
    $query = $filterQuery($page);
    return url('student/notifications') . ($query !== [] ? '?' . http_build_query($query) : '');
};
$filterUrl = static function (string $nextStatus, string $nextType) use ($typeLabels): string {
    $query = [];
    if ($nextStatus !== 'all') {
        $query['status'] = $nextStatus;
    }
    if ($nextType !== '') {
        $query['type'] = $nextType;
    }
    return url('student/notifications') . ($query !== [] ? '?' . http_build_query($query) : '');
};
$typeIcon = static function (string $type): string {
    return match ($type) {
        'achievement'     => 'award',
        'course_completed' => 'check',
        'enrollment'      => 'layers',
        'answer'          => 'bot',
        'announcement'    => 'bell',
        'assignment'      => 'receipt',
        'grade'           => 'award',
        'path'            => 'route',
        'review_reply'    => 'message',
        'purchase_request' => 'receipt',
        'purchase_update' => 'message',
        default           => 'spark',
    };
};
?>
<section class="section student-notifications">
    <div class="nv-container">
        <?php require __DIR__ . '/_nav.php'; ?>

        <header class="student-page-head student-page-head-row">
            <div>
                <span class="eyebrow"><?= e(__('phase14.notifications.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('phase14.notifications.title')) ?></h1>
                <p class="section-lead"><?= e(__('phase14.notifications.lead')) ?></p>
            </div>
            <?php if ($unread > 0): ?>
                <form method="post" action="<?= e(url('student/notifications/read-all')) ?>" data-notification-action>
                    <?= csrf_field() ?>
                    <button class="notification-action is-primary" type="submit">
                        <span class="notification-action-icon"><?= icon('check') ?></span>
                        <span class="notification-spinner" aria-hidden="true"></span>
                        <span><?= e(__('phase14.notifications.mark_all')) ?></span>
                    </button>
                </form>
            <?php endif; ?>
        </header>

        <?php if ($unread > 0): ?>
            <p class="notifications-summary"><?= e(__('phase14.notifications.unread_count', ['count' => $unread])) ?></p>
        <?php endif; ?>

        <div class="notification-filters" role="region" aria-label="<?= e(__('phase24.notifications.filters')) ?>">
            <div class="notification-filter-chips">
                <?php foreach (['all' => 'phase24.notifications.filter_all', 'unread' => 'phase24.notifications.filter_unread', 'read' => 'phase24.notifications.filter_read'] as $statusKey => $labelKey): ?>
                    <a class="notification-chip<?= $status === $statusKey ? ' is-active' : '' ?>"
                       href="<?= e($filterUrl($statusKey, $type)) ?>"
                       <?= $status === $statusKey ? 'aria-current="true"' : '' ?>>
                        <?= e(__($labelKey)) ?>
                    </a>
                <?php endforeach; ?>
            </div>
            <form class="notification-type-filter" method="get" action="<?= e(url('student/notifications')) ?>">
                <?php if ($status !== 'all'): ?>
                    <input type="hidden" name="status" value="<?= e($status) ?>">
                <?php endif; ?>
                <label class="visually-hidden" for="notification-type"><?= e(__('phase24.notifications.type')) ?></label>
                <select class="form-select" id="notification-type" name="type">
                    <option value=""><?= e(__('phase24.notifications.all_types')) ?></option>
                    <?php foreach ($types as $typeKey): ?>
                        <option value="<?= e($typeKey) ?>"<?= $type === $typeKey ? ' selected' : '' ?>><?= e($typeLabel($typeKey)) ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="btn btn-ghost btn-sm" type="submit"><?= e(__('phase24.notifications.apply')) ?></button>
            </form>
        </div>

        <?php if ($items === []): ?>
            <div class="course-feedback-empty">
                <?= icon('bell') ?>
                <p><?= e(__($type !== '' || $status !== 'all' ? 'phase24.notifications.no_matches' : 'phase14.notifications.empty')) ?></p>
            </div>
        <?php else: ?>
            <ul class="notification-list">
                <?php foreach ($items as $item): ?>
                    <li class="notification-item<?= $item['read_at'] === null ? ' is-unread' : '' ?>">
                        <span class="notification-icon"><?= icon($typeIcon((string) $item['type'])) ?></span>
                        <div class="notification-body">
                            <div class="notification-head">
                                <strong><?= e($localized($item, 'title')) ?></strong>
                                <span class="notification-state">
                                    <?= icon($item['read_at'] === null ? 'bell' : 'check') ?>
                                    <?= e(__($item['read_at'] === null
                                        ? 'phase14.notifications.state_unread'
                                        : 'phase14.notifications.state_read')) ?>
                                </span>
                                <time datetime="<?= e((string) $item['created_at']) ?>"><?= e($fmtDate($item['created_at'])) ?></time>
                            </div>
                            <?php if ($localized($item, 'body') !== ''): ?>
                                <p><?= e($localized($item, 'body')) ?></p>
                            <?php endif; ?>
                            <div class="notification-actions">
                                <?php if ((string) ($item['url'] ?? '') !== ''): ?>
                                    <?php
                                    $noticeHref = (string) $item['url'];
                                    if (preg_match('#^https?://#i', $noticeHref) !== 1) {
                                        $noticeHref = url(ltrim($noticeHref, '/'));
                                    } else {
                                        // Stored links keep the locale of whoever created the notification.
                                        // Open them in the reader's current locale instead.
                                        $siteBase = rtrim(base_url(), '/');
                                        $localePattern = '#^' . preg_quote($siteBase, '#') . '/([a-z]{2})(?=/|$|\?|\#)#i';
                                        if (preg_match($localePattern, $noticeHref, $localeMatch) === 1
                                            && isset(\App\Core\Locale::supported()[strtolower($localeMatch[1])])) {
                                            $noticeHref = $siteBase . '/' . locale()
                                                . substr($noticeHref, strlen($siteBase) + 1 + strlen($localeMatch[1]));
                                        }
                                    }
                                    ?>
                                    <a class="notification-action is-primary" href="<?= e($noticeHref) ?>">
                                        <span class="notification-action-icon"><?= icon('arrow-up-right') ?></span>
                                        <span><?= e(__('phase14.notifications.open')) ?></span>
                                    </a>
                                <?php endif; ?>
                                <?php if ($item['read_at'] === null): ?>
                                    <form method="post" action="<?= e(url('student/notifications/' . (int) $item['id'] . '/read')) ?>" data-notification-action>
                                        <?= csrf_field() ?>
                                        <button class="notification-action" type="submit">
                                            <span class="notification-action-icon"><?= icon('check') ?></span>
                                            <span class="notification-spinner" aria-hidden="true"></span>
                                            <span><?= e(__('phase14.notifications.mark_read')) ?></span>
                                        </button>
                                    </form>
                                <?php endif; ?>
                                <form method="post" action="<?= e(url('student/notifications/' . (int) $item['id'] . '/delete')) ?>" data-notification-action data-confirm="<?= e(__('phase14.notifications.delete_confirm')) ?>">
                                    <?= csrf_field() ?>
                                    <button class="notification-action is-danger" type="submit">
                                        <span class="notification-action-icon"><?= icon('trash') ?></span>
                                        <span class="notification-spinner" aria-hidden="true"></span>
                                        <span><?= e(__('phase14.notifications.delete')) ?></span>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php if ((int) $pagination['pages'] > 1): ?>
                <nav class="student-pagination" aria-label="<?= e(__('phase14.notifications.pagination')) ?>">
                    <?php if ((int) $pagination['page'] > 1): ?>
                        <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] - 1)) ?>"><?= e(__('phase14.common.previous')) ?></a>
                    <?php endif; ?>
                    <span><?= e(__('phase14.notifications.page', ['page' => (int) $pagination['page'], 'pages' => (int) $pagination['pages']])) ?></span>
                    <?php if ((int) $pagination['page'] < (int) $pagination['pages']): ?>
                        <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] + 1)) ?>"><?= e(__('phase14.common.next')) ?></a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
