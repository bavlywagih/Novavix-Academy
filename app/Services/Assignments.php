<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Course assignments with multiple student attempts and a best grade derived
 * from MAX(score). Nothing overwrites an earlier attempt. Admin reads need
 * courses.view, admin writes need courses.manage; students must have an active
 * enrollment and can only read their own files.
 */
final class Assignments
{
    public const MAX_ATTEMPTS = 10;
    public const MAX_FILES = 5;
    public const MAX_INSTRUCTIONS = 20000;
    public const MAX_FEEDBACK = 2000;

    /** @return array<string, mixed> */
    public static function adminList(int $actorUserId): array
    {
        $ctx = self::readContext($actorUserId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return ['ok' => true, 'items' => [], 'supported' => false];
        }

        $scopeSql = '';
        $params   = ['submitted'];

        if ($ctx['admin_read'] !== true) {
            $scopeSql = ' WHERE (c.instructor_id = ? OR (c.instructor_id IS NULL AND c.created_by = ?))';
            $params[] = $actorUserId;
            $params[] = $actorUserId;
        }

        $rows = Database::fetchAll(
            'SELECT a.*, c.title_ar AS course_title_ar,
                    c.slug AS course_slug, c.status AS course_status,
                    (SELECT COUNT(*) FROM nv_assignment_submissions s WHERE s.assignment_id = a.id) AS submission_count,
                    (SELECT COUNT(DISTINCT s.user_id) FROM nv_assignment_submissions s WHERE s.assignment_id = a.id) AS student_count,
                    (SELECT COUNT(*) FROM nv_assignment_submissions s WHERE s.assignment_id = a.id AND s.status = ?) AS pending_count
             FROM nv_assignments a
             INNER JOIN nv_courses c ON c.id = a.course_id' . $scopeSql . '
             ORDER BY a.id DESC',
            $params
        );

        return [
            'ok'        => true,
            'supported' => true,
            'items'     => array_map(static fn (array $row): array => self::assignmentOutput($row), $rows),
        ];
    }

