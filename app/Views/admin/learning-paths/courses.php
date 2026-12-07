<?php

declare(strict_types=1);

/** @var array<string, mixed> $path */
/** @var array<int, array<string, mixed>> $linked */
/** @var array<int, array<string, mixed>> $available */
/** @var bool $canManagePaths */

$statusTone = match ((string) $path['status']) {
    'published' => 'ok',
    'archived'  => 'fail',
    default     => 'warn',
};
$baseUrl = url('admin/learning-paths/' . (int) $path['id'] . '/courses');
?>
<section class="account-page admin-path-courses-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'paths';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <nav class="course-breadcrumb admin-path-breadcrumb" aria-label="<?= e(__('admin.paths.courses.breadcrumb')) ?>">
            <a href="<?= e(url('admin/learning-paths')) ?>"><?= e(__('admin.paths.title')) ?></a>
            <?= icon(is_rtl() ? 'chevron-left' : 'chevron-right', 'course-breadcrumb-sep') ?>
            <span aria-current="page"><?= e((string) $path['title']) ?></span>
        </nav>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.paths.courses.eyebrow')) ?></span>
                <h1 class="section-title"><?= e((string) $path['title']) ?></h1>
                <p class="section-lead"><?= e(__('admin.paths.courses.lead')) ?></p>
                <div class="admin-path-badges">
                    <span class="badge-nv <?= e($statusTone) ?>"><?= e((string) $path['status_label']) ?></span>
                    <span class="badge-nv"><?= e((string) $path['level_label']) ?></span>
                    <?php if ($path['category_title'] !== ''): ?>
                        <span class="badge-nv"><?= e((string) $path['category_title']) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="account-actions">
                <?php if ($canManagePaths): ?>
                    <button class="btn btn-nv" type="button" id="admin-path-add-open">
                        <?= icon('plus', 'btn-icon') ?><?= e(__('admin.paths.courses.add_open')) ?>
                    </button>
                <?php endif; ?>
                <a class="btn btn-ghost" href="<?= e(url('admin/learning-paths')) ?>">
                    <?= e(__('admin.paths.courses.back')) ?>
                </a>
            </div>
        </header>

        <div class="admin-path-courses"
             id="admin-path-courses"
             data-data-url="<?= e(url('admin/learning-paths/' . (int) $path['id'] . '/courses/data')) ?>"
             data-add-url="<?= e(url('admin/learning-paths/' . (int) $path['id'] . '/courses')) ?>"
             data-order-url="<?= e(url('admin/learning-paths/' . (int) $path['id'] . '/courses/order')) ?>"
             data-remove-base="<?= e(url('admin/learning-paths/' . (int) $path['id'] . '/courses')) ?>"
             data-can-manage="<?= $canManagePaths ? '1' : '0' ?>"
             data-label-loading="<?= e(__('admin.paths.courses.loading')) ?>"
             data-label-error="<?= e(__('admin.paths.courses.error_lead')) ?>"
             data-label-uncertain="<?= e(__('admin.paths.actions.result_uncertain')) ?>"
             data-label-remove-confirm="<?= e(__('admin.paths.courses.remove_confirm')) ?>"
             data-label-selected="<?= e(__('admin.paths.courses.picker_selected', ['count' => '{count}'])) ?>"
             data-label-step="<?= e(__('admin.paths.courses.step', ['number' => '%d'])) ?>">

            <input type="hidden" id="admin-path-courses-csrf" name="_token" value="<?= e(csrf_token()) ?>">

            <div class="alert-nv admin-paths-flash" id="admin-path-courses-flash" role="status" hidden></div>

            <div class="admin-path-summary">
                <div class="admin-path-summary-media">
                    <?php if ($path['image_url'] !== ''): ?>
                        <img src="<?= e((string) $path['image_url']) ?>" alt="" width="160" height="90">
                    <?php else: ?>
                        <span class="admin-path-summary-empty"><?= icon('route') ?></span>
                    <?php endif; ?>
                </div>
                <div class="admin-path-summary-body">
                    <p class="admin-path-summary-text">
                        <?= e((string) ($path['summary'] !== '' ? $path['summary'] : $path['slug'])) ?>
                    </p>
                    <dl class="admin-path-stats">
                        <div>
                            <dt><?= e(__('admin.paths.courses.linked_label')) ?></dt>
                            <dd id="admin-path-linked-count"><?= count($linked) ?></dd>
                        </div>
                        <div>
                            <dt><?= e(__('admin.paths.courses.published_label')) ?></dt>
                            <dd id="admin-path-published-count">
                                <?= count(array_filter($linked, static fn (array $course): bool => (bool) $course['is_published'])) ?>
                            </dd>
                        </div>
                        <div>
                            <dt><?= e(__('admin.paths.courses.duration_label')) ?></dt>
                            <dd><?= e((string) ($path['estimated_duration'] !== '' ? $path['estimated_duration'] : '—')) ?></dd>
                        </div>
                    </dl>
                </div>
            </div>

            <div class="admin-results" id="admin-path-courses-results" aria-busy="false">
                <div class="admin-results-bar">
                    <h2 class="admin-path-subtitle"><?= e(__('admin.paths.courses.list_title')) ?></h2>
                    <span class="admin-loading" id="admin-path-courses-loading" hidden>
                        <span class="admin-spinner" aria-hidden="true"></span>
                        <span><?= e(__('admin.paths.courses.loading')) ?></span>
                    </span>
                </div>

                <div class="admin-state admin-state-error" id="admin-path-courses-error" role="alert" hidden>
                    <div>
                        <strong><?= e(__('admin.paths.courses.error_title')) ?></strong>
                        <p id="admin-path-courses-error-message"><?= e(__('admin.paths.courses.error_lead')) ?></p>
                    </div>
                    <button class="btn btn-ghost" type="button" id="admin-path-courses-retry">
                        <?= e(__('admin.paths.courses.retry')) ?>
                    </button>
                </div>

                <div class="admin-state admin-state-empty" id="admin-path-courses-empty" <?= $linked !== [] ? 'hidden' : '' ?>>
                    <?= icon('route', 'admin-state-icon') ?>
                    <strong><?= e(__('admin.paths.courses.empty_title')) ?></strong>
                    <p><?= e(__('admin.paths.courses.empty_lead')) ?></p>
                    <?php if ($canManagePaths): ?>
                        <button class="btn btn-nv" type="button" data-action="add-open">
                            <?= e(__('admin.paths.courses.add_open')) ?>
                        </button>
                    <?php endif; ?>
                </div>

                <ol class="admin-path-roadmap" id="admin-path-linked" <?= $linked === [] ? 'hidden' : '' ?>>
                    <?php foreach ($linked as $index => $course): ?>
                        <li class="admin-roadmap-item<?= $course['is_published'] ? '' : ' is-unpublished' ?>"
                            data-course-id="<?= (int) $course['id'] ?>"
                            <?= $canManagePaths ? 'draggable="true"' : '' ?>>
                            <span class="admin-roadmap-grip" aria-hidden="true"><?= icon('grip') ?></span>
                            <span class="admin-roadmap-step" data-field="step"><?= str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) ?></span>
                            <span class="admin-roadmap-thumb<?= $course['cover_url'] === '' ? ' is-empty' : '' ?>">
                                <?php if ($course['cover_url'] !== ''): ?>
                                    <img data-field="image" src="<?= e((string) $course['cover_url']) ?>" alt="" width="80" height="45">
                                <?php else: ?>
                                    <?= icon('play', 'admin-course-thumb-icon') ?>
                                <?php endif; ?>
                            </span>
                            <div class="admin-roadmap-body">
                                <strong class="admin-roadmap-title" data-field="title"><?= e((string) $course['title']) ?></strong>
                                <span class="admin-roadmap-meta">
                                    <span data-field="level"><?= e((string) $course['level_label']) ?></span>
                                    <?php if (!$course['is_published']): ?>
                                        <span class="badge-nv fail" data-field="status"><?= e((string) $course['status_label']) ?></span>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <?php if ($canManagePaths): ?>
                                <div class="admin-roadmap-actions">
                                    <button class="admin-icon-btn" type="button" data-action="up"
                                            aria-label="<?= e(__('admin.paths.courses.move_up')) ?>"
                                            <?= $index === 0 ? 'disabled' : '' ?>>
                                        <?= icon('chevron-up') ?>
                                    </button>
                                    <button class="admin-icon-btn" type="button" data-action="down"
                                            aria-label="<?= e(__('admin.paths.courses.move_down')) ?>"
                                            <?= $index === count($linked) - 1 ? 'disabled' : '' ?>>
                                        <?= icon('chevron-down') ?>
                                    </button>
                                    <button class="admin-icon-btn is-danger" type="button" data-action="remove"
                                            aria-label="<?= e(__('admin.paths.courses.remove')) ?>">
                                        &times;
                                    </button>
                                </div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>

            <dialog class="admin-modal admin-path-picker" id="admin-path-picker"
                    aria-labelledby="admin-path-picker-title">
                <div class="admin-modal-head">
                    <div>
                        <h2 class="auth-card-title" id="admin-path-picker-title"><?= e(__('admin.paths.courses.picker_title')) ?></h2>
                        <p class="admin-modal-lead"><?= e(__('admin.paths.courses.picker_lead')) ?></p>
                    </div>
                    <button class="admin-modal-close" type="button" data-action="picker-close"
                            aria-label="<?= e(__('admin.paths.courses.picker_close')) ?>">&times;</button>
                </div>

                <form class="admin-path-picker-search" id="admin-path-picker-search" role="search">
                    <label class="visually-hidden" for="admin-path-picker-q"><?= e(__('admin.paths.courses.picker_search')) ?></label>
                    <input type="search" id="admin-path-picker-q" name="q" maxlength="100"
                           autocomplete="off" placeholder="<?= e(__('admin.paths.courses.picker_search_placeholder')) ?>">
                    <button class="btn btn-ghost" type="submit"><?= e(__('admin.paths.courses.picker_search_button')) ?></button>
                </form>

                <div class="alert-nv" data-picker-feedback role="alert" hidden></div>

                <div class="admin-picker-loading" data-picker-loading hidden>
                    <span class="admin-spinner" aria-hidden="true"></span>
                    <span><?= e(__('admin.paths.courses.loading')) ?></span>
                </div>

                <div class="admin-picker-list" id="admin-path-picker-list" role="group"
                     aria-label="<?= e(__('admin.paths.courses.picker_list')) ?>">
                    <?php foreach ($available as $course): ?>
                        <label class="admin-picker-row">
                            <input type="checkbox" value="<?= (int) $course['id'] ?>"
                                   data-title="<?= e((string) $course['title']) ?>">
                            <span class="admin-picker-thumb<?= $course['cover_url'] === '' ? ' is-empty' : '' ?>">
                                <?php if ($course['cover_url'] !== ''): ?>
                                    <img src="<?= e((string) $course['cover_url']) ?>" alt="" width="56" height="32">
                                <?php else: ?>
                                    <?= icon('play') ?>
                                <?php endif; ?>
                            </span>
                            <span class="admin-picker-body">
                                <strong><?= e((string) $course['title']) ?></strong>
                                <small><?= e((string) $course['level_label']) ?></small>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="admin-state admin-state-empty" id="admin-path-picker-empty" <?= $available !== [] ? 'hidden' : '' ?>>
                    <?= icon('layers', 'admin-state-icon') ?>
                    <strong><?= e(__('admin.paths.courses.picker_empty_title')) ?></strong>
                    <p><?= e(__('admin.paths.courses.picker_empty_lead')) ?></p>
                </div>

                <div class="admin-modal-actions admin-picker-actions">
                    <span class="admin-picker-count" id="admin-path-picker-count" aria-live="polite">
                        <?= e(__('admin.paths.courses.picker_selected', ['count' => 0])) ?>
                    </span>
                    <button class="btn btn-nv" type="button" id="admin-path-picker-submit">
                        <?= e(__('admin.paths.courses.picker_submit')) ?>
                    </button>
                    <button class="btn btn-ghost" type="button" data-action="picker-close">
                        <?= e(__('admin.paths.courses.picker_close')) ?>
                    </button>
                </div>
            </dialog>

            <template id="admin-path-linked-template">
                <li class="admin-roadmap-item" draggable="true">
                    <span class="admin-roadmap-grip" aria-hidden="true"><?= icon('grip') ?></span>
                    <span class="admin-roadmap-step" data-field="step"></span>
                    <span class="admin-roadmap-thumb">
                        <img data-field="image" alt="" width="80" height="45">
                        <?= icon('play', 'admin-course-thumb-icon') ?>
                    </span>
                    <div class="admin-roadmap-body">
                        <strong class="admin-roadmap-title" data-field="title"></strong>
                        <span class="admin-roadmap-meta">
                            <span data-field="level"></span>
                            <span class="badge-nv fail" data-field="status" hidden></span>
                        </span>
                    </div>
                    <div class="admin-roadmap-actions">
                        <button class="admin-icon-btn" type="button" data-action="up"
                                aria-label="<?= e(__('admin.paths.courses.move_up')) ?>"><?= icon('chevron-up') ?></button>
                        <button class="admin-icon-btn" type="button" data-action="down"
                                aria-label="<?= e(__('admin.paths.courses.move_down')) ?>"><?= icon('chevron-down') ?></button>
                        <button class="admin-icon-btn is-danger" type="button" data-action="remove"
                                aria-label="<?= e(__('admin.paths.courses.remove')) ?>">&times;</button>
                    </div>
                </li>
            </template>

            <template id="admin-path-picker-template">
                <label class="admin-picker-row">
                    <input type="checkbox" value="">
                    <span class="admin-picker-thumb">
                        <img alt="" width="56" height="32">
                        <?= icon('play') ?>
                    </span>
                    <span class="admin-picker-body">
                        <strong></strong>
                        <small></small>
                    </span>
                </label>
            </template>
        </div>
    </div>
</section>
