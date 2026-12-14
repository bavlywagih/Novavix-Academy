<?php

declare(strict_types=1);

/** @var array<string, mixed> $profile */
/** @var string $headline */

$localizedProfile = static fn (string $field): string => (string) ($profile['profile'][$field . '_ar'] ?? '');
$specialties = $localizedProfile('specialties');
$experience  = $localizedProfile('experience');
$specialtyList = array_values(array_filter(array_map(
    static fn (string $part): string => trim($part),
    preg_split('/[,،\n]+/u', $specialties) ?: []
)));
$courseCount = (int) ($profile['course_count'] ?? 0);
$pathCount   = count((array) ($profile['paths'] ?? []));
?>
<section class="section instructor-public">
    <div class="nv-container">
        <header class="instructor-hero">
            <span class="instructor-avatar" aria-hidden="true"><?= e((string) $profile['initials']) ?></span>
            <div class="instructor-hero-body">
                <span class="eyebrow"><?= e(__('phase14.instructor.public_eyebrow')) ?></span>
                <h1 class="section-title"><?= e((string) $profile['name']) ?></h1>
                <?php if ($headline !== ''): ?>
                    <p class="instructor-headline"><?= e($headline) ?></p>
                <?php endif; ?>
                <?php if ((string) $profile['bio'] !== ''): ?>
                    <p class="section-lead"><?= e((string) $profile['bio']) ?></p>
                <?php endif; ?>
                <?php if ($specialtyList !== []): ?>
                    <div class="instructor-chips">
                        <?php foreach ($specialtyList as $specialty): ?>
                            <span class="badge-nv"><?= e($specialty) ?></span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <dl class="instructor-stats">
                    <div>
                        <dt><?= e(__('phase14.instructor.public_courses')) ?></dt>
                        <dd><?= e((string) $courseCount) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('phase14.instructor.metrics.students')) ?></dt>
                        <dd><?= e((string) (int) $profile['students']) ?></dd>
                    </div>
                    <div>
                        <dt><?= e(__('phase14.instructor.metrics.rating')) ?></dt>
                        <dd>
                            <?php if ($profile['rating'] === null): ?>
                                <?= e(__('phase14.common.not_available')) ?>
                            <?php else: ?>
                                <?= e(number_format((float) $profile['rating']['average'], 1)) ?>
                                <small>(<?= e((string) (int) $profile['rating']['count']) ?>)</small>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div>
                        <dt><?= e(__('phase14.instructor.public_paths')) ?></dt>
                        <dd><?= e((string) $pathCount) ?></dd>
                    </div>
                </dl>
            </div>
        </header>

        <?php if ($experience !== ''): ?>
            <section class="workspace-section" aria-labelledby="instructor-experience-title">
                <header class="workspace-section-head">
                    <h2 id="instructor-experience-title"><?= e(__('phase14.instructor.public_experience')) ?></h2>
                </header>
                <p class="instructor-experience"><?= nl2br(e($experience)) ?></p>
            </section>
        <?php endif; ?>

        <section class="workspace-section" aria-labelledby="instructor-public-courses-title">
            <header class="workspace-section-head">
                <h2 id="instructor-public-courses-title"><?= e(__('phase14.instructor.public_courses')) ?></h2>
            </header>
            <?php if ((array) $profile['courses'] === []): ?>
                <p class="course-feedback-empty"><?= e(__('phase14.instructor.no_courses')) ?></p>
            <?php else: ?>
                <div class="course-grid">
                    <?php foreach ((array) $profile['courses'] as $item): ?>
                        <?php require __DIR__ . '/../courses/_card.php'; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <?php if (($ratingsAvailable ?? false)): ?>
            <?php
            $ratingSummary = (array) ($instructorRatingSummary ?? ['average' => 0.0, 'count' => 0, 'distribution' => []]);
            $own = $ownInstructorRating ?? null;
            $instructorRatingStars = static function (float $average): string {
                $rounded = (int) round($average);

                return str_repeat('★', max(0, min(5, $rounded))) . str_repeat('☆', max(0, 5 - $rounded));
            };
            ?>
            <section class="workspace-section instructor-ratings" id="instructor-ratings" aria-labelledby="instructor-ratings-title">
                <header class="workspace-section-head">
                    <div>
                        <h2 id="instructor-ratings-title"><?= e(__('phase21.instructor_rating.title')) ?></h2>
                        <p class="section-lead"><?= e(__('phase21.instructor_rating.lead')) ?></p>
                    </div>
                    <div class="review-summary">
                        <span class="review-average" aria-hidden="true"><?= e($instructorRatingStars((float) $ratingSummary['average'])) ?></span>
                        <strong><?= e(number_format((float) $ratingSummary['average'], 1)) ?></strong>
                        <span><?= e(__('phase21.instructor_rating.count', ['count' => (int) $ratingSummary['count']])) ?></span>
                    </div>
                </header>

                <?php if ((array) ($instructorRatings ?? []) === []): ?>
                    <p class="course-feedback-empty"><?= e(__('phase21.instructor_rating.empty')) ?></p>
                <?php else: ?>
                    <div class="review-list">
                        <?php foreach ((array) $instructorRatings as $rating): ?>
                            <?php
                            $initial = mb_strtoupper(mb_substr(trim((string) ($rating['first_name'] ?? '')), 0, 1));
                            ?>
                            <article class="review-card">
                                <header>
                                    <span class="review-avatar" aria-hidden="true"><?= e($initial !== '' ? $initial : '?') ?></span>
                                    <div>
                                        <strong><?= e(__('phase21.instructor_rating.student_initial', ['initial' => $initial !== '' ? $initial : '?'])) ?></strong>
                                        <span class="review-stars" aria-label="<?= e(__('phase14.reviews.rating', ['rating' => (int) $rating['rating']])) ?>">
                                            <?= e($instructorRatingStars((float) $rating['rating'])) ?>
                                        </span>
                                    </div>
                                    <time datetime="<?= e((string) $rating['created_at']) ?>"><?= e(date('d/m/Y', strtotime((string) $rating['created_at']))) ?></time>
                                </header>
                                <?php if (trim((string) $rating['body']) !== ''): ?>
                                    <p><?= nl2br(e((string) $rating['body'])) ?></p>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if (($canRateInstructor ?? false)): ?>
                    <form class="feedback-form" method="post" action="<?= e(url('instructors/' . (int) $profile['id'] . '/rating')) ?>">
                        <?= csrf_field() ?>
                        <h3><?= e($own !== null ? __('phase21.instructor_rating.edit_title') : __('phase21.instructor_rating.write_title')) ?></h3>
                        <div class="rating-input" role="radiogroup" aria-label="<?= e(__('phase21.instructor_rating.rating_label')) ?>">
                            <?php for ($score = 5; $score >= 1; $score--): ?>
                                <label class="rating-option">
                                    <input type="radio" name="rating" value="<?= $score ?>" <?= (int) ($own['rating'] ?? 0) === $score ? 'checked' : '' ?> required>
                                    <span aria-hidden="true">★</span>
                                    <span class="visually-hidden"><?= e(__('phase14.reviews.rating', ['rating' => $score])) ?></span>
                                </label>
                            <?php endfor; ?>
                        </div>
                        <label class="form-label" for="instructor-rating-body"><?= e(__('phase21.instructor_rating.body')) ?></label>
                        <textarea class="form-control" id="instructor-rating-body" name="body" rows="3" maxlength="1000"
                                  placeholder="<?= e(__('phase21.instructor_rating.body_placeholder')) ?>"><?= e((string) ($own['body'] ?? '')) ?></textarea>
                        <p class="form-hint"><?= e(__('phase21.instructor_rating.privacy')) ?></p>
                        <?php if ($own !== null && (string) ($own['status'] ?? '') === 'hidden'): ?>
                            <p class="form-hint instructor-rating-hidden-note"><?= e(__('phase21.instructor_rating.hidden_note')) ?></p>
                        <?php endif; ?>
                        <div class="feedback-form-actions">
                            <button class="btn btn-nv" type="submit"><?= e($own !== null ? __('phase14.reviews.update') : __('phase21.instructor_rating.submit')) ?></button>
                        </div>
                    </form>
                <?php elseif ((int) (\App\Services\Auth::id() ?? 0) > 0): ?>
                    <p class="course-feedback-empty"><?= e(__('phase21.instructor_rating.enrolled_only')) ?></p>
                <?php else: ?>
                    <p class="course-feedback-empty"><a class="link-btn" href="<?= e(url('login')) ?>"><?= e(__('phase21.instructor_rating.sign_in')) ?></a></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ((array) $profile['paths'] !== []): ?>
            <section class="workspace-section" aria-labelledby="instructor-public-paths-title">
                <header class="workspace-section-head">
                    <h2 id="instructor-public-paths-title"><?= e(__('phase14.instructor.public_paths')) ?></h2>
                </header>
                <ul class="workspace-list">
                    <?php foreach ((array) $profile['paths'] as $path): ?>
                        <li>
                            <a href="<?= e((string) $path['url']) ?>">
                                <span class="workspace-list-title"><?= e((string) $path['title']) ?></span>
                                <small><?= e((string) (int) $path['count']) ?> <?= e(__('phase14.instructor.courses_short')) ?></small>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</section>
