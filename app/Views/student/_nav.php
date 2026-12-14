<?php

declare(strict_types=1);

/** @var string $active */
$active = $active ?? 'dashboard';

$tabs = [
    'dashboard' => ['url' => url('student'), 'icon' => 'chart', 'label' => 'student.nav.dashboard'],
    'activity'  => ['url' => url('student/activity'), 'icon' => 'clock', 'label' => 'phase24.timeline.nav'],
    'workspace' => ['url' => url('student/workspace'), 'icon' => 'book', 'label' => 'phase14.workspace.title'],
    'goals'     => ['url' => url('student/goals'), 'icon' => 'target', 'label' => 'phase14.goals.title'],
    'achievements' => ['url' => url('student/achievements'), 'icon' => 'award', 'label' => 'phase14.achievements.title'],
    'courses'   => ['url' => url('student/courses'), 'icon' => 'layers', 'label' => 'student.nav.courses'],
    'assignments' => ['url' => url('student/assignments'), 'icon' => 'receipt', 'label' => 'student.nav.assignments'],
    'attendance' => ['url' => url('student/attendance'), 'icon' => 'check', 'label' => 'student.nav.attendance'],
    'quizzes'   => ['url' => url('student/quizzes'), 'icon' => 'target', 'label' => 'quizzes.student.nav'],
    'certificates' => ['url' => url('student/certificates'), 'icon' => 'award', 'label' => 'student.nav.certificates'],
    'orders'    => ['url' => url('student/orders'), 'icon' => 'credit-card', 'label' => 'student.nav.orders'],
    'code_lab'  => ['url' => url('code-lab'), 'icon' => 'terminal', 'label' => 'student.nav.code_lab'],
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
