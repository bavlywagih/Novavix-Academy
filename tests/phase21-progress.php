<?php

declare(strict_types=1);

/**
 * Phase 21 SP6 — measured watch progress, per-lesson display data and the
 * auto-completion rule.
 *
 * Run: NV_CONFIG_FILE="<project>/config/config.test.php" C:\xampp\php\php.exe tests/phase21-progress.php
 *
 * Test database only. Nothing here touches the runtime schema; the threshold is a
 * row in nv_settings and is restored at the end.
 *
 * What these checks pin down:
 *   - watched seconds are banked from heartbeat deltas under the anti-cheat pace,
 *     so a single "position = end" request can never finish a lesson;
 *   - auto-completion uses that measured percentage against a site setting;
 *   - lessonState()/watchMap() expose the same number the UI renders;
 *   - the setting cannot be written by a non-manager and rejects bad values.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Core\Settings;
use App\Services\LearningRules;
use App\Services\StudentLearning;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];
$setupError = null;

$created = [
    'users' => [],
    'courses' => [],
    'lessons' => [],
    'sections' => [],
];

function p21pCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p21pExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p21pRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p21pExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p21pUser(int $roleId, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId, 'طالب', 'التقدّم', $email, password_hash('Phase21Progress12345!', PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $GLOBALS['created']['users'][] = $id;

    return $id;
}

/**
 * Published course with $count lessons. $duration is written to the lesson row
 * (null keeps the lesson media-less until a client reports a duration).
 *
 * @return array{id: int, lessons: array<int, int>}
 */
function p21pCourse(string $slug, int $count, int $instructorId, int $adminId, ?int $duration): array
{
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, "published", ?, ?, ?)',
        ['تقدّم ' . $slug, $slug, 'ملخص', 'وصف', 'beginner', '2 hours', '0.00', 1, $instructorId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();
    $GLOBALS['created']['courses'][] = $courseId;

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order) VALUES (?, ?, 0)',
        [$courseId, 'قسم']
    );
    $sectionId = (int) DB::lastInsertId();
    $GLOBALS['created']['sections'][] = $sectionId;

    $lessons = [];

    for ($i = 1; $i <= $count; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, content_type, duration_seconds,
                                            is_visible, is_free)
             VALUES (?, ?, ?, "video", ?, 1, 1)',
            [$courseId, $sectionId, 'درس ' . $i, $duration]
        );
        $lessons[]          = (int) DB::lastInsertId();
        $GLOBALS['created']['lessons'][] = $lessons[count($lessons) - 1];
    }

    return ['id' => $courseId, 'lessons' => $lessons];
}

function p21pEnroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, "self", NOW())
         ON DUPLICATE KEY UPDATE status = VALUES(status)',
        [$userId, $courseId, StudentLearning::ENROLLMENT_ACTIVE]
    );
}

/**
 * Bank $seconds of watching on one lesson the way the player does: paced steps of
 * $step seconds. Returns the payload in which the lesson flipped to complete (or
 * the last one), because that is the response the UI has to react to.
 *
 * @return array<string, mixed>
 */
function p21pWatch(int $userId, int $lessonId, int $seconds, int $duration, int $step = 5): array
{
    $result = ['ok' => false];
    $flip   = null;
    $banked = 0;
    $guards = 0;

    while ($banked < $seconds && $guards++ < 400) {
        $chunk   = min($step, $seconds - $banked);
        $banked += $chunk;
        $result  = StudentLearning::savePosition($userId, $lessonId, $banked, $chunk, $duration, 'media-1');

        if (($result['auto_completed'] ?? false) === true && $flip === null) {
            $flip = $result;
            // The rule fired mid-sequence; keep banking so the caller can also
            // assert that a second flip never happens.
        }
    }

    if ($flip !== null) {
        $flip['subsequent_calls'] = $result;
    }

    return $flip ?? $result;
}

function p21pSetThreshold(string $value): void
{
    Settings::set(LearningRules::KEY, $value, 'int', 'learning', 'test override');
    Settings::flush();
}

function p21pCompleted(int $userId, int $lessonId): bool
{
    return (int) DB::scalar(
        'SELECT COALESCE(completed_at IS NOT NULL, 0) FROM nv_lesson_progress WHERE user_id = ? AND lesson_id = ? LIMIT 1',
        [$userId, $lessonId]
    ) === 1;
}

