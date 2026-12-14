<?php

declare(strict_types=1);

/** @var bool $supported */
/** @var array<string, mixed> $path */
/** @var array<int, array<string, mixed>> $stages */
/** @var array<int, array<string, mixed>> $courses */
/** @var bool $canManage */
/** @var array<string, mixed>|null $flash */

$baseUrl = url('admin/learning-paths/' . (int) ($path['id'] ?? 0) . '/stages');
$indexUrl = url('admin/learning-paths');
?>
<section class="account-page admin-path-stages-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'paths';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <nav class="course-breadcrumb admin-path-breadcrumb" aria-label="<?= e(__('admin.path_stages.breadcrumb')) ?>">
            <a href="<?= e($indexUrl) ?>"><?= e(__('admin.paths.title')) ?></a>
            <?= icon('chevron-left', 'course-breadcrumb-sep') ?>
            <span aria-current="page"><?= e((string) (($path['title'] ?? '') !== '' ? $path['title'] : __('admin.path_stages.title'))) ?></span>
        </nav>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.path_stages.eyebrow')) ?></span>
                <h1 class="section-title">
                    <?= e((string) (($path['title'] ?? '') !== '' ? $path['title'] : __('admin.path_stages.title'))) ?>
                </h1>
                <p class="section-lead"><?= e(__('admin.path_stages.lead')) ?></p>
            </div>
            <div class="account-actions">
                <?php if (($path['id'] ?? 0) > 0): ?>
                    <a class="btn btn-ghost" href="<?= e(url('admin/learning-paths/' . (int) $path['id'] . '/courses')) ?>">
                        <?= e(__('admin.paths.actions.courses')) ?>
                    </a>
                <?php endif; ?>
                <a class="btn btn-ghost" href="<?= e($indexUrl) ?>">
                    <?= e(__('admin.path_stages.back')) ?>
                </a>
            </div>
        </header>

        <?php if (is_array($flash) && isset($flash['type'], $flash['key'])): ?>
            <div class="alert-nv <?= $flash['type'] === 'success' ? 'alert-nv-success' : 'alert-nv-error' ?> admin-paths-flash" role="status">
                <?= e(__((string) $flash['key'], is_array($flash['replace'] ?? null) ? $flash['replace'] : [])) ?>
            </div>
        <?php endif; ?>

        <?php if (!$supported): ?>
            <div class="admin-state admin-state-empty">
                <div>
                    <strong><?= e(__('admin.path_stages.unavailable_title')) ?></strong>
                    <p><?= e(__('admin.path_stages.unavailable_lead')) ?></p>
                </div>
            </div>
        <?php else: ?>
            <div class="phase27-admin-card path-stages-intro">
                <p class="phase27-admin-note"><?= e(__('admin.path_stages.intro')) ?></p>
            </div>

            <?php if (!$canManage): ?>
                <div class="alert-nv admin-paths-flash" role="status"><?= e(__('admin.path_stages.read_only')) ?></div>
            <?php endif; ?>

            <?php if ($stages === []): ?>
                <div class="admin-state admin-state-empty">
                    <div>
                        <strong><?= e(__('admin.path_stages.empty_title')) ?></strong>
                        <p><?= e(__('admin.path_stages.empty_lead')) ?></p>
                    </div>
                </div>
            <?php else: ?>
                <div class="path-stages-admin-list">
                    <?php foreach ($stages as $i => $stage): ?>
                        <?php
                        $stageId = (int) $stage['id'];
                        $selectedIds = array_map(static fn (array $c): int => (int) $c['id'], $stage['courses'] ?? []);
                        $formId = 'path-stage-form-' . $stageId;
                        ?>
                        <article class="phase27-admin-card path-stage-admin-card" id="stage-<?= $stageId ?>">
                            <header class="path-stage-admin-head">
                                <div>
                                    <span class="badge-nv <?= !empty($stage['is_published']) ? 'ok' : 'warn' ?>">
                                        <?= e(!empty($stage['is_published']) ? __('admin.path_stages.status_published') : __('admin.path_stages.status_hidden')) ?>
                                    </span>
                                    <h2 class="path-stage-admin-title"><?= e((string) $stage['title']) ?></h2>
                                    <span class="path-stage-admin-meta">
                                        <?= e(__('admin.path_stages.order_value', ['order' => (int) $stage['sort_order']])) ?>
                                        · <?= e(__('admin.path_stages.courses_count', ['count' => count($selectedIds)])) ?>
                                    </span>
                                </div>
                                <?php if ($canManage): ?>
                                    <div class="path-stage-admin-move">
                                        <form method="post" action="<?= e($baseUrl . '/' . $stageId . '/move') ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="direction" value="up">
                                            <button class="btn btn-ghost btn-sm" type="submit" <?= $i === 0 ? 'disabled' : '' ?>>
                                                <?= e(__('admin.path_stages.move_up')) ?>
                                            </button>
                                        </form>
                                        <form method="post" action="<?= e($baseUrl . '/' . $stageId . '/move') ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="direction" value="down">
                                            <button class="btn btn-ghost btn-sm" type="submit" <?= $i === count($stages) - 1 ? 'disabled' : '' ?>>
                                                <?= e(__('admin.path_stages.move_down')) ?>
                                            </button>
                                        </form>
                                        <form method="post" action="<?= e($baseUrl . '/' . $stageId . '/delete') ?>"
                                              data-confirm="<?= e(__('admin.path_stages.delete_confirm')) ?>">
                                            <?= csrf_field() ?>
                                            <button class="btn btn-ghost btn-sm" type="submit">
                                                <?= e(__('admin.path_stages.delete')) ?>
                                            </button>
                                        </form>
                                    </div>
                                <?php endif; ?>
                            </header>

                            <form class="phase27-admin-form path-stage-form" method="post" action="<?= e($baseUrl) ?>" id="<?= e($formId) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="stage_id" value="<?= $stageId ?>">
                                <div class="phase27-admin-grid">
                                    <label class="form-field">
                                        <span><?= e(__('admin.path_stages.fields.title')) ?></span>
                                        <input class="form-control" type="text" name="title" maxlength="160" required
                                               value="<?= e((string) $stage['title']) ?>" <?= $canManage ? '' : 'disabled' ?>>
                                    </label>
                                    <label class="form-field">
                                        <span><?= e(__('admin.path_stages.fields.sort_order')) ?></span>
                                        <input class="form-control" type="number" name="sort_order" min="0" max="999999"
                                               value="<?= (int) $stage['sort_order'] ?>" <?= $canManage ? '' : 'disabled' ?>>
                                    </label>
                                </div>
                                <label class="form-field">
                                    <span><?= e(__('admin.path_stages.fields.description')) ?></span>
                                    <textarea class="form-control" name="description" rows="3" maxlength="5000"
                                              <?= $canManage ? '' : 'disabled' ?>><?= e((string) $stage['description']) ?></textarea>
                                </label>
                                <div class="phase27-admin-grid">
                                    <label class="form-field">
                                        <span><?= e(__('admin.path_stages.fields.target_skills')) ?></span>
                                        <textarea class="form-control" name="target_skills" rows="2" maxlength="2000"
                                                  placeholder="<?= e(__('admin.path_stages.fields.list_hint')) ?>"
                                                  <?= $canManage ? '' : 'disabled' ?>><?= e((string) $stage['target_skills_raw']) ?></textarea>
                                    </label>
                                    <label class="form-field">
                                        <span><?= e(__('admin.path_stages.fields.prerequisites')) ?></span>
                                        <textarea class="form-control" name="prerequisites" rows="2" maxlength="2000"
                                                  placeholder="<?= e(__('admin.path_stages.fields.list_hint')) ?>"
                                                  <?= $canManage ? '' : 'disabled' ?>><?= e((string) $stage['prerequisites_raw']) ?></textarea>
                                    </label>
                                </div>
                                <fieldset class="path-stage-courses">
                                    <legend><?= e(__('admin.path_stages.fields.courses')) ?></legend>
                                    <?php if ($courses === []): ?>
                                        <p class="phase27-admin-note"><?= e(__('admin.path_stages.no_courses')) ?></p>
                                    <?php else: ?>
                                        <div class="path-stage-courses-grid">
                                            <?php foreach ($courses as $course): ?>
                                                <?php $cid = (int) $course['id']; ?>
                                                <label class="path-stage-course-option">
                                                    <input type="checkbox" name="course_ids[]" value="<?= $cid ?>"
                                                           <?= in_array($cid, $selectedIds, true) ? 'checked' : '' ?>
                                                           <?= $canManage ? '' : 'disabled' ?>>
                                                    <span><?= e((string) $course['title']) ?></span>
                                                    <?php if (empty($course['is_published'])): ?>
                                                        <span class="badge-nv warn"><?= e(__('admin.path_stages.status_hidden')) ?></span>
                                                    <?php endif; ?>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </fieldset>
                                <div class="phase27-admin-grid">
                                    <label class="form-check path-stage-publish">
                                        <input class="form-check-input" type="checkbox" name="is_published" value="1"
                                               <?= !empty($stage['is_published']) ? 'checked' : '' ?>
                                               <?= $canManage ? '' : 'disabled' ?>>
                                        <span><?= e(__('admin.path_stages.fields.is_published')) ?></span>
                                    </label>
                                </div>
                                <?php if ($canManage): ?>
                                    <div class="path-stage-admin-actions">
                                        <button class="btn btn-nv" type="submit"><?= e(__('admin.path_stages.save')) ?></button>
                                    </div>
                                <?php endif; ?>
                            </form>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($canManage): ?>
                <section class="phase27-admin-card path-stage-new-card">
                    <h2 class="path-stage-admin-title"><?= e(__('admin.path_stages.add_title')) ?></h2>
                    <form class="phase27-admin-form path-stage-form" method="post" action="<?= e($baseUrl) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="stage_id" value="0">
                        <div class="phase27-admin-grid">
                            <label class="form-field">
                                <span><?= e(__('admin.path_stages.fields.title')) ?></span>
                                <input class="form-control" type="text" name="title" maxlength="160" required>
                            </label>
                            <label class="form-field">
                                <span><?= e(__('admin.path_stages.fields.sort_order')) ?></span>
                                <input class="form-control" type="number" name="sort_order" min="0" max="999999"
                                       value="<?= count($stages) * 10 ?>">
                            </label>
                        </div>
                        <label class="form-field">
                            <span><?= e(__('admin.path_stages.fields.description')) ?></span>
                            <textarea class="form-control" name="description" rows="3" maxlength="5000"></textarea>
                        </label>
                        <div class="phase27-admin-grid">
                            <label class="form-field">
                                <span><?= e(__('admin.path_stages.fields.target_skills')) ?></span>
                                <textarea class="form-control" name="target_skills" rows="2" maxlength="2000"
                                          placeholder="<?= e(__('admin.path_stages.fields.list_hint')) ?>"></textarea>
                            </label>
                            <label class="form-field">
                                <span><?= e(__('admin.path_stages.fields.prerequisites')) ?></span>
                                <textarea class="form-control" name="prerequisites" rows="2" maxlength="2000"
                                          placeholder="<?= e(__('admin.path_stages.fields.list_hint')) ?>"></textarea>
                            </label>
                        </div>
                        <fieldset class="path-stage-courses">
                            <legend><?= e(__('admin.path_stages.fields.courses')) ?></legend>
                            <?php if ($courses === []): ?>
                                <p class="phase27-admin-note"><?= e(__('admin.path_stages.no_courses')) ?></p>
                            <?php else: ?>
                                <div class="path-stage-courses-grid">
                                    <?php foreach ($courses as $course): ?>
                                        <label class="path-stage-course-option">
                                            <input type="checkbox" name="course_ids[]" value="<?= (int) $course['id'] ?>">
                                            <span><?= e((string) $course['title']) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </fieldset>
                        <div class="phase27-admin-grid">
                            <label class="form-check path-stage-publish">
                                <input class="form-check-input" type="checkbox" name="is_published" value="1" checked>
                                <span><?= e(__('admin.path_stages.fields.is_published')) ?></span>
                            </label>
                        </div>
                        <div class="path-stage-admin-actions">
                            <button class="btn btn-nv" type="submit"><?= e(__('admin.path_stages.add_submit')) ?></button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
