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
    public const MAX_TEXT = 20000;
    public const MAX_LINK = 500;
    public const MAX_DESCRIPTION = 5000;
    public const TIMEZONE = 'Africa/Cairo';

    /** @return array<string, mixed> */
    public static function adminList(int $actorUserId, array $filters = []): array
    {
        $ctx = self::readContext($actorUserId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return ['ok' => true, 'items' => [], 'supported' => false];
        }

        $workspace = self::supportsWorkspace();
        $where = [];
        $params = ['submitted', 'under_review', 'resubmission_requested'];

        if ($ctx['admin_read'] !== true) {
            $where[] = '(c.instructor_id = ? OR (c.instructor_id IS NULL AND c.created_by = ?))';
            $params[] = $actorUserId;
            $params[] = $actorUserId;
        }

        $q = trim((string) ($filters['q'] ?? ''));

        if ($q !== '') {
            $where[] = '(a.title_ar LIKE ? OR c.title_ar LIKE ?)';
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
            $params[] = $like;
            $params[] = $like;
        }

        $courseFilter = (int) ($filters['course_id'] ?? 0);

        if ($courseFilter > 0) {
            $where[] = 'a.course_id = ?';
            $params[] = $courseFilter;
        }

        $publish = (string) ($filters['publish'] ?? '');

        if ($publish === 'published' || $publish === 'draft') {
            $where[] = 'a.is_published = ?';
            $params[] = $publish === 'published' ? 1 : 0;
        }

        $scopeSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $lateExpr = $workspace
            ? '(SELECT COUNT(*) FROM nv_assignment_submissions s WHERE s.assignment_id = a.id AND s.is_late = 1)'
            : '0';
        $resubExpr = $workspace
            ? "(SELECT COUNT(*) FROM nv_assignment_submissions s WHERE s.assignment_id = a.id AND s.status = 'resubmission_requested')"
            : '0';

        $rows = Database::fetchAll(
            'SELECT a.*, c.title_ar AS course_title_ar,
                    c.slug AS course_slug, c.status AS course_status,
                    (SELECT COUNT(*) FROM nv_assignment_submissions s WHERE s.assignment_id = a.id) AS submission_count,
                    (SELECT COUNT(DISTINCT s.user_id) FROM nv_assignment_submissions s WHERE s.assignment_id = a.id) AS student_count,
                    (SELECT COUNT(*) FROM nv_assignment_submissions s WHERE s.assignment_id = a.id AND s.status IN (?, ?, ?)) AS pending_count,
                    ' . $lateExpr . ' AS late_count,
                    ' . $resubExpr . ' AS resubmission_count
             FROM nv_assignments a
             INNER JOIN nv_courses c ON c.id = a.course_id' . $scopeSql . '
             ORDER BY a.id DESC',
            $params
        );

        $items = array_map(static fn (array $row): array => self::assignmentOutput($row), $rows);
        $state = (string) ($filters['state'] ?? '');

        if ($state === 'unreviewed') {
            $items = array_values(array_filter($items, static fn (array $i): bool => (int) $i['pending_count'] > 0));
        } elseif ($state === 'late') {
            $items = array_values(array_filter($items, static fn (array $i): bool => (int) $i['late_count'] > 0));
        } elseif ($state === 'published' || $state === 'draft') {
            $want = $state === 'published' ? 1 : 0;
            $items = array_values(array_filter($items, static fn (array $i): bool => (int) $i['is_published'] === $want));
        }

        return [
            'ok'        => true,
            'supported' => true,
            'items'     => $items,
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
            $rows = Database::fetchAll(
                'SELECT id, title_ar, status FROM nv_courses
                 ORDER BY (status = ?) DESC, title_ar ASC',
                ['published']
            );
        } else {
            $rows = Database::fetchAll(
                'SELECT id, title_ar, status FROM nv_courses
                 WHERE instructor_id = ? OR (instructor_id IS NULL AND created_by = ?)
                 ORDER BY (status = ?) DESC, title_ar ASC',
                [$actorUserId, $actorUserId, 'published']
            );
        }

        $lessonsByCourse = [];

        if (Schema::hasTable('nv_course_lessons')) {
            try {
                $lessons = Database::fetchAll(
                    'SELECT id, course_id, title_ar
                     FROM nv_course_lessons
                     WHERE is_visible = 1
                     ORDER BY course_id ASC, sort_order ASC, id ASC'
                );

                foreach ($lessons as $lesson) {
                    $lessonsByCourse[(int) $lesson['course_id']][] = [
                        'id'    => (int) $lesson['id'],
                        'title' => (string) $lesson['title_ar'],
                    ];
                }
            } catch (Throwable $exception) {
                $lessonsByCourse = [];
            }
        }

        return [
            'ok'    => true,
            'items' => array_map(static function (array $row) use ($lessonsByCourse): array {
                $id = (int) $row['id'];

                return [
                    'id'              => $id,
                    'title_ar'        => (string) $row['title_ar'],
                    'course_title_ar' => (string) $row['title_ar'],
                    'status'          => (string) $row['status'],
                    'lessons'         => $lessonsByCourse[$id] ?? [],
                ];
            }, $rows),
        ];
    }
    /** @return array<string, mixed> */
    public static function create(int $actorUserId, array $input, array $resourceFiles = []): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $storedResources = [];

        try {
            $result = Database::transaction(static function () use ($actorUserId, $input, $resourceFiles, &$storedResources): array {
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

                $workspace = self::supportsWorkspace();

                if ($workspace && (int) $values['lesson_id'] > 0) {
                    $lessonOk = (int) Database::scalar(
                        'SELECT COUNT(*) FROM nv_course_lessons WHERE id = ? AND course_id = ?',
                        [(int) $values['lesson_id'], (int) $values['course_id']]
                    );

                    if ($lessonOk !== 1) {
                        return self::validation(['lesson_id' => 'invalid_lesson']);
                    }
                }

                $affected = self::insertAssignment($actorUserId, $values, $workspace);

                if ($affected !== 1) {
                    throw new RuntimeException('Assignment creation affected an unexpected row count.');
                }

                $id = Database::lastInsertId();

                if (self::supportsPhase27()) {
                    Database::execute(
                        'UPDATE nv_assignments SET publish_at = ?, allow_zip = ?, allow_code_lab = ? WHERE id = ?',
                        [$values['publish_at'], $values['allow_zip'], $values['allow_code_lab'], $id]
                    );
                    AssignmentPhase27::saveTasks($id, (array) ($values['tasks'] ?? []));
                }

                $resourceResult = self::attachResources($id, $actorUserId, $resourceFiles, $storedResources);

                if (($resourceResult['ok'] ?? false) !== true) {
                    return $resourceResult;
                }

                AdminAudit::record(
                    $actorUserId,
                    AdminAudit::ASSIGNMENT_UPDATE,
                    $id,
                    ['entity' => 'assignment', 'operation' => 'create', 'entity_id' => $id]
                );

                return ['ok' => true, 'changed' => true, 'id' => $id];
            });
        } catch (Throwable $exception) {
            foreach ($storedResources as $path) {
                SubmissionMedia::deleteStored((string) $path);
            }

            throw $exception;
        }

        if (($result['ok'] ?? false) !== true) {
            foreach ($storedResources as $path) {
                SubmissionMedia::deleteStored((string) $path);
            }

            return $result;
        }

        if ((int) ($result['id'] ?? 0) > 0) {
            self::notifyPublished((int) $result['id']);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public static function update(int $actorUserId, int $assignmentId, array $input, array $resourceFiles = []): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $storedResources = [];

        try {
            $result = Database::transaction(static function () use ($actorUserId, $assignmentId, $input, $resourceFiles, &$storedResources): array {
                $ctx = self::readContext($actorUserId);

                if ($ctx === null) {
                    return self::failure('forbidden');
                }

                $existing = Database::fetch(
                    'SELECT id, course_id, is_published FROM nv_assignments WHERE id = ? FOR UPDATE',
                    [$assignmentId]
                );

                if ($existing === null) {
                    return self::failure('not_found');
                }

                if (!self::canWriteCourse($ctx, (int) $existing['course_id'])) {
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

                $workspace = self::supportsWorkspace();

                if ($workspace && (int) $values['lesson_id'] > 0) {
                    $lessonOk = (int) Database::scalar(
                        'SELECT COUNT(*) FROM nv_course_lessons WHERE id = ? AND course_id = ?',
                        [(int) $values['lesson_id'], (int) $values['course_id']]
                    );

                    if ($lessonOk !== 1) {
                        return self::validation(['lesson_id' => 'invalid_lesson']);
                    }
                }

                $affected = self::updateAssignmentRow($assignmentId, $values, $workspace);

                if ($affected < 0) {
                    throw new RuntimeException('Assignment update failed.');
                }

                if (self::supportsPhase27()) {
                    Database::execute(
                        'UPDATE nv_assignments SET publish_at = ?, allow_zip = ?, allow_code_lab = ? WHERE id = ?',
                        [$values['publish_at'], $values['allow_zip'], $values['allow_code_lab'], $assignmentId]
                    );

                    if (($values['tasks_provided'] ?? false) === true) {
                        AssignmentPhase27::saveTasks($assignmentId, (array) ($values['tasks'] ?? []));
                    }
                }

                $resourceResult = self::attachResources($assignmentId, $actorUserId, $resourceFiles, $storedResources);

                if (($resourceResult['ok'] ?? false) !== true) {
                    return $resourceResult;
                }

                AdminAudit::record(
                    $actorUserId,
                    AdminAudit::ASSIGNMENT_UPDATE,
                    $assignmentId,
                    ['entity' => 'assignment', 'operation' => 'update', 'entity_id' => $assignmentId]
                );

                return ['ok' => true, 'changed' => true, 'id' => $assignmentId];
            });
        } catch (Throwable $exception) {
            foreach ($storedResources as $path) {
                SubmissionMedia::deleteStored((string) $path);
            }

            throw $exception;
        }

        if (($result['ok'] ?? false) !== true) {
            foreach ($storedResources as $path) {
                SubmissionMedia::deleteStored((string) $path);
            }

            return $result;
        }

        return ['ok' => true, 'changed' => true, 'id' => $assignmentId];
    }

    /** @param array<string, mixed> $values */
    private static function insertAssignment(int $actorUserId, array $values, bool $workspace): int
    {
        if ($workspace) {
            if (self::supportsOptional()) {
                return Database::execute(
                    'INSERT INTO nv_assignments
                        (course_id, lesson_id, title_ar, description_ar, instructions_ar, allowed_types, max_file_mb,
                         max_attempts, allow_resubmission, late_policy, allow_text, allow_files, allow_links,
                         is_optional, max_score, due_at, is_published, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $values['course_id'],
                        $values['lesson_id'],
                        $values['title_ar'],
                        $values['description_ar'],
                        $values['instructions_ar'],
                        $values['allowed_types'],
                        $values['max_file_mb'],
                        $values['max_attempts'],
                        $values['allow_resubmission'],
                        $values['late_policy'],
                        $values['allow_text'],
                        $values['allow_files'],
                        $values['allow_links'],
                        $values['is_optional'],
                        $values['max_score'],
                        $values['due_at'],
                        $values['is_published'],
                        $actorUserId,
                    ]
                );
            }

            return Database::execute(
                'INSERT INTO nv_assignments
                    (course_id, lesson_id, title_ar, description_ar, instructions_ar, allowed_types, max_file_mb,
                     max_attempts, allow_resubmission, late_policy, allow_text, allow_files, allow_links,
                     max_score, due_at, is_published, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $values['course_id'],
                    $values['lesson_id'],
                    $values['title_ar'],
                    $values['description_ar'],
                    $values['instructions_ar'],
                    $values['allowed_types'],
                    $values['max_file_mb'],
                    $values['max_attempts'],
                    $values['allow_resubmission'],
                    $values['late_policy'],
                    $values['allow_text'],
                    $values['allow_files'],
                    $values['allow_links'],
                    $values['max_score'],
                    $values['due_at'],
                    $values['is_published'],
                    $actorUserId,
                ]
            );
        }

        if (self::supportsPolicy()) {
            return Database::execute(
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
        }

        return Database::execute(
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

    /** @param array<string, mixed> $values */
    private static function updateAssignmentRow(int $assignmentId, array $values, bool $workspace): int
    {
        if ($workspace) {
            if (self::supportsOptional()) {
                return Database::execute(
                    'UPDATE nv_assignments
                     SET course_id = ?, lesson_id = ?, title_ar = ?, description_ar = ?, instructions_ar = ?,
                         allowed_types = ?, max_file_mb = ?, max_attempts = ?, allow_resubmission = ?,
                         late_policy = ?, allow_text = ?, allow_files = ?, allow_links = ?, is_optional = ?,
                         max_score = ?, due_at = ?, is_published = ?
                     WHERE id = ?',
                    [
                        $values['course_id'],
                        $values['lesson_id'],
                        $values['title_ar'],
                        $values['description_ar'],
                        $values['instructions_ar'],
                        $values['allowed_types'],
                        $values['max_file_mb'],
                        $values['max_attempts'],
                        $values['allow_resubmission'],
                        $values['late_policy'],
                        $values['allow_text'],
                        $values['allow_files'],
                        $values['allow_links'],
                        $values['is_optional'],
                        $values['max_score'],
                        $values['due_at'],
                        $values['is_published'],
                        $assignmentId,
                    ]
                );
            }

            return Database::execute(
                'UPDATE nv_assignments
                 SET course_id = ?, lesson_id = ?, title_ar = ?, description_ar = ?, instructions_ar = ?,
                     allowed_types = ?, max_file_mb = ?, max_attempts = ?, allow_resubmission = ?,
                     late_policy = ?, allow_text = ?, allow_files = ?, allow_links = ?,
                     max_score = ?, due_at = ?, is_published = ?
                 WHERE id = ?',
                [
                    $values['course_id'],
                    $values['lesson_id'],
                    $values['title_ar'],
                    $values['description_ar'],
                    $values['instructions_ar'],
                    $values['allowed_types'],
                    $values['max_file_mb'],
                    $values['max_attempts'],
                    $values['allow_resubmission'],
                    $values['late_policy'],
                    $values['allow_text'],
                    $values['allow_files'],
                    $values['allow_links'],
                    $values['max_score'],
                    $values['due_at'],
                    $values['is_published'],
                    $assignmentId,
                ]
            );
        }

        if (self::supportsPolicy()) {
            return Database::execute(
                'UPDATE nv_assignments
                 SET course_id = ?, title_ar = ?, instructions_ar = ?, allowed_types = ?,
                     max_file_mb = ?, allow_resubmission = ?, max_score = ?, due_at = ?, is_published = ?
                 WHERE id = ?',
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
                    $assignmentId,
                ]
            );
        }

        return Database::execute(
            'UPDATE nv_assignments
             SET course_id = ?, title_ar = ?, instructions_ar = ?, max_score = ?, due_at = ?, is_published = ?
             WHERE id = ?',
            [
                $values['course_id'],
                $values['title_ar'],
                $values['instructions_ar'],
                $values['max_score'],
                $values['due_at'],
                $values['is_published'],
                $assignmentId,
            ]
        );
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<int, string> $storedPaths
     * @return array<string, mixed>
     */
    private static function attachResources(int $assignmentId, int $userId, array $files, array &$storedPaths): array
    {
        if ($files === []) {
            return ['ok' => true];
        }

        if (!self::supportsWorkspace()) {
            return self::validation(['resources' => 'unavailable']);
        }

        if (count($files) > 8) {
            return self::validation(['resources' => 'too_many']);
        }

        foreach ($files as $file) {
            if (!is_array($file)) {
                continue;
            }

            $stored = SubmissionMedia::storeResource($file, $assignmentId, $userId);

            if (($stored['ok'] ?? false) !== true) {
                return self::validation([
                    'resources' => (string) ($stored['error'] ?? 'upload_failed'),
                ]);
            }

            $info = (array) $stored['file'];
            $storedPaths[] = (string) $info['path'];

            Database::execute(
                'INSERT INTO nv_assignment_resources
                    (assignment_id, original_name, path, mime, size_bytes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $assignmentId,
                    $info['original_name'],
                    $info['path'],
                    $info['mime'],
                    $info['size_bytes'],
                    $userId,
                ]
            );
        }

        return ['ok' => true];
    }

    private static function notifyPublished(int $assignmentId): void
    {
        $assignment = Database::fetch(
            'SELECT a.id, a.course_id, a.title_ar, a.is_published,
                    c.title_ar AS course_title_ar
             FROM nv_assignments a
             INNER JOIN nv_courses c ON c.id = a.course_id
             WHERE a.id = ? LIMIT 1',
            [$assignmentId]
        );

        if ($assignment === null || (int) $assignment['is_published'] !== 1) {
            return;
        }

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

                if (self::supportsWorkspace()) {
                    $resourceRows = Database::fetchAll(
                        'SELECT path FROM nv_assignment_resources WHERE assignment_id = ?',
                        [$assignmentId]
                    );
                    foreach ($resourceRows as $resourceRow) {
                        $paths[] = (string) $resourceRow['path'];
                    }
                }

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
                    c.slug AS course_slug, c.status AS course_status,
                    l.title_ar AS lesson_title_ar
             FROM nv_assignments a
             INNER JOIN nv_courses c ON c.id = a.course_id
             LEFT JOIN nv_course_lessons l ON l.id = a.lesson_id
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

        $workspace = self::supportsWorkspace();

        foreach ($attempts as $index => $attempt) {
            $attempts[$index]['files'] = self::filesForSubmission((int) $attempt['id']);
            $attempts[$index]['student_name'] = trim(
                (string) $attempt['first_name'] . ' ' . (string) $attempt['last_name']
            );
            $attempts[$index]['text_answer'] = $workspace ? (string) ($attempt['text_answer'] ?? '') : '';
            $attempts[$index]['link_url'] = $workspace ? (string) ($attempt['link_url'] ?? '') : '';
            $attempts[$index]['is_late'] = $workspace ? (int) ($attempt['is_late'] ?? 0) : 0;
            $attempts[$index]['workflow_status'] = self::workflowStatusFromAttempt($attempt, $workspace);
            $attempts[$index]['snapshot_files'] = self::snapshotFilesFor((int) ($attempt['snapshot_id'] ?? 0));
            $attempts[$index]['submission_tasks'] = self::submissionTasksFor((int) $attempt['id']);
            $attempts[$index]['feedback_entries'] = self::feedbackForSubmission((int) $attempt['id'], false);
            $attempts[$index]['history'] = self::historyForSubmission((int) $attempt['id']);
            $zipEntries = [];

            if (!empty($attempt['zip_entries_json'])) {
                $decodedZip = json_decode((string) $attempt['zip_entries_json'], true);
                $zipEntries = is_array($decodedZip) ? $decodedZip : [];
            }

            $attempts[$index]['zip_entries'] = $zipEntries;
            $attempts[$index]['source'] = self::supportsPhase27() ? (string) ($attempt['source'] ?? 'upload') : 'upload';
            $attempts[$index]['correction_sent_at'] = null;

            foreach ($attempts[$index]['feedback_entries'] as $entry) {
                if (!empty($entry['is_visible']) && !empty($entry['sent_at'])) {
                    $attempts[$index]['correction_sent_at'] = (string) $entry['sent_at'];
                    break;
                }
            }
        }

        return [
            'ok'         => true,
            'assignment' => self::assignmentOutput($row),
            'attempts'   => $attempts,
            'resources'  => self::resourcesForAssignment($assignmentId),
            'exemptions' => self::supportsExemptions()
                ? self::exemptionRowsForAssignment($assignmentId)
                : [],
            'supported'  => true,
            'workspace'  => $workspace,
            'optionalSupported' => self::supportsOptional(),
            'exemptionsSupported' => self::supportsExemptions(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function exemptionRowsForAssignment(int $assignmentId): array
    {
        $rows = Database::fetchAll(
            'SELECT e.id, e.assignment_id, e.user_id, e.reason, e.created_at,
                    u.first_name, u.last_name, u.email
             FROM nv_assignment_exemptions e
             INNER JOIN nv_users u ON u.id = e.user_id
             WHERE e.assignment_id = ?
             ORDER BY e.created_at DESC, e.id DESC',
            [$assignmentId]
        );

        return array_map(static fn (array $row): array => [
            'id'          => (int) $row['id'],
            'assignment_id' => (int) $row['assignment_id'],
            'user_id'     => (int) $row['user_id'],
            'student_name' => trim((string) $row['first_name'] . ' ' . (string) $row['last_name']),
            'email'       => (string) $row['email'],
            'reason'      => (string) ($row['reason'] ?? ''),
            'created_at'  => (string) ($row['created_at'] ?? ''),
        ], $rows);
    }

    /** @return array<string, mixed> */
    public static function exemptionsForAssignment(int $actorUserId, int $assignmentId): array
    {
        $ctx = self::readContext($actorUserId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $row = Database::fetch('SELECT id, course_id FROM nv_assignments WHERE id = ?', [$assignmentId]);

        if ($row === null) {
            return self::failure('not_found');
        }

        if (!self::canReadCourse($ctx, (int) $row['course_id'])) {
            return self::failure('forbidden');
        }

        if (!self::supportsExemptions()) {
            return self::failure('unavailable');
        }

        return ['ok' => true, 'items' => self::exemptionRowsForAssignment($assignmentId)];
    }

    /** @return array<string, mixed> */
    public static function addExemption(
        int $actorUserId,
        int $assignmentId,
        string $studentEmail,
        string $reason = ''
    ): array {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $email = strtolower(trim($studentEmail));
        $reason = trim($reason);

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 191) {
            return self::validation(['email' => 'invalid_email']);
        }

        if (mb_strlen($reason) > 255) {
            return self::validation(['reason' => 'too_long']);
        }

        $result = Database::transaction(static function () use ($actorUserId, $assignmentId, $email, $reason): array {
            $ctx = self::readContext($actorUserId);

            if ($ctx === null) {
                return self::failure('forbidden');
            }

            $assignment = Database::fetch(
                'SELECT id, course_id FROM nv_assignments WHERE id = ? FOR UPDATE',
                [$assignmentId]
            );

            if ($assignment === null) {
                return self::failure('not_found');
            }

            $courseId = (int) $assignment['course_id'];

            if (!self::canWriteCourse($ctx, $courseId)) {
                return self::failure('forbidden');
            }

            if (!self::supportsExemptions()) {
                return self::failure('unavailable');
            }

            $student = Database::fetch(
                'SELECT u.id
                 FROM nv_users u
                 INNER JOIN nv_roles r ON r.id = u.role_id
                 WHERE LOWER(u.email) = ? AND r.name = ? AND u.status = ?
                 LIMIT 1',
                [$email, 'student', 'active']
            );

            if ($student === null) {
                return self::validation(['email' => 'student_not_found']);
            }

            $userId = (int) $student['id'];

            $enrolled = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
                [$userId, $courseId]
            );

            if ($enrolled !== 1) {
                return self::validation(['email' => 'not_enrolled']);
            }

            $exists = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_assignment_exemptions WHERE assignment_id = ? AND user_id = ?',
                [$assignmentId, $userId]
            );

            if ($exists > 0) {
                return self::validation(['email' => 'already_exempt']);
            }

            Database::execute(
                'INSERT INTO nv_assignment_exemptions (assignment_id, user_id, reason, created_by, created_at)
                 VALUES (?, ?, ?, ?, NOW())',
                [$assignmentId, $userId, $reason === '' ? null : $reason, $actorUserId]
            );

            $id = Database::lastInsertId();

            AdminAudit::record(
                $actorUserId,
                AdminAudit::ASSIGNMENT_UPDATE,
                $assignmentId,
                ['entity' => 'assignment', 'operation' => 'update', 'entity_id' => $assignmentId]
            );

            return ['ok' => true, 'changed' => true, 'id' => $id, 'user_id' => $userId];
        });

        return $result;
    }

    /** @return array<string, mixed> */
    public static function removeExemption(int $actorUserId, int $assignmentId, int $exemptionId): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0 || $exemptionId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        return Database::transaction(static function () use ($actorUserId, $assignmentId, $exemptionId): array {
            $ctx = self::readContext($actorUserId);

            if ($ctx === null) {
                return self::failure('forbidden');
            }

            $assignment = Database::fetch(
                'SELECT id, course_id FROM nv_assignments WHERE id = ? FOR UPDATE',
                [$assignmentId]
            );

            if ($assignment === null) {
                return self::failure('not_found');
            }

            $courseId = (int) $assignment['course_id'];

            if (!self::canWriteCourse($ctx, $courseId)) {
                return self::failure('forbidden');
            }

            if (!self::supportsExemptions()) {
                return self::failure('unavailable');
            }

            $existing = Database::fetch(
                'SELECT id FROM nv_assignment_exemptions WHERE id = ? AND assignment_id = ? FOR UPDATE',
                [$exemptionId, $assignmentId]
            );

            if ($existing === null) {
                return self::failure('not_found');
            }

            Database::execute(
                'DELETE FROM nv_assignment_exemptions WHERE id = ? AND assignment_id = ?',
                [$exemptionId, $assignmentId]
            );

            AdminAudit::record(
                $actorUserId,
                AdminAudit::ASSIGNMENT_UPDATE,
                $assignmentId,
                ['entity' => 'assignment', 'operation' => 'update', 'entity_id' => $assignmentId]
            );

            return ['ok' => true, 'changed' => true];
        });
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

            if (self::supportsPhase27()) {
                Database::execute(
                    'INSERT INTO nv_assignment_grade_history
                        (submission_id, actor_id, action, score, feedback)
                     VALUES (?, ?, ?, ?, ?)',
                    [$submissionId, $actorUserId, 'grade', $score, $feedback === '' ? null : $feedback]
                );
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
                   ' . (self::supportsPhase27() ? 'AND (a.publish_at IS NULL OR a.publish_at <= NOW())' : '') . '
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

        $publishFilter = self::supportsPhase27()
            ? ' AND (a.publish_at IS NULL OR a.publish_at <= NOW())'
            : '';
        $rows = Database::fetchAll(
            'SELECT a.*, c.title_ar AS course_title_ar,
                    c.slug AS course_slug, l.title_ar AS lesson_title_ar
             FROM nv_assignments a
             INNER JOIN nv_courses c ON c.id = a.course_id
             LEFT JOIN nv_course_lessons l ON l.id = a.lesson_id
             INNER JOIN nv_course_enrollments e
                 ON e.course_id = a.course_id AND e.user_id = ? AND e.status IN (?, ?)
             WHERE a.is_published = 1' . $publishFilter . ' AND c.status = ?
             ORDER BY (a.due_at IS NULL) ASC, a.due_at ASC, a.id DESC',
            [$userId, 'active', 'completed', 'published']
        );

        return [
            'ok'        => true,
            'supported' => true,
            'items'     => self::buildStudentItems($rows, $userId),
        ];
    }

    /**
     * Assignment block data for one course the student is enrolled in.
     * Never returns assignments from any other course.
     *
     * @return array<string, mixed>
     */
    public static function forCourseStudent(int $userId, int $courseId): array
    {
        $empty = [
            'ok'               => true,
            'supported'        => true,
            'enrolled'         => false,
            'items'            => [],
            'incomplete_count' => 0,
            'total_count'      => 0,
        ];
        if ($userId <= 0 || $courseId <= 0) {
            return $empty;
        }

        if (!self::available()) {
            $empty['supported'] = false;
            return $empty;
        }

        try {
            $course = Database::fetch(
                'SELECT id, status FROM nv_courses WHERE id = ? LIMIT 1',
                [$courseId]
            );

            if ($course === null || (string) $course['status'] !== 'published') {
                return $empty;
            }

            $enrolled = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_enrollments
                 WHERE user_id = ? AND course_id = ? AND status IN (?, ?)',
                [$userId, $courseId, 'active', 'completed']
            ) > 0;

            if (!$enrolled) {
                return $empty;
            }

            $publishFilter = self::supportsPhase27()
                ? ' AND (a.publish_at IS NULL OR a.publish_at <= NOW())'
                : '';
            $rows = Database::fetchAll(
                'SELECT a.*, c.title_ar AS course_title_ar, c.slug AS course_slug,
                        l.title_ar AS lesson_title_ar
                 FROM nv_assignments a
                 INNER JOIN nv_courses c ON c.id = a.course_id
                 LEFT JOIN nv_course_lessons l ON l.id = a.lesson_id
                 WHERE a.course_id = ? AND a.is_published = 1' . $publishFilter . ' AND c.status = ?
                 ORDER BY (a.due_at IS NULL) ASC, a.due_at ASC, a.id ASC',
                [$courseId, 'published']
            );
        } catch (Throwable $exception) {
            return ['ok' => true, 'supported' => true, 'enrolled' => false, 'items' => [], 'incomplete_count' => 0];
        }

        $items = self::buildStudentItems($rows, $userId);
        $incomplete = 0;

        foreach ($items as $item) {
            if (in_array($item['workflow_status'], ['not_started', 'in_progress', 'resubmission_requested'], true)) {
                $incomplete++;
            }
        }

        return [
            'ok'               => true,
            'supported'        => true,
            'enrolled'         => true,
            'items'            => $items,
            'incomplete_count' => $incomplete,
            'total_count'      => count($items),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function buildStudentItems(array $rows, int $userId): array
    {
        $now = time();
        $workspace = self::supportsWorkspace();
        $items = [];

        foreach ($rows as $row) {
            $assignmentId = (int) $row['id'];

            $phase27 = self::supportsPhase27();

            if ($workspace && $phase27) {
                $attempts = Database::fetchAll(
                    'SELECT id, attempt_no, status, score, feedback, submitted_at, graded_at,
                            text_answer, link_url, is_late, snapshot_id, source, zip_entries_json
                     FROM nv_assignment_submissions
                     WHERE assignment_id = ? AND user_id = ?
                     ORDER BY attempt_no ASC',
                    [$assignmentId, $userId]
                );
            } elseif ($workspace) {
                $attempts = Database::fetchAll(
                    'SELECT id, attempt_no, status, score, feedback, submitted_at, graded_at,
                            text_answer, link_url, is_late
                     FROM nv_assignment_submissions
                     WHERE assignment_id = ? AND user_id = ?
                     ORDER BY attempt_no ASC',
                    [$assignmentId, $userId]
                );
            } else {
                $attempts = Database::fetchAll(
                    'SELECT id, attempt_no, status, score, feedback, submitted_at, graded_at
                     FROM nv_assignment_submissions
                     WHERE assignment_id = ? AND user_id = ?
                     ORDER BY attempt_no ASC',
                    [$assignmentId, $userId]
                );
            }

            $best = null;
            $bestAttempt = null;

            foreach ($attempts as $index => $attempt) {
                $attempts[$index]['files'] = self::filesForSubmission((int) $attempt['id']);
                $attempts[$index]['text_answer'] = $workspace ? (string) ($attempt['text_answer'] ?? '') : '';
                $attempts[$index]['link_url'] = $workspace ? (string) ($attempt['link_url'] ?? '') : '';
                $attempts[$index]['is_late'] = $workspace ? (int) ($attempt['is_late'] ?? 0) : 0;
                $attempts[$index]['workflow_status'] = self::workflowStatusFromAttempt($attempt, $workspace);

                if ($phase27) {
                    $attempts[$index]['source'] = (string) ($attempt['source'] ?? 'upload');
                    $attempts[$index]['snapshot_files'] = self::snapshotFilesFor((int) ($attempt['snapshot_id'] ?? 0), false);
                    $attempts[$index]['correction_entries'] = self::feedbackForSubmission((int) $attempt['id'], true);
                    $attempts[$index]['correction_sent_at'] = null;
                    $attempts[$index]['submission_tasks'] = self::submissionTasksFor((int) $attempt['id']);
                    $attempts[$index]['zip_entries'] = [];

                    if (!empty($attempt['zip_entries_json'])) {
                        $decodedZip = json_decode((string) $attempt['zip_entries_json'], true);
                        $attempts[$index]['zip_entries'] = is_array($decodedZip) ? $decodedZip : [];
                    }

                    foreach ($attempts[$index]['correction_entries'] as $entry) {
                        if (!empty($entry['sent_at'])) {
                            $attempts[$index]['correction_sent_at'] = (string) $entry['sent_at'];
                            break;
                        }
                    }
                }

                if ($attempt['score'] !== null
                    && ($best === null || (float) $attempt['score'] > $best)
                ) {
                    $best = (float) $attempt['score'];
                    $bestAttempt = $attempt;
                }
            }

            $due = $row['due_at'] === null ? null : strtotime((string) $row['due_at']);
            $hasDue = $due !== null && $due !== false;
            $open = !$hasDue || $now <= (int) $due;
            $policy = self::rowPolicy($row);
            $assignment = self::assignmentOutput($row);
            $assignment['attempts'] = $attempts;
            $assignment['best_score'] = $best;
            $assignment['best_feedback'] = $bestAttempt === null ? null : $bestAttempt['feedback'];
            $assignment['attempt_count'] = count($attempts);
            $latest = $attempts === [] ? null : $attempts[count($attempts) - 1];
            $lastStatus = $latest === null ? null : (string) $latest['status'];
            $resubmissionOpen = $policy['allow_resubmission']
                || $lastStatus === 'resubmission_requested';
            $deadlineOk = $open || $policy['late_policy'] === 'allow';
            $assignment['can_submit'] = $deadlineOk
                && count($attempts) < $policy['max_attempts']
                && (count($attempts) === 0 || $resubmissionOpen);
            $assignment['is_open'] = $open;
            $assignment['is_overdue'] = !$open;
            $assignment['remaining_seconds'] = $hasDue ? max(0, (int) $due - $now) : null;
            $assignment['accepts_late'] = $policy['late_policy'] === 'allow';
            $assignment['resubmission_open'] = $resubmissionOpen;
            $assignment['workflow_status'] = $latest === null
                ? 'not_started'
                : (string) $latest['workflow_status'];
            $assignment['latest_submission'] = $latest;
            $assignment['can_delete_latest'] = $workspace
                && $latest !== null
                && $lastStatus !== 'graded'
                && ($policy['allow_resubmission'] || $lastStatus === 'resubmission_requested');
            $assignment['attachments'] = $workspace ? self::resourcesForAssignment($assignmentId) : [];
            $taskList = $phase27 ? AssignmentPhase27::tasksForAssignment($assignmentId) : [];
            $assignment['tasks'] = $taskList;
            $assignment['tasks_count'] = count($taskList);
            $assignment['correction'] = null;

            if ($phase27) {
                foreach (array_reverse($attempts) as $attemptForCorrection) {
                    if (($attemptForCorrection['correction_entries'] ?? []) !== []) {
                        $assignment['correction'] = [
                            'attempt_no'       => (int) $attemptForCorrection['attempt_no'],
                            'submission_id'    => (int) $attemptForCorrection['id'],
                            'score'            => $attemptForCorrection['score'],
                            'sent_at'          => $attemptForCorrection['correction_sent_at'],
                            'entries'          => $attemptForCorrection['correction_entries'],
                            'submission_tasks' => $attemptForCorrection['submission_tasks'],
                        ];
                        break;
                    }
                }
            }

            $items[] = $assignment;
        }

        return $items;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function submit(int $userId, int $assignmentId, array $files, array $payload = []): array
    {
        self::assertNoActiveTransaction();

        if ($userId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $workspace = self::supportsWorkspace();
        $rawText = $payload['text_answer'] ?? '';
        $rawLink = $payload['link_url'] ?? '';
        $text = is_scalar($rawText) ? trim((string) $rawText) : '';
        $link = is_scalar($rawLink) ? trim((string) $rawLink) : '';

        if (!$workspace && $files === []) {
            return self::validation(['files' => 'required']);
        }

        $phase27 = self::supportsPhase27();

        if ($files !== [] && count($files) > self::MAX_FILES) {
            return self::validation(['files' => 'too_many']);
        }

        if ($workspace) {
            if ($text !== '' && mb_strlen($text) > self::MAX_TEXT) {
                return self::validation(['text_answer' => 'too_long']);
            }
            if ($link !== '') {
                if (mb_strlen($link) > self::MAX_LINK) {
                    return self::validation(['link_url' => 'too_long']);
                }
                $validLink = filter_var($link, FILTER_VALIDATE_URL) !== false
                    && preg_match('#^https?://#i', $link) === 1;
                if (!$validLink) {
                    return self::validation(['link_url' => 'invalid_link']);
                }
            }
            if ($files === [] && $text === '' && $link === '') {
                return self::validation(['files' => 'required']);
            }
        }

        $stored = [];
        $cleanupPaths = [];

        try {
            $result = Database::transaction(static function () use (
                $userId,
                $assignmentId,
                $files,
                $text,
                $link,
                $workspace,
                $phase27,
                &$stored,
                &$cleanupPaths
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
                     WHERE user_id = ? AND course_id = ? AND status IN (?, ?)',
                    [$userId, (int) $assignment['course_id'], 'active', 'completed']
                ) === 1;

                if (!$enrolled) {
                    return self::failure('forbidden');
                }

                if ((int) $assignment['is_published'] !== 1
                    || (string) $assignment['course_status'] !== 'published'
                    || ($phase27 && !empty($assignment['publish_at']) && strtotime((string) $assignment['publish_at']) > time())
                ) {
                    return self::failure('not_found');
                }

                $policy = self::rowPolicy($assignment);

                if ($workspace) {
                    if ($text !== '' && !$policy['allow_text']) {
                        return self::validation(['text_answer' => 'not_allowed']);
                    }
                    if ($link !== '' && !$policy['allow_links']) {
                        return self::validation(['link_url' => 'not_allowed']);
                    }
                    if ($files !== [] && !$policy['allow_files']) {
                        return self::validation(['files' => 'not_allowed']);
                    }
                    if ($text === '' && $link === '' && $files === []) {
                        return self::validation(['files' => 'required']);
                    }
                }

                $zipEntries = null;

                if ($phase27 && $files !== []) {
                    $zipPolicyAllowed = (bool) ($policy['allow_zip'] ?? true);
                    $allowedZipTypes = (array) ($policy['allowed_types'] ?? []);

                    foreach ($files as $incoming) {
                        $incomingName = is_scalar($incoming['name'] ?? null) ? (string) $incoming['name'] : '';

                        if (strtolower(pathinfo($incomingName, PATHINFO_EXTENSION)) !== 'zip') {
                            continue;
                        }

                        if (!$zipPolicyAllowed) {
                            return self::validation(['files' => 'zip_not_allowed']);
                        }

                        if ($allowedZipTypes !== [] && !in_array('zip', $allowedZipTypes, true)) {
                            return self::validation(['files' => 'invalid_type']);
                        }

                        $checkedZip = AssignmentPhase27::validateZipFile($incoming);

                        if (($checkedZip['ok'] ?? false) !== true) {
                            return self::validation(['files' => (string) ($checkedZip['error'] ?? 'invalid_zip')]);
                        }

                        if ($zipEntries === null) {
                            $zipEntries = (array) ($checkedZip['entries'] ?? []);
                        }
                    }
                }

                $isLate = false;

                if ($assignment['due_at'] !== null
                    && strtotime((string) $assignment['due_at']) !== false
                    && time() > strtotime((string) $assignment['due_at'])
                ) {
                    if ($workspace && $policy['late_policy'] === 'allow') {
                        $isLate = true;
                    } else {
                        return self::validation(['files' => 'closed']);
                    }
                }

                $attempts = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_assignment_submissions
                     WHERE assignment_id = ? AND user_id = ?',
                    [$assignmentId, $userId]
                );

                $lastStatus = null;
                if ($attempts >= 1) {
                    $lastStatus = Database::fetch(
                        'SELECT status FROM nv_assignment_submissions
                         WHERE assignment_id = ? AND user_id = ?
                         ORDER BY attempt_no DESC, id DESC LIMIT 1',
                        [$assignmentId, $userId]
                    );
                }
                $resubmissionRequested = $lastStatus !== null && (string) $lastStatus['status'] === 'resubmission_requested';

                if ($attempts >= $policy['max_attempts'] && !$resubmissionRequested) {
                    return self::validation(['files' => 'too_many_attempts']);
                }

                if ($attempts >= 1 && !$policy['allow_resubmission'] && !$resubmissionRequested) {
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
                    $cleanupPaths[] = (string) $storedFile['file']['path'];
                }

                $attemptNo = $attempts + 1;

                if ($workspace) {
                    $affected = Database::execute(
                        'INSERT INTO nv_assignment_submissions
                            (assignment_id, user_id, attempt_no, text_answer, link_url,
                             status, is_late, submitted_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
                        [
                            $assignmentId,
                            $userId,
                            $attemptNo,
                            $text === '' ? null : $text,
                            $link === '' ? null : $link,
                            'submitted',
                            $isLate ? 1 : 0,
                        ]
                    );
                } else {
                    $affected = Database::execute(
                        'INSERT INTO nv_assignment_submissions
                            (assignment_id, user_id, attempt_no, status, submitted_at)
                         VALUES (?, ?, ?, ?, NOW())',
                        [$assignmentId, $userId, $attemptNo, 'submitted']
                    );
                }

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

                if ($phase27) {
                    Database::execute(
                        "UPDATE nv_assignment_submissions
                         SET source = 'upload', zip_entries_json = ?
                         WHERE id = ?",
                        [
                            $zipEntries === null
                                ? null
                                : (json_encode($zipEntries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null),
                            $submissionId,
                        ]
                    );

                    self::createSubmissionTaskRows($submissionId, $assignmentId);
                }

                return ['ok' => true, 'changed' => true, 'id' => $submissionId];
            });
        } catch (Throwable $exception) {
            foreach ($cleanupPaths as $path) {
                SubmissionMedia::deleteStored((string) $path);
            }

            throw $exception;
        }

        if (($result['ok'] ?? false) !== true) {
            foreach ($cleanupPaths as $path) {
                SubmissionMedia::deleteStored((string) $path);
            }

            return $result;
        }

        return ['ok' => true, 'changed' => true, 'id' => (int) $result['id']];
    }

    /**
     * Student removes their latest ungraded attempt when policy allows.
     *
     * @return array<string, mixed>
     */
    public static function deleteSubmission(int $userId, int $submissionId): array
    {
        self::assertNoActiveTransaction();

        if ($userId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available() || !self::supportsWorkspace()) {
            return self::failure('unavailable');
        }

        $paths = [];

        $result = Database::transaction(static function () use ($userId, $submissionId, &$paths): array {
            $submission = Database::fetch(
                'SELECT s.id, s.assignment_id, s.user_id, s.attempt_no, s.status,
                        a.allow_resubmission, a.course_id
                 FROM nv_assignment_submissions s
                 INNER JOIN nv_assignments a ON a.id = s.assignment_id
                 WHERE s.id = ? FOR UPDATE',
                [$submissionId]
            );

            if ($submission === null) {
                return self::failure('not_found');
            }

            if ((int) $submission['user_id'] !== $userId) {
                return self::failure('forbidden');
            }

            $latestNo = (int) Database::scalar(
                'SELECT MAX(attempt_no) FROM nv_assignment_submissions
                 WHERE assignment_id = ? AND user_id = ?',
                [(int) $submission['assignment_id'], $userId]
            );

            if ((int) $submission['attempt_no'] !== $latestNo) {
                return self::validation(['submission' => 'not_latest']);
            }

            $status = (string) $submission['status'];

            if ($status === 'graded') {
                return self::validation(['submission' => 'graded_locked']);
            }

            if ((int) $submission['allow_resubmission'] !== 1 && $status !== 'resubmission_requested') {
                return self::validation(['submission' => 'locked']);
            }

            $rows = Database::fetchAll(
                'SELECT path FROM nv_assignment_files WHERE submission_id = ?',
                [$submissionId]
            );
            $paths = array_map(static fn (array $row): string => (string) $row['path'], $rows);

            Database::execute('DELETE FROM nv_assignment_submissions WHERE id = ?', [$submissionId]);

            return ['ok' => true, 'changed' => true];
        });

        if (($result['ok'] ?? false) === true) {
            foreach ($paths as $path) {
                SubmissionMedia::deleteStored($path);
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public static function markUnderReview(int $actorUserId, int $submissionId): array
    {
        self::assertNoActiveTransaction();

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $result = Database::transaction(static function () use ($actorUserId, $submissionId): array {
            $ctx = self::readContext($actorUserId);

            if ($ctx === null) {
                return self::failure('forbidden');
            }

            $submission = Database::fetch(
                'SELECT s.id, s.assignment_id, s.status, a.course_id
                 FROM nv_assignment_submissions s
                 INNER JOIN nv_assignments a ON a.id = s.assignment_id
                 WHERE s.id = ? FOR UPDATE',
                [$submissionId]
            );

            if ($submission === null) {
                return self::failure('not_found');
            }

            if (!self::canWriteCourse($ctx, (int) $submission['course_id'])) {
                return self::failure('forbidden');
            }

            $status = (string) $submission['status'];

            if (!in_array($status, ['submitted', 'under_review'], true)) {
                return self::validation(['status' => 'invalid_transition']);
            }

            if ($status !== 'under_review') {
                Database::execute(
                    'UPDATE nv_assignment_submissions SET status = ? WHERE id = ?',
                    ['under_review', $submissionId]
                );
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::ASSIGNMENT_UPDATE,
                (int) $submission['assignment_id'],
                ['entity' => 'assignment', 'operation' => 'under_review', 'entity_id' => $submissionId]
            );

            return ['ok' => true, 'changed' => true];
        });

        return $result;
    }

    /** @return array<string, mixed> */
    public static function requestResubmission(int $actorUserId, int $submissionId, string $feedback): array
    {
        self::assertNoActiveTransaction();

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $feedback = trim($feedback);

        if (mb_strlen($feedback) > self::MAX_FEEDBACK) {
            return self::validation(['feedback' => 'too_long']);
        }

        $target = null;

        $result = Database::transaction(static function () use ($actorUserId, $submissionId, $feedback, &$target): array {
            $ctx = self::readContext($actorUserId);

            if ($ctx === null) {
                return self::failure('forbidden');
            }

            $submission = Database::fetch(
                'SELECT s.id, s.user_id, s.assignment_id, s.status, a.course_id, a.title_ar,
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

            if ((string) $submission['status'] === 'graded') {
                return self::validation(['status' => 'invalid_transition']);
            }

            Database::execute(
                "UPDATE nv_assignment_submissions
                 SET status = 'resubmission_requested', score = NULL, feedback = ?,
                     graded_by = ?, graded_at = NOW()
                 WHERE id = ?",
                [$feedback === '' ? null : $feedback, $actorUserId, $submissionId]
            );

            AdminAudit::record(
                $actorUserId,
                AdminAudit::ASSIGNMENT_UPDATE,
                (int) $submission['assignment_id'],
                ['entity' => 'assignment', 'operation' => 'request_resubmission', 'entity_id' => $submissionId]
            );

            $target = [
                'user_id'       => (int) $submission['user_id'],
                'assignment_id' => (int) $submission['assignment_id'],
                'title_ar'      => (string) $submission['title_ar'],
                'course_ar'     => (string) $submission['course_title_ar'],
                'feedback'      => $feedback,
            ];

            return ['ok' => true, 'changed' => true];
        });

        if (($result['ok'] ?? false) === true && is_array($target)) {
            try {
                Notifications::notify(
                    (int) $target['user_id'],
                    'assignment',
                    'student.notifications.resubmission_title',
                    ['assignment' => (string) $target['title_ar']],
                    'student.notifications.resubmission_body',
                    [
                        'assignment' => (string) $target['title_ar'],
                        'course'     => (string) $target['course_ar'],
                    ],
                    url('student/assignments') . '#assignment-' . (int) $target['assignment_id'],
                    'assignment.resubmission.' . $submissionId . '.' . md5((string) $target['feedback'])
                );
            } catch (Throwable $exception) {
                // Notification failures must not roll back a saved review action.
            }
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function resourcesForAssignment(int $assignmentId): array
    {
        if ($assignmentId <= 0 || !self::supportsWorkspace()) {
            return [];
        }

        try {
            $rows = Database::fetchAll(
                'SELECT id, original_name, mime, size_bytes, created_at
                 FROM nv_assignment_resources
                 WHERE assignment_id = ? ORDER BY id ASC',
                [$assignmentId]
            );
        } catch (Throwable $exception) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'id'            => (int) $row['id'],
            'original_name' => (string) $row['original_name'],
            'mime'          => (string) $row['mime'],
            'size_bytes'    => (int) $row['size_bytes'],
            'created_at'    => (string) ($row['created_at'] ?? ''),
            'url'           => url('assignments/' . $assignmentId . '/resources/' . (int) $row['id']),
        ], $rows);
    }

    /**
     * @return array{path: string, mime: string, name: string}|null
     */
    public static function resourceForServing(int $actorUserId, int $assignmentId, int $resourceId): ?array
    {
        if ($actorUserId <= 0 || $assignmentId <= 0 || $resourceId <= 0 || !self::supportsWorkspace()) {
            return null;
        }

        $row = Database::fetch(
            'SELECT r.path, r.mime, r.original_name, a.course_id, a.is_published, c.status AS course_status
             FROM nv_assignment_resources r
             INNER JOIN nv_assignments a ON a.id = r.assignment_id
             INNER JOIN nv_courses c ON c.id = a.course_id
             WHERE r.id = ? AND r.assignment_id = ?',
            [$resourceId, $assignmentId]
        );

        if ($row === null) {
            return null;
        }

        $allowed = false;
        $ctx = self::readContext($actorUserId);

        if ($ctx !== null && self::canReadCourse($ctx, (int) $row['course_id'])) {
            $allowed = true;
        } elseif ((int) $row['is_published'] === 1 && (string) $row['course_status'] === 'published') {
            try {
                $allowed = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_course_enrollments
                     WHERE user_id = ? AND course_id = ? AND status IN (?, ?)',
                    [$actorUserId, (int) $row['course_id'], 'active', 'completed']
                ) > 0;
            } catch (Throwable $exception) {
                $allowed = false;
            }
        }

        if (!$allowed) {
            return null;
        }

        $absolute = SubmissionMedia::absolutePath((string) $row['path']);

        return $absolute === null ? null : [
            'path' => $absolute,
            'mime' => (string) $row['mime'],
            'name' => (string) $row['original_name'],
        ];
    }

    /** @return array<string, mixed> */
    public static function deleteResource(int $actorUserId, int $assignmentId, int $resourceId): array
    {
        self::assertNoActiveTransaction();

        if (!self::available() || !self::supportsWorkspace()) {
            return self::failure('unavailable');
        }

        $path = null;

        $result = Database::transaction(static function () use ($actorUserId, $assignmentId, $resourceId, &$path): array {
            $ctx = self::readContext($actorUserId);

            if ($ctx === null) {
                return self::failure('forbidden');
            }

            $row = Database::fetch(
                'SELECT r.id, r.path, a.course_id
                 FROM nv_assignment_resources r
                 INNER JOIN nv_assignments a ON a.id = r.assignment_id
                 WHERE r.id = ? AND r.assignment_id = ? FOR UPDATE',
                [$resourceId, $assignmentId]
            );

            if ($row === null) {
                return self::failure('not_found');
            }

            if (!self::canWriteCourse($ctx, (int) $row['course_id'])) {
                return self::failure('forbidden');
            }

            $path = (string) $row['path'];
            Database::execute('DELETE FROM nv_assignment_resources WHERE id = ?', [$resourceId]);

            AdminAudit::record(
                $actorUserId,
                AdminAudit::ASSIGNMENT_UPDATE,
                $assignmentId,
                ['entity' => 'assignment', 'operation' => 'delete_resource', 'entity_id' => $resourceId]
            );

            return ['ok' => true, 'changed' => true];
        });

        if (($result['ok'] ?? false) === true && is_string($path) && $path !== '') {
            SubmissionMedia::deleteStored($path);
        }

        return $result;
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

    public static function supportsPhase27(): bool
    {
        return AssignmentPhase27::supports();
    }

    /** @param array<string, mixed> $row */
    public static function formatAssignmentRow(array $row): array
    {
        return self::assignmentOutput($row);
    }

    /** @param array<string, mixed> $row */
    public static function policyForRow(array $row): array
    {
        return self::rowPolicy($row);
    }

    /** @param array<string, mixed> $ctx */
    public static function contextCanWriteCourse(array $ctx, int $courseId): bool
    {
        return self::canWriteCourse($ctx, $courseId);
    }

    /** @param mixed $value */
    public static function normalizeScoreInput($value, float $max): float|false
    {
        return self::normalizeScore($value, $max);
    }

    /** @return array<int, array<string, mixed>> */
    public static function taskRowsForAssignmentId(int $assignmentId): array
    {
        if (!self::supportsPhase27()) {
            return [];
        }

        return Database::fetchAll(
            'SELECT id, title_ar, description_ar, required_files, notes_ar, max_score, sort_order
             FROM nv_assignment_tasks WHERE assignment_id = ? ORDER BY sort_order, id',
            [$assignmentId]
        );
    }

    /** @return array<int, array<string, mixed>> */
    public static function snapshotFilesFor(int $snapshotId, bool $withContent = true): array
    {
        if ($snapshotId <= 0 || !self::supportsPhase27()) {
            return [];
        }

        $json = Database::scalar('SELECT files_json FROM nv_assignment_snapshots WHERE id = ?', [$snapshotId]);

        if (!is_string($json) || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        if (!is_array($decoded)) {
            return [];
        }

        if (!$withContent) {
            return array_map(static function ($file): array {
                if (!is_array($file)) {
                    return [];
                }
                unset($file['content']);
                return $file;
            }, $decoded);
        }

        return $decoded;
    }

    /** @return array<int, array<string, mixed>> */
    public static function submissionTasksFor(int $submissionId): array
    {
        if ($submissionId <= 0 || !self::supportsPhase27()) {
            return [];
        }

        $rows = Database::fetchAll(
            'SELECT st.id, st.submission_id, st.task_id, st.task_title, st.max_score, st.score,
                    st.feedback, st.files_json, st.status,
                    t.sort_order, t.description_ar, t.required_files, t.notes_ar
             FROM nv_assignment_submission_tasks st
             LEFT JOIN nv_assignment_tasks t ON t.id = st.task_id
             WHERE st.submission_id = ?
             ORDER BY COALESCE(t.sort_order, 999999) ASC, st.id ASC',
            [$submissionId]
        );

        return array_map(static function (array $row): array {
            $files = [];

            if (!empty($row['files_json'])) {
                $decoded = json_decode((string) $row['files_json'], true);
                $files = is_array($decoded) ? $decoded : [];
            }

            return [
                'id'               => (int) $row['id'],
                'task_id'          => $row['task_id'] === null ? null : (int) $row['task_id'],
                'task_title'       => (string) $row['task_title'],
                'description_ar'   => (string) ($row['description_ar'] ?? ''),
                'description_html' => AssignmentPhase27::renderRich((string) ($row['description_ar'] ?? '')),
                'required_files'   => (string) ($row['required_files'] ?? ''),
                'notes_html'       => AssignmentPhase27::renderRich((string) ($row['notes_ar'] ?? '')),
                'max_score'        => $row['max_score'] === null ? null : (float) $row['max_score'],
                'score'            => $row['score'] === null ? null : (float) $row['score'],
                'feedback'         => (string) ($row['feedback'] ?? ''),
                'files'            => $files,
                'status'           => (string) ($row['status'] ?? 'pending'),
            ];
        }, $rows);
    }

    /** @return array<int, array<string, mixed>> */
    public static function feedbackForSubmission(int $submissionId, bool $visibleOnly = false): array
    {
        if ($submissionId <= 0 || !self::supportsPhase27()) {
            return [];
        }

        $where = $visibleOnly ? ' AND f.is_visible = 1 AND f.sent_at IS NOT NULL' : '';
        $rows = Database::fetchAll(
            'SELECT f.id, f.submission_id, f.kind, f.task_id, f.body, f.is_visible, f.sent_at,
                    f.created_at, t.title_ar AS task_title
             FROM nv_assignment_feedback f
             LEFT JOIN nv_assignment_tasks t ON t.id = f.task_id
             WHERE f.submission_id = ?' . $where . '
             ORDER BY f.id ASC',
            [$submissionId]
        );

        return array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'kind'       => (string) $row['kind'],
            'task_id'    => $row['task_id'] === null ? null : (int) $row['task_id'],
            'task_title' => (string) ($row['task_title'] ?? ''),
            'body'       => (string) $row['body'],
            'is_visible' => (int) $row['is_visible'],
            'sent_at'    => $row['sent_at'] === null ? null : (string) $row['sent_at'],
            'created_at' => (string) ($row['created_at'] ?? ''),
        ], $rows);
    }

    /** @return array<int, array<string, mixed>> */
    public static function historyForSubmission(int $submissionId): array
    {
        if ($submissionId <= 0 || !self::supportsPhase27()) {
            return [];
        }

        $rows = Database::fetchAll(
            'SELECT h.id, h.action, h.score, h.task_scores_json, h.feedback, h.created_at,
                    u.first_name, u.last_name
             FROM nv_assignment_grade_history h
             LEFT JOIN nv_users u ON u.id = h.actor_id
             WHERE h.submission_id = ?
             ORDER BY h.id DESC',
            [$submissionId]
        );

        return array_map(static function (array $row): array {
            $tasks = [];

            if (!empty($row['task_scores_json'])) {
                $decoded = json_decode((string) $row['task_scores_json'], true);
                $tasks = is_array($decoded) ? $decoded : [];
            }

            return [
                'id'         => (int) $row['id'],
                'action'     => (string) $row['action'],
                'score'      => $row['score'] === null ? null : (float) $row['score'],
                'tasks'      => $tasks,
                'feedback'   => (string) ($row['feedback'] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'actor_name' => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')),
            ];
        }, $rows);
    }

    public static function createSubmissionTaskRows(int $submissionId, int $assignmentId): void
    {
        if (!self::supportsPhase27() || $submissionId <= 0) {
            return;
        }

        $tasks = Database::fetchAll(
            'SELECT id, title_ar, max_score FROM nv_assignment_tasks
             WHERE assignment_id = ? ORDER BY sort_order, id',
            [$assignmentId]
        );

        if ($tasks === []) {
            $row = Database::fetch('SELECT title_ar, max_score FROM nv_assignments WHERE id = ?', [$assignmentId]);

            if ($row === null) {
                return;
            }

            Database::execute(
                'INSERT INTO nv_assignment_submission_tasks
                    (submission_id, task_id, task_title, max_score, status)
                 VALUES (?, NULL, ?, ?, ?)',
                [$submissionId, (string) $row['title_ar'], $row['max_score'], 'pending']
            );

            return;
        }

        foreach ($tasks as $task) {
            Database::execute(
                'INSERT INTO nv_assignment_submission_tasks
                    (submission_id, task_id, task_title, max_score, status)
                 VALUES (?, ?, ?, ?, ?)',
                [$submissionId, (int) $task['id'], (string) $task['title_ar'], $task['max_score'], 'pending']
            );
        }
    }

    /**
     * Send correction details + grades to the student (all-or-nothing).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function saveCorrection(int $actorUserId, int $submissionId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available() || !self::supportsPhase27()) {
            return self::failure('unavailable');
        }

        $result = AssignmentPhase27::saveReview(
            $actorUserId,
            $submissionId,
            $input,
            static function () use ($actorUserId): array {
                return ['ctx' => self::readContext($actorUserId)];
            }
        );

        if (($result['ok'] ?? false) === true) {
            try {
                $scoreText = rtrim(rtrim(number_format((float) $result['score'], 2, '.', ''), '0'), '.');
                $maxText = rtrim(rtrim(number_format((float) $result['max_score'], 2, '.', ''), '0'), '.');
                Notifications::notify(
                    (int) $result['user_id'],
                    'grade',
                    'student.notifications.correction_title',
                    ['assignment' => (string) $result['title_ar']],
                    'student.notifications.correction_body',
                    [
                        'assignment' => (string) $result['title_ar'],
                        'course'     => (string) $result['course_ar'],
                        'score'      => $scoreText,
                        'max'        => $maxText,
                    ],
                    url('student/assignments') . '#assignment-' . (int) $result['assignment_id'],
                    'assignment.correction.' . $submissionId . '.' . md5($scoreText . '|' . (string) $result['feedback'])
                );
            } catch (Throwable $exception) {
                // Notification failures never roll back a saved correction.
            }
        }

        return $result;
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
     * True when migration 027 workspace columns/table exist.
     */
    public static function supportsWorkspace(): bool
    {
        try {
            return self::supportsPolicy()
                && Schema::hasColumn('nv_assignments', 'lesson_id')
                && Schema::hasColumn('nv_assignments', 'max_attempts')
                && Schema::hasColumn('nv_assignments', 'late_policy')
                && Schema::hasColumn('nv_assignments', 'allow_text')
                && Schema::hasColumn('nv_assignments', 'allow_files')
                && Schema::hasColumn('nv_assignments', 'allow_links')
                && Schema::hasColumn('nv_assignment_submissions', 'text_answer')
                && Schema::hasColumn('nv_assignment_submissions', 'link_url')
                && Schema::hasColumn('nv_assignment_submissions', 'is_late')
                && Schema::hasTable('nv_assignment_resources');
        } catch (Throwable $exception) {
            return false;
        }
    }
    /**
     * True when migration 029 optional-assignment column exists.
     */
    public static function supportsOptional(): bool
    {
        try {
            return self::available() && Schema::hasColumn('nv_assignments', 'is_optional');
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * True when migration 029 per-student exemption table exists.
     */
    public static function supportsExemptions(): bool
    {
        try {
            return self::available()
                && self::supportsOptional()
                && Schema::hasTable('nv_assignment_exemptions');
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

        $dueTs = $due === null ? null : strtotime($due);
        $hasDue = $dueTs !== null && $dueTs !== false;

        return [
            'id'               => $id,
            'course_id'        => (int) ($row['course_id'] ?? 0),
            'course_title_ar'  => (string) ($row['course_title_ar'] ?? ''),
            'course_slug'      => (string) ($row['course_slug'] ?? ''),
            'course_status'    => (string) ($row['course_status'] ?? ''),
            'lesson_id'        => $policy['lesson_id'],
            'lesson_title_ar'  => (string) ($row['lesson_title_ar'] ?? ''),
            'title_ar'         => (string) ($row['title_ar'] ?? ''),
            'description_ar'   => (string) ($row['description_ar'] ?? ''),
            'instructions_ar'  => (string) ($row['instructions_ar'] ?? ''),
            'allowed_types'    => $policy['allowed_types'],
            'max_file_mb'      => $policy['max_mb'],
            'allow_resubmission' => $policy['allow_resubmission'],
            'max_attempts'     => $policy['max_attempts'],
            'late_policy'      => $policy['late_policy'],
            'allow_text'       => $policy['allow_text'],
            'allow_files'      => $policy['allow_files'],
            'allow_links'      => $policy['allow_links'],
            'is_optional'      => (int) ($row['is_optional'] ?? 0),
            'allow_zip'        => $policy['allow_zip'],
            'allow_code_lab'   => $policy['allow_code_lab'],
            'publish_at'       => ($row['publish_at'] ?? null) === null ? null : (string) $row['publish_at'],
            'instructions_html' => AssignmentPhase27::renderRich((string) ($row['instructions_ar'] ?? '')),
            'tasks'            => self::supportsPhase27() ? AssignmentPhase27::tasksForAssignment($id) : [],
            'timezone'         => self::TIMEZONE,
            'max_score'        => (float) ($row['max_score'] ?? 0),
            'due_at'           => $due,
            'due_has_time'     => $hasDue,
            'is_published'     => (int) ($row['is_published'] ?? 0),
            'submission_count' => (int) ($row['submission_count'] ?? 0),
            'student_count'    => (int) ($row['student_count'] ?? 0),
            'pending_count'    => (int) ($row['pending_count'] ?? 0),
            'late_count'       => (int) ($row['late_count'] ?? 0),
            'resubmission_count' => (int) ($row['resubmission_count'] ?? 0),
            'best_score'       => $best,
            'created_at'       => (string) ($row['created_at'] ?? ''),
            'resources'        => self::supportsWorkspace() ? self::resourcesForAssignment($id) : [],
        ];
    }
    /**
     * @param array<string, mixed> $row
     * @return array{
     *   allowed_types: array<int, string>,
     *   max_mb: ?int,
     *   allow_resubmission: bool,
     *   lesson_id: int,
     *   max_attempts: int,
     *   late_policy: string,
     *   allow_text: bool,
     *   allow_files: bool,
     *   allow_links: bool
     * }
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

        $lessonId = array_key_exists('lesson_id', $row) && $row['lesson_id'] !== null
            ? (int) $row['lesson_id']
            : 0;
        $maxAttempts = array_key_exists('max_attempts', $row) && $row['max_attempts'] !== null
            ? max(1, min(self::MAX_ATTEMPTS, (int) $row['max_attempts']))
            : self::MAX_ATTEMPTS;
        $latePolicy = array_key_exists('late_policy', $row) && (string) $row['late_policy'] === 'allow'
            ? 'allow'
            : 'block';
        $allowText = !array_key_exists('allow_text', $row) || $row['allow_text'] === null
            || (int) $row['allow_text'] === 1;
        $allowFiles = !array_key_exists('allow_files', $row) || $row['allow_files'] === null
            || (int) $row['allow_files'] === 1;
        $allowLinks = array_key_exists('allow_links', $row)
            && $row['allow_links'] !== null
            && (int) $row['allow_links'] === 1;
        $allowZip = !array_key_exists('allow_zip', $row) || $row['allow_zip'] === null
            || (int) $row['allow_zip'] === 1;
        $allowCodeLab = !array_key_exists('allow_code_lab', $row) || $row['allow_code_lab'] === null
            || (int) $row['allow_code_lab'] === 1;

        return [
            'allowed_types'      => $types,
            'max_mb'             => $maxMb,
            'allow_resubmission' => $allowResubmission,
            'lesson_id'          => $lessonId,
            'max_attempts'       => $maxAttempts,
            'late_policy'        => $latePolicy,
            'allow_text'         => $allowText,
            'allow_files'        => $allowFiles,
            'allow_links'        => $allowLinks,
            'allow_zip'          => $allowZip,
            'allow_code_lab'     => $allowCodeLab,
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
        $descriptionAr = trim((string) ($input['description_ar'] ?? ''));
        $instructionsRaw = trim((string) ($input['instructions_ar'] ?? ''));
        $maxScore = self::normalizeScore($input['max_score'] ?? '100', 1000.0);
        $due = self::normalizeDeadline($input, $errors);
        $phase27 = self::supportsPhase27();
        $publishAt = $phase27 ? self::normalizePublishAt($input, $errors) : null;
        $allowZip = array_key_exists('allow_zip', $input) ? (self::truthy($input['allow_zip']) ? 1 : 0) : 1;
        $allowCodeLab = array_key_exists('allow_code_lab', $input) ? (self::truthy($input['allow_code_lab']) ? 1 : 0) : 1;
        $instructionsAr = $phase27 ? AssignmentPhase27::sanitizeRich($instructionsRaw) : $instructionsRaw;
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

        $workspace = self::supportsWorkspace();

        $lessonId = 0;

        if (array_key_exists('lesson_id', $input) && is_scalar($input['lesson_id'])) {
            $rawLesson = trim((string) $input['lesson_id']);

            if ($rawLesson !== '' && preg_match('/^\d{1,10}$/', $rawLesson) === 1) {
                $lessonId = (int) $rawLesson;
            } elseif ($rawLesson !== '') {
                $errors['lesson_id'] = 'invalid_lesson';
            }
        }

        $maxAttempts = self::MAX_ATTEMPTS;

        if (array_key_exists('max_attempts', $input) && is_scalar($input['max_attempts'])) {
            $rawAttempts = trim((string) $input['max_attempts']);

            if ($rawAttempts !== '') {
                if (preg_match('/^\d{1,2}$/', $rawAttempts) !== 1
                    || (int) $rawAttempts < 1
                    || (int) $rawAttempts > self::MAX_ATTEMPTS
                ) {
                    $errors['max_attempts'] = 'invalid_attempts';
                } else {
                    $maxAttempts = (int) $rawAttempts;
                }
            }
        }

        $latePolicy = 'block';

        if (array_key_exists('late_policy', $input) && is_scalar($input['late_policy'])) {
            $candidate = trim((string) $input['late_policy']);

            if ($candidate !== '') {
                if (!in_array($candidate, ['block', 'allow'], true)) {
                    $errors['late_policy'] = 'invalid_policy';
                } else {
                    $latePolicy = $candidate;
                }
            }
        }

        $allowText = array_key_exists('allow_text', $input) ? (self::truthy($input['allow_text']) ? 1 : 0) : 1;
        $allowFiles = array_key_exists('allow_files', $input) ? (self::truthy($input['allow_files']) ? 1 : 0) : 1;
        $allowLinks = array_key_exists('allow_links', $input) ? (self::truthy($input['allow_links']) ? 1 : 0) : 0;
        $isOptional = array_key_exists('is_optional', $input) ? (self::truthy($input['is_optional']) ? 1 : 0) : 0;

        $tasks = [];
        $tasksProvided = array_key_exists('tasks_json', $input) || array_key_exists('tasks', $input);

        if ($phase27) {
            $taskErrors = [];
            $tasks = AssignmentPhase27::normalizeTasks($input, $maxScore === false ? 1000.0 : (float) $maxScore, $taskErrors);

            foreach ($taskErrors as $field => $code) {
                $errors[$field] = $code;
            }
        }

        if ($workspace && ($allowText + $allowFiles + $allowLinks) === 0) {
            $errors['allow_files'] = 'types_required';
        }

        if ($courseId <= 0) {
            $errors['course_id'] = 'required';
        }

        if ($titleAr === '') {
            $errors['title_ar'] = 'required';
        } elseif (mb_strlen($titleAr) > 160) {
            $errors['title_ar'] = 'too_long';
        }

        if (mb_strlen($descriptionAr) > self::MAX_DESCRIPTION) {
            $errors['description_ar'] = 'too_long';
        }

        if (mb_strlen($instructionsRaw) > self::MAX_INSTRUCTIONS || mb_strlen($instructionsAr) > self::MAX_INSTRUCTIONS) {
            $errors['instructions_ar'] = 'too_long';
        }

        if ($maxScore === false || $maxScore <= 0) {
            $errors['max_score'] = 'invalid_score';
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
                'lesson_id'       => $lessonId > 0 ? $lessonId : null,
                'title_ar'        => $titleAr,
                'description_ar'  => $descriptionAr === '' ? null : $descriptionAr,
                'instructions_ar' => $instructionsAr,
                'allowed_types'   => implode(',', $types['types']),
                'max_file_mb'     => $maxFileMb,
                'max_attempts'    => $maxAttempts,
                'allow_resubmission' => $allowResubmission,
                'late_policy'     => $latePolicy,
                'allow_text'      => $allowText,
                'allow_files'     => $allowFiles,
                'allow_links'     => $allowLinks,
                'is_optional'     => $isOptional,
                'max_score'       => $maxScore,
                'due_at'          => $due,
                'is_published'    => self::truthy($input['is_published'] ?? true) ? 1 : 0,
                'publish_at'      => $publishAt,
                'allow_zip'       => $allowZip,
                'allow_code_lab'  => $allowCodeLab,
                'tasks'           => $tasks,
                'tasks_provided'  => $tasksProvided,
            ],
        ];
    }

    /**
     * Parses an optional publish date/time (academy timezone). Empty = publish
     * immediately (NULL). Supports publish_at ISO or publish_date + publish_time.
     *
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     */
    private static function normalizePublishAt(array $input, array &$errors): ?string
    {
        $raw = '';

        if (isset($input['publish_at']) && is_scalar($input['publish_at'])) {
            $raw = trim((string) $input['publish_at']);
        }

        if ($raw === '' && isset($input['publish_date']) && is_scalar($input['publish_date'])) {
            $datePart = trim((string) $input['publish_date']);
            $timePart = isset($input['publish_time']) && is_scalar($input['publish_time'])
                ? trim((string) $input['publish_time'])
                : '';

            if ($datePart !== '') {
                $raw = $datePart . ' ' . ($timePart !== '' ? $timePart : '00:00');
            }
        }

        if ($raw === '') {
            return null;
        }

        $parsed = self::normalizeDue($raw);

        if ($parsed === false) {
            $errors['publish_at'] = 'invalid_publish';
            return null;
        }

        return $parsed;
    }

    /**
     * Computes the deadline from a preset or explicit custom fields in the
     * academy timezone (Africa/Cairo). Presets are measured from "now".
     *
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     */
    private static function normalizeDeadline(array $input, array &$errors): ?string
    {
        $preset = isset($input['deadline_preset']) && is_scalar($input['deadline_preset'])
            ? strtolower(trim((string) $input['deadline_preset']))
            : '';
        $now = new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE));
        $modifiers = [
            '24h'    => '+24 hours',
            '48h'    => '+48 hours',
            '3d'     => '+3 days',
            '5d'     => '+5 days',
            'week'   => '+7 days',
            '2weeks' => '+14 days',
            'month'  => '+1 month',
        ];

        if ($preset === 'none') {
            return null;
        }

        if ($preset !== '' && $preset !== 'custom' && isset($modifiers[$preset])) {
            return $now->modify($modifiers[$preset])->format('Y-m-d H:i:s');
        }

        $raw = $input['due_at'] ?? '';

        if ((!is_scalar($raw) || trim((string) $raw) === '')
            && isset($input['due_date'])
            && is_scalar($input['due_date'])
        ) {
            $datePart = trim((string) $input['due_date']);
            $timePart = isset($input['due_time']) && is_scalar($input['due_time'])
                ? trim((string) $input['due_time'])
                : '';
            if ($datePart !== '') {
                $raw = $datePart . ($timePart !== '' ? ' ' . $timePart : '');
            }
        }

        $due = self::normalizeDue($raw);

        if ($due === false) {
            $errors['due_at'] = 'invalid_due';
            return null;
        }

        if ($due !== null && self::truthy($input['enforce_future'] ?? false)) {
            $dueTs = strtotime($due);

            if ($dueTs === false || $dueTs <= $now->getTimestamp()) {
                $errors['due_at'] = 'past';

                return null;
            }
        }

        return $due;
    }

    /** @param array<string, mixed> $attempt */
    private static function workflowStatusFromAttempt(array $attempt, bool $workspace): string
    {
        $status = (string) ($attempt['status'] ?? 'submitted');

        if ($status === 'graded') {
            return 'reviewed';
        }

        if ($status === 'resubmission_requested' || $status === 'under_review') {
            return $status;
        }

        if ($status === 'draft' || $status === 'in_progress') {
            return 'in_progress';
        }

        if ($workspace && (int) ($attempt['is_late'] ?? 0) === 1) {
            return 'late';
        }

        return 'submitted';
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

    /**
     * @param mixed $value
     * @return string|null|false Normalized DATETIME, null when empty, false when invalid.
     */
    private static function normalizeDue($value)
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
    public static function truthyValue($value): bool
    {
        return self::truthy($value);
    }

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
