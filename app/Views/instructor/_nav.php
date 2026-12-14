<?php

declare(strict_types=1);

/** @var string $active */
$active = $active ?? 'dashboard';

$tabs = [
    'dashboard' => ['url' => url('instructor'), 'label' => 'phase14.instructor.nav_dashboard'],
    'profile'   => ['url' => url('instructor/profile'), 'label' => 'phase14.instructor.nav_profile'],
    'workspace' => ['url' => url('student/workspace'), 'label' => 'phase14.instructor.nav_workspace'],
    'quizzes'   => ['url' => url('instructor/quizzes'), 'label' => 'quizzes.instructor.nav'],
    'assignments' => ['url' => url('instructor/assignments'), 'label' => 'phase24.instructor.assignments_nav'],
    'attendance' => ['url' => url('instructor/attendance'), 'label' => 'attendance.nav'],

];
?>
<nav class="student-tabs" aria-label="<?= e(__('phase14.instructor.nav_label')) ?>">
    <?php foreach ($tabs as $key => $tab): ?>
        <a class="student-tab<?= $active === $key ? ' is-active' : '' ?>"
           href="<?= e($tab['url']) ?>"
           <?= $active === $key ? 'aria-current="page"' : '' ?>>
            <span><?= e(__($tab['label'])) ?></span>
        </a>
    <?php endforeach; ?>
</nav>