try {
    $adminId      = p21pUser(p21pRoleId('admin'), 'p21pg-admin@example.test');
    $instructorId = p21pUser(p21pRoleId('instructor'), 'p21pg-inst@example.test');
    $studentId    = p21pUser(p21pRoleId('student'), 'p21pg-student@example.test');
    $otherId      = p21pUser(p21pRoleId('student'), 'p21pg-other@example.test');

    $media   = p21pCourse('p21pg-media', 4, $instructorId, $adminId, 100);
    $silent  = p21pCourse('p21pg-silent', 1, $instructorId, $adminId, null);

    p21pEnroll($studentId, $media['id']);
    p21pEnroll($studentId, $silent['id']);
    p21pEnroll($otherId, $media['id']);
} catch (Throwable $exception) {
    $setupError = 'SETUP FAIL: ' . $exception->getMessage();
}

if ($setupError !== null) {
    echo $setupError . "\n";
    exit(1);
}

/* ------------------------------------------------------------------ running */

p21pCheck('the original threshold is 90% and comes from settings', function (): void {
    p21pExpect(!DB::fetch('SELECT id FROM nv_settings WHERE setting_key = ?', [LearningRules::KEY]),
        'a leftover threshold row survived the previous run');
    p21pExpect(LearningRules::autoCompletePercent() === 90, 'default is ' . LearningRules::autoCompletePercent());
});

p21pCheck('one "position = end" request cannot credit the whole video', function () use ($studentId, $media): string {
    $lesson = $media['lessons'][0];
    $result = StudentLearning::savePosition($studentId, $lesson, 99, 90, 100, 'media-1');

    p21pExpect(($result['ok'] ?? false) === true, 'savePosition failed: ' . json_encode($result));
    p21pExpect($result['watched_seconds'] === 15, 'banked ' . $result['watched_seconds'] . 's, expected the 15s first allowance');
    p21pExpect($result['watch_percent'] === 15, 'percent ' . $result['watch_percent']);
    p21pExpect(($result['completed'] ?? true) === false, 'the lesson completed from a seek');
    p21pExpect(!p21pCompleted($studentId, $lesson), 'a completed_at row was written');

    return '15/100% banked from a 90s claim';
});

p21pCheck('paced heartbeats reach the threshold and auto-complete the lesson', function () use ($studentId, $media): string {
    $lesson = $media['lessons'][0];
    $result = p21pWatch($studentId, $lesson, 90, 100);

    p21pExpect(($result['ok'] ?? false) === true, 'savePosition failed');
    p21pExpect($result['watch_percent'] >= 90, 'percent stopped at ' . $result['watch_percent']);
    p21pExpect(($result['auto_completed'] ?? false) === true, 'no auto-completion flag: ' . json_encode($result));
    p21pExpect(($result['completed'] ?? false) === true, 'completed flag missing');
    p21pExpect(p21pCompleted($studentId, $lesson), 'completed_at never reached the database');
    p21pExpect(is_array($result['progress'] ?? null), 'progress payload missing');
    p21pExpect((int) ($result['progress']['completed'] ?? 0) === 1, 'progress says ' . json_encode($result['progress']));

    $after = $result['subsequent_calls'] ?? null;
    p21pExpect($after === null || ($after['auto_completed'] ?? false) === false,
        'the rule fired more than once');

    return 'percent ' . $result['watch_percent'] . ', course progress ' . $result['progress']['percent'] . '%';
});

p21pCheck('an already complete lesson is never re-flagged', function () use ($studentId, $media): string {
    $lesson = $media['lessons'][0];
    $result = StudentLearning::savePosition($studentId, $lesson, 100, 5, 100, 'media-1');

    p21pExpect(($result['auto_completed'] ?? false) === false, 'auto_completed fired twice');
    p21pExpect(($result['completed'] ?? false) === true, 'completed state lost');
    p21pExpect($result['progress'] === null, 'progress resent without a state change');

    return 'idempotent';
});

