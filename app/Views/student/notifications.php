<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, pages: int, total: int} $pagination */
/** @var int $unread */

$localized = static function (array $row, string $field): string {
    return (string) (locale() === 'ar'
        ? ($row[$field . '_ar'] ?? '')
        : (($row[$field . '_en'] ?? '') !== '' ? $row[$field . '_en'] : ($row[$field . '_ar'] ?? '')));
};
$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y H:i', strtotime((string) $date)) : '';
$pageUrl = static fn (int $page): string => url('student/notifications') . ($page > 1 ? '?page=' . $page : '');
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
                <form method="post" action="<?= e(url('student/notifications/read-all')) ?>">
                    <?= csrf_field() ?>
                    <button class="btn btn-ghost btn-sm" type="submit"><?= icon('check', 'btn-icon') ?><?= e(__('phase14.notifications.mark_all')) ?></button>
                </form>
            <?php endif; ?>
        </header>

        <?php if ($unread > 0): ?>
            <p class="notifications-summary"><?= e(__('phase14.notifications.unread_count', ['count' => $unread])) ?></p>
        <?php endif; ?>

        <?php if ($items === []): ?>
            <div class="course-feedback-empty">
                <?= icon('bell') ?>
                <p><?= e(__('phase14.notifications.empty')) ?></p>
            </div>
        <?php else: ?>
            <ul class="notification-list">
                <?php foreach ($items as $item): ?>
                    <li class="notification-item<?= $item['read_at'] === null ? ' is-unread' : '' ?>">
                        <span class="notification-icon"><?= icon($typeIcon((string) $item['type'])) ?></span>
                        <div class="notification-body">
                            <div class="notification-head">
                                <strong><?= e($localized($item, 'title')) ?></strong>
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
                                    <a class="link-btn" href="<?= e($noticeHref) ?>">
                                        <?= e(__('phase14.notifications.open')) ?>
                                    </a>
                                <?php endif; ?>
                                <?php if ($item['read_at'] === null): ?>
                                    <form method="post" action="<?= e(url('student/notifications/' . (int) $item['id'] . '/read')) ?>">
                                        <?= csrf_field() ?>
                                        <button class="link-btn" type="submit"><?= e(__('phase14.notifications.mark_read')) ?></button>
                                    </form>
                                <?php endif; ?>
                                <form method="post" action="<?= e(url('student/notifications/' . (int) $item['id'] . '/delete')) ?>" data-confirm="<?= e(__('phase14.notifications.delete_confirm')) ?>">
                                    <?= csrf_field() ?>
                                    <button class="link-btn link-btn-danger" type="submit"><?= e(__('phase14.notifications.delete')) ?></button>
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
