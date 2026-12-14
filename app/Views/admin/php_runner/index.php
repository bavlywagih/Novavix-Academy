<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */
/** @var array{available: bool, reason: string} $status */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$active = 'php-runner';
require __DIR__ . '/../partials/nav.php';
$reasonKey = 'admin.php_runner.status.' . (string) ($status['reason'] ?? 'disabled');
?>
<section class="account-page admin-php-runner-page">
    <div class="nv-container admin-shell">
        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.php_runner.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.php_runner.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.php_runner.lead')) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url('admin')) ?>">
                    <?= icon('shield', 'btn-icon') ?><?= e(__('admin.nav.dashboard')) ?>
                </a>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'] ?? [])) ?>
            </div>
        <?php endif; ?>

        <div class="phase27-admin-card">
            <h2 class="account-card-title"><?= e(__('admin.php_runner.status_title')) ?></h2>
            <p class="admin-create-hint">
                <span class="attendance-badge <?= $status['available'] ? 'attendance-badge-ok' : 'attendance-badge-warn' ?>"><?= e(__($reasonKey)) ?></span>
            </p>
            <p class="admin-create-hint"><?= e(__('admin.php_runner.honest_note')) ?></p>
            <p class="admin-create-hint">
                <?= e(__('admin.php_runner.token_state')) ?>:
                <strong><?= e($config['has_token'] ? __('admin.php_runner.token_present') : __('admin.php_runner.token_absent')) ?></strong>
            </p>
        </div>

        <div class="phase27-admin-card">
            <form method="post" action="<?= e(url('admin/php-runner')) ?>" class="admin-seo-form phase27-admin-form">
                <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                <div class="field-nv">
                    <input type="hidden" name="enabled" value="0">
                    <label class="admin-seo-check">
                        <input type="checkbox" name="enabled" value="1" <?= !empty($config['enabled']) ? 'checked' : '' ?>>
                        <span><?= e(__('admin.php_runner.enabled')) ?></span>
                    </label>
                    <p class="admin-create-hint"><?= e(__('admin.php_runner.enabled_hint')) ?></p>
                </div>

                <div class="field-nv">
                    <label for="php-runner-endpoint"><?= e(__('admin.php_runner.endpoint')) ?></label>
                    <input type="url" id="php-runner-endpoint" name="endpoint" dir="ltr"
                           value="<?= e((string) ($config['endpoint'] ?? '')) ?>" maxlength="255"
                           placeholder="https://runner.example.com/execute">
                    <p class="admin-create-hint"><?= e(__('admin.php_runner.endpoint_hint')) ?></p>
                </div>

                <div class="phase27-admin-grid">
                    <div class="field-nv">
                        <label for="php-runner-timeout"><?= e(__('admin.php_runner.timeout')) ?></label>
                        <input type="number" id="php-runner-timeout" name="timeout_seconds" min="1" max="30"
                               value="<?= (int) ($config['timeout'] ?? 8) ?>">
                    </div>
                    <div class="field-nv">
                        <label for="php-runner-memory"><?= e(__('admin.php_runner.memory')) ?></label>
                        <input type="number" id="php-runner-memory" name="memory_mb" min="16" max="512"
                               value="<?= (int) ($config['memory_mb'] ?? 64) ?>">
                    </div>
                    <div class="field-nv">
                        <label for="php-runner-output"><?= e(__('admin.php_runner.output')) ?></label>
                        <input type="number" id="php-runner-output" name="output_bytes" min="512" max="100000"
                               value="<?= (int) ($config['output_bytes'] ?? 20000) ?>">
                    </div>
                    <div class="field-nv">
                        <label for="php-runner-version"><?= e(__('admin.php_runner.php_version')) ?></label>
                        <input type="text" id="php-runner-version" name="php_version" dir="ltr" maxlength="8"
                               value="<?= e((string) ($config['php_version'] ?? '8.0')) ?>" placeholder="8.0">
                    </div>
                </div>

                <div class="alert-nv error phase27-admin-note">
                    <span><?= e(__('admin.php_runner.security_note')) ?></span>
                </div>

                <button class="btn btn-nv" type="submit"><?= e(__('admin.php_runner.save')) ?></button>
            </form>
        </div>
    </div>
</section>
