<?php

declare(strict_types=1);

/**
 * Phase 22 — course student management (service layer).
 *
 * Run: php tests/phase22-students.php
 *
 * Creates its own disposable fixture in the isolated *_test database through
 * tests/phase22-students-fixture.php and removes it afterwards, including a
 * 1000-student bulk set used for the performance checks.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Services\CourseStudents;

$results = [];

function p22Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p22Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p22Fixture(string $action = 'create', int $bulk = 0): string
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/phase22-students-fixture.php') . ' ' . $action;
    if ($bulk > 0) {
        $cmd .= ' ' . $bulk;
    }
    $output = [];
    $code = 0;
    exec($cmd . ' 2>&1', $output, $code);
    if ($code !== 0) {
        throw new RuntimeException('fixture ' . $action . ' failed: ' . implode(' | ', $output));
    }

    return implode("\n", $output);
}

$stateFile = __DIR__ . '/storage/phase22-students-fixture.json';
$state = [];

try {
    p22Fixture('create');
    $state = (array) json_decode((string) file_get_contents($stateFile), true);
    $courseId = (int) $state['course_ids'][0];
    $otherCourseId = (int) $state['other_course_ids'][0];
    $students = (array) $state['student_ids'];

    // Warm the per-request cache once after every mutation below.
    CourseStudents::course($courseId);

    p22Check('list returns only students enrolled in this course', static function () use ($courseId, $students) {
        $list = CourseStudents::list($courseId, ['per_page' => '100']);
        p22Expect($list['total'] === 6, 'expected 6 students, got ' . $list['total']);
        $ids = array_map(static fn (array $row): int => (int) $row['user_id'], $list['items']);
        p22Expect(!in_array((int) $students['other'], $ids, true), 'student of another course leaked');
        p22Expect(count(array_unique($ids)) === count($ids), 'duplicate rows');

        return $list['total'] . ' students';
    });

    p22Check('classification follows the documented rules', static function () use ($courseId, $students) {
        $list = CourseStudents::list($courseId, ['per_page' => '100']);
        $byUser = [];
        foreach ($list['items'] as $row) {
            $byUser[(int) $row['user_id']] = $row;
        }

        $expected = [
            'active' => CourseStudents::STATE_ACTIVE,
            'done' => CourseStudents::STATE_COMPLETED,
            'inactive' => CourseStudents::STATE_INACTIVE,
            'low' => CourseStudents::STATE_LOW_ACTIVITY,
            'fresh' => CourseStudents::STATE_NOT_STARTED,
        ];
        foreach ($expected as $key => $state) {
            $row = $byUser[(int) $students[$key]] ?? null;
            p22Expect($row !== null, 'missing row ' . $key);
            p22Expect($row['state'] === $state, $key . ' state=' . $row['state'] . ' expected ' . $state);
        }

        return 'active/completed/low/inactive/not_started';
    });

    p22Check('progress, completion and watch values match stored data', static function () use ($courseId, $students) {
        $list = CourseStudents::list($courseId, ['per_page' => '100']);
        $byUser = [];
        foreach ($list['items'] as $row) {
            $byUser[(int) $row['user_id']] = $row;
        }

        $active = $byUser[(int) $students['active']];
        p22Expect((int) $active['percent'] === 25, 'active percent ' . $active['percent']);
        p22Expect((int) $active['completed_lessons'] === 1, 'active completed ' . $active['completed_lessons']);
        p22Expect((int) $active['started_lessons'] === 2, 'active started ' . $active['started_lessons']);
        p22Expect((int) $active['not_started_lessons'] === 2, 'active not started ' . $active['not_started_lessons']);
        p22Expect((int) $active['watched_seconds'] === 250, 'active watch ' . $active['watched_seconds']);
        p22Expect(str_starts_with((string) $active['last_learning_at'], date('Y-m-d')), 'active last learning ' . $active['last_learning_at']);

        $done = $byUser[(int) $students['done']];
        p22Expect((int) $done['percent'] === 100 && (bool) $done['completed'] === true, 'done row');
        p22Expect((int) $done['completed_lessons'] === 4 && (int) $done['not_started_lessons'] === 0, 'done lesson counts');

        $fresh = $byUser[(int) $students['fresh']];
        p22Expect((int) $fresh['percent'] === 0 && (int) $fresh['started_lessons'] === 0, 'fresh row');
        p22Expect($fresh['evidence'] === false, 'fresh evidence');

        return '25%/100%/0%';
    });

    p22Check('filters, search and adjustable thresholds work', static function () use ($courseId, $students) {
        $completed = CourseStudents::list($courseId, ['class' => 'completed']);
        p22Expect($completed['filtered'] === 1 && (int) $completed['items'][0]['user_id'] === (int) $students['done'], 'completed filter');

        $notStarted = CourseStudents::list($courseId, ['class' => 'not_started']);
        p22Expect($notStarted['filtered'] === 1 && (int) $notStarted['items'][0]['user_id'] === (int) $students['fresh'], 'not_started filter');

        $search = CourseStudents::list($courseId, ['q' => 'مكتمل']);
        p22Expect($search['filtered'] === 1 && (int) $search['items'][0]['user_id'] === (int) $students['done'], 'search');

        $low = CourseStudents::list($courseId, ['class' => 'low_progress', 'low' => '35']);
        $ids = array_map(static fn (array $row): int => (int) $row['user_id'], $low['items']);
        p22Expect(in_array((int) $students['active'], $ids, true), '25% must be low progress when low=35');

        $near = CourseStudents::list($courseId, ['class' => 'near_completion', 'near' => '55']);
        p22Expect($near['filtered'] === 1 && (int) $near['items'][0]['user_id'] === (int) $students['nearly'], 'near completion with near=55');

        $days = CourseStudents::list($courseId, ['days' => '5']);
        $byUser = [];
        foreach ($days['items'] as $row) {
            $byUser[(int) $row['user_id']] = $row['state'];
        }
        p22Expect($byUser[(int) $students['low']] === CourseStudents::STATE_INACTIVE, 'low becomes inactive when days=5');

        return 'class/search/low/near/days';
    });

    p22Check('detail timeline is newest first and uses real events only', static function () use ($courseId, $students) {
        $detail = CourseStudents::detail($courseId, (int) $students['active']);
        p22Expect($detail !== null, 'detail null');
        p22Expect((int) $detail['student']['percent'] === 25, 'detail percent');
        p22Expect((int) $detail['student']['watched_seconds'] === 250, 'detail watch');
        p22Expect((int) $detail['last_position'] === 250, 'detail last position');
        p22Expect(($detail['last_position_source'] ?? '') === 'watch', 'last position source');
        p22Expect((int) $detail['participation']['questions'] === 1, 'questions count');
        p22Expect((int) $detail['participation']['answers_given'] === 1, 'answers count');
        p22Expect(is_array($detail['participation']['review']), 'review missing');

        $timeline = $detail['timeline'];
        $times = array_map(static fn (array $event): int => (int) strtotime((string) $event['at']), $timeline);
        for ($i = 1; $i < count($times); $i++) {
            p22Expect($times[$i] <= $times[$i - 1], 'timeline not sorted newest first at ' . $i);
        }
        $types = array_column($timeline, 'type');
        p22Expect(in_array('enrolled', $types, true), 'enrolled event missing');
        p22Expect(in_array('lesson_completed', $types, true), 'lesson_completed event missing');
        p22Expect(in_array('question', $types, true), 'question event missing');
        p22Expect(in_array('review', $types, true), 'review event missing');
        p22Expect(!in_array('lesson_opened', $types, true), 'fabricated event type');

        return count($timeline) . ' events';
    });

    p22Check('detail is scoped to the exact course', static function () use ($courseId, $students) {
        $leak = CourseStudents::detail($courseId, (int) $students['other']);
        p22Expect($leak === null, 'student of another course returned a detail row');
        $missing = CourseStudents::detail($courseId, 999999999);
        p22Expect($missing === null, 'unknown student returned a detail row');

        return 'cross-course 404';
    });

    p22Check('dashboard counts are mutually exclusive and real', static function () use ($courseId) {
        $dash = CourseStudents::dashboard($courseId);
        p22Expect($dash['available'] === true, 'dashboard unavailable');
        $m = $dash['metrics'];
        p22Expect((int) $m['students'] === 6, 'students ' . $m['students']);
        p22Expect((int) $m['completed'] === 1, 'completed ' . $m['completed']);
        p22Expect((int) $m['not_started'] === 1, 'not_started ' . $m['not_started']);
        p22Expect((int) $m['active'] === 2, 'active ' . $m['active']);
        p22Expect((int) $m['low_activity'] === 1, 'low_activity ' . $m['low_activity']);
        p22Expect((int) $m['inactive'] === 1, 'inactive ' . $m['inactive']);
        p22Expect((int) $m['unknown'] === 0, 'unknown ' . $m['unknown']);
        $sum = (int) $m['completed'] + (int) $m['not_started'] + (int) $m['active']
            + (int) $m['low_activity'] + (int) $m['inactive'] + (int) $m['unknown'];
        p22Expect($sum === (int) $m['students'], 'state buckets do not sum to students');
        p22Expect((float) $m['avg_progress'] === 33.3, 'avg progress ' . $m['avg_progress']);
        p22Expect((int) $m['started_unfinished'] === 4, 'started_unfinished ' . $m['started_unfinished']);
        p22Expect(is_array($dash['stalls']) && $dash['stalls'] !== [], 'stalled lessons missing');
        p22Expect(is_array($dash['lessons']) && $dash['watch_available'] === true, 'lesson watch table missing');

        return json_encode($m);
    });

    p22Check('export rows follow the selected filter', static function () use ($courseId, $students) {
        $rows = CourseStudents::exportRows($courseId, ['class' => 'completed']);
        p22Expect(count($rows) === 1 && (int) $rows[0]['user_id'] === (int) $students['done'], 'completed export rows');
        $all = CourseStudents::exportRows($courseId, []);
        p22Expect(count($all) === 6, 'all export rows ' . count($all));
        $search = CourseStudents::exportRows($courseId, ['q' => 'نشط']);
        p22Expect(count($search) >= 1, 'search export rows');

        return count($all) . ' rows';
    });

    p22Check('instructor ownership and role denials', static function () use ($courseId, $otherCourseId, $state) {
        $owner = ['id' => (int) $state['instructor_id'], 'role_name' => 'instructor'];
        $other = ['id' => (int) $state['other_instructor_id'], 'role_name' => 'instructor'];
        $student = ['id' => (int) $state['student_ids']['active'], 'role_name' => 'student'];

        p22Expect(CourseStudents::canView($courseId, $owner) === true, 'owner denied');
        p22Expect(CourseStudents::canView($otherCourseId, $owner) === false, 'other course allowed');
        p22Expect(CourseStudents::canView($otherCourseId, $other) === true, 'other owner denied');
        p22Expect(CourseStudents::canView($courseId, ['id' => (int) $state['super_id'], 'role_name' => 'super_admin']) === true, 'super denied');
        p22Expect(CourseStudents::canView($courseId, $student) === false, 'student allowed');
        p22Expect(CourseStudents::canView($courseId, null) === false, 'guest allowed');
        p22Expect(CourseStudents::canView(0, $owner) === false, 'zero course allowed');

        return 'owner/other/super/student/guest';
    });

    p22Check('performance with 1000 extra enrolled students', static function () use ($courseId) {
        p22Fixture('bulk', 1000);
        CourseStudents::flush();

        $t = microtime(true);
        $page1 = CourseStudents::list($courseId, ['per_page' => '20', 'page' => '1']);
        $listMs = (microtime(true) - $t) * 1000;
        p22Expect($page1['total'] === 1006, 'bulk total ' . $page1['total']);
        p22Expect($page1['pages'] === 51, 'bulk pages ' . $page1['pages']);
        p22Expect(count($page1['items']) === 20, 'page size');

        $t = microtime(true);
        $last = CourseStudents::list($courseId, ['per_page' => '20', 'page' => (string) $page1['pages']]);
        $lastMs = (microtime(true) - $t) * 1000;
        p22Expect(count($last['items']) === 6, 'last page remainder ' . count($last['items']));

        $t = microtime(true);
        $search = CourseStudents::list($courseId, ['q' => 'أداء 777']);
        $searchMs = (microtime(true) - $t) * 1000;
        p22Expect($search['filtered'] === 1, 'bulk search ' . $search['filtered']);

        $t = microtime(true);
        $dash = CourseStudents::dashboard($courseId);
        $dashMs = (microtime(true) - $t) * 1000;
        p22Expect((int) $dash['metrics']['students'] === 1006, 'bulk dashboard students');

        $t = microtime(true);
        $export = CourseStudents::exportRows($courseId, ['class' => 'completed']);
        $exportMs = (microtime(true) - $t) * 1000;
        p22Expect(count($export) >= 143, 'bulk completed rows ' . count($export));

        $budget = 2000.0;
        p22Expect($listMs < $budget, 'list too slow: ' . round($listMs) . 'ms');
        p22Expect($lastMs < $budget, 'last page too slow: ' . round($lastMs) . 'ms');
        p22Expect($searchMs < $budget, 'search too slow: ' . round($searchMs) . 'ms');
        p22Expect($dashMs < $budget, 'dashboard too slow: ' . round($dashMs) . 'ms');
        p22Expect($exportMs < $budget, 'export too slow: ' . round($exportMs) . 'ms');

        return sprintf('list %dms, last %dms, search %dms, dash %dms, export %dms', round($listMs), round($lastMs), round($searchMs), round($dashMs), round($exportMs));
    });
} finally {
    p22Fixture('cleanup');
}

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 22 student management (service)' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'] . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
