<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use InvalidArgumentException;
use Throwable;

/**
 * Phase 25 assessment policy: configurable course weights, assignment
 * averaging rules, quiz evidence and certificate eligibility calculation.
 *
 * When a course has no row in nv_course_assessment_policies (including runtime
 * databases still at migration 026), the legacy Phase 21 certificate rules in
 * CertificateService stay in charge: progress threshold plus every published
 * assignment meeting the global assignment threshold.
 *
 * New per-course rules:
 *   - weights (lessons/assignments/quizzes) must be 0..100 and sum to 100.
 *   - assignment_average_policy:
 *       graded_only   graded attempts only; ungraded/missing never count as 0.
 *       zero_ungraded required assignments without a grade count as 0.
 *     Optional assignments never block completion; graded optional work is
 *     still included in the average. Exemptions remove an assignment for one
 *     student completely (completion and average).
 *   - resubmission_scoring: best (highest graded score) or latest (highest
 *     attempt number with a grade). Admin edits update the stored score, which
 *     is the value read here.
 *   - quiz average uses the best submitted attempt percent per published quiz.
 *   - final grade is the weight-rescaled average of the components that have
 *     usable evidence (lessons always when lessons exist; assignment/quiz
 *     components only when an average exists).
 */
final class AssessmentPolicy
{
    public const TABLE = 'nv_course_assessment_policies';

    public const POLICY_GRADED_ONLY   = 'graded_only';
    public const POLICY_ZERO_UNGRADED = 'zero_ungraded';

    /** @var array<int, string> */
    public const AVERAGE_POLICIES = [self::POLICY_GRADED_ONLY, self::POLICY_ZERO_UNGRADED];

    public const SCORING_BEST   = 'best';
    public const SCORING_LATEST = 'latest';

    /** @var array<int, string> */
    public const RESUBMISSION_POLICIES = [self::SCORING_BEST, self::SCORING_LATEST];

    private const PERM_MANAGE = 'courses.manage';
    private const PERM_VIEW   = 'courses.view';