p21pCheck('a refresh resumes at the watched percentage, not the skipped playhead', function () use ($studentId, $media): string {
    $lesson = $media['lessons'][3];

    // 15 real seconds watched, but the playhead jumped to 90s.
    for ($i = 0; $i < 3; $i++) {
        StudentLearning::savePosition($studentId, $lesson, 90, 5, 100, 'media-1');
    }

    $state = StudentLearning::lessonState($studentId, $lesson);
    p21pExpect((int) $state['position'] === 90, 'raw position lost: ' . $state['position']);
    p21pExpect((int) $state['watch_percent'] === 15, 'percent ' . $state['watch_percent']);
    p21pExpect((int) $state['resume'] === 15, 'resume ' . $state['resume'] . ' instead of the 15% point');

    // Real playback after the jump moves the resume point with the percentage.
    foreach ([20, 25, 30, 35] as $position) {
        StudentLearning::savePosition($studentId, $lesson, $position, 5, 100, 'media-1');
    }

    $state = StudentLearning::lessonState($studentId, $lesson);
    p21pExpect((int) $state['watch_percent'] === 35, 'percent after playback ' . $state['watch_percent']);
    p21pExpect((int) $state['resume'] === 35, 'resume after playback ' . $state['resume']);

    return '90s jump kept a 15% resume, playback moved it to 35%';
});

p21pCheck('lessonState reports the same watched percentage', function () use ($studentId, $media): string {
    $lesson = $media['lessons'][0];
    $state  = StudentLearning::lessonState($studentId, $lesson);

    p21pExpect(($state['watch_percent'] ?? -1) === 100 || ($state['watch_percent'] ?? -1) >= 90,
        'lessonState says ' . ($state['watch_percent'] ?? 'missing'));
    p21pExpect((int) ($state['watch_duration'] ?? 0) === 100, 'duration ' . ($state['watch_duration'] ?? 'missing'));
    p21pExpect(($state['completed'] ?? false) === true, 'completed lost');

    return 'state ' . $state['watch_percent'] . '% of ' . $state['watch_duration'] . 's';
});

p21pCheck('measured watching survives without a progress row', function () use ($studentId, $media): string {
    // A reset, a manual completion removal, or a heartbeat that never stored a
    // position can leave watch seconds with no nv_lesson_progress row. The player
    // must still report what was watched instead of dropping back to 0%.
    $lesson = $media['lessons'][1];
    DB::execute(
        'INSERT INTO nv_lesson_watch (user_id, course_id, lesson_id, watched_seconds, duration_seconds,
                                      last_position, last_heartbeat_at, updated_at)
         VALUES (?, ?, ?, 100, 100, 100, NOW(), NOW())
         ON DUPLICATE KEY UPDATE watched_seconds = 100, duration_seconds = 100',
        [$studentId, $media['id'], $lesson]
    );
    DB::execute('DELETE FROM nv_lesson_progress WHERE user_id = ? AND lesson_id = ?', [$studentId, $lesson]);

    $state = StudentLearning::lessonState($studentId, $lesson);

    p21pExpect(($state['watch_percent'] ?? -1) === 100, 'lessonState forgot the watched seconds: ' . json_encode($state));
    p21pExpect(($state['completed'] ?? true) === false, 'a removed completion came back as complete');
    p21pExpect((int) ($state['position'] ?? -1) === 0, 'position invented from nothing: ' . ($state['position'] ?? 'missing'));

    return 'kept ' . $state['watch_percent'] . '% with no progress row';
});

p21pCheck('watchMap gives the sidebar one query for every lesson', function () use ($studentId, $otherId, $media): string {
    $map = StudentLearning::watchMap($studentId, $media['id']);

    p21pExpect(isset($map[$media['lessons'][0]]), 'watched lesson missing from the map: ' . json_encode($map));
    p21pExpect(($map[$media['lessons'][0]] ?? 0) >= 90, 'map percent ' . json_encode($map));
    p21pExpect(!isset($map[$media['lessons'][2]]), 'unwatched lesson present');
    p21pExpect(StudentLearning::watchMap($otherId, $media['id']) === [], 'another student leaked into the map');
    p21pExpect(StudentLearning::watchMap(0, $media['id']) === [], 'guest produced a map');

    return 'map ' . json_encode($map);
});

p21pCheck('a zero threshold disables auto-completion entirely', function () use ($studentId, $media): string {
    p21pSetThreshold('0');
    $lesson = $media['lessons'][1];
    $result = p21pWatch($studentId, $lesson, 100, 100);

    p21pExpect(($result['auto_completed'] ?? false) === false, 'completed with the rule off');
    p21pExpect(!p21pCompleted($studentId, $lesson), 'completed_at written with the rule off');
    p21pExpect($result['watch_percent'] === 100, 'percent ' . $result['watch_percent']);

    return '100% watched, still manual';
});

