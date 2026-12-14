<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use RuntimeException;
use Throwable;

/**
 * Phase 23 quizzes.
 *
 * Quizzes belong to a course. Admin staff need admin.access + courses.view to
 * read and courses.manage to write; instructors may read and write only the
 * courses they own (instructor_id, or created_by for legacy rows). Students
 * must have an active enrollment in a published course, only see published
 * quizzes, and can only open their own attempts. Correct flags are stripped
 * from every student-facing structure before submission and are only included
 * in a result review when the quiz's show_answers setting is enabled.
 */
final class Quizzes
{
    public const MAX_QUESTIONS = 100;
    public const MAX_OPTIONS = 6;
    public const MAX_PROMPT = 5000;
    public const MAX_DESCRIPTION = 5000;
    public const MAX_POINTS = 100;
    public const MAX_DURATION = 300;
    public const MAX_ATTEMPTS = 20;
    public const TIME_GRACE_SECONDS = 5;

    /** @var array<int, array{label: string}> */
    public const TYPES = [
        'single'     => ['label' => 'اختيار واحد'],
        'multiple'   => ['label' => 'اختيارات متعددة'],
        'true_false' => ['label' => 'صح أو خطأ'],
    ];

    public static function available(): bool
    {
        try {
            return Database::scalar("SHOW TABLES LIKE 'nv_quizzes'") !== null
                && Database::scalar("SHOW TABLES LIKE 'nv_quiz_questions'") !== null
                && Database::scalar("SHOW TABLES LIKE 'nv_quiz_attempts'") !== null;
        } catch (Throwable $exception) {
            return false;
        }
    }

    // ------------------------------------------------------------ management