    public static function supportsCoursePolicies(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, 'course_id');
    }

    public static function supportsResubmissionScoring(): bool
    {
        return self::supportsCoursePolicies() && Schema::hasColumn(self::TABLE, 'resubmission_scoring');
    }

    public static function supportsSnapshot(): bool
    {
        return Schema::hasColumn('nv_certificates', 'eligibility_snapshot');
    }

    public static function supportsOptionalAssignments(): bool
    {
        return Schema::hasColumn('nv_assignments', 'is_optional');
    }

    public static function supportsExemptions(): bool
    {
        return Schema::hasTable('nv_assignment_exemptions');
    }

    /**
     * Defaults for a course policy form; mirrors migration 028/029 defaults.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        $legacy = CertificateService::policy();

        return [
            'course_id'                 => 0,
            'lessons_weight'            => 40,
            'assignments_weight'        => 30,
            'quizzes_weight'            => 30,
            'assignment_average_policy' => self::POLICY_GRADED_ONLY,
            'resubmission_scoring'      => self::SCORING_BEST,
            'min_progress'              => 60,
            'require_assignments'       => 1,
            'min_assignment_avg'        => 60,
            'require_quizzes'           => 0,
            'min_quiz_avg'              => 60,
            'min_final_grade'           => 0,
            'legacy_progress_threshold' => (int) ($legacy['progress_threshold'] ?? 60),
            'legacy_assignment_threshold' => (int) ($legacy['assignment_threshold'] ?? 60),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function policyFields(): array
    {
        return [
            'lessons_weight',
            'assignments_weight',
            'quizzes_weight',
            'assignment_average_policy',
            'resubmission_scoring',
            'min_progress',
            'require_assignments',
            'min_assignment_avg',
            'require_quizzes',
            'min_quiz_avg',
            'min_final_grade',
        ];
    }

    /**
     * Raw stored policy for a course, normalized, or null when none exists.
     *
     * @return array<string, mixed>|null
     */
    public static function findCoursePolicy(int $courseId): ?array
    {
        if ($courseId <= 0 || !self::supportsCoursePolicies()) {
            return null;
        }

        $row = Database::fetch(
            'SELECT * FROM nv_course_assessment_policies WHERE course_id = ? LIMIT 1',
            [$courseId]
        );

        if ($row === null) {
            return null;
        }

        return self::normalizeRow($row);
    }

    /**
     * All stored course policies keyed by course id (admin overview).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function allCoursePolicies(): array
    {
        if (!self::supportsCoursePolicies()) {
            return [];
        }

        $rows = Database::fetchAll('SELECT * FROM nv_course_assessment_policies ORDER BY course_id ASC');
        $map  = [];

        foreach ($rows as $row) {
            $policy = self::normalizeRow($row);
            $map[(int) $policy['course_id']] = $policy;
        }

        return $map;
    }

    /**
     * Effective policy used for a course. Falls back to the legacy global
     * certificate policy when no per-course row exists or the table is absent.
     *
     * @return array<string, mixed>
     */
    public static function effectivePolicy(int $courseId): array
    {
        $stored = self::findCoursePolicy($courseId);

        if ($stored !== null) {
            return $stored;
        }

        $legacy = CertificateService::policy();
        $defaults = self::defaults();

        return array_merge($defaults, [
            'course_id'                 => $courseId,
            'source'                    => 'legacy',
            'min_progress'              => (int) $legacy['progress_threshold'],
            'min_assignment_avg'        => (int) $legacy['assignment_threshold'],
            'legacy_progress_threshold' => (int) $legacy['progress_threshold'],
            'legacy_assignment_threshold' => (int) $legacy['assignment_threshold'],
            'assignment_average_policy' => self::POLICY_GRADED_ONLY,
            'resubmission_scoring'      => self::SCORING_BEST,
            'require_assignments'       => (int) $legacy['assignment_threshold'] > 0 ? 1 : 0,
            'require_quizzes'           => 0,
            'min_quiz_avg'              => 0,
            'min_final_grade'           => 0,
        ]);
    }

    /**
     * Validate raw form input. Returns normalized values or field errors.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, policy?: array<string, mixed>, error?: string, errors?: array<string, string>}
     */
    public static function validatePolicyInput(array $input): array
    {
        $errors = [];

        $intField = static function (string $key, int $min, int $max, string $errorKey) use ($input, &$errors): int {
            $raw = $input[$key] ?? null;

            if (is_bool($raw)) {
                $raw = $raw ? '1' : '0';
            }

            $value = filter_var($raw, FILTER_VALIDATE_INT);

            if ($value === false || $value < $min || $value > $max) {
                $errors[$key] = $errorKey;

                return $min;
            }

            return (int) $value;
        };

        $lessons     = $intField('lessons_weight', 0, 100, 'weights');
        $assignments = $intField('assignments_weight', 0, 100, 'weights');
        $quizzes     = $intField('quizzes_weight', 0, 100, 'weights');

        if (!isset($errors['lessons_weight']) && !isset($errors['assignments_weight']) && !isset($errors['quizzes_weight'])
            && ($lessons + $assignments + $quizzes) !== 100
        ) {
            $errors['weights_sum'] = 'weights_sum';
        }

        $averagePolicy = (string) ($input['assignment_average_policy'] ?? self::POLICY_GRADED_ONLY);

        if (!in_array($averagePolicy, self::AVERAGE_POLICIES, true)) {
            $errors['assignment_average_policy'] = 'average_policy';
        }

        $scoring = (string) ($input['resubmission_scoring'] ?? self::SCORING_BEST);

        if (!in_array($scoring, self::RESUBMISSION_POLICIES, true)) {
            $errors['resubmission_scoring'] = 'resubmission_policy';
        }

        $minProgress   = $intField('min_progress', 0, 100, 'threshold');
        $minAssignment = $intField('min_assignment_avg', 0, 100, 'threshold');
        $minQuiz       = $intField('min_quiz_avg', 0, 100, 'threshold');
        $minFinal      = $intField('min_final_grade', 0, 100, 'threshold');

        $flag = static function (string $key) use ($input): int {
            $raw = $input[$key] ?? '0';

            if (is_bool($raw)) {
                return $raw ? 1 : 0;
            }

            return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'on', 'yes'], true) ? 1 : 0;
        };

        if ($errors !== []) {
            $first = reset($errors);
            $error = 'weights';

            if ($first === 'threshold') {
                $error = 'threshold';
            } elseif ($first === 'average_policy') {
                $error = 'average_policy';
            } elseif ($first === 'resubmission_policy') {
                $error = 'resubmission_policy';
            } elseif ($first === 'weights_sum') {
                $error = 'weights_sum';
            }

            return ['ok' => false, 'error' => $error, 'errors' => $errors];
        }

        return [
            'ok' => true,
            'policy' => [
                'lessons_weight'            => $lessons,
                'assignments_weight'        => $assignments,
                'quizzes_weight'            => $quizzes,
                'assignment_average_policy' => $averagePolicy,
                'resubmission_scoring'      => $scoring,
                'min_progress'              => $minProgress,
                'require_assignments'       => $flag('require_assignments'),
                'min_assignment_avg'        => $minAssignment,
                'require_quizzes'           => $flag('require_quizzes'),
                'min_quiz_avg'              => $minQuiz,
                'min_final_grade'           => $minFinal,
            ],
        ];
    }

    /**
     * Save per-course assessment policy. Admin access + courses.manage required.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string, errors?: array<string,string>, policy?: array<string,mixed>}
     */
    public static function saveCoursePolicy(int $actorUserId, int $courseId, array $input): array
    {
        $authorized = self::authorizeManage($actorUserId);

        if ($authorized !== true) {
            return ['ok' => false, 'error' => 'forbidden'];
        }

        if ($courseId <= 0 || !self::supportsCoursePolicies()) {
            return ['ok' => false, 'error' => $courseId <= 0 ? 'invalid' : 'unavailable'];
        }

        $course = Database::fetch('SELECT id FROM nv_courses WHERE id = ? LIMIT 1', [$courseId]);

        if ($course === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $validated = self::validatePolicyInput($input);

        if (($validated['ok'] ?? false) !== true) {
            return $validated;
        }

        $policy = (array) $validated['policy'];
        $scoring = self::supportsResubmissionScoring()
            ? (string) $policy['resubmission_scoring']
            : self::SCORING_BEST;

        try {
            Database::transaction(static function () use ($actorUserId, $courseId, $policy, $scoring): void {
                Database::execute(
                    'INSERT INTO nv_course_assessment_policies
                        (course_id, lessons_weight, assignments_weight, quizzes_weight,
                         assignment_average_policy, resubmission_scoring,
                         min_progress, require_assignments, min_assignment_avg,
                         require_quizzes, min_quiz_avg, min_final_grade, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        lessons_weight = VALUES(lessons_weight),
                        assignments_weight = VALUES(assignments_weight),
                        quizzes_weight = VALUES(quizzes_weight),
                        assignment_average_policy = VALUES(assignment_average_policy),
                        resubmission_scoring = VALUES(resubmission_scoring),
                        min_progress = VALUES(min_progress),
                        require_assignments = VALUES(require_assignments),
                        min_assignment_avg = VALUES(min_assignment_avg),
                        require_quizzes = VALUES(require_quizzes),
                        min_quiz_avg = VALUES(min_quiz_avg),
                        min_final_grade = VALUES(min_final_grade),
                        updated_by = VALUES(updated_by)',
                    [
                        $courseId,
                        (int) $policy['lessons_weight'],
                        (int) $policy['assignments_weight'],
                        (int) $policy['quizzes_weight'],
                        (string) $policy['assignment_average_policy'],
                        $scoring,
                        (int) $policy['min_progress'],
                        (int) $policy['require_assignments'],
                        (int) $policy['min_assignment_avg'],
                        (int) $policy['require_quizzes'],
                        (int) $policy['min_quiz_avg'],
                        (int) $policy['min_final_grade'],
                        $actorUserId,
                    ]
                );

                AdminAudit::record(
                    $actorUserId,
                    AdminAudit::CERTIFICATE_POLICY,
                    $courseId,
                    ['fields' => self::policyFields()]
                );
            });
        } catch (Throwable $exception) {
            Logger::error('assessment_policy.save_failed', [
                'actor_id'  => $actorUserId,
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return ['ok' => false, 'error' => 'server'];
        }

        return ['ok' => true, 'policy' => self::findCoursePolicy($courseId) ?? self::defaults()];
    }

    /**
     * Full eligibility assessment for one student and course.
     *
     * @return array<string, mixed>
     */
    public static function assess(int $userId, int $courseId): array
    {
        if ($userId <= 0 || $courseId <= 0) {
            return ['ok' => false, 'reason' => 'invalid'];
        }

        try {
            $enrollment = Database::fetch(
                'SELECT id FROM nv_course_enrollments WHERE user_id = ? AND course_id = ? LIMIT 1',
                [$userId, $courseId]
            );

            if ($enrollment === null) {
                return ['ok' => false, 'reason' => 'not_enrolled'];
            }

            $course = Database::fetch('SELECT id, status FROM nv_courses WHERE id = ? LIMIT 1', [$courseId]);

            if ($course === null) {
                return ['ok' => false, 'reason' => 'not_found'];
            }

            if ((string) $course['status'] !== AdminCourses::STATUS_PUBLISHED) {
                return ['ok' => false, 'reason' => 'not_published'];
            }

            $policy = self::effectivePolicy($courseId);
            $legacy = ($policy['source'] ?? 'course') === 'legacy';
            $metrics = self::computeMetrics($userId, $courseId, $policy);
            $checks = self::buildChecks($policy, $metrics, $legacy);
            $exception = self::hasException($userId, $courseId);

            $reason = null;

            if (!$legacy && (int) ($metrics['lessons_total'] ?? 0) <= 0) {
                $reason = 'incomplete';
            }

            if ($reason === null) {
                foreach ($checks as $check) {
                    if (($check['enforced'] ?? false) === true && ($check['passed'] ?? false) !== true) {
                        $reason = (string) $check['reason'];
                        break;
                    }
                }
            }

            $eligible = $reason === null || $exception;

            $met = [];
            $remaining = [];

            foreach ($checks as $check) {
                if (($check['enforced'] ?? false) !== true) {
                    continue;
                }

                if (($check['passed'] ?? false) === true) {
                    $met[] = (string) $check['key'];
                } else {
                    $remaining[] = (string) $check['key'];
                }
            }

            return [
                'ok'               => true,
                'eligible'         => $eligible,
                'reason'           => $eligible ? null : $reason,
                'policy'           => $policy,
                'metrics'          => $metrics,
                'checks'           => $checks,
                'conditions_met'   => $met,
                'conditions_remaining' => $remaining,
                'exception'        => $exception,
                'legacy'           => $legacy,
                'calculated_at'    => date('c'),
            ];
        } catch (Throwable $exception) {
            Logger::error('assessment_policy.assess_failed', [
                'user_id'   => $userId,
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return ['ok' => false, 'reason' => 'server'];
        }
    }

    /**
     * Assessments for every published course the student is enrolled in.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forStudent(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        try {
            $courses = Database::fetchAll(
                'SELECT e.course_id, c.title_ar, c.slug
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id AND c.status = ?
                 WHERE e.user_id = ?
                 ORDER BY e.id DESC',
                [AdminCourses::STATUS_PUBLISHED, $userId]
            );
        } catch (Throwable $exception) {
            Logger::error('assessment_policy.student_list_failed', [
                'user_id' => $userId,
                'message' => $exception->getMessage(),
            ]);

            return [];
        }

        $items = [];

        foreach ($courses as $row) {
            $courseId = (int) $row['course_id'];
            $assessment = self::assess($userId, $courseId);

            if (($assessment['ok'] ?? false) !== true) {
                continue;
            }

            $assessment['course_id'] = $courseId;
            $assessment['course_title'] = (string) $row['title_ar'];
            $assessment['course_slug'] = (string) $row['slug'];
            $items[] = $assessment;
        }

        return $items;
    }

    public static function hasException(int $userId, int $courseId): bool
    {
        if ($userId <= 0 || $courseId <= 0 || !Schema::hasTable('nv_certificate_exceptions')) {
            return false;
        }

        return Database::fetch(
            'SELECT id FROM nv_certificate_exceptions WHERE user_id = ? AND course_id = ? LIMIT 1',
            [$userId, $courseId]
        ) !== null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeRow(array $row): array
    {
        $courseId = (int) ($row['course_id'] ?? 0);

        return [
            'id'                        => (int) ($row['id'] ?? 0),
            'course_id'                 => $courseId,
            'source'                    => 'course',
            'lessons_weight'            => max(0, min(100, (int) ($row['lessons_weight'] ?? 40))),
            'assignments_weight'        => max(0, min(100, (int) ($row['assignments_weight'] ?? 30))),
            'quizzes_weight'            => max(0, min(100, (int) ($row['quizzes_weight'] ?? 30))),
            'assignment_average_policy' => in_array((string) ($row['assignment_average_policy'] ?? ''), self::AVERAGE_POLICIES, true)
                ? (string) $row['assignment_average_policy']
                : self::POLICY_GRADED_ONLY,
            'resubmission_scoring'      => in_array((string) ($row['resubmission_scoring'] ?? ''), self::RESUBMISSION_POLICIES, true)
                ? (string) $row['resubmission_scoring']
                : self::SCORING_BEST,
            'min_progress'              => max(0, min(100, (int) ($row['min_progress'] ?? 60))),
            'require_assignments'       => (int) ($row['require_assignments'] ?? 1) === 1 ? 1 : 0,
            'min_assignment_avg'        => max(0, min(100, (int) ($row['min_assignment_avg'] ?? 60))),
            'require_quizzes'           => (int) ($row['require_quizzes'] ?? 0) === 1 ? 1 : 0,
            'min_quiz_avg'              => max(0, min(100, (int) ($row['min_quiz_avg'] ?? 60))),
            'min_final_grade'           => max(0, min(100, (int) ($row['min_final_grade'] ?? 0))),
            'updated_by'                => isset($row['updated_by']) ? (int) $row['updated_by'] : null,
            'updated_at'                => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, mixed>
     */
    private static function computeMetrics(int $userId, int $courseId, array $policy): array
    {
        $lessons = Database::fetch(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN p.id IS NOT NULL AND p.completed_at IS NOT NULL
                                      THEN 1 ELSE 0 END), 0) AS done
             FROM nv_course_lessons l
             LEFT JOIN nv_lesson_progress p
                    ON p.lesson_id = l.id AND p.user_id = ?
             WHERE l.course_id = ? AND l.is_visible = 1',
            [$userId, $courseId]
        );

        $lessonsTotal = (int) ($lessons['total'] ?? 0);
        $lessonsDone  = (int) ($lessons['done'] ?? 0);
        $progress     = $lessonsTotal > 0 ? (int) floor(($lessonsDone / $lessonsTotal) * 100) : 0;

        $assignmentData = self::assignmentData($userId, $courseId, $policy);
        $quizData = self::quizData($userId, $courseId);

        $components = [];

        if ($lessonsTotal > 0) {
            $components[] = [
                'key'    => 'lessons',
                'weight' => (int) $policy['lessons_weight'],
                'score'  => (float) $progress,
            ];
        }

        if ((int) $assignmentData['counted_items'] > 0 && $assignmentData['average'] !== null) {
            $components[] = [
                'key'    => 'assignments',
                'weight' => (int) $policy['assignments_weight'],
                'score'  => (float) $assignmentData['average'],
            ];
        }

        if ((int) $quizData['total'] > 0 && $quizData['average'] !== null) {
            $components[] = [
                'key'    => 'quizzes',
                'weight' => (int) $policy['quizzes_weight'],
                'score'  => (float) $quizData['average'],
            ];
        }

        $weightSum = 0.0;
        $scoreSum  = 0.0;

        foreach ($components as $component) {
            $weightSum += (float) $component['weight'];
            $scoreSum  += (float) $component['weight'] * (float) $component['score'];
        }

        $final = $weightSum > 0 ? round($scoreSum / $weightSum, 2) : null;

        return [
            'lessons_total'                    => $lessonsTotal,
            'lessons_completed'                => $lessonsDone,
            'progress_percent'                 => $progress,
            'assignments_total'                => (int) $assignmentData['total'],
            'assignments_required'             => (int) $assignmentData['required'],
            'assignments_optional'             => (int) $assignmentData['optional'],
            'assignments_exempted'             => (int) $assignmentData['exempted'],
            'assignments_completed'            => (int) $assignmentData['completed'],
            'assignments_pending'              => (int) $assignmentData['pending'],
            'assignment_completion_percent'    => (int) $assignmentData['completion_percent'],
            'assignment_average_percent'       => $assignmentData['average'],
            'assignments_graded'               => (int) $assignmentData['graded_items'],
            'assignments_counted'              => (int) $assignmentData['counted_items'],
            'assignment_average_policy'        => (string) $policy['assignment_average_policy'],
            'resubmission_scoring'             => (string) $policy['resubmission_scoring'],
            'quizzes_total'                    => (int) $quizData['total'],
            'quizzes_completed'                => (int) $quizData['completed'],
            'quiz_average_percent'             => $quizData['average'],
            'weighted_components'              => $components,
            'active_weight_sum'                => round($weightSum, 2),
            'final_grade_percent'              => $final,
            'assignment_items'                 => $assignmentData['items'],
        ];
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, mixed>
     */
    private static function assignmentData(int $userId, int $courseId, array $policy): array
    {
        $hasOptional = self::supportsOptionalAssignments();
        $sql = 'SELECT a.id, a.title_ar, a.max_score'
            . ($hasOptional ? ', a.is_optional' : ', 0 AS is_optional')
            . ' FROM nv_assignments a
               WHERE a.course_id = ? AND a.is_published = 1
               ORDER BY a.id ASC';
        $assignments = Database::fetchAll($sql, [$courseId]);

        if ($assignments === []) {
            return [
                'total' => 0, 'required' => 0, 'optional' => 0, 'exempted' => 0,
                'completed' => 0, 'pending' => 0, 'completion_percent' => 100,
                'average' => null, 'graded_items' => 0, 'counted_items' => 0, 'items' => [],
            ];
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $assignments);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $submissions = Database::fetchAll(
            'SELECT assignment_id, attempt_no, status, score
             FROM nv_assignment_submissions
             WHERE user_id = ? AND assignment_id IN (' . $placeholders . ')
             ORDER BY assignment_id ASC, attempt_no DESC, id DESC',
            array_merge([$userId], $ids)
        );

        $byAssignment = [];

        foreach ($submissions as $submission) {
            $assignmentId = (int) $submission['assignment_id'];

            if (!isset($byAssignment[$assignmentId])) {
                $byAssignment[$assignmentId] = [
                    'attempts' => 0, 'latest_status' => '', 'best' => null, 'latest' => null,
                    'latest_attempt_no' => 0,
                ];
            }

            $entry = &$byAssignment[$assignmentId];
            $entry['attempts']++;
            $attemptNo = (int) $submission['attempt_no'];

            if ($attemptNo >= $entry['latest_attempt_no']) {
                $entry['latest_attempt_no'] = $attemptNo;
                $entry['latest_status'] = (string) $submission['status'];
            }

            if ($submission['score'] !== null) {
                $score = (float) $submission['score'];

                if ($entry['best'] === null || $score > $entry['best']) {
                    $entry['best'] = $score;
                }

                if ($entry['latest'] === null) {
                    $entry['latest'] = $score;
                }
            }

            unset($entry);
        }

        $exemptIds = [];
        $eligibleIds = [];

        if (self::supportsExemptions()) {
            $exemptIds = array_map(
                'intval',
                array_column(
                    Database::fetchAll(
                        'SELECT assignment_id FROM nv_assignment_exemptions
                         WHERE user_id = ? AND assignment_id IN (' . $placeholders . ')',
                        array_merge([$userId], $ids)
                    ),
                    'assignment_id'
                )
            );
        } else {
            $eligibleIds = [];
        }

        $exemptLookup = array_fill_keys($exemptIds, true);
        $scoring = (string) ($policy['resubmission_scoring'] ?? self::SCORING_BEST) === self::SCORING_LATEST
            ? self::SCORING_LATEST
            : self::SCORING_BEST;
        $averagePolicy = (string) ($policy['assignment_average_policy'] ?? self::POLICY_GRADED_ONLY);

        $required = 0;
        $optional = 0;
        $exempted = 0;
        $completed = 0;
        $gradedItems = 0;
        $countedItems = 0;
        $earnedPoints = 0.0;
        $possiblePoints = 0.0;
        $items = [];

        foreach ($assignments as $assignment) {
            $id = (int) $assignment['id'];
            $maxScore = (float) $assignment['max_score'];
            $isOptional = $hasOptional && (int) ($assignment['is_optional'] ?? 0) === 1;
            $isExempt = isset($exemptLookup[$id]);
            $sub = $byAssignment[$id] ?? null;
            $attempts = $sub['attempts'] ?? 0;
            $best = $sub['best'] ?? null;
            $latest = $sub['latest'] ?? null;
            $latestStatus = $sub['latest_status'] ?? '';
            $chosen = $scoring === self::SCORING_LATEST ? $latest : $best;

            if ($isExempt) {
                $exempted++;
                $items[] = [
                    'assignment_id' => $id,
                    'title' => (string) $assignment['title_ar'],
                    'max_score' => $maxScore,
                    'optional' => $isOptional,
                    'exempt' => true,
                    'required' => false,
                    'attempts' => $attempts,
                    'best_score' => $best,
                    'latest_graded_score' => $latest,
                    'used_score' => null,
                    'complete' => true,
                ];
                continue;
            }

            if ($isOptional) {
                $optional++;
            } else {
                $required++;
            }

            $isComplete = $attempts > 0 && $latestStatus !== 'resubmission_requested';

            if ($isComplete && !$isOptional) {
                $completed++;
            }

            $isGraded = $chosen !== null && $maxScore > 0;
            $includeInAverage = false;

            if ($isGraded) {
                if ($isOptional || $best !== null) {
                    $includeInAverage = true;
                }
            } elseif (!$isOptional && $averagePolicy === self::POLICY_ZERO_UNGRADED) {
                $includeInAverage = $maxScore > 0;
            }

            if ($isGraded) {
                $gradedItems++;
            }

            if ($includeInAverage && $maxScore > 0) {
                $countedItems++;
                $earnedPoints += $isGraded ? (float) $chosen : 0.0;
                $possiblePoints += $maxScore;
            }

            $items[] = [
                'assignment_id' => $id,
                'title' => (string) $assignment['title_ar'],
                'max_score' => $maxScore,
                'optional' => $isOptional,
                'exempt' => false,
                'required' => !$isOptional,
                'attempts' => $attempts,
                'status' => $latestStatus,
                'best_score' => $best,
                'latest_graded_score' => $latest,
                'used_score' => $isGraded ? (float) $chosen : null,
                'used_percent' => ($isGraded && $maxScore > 0) ? round(((float) $chosen / $maxScore) * 100, 2) : null,
                'complete' => $isComplete,
                'counted' => $includeInAverage && $maxScore > 0,
            ];
        }

        $pending = max(0, $required - $completed);
        $average = $countedItems > 0 && $possiblePoints > 0
            ? round(($earnedPoints / $possiblePoints) * 100, 2)
            : null;

        return [
            'total'              => count($assignments),
            'required'           => $required,
            'optional'           => $optional,
            'exempted'           => $exempted,
            'completed'          => $completed,
            'pending'            => $pending,
            'completion_percent' => $required > 0 ? (int) floor(($completed / $required) * 100) : 100,
            'average'            => $average,
            'graded_items'       => $gradedItems,
            'counted_items'      => $countedItems,
            'items'              => $items,
        ];
    }

    /**
     * @return array{total: int, completed: int, average: float|null}
     */
    private static function quizData(int $userId, int $courseId): array
    {
        if (!Schema::hasTable('nv_quizzes') || !Schema::hasTable('nv_quiz_attempts')) {
            return ['total' => 0, 'completed' => 0, 'average' => null];
        }

        $quizzes = Database::fetchAll(
            'SELECT id FROM nv_quizzes WHERE course_id = ? AND is_published = 1 ORDER BY id ASC',
            [$courseId]
        );

        if ($quizzes === []) {
            return ['total' => 0, 'completed' => 0, 'average' => null];
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $quizzes);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::fetchAll(
            'SELECT quiz_id, MAX(percent) AS best_percent, COUNT(*) AS submitted
             FROM nv_quiz_attempts
             WHERE user_id = ? AND status = ? AND quiz_id IN (' . $placeholders . ')
             GROUP BY quiz_id',
            array_merge([$userId, 'submitted'], $ids)
        );

        $bestByQuiz = [];

        foreach ($rows as $row) {
            $bestByQuiz[(int) $row['quiz_id']] = (float) $row['best_percent'];
        }

        $completed = 0;
        $sum = 0.0;

        foreach ($ids as $id) {
            if (array_key_exists($id, $bestByQuiz)) {
                $completed++;
                $sum += $bestByQuiz[$id];
            }
        }

        return [
            'total'     => count($ids),
            'completed' => $completed,
            'average'   => $completed > 0 ? round($sum / $completed, 2) : null,
        ];
    }

    /**
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $metrics
     * @return array<int, array<string, mixed>>
     */
    private static function buildChecks(array $policy, array $metrics, bool $legacy): array
    {
        $checks = [];
        $progress = (float) $metrics['progress_percent'];
        $policyThreshold = (int) $policy['min_progress'];
        $threshold = $legacy ? (int) ($policy['legacy_progress_threshold'] ?? $policyThreshold) : $policyThreshold;

        $checks[] = [
            'key'       => 'min_progress',
            'reason'    => 'incomplete',
            'enforced'  => true,
            'passed'    => $progress + 1e-9 >= $threshold,
            'actual'    => $progress,
            'threshold' => $threshold,
            'unit'      => 'percent',
        ];

        if ($legacy) {
            $assignmentThreshold = (int) ($policy['legacy_assignment_threshold'] ?? 0);
            $enforced = $assignmentThreshold > 0;
            $passed = true;
            $lowest = null;

            if ($enforced) {
                foreach ((array) $metrics['assignment_items'] as $item) {
                    if (($item['required'] ?? true) !== true) {
                        continue;
                    }

                    $maxScore = (float) $item['max_score'];
                    $used = $item['used_score'];

                    if ($used === null || $maxScore <= 0) {
                        $passed = false;
                        $lowest = 0.0;
                        break;
                    }

                    $percent = ((float) $used / $maxScore) * 100;
                    $lowest = $lowest === null ? $percent : min($lowest, $percent);

                    if ($percent + 1e-9 < $assignmentThreshold) {
                        $passed = false;
                    }
                }
            }

            if ($enforced) {
                $checks[] = [
                    'key'       => 'legacy_assignments',
                    'reason'    => 'assignments',
                    'enforced'  => true,
                    'passed'    => $passed,
                    'actual'    => $lowest === null ? null : round($lowest, 2),
                    'threshold' => $assignmentThreshold,
                    'unit'      => 'percent',
                ];
            }

            return $checks;
        }

        $checks[] = [
            'key'       => 'require_assignments',
            'reason'    => 'assignments',
            'enforced'  => true,
            'passed'    => (int) $metrics['assignments_pending'] === 0,
            'actual'    => (int) $metrics['assignments_pending'],
            'threshold' => 0,
            'unit'      => 'count',
        ];

        $minAssignment = (int) $policy['min_assignment_avg'];
        $hasAssignments = (int) $metrics['assignments_total'] > (int) $metrics['assignments_exempted'];
        $checks[] = [
            'key'       => 'min_assignment_avg',
            'reason'    => 'assignments',
            'enforced'  => $minAssignment > 0 && $hasAssignments,
            'passed'    => $metrics['assignment_average_percent'] !== null
                && (float) $metrics['assignment_average_percent'] + 1e-9 >= $minAssignment,
            'actual'    => $metrics['assignment_average_percent'],
            'threshold' => $minAssignment,
            'unit'      => 'percent',
        ];

        $checks[] = [
            'key'       => 'require_quizzes',
            'reason'    => 'quizzes',
            'enforced'  => (int) $policy['require_quizzes'] === 1,
            'passed'    => (int) $metrics['quizzes_completed'] === (int) $metrics['quizzes_total'],
            'actual'    => (int) $metrics['quizzes_total'] - (int) $metrics['quizzes_completed'],
            'threshold' => 0,
            'unit'      => 'count',
        ];

        $minQuiz = (int) $policy['min_quiz_avg'];
        $hasQuizzes = (int) $metrics['quizzes_total'] > 0;
        $checks[] = [
            'key'       => 'min_quiz_avg',
            'reason'    => 'quizzes',
            'enforced'  => $minQuiz > 0 && $hasQuizzes,
            'passed'    => $metrics['quiz_average_percent'] !== null
                && (float) $metrics['quiz_average_percent'] + 1e-9 >= $minQuiz,
            'actual'    => $metrics['quiz_average_percent'],
            'threshold' => $minQuiz,
            'unit'      => 'percent',
        ];

        $minFinal = (int) $policy['min_final_grade'];
        $checks[] = [
            'key'       => 'min_final_grade',
            'reason'    => 'final_grade',
            'enforced'  => $minFinal > 0,
            'passed'    => $metrics['final_grade_percent'] !== null
                && (float) $metrics['final_grade_percent'] + 1e-9 >= $minFinal,
            'actual'    => $metrics['final_grade_percent'],
            'threshold' => $minFinal,
            'unit'      => 'percent',
        ];

        return $checks;
    }

    private static function authorizeManage(int $actorUserId): bool
    {
        $actor = AdminPolicy::actor($actorUserId);

        if ($actor === null) {
            return false;
        }

        $permissions = AdminPolicy::permissions($actor);

        return AdminPolicy::canAccessAdmin($actor, $permissions)
            && in_array(self::PERM_MANAGE, $permissions, true);
    }

    /**
     * Pretty snapshot for storage on a certificate row. Never includes actor
     * secrets or unrelated students.
     *
     * @param array<string, mixed> $assessment
     */
    public static function encodeSnapshot(array $assessment): ?string
    {
        unset($assessment['ok']);

        try {
            $json = json_encode($assessment, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $exception) {
            return null;
        }

        return is_string($json) ? $json : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function decodeSnapshot(?string $json): ?array
    {
        if ($json === null || trim($json) === '') {
            return null;
        }

        $data = json_decode($json, true);

        return is_array($data) ? $data : null;
    }
}
