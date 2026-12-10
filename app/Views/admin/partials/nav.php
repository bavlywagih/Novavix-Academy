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
    <?php endif; ?>
    <?php if ($canReviewOrders && $ordersAvailable): ?>
        <a class="admin-subnav-link<?= $active === 'orders' ? ' is-active' : '' ?>"
           href="<?= e(url('admin/orders')) ?>"
           <?= $active === 'orders' ? 'aria-current="page"' : '' ?>>
            <?= icon('credit-card', 'admin-subnav-icon') ?>
            <span><?= e(__('admin.nav.orders')) ?></span>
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
