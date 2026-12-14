<?php

declare(strict_types=1);

/** @var string $active */
/** @var bool $canViewUsers */
/** @var bool $canViewCourses */
$active         = $active ?? '';
$canViewUsers   = (bool) ($canViewUsers ?? false);
$canViewCourses = (bool) ($canViewCourses ?? (
    \App\Services\Auth::check() && \App\Services\Auth::can('courses.view')
));
$canReviewOrders = (bool) ($canReviewOrders ?? (
    \App\Services\Auth::check() && \App\Services\Auth::can('orders.review')
));
$canManageSettings = (bool) ($canManageSettings ?? (
    \App\Services\Auth::check() && \App\Services\Auth::can('settings.manage')
));
$ordersAvailable = \App\Services\OrderService::available();
$canViewAudit = (bool) ($canViewAudit ?? (
    \App\Services\Auth::check() && \App\Services\Auth::can('admin.access')
));
?>
<nav class="admin-subnav" aria-label="<?= e(__('admin.nav.label')) ?>">
    <a class="admin-subnav-link<?= $active === 'dashboard' ? ' is-active' : '' ?>"
       href="<?= e(url('admin')) ?>"
       <?= $active === 'dashboard' ? 'aria-current="page"' : '' ?>>
        <?= icon('shield', 'admin-subnav-icon') ?>
        <span><?= e(__('admin.nav.dashboard')) ?></span>
    </a>
    <?php if ($canViewUsers): ?>
        <a class="admin-subnav-link<?= $active === 'users' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/users')) ?>"
           <?= $active === 'users' ? 'aria-current="page"' : '' ?>>
            <?= icon('users', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.users')) ?></span>
        </a>
    <?php endif; ?>
    <?php if ($canViewCourses): ?>
        <a class="admin-subnav-link<?= $active === 'courses' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/courses')) ?>"
           <?= $active === 'courses' ? 'aria-current="page"' : '' ?>>
            <?= icon('layers', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.courses')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'certificates' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/certificates')) ?>"
           <?= $active === 'certificates' ? 'aria-current="page"' : '' ?>>
            <?= icon('award', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.certificates')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'paths' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/learning-paths')) ?>"
           <?= $active === 'paths' ? 'aria-current="page"' : '' ?>>
            <?= icon('route', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.paths')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'categories' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/course-categories')) ?>"
           <?= $active === 'categories' ? 'aria-current="page"' : '' ?>>
            <?= icon('target', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.categories')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'assignments' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/assignments')) ?>"
           <?= $active === 'assignments' ? 'aria-current="page"' : '' ?>>
            <?= icon('receipt', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.assignments')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'quizzes' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/quizzes')) ?>"
           <?= $active === 'quizzes' ? 'aria-current="page"' : '' ?>>
            <?= icon('target', 'admin-subnav-icon') ?>
            <span><?= e(__('quizzes.admin.nav')) ?></span>
        </a>
    <?php endif; ?>
    <?php if ($canViewCourses): ?>
        <a class="admin-subnav-link<?= $active === 'analytics' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/analytics')) ?>"
           <?= $active === 'analytics' ? 'aria-current="page"' : '' ?>>
            <?= icon('chart', 'admin-subnav-icon') ?>
            <span><?= e(__('phase14.admin.nav_analytics')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'reviews' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/reviews')) ?>"
           <?= $active === 'reviews' ? 'aria-current="page"' : '' ?>>
            <?= icon('award', 'admin-subnav-icon') ?>
            <span><?= e(__('phase14.admin.nav_reviews')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'questions' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/questions')) ?>"
           <?= $active === 'questions' ? 'aria-current="page"' : '' ?>>
            <?= icon('bot', 'admin-subnav-icon') ?>
            <span><?= e(__('phase14.admin.nav_questions')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'attendance' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/attendance')) ?>"
           <?= $active === 'attendance' ? 'aria-current="page"' : '' ?>>
            <?= icon('check', 'admin-subnav-icon') ?>
            <span><?= e(__('attendance.nav')) ?></span>
        </a>
        <?php if (\App\Services\InstructorRatings::available()): ?>
            <a class="admin-subnav-link<?= $active === 'instructor-ratings' ? ' is-active' : '' ?>"
               href="<?= e(url('admin/instructor-ratings')) ?>"
               <?= $active === 'instructor-ratings' ? 'aria-current="page"' : '' ?>>
                <?= icon('award', 'admin-subnav-icon') ?>
                <span><?= e(__('phase21.admin.nav_ratings')) ?></span>
            </a>
        <?php endif; ?>
        <?php if ($canViewAudit && \App\Services\AdminAudit::available()): ?>
            <a class="admin-subnav-link<?= $active === 'activity-log' ? ' is-active' : '' ?>"
               href="<?= e(url('admin/activity-log')) ?>"
               <?= $active === 'activity-log' ? 'aria-current="page"' : '' ?>>
                <?= icon('clock', 'admin-subnav-icon') ?>
                <span><?= e(__('phase24.audit.nav')) ?></span>
            </a>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($canReviewOrders && $ordersAvailable): ?>
        <a class="admin-subnav-link<?= $active === 'orders' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/orders')) ?>"
           <?= $active === 'orders' ? 'aria-current="page"' : '' ?>>
            <?= icon('credit-card', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.orders')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'commerce' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/commerce')) ?>"
           <?= $active === 'commerce' ? 'aria-current="page"' : '' ?>>
            <?= icon('chart', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.commerce')) ?></span>
        </a>
        <?php if (\App\Services\PurchaseRequests::available()): ?>
            <?php $pendingLeads = (int) (\App\Services\PurchaseRequests::counts()['new'] ?? 0); ?>
            <a class="admin-subnav-link<?= $active === 'purchase-requests' ? ' is-active' : '' ?>"
               href="<?= e(url('admin/purchase-requests') . '?status=new') ?>"
               title="<?= $pendingLeads > 0 ? e(__('admin.purchase_requests.pending_count', ['count' => $pendingLeads])) : '' ?>"
               <?= $active === 'purchase-requests' ? 'aria-current="page"' : '' ?>>
                <?= icon('receipt', 'admin-subnav-icon') ?>
                <span><?= e(__('admin.nav.purchase_requests')) ?></span>
                <?php if ($pendingLeads > 0): ?>
                    <span class="admin-subnav-count"><?= e((string) $pendingLeads) ?></span>
                <?php endif; ?>
            </a>
        <?php endif; ?>
        <?php if (\App\Services\CouponService::available()): ?>
            <a class="admin-subnav-link<?= $active === 'coupons' ? ' is-active' : '' ?>"
               href="<?= e(url('admin/coupons')) ?>"
               <?= $active === 'coupons' ? 'aria-current="page"' : '' ?>>
                <?= icon('award', 'admin-subnav-icon') ?>
                <span><?= e(__('admin.nav.coupons')) ?></span>
            </a>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($canManageSettings): ?>
        <a class="admin-subnav-link<?= $active === 'themes' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/themes')) ?>"
           <?= $active === 'themes' ? 'aria-current="page"' : '' ?>>
            <?= icon('spark', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.themes')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'seo' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/seo')) ?>"
           <?= $active === 'seo' ? 'aria-current="page"' : '' ?>>
            <?= icon('target', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.seo')) ?></span>
        </a>
        <a class="admin-subnav-link<?= $active === 'php-runner' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/php-runner')) ?>"
           <?= $active === 'php-runner' ? 'aria-current="page"' : '' ?>>
            <?= icon('terminal', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.php_runner')) ?></span>
        </a>
    <?php endif; ?>
    <?php if ($canManageSettings && $ordersAvailable): ?>
        <a class="admin-subnav-link<?= $active === 'payment-methods' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/payment-methods')) ?>"
           <?= $active === 'payment-methods' ? 'aria-current="page"' : '' ?>>
            <?= icon('wallet', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.payment_methods')) ?></span>
        </a>
    <?php endif; ?>
</nav>
