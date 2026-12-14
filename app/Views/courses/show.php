<?php

declare(strict_types=1);

/** @var array<string, mixed> $course */
/** @var array<int, array<string, mixed>> $sections */
/** @var array<string, mixed>|null $selected */
/** @var bool $lessonMissing */
/** @var array<string, mixed> $schema */
/** @var array<string, mixed> $student */
/** @var array<int, array<string, mixed>> $related */

$isEnrolled    = (bool) ($student['enrolled'] ?? false);
$completedIds  = array_map('intval', (array) ($student['completed_lesson_ids'] ?? []));
$progress      = is_array($student['progress'] ?? null) ? $student['progress'] : null;
$progressTotal = $progress !== null ? (int) $progress['total'] : 0;
$progressDone  = $progress !== null ? (int) $progress['completed'] : 0;
$progressPct   = $progress !== null ? (int) $progress['percent'] : 0;
?>
<script type="application/ld+json" nonce="<?= e(csp_nonce()) ?>"><?= json_encode(
    $schema,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?></script>

<section class="section course-public">
    <div class="nv-container">
        <nav class="course-breadcrumb" aria-label="<?= e(__('course_public.eyebrow')) ?>">
            <a href="<?= e(url('/')) ?>"><?= e((string) setting('brand.name', 'Novavix Academy')) ?></a>
            <span aria-hidden="true">/</span>
            <a href="<?= e(url('courses')) ?>"><?= e(__('course_catalog.title')) ?></a>
            <span aria-hidden="true">/</span>
            <span><?= e($course['title']) ?></span>
        </nav>

        <div class="course-hero">
            <div class="course-hero-copy">
                <span class="eyebrow"><?= e(__('course_public.eyebrow')) ?></span>
                <?php if ($course['is_featured']): ?>
                    <span class="badge-nv course-featured-badge"><?= e(__('course_catalog.featured')) ?></span>
                <?php endif; ?>
                <h1 class="section-title"><?= e($course['title']) ?></h1>
                <?php if ($course['categories'] !== []): ?>
                    <div class="course-card-chips">
                        <?php foreach ($course['categories'] as $category): ?>
                            <a class="course-chip" href="<?= e($category['url']) ?>">
                                <?= icon($category['icon'], 'course-chip-icon') ?>
                                <span><?= e($category['title']) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($course['summary'] !== ''): ?>
                    <p class="section-lead"><?= e($course['summary']) ?></p>
                <?php endif; ?>

                <div class="course-meta">
                    <?php if ($course['level_label'] !== ''): ?>
                        <span><?= e(__('course_public.level')) ?>: <strong><?= e($course['level_label']) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['duration'] !== ''): ?>
                        <span><?= e(__('course_public.duration')) ?>: <strong><?= e($course['duration']) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['lessons_count'] > 0): ?>
                        <span><?= e(__('course_public.lessons')) ?>: <strong><?= e((string) $course['lessons_count']) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['total_time'] !== ''): ?>
                        <span><?= e(__('course_public.total_time')) ?>: <strong><?= e($course['total_time']) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['views_count'] > 0): ?>
                        <span><?= e(__('course_public.views')) ?>: <strong><?= e(number_format($course['views_count'])) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($course['price_display'] !== ''): ?>
                        <span class="course-price<?= $course['is_free'] ? ' is-free' : '' ?>">
                            <strong><?= e($course['price_display']) ?></strong>
                            <?php if ($course['price_original'] !== ''): ?>
                                <s><?= e($course['price_original']) ?></s>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>

                <?php if ($course['instructor_name'] !== ''): ?>
                    <div class="course-instructor">
                        <span class="course-avatar" aria-hidden="true"><?= e($course['instructor_initials']) ?></span>
                        <span>
                            <small><?= e(__('course_public.instructor')) ?></small>
                            <?php if ($course['instructor_url'] !== ''): ?>
                                <a href="<?= e($course['instructor_url']) ?>"><strong><?= e($course['instructor_name']) ?></strong></a>
                            <?php else: ?>
                                <strong><?= e($course['instructor_name']) ?></strong>
                            <?php endif; ?>
                        </span>
                    </div>
                <?php endif; ?>
            </div>

            <div class="course-cover">
                <?php if ($course['cover_url'] !== ''): ?>
                    <img src="<?= e($course['cover_url']) ?>" alt="<?= e($course['title']) ?>" width="480" height="270">
                <?php else: ?>
                    <span class="course-cover-empty"><?= icon('layers') ?></span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($course['description'] !== ''): ?>
            <div class="course-description">
                <p><?= nl2br(e($course['description'])) ?></p>
            </div>
        <?php endif; ?>

        <div class="course-enroll-panel" data-course-enroll>
            <?php if ($isEnrolled): ?>
                <div class="course-enroll-copy">
                    <span class="course-enroll-badge"><?= icon('check', 'course-enroll-badge-icon') ?><?= e(__('student.course_detail.enrolled_badge')) ?></span>
                    <?php if ($progress !== null && $progressTotal > 0): ?>
                        <div class="course-enroll-progress">
                            <div class="course-enroll-progress-head">
                                <span><?= e(__('student.course.progress_label', ['title' => $course['title']])) ?></span>
                                <strong><?= e((string) $progressPct) ?>%</strong>
                            </div>
                            <div class="student-progress course-enroll-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= e((string) $progressPct) ?>">
                                <span style="width: <?= e((string) $progressPct) ?>%"></span>
                            </div>
                            <small><?= e(__('student.course.completed_of', ['completed' => $progressDone, 'total' => $progressTotal])) ?></small>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="course-enroll-actions">
                    <a class="btn btn-nv" href="<?= e((string) $student['resume_url']) ?>">
                        <?= icon('play', 'btn-icon') ?><?= e($progressDone > 0 ? __('student.course.continue') : __('student.course.start')) ?>
                    </a>
                    <a class="btn btn-ghost" href="<?= e((string) $student['dashboard_url']) ?>"><?= e(__('student.dashboard.title')) ?></a>
                </div>
            <?php elseif (!$course['is_free']): ?>
                <div class="course-enroll-copy">
                    <strong><?= e(__('course_public.locked_title')) ?></strong>
                    <?php if ($course['purchasable']): ?>
                        <p><?= e(__('student.course_detail.paid_note')) ?></p>
                        <p class="course-purchase-price">
                            <strong><?= e($course['price_display']) ?></strong>
                            <?php if ($course['price_original'] !== ''): ?>
                                <s><?= e($course['price_original']) ?></s>
                            <?php endif; ?>
                            <?php if ($course['discount_active'] && $course['discount_until'] !== null): ?>
                                <small class="course-discount-note"><?= e(__('course_public.discount_until', ['date' => $course['discount_until']])) ?></small>
                            <?php endif; ?>
                        </p>
                    <?php elseif ($course['price_unavailable_reason'] === 'sales_paused'): ?>
                        <p><?= e(__('course_public.sales_paused')) ?></p>
                    <?php elseif ($course['price_unavailable_reason'] === 'enrollment_closed'): ?>
                        <p><?= e(__('course_public.enrollment_closed')) ?></p>
                    <?php else: ?>
                        <p><?= e(__('student.course_detail.price_unavailable')) ?></p>
                    <?php endif; ?>
                </div>
                <?php if ($course['purchasable']): ?>
                    <?php if ($student['authenticated']): ?>
                        <div class="course-enroll-actions">
                            <a class="btn btn-nv" href="<?= e($course['checkout_url']) ?>" data-checkout-link>
                                <?= icon('credit-card', 'btn-icon') ?><?= e(__('course_public.buy_now')) ?>
                            </a>
                            <a class="btn btn-ghost" href="<?= e((string) $student['dashboard_url']) ?>"><?= e(__('course_public.my_orders')) ?></a>
                        </div>
                    <?php else: ?>
                        <div class="course-enroll-actions">
                            <a class="btn btn-nv" href="<?= e(url('login') . '?next=' . rawurlencode('student/checkout/' . $course['slug'])) ?>"><?= e(__('student.player.sign_in')) ?></a>
                            <a class="btn btn-ghost" href="<?= e(url('register') . '?next=' . rawurlencode('student/checkout/' . $course['slug'])) ?>"><?= e(__('student.player.create_account')) ?></a>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            <?php elseif (!$course['enrollment_open'] || !$course['sales_enabled']): ?>
                <div class="course-enroll-copy">
                    <strong><?= e(__('student.course_detail.enroll')) ?></strong>
                    <p><?= e($course['sales_enabled'] ? __('course_public.enrollment_closed') : __('course_public.sales_paused')) ?></p>
                </div>
            <?php elseif ($student['authenticated']): ?>
                <div class="course-enroll-copy">
                    <strong><?= e(__('student.course_detail.enroll')) ?></strong>
                    <p><?= e(__('student.course_detail.enroll_note')) ?></p>
                </div>
                <form method="post" action="<?= e((string) $student['enroll_url']) ?>" class="course-enroll-actions" data-enroll-form>
                    <?= csrf_field() ?>
                    <input type="hidden" name="slug" value="<?= e($course['slug']) ?>">
                    <button class="btn btn-nv" type="submit"><?= icon('plus', 'btn-icon') ?><?= e(__('student.course_detail.enroll')) ?></button>
                </form>
            <?php else: ?>
                <div class="course-enroll-copy">
                    <strong><?= e(__('student.course_detail.guest_cta')) ?></strong>
                    <p><?= e(__('student.course_detail.guest_note')) ?></p>
                </div>
                <div class="course-enroll-actions">
                    <a class="btn btn-nv" href="<?= e((string) $student['login_url']) ?>"><?= e(__('student.player.sign_in')) ?></a>
                    <a class="btn btn-ghost" href="<?= e((string) $student['register_url']) ?>"><?= e(__('student.player.create_account')) ?></a>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($lessonMissing): ?>
            <div class="alert-nv error" role="alert"><?= e(__('course_public.lesson_missing')) ?></div>
        <?php endif; ?>

        <div class="course-layout">
            <aside class="course-outline" aria-labelledby="course-outline-title">
                <h2 id="course-outline-title"><?= e(__('course_public.lessons')) ?></h2>
                <p class="course-outline-note"><?= e(__('course_public.preview')) ?></p>

                <?php if ($sections === []): ?>
                    <p><?= e(__('course_public.empty')) ?></p>
                <?php endif; ?>

                <?php foreach ($sections as $section): ?>
                    <div class="course-section">
                        <h3><?= e($section['title']) ?></h3>
                        <?php if ($section['summary'] !== ''): ?>
                            <p class="course-section-summary"><?= e($section['summary']) ?></p>
                        <?php endif; ?>
                        <ol>
                            <?php foreach ($section['lessons'] as $lesson): ?>
                                <li>
                                    <a class="course-lesson-link<?= $selected !== null && (int) $selected['id'] === (int) $lesson['id'] ? ' is-active' : '' ?><?= $lesson['locked'] ? ' is-locked' : '' ?>"
                                       href="<?= e($lesson['url']) ?>">
                                        <span class="course-lesson-main">
                                            <span class="course-lesson-title"><?= e($lesson['title']) ?></span>
                                            <?php if ($lesson['description'] !== ''): ?>
                                                <small class="course-lesson-sub"><?= e($lesson['description']) ?></small>
                                            <?php endif; ?>
                                            <?php if ($lesson['duration_label'] !== ''): ?>
                                                <small class="course-lesson-duration"><?= e($lesson['duration_label']) ?></small>
                                            <?php endif; ?>
                                        </span>
                                        <?php if (in_array((int) $lesson['id'], $completedIds, true)): ?>
                                            <span class="course-lesson-done" role="img" aria-label="<?= e(__('student.player.completed_badge')) ?>" title="<?= e(__('student.player.completed_badge')) ?>">
                                                <?= icon('check') ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if (!$lesson['locked'] && ($course['is_free'] || $lesson['is_free'])): ?>
                                            <span class="badge-nv ok"><?= e(__('course_public.free')) ?></span>
                                        <?php else: ?>
                                            <span class="course-lesson-lock" title="<?= e(__('course_public.locked_title')) ?>">
                                                <?= icon('lock') ?>
                                            </span>
                                        <?php endif; ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </div>
                <?php endforeach; ?>
            </aside>

            <div class="course-lesson-panel">
                <?php if ($selected === null): ?>
                    <p class="course-pick"><?= e(__('course_public.select_lesson')) ?></p>
                    <p class="course-preview-note"><?= e(__('course_public.preview')) ?></p>
                <?php elseif ($selected['locked']): ?>
                    <h2><?= e($selected['title']) ?></h2>
                    <div class="course-locked">
                        <?= icon('lock') ?>
                        <div>
                            <strong><?= e(__('course_public.locked_title')) ?></strong>
                            <p><?= e(__('course_public.locked')) ?></p>
                        </div>
                    </div>
                    <a class="btn btn-ghost" href="<?= e(url('courses')) ?>"><?= e(__('course_public.browse')) ?></a>
                <?php else: ?>
                    <h2><?= e($selected['title']) ?></h2>
                    <?php if ($selected['description'] !== ''): ?>
                        <p class="course-lesson-desc"><?= e($selected['description']) ?></p>
                    <?php endif; ?>
                    <div class="course-lesson-actions">
                        <a class="btn btn-nv" href="<?= e($selected['watch_url']) ?>">
                            <?= icon('play', 'btn-icon') ?><?= e(__('course_public.start')) ?>
                        </a>
                        <?php if ($selected['duration_label'] !== ''): ?>
                            <span class="course-lesson-duration"><?= e($selected['duration_label']) ?></span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php require __DIR__ . '/_announcements.php'; ?>
        <?php require __DIR__ . '/_reviews.php'; ?>
        <?php require __DIR__ . '/_questions.php'; ?>

        <?php if ($related !== []): ?>
            <section class="course-related" aria-labelledby="course-related-title">
                <header class="course-related-head">
                    <h2 id="course-related-title" class="section-title"><?= e(__('course_public.related_title')) ?></h2>
                    <p class="section-lead"><?= e(__('course_public.related_lead')) ?></p>
                </header>
                <div class="course-related-grid">
                    <?php foreach ($related as $item): ?>
                        <article class="course-related-card">
                            <a class="course-related-cover" href="<?= e($item['url']) ?>" tabindex="-1" aria-hidden="true">
                                <?php if ($item['cover_url'] !== ''): ?>
                                    <img src="<?= e($item['cover_url']) ?>" alt="" width="480" height="270" loading="lazy" decoding="async">
                                <?php else: ?>
                                    <span class="course-card-cover-empty"><?= icon('layers') ?></span>
                                <?php endif; ?>
                            </a>
                            <div class="course-related-body">
                                <div class="course-related-top">
                                    <?php if ($item['level_label'] !== ''): ?>
                                        <span class="badge-nv"><?= e($item['level_label']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($item['is_free']): ?>
                                        <span class="course-related-price is-free"><?= e($item['price_display']) ?></span>
                                    <?php elseif ($item['price_display'] !== ''): ?>
                                        <span class="course-related-price"><?= e($item['price_display']) ?></span>
                                    <?php endif; ?>
                                </div>
                                <h3 class="course-related-title"><a href="<?= e($item['url']) ?>"><?= e($item['title']) ?></a></h3>
                                <?php if ($item['instructor_name'] !== ''): ?>
                                    <p class="course-related-instructor"><?= e($item['instructor_name']) ?></p>
                                <?php endif; ?>
                                <a class="btn btn-ghost course-related-link" href="<?= e($item['url']) ?>"><?= e($item['details_label']) ?></a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
    </div>
</section>
