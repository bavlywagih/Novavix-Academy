<?php

declare(strict_types=1);

/** @var bool $supported */
/** @var array<int, array<string, mixed>> $themes */
/** @var array<string, mixed> $current */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$active = 'themes';
require __DIR__ . '/../partials/nav.php';

$stateLabels = [
    'base'              => ['label' => __('admin.themes.states.base'), 'tone' => 'ok'],
    'active_manual'     => ['label' => __('admin.themes.states.active_manual'), 'tone' => 'ok'],
    'active_scheduled'  => ['label' => __('admin.themes.states.active_scheduled'), 'tone' => 'ok'],
    'scheduled_future'  => ['label' => __('admin.themes.states.scheduled_future'), 'tone' => 'warn'],
    'expired'           => ['label' => __('admin.themes.states.expired'), 'tone' => 'muted'],
    'inactive'          => ['label' => __('admin.themes.states.inactive'), 'tone' => 'muted'],
    'disabled'          => ['label' => __('admin.themes.states.disabled'), 'tone' => 'fail'],
];
$sourceLabels = [
    'manual'    => __('admin.themes.sources.manual'),
    'scheduled' => __('admin.themes.sources.scheduled'),
    'default'   => __('admin.themes.sources.default'),
    'preview'   => __('admin.themes.sources.preview'),
];
?>
<section class="account-page admin-themes-page">
    <div class="nv-container admin-shell">
        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.themes.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.themes.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.themes.lead')) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url('admin')) ?>">
                    <?= icon('shield', 'btn-icon') ?><?= e(__('admin.nav.dashboard')) ?>
                </a>
            </div>
        </header>

        <?php if (is_array($flash) && isset($flash['type'], $flash['key'])): ?>
            <div class="alert-nv <?= $flash['type'] === 'success' ? 'ok' : 'error' ?>" role="status">
                <?= e(__((string) $flash['key'], is_array($flash['replace'] ?? null) ? $flash['replace'] : [])) ?>
            </div>
        <?php endif; ?>

        <?php if (!$supported): ?>
            <div class="admin-state admin-state-empty">
                <div>
                    <strong><?= e(__('admin.themes.unavailable_title')) ?></strong>
                    <p><?= e(__('admin.themes.unavailable_lead')) ?></p>
                </div>
            </div>
        <?php else: ?>
            <div class="phase27-admin-card theme-current-card">
                <h2 class="account-card-title"><?= e(__('admin.themes.current_title')) ?></h2>
                <p class="admin-create-hint">
                    <strong><?= e(__('admin.themes.current_active')) ?>:</strong>
                    <?= e((string) ($current['title'] !== '' ? $current['title'] : $current['key'])) ?>
                    <span class="attendance-badge attendance-badge-ok">
                        <?= e((string) ($sourceLabels[(string) $current['source']] ?? $current['source'])) ?>
                    </span>
                </p>
                <?php if (!empty($current['preview'])): ?>
                    <div class="alert-nv error phase27-admin-note">
                        <span><?= e(__('admin.themes.preview_active', ['title' => (string) ($current['title'] !== '' ? $current['title'] : $current['key'])])) ?></span>
                        <a href="<?= e(url('') . '?theme_preview=off') ?>"><?= e(__('admin.themes.preview_exit')) ?></a>
                    </div>
                <?php endif; ?>
                <p class="phase27-admin-note">
                    <?= e(__('admin.themes.timezone_note', [
                        'timezone' => (string) \App\Services\ThemeManager::TIMEZONE,
                        'now'      => (string) $current['now'],
                    ])) ?>
                </p>
            </div>

            <div class="theme-cards">
                <?php foreach ($themes as $theme): ?>
                    <?php
                    $key = (string) $theme['key'];
                    $state = $stateLabels[(string) $theme['state']] ?? $stateLabels['inactive'];
                    $startInput = !empty($theme['starts_at']) ? str_replace(' ', 'T', substr((string) $theme['starts_at'], 0, 16)) : '';
                    $endInput = !empty($theme['ends_at']) ? str_replace(' ', 'T', substr((string) $theme['ends_at'], 0, 16)) : '';
                    $previewBase = url('') . '?theme_preview=' . rawurlencode($key);
                    ?>
                    <article class="phase27-admin-card theme-card" data-theme-key="<?= e($key) ?>">
                        <header class="theme-card-head">
                            <div>
                                <h2 class="theme-card-title"><?= e((string) $theme['title']) ?></h2>
                                <code class="theme-card-key" dir="ltr"><?= e($key) ?></code>
                            </div>
                            <span class="attendance-badge attendance-badge-<?= e($state['tone']) ?>"><?= e((string) $state['label']) ?></span>
                        </header>

                        <p class="theme-card-desc"><?= e((string) $theme['description']) ?></p>

                        <?php if (!empty($theme['is_base'])): ?>
                            <p class="phase27-admin-note"><?= e(__('admin.themes.base_note')) ?></p>
                        <?php endif; ?>

                        <div class="theme-card-actions">
                            <?php if (empty($theme['is_base']) && !empty($theme['is_enabled'])): ?>
                                <form method="post" action="<?= e(url('admin/themes/activate')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="theme_id" value="<?= (int) $theme['id'] ?>">
                                    <button class="btn btn-nv btn-sm" type="submit"><?= e(__('admin.themes.activate')) ?></button>
                                </form>
                            <?php endif; ?>
                            <?php if ((string) $current['source'] === 'manual' && (string) $current['key'] === $key): ?>
                                <form method="post" action="<?= e(url('admin/themes/deactivate')) ?>">
                                    <?= csrf_field() ?>
                                    <button class="btn btn-ghost btn-sm" type="submit"><?= e(__('admin.themes.deactivate')) ?></button>
                                </form>
                            <?php endif; ?>
                            <a class="btn btn-ghost btn-sm" href="<?= e($previewBase) ?>" target="_blank" rel="noopener">
                                <?= e(__('admin.themes.preview_home')) ?>
                            </a>
                            <a class="btn btn-ghost btn-sm" href="<?= e($previewBase . '#top') ?>" target="_blank" rel="noopener">
                                <?= e(__('admin.themes.preview_header')) ?>
                            </a>
                            <a class="btn btn-ghost btn-sm" href="<?= e($previewBase . '#home-hero-title') ?>" target="_blank" rel="noopener">
                                <?= e(__('admin.themes.preview_hero')) ?>
                            </a>
                            <a class="btn btn-ghost btn-sm" href="<?= e($previewBase . '#home-paths') ?>" target="_blank" rel="noopener">
                                <?= e(__('admin.themes.preview_cards')) ?>
                            </a>
                            <a class="btn btn-ghost btn-sm" href="<?= e($previewBase . '#home-cta-title') ?>" target="_blank" rel="noopener">
                                <?= e(__('admin.themes.preview_footer')) ?>
                            </a>
                        </div>

                        <form method="post" action="<?= e(url('admin/themes/save')) ?>" class="phase27-admin-form theme-card-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="theme_id" value="<?= (int) $theme['id'] ?>">
                            <div class="phase27-admin-grid">
                                <label class="form-field">
                                    <span><?= e(__('admin.themes.fields.title')) ?></span>
                                    <input class="form-control" type="text" name="title_ar" maxlength="120" required
                                           value="<?= e((string) $theme['title']) ?>">
                                </label>
                                <label class="form-field">
                                    <span><?= e(__('admin.themes.fields.description')) ?></span>
                                    <input class="form-control" type="text" name="description_ar" maxlength="300"
                                           value="<?= e((string) $theme['description']) ?>">
                                </label>
                            </div>
                            <div class="phase27-admin-grid">
                                <label class="form-field">
                                    <span><?= e(__('admin.themes.fields.starts_at')) ?></span>
                                    <input class="form-control" type="datetime-local" name="starts_at"
                                           value="<?= e($startInput) ?>" dir="ltr"
                                           <?= !empty($theme['is_base']) ? 'disabled' : '' ?>>
                                </label>
                                <label class="form-field">
                                    <span><?= e(__('admin.themes.fields.ends_at')) ?></span>
                                    <input class="form-control" type="datetime-local" name="ends_at"
                                           value="<?= e($endInput) ?>" dir="ltr"
                                           <?= !empty($theme['is_base']) ? 'disabled' : '' ?>>
                                </label>
                            </div>
                            <p class="phase27-admin-note"><?= e(__('admin.themes.fields.schedule_hint')) ?></p>
                            <div class="theme-card-form-foot">
                                <label class="form-check path-stage-publish">
                                    <input type="checkbox" name="is_enabled" value="1"
                                           <?= !empty($theme['is_enabled']) ? 'checked' : '' ?>
                                           <?= !empty($theme['is_base']) ? 'disabled checked' : '' ?>>
                                    <span><?= e(__('admin.themes.fields.is_enabled')) ?></span>
                                </label>
                                <?php if (!empty($theme['is_base'])): ?>
                                    <input type="hidden" name="is_enabled" value="1">
                                <?php endif; ?>
                                <button class="btn btn-ghost btn-sm" type="submit"><?= e(__('admin.themes.save')) ?></button>
                            </div>
                        </form>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