    /**
     * @return array<string, mixed>
     */
    public static function manageList(int $actorId): array
    {
        $ctx = self::readContext($actorId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return ['ok' => true, 'supported' => false, 'courses' => [], 'items' => []];
        }

        $courses = self::courseOptionsFor($ctx);

        if ($courses === []) {
            return ['ok' => true, 'supported' => true, 'courses' => [], 'items' => []];
        }

        $ids = array_map(static fn (array $c): int => (int) $c['id'], $courses);
        $in  = implode(',', array_fill(0, count($ids), '?'));

        $rows = Database::fetchAll(
            'SELECT q.*, c.title_ar AS course_title_ar, c.slug AS course_slug, c.status AS course_status,
                    (SELECT COUNT(*) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) AS question_count,
                    (SELECT COUNT(*) FROM nv_quiz_attempts a WHERE a.quiz_id = q.id AND a.status = ?) AS submitted_count,
                    (SELECT COALESCE(SUM(qq.points), 0) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) AS max_score
             FROM nv_quizzes q
             INNER JOIN nv_courses c ON c.id = q.course_id
             WHERE q.course_id IN (' . $in . ')
             ORDER BY q.id DESC',
            array_merge(['submitted'], $ids)
        );

        return [
            'ok'        => true,
            'supported' => true,
            'courses'   => $courses,
            'items'     => array_map(static fn (array $row): array => self::quizOutput($row), $rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function manageQuiz(int $actorId, int $quizId): array
    {
        $ctx = self::readContext($actorId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $quiz = self::quizRow($quizId);

        if ($quiz === null) {
            return self::failure('not_found');
        }

        if (!self::canReadCourse($ctx, (int) $quiz['course_id'])) {
            return self::failure('forbidden');
        }

        $questions = self::questionsForManage($quizId);
        $stats = Database::fetch(
            'SELECT COUNT(*) AS total,
                    SUM(status = ?) AS submitted,
                    SUM(status = ? AND passed = 1) AS passed,
                    AVG(CASE WHEN status = ? THEN percent END) AS avg_percent,
                    MAX(CASE WHEN status = ? THEN percent END) AS best_percent
             FROM nv_quiz_attempts WHERE quiz_id = ?',
            ['submitted', 'submitted', 'submitted', 'submitted', $quizId]
        );

        $quiz = self::quizOutput($quiz);
        $quiz['questions'] = $questions;
        $quiz['stats'] = [
            'total'        => (int) ($stats['total'] ?? 0),
            'submitted'    => (int) ($stats['submitted'] ?? 0),
            'passed'       => (int) ($stats['passed'] ?? 0),
            'avg_percent'  => $stats !== null && $stats['avg_percent'] !== null ? round((float) $stats['avg_percent'], 1) : null,
            'best_percent' => $stats !== null && $stats['best_percent'] !== null ? round((float) $stats['best_percent'], 1) : null,
        ];

        return ['ok' => true, 'quiz' => $quiz, 'can_manage' => self::canWriteCourse($ctx, (int) $quiz['course_id'])];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function create(int $actorId, array $input): array
    {
        if (!self::available()) {
            return self::failure('unavailable');
        }

        $courseId = self::positiveId($input['course_id'] ?? 0);

        if ($courseId === null) {
            return self::validation(['course_id' => 'not_found']);
        }

        $ctx = self::readContext($actorId);

        if ($ctx === null || !self::canWriteCourse($ctx, $courseId)) {
            return self::failure('forbidden');
        }

        $values = self::normalizeQuiz($input);

        if (($values['ok'] ?? false) !== true) {
            return $values;
        }

        $v = $values['values'];

        if (Database::fetch('SELECT id FROM nv_courses WHERE id = ?', [$courseId]) === null) {
            return self::validation(['course_id' => 'not_found']);
        }

        Database::execute(
            'INSERT INTO nv_quizzes
                (course_id, title_ar, description, duration_minutes, max_attempts,
                 pass_percent, show_answers, is_published, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $courseId, $v['title_ar'], $v['description'], $v['duration_minutes'],
                $v['max_attempts'], $v['pass_percent'], $v['show_answers'], $v['is_published'],
                $ctx['id'],
            ]
        );

        $id = Database::lastInsertId();
        Logger::info('quizzes.quiz_created', ['actor_id' => $ctx['id'], 'quiz_id' => $id, 'course_id' => $courseId]);

        return ['ok' => true, 'changed' => true, 'id' => $id];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function update(int $actorId, int $quizId, array $input): array
    {
        if (!self::available()) {
            return self::failure('unavailable');
        }

        $ctx = self::readContext($actorId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        $quiz = self::quizRow($quizId);

        if ($quiz === null) {
            return self::failure('not_found');
        }

        if (!self::canWriteCourse($ctx, (int) $quiz['course_id'])) {
            return self::failure('forbidden');
        }

        $values = self::normalizeQuiz($input);

        if (($values['ok'] ?? false) !== true) {
            return $values;
        }

        $v = $values['values'];

        if ($v['is_published'] === 1 && !self::quizHasUsableQuestion($quizId)) {
            return self::validation(['questions' => 'no_questions']);
        }

        Database::execute(
            'UPDATE nv_quizzes
             SET title_ar = ?, description = ?, duration_minutes = ?, max_attempts = ?,
                 pass_percent = ?, show_answers = ?, is_published = ?
             WHERE id = ?',
            [
                $v['title_ar'], $v['description'], $v['duration_minutes'], $v['max_attempts'],
                $v['pass_percent'], $v['show_answers'], $v['is_published'], $quizId,
            ]
        );

        Logger::info('quizzes.quiz_updated', ['actor_id' => $ctx['id'], 'quiz_id' => $quizId]);

        return ['ok' => true, 'changed' => true, 'id' => $quizId];
    }

    /**
     * @return array<string, mixed>
     */
    public static function setPublished(int $actorId, int $quizId, bool $published): array
    {
        if (!self::available()) {
            return self::failure('unavailable');
        }

        $ctx = self::readContext($actorId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        $quiz = self::quizRow($quizId);

        if ($quiz === null) {
            return self::failure('not_found');
        }

        if (!self::canWriteCourse($ctx, (int) $quiz['course_id'])) {
            return self::failure('forbidden');
        }

        if ($published && !self::quizHasUsableQuestion($quizId)) {
            return self::validation(['questions' => 'no_questions']);
        }

        Database::execute(
            'UPDATE nv_quizzes SET is_published = ? WHERE id = ?',
            [$published ? 1 : 0, $quizId]
        );

        Logger::info('quizzes.quiz_status', ['actor_id' => $ctx['id'], 'quiz_id' => $quizId, 'published' => $published]);

        return ['ok' => true, 'changed' => true, 'is_published' => $published ? 1 : 0];
    }

    /**
     * @return array<string, mixed>
     */
    public static function delete(int $actorId, int $quizId): array
    {
        if (!self::available()) {
            return self::failure('unavailable');
        }

        $ctx = self::readContext($actorId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        $quiz = self::quizRow($quizId);

        if ($quiz === null) {
            return self::failure('not_found');
        }

        if (!self::canWriteCourse($ctx, (int) $quiz['course_id'])) {
            return self::failure('forbidden');
        }

        Database::execute('DELETE FROM nv_quizzes WHERE id = ?', [$quizId]);
        Logger::info('quizzes.quiz_deleted', ['actor_id' => $ctx['id'], 'quiz_id' => $quizId]);

        return ['ok' => true, 'changed' => true];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function addQuestion(int $actorId, int $quizId, array $input): array
    {
        if (!self::available()) {
            return self::failure('unavailable');
        }

        $ctx = self::readContext($actorId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        $quiz = self::quizRow($quizId);

        if ($quiz === null) {
            return self::failure('not_found');
        }

        if (!self::canWriteCourse($ctx, (int) $quiz['course_id'])) {
            return self::failure('forbidden');
        }

        $values = self::normalizeQuestion($input);

        if (($values['ok'] ?? false) !== true) {
            return $values;
        }

        $count = (int) Database::scalar('SELECT COUNT(*) FROM nv_quiz_questions WHERE quiz_id = ?', [$quizId]);

        if ($count >= self::MAX_QUESTIONS) {
            return self::validation(['prompt' => 'too_many_questions']);
        }

        $v = $values['values'];

        try {
            $result = Database::transaction(static function () use ($quizId, $v): array {
                Database::execute('SELECT id FROM nv_quizzes WHERE id = ? FOR UPDATE', [$quizId]);
                $order = (int) Database::scalar(
                    'SELECT COALESCE(MAX(sort_order), 0) + 10 FROM nv_quiz_questions WHERE quiz_id = ?',
                    [$quizId]
                );

                Database::execute(
                    'INSERT INTO nv_quiz_questions (quiz_id, prompt, type, points, sort_order)
                     VALUES (?, ?, ?, ?, ?)',
                    [$quizId, $v['prompt'], $v['type'], $v['points'], $order]
                );
                $questionId = Database::lastInsertId();

                foreach ($v['options'] as $index => $option) {
                    Database::execute(
                        'INSERT INTO nv_quiz_options (question_id, label, is_correct, sort_order)
                         VALUES (?, ?, ?, ?)',
                        [$questionId, $option['label'], $option['correct'] ? 1 : 0, ($index + 1) * 10]
                    );
                }

                Database::execute('UPDATE nv_quizzes SET updated_at = NOW() WHERE id = ?', [$quizId]);

                return ['ok' => true, 'changed' => true, 'id' => $questionId];
            });
        } catch (Throwable $exception) {
            Logger::error('quizzes.question_create_failed', ['quiz_id' => $quizId, 'message' => $exception->getMessage()]);

            return self::failure('server');
        }

        Logger::info('quizzes.question_created', ['actor_id' => $ctx['id'], 'quiz_id' => $quizId, 'question_id' => $result['id']]);

        return $result;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function updateQuestion(int $actorId, int $quizId, int $questionId, array $input): array
    {
        if (!self::available()) {
            return self::failure('unavailable');
        }

        $ctx = self::readContext($actorId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        $quiz = self::quizRow($quizId);

        if ($quiz === null) {
            return self::failure('not_found');
        }

        if (!self::canWriteCourse($ctx, (int) $quiz['course_id'])) {
            return self::failure('forbidden');
        }

        $values = self::normalizeQuestion($input);

        if (($values['ok'] ?? false) !== true) {
            return $values;
        }

        $v = $values['values'];

        try {
            $result = Database::transaction(static function () use ($quizId, $questionId, $v): array {
                Database::execute('SELECT id FROM nv_quizzes WHERE id = ? FOR UPDATE', [$quizId]);

                $exists = Database::fetch(
                    'SELECT id FROM nv_quiz_questions WHERE id = ? AND quiz_id = ? FOR UPDATE',
                    [$questionId, $quizId]
                );

                if ($exists === null) {
                    return self::failure('not_found');
                }

                Database::execute(
                    'UPDATE nv_quiz_questions SET prompt = ?, type = ?, points = ? WHERE id = ? AND quiz_id = ?',
                    [$v['prompt'], $v['type'], $v['points'], $questionId, $quizId]
                );
                Database::execute('DELETE FROM nv_quiz_options WHERE question_id = ?', [$questionId]);

                foreach ($v['options'] as $index => $option) {
                    Database::execute(
                        'INSERT INTO nv_quiz_options (question_id, label, is_correct, sort_order)
                         VALUES (?, ?, ?, ?)',
                        [$questionId, $option['label'], $option['correct'] ? 1 : 0, ($index + 1) * 10]
                    );
                }

                Database::execute('UPDATE nv_quizzes SET updated_at = NOW() WHERE id = ?', [$quizId]);

                return ['ok' => true, 'changed' => true, 'id' => $questionId];
            });
        } catch (Throwable $exception) {
            Logger::error('quizzes.question_update_failed', ['quiz_id' => $quizId, 'message' => $exception->getMessage()]);

            return self::failure('server');
        }

        Logger::info('quizzes.question_updated', ['actor_id' => $ctx['id'], 'quiz_id' => $quizId, 'question_id' => $questionId]);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public static function deleteQuestion(int $actorId, int $quizId, int $questionId): array
    {
        if (!self::available()) {
            return self::failure('unavailable');
        }

        $ctx = self::readContext($actorId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        $quiz = self::quizRow($quizId);

        if ($quiz === null) {
            return self::failure('not_found');
        }

        if (!self::canWriteCourse($ctx, (int) $quiz['course_id'])) {
            return self::failure('forbidden');
        }

        $deleted = Database::execute(
            'DELETE FROM nv_quiz_questions WHERE id = ? AND quiz_id = ?',
            [$questionId, $quizId]
        );

        if ($deleted === 0) {
            return self::failure('not_found');
        }

        Database::execute('UPDATE nv_quizzes SET updated_at = NOW() WHERE id = ?', [$quizId]);
        Logger::info('quizzes.question_deleted', ['actor_id' => $ctx['id'], 'quiz_id' => $quizId, 'question_id' => $questionId]);

        return ['ok' => true, 'changed' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public static function results(int $actorId, int $quizId): array
    {
        $ctx = self::readContext($actorId);

        if ($ctx === null) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $quiz = self::quizRow($quizId);

        if ($quiz === null) {
            return self::failure('not_found');
        }

        if (!self::canReadCourse($ctx, (int) $quiz['course_id'])) {
            return self::failure('forbidden');
        }

        $attempts = Database::fetchAll(
            'SELECT a.id, a.attempt_no, a.status, a.score, a.max_score, a.percent, a.passed,
                    a.started_at, a.submitted_at,
                    u.first_name, u.last_name, u.email
             FROM nv_quiz_attempts a
             INNER JOIN nv_users u ON u.id = a.user_id
             WHERE a.quiz_id = ?
             ORDER BY (a.submitted_at IS NULL) ASC, a.submitted_at DESC, a.id DESC',
            [$quizId]
        );

        $submitted = 0;
        $passed = 0;
        $sumPercent = 0.0;

        foreach ($attempts as &$row) {
            $row['id'] = (int) $row['id'];
            $row['attempt_no'] = (int) $row['attempt_no'];
            $row['score'] = (int) $row['score'];
            $row['max_score'] = (int) $row['max_score'];
            $row['percent'] = round((float) $row['percent'], 2);
            $row['passed'] = $row['passed'] === null ? null : ((int) $row['passed'] === 1);
            $row['student_name'] = trim((string) $row['first_name'] . ' ' . (string) $row['last_name']);

            if ((string) $row['status'] === 'submitted') {
                $submitted++;
                $sumPercent += (float) $row['percent'];

                if ($row['passed'] === true) {
                    $passed++;
                }
            }
        }
        unset($row);

        return [
            'ok'       => true,
            'quiz'     => self::quizOutput($quiz),
            'attempts' => $attempts,
            'summary'  => [
                'total'       => count($attempts),
                'submitted'   => $submitted,
                'passed'      => $passed,
                'avg_percent' => $submitted > 0 ? round($sumPercent / $submitted, 1) : null,
            ],
        ];
    }

    // --------------------------------------------------------------- student

    /**
     * @return array<string, mixed>
     */
    public static function studentList(int $userId): array
    {
        if ($userId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return ['ok' => true, 'supported' => false, 'items' => []];
        }

        $rows = Database::fetchAll(
            'SELECT q.*, c.title_ar AS course_title_ar, c.slug AS course_slug,
                    (SELECT COUNT(*) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) AS question_count,
                    (SELECT COALESCE(SUM(qq.points), 0) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) AS max_score
             FROM nv_quizzes q
             INNER JOIN nv_courses c ON c.id = q.course_id
             INNER JOIN nv_course_enrollments e
                 ON e.course_id = q.course_id AND e.user_id = ? AND e.status IN (?, ?)
             WHERE q.is_published = 1 AND c.status = ?
             ORDER BY q.id DESC',
            [$userId, 'active', 'completed', 'published']
        );

        $items = [];

        foreach ($rows as $row) {
            $quiz = self::quizOutput($row);
            $attempts = self::studentAttempts($userId, (int) $row['id']);
            $best = null;
            $inProgress = null;

            foreach ($attempts as $attempt) {
                if ($attempt['status'] === 'submitted' && ($best === null || $attempt['percent'] > $best)) {
                    $best = $attempt['percent'];
                }

                if ($attempt['status'] === 'in_progress') {
                    $inProgress = $attempt;
                }
            }

            $quiz['attempts'] = $attempts;
            $quiz['attempt_count'] = count($attempts);
            $quiz['attempts_left'] = max(0, (int) $row['max_attempts'] - count($attempts));
            $quiz['best_percent'] = $best;
            $quiz['in_progress_attempt'] = $inProgress;
            $items[] = $quiz;
        }

        return ['ok' => true, 'supported' => true, 'items' => $items];
    }

    /**
     * Compact dashboard widget data: quizzes the student can still take and
     * their latest submitted results. Everything is scoped to the student id
     * passed by the controller from the session.
     *
     * @return array{
     *   supported: bool,
     *   available: array<int, array<string, mixed>>,
     *   results: array<int, array<string, mixed>>
     * }
     */
    public static function dashboardForStudent(int $userId, int $limit = 4): array
    {
        $empty = ['supported' => false, 'available' => [], 'results' => []];

        if ($userId <= 0 || !self::available()) {
            return $empty;
        }

        $limit = max(1, min(10, $limit));

        try {
            $available = Database::fetchAll(
                'SELECT q.id, q.course_id, q.title_ar, q.max_attempts,
                        c.slug AS course_slug, c.title_ar AS course_title_ar,
                        (SELECT COUNT(*) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) AS question_count,
                        (SELECT COUNT(*) FROM nv_quiz_attempts qa
                         WHERE qa.quiz_id = q.id AND qa.user_id = ?) AS attempt_count
                 FROM nv_quizzes q
                 INNER JOIN nv_courses c ON c.id = q.course_id
                 INNER JOIN nv_course_enrollments e
                     ON e.course_id = q.course_id AND e.user_id = ? AND e.status IN (?, ?)
                 WHERE q.is_published = 1 AND c.status = ?
                   AND (SELECT COUNT(*) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) > 0
                   AND (SELECT COUNT(*) FROM nv_quiz_attempts qa
                        WHERE qa.quiz_id = q.id AND qa.user_id = ?) < q.max_attempts
                 ORDER BY q.id DESC
                 LIMIT ' . $limit,
                [$userId, $userId, 'active', 'completed', 'published', $userId]
            );

            $results = Database::fetchAll(
                'SELECT qa.id, qa.quiz_id, qa.attempt_no, qa.score, qa.max_score, qa.percent,
                        qa.passed, qa.submitted_at, q.title_ar, q.course_id,
                        c.slug AS course_slug, c.title_ar AS course_title_ar
                 FROM nv_quiz_attempts qa
                 INNER JOIN nv_quizzes q ON q.id = qa.quiz_id
                 INNER JOIN nv_courses c ON c.id = q.course_id
                 WHERE qa.user_id = ? AND qa.submitted_at IS NOT NULL
                 ORDER BY qa.submitted_at DESC, qa.id DESC
                 LIMIT ' . $limit,
                [$userId]
            );
        } catch (Throwable $exception) {
            return $empty;
        }

        foreach ($available as &$row) {
            $row['id'] = (int) $row['id'];
            $row['course_id'] = (int) $row['course_id'];
            $row['question_count'] = (int) $row['question_count'];
            $row['attempt_count'] = (int) $row['attempt_count'];
            $row['attempts_left'] = max(0, (int) $row['max_attempts'] - (int) $row['attempt_count']);
            $row['url'] = url('student/quizzes/' . (int) $row['id']);
        }
        unset($row);

        foreach ($results as &$row) {
            $row['id'] = (int) $row['id'];
            $row['quiz_id'] = (int) $row['quiz_id'];
            $row['score'] = (int) $row['score'];
            $row['max_score'] = (int) $row['max_score'];
            $row['percent'] = (float) $row['percent'];
            $row['passed'] = $row['passed'] === null ? null : ((int) $row['passed'] === 1);
            $row['url'] = url('student/quizzes/' . (int) $row['quiz_id']);
        }
        unset($row);

        return ['supported' => true, 'available' => $available, 'results' => $results];
    }

    /**
     * @return array<string, mixed>
     */
    public static function studentQuiz(int $userId, int $quizId): array
    {
        if ($userId <= 0 || $quizId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $quiz = self::studentQuizRow($userId, $quizId);

        if ($quiz === null) {
            return self::failure('not_found');
        }

        $attempts = self::studentAttempts($userId, $quizId);
        $inProgress = null;

        foreach ($attempts as $attempt) {
            if ($attempt['status'] === 'in_progress') {
                $inProgress = $attempt;
            }
        }

        $out = self::quizOutput($quiz);
        $out['attempts'] = $attempts;
        $out['attempt_count'] = count($attempts);
        $out['attempts_left'] = max(0, (int) $quiz['max_attempts'] - count($attempts));
        $out['in_progress_attempt'] = $inProgress;
        $out['question_count'] = (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_quiz_questions WHERE quiz_id = ?',
            [$quizId]
        );

        return ['ok' => true, 'quiz' => $out];
    }

    /**
     * @return array<string, mixed>
     */
    public static function startAttempt(int $userId, int $quizId): array
    {
        if ($userId <= 0 || $quizId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        try {
            return Database::transaction(static function () use ($userId, $quizId): array {
                $quiz = Database::fetch(
                    'SELECT q.*, c.status AS course_status
                     FROM nv_quizzes q
                     INNER JOIN nv_courses c ON c.id = q.course_id
                     WHERE q.id = ? FOR UPDATE',
                    [$quizId]
                );

                if ($quiz === null || (int) $quiz['is_published'] !== 1 || (string) $quiz['course_status'] !== 'published') {
                    return self::failure('not_found');
                }

                if (!self::enrolled($userId, (int) $quiz['course_id'])) {
                    return self::failure('not_found');
                }

                $questionCount = (int) Database::scalar(
                    'SELECT COUNT(*) FROM nv_quiz_questions WHERE quiz_id = ?',
                    [$quizId]
                );

                if ($questionCount === 0) {
                    return self::failure('no_questions');
                }

                $attempts = Database::fetchAll(
                    'SELECT id, status, attempt_no, started_at, max_score
                     FROM nv_quiz_attempts
                     WHERE quiz_id = ? AND user_id = ?
                     ORDER BY attempt_no ASC FOR UPDATE',
                    [$quizId, $userId]
                );

                foreach ($attempts as $attempt) {
                    if ((string) $attempt['status'] === 'in_progress') {
                        return ['ok' => true, 'attempt_id' => (int) $attempt['id'], 'resumed' => true];
                    }
                }

                if (count($attempts) >= (int) $quiz['max_attempts']) {
                    return self::failure('attempt_limit');
                }

                $nextNo = 1;
                foreach ($attempts as $attempt) {
                    $nextNo = max($nextNo, (int) $attempt['attempt_no'] + 1);
                }

                $maxScore = (int) Database::scalar(
                    'SELECT COALESCE(SUM(points), 0) FROM nv_quiz_questions WHERE quiz_id = ?',
                    [$quizId]
                );

                Database::execute(
                    'INSERT INTO nv_quiz_attempts
                        (quiz_id, user_id, attempt_no, status, started_at, max_score)
                     VALUES (?, ?, ?, ?, NOW(), ?)',
                    [$quizId, $userId, $nextNo, 'in_progress', $maxScore]
                );

                $attemptId = Database::lastInsertId();
                Logger::info('quizzes.attempt_started', ['user_id' => $userId, 'quiz_id' => $quizId, 'attempt_id' => $attemptId]);

                return ['ok' => true, 'attempt_id' => $attemptId, 'resumed' => false];
            });
        } catch (Throwable $exception) {
            Logger::error('quizzes.attempt_start_failed', ['quiz_id' => $quizId, 'message' => $exception->getMessage()]);

            return self::failure('server');
        }
    }

    /**
     * Load an in-progress attempt for taking. Correct flags never leave here.
     *
     * @return array<string, mixed>
     */
    public static function attempt(int $userId, int $quizId, int $attemptId): array
    {
        if ($userId <= 0 || $quizId <= 0 || $attemptId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $attempt = Database::fetch(
            'SELECT a.*, q.title_ar, q.description, q.duration_minutes, q.pass_percent,
                    q.max_attempts, q.show_answers, q.is_published, q.course_id,
                    c.status AS course_status, c.title_ar AS course_title_ar, c.slug AS course_slug
             FROM nv_quiz_attempts a
             INNER JOIN nv_quizzes q ON q.id = a.quiz_id
             INNER JOIN nv_courses c ON c.id = q.course_id
             WHERE a.id = ? AND a.quiz_id = ? AND a.user_id = ?',
            [$attemptId, $quizId, $userId]
        );

        if ($attempt === null) {
            return self::failure('not_found');
        }

        if ((string) $attempt['status'] !== 'in_progress') {
            return ['ok' => true, 'submitted' => true, 'attempt_id' => $attemptId];
        }

        if ((int) $attempt['is_published'] !== 1
            || (string) $attempt['course_status'] !== 'published'
            || !self::enrolled($userId, (int) $attempt['course_id'])
        ) {
            return self::failure('forbidden');
        }

        if (self::attemptExpired($attempt)) {
            self::finalizeAttempt($attempt, [], true);

            return ['ok' => true, 'expired' => true, 'attempt_id' => $attemptId];
        }

        $questions = Database::fetchAll(
            'SELECT id, prompt, type, points, sort_order
             FROM nv_quiz_questions WHERE quiz_id = ? ORDER BY sort_order ASC, id ASC',
            [$quizId]
        );

        foreach ($questions as &$question) {
            $question['id'] = (int) $question['id'];
            $question['points'] = (int) $question['points'];
            $question['options'] = array_map(
                static fn (array $option): array => [
                    'id'    => (int) $option['id'],
                    'label' => (string) $option['label'],
                ],
                Database::fetchAll(
                    'SELECT id, label FROM nv_quiz_options WHERE question_id = ? ORDER BY sort_order ASC, id ASC',
                    [(int) $question['id']]
                )
            );
        }
        unset($question);

        return [
            'ok'        => true,
            'submitted' => false,
            'quiz'      => [
                'id'               => $quizId,
                'title_ar'         => (string) $attempt['title_ar'],
                'description'      => (string) ($attempt['description'] ?? ''),
                'duration_minutes' => $attempt['duration_minutes'] !== null ? (int) $attempt['duration_minutes'] : null,
                'pass_percent'     => (int) $attempt['pass_percent'],
                'course_title_ar'  => (string) $attempt['course_title_ar'],
                'course_slug'      => (string) $attempt['course_slug'],
            ],
            'attempt'   => [
                'id'         => (int) $attempt['id'],
                'attempt_no' => (int) $attempt['attempt_no'],
                'started_at' => (string) $attempt['started_at'],
                'max_score'  => (int) $attempt['max_score'],
            ],
            'deadline_ts' => $attempt['duration_minutes'] !== null
                ? (strtotime((string) $attempt['started_at']) ?: time()) + (int) $attempt['duration_minutes'] * 60
                : null,
            'questions' => $questions,
        ];
    }

    /**
     * @param array<string, mixed> $answers
     * @return array<string, mixed>
     */
    public static function submitAttempt(int $userId, int $quizId, int $attemptId, array $answers): array
    {
        if ($userId <= 0 || $quizId <= 0 || $attemptId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $result = null;

        try {
            $result = Database::transaction(static function () use ($userId, $quizId, $attemptId, $answers): array {
                $attempt = Database::fetch(
                    'SELECT a.*, q.title_ar, q.duration_minutes, q.pass_percent, q.show_answers,
                            q.is_published, q.course_id, c.status AS course_status
                     FROM nv_quiz_attempts a
                     INNER JOIN nv_quizzes q ON q.id = a.quiz_id
                     INNER JOIN nv_courses c ON c.id = q.course_id
                     WHERE a.id = ? AND a.quiz_id = ? AND a.user_id = ?
                     FOR UPDATE',
                    [$attemptId, $quizId, $userId]
                );

                if ($attempt === null) {
                    return self::failure('not_found');
                }

                if ((string) $attempt['status'] !== 'in_progress') {
                    return ['ok' => false, 'reason' => 'already_submitted', 'attempt_id' => $attemptId];
                }

                if (!self::enrolled($userId, (int) $attempt['course_id'])) {
                    return self::failure('forbidden');
                }

                $expired = self::attemptExpired($attempt);
                $effectiveAnswers = $expired ? [] : $answers;
                $result = self::finalizeAttempt($attempt, $effectiveAnswers, false);

                return [
                    'ok'         => true,
                    'changed'    => true,
                    'attempt_id' => $attemptId,
                    'expired'    => $expired,
                    'score'      => $result['score'],
                    'max_score'  => $result['max_score'],
                    'percent'    => $result['percent'],
                    'passed'     => $result['passed'],
                ];
            });
        } catch (Throwable $exception) {
            Logger::error('quizzes.attempt_submit_failed', ['quiz_id' => $quizId, 'attempt_id' => $attemptId, 'message' => $exception->getMessage()]);

            return self::failure('server');
        }

        if (is_array($result) && ($result['ok'] ?? false) === true) {
            try {
                $meta = Database::fetch(
                    'SELECT q.title_ar, c.title_ar AS course_title_ar
                     FROM nv_quizzes q
                     INNER JOIN nv_courses c ON c.id = q.course_id
                     WHERE q.id = ?',
                    [$quizId]
                );

                if ($meta !== null) {
                    $percentText = rtrim(rtrim(number_format((float) $result['percent'], 2, '.', ''), '0'), '.');
                    $passed = ($result['passed'] ?? false) === true;

                    Notifications::notify(
                        $userId,
                        'quiz',
                        'phase24.notify.quiz_title',
                        ['quiz' => (string) $meta['title_ar']],
                        $passed ? 'phase24.notify.quiz_passed_body' : 'phase24.notify.quiz_failed_body',
                        [
                            'quiz'    => (string) $meta['title_ar'],
                            'course'  => (string) $meta['course_title_ar'],
                            'percent' => $percentText,
                        ],
                        url('student/quizzes/' . $quizId),
                        'quiz.result.' . $attemptId
                    );
                }
            } catch (Throwable $ignored) {
                // Notification failure must never affect a saved attempt.
            }
        }

        return is_array($result) ? $result : self::failure('server');
    }

    /**
     * @return array<string, mixed>
     */
    public static function result(int $userId, int $quizId, int $attemptId): array
    {
        if ($userId <= 0 || $quizId <= 0 || $attemptId <= 0) {
            return self::failure('forbidden');
        }

        if (!self::available()) {
            return self::failure('unavailable');
        }

        $attempt = Database::fetch(
            'SELECT a.*, q.title_ar, q.description, q.show_answers, q.pass_percent,
                    q.max_attempts, q.course_id, c.title_ar AS course_title_ar, c.slug AS course_slug
             FROM nv_quiz_attempts a
             INNER JOIN nv_quizzes q ON q.id = a.quiz_id
             INNER JOIN nv_courses c ON c.id = q.course_id
             WHERE a.id = ? AND a.quiz_id = ? AND a.user_id = ?',
            [$attemptId, $quizId, $userId]
        );

        if ($attempt === null) {
            return self::failure('not_found');
        }

        if ((string) $attempt['status'] !== 'submitted') {
            return ['ok' => true, 'in_progress' => true, 'attempt_id' => $attemptId];
        }

        $output = [
            'quiz' => [
                'id'              => $quizId,
                'title_ar'        => (string) $attempt['title_ar'],
                'description'     => (string) ($attempt['description'] ?? ''),
                'show_answers'    => (int) $attempt['show_answers'] === 1,
                'pass_percent'    => (int) $attempt['pass_percent'],
                'course_title_ar' => (string) $attempt['course_title_ar'],
                'course_slug'     => (string) $attempt['course_slug'],
            ],
            'attempt' => [
                'id'           => (int) $attempt['id'],
                'attempt_no'   => (int) $attempt['attempt_no'],
                'status'       => (string) $attempt['status'],
                'score'        => (int) $attempt['score'],
                'max_score'    => (int) $attempt['max_score'],
                'percent'      => round((float) $attempt['percent'], 2),
                'passed'       => (int) $attempt['passed'] === 1,
                'started_at'   => (string) $attempt['started_at'],
                'submitted_at' => (string) ($attempt['submitted_at'] ?? ''),
            ],
            'review' => [],
        ];

        if ((int) $attempt['show_answers'] !== 1) {
            return ['ok' => true, 'in_progress' => false] + $output;
        }

        $questions = Database::fetchAll(
            'SELECT id, prompt, type, points, sort_order
             FROM nv_quiz_questions WHERE quiz_id = ? ORDER BY sort_order ASC, id ASC',
            [$quizId]
        );
        $answersByQuestion = [];

        foreach (Database::fetchAll(
            'SELECT question_id, selected_json, is_correct, points_awarded
             FROM nv_quiz_attempt_answers WHERE attempt_id = ?',
            [$attemptId]
        ) as $row) {
            $selected = json_decode((string) ($row['selected_json'] ?? '[]'), true);
            $answersByQuestion[(int) $row['question_id']] = [
                'selected'       => is_array($selected) ? array_map('intval', $selected) : [],
                'is_correct'     => (int) $row['is_correct'] === 1,
                'points_awarded' => (int) $row['points_awarded'],
            ];
        }

        foreach ($questions as $question) {
            $qid = (int) $question['id'];
            $options = Database::fetchAll(
                'SELECT id, label, is_correct FROM nv_quiz_options WHERE question_id = ? ORDER BY sort_order ASC, id ASC',
                [$qid]
            );
            $labels = [];
            $correctLabels = [];

            foreach ($options as $option) {
                $labels[(int) $option['id']] = (string) $option['label'];

                if ((int) $option['is_correct'] === 1) {
                    $correctLabels[] = (string) $option['label'];
                }
            }

            $answer = $answersByQuestion[$qid] ?? ['selected' => [], 'is_correct' => false, 'points_awarded' => 0];
            $selectedLabels = [];

            foreach ($answer['selected'] as $optionId) {
                $selectedLabels[] = $labels[$optionId] ?? 'خيار محذوف';
            }

            $output['review'][] = [
                'id'             => $qid,
                'prompt'         => (string) $question['prompt'],
                'type'           => (string) $question['type'],
                'points'         => (int) $question['points'],
                'selected_labels' => $selectedLabels,
                'correct_labels' => $correctLabels,
                'is_correct'     => (bool) $answer['is_correct'],
                'points_awarded' => (int) $answer['points_awarded'],
            ];
        }

        return ['ok' => true, 'in_progress' => false] + $output;
    }

    // --------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $attempt
     * @param array<string, mixed> $answers
     * @return array{score: int, max_score: int, percent: float, passed: bool}
     */
    private static function finalizeAttempt(array $attempt, array $answers, bool $auto): array
    {
        $attemptId = (int) $attempt['id'];
        $quizId = (int) $attempt['quiz_id'];

        $questions = Database::fetchAll(
            'SELECT id, prompt, type, points, sort_order
             FROM nv_quiz_questions WHERE quiz_id = ? ORDER BY sort_order ASC, id ASC',
            [$quizId]
        );

        $score = 0;
        $maxScore = 0;

        foreach ($questions as $question) {
            $qid = (int) $question['id'];
            $points = (int) $question['points'];
            $maxScore += $points;

            $options = Database::fetchAll(
                'SELECT id, is_correct FROM nv_quiz_options WHERE question_id = ? ORDER BY sort_order ASC, id ASC',
                [$qid]
            );
            $validIds = [];
            $correctIds = [];

            foreach ($options as $option) {
                $oid = (int) $option['id'];
                $validIds[$oid] = true;

                if ((int) $option['is_correct'] === 1) {
                    $correctIds[] = $oid;
                }
            }

            $raw = $answers['q' . $qid] ?? $answers[$qid] ?? [];
            $selected = [];

            if (is_array($raw)) {
                foreach ($raw as $value) {
                    if (is_int($value) || (is_string($value) && preg_match('/^\d{1,18}$/', $value) === 1)) {
                        $selected[] = (int) $value;
                    }
                }
            } elseif (is_int($raw) || (is_string($raw) && preg_match('/^\d{1,18}$/', $raw) === 1)) {
                $selected[] = (int) $raw;
            }

            $selected = array_values(array_unique($selected));
            $selected = array_values(array_filter($selected, static fn (int $id): bool => isset($validIds[$id])));
            sort($selected);
            sort($correctIds);

            $type = (string) $question['type'];

            if (($type === 'single' || $type === 'true_false') && count($selected) > 1) {
                $selected = [];
            }

            $isCorrect = $selected !== [] && $selected === $correctIds;
            $awarded = $isCorrect ? $points : 0;
            $score += $awarded;

            Database::execute(
                'INSERT INTO nv_quiz_attempt_answers
                    (attempt_id, question_id, selected_json, is_correct, points_awarded)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    selected_json = VALUES(selected_json),
                    is_correct = VALUES(is_correct),
                    points_awarded = VALUES(points_awarded)',
                [$attemptId, $qid, json_encode($selected), $isCorrect ? 1 : 0, $awarded]
            );
        }

        $percent = $maxScore > 0 ? round(($score / $maxScore) * 100, 2) : 0.0;
        $passed = $percent >= (int) $attempt['pass_percent'];

        Database::execute(
            'UPDATE nv_quiz_attempts
             SET status = ?, submitted_at = NOW(), score = ?, max_score = ?, percent = ?, passed = ?
             WHERE id = ?',
            ['submitted', $score, $maxScore, $percent, $passed ? 1 : 0, $attemptId]
        );

        Database::execute(
            'UPDATE nv_course_enrollments SET last_activity_at = NOW()
             WHERE user_id = ? AND course_id = ?',
            [(int) $attempt['user_id'], (int) $attempt['course_id']]
        );

        Logger::info('quizzes.attempt_submitted', [
            'user_id'    => (int) $attempt['user_id'],
            'quiz_id'    => $quizId,
            'attempt_id' => $attemptId,
            'score'      => $score,
            'max_score'  => $maxScore,
            'passed'     => $passed,
            'auto'       => $auto,
        ]);

        return ['score' => $score, 'max_score' => $maxScore, 'percent' => $percent, 'passed' => $passed];
    }

    /**
     * @param array<string, mixed> $attempt
     */
    private static function attemptExpired(array $attempt): bool
    {
        if ($attempt['duration_minutes'] === null) {
            return false;
        }

        $started = strtotime((string) $attempt['started_at']);

        if ($started === false) {
            return false;
        }

        $deadline = $started + ((int) $attempt['duration_minutes'] * 60) + self::TIME_GRACE_SECONDS;

        return time() > $deadline;
    }

    private static function enrolled(int $userId, int $courseId): bool
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments
             WHERE user_id = ? AND course_id = ? AND status IN (?, ?)',
            [$userId, $courseId, 'active', 'completed']
        ) === 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function studentQuizRow(int $userId, int $quizId): ?array
    {
        $row = Database::fetch(
            'SELECT q.*, c.title_ar AS course_title_ar, c.slug AS course_slug,
                    (SELECT COUNT(*) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) AS question_count,
                    (SELECT COALESCE(SUM(qq.points), 0) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) AS max_score
             FROM nv_quizzes q
             INNER JOIN nv_courses c ON c.id = q.course_id
             INNER JOIN nv_course_enrollments e
                 ON e.course_id = q.course_id AND e.user_id = ? AND e.status IN (?, ?)
             WHERE q.id = ? AND q.is_published = 1 AND c.status = ?
             LIMIT 1',
            [$userId, 'active', 'completed', $quizId, 'published']
        );

        return $row === null ? null : $row;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function studentAttempts(int $userId, int $quizId): array
    {
        $rows = Database::fetchAll(
            'SELECT id, attempt_no, status, started_at, submitted_at, score, max_score, percent, passed
             FROM nv_quiz_attempts
             WHERE quiz_id = ? AND user_id = ?
             ORDER BY attempt_no ASC',
            [$quizId, $userId]
        );

        return array_map(static function (array $row): array {
            return [
                'id'           => (int) $row['id'],
                'attempt_no'   => (int) $row['attempt_no'],
                'status'       => (string) $row['status'],
                'started_at'   => (string) $row['started_at'],
                'submitted_at' => $row['submitted_at'] !== null ? (string) $row['submitted_at'] : null,
                'score'        => (int) $row['score'],
                'max_score'    => (int) $row['max_score'],
                'percent'      => round((float) $row['percent'], 2),
                'passed'       => $row['passed'] === null ? null : ((int) $row['passed'] === 1),
            ];
        }, $rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function quizRow(int $quizId): ?array
    {
        if ($quizId <= 0) {
            return null;
        }

        return Database::fetch(
            'SELECT q.*, c.title_ar AS course_title_ar, c.slug AS course_slug, c.status AS course_status,
                    (SELECT COUNT(*) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) AS question_count,
                    (SELECT COALESCE(SUM(qq.points), 0) FROM nv_quiz_questions qq WHERE qq.quiz_id = q.id) AS max_score,
                    (SELECT COUNT(*) FROM nv_quiz_attempts a WHERE a.quiz_id = q.id AND a.status = ?) AS submitted_count
             FROM nv_quizzes q
             INNER JOIN nv_courses c ON c.id = q.course_id
             WHERE q.id = ? LIMIT 1',
            ['submitted', $quizId]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function questionsForManage(int $quizId): array
    {
        $questions = Database::fetchAll(
            'SELECT id, prompt, type, points, sort_order, created_at, updated_at
             FROM nv_quiz_questions WHERE quiz_id = ? ORDER BY sort_order ASC, id ASC',
            [$quizId]
        );

        foreach ($questions as &$question) {
            $question['id'] = (int) $question['id'];
            $question['points'] = (int) $question['points'];
            $question['sort_order'] = (int) $question['sort_order'];
            $question['options'] = array_map(
                static fn (array $option): array => [
                    'id'         => (int) $option['id'],
                    'label'      => (string) $option['label'],
                    'is_correct' => (int) $option['is_correct'] === 1,
                ],
                Database::fetchAll(
                    'SELECT id, label, is_correct, sort_order
                     FROM nv_quiz_options WHERE question_id = ? ORDER BY sort_order ASC, id ASC',
                    [(int) $question['id']]
                )
            );
        }
        unset($question);

        return $questions;
    }

    private static function quizHasUsableQuestion(int $quizId): bool
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM nv_quiz_questions q
             WHERE q.quiz_id = ?
               AND (SELECT COUNT(*) FROM nv_quiz_options o WHERE o.question_id = q.id) >= 2
               AND (SELECT COUNT(*) FROM nv_quiz_options o WHERE o.question_id = q.id AND o.is_correct = 1) >= 1',
            [$quizId]
        ) > 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function quizOutput(array $row): array
    {
        return [
            'id'               => (int) $row['id'],
            'course_id'        => (int) $row['course_id'],
            'course_title_ar'  => (string) ($row['course_title_ar'] ?? ''),
            'course_slug'      => (string) ($row['course_slug'] ?? ''),
            'course_status'    => (string) ($row['course_status'] ?? ''),
            'title_ar'         => (string) $row['title_ar'],
            'description'      => (string) ($row['description'] ?? ''),
            'duration_minutes' => $row['duration_minutes'] !== null ? (int) $row['duration_minutes'] : null,
            'max_attempts'     => (int) $row['max_attempts'],
            'pass_percent'     => (int) $row['pass_percent'],
            'show_answers'     => (int) $row['show_answers'] === 1,
            'is_published'     => (int) $row['is_published'] === 1,
            'question_count'   => (int) ($row['question_count'] ?? 0),
            'max_score'        => (int) ($row['max_score'] ?? 0),
            'submitted_count'  => (int) ($row['submitted_count'] ?? 0),
            'created_at'       => (string) ($row['created_at'] ?? ''),
            'updated_at'       => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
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
        $adminAccess = AdminPolicy::canAccessAdmin($actor, $perms) && in_array(AdminPolicy::PERM_COURSES_VIEW, $perms, true);
        $instructor = $role === AdminPolicy::ROLE_INSTRUCTOR;

        if (!$adminAccess && !$instructor) {
            return null;
        }

        return [
            'id'             => $actorId,
            'role'           => $role,
            'permissions'    => $perms,
            'admin_read'     => $adminAccess,
            'admin_manage'   => $adminAccess && in_array('courses.manage', $perms, true),
            'instructor'     => $instructor,
        ];
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function canReadCourse(array $ctx, int $courseId): bool
    {
        if ($ctx['admin_read'] === true) {
            return true;
        }

        return $ctx['instructor'] === true && self::ownsCourse((int) $ctx['id'], $courseId);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function canWriteCourse(array $ctx, int $courseId): bool
    {
        if ($ctx['admin_manage'] === true) {
            return true;
        }

        return $ctx['instructor'] === true && self::ownsCourse((int) $ctx['id'], $courseId);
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

    /**
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    private static function courseOptionsFor(array $ctx): array
    {
        if ($ctx['admin_read'] === true) {
            return Database::fetchAll(
                'SELECT id, title_ar, status FROM nv_courses ORDER BY (status = ?) DESC, title_ar ASC',
                ['published']
            );
        }

        return Database::fetchAll(
            'SELECT id, title_ar, status FROM nv_courses
             WHERE instructor_id = ? OR (instructor_id IS NULL AND created_by = ?)
             ORDER BY (status = ?) DESC, title_ar ASC',
            [(int) $ctx['id'], (int) $ctx['id'], 'published']
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function normalizeQuiz(array $input): array
    {
        $errors = [];
        $title = trim((string) ($input['title_ar'] ?? ''));

        if ($title === '' || mb_strlen($title) > 160) {
            $errors['title_ar'] = $title === '' ? 'required' : 'too_long';
        }

        $description = trim((string) ($input['description'] ?? ''));

        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            $errors['description'] = 'too_long';
        }

        $durationRaw = trim((string) ($input['duration_minutes'] ?? ''));
        $duration = null;

        if ($durationRaw !== '') {
            if (preg_match('/^\d{1,3}$/', $durationRaw) !== 1 || (int) $durationRaw < 1 || (int) $durationRaw > self::MAX_DURATION) {
                $errors['duration_minutes'] = 'invalid';
            } else {
                $duration = (int) $durationRaw;
            }
        }

        $attemptsRaw = trim((string) ($input['max_attempts'] ?? '3'));
        $maxAttempts = 3;

        if (preg_match('/^\d{1,2}$/', $attemptsRaw) !== 1 || (int) $attemptsRaw < 1 || (int) $attemptsRaw > self::MAX_ATTEMPTS) {
            $errors['max_attempts'] = 'invalid';
        } else {
            $maxAttempts = (int) $attemptsRaw;
        }

        $passRaw = trim((string) ($input['pass_percent'] ?? '50'));
        $passPercent = 50;

        if (preg_match('/^\d{1,3}$/', $passRaw) !== 1 || (int) $passRaw < 0 || (int) $passRaw > 100) {
            $errors['pass_percent'] = 'invalid';
        } else {
            $passPercent = (int) $passRaw;
        }

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok'     => true,
            'values' => [
                'title_ar'         => $title,
                'description'      => $description,
                'duration_minutes' => $duration,
                'max_attempts'     => $maxAttempts,
                'pass_percent'     => $passPercent,
                'show_answers'     => self::truthy($input['show_answers'] ?? '1') ? 1 : 0,
                'is_published'     => self::truthy($input['is_published'] ?? '0') ? 1 : 0,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function normalizeQuestion(array $input): array
    {
        $errors = [];
        $prompt = trim((string) ($input['prompt'] ?? ''));

        if ($prompt === '') {
            $errors['prompt'] = 'required';
        } elseif (mb_strlen($prompt) > self::MAX_PROMPT) {
            $errors['prompt'] = 'too_long';
        }

        $type = (string) ($input['type'] ?? 'single');

        if (!isset(self::TYPES[$type])) {
            $errors['type'] = 'invalid';
        }

        $pointsRaw = trim((string) ($input['points'] ?? '1'));

        if (preg_match('/^\d{1,3}$/', $pointsRaw) !== 1 || (int) $pointsRaw < 1 || (int) $pointsRaw > self::MAX_POINTS) {
            $errors['points'] = 'invalid';
        }

        $options = [];

        if ($type === 'true_false') {
            $correctTf = (string) ($input['correct_tf'] ?? '1');

            if ($correctTf !== '1' && $correctTf !== '0') {
                $errors['options'] = 'invalid_options';
            } else {
                $options[] = ['label' => 'صح', 'correct' => $correctTf === '1'];
                $options[] = ['label' => 'خطأ', 'correct' => $correctTf === '0'];
            }
        } elseif (isset(self::TYPES[$type])) {
            $rawOptions = $input['options'] ?? [];
            $slotLabels = [];

            if (is_array($rawOptions)) {
                foreach ($rawOptions as $slot => $rawLabel) {
                    if (!is_int($slot) && !(is_string($slot) && preg_match('/^\d{1,2}$/', $slot) === 1)) {
                        continue;
                    }

                    if (!is_scalar($rawLabel) && $rawLabel !== null) {
                        continue;
                    }

                    $label = trim((string) $rawLabel);

                    if ($label !== '') {
                        $slotLabels[(int) $slot] = $label;
                    }
                }
            }

            $rawCorrect = $input['correct'] ?? [];
            $correctIndexes = [];

            if (is_array($rawCorrect)) {
                foreach ($rawCorrect as $index) {
                    if (is_int($index) || (is_string($index) && preg_match('/^\d{1,2}$/', $index) === 1)) {
                        $correctIndexes[] = (int) $index;
                    }
                }
            }

            $correctIndexes = array_values(array_unique($correctIndexes));
            $labelSlots = array_keys($slotLabels);

            if (count($slotLabels) < 2 || count($slotLabels) > self::MAX_OPTIONS) {
                $errors['options'] = 'invalid_options';
            } else {
                foreach ($slotLabels as $label) {
                    if (mb_strlen($label) > 500) {
                        $errors['options'] = 'invalid_options';
                        break;
                    }
                }

                foreach ($correctIndexes as $index) {
                    if (!in_array($index, $labelSlots, true)) {
                        $errors['options'] = 'invalid_options';
                        break;
                    }
                }

                if ($type === 'single' && count($correctIndexes) !== 1) {
                    $errors['options'] = 'single_correct';
                } elseif ($type === 'multiple' && count($correctIndexes) < 1) {
                    $errors['options'] = 'at_least_one_correct';
                }

                if (!isset($errors['options'])) {
                    foreach ($slotLabels as $slot => $label) {
                        $options[] = ['label' => $label, 'correct' => in_array($slot, $correctIndexes, true)];
                    }
                }
            }
        }

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok'     => true,
            'values' => [
                'prompt'  => $prompt,
                'type'    => $type,
                'points'  => (int) $pointsRaw,
                'options' => $options,
            ],
        ];
    }

    /**
     * @param mixed $value
     */
    private static function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value)
            && in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * @param mixed $value
     */
    private static function positiveId($value): ?int
    {
        $raw = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^[1-9]\d{0,15}$/', $raw) === 1 ? (int) $raw : null;
    }

    /** @return array{ok: false, reason: string} */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }

    /**
     * @param array<string, string> $errors
     * @return array{ok: false, reason: string, errors: array<string, string>}
     */
    private static function validation(array $errors): array
    {
        return ['ok' => false, 'reason' => 'validation', 'errors' => $errors];
    }
}