    /** @return array<string, mixed> */
    public static function courseOptions(int $actorUserId): array
    {
        $ctx = self::readContext($actorUserId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        if ($ctx['admin_read'] === true) {
            return [
                'ok'    => true,
                'items' => Database::fetchAll(
                    'SELECT id, title_ar, status FROM nv_courses
                     ORDER BY (status = ?) DESC, title_ar ASC',
                    ['published']
                ),
            ];
        }

        return [
            'ok'    => true,
            'items' => Database::fetchAll(
                'SELECT id, title_ar, status FROM nv_courses
                 WHERE instructor_id = ? OR (instructor_id IS NULL AND created_by = ?)
                 ORDER BY (status = ?) DESC, title_ar ASC',
                [$actorUserId, $actorUserId, 'published']
            ),
        ];
    }

    /** @return array<string, mixed> */
    public static function create(int $actorUserId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $result = Database::transaction(static function () use ($actorUserId, $input): array {
            $ctx = self::readContext($actorUserId);

            if ($ctx === null) {
                return self::failure('forbidden');
            }

            $values = self::normalize($input);

            if (($values['ok'] ?? false) !== true) {
                return $values;
            }

            $values = $values['values'];

            if (!self::canWriteCourse($ctx, (int) $values['course_id'])) {
                return self::failure('forbidden');
            }

            if (Database::fetch('SELECT id FROM nv_courses WHERE id = ? FOR UPDATE', [$values['course_id']]) === null) {
                return self::validation(['course_id' => 'not_found']);
            }

            if (self::supportsPolicy()) {
                $affected = Database::execute(
                    'INSERT INTO nv_assignments
                        (course_id, title_ar, instructions_ar, allowed_types, max_file_mb,
                         allow_resubmission, max_score, due_at, is_published, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $values['course_id'],
                        $values['title_ar'],
                        $values['instructions_ar'],
                        $values['allowed_types'],
                        $values['max_file_mb'],
                        $values['allow_resubmission'],
                        $values['max_score'],
                        $values['due_at'],
                        $values['is_published'],
                        $actorUserId,
                    ]
                );
            } else {
                $affected = Database::execute(
                    'INSERT INTO nv_assignments
                        (course_id, title_ar, instructions_ar,
                         max_score, due_at, is_published, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        $values['course_id'],
                        $values['title_ar'],
                        $values['instructions_ar'],
                        $values['max_score'],
                        $values['due_at'],
                        $values['is_published'],
                        $actorUserId,
                    ]
                );
            }

            if ($affected !== 1) {
                throw new RuntimeException('Assignment creation affected an unexpected row count.');
            }

            $id = Database::lastInsertId();
            AdminAudit::record(
                $actorUserId,
                AdminAudit::ASSIGNMENT_UPDATE,
                $id,
                ['entity' => 'assignment', 'operation' => 'create', 'entity_id' => $id]
            );

            return ['ok' => true, 'changed' => true, 'id' => $id];
        });

        if (($result['ok'] ?? false) === true && (int) ($result['id'] ?? 0) > 0) {
            $assignment = Database::fetch(
                'SELECT a.id, a.course_id, a.title_ar, a.is_published,
                        c.slug, c.title_ar AS course_title_ar
                 FROM nv_assignments a
                 INNER JOIN nv_courses c ON c.id = a.course_id
                 WHERE a.id = ? LIMIT 1',
                [(int) $result['id']]
            );

            if ($assignment !== null && (int) $assignment['is_published'] === 1) {
                $assignmentId = (int) $assignment['id'];
                $courseTitle = (string) $assignment['course_title_ar'];
                $assignmentTitle = (string) $assignment['title_ar'];

                Notifications::notifyCourse(
                    (int) $assignment['course_id'],
                    'assignment',
                    'student.notifications.assignment_title',
                    ['course' => $courseTitle],
                    'student.notifications.assignment_body',
                    [
                        'assignment' => $assignmentTitle,
                        'course'     => $courseTitle,
                    ],
                    url('student/assignments') . '#assignment-' . $assignmentId,
                    'assignment.created.' . $assignmentId
                );
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public static function delete(int $actorUserId, int $assignmentId): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $paths = [];

        try {
            $result = Database::transaction(static function () use ($actorUserId, $assignmentId, &$paths): array {
                $ctx = self::readContext($actorUserId);

                if ($ctx === null) {
                    return self::failure('forbidden');
                }

                $assignment = Database::fetch(
                    'SELECT a.id, a.course_id FROM nv_assignments a WHERE a.id = ? FOR UPDATE',
                    [$assignmentId]
                );

                if ($assignment === null) {
                    return self::failure('not_found');
                }

                if (!self::canWriteCourse($ctx, (int) $assignment['course_id'])) {
                    return self::failure('forbidden');
                }

                $rows = Database::fetchAll(
                    'SELECT f.path FROM nv_assignment_files f
                     INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id
                     WHERE s.assignment_id = ?',
                    [$assignmentId]
                );
                $paths = array_map(static fn (array $row): string => (string) $row['path'], $rows);

                Database::execute('DELETE FROM nv_assignments WHERE id = ?', [$assignmentId]);

                AdminAudit::record(
                    $actorUserId,
                    AdminAudit::ASSIGNMENT_UPDATE,
                    $assignmentId,
                    ['entity' => 'assignment', 'operation' => 'delete', 'entity_id' => $assignmentId]
                );

                return ['ok' => true, 'changed' => true];
            });
        } catch (Throwable $exception) {
            throw $exception;
        }

        if (($result['ok'] ?? false) === true) {
            foreach ($paths as $path) {
                SubmissionMedia::deleteStored($path);
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public static function adminDetail(int $actorUserId, int $assignmentId): array
    {
        $ctx = self::readContext($actorUserId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $row = Database::fetch(
            'SELECT a.*, c.title_ar AS course_title_ar,
                    c.slug AS course_slug, c.status AS course_status
             FROM nv_assignments a
             INNER JOIN nv_courses c ON c.id = a.course_id
             WHERE a.id = ?',
            [$assignmentId]
        );

        if ($row === null) {
            return self::failure('not_found');
        }

        if (!self::canReadCourse($ctx, (int) $row['course_id'])) {
            return self::failure('forbidden');
        }

        $attempts = Database::fetchAll(
            'SELECT s.*, u.first_name, u.last_name, u.email
             FROM nv_assignment_submissions s
             INNER JOIN nv_users u ON u.id = s.user_id
             WHERE s.assignment_id = ?
             ORDER BY s.user_id ASC, s.attempt_no ASC',
            [$assignmentId]
        );

        foreach ($attempts as $index => $attempt) {
            $attempts[$index]['files'] = self::filesForSubmission((int) $attempt['id']);
            $attempts[$index]['student_name'] = trim(
                (string) $attempt['first_name'] . ' ' . (string) $attempt['last_name']
            );
        }

        return [
            'ok'         => true,
            'assignment' => self::assignmentOutput($row),
            'attempts'   => $attempts,
        ];
    }

    /** @return array<string, mixed> */
    public static function grade(
        int $actorUserId,
        int $submissionId,
        $scoreInput,
        string $feedback
    ): array {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $graded = null;

        $result = Database::transaction(static function () use (
            $actorUserId,
            $submissionId,
            $scoreInput,
            $feedback,
            &$graded
        ): array {
            $ctx = self::readContext($actorUserId);

            if ($ctx === null) {
                return self::failure('forbidden');
            }

            $submission = Database::fetch(
                'SELECT s.id, s.user_id, s.assignment_id, a.max_score, a.course_id,
                        a.title_ar,
                        c.title_ar AS course_title_ar
                 FROM nv_assignment_submissions s
                 INNER JOIN nv_assignments a ON a.id = s.assignment_id
                 INNER JOIN nv_courses c ON c.id = a.course_id
                 WHERE s.id = ? FOR UPDATE',
                [$submissionId]
            );

            if ($submission === null) {
                return self::failure('not_found');
            }

            if (!self::canWriteCourse($ctx, (int) $submission['course_id'])) {
                return self::failure('forbidden');
            }

            $score = self::normalizeScore($scoreInput, (float) $submission['max_score']);

            if ($score === false) {
                return self::validation(['score' => 'invalid_score']);
            }

            $feedback = trim($feedback);

            if (mb_strlen($feedback) > self::MAX_FEEDBACK) {
                return self::validation(['feedback' => 'too_long']);
            }

            $affected = Database::execute(
                'UPDATE nv_assignment_submissions
                 SET status = ?, score = ?, feedback = ?, graded_by = ?, graded_at = NOW()
                 WHERE id = ?',
                ['graded', $score, $feedback === '' ? null : $feedback, $actorUserId, $submissionId]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Assignment grading affected an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::ASSIGNMENT_UPDATE,
                (int) $submission['assignment_id'],
                [
                    'entity'    => 'assignment',
                    'operation' => 'grade',
                    'entity_id' => $submissionId,
                ]
            );

            $graded = [
                'user_id'       => (int) $submission['user_id'],
                'assignment_id' => (int) $submission['assignment_id'],
                'course_id'     => (int) $submission['course_id'],
                'title_ar'      => (string) $submission['title_ar'],
                'course_ar'     => (string) $submission['course_title_ar'],
                'score'         => (float) $score,
                'max_score'     => (float) $submission['max_score'],
                'feedback'      => $feedback,
            ];

            return ['ok' => true, 'changed' => true];
        });

        if (($result['ok'] ?? false) === true && is_array($graded)) {
            $courseTitle = (string) $graded['course_ar'];
            $assignmentTitle = (string) $graded['title_ar'];
            $scoreText = rtrim(rtrim(number_format((float) $graded['score'], 2, '.', ''), '0'), '.');
            $maxText   = rtrim(rtrim(number_format((float) $graded['max_score'], 2, '.', ''), '0'), '.');
            $bodyKey   = $graded['feedback'] !== ''
                ? 'student.notifications.grade_body_feedback'
                : 'student.notifications.grade_body';
            $bodyParams = [
                'score'  => $scoreText,
                'max'    => $maxText,
                'course' => $courseTitle,
            ];

            if ($graded['feedback'] !== '') {
                $bodyParams['feedback'] = mb_substr((string) $graded['feedback'], 0, 300);
            }

            Notifications::notify(
                (int) $graded['user_id'],
                'grade',
                'student.notifications.grade_title',
                ['assignment' => $assignmentTitle],
                $bodyKey,
                $bodyParams,
                url('student/assignments') . '#assignment-' . (int) $graded['assignment_id'],
                'assignment.graded.' . $submissionId . '.' . md5($scoreText . '|' . (string) $graded['feedback'])
            );
        }

        return $result;
    }

    /**
     * Compact dashboard feed: unsubmitted open assignments and the latest
     * graded attempt per assignment. Every row is scoped to the student id
     * supplied by the controller from the session.
     *
     * @return array{
     *   supported: bool,
     *   upcoming: array<int, array<string, mixed>>,
     *   grades: array<int, array<string, mixed>>
     * }
     */
    public static function dashboardForStudent(int $userId, int $limit = 5): array
    {
        $empty = ['supported' => self::available(), 'upcoming' => [], 'grades' => []];

        if ($userId <= 0 || !$empty['supported']) {
            return $empty;
        }

        $limit = max(1, min(10, $limit));

        try {
            $upcoming = Database::fetchAll(
                'SELECT a.id, a.title_ar, a.due_at, a.max_score,
                        c.slug, c.title_ar AS course_title_ar
                 FROM nv_assignments a
                 INNER JOIN nv_courses c ON c.id = a.course_id
                 INNER JOIN nv_course_enrollments e
                     ON e.course_id = a.course_id AND e.user_id = ? AND e.status IN ("active", "completed")
                 WHERE a.is_published = 1 AND c.status = ?
                   AND (a.due_at IS NULL OR a.due_at >= NOW())
                   AND NOT EXISTS (
                       SELECT 1 FROM nv_assignment_submissions s
                       WHERE s.assignment_id = a.id AND s.user_id = ?
                   )
                 ORDER BY (a.due_at IS NULL) ASC, a.due_at ASC, a.id ASC
                 LIMIT ' . $limit,
                [$userId, 'published', $userId]
            );
        } catch (Throwable $exception) {
            $upcoming = [];
        }

        try {
            $grades = Database::fetchAll(
                'SELECT s.id, s.assignment_id, s.attempt_no, s.score, s.feedback, s.graded_at,
                        a.title_ar, a.max_score,
                        c.slug, c.title_ar AS course_title_ar
                 FROM nv_assignment_submissions s
                 INNER JOIN nv_assignments a ON a.id = s.assignment_id
                 INNER JOIN nv_courses c ON c.id = a.course_id
                 WHERE s.user_id = ? AND s.score IS NOT NULL
                 ORDER BY s.graded_at DESC, s.id DESC
                 LIMIT 25',
                [$userId]
            );
        } catch (Throwable $exception) {
            $grades = [];
        }

        $latest = [];

        foreach ($grades as $row) {
            $assignmentId = (int) $row['assignment_id'];

            if (!isset($latest[$assignmentId])) {
                $row['best_score'] = (float) $row['score'];
                $latest[$assignmentId] = $row;
                continue;
            }

            $latest[$assignmentId]['best_score'] = max(
                (float) $latest[$assignmentId]['best_score'],
                (float) $row['score']
            );
        }

        return [
            'supported' => true,
            'upcoming'  => $upcoming,
            'grades'    => array_slice(array_values($latest), 0, $limit),
        ];
    }

    /** @return array<string, mixed> */
    public static function studentList(int $userId): array
    {
        if ($userId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return ['ok' => true, 'items' => [], 'supported' => false];
        }

        $rows = Database::fetchAll(
            'SELECT a.*, c.title_ar AS course_title_ar,
                    c.slug AS course_slug
             FROM nv_assignments a
             INNER JOIN nv_courses c ON c.id = a.course_id
             INNER JOIN nv_course_enrollments e
                 ON e.course_id = a.course_id AND e.user_id = ? AND e.status = ?
             WHERE a.is_published = 1 AND c.status = ?
             ORDER BY (a.due_at IS NULL) ASC, a.due_at ASC, a.id DESC',
            [$userId, 'active', 'published']
        );

        $now = time();
        $items = [];

        foreach ($rows as $row) {
            $attempts = Database::fetchAll(
                'SELECT id, attempt_no, status, score, feedback, submitted_at, graded_at
                 FROM nv_assignment_submissions
                 WHERE assignment_id = ? AND user_id = ?
                 ORDER BY attempt_no ASC',
                [(int) $row['id'], $userId]
            );

            $best = null;
            $bestAttempt = null;

            foreach ($attempts as $attempt) {
                if ($attempt['score'] !== null
                    && ($best === null || (float) $attempt['score'] > $best)
                ) {
                    $best = (float) $attempt['score'];
                    $bestAttempt = $attempt;
                }
            }

            $due = $row['due_at'] === null ? null : strtotime((string) $row['due_at']);
            $open = $due === null || $due === false || $now <= $due;
            $assignment = self::assignmentOutput($row);
            $assignment['attempts'] = array_map(static function (array $attempt): array {
                $attempt['files'] = self::filesForSubmission((int) $attempt['id']);

                return $attempt;
            }, $attempts);
            $assignment['best_score'] = $best;
            $assignment['best_feedback'] = $bestAttempt === null ? null : $bestAttempt['feedback'];
            $assignment['attempt_count'] = count($attempts);
            $assignment['can_submit'] = $open
                && count($attempts) < self::MAX_ATTEMPTS
                && ($assignment['allow_resubmission'] || count($attempts) === 0);
            $assignment['is_open'] = $open;
            $items[] = $assignment;
        }

        return ['ok' => true, 'supported' => true, 'items' => $items];
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<string, mixed>
     */
    public static function submit(int $userId, int $assignmentId, array $files): array
    {
        self::assertNoActiveTransaction();

        if ($userId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        if ($files === []) {
            return self::validation(['files' => 'required']);
        }

        if (count($files) > self::MAX_FILES) {
            return self::validation(['files' => 'too_many']);
        }

        $stored = [];

        try {
            $result = Database::transaction(static function () use (
                $userId,
                $assignmentId,
                $files,
                &$stored
            ): array {
                $assignment = Database::fetch(
                    'SELECT a.*, c.status AS course_status
                     FROM nv_assignments a
                     INNER JOIN nv_courses c ON c.id = a.course_id
                     WHERE a.id = ? FOR UPDATE',
                    [$assignmentId]
                );

                if ($assignment === null) {
                    return self::failure('not_found');
                }

                $enrolled = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_course_enrollments
                     WHERE user_id = ? AND course_id = ? AND status = ?',
                    [$userId, (int) $assignment['course_id'], 'active']
                ) === 1;

                if (!$enrolled) {
                    return self::failure('forbidden');
                }

                if ((int) $assignment['is_published'] !== 1
                    || (string) $assignment['course_status'] !== 'published'
                ) {
                    return self::failure('not_found');
                }

                if ($assignment['due_at'] !== null
                    && strtotime((string) $assignment['due_at']) !== false
                    && time() > strtotime((string) $assignment['due_at'])
                ) {
                    return self::validation(['files' => 'closed']);
                }

                $attempts = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_assignment_submissions
                     WHERE assignment_id = ? AND user_id = ?',
                    [$assignmentId, $userId]
                );

                if ($attempts >= self::MAX_ATTEMPTS) {
                    return self::validation(['files' => 'too_many_attempts']);
                }

                $policy = self::rowPolicy($assignment);

                if ($attempts >= 1 && !$policy['allow_resubmission']) {
                    return self::validation(['files' => 'resubmission_closed']);
                }

                $storePolicy = [
                    'allowed_types' => $policy['allowed_types'],
                    'max_mb'        => $policy['max_mb'],
                ];

                foreach ($files as $file) {
                    $storedFile = SubmissionMedia::store(
                        $file,
                        $assignmentId,
                        $userId,
                        $storePolicy
                    );

                    if (($storedFile['ok'] ?? false) !== true) {
                        return self::validation([
                            'files' => (string) ($storedFile['error'] ?? 'upload_failed'),
                        ]);
                    }

                    $stored[] = (array) $storedFile['file'];
                }

                $attemptNo = $attempts + 1;
                $affected = Database::execute(
                    'INSERT INTO nv_assignment_submissions
                        (assignment_id, user_id, attempt_no, status, submitted_at)
                     VALUES (?, ?, ?, ?, NOW())',
                    [$assignmentId, $userId, $attemptNo, 'submitted']
                );

                if ($affected !== 1) {
                    throw new RuntimeException('Submission creation affected an unexpected row count.');
                }

                $submissionId = Database::lastInsertId();

                foreach ($stored as $file) {
                    Database::execute(
                        'INSERT INTO nv_assignment_files
                            (submission_id, original_name, path, mime, size_bytes)
                         VALUES (?, ?, ?, ?, ?)',
                        [
                            $submissionId,
                            $file['original_name'],
                            $file['path'],
                            $file['mime'],
                            $file['size_bytes'],
                        ]
                    );
                }

                return ['ok' => true, 'changed' => true, 'id' => $submissionId];
            });
        } catch (Throwable $exception) {
            foreach ($stored as $file) {
                SubmissionMedia::deleteStored((string) $file['path']);
            }

            throw $exception;
        }

        if (($result['ok'] ?? false) !== true) {
            foreach ($stored as $file) {
                SubmissionMedia::deleteStored((string) $file['path']);
            }

            return $result;
        }

        return ['ok' => true, 'changed' => true, 'id' => (int) $result['id']];
    }

    /**
     * Owner or admin with courses.view. Students cannot read another
     * student's submission even in the same course.
     *
     * @return array{path: string, mime: string, name: string}|null
     */
    public static function fileForServing(int $actorUserId, int $fileId): ?array
    {
        if ($actorUserId <= 0 || $fileId <= 0 || !self::available()) {
            return null;
        }

        $row = Database::fetch(
            'SELECT f.path, f.mime, f.original_name, s.user_id
             FROM nv_assignment_files f
             INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id
             WHERE f.id = ?',
            [$fileId]
        );

        if ($row === null) {
            return null;
        }

        if ((int) $row['user_id'] !== $actorUserId) {
            $auth = AdminCourseContent::authorizeRead($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return null;
            }
        }

        $absolute = SubmissionMedia::absolutePath((string) $row['path']);

        return $absolute === null ? null : [
            'path' => $absolute,
            'mime' => (string) $row['mime'],
            'name' => (string) $row['original_name'],
        ];
    }

    public static function available(): bool
    {
        try {
            return Schema::hasTable('nv_assignments')
                && Schema::hasTable('nv_assignment_submissions')
                && Schema::hasTable('nv_assignment_files');
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * True when migration 026 columns exist. Older databases without the
     * policy columns keep working with the previous defaults.
     */
    public static function supportsPolicy(): bool
    {
        try {
            return self::available()
                && Schema::hasColumn('nv_assignments', 'allowed_types')
                && Schema::hasColumn('nv_assignments', 'max_file_mb')
                && Schema::hasColumn('nv_assignments', 'allow_resubmission');
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * Actor context for assignment management: admins with course permissions
     * or instructors managing the courses they own.
     *
     * @return array<string, mixed>|null
     */
    private static function readContext(int $actorId): ?array
    {
        $actor = AdminPolicy::actor($actorId);

        if ($actor === null) {
            return null;
        }

        $role = (string) ($actor['role_name'] ?? '');
        $perms = AdminPolicy::permissions($actor);
        $adminAccess = AdminPolicy::canAccessAdmin($actor, $perms)
            && in_array(AdminPolicy::PERM_COURSES_VIEW, $perms, true);
        $instructor = $role === AdminPolicy::ROLE_INSTRUCTOR;

        if (!$adminAccess && !$instructor) {
            return null;
        }

        return [
            'id'           => $actorId,
            'admin_read'   => $adminAccess,
            'admin_manage' => $adminAccess && in_array('courses.manage', $perms, true),
            'instructor'   => $instructor,
        ];
    }

    /** @param array<string, mixed> $ctx */
    private static function canReadCourse(array $ctx, int $courseId): bool
    {
        if (($ctx['admin_read'] ?? false) === true) {
            return true;
        }

        return ($ctx['instructor'] ?? false) === true
            && self::ownsCourse((int) $ctx['id'], $courseId);
    }

    /** @param array<string, mixed> $ctx */
    private static function canWriteCourse(array $ctx, int $courseId): bool
    {
        if (($ctx['admin_manage'] ?? false) === true) {
            return true;
        }

        return ($ctx['instructor'] ?? false) === true
            && self::ownsCourse((int) $ctx['id'], $courseId);
    }

    private static function ownsCourse(int $userId, int $courseId): bool
    {
        if ($userId <= 0 || $courseId <= 0) {
            return false;
        }

        return (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_courses
             WHERE id = ?
               AND (instructor_id = ? OR (instructor_id IS NULL AND created_by = ?))',
            [$courseId, $userId, $userId]
        ) > 0;
    }

    /** @return array<int, array<string, mixed>> */
    private static function filesForSubmission(int $submissionId): array
    {
        $rows = Database::fetchAll(
            'SELECT id, original_name, mime, size_bytes FROM nv_assignment_files
             WHERE submission_id = ? ORDER BY id ASC',
            [$submissionId]
        );

        return array_map(static fn (array $row): array => [
            'id'            => (int) $row['id'],
            'original_name' => (string) $row['original_name'],
            'mime'          => (string) $row['mime'],
            'size_bytes'    => (int) $row['size_bytes'],
            'url'           => url('student/submissions/' . (int) $row['id']),
        ], $rows);
    }

    /** @param array<string, mixed> $row */
    private static function assignmentOutput(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        $due = $row['due_at'] === null ? null : (string) $row['due_at'];
        $best = null;
        $policy = self::rowPolicy($row);

        if (isset($row['best_score'])) {
            $best = $row['best_score'] === null ? null : (float) $row['best_score'];
        }

        return [
            'id'               => $id,
            'course_id'        => (int) ($row['course_id'] ?? 0),
            'course_title_ar'  => (string) ($row['course_title_ar'] ?? ''),
            'course_slug'      => (string) ($row['course_slug'] ?? ''),
            'course_status'    => (string) ($row['course_status'] ?? ''),
            'title_ar'         => (string) ($row['title_ar'] ?? ''),
            'instructions_ar'  => (string) ($row['instructions_ar'] ?? ''),
            'allowed_types'    => $policy['allowed_types'],
            'max_file_mb'      => $policy['max_mb'],
            'allow_resubmission' => $policy['allow_resubmission'],
            'max_score'        => (float) ($row['max_score'] ?? 0),
            'due_at'           => $due,
            'is_published'     => (int) ($row['is_published'] ?? 0),
            'submission_count' => (int) ($row['submission_count'] ?? 0),
            'student_count'    => (int) ($row['student_count'] ?? 0),
            'pending_count'    => (int) ($row['pending_count'] ?? 0),
            'best_score'       => $best,
            'created_at'       => (string) ($row['created_at'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{allowed_types: array<int, string>, max_mb: ?int, allow_resubmission: bool}
     */
    private static function rowPolicy(array $row): array
    {
        $types = SubmissionMedia::normalizeTypes((string) ($row['allowed_types'] ?? ''));
        $maxMb = null;

        if (array_key_exists('max_file_mb', $row) && $row['max_file_mb'] !== null && $row['max_file_mb'] !== '') {
            $maxMb = (int) $row['max_file_mb'];
        }

        $allowResubmission = !array_key_exists('allow_resubmission', $row)
            || $row['allow_resubmission'] === null
            || (int) $row['allow_resubmission'] === 1;

        return [
            'allowed_types'      => $types,
            'max_mb'             => $maxMb,
            'allow_resubmission' => $allowResubmission,
        ];
    }

    /**
     * Strict parser for the admin form: unknown tokens are rejected instead
     * of silently widening the policy to all types.
     *
     * @param mixed $value
     * @return array{ok: bool, types: array<int, string>}
     */
    private static function parseAllowedTypes($value): array
    {
        if ($value === null || $value === '') {
            return ['ok' => true, 'types' => []];
        }

        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (!is_array($value)) {
            return ['ok' => false, 'types' => []];
        }

        $picked = [];

        foreach ($value as $token) {
            if (!is_scalar($token)) {
                return ['ok' => false, 'types' => []];
            }

            $token = strtolower(trim((string) $token));

            if ($token === '') {
                continue;
            }

            if ($token === 'jpeg') {
                $token = 'jpg';
            }

            if (!in_array($token, SubmissionMedia::ALLOWED_EXTENSIONS, true)) {
                return ['ok' => false, 'types' => []];
            }

            $picked[$token] = true;
        }

        return [
            'ok'    => true,
            'types' => array_values(array_filter(
                SubmissionMedia::ALLOWED_EXTENSIONS,
                static fn (string $extension): bool => isset($picked[$extension])
            )),
        ];
    }

    /** @return array<string, mixed> */
    private static function normalize(array $input): array
    {
        $errors = [];
        $courseId = (int) ($input['course_id'] ?? 0);
        $titleAr = trim((string) ($input['title_ar'] ?? ''));
        $instructionsAr = trim((string) ($input['instructions_ar'] ?? ''));
        $maxScore = self::normalizeScore($input['max_score'] ?? '100', 1000.0);
        $due = self::normalizeDue($input['due_at'] ?? '');
        $types = self::parseAllowedTypes($input['allowed_types'] ?? []);
        $globalMaxMb = max(1, (int) config('uploads.max_submission_mb', 20));
        $maxFileMb = null;
        $maxFileInput = $input['max_file_mb'] ?? '';

        if (!is_scalar($maxFileInput) && $maxFileInput !== null) {
            $errors['max_file_mb'] = 'invalid_size';
        } elseif (is_scalar($maxFileInput) && trim((string) $maxFileInput) !== '') {
            $rawSize = trim((string) $maxFileInput);

            if (preg_match('/^\d{1,3}$/', $rawSize) !== 1
                || (int) $rawSize < 1
                || (int) $rawSize > $globalMaxMb
            ) {
                $errors['max_file_mb'] = 'invalid_size';
            } else {
                $maxFileMb = (int) $rawSize;
            }
        }

        $allowResubmission = array_key_exists('allow_resubmission', $input)
            ? (self::truthy($input['allow_resubmission']) ? 1 : 0)
            : 1;

        if ($courseId <= 0) {
            $errors['course_id'] = 'required';
        }

        if ($titleAr === '') {
            $errors['title_ar'] = 'required';
        } elseif (mb_strlen($titleAr) > 160) {
            $errors['title_ar'] = 'too_long';
        }

        if (mb_strlen($instructionsAr) > self::MAX_INSTRUCTIONS) {
            $errors['instructions_ar'] = 'too_long';
        }

        if ($maxScore === false || $maxScore <= 0) {
            $errors['max_score'] = 'invalid_score';
        }

        if ($due === false) {
            $errors['due_at'] = 'invalid_due';
        }

        if ($types['ok'] !== true) {
            $errors['allowed_types'] = 'invalid_types';
        }

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok'     => true,
            'values' => [
                'course_id'       => $courseId,
                'title_ar'        => $titleAr,
                'instructions_ar' => $instructionsAr,
                'allowed_types'   => implode(',', $types['types']),
                'max_file_mb'     => $maxFileMb,
                'allow_resubmission' => $allowResubmission,
                'max_score'       => $maxScore,
                'due_at'          => $due,
                'is_published'    => self::truthy($input['is_published'] ?? true) ? 1 : 0,
            ],
        ];
    }

    /** @param mixed $value */
    private static function normalizeScore($value, float $max): float|false
    {
        if (!is_scalar($value)) {
            return false;
        }

        $value = str_replace(',', '.', trim((string) $value));

        if ($value === '' || preg_match('/^\d{1,5}(?:\.\d{1,2})?$/', $value) !== 1) {
            return false;
        }

        $score = (float) $value;

        return $score >= 0 && $score <= $max ? $score : false;
    }

    /** @param mixed $value */
    private static function normalizeDue($value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})(?:\s+(\d{2}):(\d{2}))?$/', $value, $match) === 1) {
            $day = (int) $match[1];
            $month = (int) $match[2];
            $year = (int) $match[3];
            $hour = isset($match[4]) && $match[4] !== '' ? (int) $match[4] : 23;
            $minute = isset($match[5]) && $match[5] !== '' ? (int) $match[5] : 59;
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?$/', $value, $match) === 1) {
            $year = (int) $match[1];
            $month = (int) $match[2];
            $day = (int) $match[3];
            $hour = isset($match[4]) && $match[4] !== '' ? (int) $match[4] : 23;
            $minute = isset($match[5]) && $match[5] !== '' ? (int) $match[5] : 59;
        } else {
            return false;
        }

        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59) {
            return false;
        }

        return sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $minute);
    }

    /** @param mixed $value */
    private static function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value)
            && in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    private static function assertNoActiveTransaction(): void
    {
        if (Database::connection()->inTransaction()) {
            throw new LogicException('Assignment writes must own their transaction.');
        }
    }

    /** @return array<string, mixed> */
    private static function validation(array $errors): array
    {
        return ['ok' => false, 'reason' => 'validation', 'errors' => $errors];
    }

    /** @return array{ok: false, reason: string} */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
