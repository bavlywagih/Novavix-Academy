<?php

declare(strict_types=1);

/** @var array<int, array<string, mixed>> $items */
/** @var array{page: int, per_page: int, total: int, pages: int} $pagination */
/** @var array{q: string, status: string, page: int} $query */
/** @var array<int, array{value: string, label: string}> $statuses */
/** @var string $summary */
/** @var bool $canRevoke */
/** @var bool $canManage */
/** @var array{progress_threshold: int, assignment_threshold: int} $policy */
/** @var int $autoCompletePercent */
/** @var array<int, array{id: int, title: string}> $courses */
/** @var array{type: string, key: string, replace: array<string, string|int>}|null $flash */

$hasRows = $items !== [];
$baseUrl = url('admin/certificates');
?>
<section class="account-page admin-certificates-page">
    <div class="nv-container admin-shell">
        <?php
        $active = 'certificates';
        require __DIR__ . '/../partials/nav.php';
        ?>

        <header class="account-head admin-users-head">
            <div>
                <span class="eyebrow"><?= e(__('admin.certificates.eyebrow')) ?></span>
                <h1 class="section-title"><?= e(__('admin.certificates.title')) ?></h1>
                <p class="section-lead"><?= e(__('admin.certificates.lead')) ?></p>
            </div>
            <div class="account-actions">
                <a class="btn btn-ghost" href="<?= e(url('admin')) ?>">
                    <?= icon('shield', 'btn-icon') ?><?= e(__('admin.nav.dashboard')) ?>
                </a>
            </div>
        </header>

        <?php if ($flash !== null): ?>
            <div class="alert-nv <?= e($flash['type'] === 'error' ? 'error' : 'ok') ?>" role="status">
                <?= e(__($flash['key'], $flash['replace'])) ?>
            </div>
        <?php endif; ?>

        <?php if ($canManage): ?>
            <section class="admin-eligibility" id="eligibility" aria-labelledby="admin-eligibility-title">
                <div class="admin-eligibility-head">
                    <div>
                        <h2 class="account-card-title" id="admin-eligibility-title">
                            <?= e(__('admin.certificates.eligibility.title')) ?>
                        </h2>
                        <p class="section-lead"><?= e(__('admin.certificates.eligibility.lead')) ?></p>
                    </div>
                </div>

                <div class="admin-eligibility-grid">
                    <form class="admin-eligibility-card"
                          method="post"
                          action="<?= e(url('admin/certificates/policy')) ?>">
                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                        <h3><?= e(__('admin.certificates.eligibility.policy_title')) ?></h3>
                        <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.policy_hint')) ?></p>

                        <div class="field-nv">
                            <label for="cert-progress-threshold">
                                <?= e(__('admin.certificates.eligibility.progress_threshold')) ?>
                            </label>
                            <input type="number"
                                   id="cert-progress-threshold"
                                   name="progress_threshold"
                                   value="<?= (int) $policy['progress_threshold'] ?>"
                                   min="0"
                                   max="100"
                                   step="1"
                                   inputmode="numeric"
                                   required>
                            <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.threshold_hint')) ?></p>
                        </div>

                        <div class="field-nv">
                            <label for="cert-assignment-threshold">
                                <?= e(__('admin.certificates.eligibility.assignment_threshold')) ?>
                            </label>
                            <input type="number"
                                   id="cert-assignment-threshold"
                                   name="assignment_threshold"
                                   value="<?= (int) $policy['assignment_threshold'] ?>"
                                   min="0"
                                   max="100"
                                   step="1"
                                   inputmode="numeric"
                                   required>
                            <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.assignment_hint')) ?></p>
                        </div>

                        <?php /* Stored as a setting (learning.auto_complete_percent), not a column:
                                no migration is needed and the value applies site-wide. */ ?>
                        <div class="field-nv">
                            <label for="auto-complete-percent">
                                <?= e(__('admin.certificates.eligibility.auto_complete')) ?>
                            </label>
                            <input type="number"
                                   id="auto-complete-percent"
                                   name="auto_complete_percent"
                                   value="<?= (int) ($autoCompletePercent ?? 90) ?>"
                                   min="0"
                                   max="100"
                                   step="1"
                                   inputmode="numeric"
                                   required>
                            <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.auto_complete_hint')) ?></p>
                        </div>

                        <div class="admin-eligibility-actions">
                            <button class="btn btn-nv" type="submit">
                                <?= e(__('admin.certificates.eligibility.save_policy')) ?>
                            </button>
                        </div>
                    </form>

                    <form class="admin-eligibility-card"
                          method="post"
                          action="<?= e(url('admin/certificates/exceptions')) ?>">
                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
                        <h3><?= e(__('admin.certificates.eligibility.exception_title')) ?></h3>
                        <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.exception_hint')) ?></p>

                        <div class="field-nv">
                            <label for="cert-exception-email">
                                <?= e(__('admin.certificates.eligibility.student_email')) ?>
                            </label>
                            <input type="email"
                                   id="cert-exception-email"
                                   name="student_email"
                                   dir="ltr"
                                   maxlength="191"
                                   autocomplete="off"
                                   required>
                        </div>

                        <div class="field-nv">
                            <label for="cert-exception-course">
                                <?= e(__('admin.certificates.eligibility.course')) ?>
                            </label>
                            <select id="cert-exception-course" name="course_id" required>
                                <option value=""><?= e(__('admin.certificates.eligibility.choose_course')) ?></option>
                                <?php foreach ($courses as $course): ?>
                                    <option value="<?= (int) $course['id'] ?>"><?= e((string) $course['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="field-nv">
                            <label for="cert-exception-reason">
                                <?= e(__('admin.certificates.eligibility.reason')) ?>
                            </label>
                            <textarea id="cert-exception-reason"
                                      name="reason"
                                      rows="3"
                                      minlength="<?= (int) \App\Services\CertificateService::MIN_POLICY_REASON_LENGTH ?>"
                                      maxlength="<?= (int) \App\Services\CertificateService::MAX_REASON_LENGTH ?>"
                                      required></textarea>
                            <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.reason_hint')) ?></p>
                        </div>

                        <div class="admin-eligibility-actions">
                            <button class="btn btn-nv" type="submit">
                                <?= e(__('admin.certificates.eligibility.grant')) ?>
                            </button>
                        </div>
                    </form>
                </div>

                <div class="admin-eligibility-card admin-assessment-policy-card"
                     id="assessment-policy"
                     data-assessment-policy
                     data-endpoint="<?= e(url('admin/certificates/course-policy')) ?>"
                     data-supported="<?= !empty($assessmentSupported) ? '1' : '0' ?>"
                     data-label-stored="<?= e(__('admin.certificates.eligibility.source_stored')) ?>"
                     data-label-default="<?= e(__('admin.certificates.eligibility.source_default')) ?>"
                     data-label-loading="<?= e(__('admin.certificates.eligibility.loading_policy')) ?>"
                     data-label-error="<?= e(__('admin.certificates.eligibility.errors.server')) ?>">
                    <div class="admin-assessment-policy-head">
                        <div>
                            <h3><?= e(__('admin.certificates.eligibility.assessment_title')) ?></h3>
                            <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.assessment_hint')) ?></p>
                        </div>
                    </div>

                    <?php if (empty($assessmentSupported)): ?>
                        <div class="alert-nv error" role="status">
                            <?= e(__('admin.certificates.eligibility.assessment_unavailable')) ?>
                        </div>
                    <?php endif; ?>

                    <form method="post"
                          action="<?= e(url('admin/certificates/course-policy')) ?>"
                          class="admin-assessment-policy-form"
                          data-assessment-policy-form>
                        <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                        <div class="field-nv">
                            <label for="assessment-course"><?= e(__('admin.certificates.eligibility.assessment_course')) ?></label>
                            <select id="assessment-course" name="course_id" required data-assessment-course>
                                <option value=""><?= e(__('admin.certificates.eligibility.choose_course')) ?></option>
                                <?php foreach ($courses as $course): ?>
                                    <option value="<?= (int) $course['id'] ?>"><?= e((string) $course['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="admin-create-hint" data-assessment-source></p>
                        </div>

                        <div class="admin-assessment-grid">
                            <div class="field-nv">
                                <label for="assessment-lessons-weight"><?= e(__('admin.certificates.eligibility.lessons_weight')) ?></label>
                                <input type="number" id="assessment-lessons-weight" name="lessons_weight" min="0" max="100" step="1" inputmode="numeric" value="40" required data-policy-field>
                            </div>
                            <div class="field-nv">
                                <label for="assessment-assignments-weight"><?= e(__('admin.certificates.eligibility.assignments_weight')) ?></label>
                                <input type="number" id="assessment-assignments-weight" name="assignments_weight" min="0" max="100" step="1" inputmode="numeric" value="30" required data-policy-field>
                            </div>
                            <div class="field-nv">
                                <label for="assessment-quizzes-weight"><?= e(__('admin.certificates.eligibility.quizzes_weight')) ?></label>
                                <input type="number" id="assessment-quizzes-weight" name="quizzes_weight" min="0" max="100" step="1" inputmode="numeric" value="30" required data-policy-field>
                            </div>
                        </div>
                        <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.weights_hint')) ?></p>

                        <div class="admin-assessment-grid">
                            <div class="field-nv">
                                <label for="assessment-average-policy"><?= e(__('admin.certificates.eligibility.assignment_average_policy')) ?></label>
                                <select id="assessment-average-policy" name="assignment_average_policy" data-policy-field>
                                    <option value="graded_only"><?= e(__('admin.certificates.eligibility.average_graded_only')) ?></option>
                                    <option value="zero_ungraded"><?= e(__('admin.certificates.eligibility.average_zero_ungraded')) ?></option>
                                </select>
                                <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.average_hint')) ?></p>
                            </div>
                            <div class="field-nv">
                                <label for="assessment-resubmission-scoring"><?= e(__('admin.certificates.eligibility.resubmission_scoring')) ?></label>
                                <select id="assessment-resubmission-scoring" name="resubmission_scoring" data-policy-field>
                                    <option value="best"><?= e(__('admin.certificates.eligibility.scoring_best')) ?></option>
                                    <option value="latest"><?= e(__('admin.certificates.eligibility.scoring_latest')) ?></option>
                                </select>
                                <p class="admin-create-hint"><?= e(__('admin.certificates.eligibility.scoring_hint')) ?></p>
                            </div>
                        </div>

                        <div class="admin-assessment-grid">
                            <div class="field-nv">
                                <label for="assessment-min-progress"><?= e(__('admin.certificates.eligibility.min_progress')) ?></label>
                                <input type="number" id="assessment-min-progress" name="min_progress" min="0" max="100" step="1" inputmode="numeric" value="60" required data-policy-field>
                            </div>
                            <div class="field-nv">
                                <label for="assessment-min-assignment"><?= e(__('admin.certificates.eligibility.min_assignment_avg')) ?></label>
                                <input type="number" id="assessment-min-assignment" name="min_assignment_avg" min="0" max="100" step="1" inputmode="numeric" value="60" required data-policy-field>
                            </div>
                            <div class="field-nv">
                                <label for="assessment-min-quiz"><?= e(__('admin.certificates.eligibility.min_quiz_avg')) ?></label>
                                <input type="number" id="assessment-min-quiz" name="min_quiz_avg" min="0" max="100" step="1" inputmode="numeric" value="60" required data-policy-field>
                            </div>
                            <div class="field-nv">
                                <label for="assessment-min-final"><?= e(__('admin.certificates.eligibility.min_final_grade')) ?></label>
                                <input type="number" id="assessment-min-final" name="min_final_grade" min="0" max="100" step="1" inputmode="numeric" value="0" required data-policy-field>
                            </div>
                        </div>

                        <div class="admin-assessment-checks">
                            <label class="admin-check">
                                <input type="hidden" name="require_assignments" value="0">
                                <input type="checkbox" name="require_assignments" value="1" checked data-policy-check>
                                <span><?= e(__('admin.certificates.eligibility.require_assignments')) ?></span>
                            </label>
                            <label class="admin-check">
                                <input type="hidden" name="require_quizzes" value="0">
                                <input type="checkbox" name="require_quizzes" value="1" data-policy-check>
                                <span><?= e(__('admin.certificates.eligibility.require_quizzes')) ?></span>
                            </label>
                        </div>

                        <div class="admin-eligibility-actions">
                            <button class="btn btn-nv" type="submit" <?= empty($assessmentSupported) ? 'disabled' : '' ?>>
                                <?= e(__('admin.certificates.eligibility.save_course_policy')) ?>
                            </button>
                        </div>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <div class="admin-certificates"
             id="admin-certificates"
             data-endpoint="<?= e(url('admin/certificates/data')) ?>"
             data-detail-base="<?= e($baseUrl) ?>"
             data-base-url="<?= e($baseUrl) ?>"
             data-can-revoke="<?= $canRevoke ? '1' : '0' ?>"
             data-label-loading="<?= e(__('admin.certificates.loading')) ?>"
             data-label-summary="<?= e(__('admin.certificates.summary', ['from' => ':from', 'to' => ':to', 'total' => ':total'])) ?>"
             data-label-summary-empty="<?= e(__('admin.certificates.summary_empty')) ?>"
             data-label-error="<?= e(__('admin.certificates.error_lead')) ?>"
             data-label-revoke-lead="<?= e(__('admin.certificates.revoke.lead', ['number' => ':number'])) ?>"
             data-label-revoked="<?= e(__('admin.certificates.actions.revoked')) ?>"
             data-label-uncertain="<?= e(__('admin.certificates.actions.result_uncertain')) ?>"
             data-label-required="<?= e(__('admin.certificates.errors.reason_required')) ?>"
             data-label-not-provided="<?= e(__('admin.certificates.details.not_provided')) ?>"
             data-label-creating="<?= e(__('admin.certificates.revoke.submitting')) ?>"
             data-label-valid="<?= e(__('admin.certificates.status.valid')) ?>"
             data-label-invalid="<?= e(__('admin.certificates.status.revoked')) ?>"
             data-label-details="<?= e(__('admin.certificates.actions.details')) ?>"
             data-label-revoke="<?= e(__('admin.certificates.actions.revoke')) ?>"
             data-label-page="<?= e(__('admin.certificates.pagination.page', ['page' => ':page', 'pages' => ':pages'])) ?>"
             data-label-revoked-meta="<?= e(__('admin.certificates.details.revoked_meta', ['date' => ':date', 'name' => ':name'])) ?>"
             data-col-number="<?= e(__('admin.certificates.columns.number')) ?>"
             data-col-student="<?= e(__('admin.certificates.columns.student')) ?>"
             data-col-course="<?= e(__('admin.certificates.columns.course')) ?>"
             data-col-issued="<?= e(__('admin.certificates.columns.issued')) ?>"
             data-col-status="<?= e(__('admin.certificates.columns.status')) ?>"
             data-col-actions="<?= e(__('admin.certificates.columns.actions')) ?>">

            <input type="hidden" id="admin-certificates-csrf" name="_token" value="<?= e(csrf_token()) ?>">

            <div class="alert-nv admin-certificates-flash" id="admin-certificates-flash" role="status" hidden></div>

            <div class="admin-users-list" id="admin-certificates-list">
                <form class="admin-filters"
                      id="admin-certificates-filters"
                      method="get"
                      action="<?= e($baseUrl) ?>"
                      role="search"
                      aria-label="<?= e(__('admin.certificates.filters.label')) ?>">
                    <div class="field-nv admin-filter-search">
                        <label for="admin-certificates-q"><?= e(__('admin.certificates.filters.search')) ?></label>
                        <input type="search"
                               id="admin-certificates-q"
                               name="q"
                               value="<?= e($query['q']) ?>"
                               maxlength="<?= (int) \App\Services\CertificateService::MAX_SEARCH_LENGTH ?>"
                               autocomplete="off"
                               spellcheck="false"
                               placeholder="<?= e(__('admin.certificates.filters.search_placeholder')) ?>">
                    </div>

                    <div class="field-nv">
                        <label for="admin-certificates-status"><?= e(__('admin.certificates.filters.status')) ?></label>
                        <select id="admin-certificates-status" name="status">
                            <option value=""><?= e(__('admin.certificates.filters.all_statuses')) ?></option>
                            <?php foreach ($statuses as $status): ?>
                                <option value="<?= e($status['value']) ?>"<?= $query['status'] === $status['value'] ? ' selected' : '' ?>>
                                    <?= e($status['label']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="admin-filter-actions">
                        <button class="btn btn-nv" type="submit"><?= e(__('admin.certificates.filters.apply')) ?></button>
                        <a class="btn btn-ghost" id="admin-certificates-clear" href="<?= e($baseUrl) ?>">
                            <?= e(__('admin.certificates.filters.clear')) ?>
                        </a>
                    </div>
                </form>

                <div class="admin-results"
                     id="admin-certificates-results"
                     aria-busy="false"
                     aria-live="polite">
                    <div class="admin-results-bar">
                        <p class="admin-summary" id="admin-certificates-summary"><?= e($summary) ?></p>
                        <span class="admin-loading" id="admin-certificates-loading" hidden>
                            <span class="admin-spinner" aria-hidden="true"></span>
                            <span><?= e(__('admin.certificates.loading')) ?></span>
                        </span>
                    </div>

                    <div class="admin-state admin-state-error" id="admin-certificates-error" role="alert" hidden>
                        <div>
                            <strong><?= e(__('admin.certificates.error_title')) ?></strong>
                            <p id="admin-certificates-error-message"><?= e(__('admin.certificates.error_lead')) ?></p>
                        </div>
                        <button class="btn btn-ghost" type="button" id="admin-certificates-retry">
                            <?= e(__('admin.certificates.retry')) ?>
                        </button>
                    </div>

                    <div class="admin-state admin-state-empty" id="admin-certificates-empty" <?= $hasRows ? 'hidden' : '' ?>>
                        <?= icon('award', 'admin-state-icon') ?>
                        <strong><?= e(__('admin.certificates.empty_title')) ?></strong>
                        <p><?= e(__('admin.certificates.empty_lead')) ?></p>
                    </div>

                    <div class="admin-table-wrap" id="admin-certificates-table-wrap" <?= $hasRows ? '' : 'hidden' ?>>
                        <table class="admin-table admin-certificates-table">
                            <caption class="visually-hidden"><?= e(__('admin.certificates.table_caption')) ?></caption>
                            <thead>
                                <tr>
                                    <th scope="col"><?= e(__('admin.certificates.columns.number')) ?></th>
                                    <th scope="col"><?= e(__('admin.certificates.columns.student')) ?></th>
                                    <th scope="col"><?= e(__('admin.certificates.columns.course')) ?></th>
                                    <th scope="col"><?= e(__('admin.certificates.columns.issued')) ?></th>
                                    <th scope="col"><?= e(__('admin.certificates.columns.status')) ?></th>
                                    <th scope="col"><?= e(__('admin.certificates.columns.actions')) ?></th>
                                </tr>
                            </thead>
                            <tbody id="admin-certificates-rows">
                                <?php foreach ($items as $certificate): ?>
                                    <?php $valid = (string) $certificate['status'] === 'valid'; ?>
                                    <tr class="admin-certificate-row" data-certificate-id="<?= (int) $certificate['id'] ?>">
                                        <td data-label="<?= e(__('admin.certificates.columns.number')) ?>">
                                            <strong class="admin-certificate-number" dir="ltr"><?= e((string) $certificate['number']) ?></strong>
                                        </td>
                                        <td data-label="<?= e(__('admin.certificates.columns.student')) ?>">
                                            <span class="admin-certificate-student"><?= e((string) $certificate['student_name']) ?></span>
                                            <small class="admin-certificate-email" dir="ltr"><?= e((string) $certificate['student_email']) ?></small>
                                        </td>
                                        <td data-label="<?= e(__('admin.certificates.columns.course')) ?>">
                                            <span><?= e((string) $certificate['course_title']) ?></span>
                                        </td>
                                        <td data-label="<?= e(__('admin.certificates.columns.issued')) ?>" dir="ltr"><?= e((string) $certificate['issued_label']) ?></td>
                                        <td data-label="<?= e(__('admin.certificates.columns.status')) ?>">
                                            <span class="badge-nv <?= $valid ? 'ok' : 'warn' ?>">
                                                <?= e($valid ? __('admin.certificates.status.valid') : __('admin.certificates.status.revoked')) ?>
                                            </span>
                                        </td>
                                        <td data-label="<?= e(__('admin.certificates.columns.actions')) ?>">
                                            <div class="admin-row-actions">
                                                <button class="btn btn-ghost btn-sm"
                                                        type="button"
                                                        data-action="certificate-details"
                                                        data-id="<?= (int) $certificate['id'] ?>">
                                                    <?= e(__('admin.certificates.actions.details')) ?>
                                                </button>
                                                <?php if ($canRevoke && $valid): ?>
                                                    <button class="btn btn-ghost btn-sm admin-danger-btn"
                                                            type="button"
                                                            data-action="certificate-revoke-open"
                                                            data-id="<?= (int) $certificate['id'] ?>"
                                                            data-number="<?= e((string) $certificate['number']) ?>">
                                                        <?= e(__('admin.certificates.actions.revoke')) ?>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <nav class="admin-pagination"
                         id="admin-certificates-pagination"
                         aria-label="<?= e(__('admin.certificates.pagination.label')) ?>"
                         <?= $hasRows && $pagination['pages'] > 1 ? '' : 'hidden' ?>>
                        <button class="btn btn-ghost btn-sm"
                                type="button"
                                id="admin-certificates-prev"
                                data-page="prev"
                                <?= $pagination['page'] <= 1 ? 'disabled' : '' ?>>
                            <?= e(__('admin.certificates.pagination.prev')) ?>
                        </button>
                        <span id="admin-certificates-page-label">
                            <?= e(__('admin.certificates.pagination.page', [
                                'page'  => $pagination['page'],
                                'pages' => max(1, $pagination['pages']),
                            ])) ?>
                        </span>
                        <button class="btn btn-ghost btn-sm"
                                type="button"
                                id="admin-certificates-next"
                                data-page="next"
                                <?= $pagination['page'] >= $pagination['pages'] ? 'disabled' : '' ?>>
                            <?= e(__('admin.certificates.pagination.next')) ?>
                        </button>
                    </nav>
                </div>
            </div>

            <dialog class="admin-modal admin-certificate-dialog"
                    id="admin-certificate-detail"
                    aria-labelledby="admin-certificate-detail-title">
                <div class="admin-modal-head">
                    <div>
                        <h2 class="auth-card-title" id="admin-certificate-detail-title">
                            <?= e(__('admin.certificates.details.title')) ?>
                        </h2>
                        <p class="admin-modal-lead"><?= e(__('admin.certificates.details.lead')) ?></p>
                    </div>
                    <button class="admin-modal-close"
                            type="button"
                            data-action="certificate-detail-close"
                            aria-label="<?= e(__('admin.certificates.details.close')) ?>">&times;</button>
                </div>

                <div class="admin-certificate-loading" data-detail-loading role="status" hidden>
                    <span class="admin-spinner" aria-hidden="true"></span>
                    <span><?= e(__('admin.certificates.details.loading')) ?></span>
                </div>

                <div class="alert-nv" data-detail-feedback role="alert" hidden></div>

                <dl class="admin-certificate-detail-grid" data-detail-content hidden>
                    <div>
                        <dt><?= e(__('admin.certificates.details.number')) ?></dt>
                        <dd data-detail="number" dir="ltr"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.certificates.details.student')) ?></dt>
                        <dd data-detail="student"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.certificates.details.email')) ?></dt>
                        <dd data-detail="email" dir="ltr"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.certificates.details.course')) ?></dt>
                        <dd data-detail="course"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.certificates.details.instructor')) ?></dt>
                        <dd data-detail="instructor"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.certificates.details.issued')) ?></dt>
                        <dd data-detail="issued" dir="ltr"></dd>
                    </div>
                    <div>
                        <dt><?= e(__('admin.certificates.details.status')) ?></dt>
                        <dd><span class="badge-nv" data-detail="status"></span></dd>
                    </div>
                </dl>

                <div class="admin-certificate-revocation" data-detail-revocation hidden>
                    <h3><?= e(__('admin.certificates.details.revocation')) ?></h3>
                    <p><strong><?= e(__('admin.certificates.details.reason')) ?>:</strong>
                        <span data-detail="reason"></span></p>
                    <p><small data-detail="revoked-meta"></small></p>
                </div>

                <div class="admin-modal-actions">
                    <button class="btn btn-ghost" type="button" data-action="certificate-detail-close">
                        <?= e(__('admin.certificates.details.close')) ?>
                    </button>
                </div>
            </dialog>

            <dialog class="admin-modal admin-certificate-dialog"
                    id="admin-certificate-revoke"
                    aria-labelledby="admin-certificate-revoke-title">
                <form class="admin-certificate-revoke-form"
                      id="admin-certificate-revoke-form"
                      method="post"
                      action=""
                      novalidate>
                    <input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">

                    <div class="admin-modal-head">
                        <div>
                            <h2 class="auth-card-title" id="admin-certificate-revoke-title">
                                <?= e(__('admin.certificates.revoke.title')) ?>
                            </h2>
                            <p class="admin-modal-lead" data-revoke-lead></p>
                        </div>
                        <button class="admin-modal-close"
                                type="button"
                                data-action="certificate-revoke-close"
                                aria-label="<?= e(__('admin.certificates.revoke.cancel')) ?>">&times;</button>
                    </div>

                    <div class="alert-nv" data-revoke-feedback role="alert" hidden></div>

                    <div class="field-nv">
                        <label for="admin-certificate-reason"><?= e(__('admin.certificates.revoke.reason')) ?></label>
                        <textarea id="admin-certificate-reason"
                                  name="reason"
                                  rows="4"
                                  minlength="<?= (int) \App\Services\CertificateService::MIN_REASON_LENGTH ?>"
                                  maxlength="<?= (int) \App\Services\CertificateService::MAX_REASON_LENGTH ?>"
                                  required></textarea>
                        <p class="admin-create-hint"><?= e(__('admin.certificates.revoke.reason_hint')) ?></p>
                        <p class="field-error" data-revoke-error hidden></p>
                    </div>

                    <div class="admin-modal-actions">
                        <button class="btn btn-nv admin-danger-btn"
                                type="submit"
                                data-revoke-submit>
                            <?= e(__('admin.certificates.revoke.submit')) ?>
                        </button>
                        <button class="btn btn-ghost"
                                type="button"
                                data-action="certificate-revoke-close">
                            <?= e(__('admin.certificates.revoke.cancel')) ?>
                        </button>
                    </div>
                </form>
            </dialog>
        </div>
    </div>
</section>