p21pCheck('the threshold is read live, not cached at boot', function () use ($studentId, $media): string {
    // Lesson 1 is already 100% watched (the previous check) but not complete, so a
    // single heartbeat after lowering the rule has to flip it.
    $lesson = $media['lessons'][1];
    p21pSetThreshold('20');
    $result = StudentLearning::savePosition($studentId, $lesson, 100, 5, 100, 'media-1');

    p21pExpect(($result['auto_completed'] ?? false) === true, 'no auto-complete at the lowered threshold: ' . json_encode($result));
    p21pExpect(p21pCompleted($studentId, $lesson), 'database state did not follow');

    return 'completed at 100% watched once the rule was lowered to 20%';
});

p21pCheck('a lesson without media never auto-completes', function () use ($studentId, $silent): string {
    $lesson = $silent['lessons'][0];
    $result = StudentLearning::savePosition($studentId, $lesson, 600, 30, 0, '');

    p21pExpect(($result['ok'] ?? false) === true, 'savePosition rejected the text lesson');
    p21pExpect($result['watch_percent'] === 0, 'percent ' . $result['watch_percent'] . ' without a duration');
    p21pExpect(($result['auto_completed'] ?? false) === false, 'a text lesson auto-completed');
    p21pExpect(!p21pCompleted($studentId, $lesson), 'text lesson marked done');

    return 'text lesson stays manual';
});

p21pCheck('watched time cannot exceed the media length', function () use ($studentId, $media): string {
    $lesson = $media['lessons'][2];
    $run    = p21pWatch($studentId, $lesson, 130, 100);
    $result = $run['subsequent_calls'] ?? $run;

    p21pExpect($result['watch_percent'] === 100, 'percent ' . $result['watch_percent']);
    p21pExpect($result['watched_seconds'] >= 100, 'watched ' . $result['watched_seconds']);
    p21pExpect($result['duration'] === 100, 'duration grew to ' . $result['duration']);

    return $result['watched_seconds'] . 's watched on a 100s lesson, clamped to 100%';
});

p21pCheck('only administrators with courses.manage may change the rule', function () use ($studentId, $adminId): string {
    $student = LearningRules::saveAutoCompletePercent($studentId, '50');
    p21pExpect(($student['ok'] ?? false) === false, 'a student changed the rule');
    p21pExpect(($student['error'] ?? '') === 'forbidden', 'error was ' . ($student['error'] ?? 'none'));

    $manager = LearningRules::saveAutoCompletePercent($adminId, '88');
    p21pExpect(($manager['ok'] ?? false) === true, 'the manager was refused: ' . json_encode($manager));
    p21pExpect(LearningRules::autoCompletePercent() === 88, 'stored value is ' . LearningRules::autoCompletePercent());

    return 'student forbidden, manager stored 88';
});

p21pCheck('bad thresholds are rejected instead of clamped away', function () use ($adminId): string {
    foreach (['101', '-5', 'abc', '', '9.5'] as $bad) {
        $result = LearningRules::saveAutoCompletePercent($adminId, $bad);
        p21pExpect(($result['ok'] ?? false) === false, 'accepted ' . var_export($bad, true));
        p21pExpect(($result['error'] ?? '') === 'threshold', 'error for ' . $bad . ' was ' . ($result['error'] ?? 'none'));
    }

    p21pExpect(LearningRules::autoCompletePercent() === 88, 'a rejected write changed the value');

    return '5 invalid inputs refused, value unchanged';
});

p21pCheck('zero is a valid threshold and disables the rule', function () use ($adminId): string {
    $result = LearningRules::saveAutoCompletePercent($adminId, '0');
    p21pExpect(($result['ok'] ?? false) === true, 'zero rejected');
    p21pExpect(LearningRules::autoCompletePercent() === 0, 'reads back ' . LearningRules::autoCompletePercent());

    return 'disabled';
});

