<?php

declare(strict_types=1);

/** @var string $active */
$active = $active ?? 'dashboard';

$tabs = [
    'dashboard' => ['url' => url('student'), 'icon' => 'chart', 'label' => 'student.nav.dashboard'],
    'courses'   => ['url' => url('student/courses'), 'icon' => 'layers', 'label' => 'student.nav.courses'],
    'certificates' => ['url' => url('student/certificates'), 'icon' => 'award', 'label' => 'student.nav.certificates'],
    'orders'    => ['url' => url('student/orders'), 'icon' => 'credit-card', 'label' => 'student.nav.orders'],
    'profile'   => ['url' => url('student/profile'), 'icon' => 'users', 'label' => 'student.nav.profile'],
];

if (!\App\Services\OrderService::available()) {
    unset($tabs['orders']);
}
?>
<nav class="student-tabs" aria-label="<?= e(__('student.nav.label')) ?>">
    <?php foreach ($tabs as $key => $tab): ?>
        <a class="student-tab<?= $active === $key ? ' is-active' : '' ?>"
           href="<?= e($tab['url']) ?>"
           <?= $active === $key ? 'aria-current="page"' : '' ?>>
            <?= icon($tab['icon'], 'student-tab-icon') ?>
            <span><?= e(__($tab['label'])) ?></span>
        </a>
    <?php endforeach; ?>
</nav>
