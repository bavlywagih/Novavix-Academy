<?php

declare(strict_types=1);

/**
 * Code Lab workspace.
 *
 * @var array<int, array<string, mixed>> $projects
 * @var array<string, array{label: string, mode: string, run: string, extension: string, support: string, reason: string}> $languages
 * @var array<int, string> $templates
 * @var bool $sqlReady
 * @var bool $phpReady
 * @var bool $installed
 * @var array<string, int> $limits
 * @var array<string, mixed> $summary
 */

$sqlReason = $sqlReady ? (string) __('code_lab.support.preview_reason') : (string) __('code_lab.support.sql_reason');
$templateLabels = [];
foreach ($templates as $key) {
    $templateLabels[$key] = (string) __('code_lab.templates.' . $key);
}
$formatBytes = static function (int $bytes): string {
    if ($bytes >= 1048576) {
        return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . ' MB';
    }

    return (string) max(1, (int) round($bytes / 1024)) . ' KB';
};
$i18n = [
    'saved'                 => __('code_lab.toolbar.saved'),
    'saving'                => __('code_lab.toolbar.saving'),
    'unsaved'               => __('code_lab.toolbar.unsaved'),
    'copy'                  => __('code_lab.toolbar.copy'),
    'copied'                => __('code_lab.toolbar.copied'),
    'run'                   => __('code_lab.toolbar.run'),
    'running'               => __('code_lab.toolbar.running'),
    'delete'                => __('code_lab.dialogs.delete'),
    'confirm_project_title' => __('code_lab.dialogs.delete_project_title'),
    'confirm_project_text'  => __('code_lab.dialogs.delete_project_confirm'),
    'confirm_file_title'    => __('code_lab.dialogs.delete_file_title'),
    'confirm_file_text'     => __('code_lab.dialogs.delete_file_confirm'),
    'preview_title'         => __('code_lab.result.preview'),
    'sql_title'             => __('code_lab.result.sql_title'),
    'php_title'             => __('code_lab.result.php_title'),
    'php_unavailable_title' => __('code_lab.result.php_unavailable_title'),
    'php_empty'             => __('code_lab.result.php_placeholder'),
    'php_error_title'       => __('code_lab.errors.server'),
    'editing_title'         => __('code_lab.result.editing_title'),
    'network'               => __('code_lab.errors.server'),
    'session'               => __('code_lab.errors.guest'),
    'sql_rows'              => __('code_lab.result.sql_rows'),
    'sql_affected'          => __('code_lab.result.sql_affected'),
    'sql_insert_id'         => __('code_lab.result.sql_insert_id'),
    'sql_elapsed'           => __('code_lab.result.sql_elapsed'),
    'sql_statement'         => __('code_lab.result.sql_statement'),
    'sql_table'             => __('code_lab.result.sql_table'),
    'sql_truncated'         => __('code_lab.result.sql_truncated', ['rows' => (int) $limits['sqlRows']]),
    'sql_back'              => __('code_lab.result.sql_back'),
    'sql_no_rows'           => __('code_lab.result.sql_no_rows'),
    'sql_error_title'       => __('code_lab.errors.db_error'),
    'sql_unavailable_title' => __('code_lab.result.sql_unavailable_title'),
    'empty'                 => __('code_lab.result.empty'),
    'files_for'             => __('code_lab.sidebar.files_for'),
    'too_large'             => __('code_lab.errors.preview_too_large'),
    'reset'                 => __('code_lab.toolbar.reset'),
    'reset_armed'           => __('code_lab.toolbar.reset_armed'),
    'console_title'         => __('code_lab.console.title'),
    'console_empty'         => __('code_lab.console.empty'),
    'console_clear'         => __('code_lab.console.clear'),
    'duplicate'             => __('code_lab.sidebar.duplicate'),
    'preview_desktop'       => __('code_lab.result.size_desktop'),
    'preview_tablet'        => __('code_lab.result.size_tablet'),
    'preview_mobile'        => __('code_lab.result.size_mobile'),
    'sql_reset'             => __('code_lab.sidebar.sql_reset'),
    'confirm_sql_title'     => __('code_lab.dialogs.reset_sql_title'),
    'confirm_sql_text'      => __('code_lab.dialogs.reset_sql_confirm'),
];
?>
<section class="section code-lab-page" data-code-lab
         data-endpoint="<?= e(url('code-lab')) ?>"
         data-languages="<?= e(json_encode($languages, JSON_UNESCAPED_UNICODE)) ?>"
         data-templates="<?= e(json_encode($templateLabels, JSON_UNESCAPED_UNICODE)) ?>"
         data-i18n="<?= e(json_encode($i18n, JSON_UNESCAPED_UNICODE)) ?>"
         data-installed="<?= $installed ? '1' : '0' ?>"
         data-sql-ready="<?= $sqlReady ? '1' : '0' ?>"
         data-php-ready="<?= !empty($phpReady) ? '1' : '0' ?>">
    <div class="nv-container code-lab-container">
        <header class="code-lab-head">
            <div class="code-lab-head-copy">
                <span class="eyebrow"><?= e(__('code_lab.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('code_lab.title')) ?></h1>
                <p class="section-lead"><?= e(__('code_lab.lead')) ?></p>
            </div>
            <div class="code-lab-legend" aria-label="<?= e(__('code_lab.support.label')) ?>">
                <span class="code-lab-badge is-run"><span aria-hidden="true"></span><?= e(__('code_lab.support.run_supported')) ?></span>
                <span class="code-lab-badge is-edit"><span aria-hidden="true"></span><?= e(__('code_lab.support.editing_only')) ?></span>
                <span class="code-lab-badge is-off"><span aria-hidden="true"></span><?= e(__('code_lab.support.unavailable')) ?></span>
            </div>
        </header>

        <div class="code-lab-banner" data-lab-banner role="alert" hidden>
            <span data-lab-banner-text></span>
            <button type="button" class="code-lab-icon-btn" data-action="banner-close" aria-label="<?= e(__('code_lab.close')) ?>">
                <?= icon('x') ?>
            </button>
        </div>

        <?php if (!$installed): ?>
            <div class="code-lab-notice is-warn" data-lab-install-notice role="status">
                <strong><?= e(__('code_lab.storage.unavailable_title')) ?></strong>
                <p><?= e(__('code_lab.storage.unavailable_reason')) ?></p>
            </div>
        <?php endif; ?>

        <div class="code-lab-workspace is-showing-editor" data-lab-workspace>
            <div class="code-lab-tabs" role="tablist">
                <button type="button" class="code-lab-tab is-active" role="tab" aria-selected="true" data-action="tab-editor">
                    <?= e(__('code_lab.toolbar.editor_tab')) ?>
                </button>
                <button type="button" class="code-lab-tab" role="tab" aria-selected="false" data-action="tab-result">
                    <?= e(__('code_lab.toolbar.result_tab')) ?>
                </button>
            </div>
            <aside class="code-lab-sidebar" aria-label="<?= e(__('code_lab.sidebar.label')) ?>">
                <div class="code-lab-side-group">
                    <div class="code-lab-side-head">
                        <h2><?= e(__('code_lab.sidebar.projects')) ?></h2>
                        <button type="button" class="code-lab-icon-btn" data-action="new-project"
                                title="<?= e(__('code_lab.sidebar.new_project')) ?>"
                                aria-label="<?= e(__('code_lab.sidebar.new_project')) ?>"<?= $installed ? '' : ' disabled' ?>>
                            <?= icon('plus') ?>
                        </button>
                    </div>
                    <ul class="code-lab-projects" data-lab-projects>
                        <?php foreach ($projects as $project): ?>
                            <li class="code-lab-project" data-project-id="<?= (int) $project['id'] ?>">
                                <button type="button" class="code-lab-project-open" data-action="open-project" data-id="<?= (int) $project['id'] ?>">
                                    <?= icon('code') ?>
                                    <span class="code-lab-project-name"><?= e((string) $project['name']) ?></span>
                                    <span class="code-lab-project-meta"><?= (int) $project['file_count'] ?></span>
                                </button>
                                <div class="code-lab-project-tools">
                                    <button type="button" class="code-lab-icon-btn" data-action="rename-project" data-id="<?= (int) $project['id'] ?>"
                                            title="<?= e(__('code_lab.sidebar.rename')) ?>" aria-label="<?= e(__('code_lab.sidebar.rename')) ?>">
                                        <?= icon('pen') ?>
                                    </button>
                                    <button type="button" class="code-lab-icon-btn" data-action="duplicate-project" data-id="<?= (int) $project['id'] ?>"
                                            title="<?= e(__('code_lab.sidebar.duplicate')) ?>" aria-label="<?= e(__('code_lab.sidebar.duplicate')) ?>">
                                        <?= icon('layers') ?>
                                    </button>
                                    <button type="button" class="code-lab-icon-btn is-danger" data-action="delete-project" data-id="<?= (int) $project['id'] ?>"
                                            title="<?= e(__('code_lab.sidebar.delete')) ?>" aria-label="<?= e(__('code_lab.sidebar.delete')) ?>">
                                        <?= icon('x') ?>
                                    </button>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="code-lab-side-empty" data-lab-projects-empty <?= $projects === [] ? '' : 'hidden' ?>>
                        <?= e(__('code_lab.sidebar.no_projects')) ?>
                    </p>
                </div>

                <div class="code-lab-side-group code-lab-files-group" data-lab-files-group hidden>
                    <div class="code-lab-side-head">
                        <h2 data-lab-files-title><?= e(__('code_lab.sidebar.files')) ?></h2>
                        <button type="button" class="code-lab-icon-btn" data-action="new-file"
                                title="<?= e(__('code_lab.sidebar.new_file')) ?>"
                                aria-label="<?= e(__('code_lab.sidebar.new_file')) ?>">
                            <?= icon('plus') ?>
                        </button>
                    </div>
                    <ul class="code-lab-files" data-lab-files></ul>
                    <p class="code-lab-side-empty" data-lab-files-empty hidden><?= e(__('code_lab.sidebar.no_files')) ?></p>
                </div>

                <div class="code-lab-side-group" data-lab-tables-group hidden>
                    <div class="code-lab-side-head">
                        <h2><?= e(__('code_lab.sidebar.tables')) ?></h2>
                    </div>
                    <ul class="code-lab-tables" data-lab-tables></ul>
                    <p class="code-lab-side-empty" data-lab-tables-empty hidden><?= e(__('code_lab.sidebar.no_tables')) ?></p>
                    <button type="button" class="btn btn-ghost btn-sm code-lab-sql-reset" data-action="reset-sql">
                        <?= icon('rotate', 'btn-icon') ?>
                        <span><?= e(__('code_lab.sidebar.sql_reset')) ?></span>
                    </button>
                </div>

                <p class="code-lab-limits">
                    <span><?= e(__('code_lab.limits.label')) ?>:</span>
                    <?= e(__('code_lab.limits.projects')) ?> <?= (int) $limits['projects'] ?>
                    · <?= e(__('code_lab.limits.files')) ?> <?= (int) $limits['files'] ?>
                    · <?= e(__('code_lab.limits.file_size')) ?> <?= e($formatBytes((int) $limits['fileBytes'])) ?>
                    <?php if ($sqlReady): ?>
                        · <?= e(__('code_lab.limits.sql_tables')) ?> <?= (int) $limits['sqlTables'] ?>
                    <?php endif; ?>
                </p>
            </aside>

            <section class="code-lab-editor-pane" data-lab-editor-pane aria-label="<?= e(__('code_lab.editor.label')) ?>">
                <div class="code-lab-filebar">
                    <div class="code-lab-filebar-main">
                        <span class="code-lab-file-name" data-lab-file-name><?= e(__('code_lab.editor.no_project')) ?></span>
                        <span class="code-lab-save-state" data-lab-save-state aria-live="polite"></span>
                    </div>
                    <div class="code-lab-actions">
                        <span class="code-lab-badge" data-lab-support-badge hidden></span>
                        <button type="button" class="btn btn-ghost btn-sm" data-action="reset-file" disabled>
                            <?= icon('rotate', 'btn-icon') ?>
                            <span data-reset-label><?= e(__('code_lab.toolbar.reset')) ?></span>
                        </button>
                        <button type="button" class="btn btn-ghost btn-sm" data-action="copy" disabled>
                            <?= e(__('code_lab.toolbar.copy')) ?>
                        </button>
                        <button type="button" class="btn btn-ghost btn-sm code-lab-collapse-btn" data-action="toggle-editor"
                                aria-pressed="false">
                            <span data-label-hide><?= e(__('code_lab.toolbar.hide_editor')) ?></span>
                            <span data-label-show hidden><?= e(__('code_lab.toolbar.show_editor')) ?></span>
                        </button>
                        <button type="button" class="btn btn-nv btn-sm" data-action="run" disabled>
                            <?= icon('play', 'btn-icon') ?>
                            <span data-run-label><?= e(__('code_lab.toolbar.run')) ?></span>
                        </button>
                    </div>
                </div>

                <div class="code-lab-editor-wrap">
                    <textarea class="code-lab-fallback" data-lab-fallback spellcheck="false" aria-label="<?= e(__('code_lab.editor.label')) ?>" hidden></textarea>
                    <div class="code-lab-editor" data-lab-editor></div>
                    <div class="code-lab-editor-empty" data-lab-editor-empty>
                        <?= icon('code') ?>
                        <p><?= e(__('code_lab.editor.empty')) ?></p>
                    </div>
                </div>
            </section>

            <section class="code-lab-result-pane" data-lab-result-pane aria-label="<?= e(__('code_lab.result.label')) ?>">
                <div class="code-lab-resultbar">
                    <span class="code-lab-result-title" data-lab-result-title><?= e(__('code_lab.result.preview')) ?></span>
                    <div class="code-lab-actions">
                        <div class="code-lab-preview-sizes" data-lab-preview-sizes role="group" aria-label="<?= e(__('code_lab.result.sizes_label')) ?>">
                            <button type="button" class="code-lab-size-btn is-active" data-action="preview-size" data-size="desktop"
                                    aria-pressed="true" title="<?= e(__('code_lab.result.size_desktop')) ?>"
                                    aria-label="<?= e(__('code_lab.result.size_desktop')) ?>">
                                <?= icon('maximize') ?>
                            </button>
                            <button type="button" class="code-lab-size-btn" data-action="preview-size" data-size="tablet"
                                    aria-pressed="false" title="<?= e(__('code_lab.result.size_tablet')) ?>"
                                    aria-label="<?= e(__('code_lab.result.size_tablet')) ?>">
                                <?= icon('theater') ?>
                            </button>
                            <button type="button" class="code-lab-size-btn" data-action="preview-size" data-size="mobile"
                                    aria-pressed="false" title="<?= e(__('code_lab.result.size_mobile')) ?>"
                                    aria-label="<?= e(__('code_lab.result.size_mobile')) ?>">
                                <?= icon('keyboard') ?>
                            </button>
                        </div>
                        <button type="button" class="btn btn-ghost btn-sm code-lab-collapse-btn" data-action="toggle-result"
                                aria-pressed="false">
                            <span data-label-hide><?= e(__('code_lab.toolbar.hide_result')) ?></span>
                            <span data-label-show hidden><?= e(__('code_lab.toolbar.show_result')) ?></span>
                        </button>
                    </div>
                </div>

                <div class="code-lab-preview" data-lab-preview-wrap>
                    <iframe class="code-lab-frame" data-lab-frame hidden
                            sandbox="allow-scripts" referrerpolicy="no-referrer"
                            title="<?= e(__('code_lab.result.preview')) ?>"></iframe>
                    <div class="code-lab-preview-empty" data-lab-preview-empty>
                        <?= icon('play') ?>
                        <p><?= e(__('code_lab.result.empty')) ?></p>
                        <p class="code-lab-note"><?= e(__('code_lab.result.sandbox_note')) ?></p>
                    </div>
                </div>

                <div class="code-lab-sql" data-lab-sql hidden>
                    <div class="code-lab-sql-empty" data-lab-sql-empty>
                        <p><?= e(__('code_lab.result.sql_placeholder')) ?></p>
                        <?php if (!$sqlReady): ?>
                            <div class="code-lab-notice is-warn">
                                <strong><?= e(__('code_lab.result.sql_unavailable_title')) ?></strong>
                                <p><?= e(__('code_lab.support.sql_reason')) ?></p>
                            </div>
                        <?php else: ?>
                            <div class="code-lab-examples">
                                <p class="code-lab-note"><?= e(__('code_lab.result.sql_ready')) ?></p>
                                <p class="code-lab-note"><?= e(__('code_lab.result.sql_examples')) ?>:</p>
                                <ul>
                                    <li><code dir="ltr"><?= e(__('code_lab.result.sql_example_create')) ?></code></li>
                                    <li><code dir="ltr"><?= e(__('code_lab.result.sql_example_insert')) ?></code></li>
                                    <li><code dir="ltr"><?= e(__('code_lab.result.sql_example_select')) ?></code></li>
                                </ul>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="code-lab-sql-output" data-lab-sql-output hidden></div>
                </div>

                <div class="code-lab-sql code-lab-php" data-lab-php hidden>
                    <p class="code-lab-note" data-lab-php-empty><?= e(__('code_lab.result.php_placeholder')) ?></p>
                    <pre class="code-lab-php-output" data-lab-php-output dir="ltr" hidden></pre>
                </div>

                <div class="code-lab-static" data-lab-static hidden>
                    <div class="code-lab-static-icon"><?= icon('lock') ?></div>
                    <h2 data-lab-static-title><?= e(__('code_lab.result.editing_title')) ?></h2>
                    <p data-lab-static-reason></p>
                </div>

                <div class="code-lab-console" data-lab-console hidden>
                    <div class="code-lab-console-head">
                        <span><?= e(__('code_lab.console.title')) ?></span>
                        <button type="button" class="code-lab-console-clear" data-action="clear-console">
                            <?= e(__('code_lab.console.clear')) ?>
                        </button>
                    </div>
                    <ol class="code-lab-console-output" data-lab-console-output></ol>
                    <p class="code-lab-console-empty" data-lab-console-empty><?= e(__('code_lab.console.empty')) ?></p>
                </div>
            </section>
        </div>
    </div>

    <input type="hidden" id="code-lab-csrf" value="<?= e(csrf_token()) ?>">

    <dialog class="code-lab-dialog" data-dialog="project" aria-labelledby="code-lab-dialog-project-title">
        <form data-dialog-form="project">
            <h2 id="code-lab-dialog-project-title"><?= e(__('code_lab.dialogs.new_project_title')) ?></h2>
            <p class="code-lab-dialog-lead"><?= e(__('code_lab.dialogs.new_project_lead')) ?></p>
            <label class="code-lab-field">
                <span><?= e(__('code_lab.dialogs.name')) ?></span>
                <input type="text" name="name" maxlength="80" required autocomplete="off">
            </label>
            <label class="code-lab-field">
                <span><?= e(__('code_lab.dialogs.template')) ?></span>
                <select name="template">
                    <?php foreach ($templateLabels as $key => $label): ?>
                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <p class="code-lab-dialog-error" data-dialog-error hidden></p>
            <div class="code-lab-dialog-actions">
                <button type="button" class="btn btn-ghost btn-sm" data-dialog-cancel><?= e(__('code_lab.dialogs.cancel')) ?></button>
                <button type="submit" class="btn btn-nv btn-sm"><?= e(__('code_lab.dialogs.create')) ?></button>
            </div>
        </form>
    </dialog>

    <dialog class="code-lab-dialog" data-dialog="rename" aria-labelledby="code-lab-dialog-rename-title">
        <form data-dialog-form="rename">
            <h2 id="code-lab-dialog-rename-title"><?= e(__('code_lab.dialogs.rename_title')) ?></h2>
            <label class="code-lab-field">
                <span><?= e(__('code_lab.dialogs.name')) ?></span>
                <input type="text" name="name" maxlength="80" required autocomplete="off">
            </label>
            <p class="code-lab-dialog-error" data-dialog-error hidden></p>
            <div class="code-lab-dialog-actions">
                <button type="button" class="btn btn-ghost btn-sm" data-dialog-cancel><?= e(__('code_lab.dialogs.cancel')) ?></button>
                <button type="submit" class="btn btn-nv btn-sm"><?= e(__('code_lab.toolbar.save')) ?></button>
            </div>
        </form>
    </dialog>

    <dialog class="code-lab-dialog" data-dialog="file" aria-labelledby="code-lab-dialog-file-title">
        <form data-dialog-form="file">
            <h2 id="code-lab-dialog-file-title"><?= e(__('code_lab.dialogs.new_file_title')) ?></h2>
            <p class="code-lab-dialog-lead"><?= e(__('code_lab.dialogs.new_file_lead')) ?></p>
            <label class="code-lab-field">
                <span><?= e(__('code_lab.dialogs.path')) ?></span>
                <input type="text" name="path" maxlength="191" required autocomplete="off" dir="ltr" placeholder="style.css">
            </label>
            <p class="code-lab-dialog-error" data-dialog-error hidden></p>
            <div class="code-lab-dialog-actions">
                <button type="button" class="btn btn-ghost btn-sm" data-dialog-cancel><?= e(__('code_lab.dialogs.cancel')) ?></button>
                <button type="submit" class="btn btn-nv btn-sm"><?= e(__('code_lab.dialogs.create_file')) ?></button>
            </div>
        </form>
    </dialog>

    <dialog class="code-lab-dialog" data-dialog="confirm" aria-labelledby="code-lab-dialog-confirm-title">
        <form data-dialog-form="confirm">
            <h2 id="code-lab-dialog-confirm-title" data-confirm-title></h2>
            <p class="code-lab-dialog-lead" data-confirm-message></p>
            <div class="code-lab-dialog-actions">
                <button type="button" class="btn btn-ghost btn-sm" data-dialog-cancel><?= e(__('code_lab.dialogs.cancel')) ?></button>
                <button type="submit" class="btn btn-danger btn-sm"><?= e(__('code_lab.dialogs.delete')) ?></button>
            </div>
        </form>
    </dialog>
</section>
