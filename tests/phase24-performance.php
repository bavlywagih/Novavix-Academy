<?php

declare(strict_types=1);

/**
 * Phase 24 — realistic-scale performance benchmark on the isolated TEST DB.
 *
 *   php tests/phase24-performance.php
 *
 * Seeds a disposable dataset shaped like a busy academy (1000 students,
 * 10 instructors, 100 courses, 1000 lessons, 3000 enrollments, 10000 progress
 * rows, 200 assignments, 1600 submissions, 100 quizzes/500 attempts,
 * 5000 notifications, 300 course questions/answers), then times the real
 * Phase 24 / learning services against it and removes every row afterwards.
 *
 * Only runs when the connected database is named *_test.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database;
use App\Services\Assignments;
use App\Services\Goals;
use App\Services\LearningInsights;
use App\Services\LearningTimeline;
use App\Services\Notifications;
use App\Services\Search;

$passed = 0;
$failed = 0;

function perfCheck(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    echo ($condition ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

function perfExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<int, array<int, mixed>> $rows */
function batchInsert(string $table, array $columns, array $rows, int $chunk = 400): void
{
    $columnSql = implode(', ', $columns);
    $placeholderRow = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

    foreach (array_chunk($rows, $chunk) as $part) {
        $sql = 'INSERT INTO ' . $table . ' (' . $columnSql . ') VALUES '
            . implode(', ', array_fill(0, count($part), $placeholderRow));
        $params = [];
        foreach ($part as $row) {
            foreach ($row as $value) {
                $params[] = $value;
            }
        }
        Database::execute($sql, $params);
    }
}

$dbName = (string) Database::databaseName();
perfCheck('benchmark database is an isolated *_test database', str_ends_with($dbName, '_test') && $dbName !== '', $dbName);
if (!str_ends_with($dbName, '_test')) {
    exit(1);
}

$suffix = bin2hex(random_bytes(4));
$emailPrefix = 'phase24.perf.' . $suffix . '.';
$slugPrefix  = 'p24perf-' . $suffix . '-';
$baseCourses  = (int) Database::scalar('SELECT COUNT(*) FROM nv_courses');
$baseStudents = (int) Database::scalar('SELECT COUNT(DISTINCT e.user_id) FROM nv_course_enrollments e');
$started = microtime(true);