p21pCheck('unreadable or out-of-range stored values cannot produce a wild rule', function (): void {
    p21pSetThreshold('150');
    p21pExpect(LearningRules::autoCompletePercent() === 100, 'above-range read as ' . LearningRules::autoCompletePercent());

    p21pSetThreshold('-20');
    p21pExpect(LearningRules::autoCompletePercent() === 0, 'below-range read as ' . LearningRules::autoCompletePercent());

    // Settings rows can also be edited directly on the server, so a non-numeric
    // value with a string type has to be tolerated too.
    DB::execute(
        "INSERT INTO nv_settings (setting_key, setting_value, setting_type, setting_group, label)
         VALUES (?, 'abc', 'string', 'learning', 'tampered')
         ON DUPLICATE KEY UPDATE setting_value = 'abc', setting_type = 'string'",
        [LearningRules::KEY]
    );
    Settings::flush();
    p21pExpect(LearningRules::autoCompletePercent() === LearningRules::DEFAULT_AUTO_COMPLETE_PERCENT,
        'garbage read as ' . LearningRules::autoCompletePercent());

    DB::execute('DELETE FROM nv_settings WHERE setting_key = ?', [LearningRules::KEY]);
    Settings::flush();
});

/* ---------------------------------------------------------------- teardown */

register_shutdown_function(static function () use ($created, $setupError): void {
    if ($setupError !== null) {
        return;
    }

    $users   = $created['users'];
    $courses = $created['courses'];
    $lessons = $created['lessons'];

    $drop = static function (string $sql, array $params = []) use (&$drop): void {
        try {
            DB::execute($sql, $params);
        } catch (Throwable $exception) {
            // A missing table is fine; the fixture never created it.
        }
    };

    if ($users !== []) {
        $in = implode(',', array_fill(0, count($users), '?'));

        $drop('DELETE FROM nv_lesson_watch WHERE user_id IN (' . $in . ')', $users);
        $drop('DELETE FROM nv_lesson_progress WHERE user_id IN (' . $in . ')', $users);
        $drop('DELETE FROM nv_course_enrollments WHERE user_id IN (' . $in . ')', $users);
        $drop('DELETE FROM nv_certificates WHERE user_id IN (' . $in . ')', $users);
        $drop('DELETE FROM nv_certificate_exceptions WHERE user_id IN (' . $in . ')', $users);
        $drop('DELETE FROM nv_notifications WHERE user_id IN (' . $in . ')', $users);
        $drop('DELETE FROM nv_user_achievements WHERE user_id IN (' . $in . ')', $users);
        $drop('DELETE FROM nv_study_sessions WHERE user_id IN (' . $in . ')', $users);
        $drop('DELETE FROM nv_user_goals WHERE user_id IN (' . $in . ')', $users);
    }

    if ($lessons !== []) {
        $in = implode(',', array_fill(0, count($lessons), '?'));
        $drop('DELETE FROM nv_lesson_blocks WHERE lesson_id IN (' . $in . ')', $lessons);
    }

    foreach ($created['sections'] as $sectionId) {
        $drop('DELETE FROM nv_course_sections WHERE id = ?', [$sectionId]);
    }

    foreach ($lessons as $lessonId) {
        $drop('DELETE FROM nv_course_lessons WHERE id = ?', [$lessonId]);
    }

    foreach ($courses as $courseId) {
        $drop('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    foreach ($users as $userId) {
        $drop('DELETE FROM nv_users WHERE id = ?', [$userId]);
    }

    // The threshold row did not exist before this file ran.
    try {
        DB::execute('DELETE FROM nv_settings WHERE setting_key = ?', [LearningRules::KEY]);
        Settings::flush();
    } catch (Throwable $exception) {
        // ignore
    }

    $leftover = 0;

    try {
        $leftover = (int) DB::scalar(
            'SELECT (SELECT COUNT(*) FROM nv_users WHERE email LIKE "p21pg-%")
                  + (SELECT COUNT(*) FROM nv_courses WHERE slug LIKE "p21pg-%")
                  + (SELECT COUNT(*) FROM nv_settings WHERE setting_key = ?)',
            [LearningRules::KEY]
        );
    } catch (Throwable $exception) {
        $leftover = -1;
    }

    echo "\ncleanup: leftover fixture rows = " . $leftover . "\n";
});

/* ----------------------------------------------------------------- report */

$failed = array_values(array_filter($results, static fn (array $row): bool => !$row['ok']));

foreach ($results as $row) {
    printf("%s  %s%s\n", $row['ok'] ? 'PASS' : 'FAIL', $row['name'], $row['detail'] !== '' ? '  [' . $row['detail'] . ']' : '');
}

echo "\n" . (count($results) - count($failed)) . '/' . count($results) . " checks passed\n";

exit($failed === [] ? 0 : 1);
