<?php

declare(strict_types=1);

/**
 * @var array<string, array{title: string, items: array<int, array{label: string, value: string, status: string, note: string}>}> $groups
 * @var array<string, int> $summary
 * @var string $csrfState
 */

$groupIcons = [
    'runtime'  => 'terminal',
    'database' => 'database',
    'i18n'     => 'globe',
    'security' => 'shield',
    'app'      => 'layers',
];
?>
<section class="skeleton-page">
    <div class="nv-container">
        <div class="sk-head">
            <div class="sk-head-copy">
                <span class="eyebrow"><?= e(__('common.phase')) ?> 0</span>
                <h1><?= e(__('skeleton.title')) ?></h1>
                <p><?= e(__('skeleton.intro')) ?></p>
            </div>
            <a class="btn btn-ghost" href="<?= e(url()) ?>"><?= icon('home', 'btn-icon') ?><?= e(__('skeleton.back')) ?></a>
        </div>

        <div class="sk-summary" role="status">
            <span class="sk-summary-label"><?= e(__('skeleton.summary')) ?></span>
            <span class="badge-nv ok"><?= e(__('skeleton.ok')) ?>: <?= (int) ($summary['ok'] ?? 0) ?></span>
            <span class="badge-nv warn"><?= e(__('skeleton.warn')) ?>: <?= (int) ($summary['warn'] ?? 0) ?></span>
            <span class="badge-nv fail"><?= e(__('skeleton.fail')) ?>: <?= (int) ($summary['fail'] ?? 0) ?></span>
        </div>

        <?php if ($csrfState === 'ok'): ?>
            <div class="alert-nv ok" role="status"><?= icon('check') ?><?= e(__('skeleton.csrf_ok')) ?></div>
        <?php endif; ?>

        <?php foreach ($groups as $key => $group): ?>
            <section class="diag-group" aria-labelledby="diag-<?= e($key) ?>">
                <h2 class="diag-title" id="diag-<?= e($key) ?>">
                    <?= icon($groupIcons[$key] ?? 'spark', 'diag-title-icon') ?>
                    <?= e(__('skeleton.groups.' . $key)) ?>
                </h2>

                <div class="diag-table">
                    <div class="diag-table-head" aria-hidden="true">
                        <span><?= e(__('skeleton.check')) ?></span>
                        <span><?= e(__('skeleton.value')) ?></span>
                        <span><?= e(__('skeleton.status')) ?></span>
                        <span></span>
                    </div>

                    <?php foreach ($group['items'] as $item): ?>
                        <div class="diag-row">
                            <div class="diag-label"><?= e($item['label']) ?></div>
                            <div class="diag-value mono" dir="ltr"><?= e($item['value']) ?></div>
                            <div class="diag-status">
                                <span class="badge-nv <?= e($item['status']) ?>"><?= e(__('skeleton.' . $item['status'])) ?></span>
                            </div>
                            <div class="diag-note"><?= e($item['note']) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>

        <form class="sk-csrf" method="post" action="<?= e(url('skeleton/csrf')) ?>">
            <?= csrf_field() ?>
            <div class="sk-csrf-copy">
                <strong><?= e(__('skeleton.csrf_test')) ?></strong>
                <p><?= e(__('skeleton.csrf_note')) ?></p>
            </div>
            <button class="btn btn-nv" type="submit"><?= icon('shield', 'btn-icon') ?><?= e(__('skeleton.csrf_test')) ?></button>
        </form>

        <p class="sk-foot"><?= e(__('skeleton.dev_note')) ?></p>
    </div>
</section>