try {
    $studentRole    = (int) Database::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
    $instructorRole = (int) Database::scalar("SELECT id FROM nv_roles WHERE name = 'instructor'");
    perfExpect($studentRole > 0 && $instructorRole > 0, 'student/instructor roles exist');
    $hash = password_hash('PerfDrill12345!', PASSWORD_DEFAULT);

    $studentCount = 1000;
    $instructorCount = 10;
    $courseCount = 100;
    $lessonsPerCourse = 10;
    $studentIds = [];
    $instructorIds = [];
    $courseIds = [];

    Database::transaction(function () use (
        $suffix, $emailPrefix, $slugPrefix, $studentRole, $instructorRole, $hash,
        $studentCount, $instructorCount, $courseCount, $lessonsPerCourse,
        &$studentIds, &$instructorIds, &$courseIds
    ): void {
        /* ---------------------------------------------- users */
        $userRows = [];
        for ($i = 0; $i < $instructorCount; $i++) {
            $userRows[] = [$instructorRole, 'مدرب', 'أداء ' . $i, $emailPrefix . 'i' . $i . '@example.test', $hash, 'active'];
        }
        for ($i = 0; $i < $studentCount; $i++) {
            $userRows[] = [$studentRole, 'طالب', 'أداء ' . $i, $emailPrefix . 's' . $i . '@example.test', $hash, 'active'];
        }
        batchInsert('nv_users', ['role_id', 'first_name', 'last_name', 'email', 'password_hash', 'status'], $userRows, 500);
        $insertedUsers = Database::fetchAll(
            'SELECT id, email FROM nv_users WHERE email LIKE ? ORDER BY id',
            [$emailPrefix . '%']
        );
        foreach ($insertedUsers as $row) {
            $local = substr((string) $row['email'], strlen($emailPrefix));
            if (str_starts_with($local, 'i')) {
                $instructorIds[(int) substr($local, 1, -strlen('@example.test'))] = (int) $row['id'];
            } else {
                $studentIds[(int) substr($local, 1, -strlen('@example.test'))] = (int) $row['id'];
            }
        }
        perfExpect(count($studentIds) === $studentCount && count($instructorIds) === $instructorCount, 'users seeded');

        /* ---------------------------------------------- courses */
        $courseRows = [];
        for ($c = 0; $c < $courseCount; $c++) {
            $owner = $instructorIds[$c % $instructorCount];
            $courseRows[] = [
                'كورس الأداء ' . $suffix . ' ' . $c,
                $slugPrefix . $c,
                'ملخص الأداء',
                'وصف كورس الأداء',
                'beginner',
                'ساعة',
                '0.00',
                1,
                'published',
                $owner,
                $owner,
                $owner,
            ];
        }
        batchInsert('nv_courses', [
            'title_ar', 'slug', 'summary_ar', 'description_ar', 'level', 'duration',
            'price', 'is_free', 'status', 'instructor_id', 'created_by', 'updated_by',
        ], $courseRows, 100);
        $courseRowsDb = Database::fetchAll(
            'SELECT id, slug, instructor_id FROM nv_courses WHERE slug LIKE ? ORDER BY id',
            [$slugPrefix . '%']
        );
        foreach ($courseRowsDb as $row) {
            $index = (int) substr((string) $row['slug'], strlen($slugPrefix));
            $courseIds[$index] = (int) $row['id'];
        }
        perfExpect(count($courseIds) === $courseCount, 'courses seeded');

        /* ---------------------------------------------- sections + lessons */
        $sectionRows = [];
        foreach ($courseIds as $c => $courseId) {
            $sectionRows[] = [$courseId, 'قسم الأداء ' . $c, 10, $instructorIds[$c % $instructorCount], $instructorIds[$c % $instructorCount]];
        }
        batchInsert('nv_course_sections', ['course_id', 'title_ar', 'sort_order', 'created_by', 'updated_by'], $sectionRows, 100);
        $sectionIds = [];
        foreach (Database::fetchAll(
            'SELECT id, course_id FROM nv_course_sections WHERE course_id IN ('
            . implode(',', array_fill(0, count($courseIds), '?')) . ')',
            array_values($courseIds)
        ) as $row) {
            $sectionIds[(int) $row['course_id']] = (int) $row['id'];
        }

        $lessonRows = [];
        for ($c = 0; $c < $courseCount; $c++) {
            $courseId = $courseIds[$c];
            $owner = $instructorIds[$c % $instructorCount];
            for ($l = 0; $l < $lessonsPerCourse; $l++) {
                $lessonRows[] = [
                    $courseId,
                    $sectionIds[$courseId],
                    'درس الأداء ' . $suffix . ' ' . $c . '-' . $l,
                    'وصف الدرس',
                    'محتوى الدرس',
                    'text',
                    ($l + 1) * 10,
                    0,
                    1,
                    $owner,
                    $owner,
                ];
            }
        }
        batchInsert('nv_course_lessons', [
            'course_id', 'section_id', 'title_ar', 'description_ar', 'content', 'content_type',
            'sort_order', 'is_free', 'is_visible', 'created_by', 'updated_by',
        ], $lessonRows, 400);
        $lessonIds = [];
        foreach (Database::fetchAll(
            'SELECT id, course_id FROM nv_course_lessons WHERE course_id IN ('
            . implode(',', array_fill(0, count($courseIds), '?')) . ') ORDER BY id',
            array_values($courseIds)
        ) as $row) {
            $lessonIds[(int) $row['course_id']][] = (int) $row['id'];
        }
        perfExpect(count($lessonIds) === $courseCount, 'lessons seeded');

        /* ---------------------------------------------- enrollments */
        $enrollments = [];
        $courseStudents = [];
        for ($s = 0; $s < $studentCount; $s++) {
            $sid = $studentIds[$s];
            foreach ([0, 1, 2] as $offset) {
                $c = ($s + $offset) % $courseCount;
                $courseId = $courseIds[$c];
                $enrollments[] = [$sid, $courseId, 'active', 'self', '2026-12-12 09:00:00', null];
                $courseStudents[$c][] = $sid;
            }
        }
        batchInsert('nv_course_enrollments', ['user_id', 'course_id', 'status', 'source', 'last_activity_at', 'completed_at'], $enrollments, 500);
        perfExpect(count($enrollments) === 3000, 'enrollments seeded');

        /* ---------------------------------------------- progress (10000 rows) */
        $progressRows = [];
        foreach ($enrollments as $index => $enrollment) {
            [$userId, $courseId] = $enrollment;
            $c = array_search($courseId, $courseIds, true);
            $rowsForEnrollment = $index < 1000 ? 4 : 3;
            for ($j = 0; $j < $rowsForEnrollment; $j++) {
                $completedAt = $j <= ($index % 3) ? '2026-12-0' . (1 + ($j % 4)) . ' 10:00:00' : null;
                $progressRows[] = [$userId, $courseId, $lessonIds[$courseId][$j], 120 + $j * 30, $completedAt];
            }
        }
        perfExpect(count($progressRows) === 10000, 'progress row plan is 10000');
        batchInsert('nv_lesson_progress', ['user_id', 'course_id', 'lesson_id', 'position_seconds', 'completed_at'], $progressRows, 500);

        /* ---------------------------------------------- assignments + submissions */
        $assignmentRows = [];
        for ($c = 0; $c < $courseCount; $c++) {
            $owner = $instructorIds[$c % $instructorCount];
            $assignmentRows[] = [
                $courseIds[$c], 'واجب الأداء ' . $suffix . ' ' . $c . ' (1)', 'سلّم ملف PDF', 'pdf,jpg', 5, 1, 100,
                '2026-12-01 23:59:00', 1, $owner,
            ];
            $assignmentRows[] = [
                $courseIds[$c], 'واجب الأداء ' . $suffix . ' ' . $c . ' (2)', 'سلّم ملف PDF', 'pdf,jpg', 5, 1, 100,
                '2026-12-25 23:59:00', 1, $owner,
            ];
        }
        batchInsert('nv_assignments', [
            'course_id', 'title_ar', 'instructions_ar', 'allowed_types', 'max_file_mb',
            'allow_resubmission', 'max_score', 'due_at', 'is_published', 'created_by',
        ], $assignmentRows, 200);
        $assignmentRowsDb = Database::fetchAll(
            'SELECT id, course_id FROM nv_assignments WHERE course_id IN ('
            . implode(',', array_fill(0, count($courseIds), '?')) . ') ORDER BY id',
            array_values($courseIds)
        );
        $submissionRows = [];
        $assignmentsByCourse = [];
        foreach ($assignmentRowsDb as $row) {
            $assignmentsByCourse[(int) $row['course_id']][] = (int) $row['id'];
        }
        foreach ($courseIds as $c => $courseId) {
            $students = array_slice($courseStudents[$c] ?? [], 0, 8);
            foreach ($assignmentsByCourse[$courseId] ?? [] as $aIndex => $assignmentId) {
                foreach ($students as $k => $sid) {
                    $graded = ($k + $aIndex) % 3 !== 0;
                    $submissionRows[] = [
                        $assignmentId,
                        $sid,
                        1,
                        $graded ? 'graded' : 'submitted',
                        $graded ? (60 + (($k * 7 + $aIndex * 11) % 40)) : null,
                        $graded ? 'ملاحظات الأداء' : null,
                        $aIndex === 0 ? '2026-12-05 10:00:00' : '2026-12-10 10:00:00',
                        $graded ? $instructorIds[$c % $instructorCount] : null,
                        $graded ? '2026-12-11 10:00:00' : null,
                    ];
                }
            }
        }
        batchInsert('nv_assignment_submissions', [
            'assignment_id', 'user_id', 'attempt_no', 'status', 'score', 'feedback',
            'submitted_at', 'graded_by', 'graded_at',
        ], $submissionRows, 400);

        /* ---------------------------------------------- quizzes + attempts */
        $quizRows = [];
        for ($c = 0; $c < $courseCount; $c++) {
            $quizRows[] = [$courseIds[$c], 'اختبار الأداء ' . $suffix . ' ' . $c, '', null, 3, 50, 1, 1, $instructorIds[$c % $instructorCount]];
        }
        batchInsert('nv_quizzes', [
            'course_id', 'title_ar', 'description', 'duration_minutes', 'max_attempts',
            'pass_percent', 'show_answers', 'is_published', 'created_by',
        ], $quizRows, 100);
        $quizIds = [];
        foreach (Database::fetchAll(
            'SELECT id, course_id FROM nv_quizzes WHERE course_id IN ('
            . implode(',', array_fill(0, count($courseIds), '?')) . ') ORDER BY id',
            array_values($courseIds)
        ) as $row) {
            $quizIds[(int) $row['course_id']] = (int) $row['id'];
        }
        $quizQuestionRows = [];
        foreach ($quizIds as $courseId => $quizId) {
            for ($q = 0; $q < 5; $q++) {
                $quizQuestionRows[] = [$quizId, 'سؤال اختبار الأداء ' . $suffix . ' ' . $courseId . '-' . $q, 'single', 2, ($q + 1) * 10];
            }
        }
        batchInsert('nv_quiz_questions', ['quiz_id', 'prompt', 'type', 'points', 'sort_order'], $quizQuestionRows, 400);
        $attemptRows = [];
        foreach ($courseIds as $c => $courseId) {
            $students = array_slice($courseStudents[$c] ?? [], 0, 5);
            $quizId = $quizIds[$courseId];
            foreach ($students as $k => $sid) {
                $percent = 60 + (($c + $k * 5) % 41);
                $attemptRows[] = [$quizId, $sid, 1, 'submitted', (int) round($percent / 10), 10, $percent, $percent >= 50 ? 1 : 0, '2026-12-12 12:00:00'];
            }
        }
        batchInsert('nv_quiz_attempts', [
            'quiz_id', 'user_id', 'attempt_no', 'status', 'score', 'max_score', 'percent', 'passed', 'submitted_at',
        ], $attemptRows, 400);

        /* ---------------------------------------------- notifications + questions */
        $notificationRows = [];
        for ($s = 0; $s < $studentCount; $s++) {
            $sid = $studentIds[$s];
            for ($n = 0; $n < 5; $n++) {
                $notificationRows[] = [
                    $sid,
                    $n % 2 === 0 ? 'assignment' : 'quiz',
                    'إشعار الأداء ' . $suffix,
                    'نص إشعار الأداء',
                    'student/assignments',
                    'p24perf.' . $suffix . '.' . $s . '.' . $n,
                    $n >= 2 ? '2026-12-12 08:00:00' : null,
                ];
            }
        }
        batchInsert('nv_notifications', ['user_id', 'type', 'title_ar', 'body_ar', 'url', 'dedupe_key', 'read_at'], $notificationRows, 500);

        $questionRows = [];
        $answerRows = [];
        $questionMeta = [];
        for ($c = 0; $c < $courseCount; $c++) {
            $courseId = $courseIds[$c];
            $student = ($courseStudents[$c] ?? [])[0] ?? $studentIds[0];
            for ($q = 0; $q < 3; $q++) {
                $questionRows[] = [$courseId, $student, 'سؤال الأداء ' . $suffix . ' ' . $c . '-' . $q, 'open'];
                $questionMeta[] = $instructorIds[$c % $instructorCount];
            }
        }
        batchInsert('nv_course_questions', ['course_id', 'user_id', 'body', 'status'], $questionRows, 300);
        foreach (Database::fetchAll(
            'SELECT id FROM nv_course_questions WHERE course_id IN ('
            . implode(',', array_fill(0, count($courseIds), '?')) . ') ORDER BY id',
            array_values($courseIds)
        ) as $index => $row) {
            $answerRows[] = [(int) $row['id'], $questionMeta[$index] ?? $studentIds[0], 'إجابة الأداء ' . $suffix];
        }
        batchInsert('nv_course_answers', ['question_id', 'user_id', 'body'], $answerRows, 300);
    });

    $insertSeconds = round(microtime(true) - $started, 2);
    perfCheck('fixture seeded inside a transaction', $insertSeconds < 60, $insertSeconds . 's');

    $expected = [
        'nv_users'                  => 1010,
        'nv_courses'                => 100,
        'nv_course_enrollments'     => 3000,
        'nv_lesson_progress'        => 10000,
        'nv_assignment_submissions' => 1600,
        'nv_notifications'          => 5000,
        'nv_quiz_attempts'          => 500,
    ];
    foreach ($expected as $table => $minRows) {
        $count = (int) Database::scalar('SELECT COUNT(*) FROM ' . $table);
        perfCheck('dataset includes ' . $table, $count >= $minRows, 'rows=' . $count . ' (expected >= ' . $minRows . ')');
    }

    /* ------------------------------------------------ benchmarks */

    $timed = static function (string $label, callable $fn, int $budgetMs, callable $assert) use ($suffix, $courseIds, $instructorIds, $studentIds): void {        $samples = [];
        $result = null;
        for ($run = 0; $run < 3; $run++) {
            $t0 = microtime(true);
            try {
                $result = $fn();
            } catch (Throwable $exception) {
                perfCheck($label, false, 'threw ' . $exception->getMessage());
                return;
            }
            $samples[] = (microtime(true) - $t0) * 1000;
        }
        sort($samples);
        $median = $samples[1];
        $max = $samples[2];
        $problem = $assert($result);
        perfCheck($label, $problem === '' && $median <= $budgetMs,
            'median=' . round($median, 1) . 'ms max=' . round($max, 1) . 'ms budget=' . $budgetMs . 'ms'
            . ($problem !== '' ? ' (' . $problem . ')' : ''));
    };

    $perfInstructor = $instructorIds[0];
    $perfStudent = $studentIds[0];

    $timed('admin analytics over 100 courses / 1000 students / 10000 progress', static function () {
        return LearningInsights::forAdmin();
    }, 5000, static function ($r) use ($baseCourses, $baseStudents): string {
        $expectedCourses = $baseCourses + 100;
        $expectedStudents = $baseStudents + 1000;
        if (($r['metrics']['courses'] ?? null) !== $expectedCourses) return 'courses=' . json_encode($r['metrics']['courses'] ?? null) . ' expected ' . $expectedCourses;
        if (($r['metrics']['students'] ?? null) !== $expectedStudents) return 'students=' . json_encode($r['metrics']['students'] ?? null) . ' expected ' . $expectedStudents;
        if ((int) ($r['metrics']['active_students'] ?? 0) < 1000) return 'active=' . json_encode($r['metrics']['active_students'] ?? null);
        if (($r['metrics']['submission_rate'] ?? null) === null) return 'submission_rate missing';
        if (($r['metrics']['avg_quiz_score'] ?? null) === null) return 'avg_quiz_score missing';
        if (count($r['most_viewed'] ?? []) === 0 || count($r['dropoff'] ?? []) === 0) return 'most_viewed/dropoff empty';
        return '';
    });

    $timed('instructor analytics scoped to 10 owned courses', static function () use ($perfInstructor) {
        return LearningInsights::forInstructor($perfInstructor);
    }, 3000, static function ($r): string {
        if (count($r['courses'] ?? []) !== 10) return 'courses=' . count($r['courses'] ?? []);
        if ((int) ($r['metrics']['students'] ?? 0) <= 0) return 'students empty';
        if (count($r['most_viewed'] ?? []) === 0) return 'most_viewed empty';
        return '';
    });

    $timed('student activity timeline (aggregate + page) for a 3-course student', static function () use ($perfStudent) {
        return LearningTimeline::page($perfStudent, 'all', 1);
    }, 2000, static function ($r): string {
        if (count($r['items'] ?? []) === 0) return 'no items';
        if ((int) ($r['pagination']['total'] ?? 0) < 10) return 'total=' . json_encode($r['pagination']['total'] ?? null);
        return '';
    });

    $timed('notification center page + unread filters', static function () use ($perfStudent) {
        return Notifications::page($perfStudent, 1, 15, ['type' => '', 'status' => 'all']);
    }, 1500, static function ($r): string {
        if (count($r['items'] ?? []) !== 5) return 'items=' . count($r['items'] ?? []);
        if ((int) ($r['unread'] ?? 0) !== 2) return 'unread=' . json_encode($r['unread'] ?? null);
        return '';
    });

    $timed('student assignments list across 3 enrolled courses', static function () use ($perfStudent) {
        return Assignments::studentList($perfStudent);
    }, 2000, static function ($r): string {
        $items = $r['items'] ?? $r;
        return count($items) === 6 ? '' : 'items=' . count($items);
    });

    $timed('user-aware question search (enrollment-scoped)', static function () use ($perfStudent, $suffix) {
        return Search::run('سؤال الأداء ' . $suffix, ['type' => 'questions'], 1, $perfStudent);
    }, 1500, static function ($r): string {
        $total = (int) ($r['groups']['questions']['total'] ?? 0);
        return $total === 9 ? '' : 'total=' . $total;
    });

    $timed('lesson search over 1000 lessons', static function () use ($perfStudent, $suffix) {
        return Search::run('درس الأداء ' . $suffix, ['type' => 'lessons'], 1, $perfStudent);
    }, 2000, static function ($r): string {
        $total = (int) ($r['groups']['lessons']['total'] ?? 0);
        return $total > 0 ? '' : 'no lessons matched';
    });

    $timed('weekly goal progress aggregation', static function () use ($perfStudent) {
        return Goals::progress($perfStudent, null);
    }, 1000, static function ($r): string {
        return isset($r['lessons'], $r['minutes'], $r['lessons_percent']) ? '' : 'missing keys';
    });

    perfCheck('peak memory stayed under 256 MB', memory_get_peak_usage(true) < 256 * 1024 * 1024,
        round(memory_get_peak_usage(true) / 1048576, 1) . ' MB');
} catch (Throwable $exception) {
    perfCheck('performance benchmark completed', false, $exception->getMessage());
} finally {
    try {
        Database::execute('DELETE FROM nv_courses WHERE slug LIKE ?', [$slugPrefix . '%']);
        Database::execute('DELETE FROM nv_users WHERE email LIKE ?', [$emailPrefix . '%']);
    } catch (Throwable $exception) {
        perfCheck('fixture cleanup ran', false, $exception->getMessage());
    }

    $leftUsers = (int) Database::scalar('SELECT COUNT(*) FROM nv_users WHERE email LIKE ?', [$emailPrefix . '%']);
    $leftCourses = (int) Database::scalar('SELECT COUNT(*) FROM nv_courses WHERE slug LIKE ?', [$slugPrefix . '%']);
    $leftNotifications = (int) Database::scalar('SELECT COUNT(*) FROM nv_notifications WHERE dedupe_key LIKE ?', ['p24perf.' . $suffix . '.%']);
    $leftAssignments = (int) Database::scalar('SELECT COUNT(*) FROM nv_assignments WHERE title_ar LIKE ?', ['%' . $suffix . '%']);
    $leftQuizzes = (int) Database::scalar('SELECT COUNT(*) FROM nv_quizzes WHERE title_ar LIKE ?', ['%' . $suffix . '%']);
    perfCheck('all benchmark rows cleaned up',
        $leftUsers === 0 && $leftCourses === 0 && $leftNotifications === 0 && $leftAssignments === 0 && $leftQuizzes === 0,
        'users=' . $leftUsers . ' courses=' . $leftCourses . ' notifications=' . $leftNotifications
        . ' assignments=' . $leftAssignments . ' quizzes=' . $leftQuizzes);
}

echo str_repeat('-', 72) . PHP_EOL;
echo 'Phase 24 performance benchmark: ' . $passed . ' passed, ' . $failed . ' failed.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
