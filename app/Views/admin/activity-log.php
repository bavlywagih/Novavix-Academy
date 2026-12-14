<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, pages: int, total: int, per_page: int} $pagination */
/** @var array{action: string, actor: int, from: string, to: string} $filters */
/** @var array<int, string> $actions */
/** @var array<int, array{id: int, name: string}> $actors */
/** @var bool $available */

$fmtDate = static fn ($date): string => $date !== null && $date !== '' ? date('d/m/Y H:i', strtotime((string) $date)) : '';
$fmtInputDate = static fn (string $value): string => $value !== '' ? date('d/m/Y', strtotime($value)) : '';
$queryArgs = static fn (array $extra): string => (string) http_build_query(array_filter(
    $extra,
    static fn ($value): bool => $value !== null && $value !== '' && $value !== 0
));
$pageUrl = static fn (int $page): string => url('admin/activity-log') . '?' . $queryArgs([
    'action' => $filters['action'] ?? '',
    'actor'  => (int) ($filters['actor'] ?? 0),
    'from'   => $filters['from'] ?? '',
    'to'     => $filters['to'] ?? '',
    'page'   => $page,
]);
$actionLabel = static function (string $action): string {
    $key = 'phase24.audit.actions.' . str_replace('.', '_', $action);
    $label = __($key);

    return $label === $key ? $action : $label;
};
$metaText = static function ($raw): string {
    if ($raw === null || trim((string) $raw) === '') {
        return '';
    }

    $decoded = json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        return '';
    }

    $parts = [];
    foreach ($decoded as $key => $value) {
        if (is_array($value)) {
            $value = implode('، ', array_map(static fn ($item): string => (string) $item, $value));
        } elseif (is_bool($value)) {
            $value = $value ? '1' : '0';
        }
        $parts[] = (string) $key . '=' . (string) $value;
    }

    return implode(' | ', $parts);
};
$hasFilters = ($filters['action'] ?? '') !== ''
    || (int) ($filters['actor'] ?? 0) > 0
    || ($filters['from'] ?? '') !== ''
    || ($filters['to'] ?? '') !== '';
?>
<section class="account-page admin-growth-page admin-audit-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'activity-log';
        require __DIR__ . '/partials/nav.php';
        ?>

        <header class="account-head">
            <div>
                <span class="eyebrow"><?= e(__('phase14.admin.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('phase24.audit.title')) ?></h1>
                <p class="section-lead"><?= e(__('phase24.audit.lead')) ?></p>
            </div>
        </header>

        <?php if (!$available): ?>
            <div class="course-feedback-empty"><p><?= e(__('phase14.common.unavailable')) ?></p></div>
        <?php else: ?>
            <p class="audit-note"><?= e(__('phase24.audit.privacy_note')) ?></p>

            <form class="audit-filters admin-filters" method="get"
                  action="<?= e(url('admin/activity-log')) ?>" role="search"
                  aria-label="<?= e(__('phase24.audit.filters')) ?>">
                <div class="audit-field field-nv">
                    <label for="audit-action"><?= e(__('phase24.audit.action')) ?></label>
                    <select id="audit-action" name="action">
                        <option value=""><?= e(__('phase24.audit.all_actions')) ?></option>
                        <?php foreach ($actions as $actionCode): ?>
                            <option value="<?= e($actionCode) ?>"<?= ($filters['action'] ?? '') === $actionCode ? ' selected' : '' ?>>
                                <?= e($actionLabel($actionCode)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="audit-field field-nv">
                    <label for="audit-actor"><?= e(__('phase24.audit.actor')) ?></label>
                    <select id="audit-actor" name="actor">
                        <option value=""><?= e(__('phase24.audit.all_actors')) ?></option>
                        <?php foreach ($actors as $actorRow): ?>
                            <option value="<?= (int) $actorRow['id'] ?>"<?= (int) ($filters['actor'] ?? 0) === (int) $actorRow['id'] ? ' selected' : '' ?>>
                                <?= e($actorRow['name']) ?> (#<?= (int) $actorRow['id'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="audit-field field-nv">
                    <label for="audit-from"><?= e(__('phase24.audit.from')) ?></label>
                    <input id="audit-from" name="from" type="date" dir="ltr"
                           value="<?= e((string) ($filters['from'] ?? '')) ?>">
                </div>

                <div class="audit-field field-nv">
                    <label for="audit-to"><?= e(__('phase24.audit.to')) ?></label>
                    <input id="audit-to" name="to" type="date" dir="ltr"
                           value="<?= e((string) ($filters['to'] ?? '')) ?>">
                </div>

                <div class="admin-filter-actions">
                    <button class="btn btn-nv" type="submit"><?= e(__('phase24.audit.apply')) ?></button>
                    <?php if ($hasFilters): ?>
                        <a class="btn btn-ghost" href="<?= e(url('admin/activity-log')) ?>"><?= e(__('phase24.audit.clear')) ?></a>
                    <?php endif; ?>
                </div>
            </form>

            <p class="audit-summary">
                <?= e(__('phase24.audit.total', ['count' => (int) ($pagination['total'] ?? 0)])) ?>
            </p>

            <?php if ($items === []): ?>
                <p class="course-feedback-empty"><?= e($hasFilters ? __('phase24.audit.no_matches') : __('phase24.audit.empty')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="nv-table audit-table">
                        <caption class="visually-hidden"><?= e(__('phase24.audit.table_caption')) ?></caption>
                        <thead>
                            <tr>
                                <th scope="col"><?= e(__('phase24.audit.time')) ?></th>
                                <th scope="col"><?= e(__('phase24.audit.actor')) ?></th>
                                <th scope="col"><?= e(__('phase24.audit.type')) ?></th>
                                <th scope="col"><?= e(__('phase24.audit.target')) ?></th>
                                <th scope="col"><?= e(__('phase24.audit.result')) ?></th>
                                <th scope="col"><?= e(__('phase24.audit.network')) ?></th>
                                <th scope="col"><?= e(__('phase24.audit.details')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <?php
                                $actorName = trim((string) ($item['first_name'] ?? '') . ' ' . (string) ($item['last_name'] ?? ''));
                                $meta = $metaText($item['metadata'] ?? null);
                                ?>
                                <tr>
                                    <td><?= e($fmtDate($item['created_at'] ?? '')) ?></td>
                                    <td>
                                        <strong><?= e($actorName !== '' ? $actorName : '—') ?></strong>
                                        <?php if (!empty($item['actor_user_id'])): ?>
                                            <span class="admin-table-sub">#<?= (int) $item['actor_user_id'] ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span><?= e($actionLabel((string) ($item['action'] ?? ''))) ?></span>
                                        <span class="admin-table-sub" dir="ltr"><?= e((string) ($item['action'] ?? '')) ?></span>
                                    </td>
                                    <td>
                                        <span dir="ltr"><?= e((string) ($item['target_type'] ?? '')) ?></span>
                                        <?php if (!empty($item['target_id'])): ?>
                                            <span class="admin-table-sub">#<?= (int) $item['target_id'] ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge-nv ok"><?= e(__('phase24.audit.result_success')) ?></span>
                                    </td>
                                    <td>
                                        <?php if ((string) ($item['ip'] ?? '') !== ''): ?>
                                            <span dir="ltr"><?= e((string) $item['ip']) ?></span>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($meta !== ''): ?>
                                            <code class="audit-meta"><?= e($meta) ?></code>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ((int) $pagination['pages'] > 1): ?>
                    <nav class="student-pagination" aria-label="<?= e(__('phase14.admin.pagination')) ?>">
                        <?php if ((int) $pagination['page'] > 1): ?>
                            <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] - 1)) ?>"><?= e(__('phase14.common.previous')) ?></a>
                        <?php endif; ?>
                        <span><?= e(__('phase14.admin.page', ['page' => (int) $pagination['page'], 'pages' => (int) $pagination['pages']])) ?></span>
                        <?php if ((int) $pagination['page'] < (int) $pagination['pages']): ?>
                            <a class="student-page-link" href="<?= e($pageUrl((int) $pagination['page'] + 1)) ?>"><?= e(__('phase14.common.next')) ?></a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
