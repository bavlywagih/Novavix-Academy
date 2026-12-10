<?php

declare(strict_types=1);

/**
 * Phase 14 — service tests for growth features: reviews, Q&A, announcements,
 * goals, achievements, notifications, study workspace and instructor
 * analytics.
 *
 * Run: php tests/phase14-services.php
 *
 * Only the isolated *_test database is used. Fixtures use the phase14.svc.*
 * e-mail prefix and p14svc- slug prefix and are removed afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;
use App\Services\Achievements;
use App\Services\Analytics;
use App\Services\Announcements;
use App\Services\Goals;
use App\Services\Notifications;
use App\Services\Questions;
use App\Services\Reviews;
use App\Services\Study;

function p14sKeys(array $array, string $prefix = ''): array
{
    $keys = [];

    foreach ($array as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        if (is_array($value)) {
            $keys = array_merge($keys, p14sKeys($value, $path));
            continue;
        }

        $keys[] = $path;
    }

    sort($keys);

    return $keys;
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function p14sCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p14sExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p14sRoleId(string $name): int{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p14sExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p14sUser(int $roleId, string $first, string $email, string $password): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, 'Phase14', $email, password_hash($password, PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

function p14sUserRow(int $userId): array
{
    $row = DB::fetch(
        'SELECT u.*, r.name AS role_name FROM nv_users u
         INNER JOIN nv_roles r ON r.id = u.role_id WHERE u.id = ?',
        [$userId]
    );
    p14sExpect($row !== null, 'missing user ' . $userId);

    return $row;
}

function p14sCourse(string $slug, int $instructorId): array
{
    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
             level, duration, price, is_free, status, instructor_id, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            'دورة ' . $slug, 'Course ' . $slug, $slug,
            'ملخص', 'Summary', 'وصف', 'Description',
            'beginner', '2 hours', null, 1, 'published', $instructorId, $instructorId,
        ]
    );
    $courseId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order) VALUES (?, ?, ?, ?)',
        [$courseId, 'القسم', 'Section', 0]
    );
    $sectionId = DB::lastInsertId();

    $lessons = [];
    for ($i = 1; $i <= 2; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons
                (course_id, section_id, title_ar, title_en, content_type, duration_seconds, is_visible, is_free)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$courseId, $sectionId, 'درس ' . $i, 'Lesson ' . $i, 'text', 600, 1, 1]
        );
        $lessons[] = DB::lastInsertId();
    }

    return ['id' => $courseId, 'lessons' => $lessons];
}

function p14sEnroll(int $userId, int $courseId, string $status = 'active'): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, ?, NOW())',
        [$userId, $courseId, $status, 'self']
    );
}

p14sCheck('phase14 language keys match between Arabic and English', static function () {
    $ar = require NV_BASE_PATH . '/lang/ar.php';
    $en = require NV_BASE_PATH . '/lang/en.php';

    p14sExpect(isset($ar['phase14'], $en['phase14']), 'phase14 block missing');

    $arKeys = p14sKeys($ar['phase14'], 'phase14');
    $enKeys = p14sKeys($en['phase14'], 'phase14');

    $missingEn = array_diff($arKeys, $enKeys);
    $missingAr = array_diff($enKeys, $arKeys);

    p14sExpect($missingEn === [], 'missing English keys: ' . implode(', ', array_slice($missingEn, 0, 5)));
    p14sExpect($missingAr === [], 'missing Arabic keys: ' . implode(', ', array_slice($missingAr, 0, 5)));

    return count($arKeys) . ' keys in both';
});

// ----------------------------------------------------------------- fixtures

$suffix    = bin2hex(random_bytes(5));
$slugBase  = 'p14svc-' . $suffix . '-';
$emailBase = 'phase14.svc.' . $suffix . '.';
$password  = 'Phase14Svc12345';

$studentRole    = p14sRoleId('student');
$instructorRole = p14sRoleId('instructor');

$studentA = p14sUser($studentRole, 'Amina', $emailBase . 'a@novavix.test', $password);
$studentB = p14sUser($studentRole, 'Bassem', $emailBase . 'b@novavix.test', $password);
$tutor    = p14sUser($instructorRole, 'Tutor', $emailBase . 'tutor@novavix.test', $password);
$tutor2   = p14sUser($instructorRole, 'Other', $emailBase . 'other@novavix.test', $password);

$course  = p14sCourse($slugBase . 'alpha', $tutor);
$foreign = p14sCourse($slugBase . 'foreign', $tutor2);

$tutorRow = p14sUserRow($tutor);
$tutor2Row = p14sUserRow($tutor2);

p14sEnroll($studentA, $course['id']);
p14sEnroll($studentA, $foreign['id']);

try {
    // --------------------------------------------------------------- reviews

    p14sCheck('reviews are limited to enrolled students', function () use ($studentB, $course) {
        $result = Reviews::save($studentB, $course['id'], 5, 'Great');
        p14sExpect(($result['ok'] ?? true) === false, 'non-enrolled review accepted');
        p14sExpect(($result['error'] ?? '') === 'not_enrolled', 'error ' . ($result['error'] ?? ''));

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_reviews WHERE course_id = ? AND user_id = ?',
            [$course['id'], $studentB]
        );
        p14sExpect($count === 0, 'row stored for non-enrolled student');

        return 'not_enrolled';
    });

    p14sCheck('one review per student is updated instead of duplicated', function () use ($studentA, $course) {
        $first = Reviews::save($studentA, $course['id'], 4, 'Good');
        p14sExpect(($first['ok'] ?? false) === true, 'first save failed');

        $second = Reviews::save($studentA, $course['id'], 5, 'Excellent');
        p14sExpect(($second['ok'] ?? false) === true, 'second save failed');

        $rows = DB::fetchAll(
            'SELECT rating, body FROM nv_course_reviews WHERE course_id = ? AND user_id = ?',
            [$course['id'], $studentA]
        );
        p14sExpect(count($rows) === 1, 'expected one row, found ' . count($rows));
        p14sExpect((int) $rows[0]['rating'] === 5, 'rating not updated');
        p14sExpect((string) $rows[0]['body'] === 'Excellent', 'body not updated');

        $summary = Reviews::summary($course['id']);
        p14sExpect((int) $summary['count'] === 1, 'summary count ' . $summary['count']);
        p14sExpect((float) $summary['average'] === 5.0, 'summary average ' . $summary['average']);

        return 'updated once';
    });

    p14sCheck('review ownership, reports and moderation work', function () use ($studentA, $studentB, $course) {
        $review = Reviews::own($studentA, $course['id']);
        p14sExpect($review !== null, 'own review missing');
        $reviewId = (int) $review['id'];

        $remove = Reviews::remove($studentB, $reviewId);
        p14sExpect(($remove['ok'] ?? true) === false, 'another student deleted the review');

        $ownReport = Reviews::report($studentA, $reviewId, 'self');
        p14sExpect(($ownReport['error'] ?? '') === 'own_review', 'own report accepted');

        p14sExpect((Reviews::report($studentB, $reviewId, 'spam')['ok'] ?? false) === true, 'report failed');
        Reviews::report($studentB, $reviewId, 'spam again');
        $reports = (int) DB::scalar('SELECT COUNT(*) FROM nv_review_reports WHERE review_id = ?', [$reviewId]);
        p14sExpect($reports === 1, 'duplicate report rows: ' . $reports);

        p14sExpect((Reviews::setStatus($reviewId, 'hidden')['ok'] ?? false) === true, 'hide failed');
        $summary = Reviews::summary($course['id']);
        p14sExpect((int) $summary['count'] === 0, 'hidden review still counted');
        p14sExpect((Reviews::setStatus($reviewId, 'published')['ok'] ?? false) === true, 'publish failed');

        return 'own only + deduped report';
    });

    // ------------------------------------------------------------------ Q&A

    $questionId = 0;

    p14sCheck('questions require enrollment and a real body', function () use ($studentA, $studentB, $course) {
        $guest = Questions::ask($studentB, $course['id'], 0, 'How does this work?');
        p14sExpect(($guest['error'] ?? '') === 'not_enrolled', 'non-enrolled ask accepted');

        $short = Questions::ask($studentA, $course['id'], 0, '?');
        p14sExpect(($short['error'] ?? '') === 'too_short', 'short question accepted');

        $badLesson = Questions::ask($studentA, $course['id'], 999999, 'Valid question body');
        p14sExpect(($badLesson['error'] ?? '') === 'lesson', 'foreign lesson accepted');

        return 'validated';
    });

    p14sCheck('only the course instructor answers and the asker is notified', function () use (
        $studentA, $studentB, $course, $tutorRow, $tutor2Row
    ) {
        global $questionId;

        $asked = Questions::ask($studentA, $course['id'], $course['lessons'][0], 'How does this work?');
        p14sExpect(($asked['ok'] ?? false) === true, 'ask failed');
        $questionId = (int) $asked['id'];

        $byStudent = Questions::answer($questionId, p14sUserRow($studentB), 'Student answer attempt');
        p14sExpect(($byStudent['error'] ?? '') === 'forbidden', 'student answered');

        $byOther = Questions::answer($questionId, $tutor2Row, 'Wrong instructor');
        p14sExpect(($byOther['error'] ?? '') === 'forbidden', 'non-owner instructor answered');

        $answered = Questions::answer($questionId, $tutorRow, 'Watch the second lesson.');
        p14sExpect(($answered['ok'] ?? false) === true, 'owner answer failed');

        $status = (string) DB::scalar('SELECT status FROM nv_course_questions WHERE id = ?', [$questionId]);
        p14sExpect($status === 'answered', 'status ' . $status);

        $notes = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = ?',
            [$studentA, 'question_answer']
        );
        p14sExpect($notes === 1, 'answer notifications: ' . $notes);

        $delete = Questions::deleteOwn($studentA, $questionId);
        p14sExpect(($delete['ok'] ?? true) === false, 'answered question deleted');

        return 'owner-only answer + notification';
    });

    p14sCheck('unanswered questions can be deleted only by their author', function () use ($studentA, $studentB, $course) {
        $asked = Questions::ask($studentA, $course['id'], 0, 'Second question body');
        p14sExpect(($asked['ok'] ?? false) === true, 'ask failed');
        $id = (int) $asked['id'];

        $foreignDelete = Questions::deleteOwn($studentB, $id);
        p14sExpect(($foreignDelete['ok'] ?? true) === false, 'foreign delete accepted');

        $ownDelete = Questions::deleteOwn($studentA, $id);
        p14sExpect(($ownDelete['ok'] ?? false) === true, 'own delete failed');

        return 'author only';
    });

    // ---------------------------------------------------------- announcements

    p14sCheck('announcements are restricted to the course owner', function () use (
        $course, $studentA, $tutorRow, $tutor2Row
    ) {
        $input = [
            'title_ar'     => 'إعلان',
            'title_en'     => 'Announcement',
            'body_ar'      => 'نص الإعلان',
            'body_en'      => 'Body',
            'is_pinned'    => 1,
            'is_published' => 1,
        ];

        $byStudent = Announcements::create($course['id'], p14sUserRow($studentA), $input);
        p14sExpect(($byStudent['ok'] ?? true) === false, 'student created an announcement');

        $byOther = Announcements::create($course['id'], $tutor2Row, $input);
        p14sExpect(($byOther['ok'] ?? true) === false, 'foreign instructor created an announcement');

        $created = Announcements::create($course['id'], $tutorRow, $input);
        p14sExpect(($created['ok'] ?? false) === true, 'owner create failed');

        $draft = Announcements::create($course['id'], $tutorRow, [
            'title_ar' => 'مسودة', 'body_ar' => 'مسودة', 'is_published' => 0,
        ]);
        p14sExpect(($draft['ok'] ?? false) === true, 'draft create failed');

        $public = Announcements::forCourse($course['id']);
        $titles = array_map(static fn (array $row): string => (string) $row['title_en'], $public);
        p14sExpect(in_array('Announcement', $titles, true), 'published announcement hidden');
        p14sExpect(!in_array('مسودة', $titles, true), 'draft leaked to students');

        $notified = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = ? AND dedupe_key = ?',
            [$studentA, 'announcement', 'announcement.' . (int) $created['id'] . '.' . $studentA]
        );
        p14sExpect($notified === 1, 'announcement notification count ' . $notified);

        return 'owner-only + student visible';
    });

    // ---------------------------------------------------------------- goals

    p14sCheck('weekly goals save, progress and stop with real completions only', function () use ($studentA, $course) {
        $empty = Goals::save($studentA, 0, 0);
        p14sExpect(($empty['error'] ?? '') === 'empty', 'empty goal accepted');

        $saved = Goals::save($studentA, 60, 5);
        p14sExpect(($saved['ok'] ?? false) === true, 'goal save failed');

        $goal = Goals::current($studentA);
        p14sExpect($goal !== null, 'current goal missing');
        p14sExpect((int) $goal['weekly_minutes'] === 60 && (int) $goal['weekly_lessons'] === 5, 'stored targets wrong');

        $before = Goals::progress($studentA, $goal);
        p14sExpect((int) $before['lessons'] === 0, 'progress counted without completion');

        DB::execute(
            'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, completed_at)
             VALUES (?, ?, ?, NOW())',
            [$studentA, $course['id'], $course['lessons'][0]]
        );

        $after = Goals::progress($studentA, $goal);
        p14sExpect((int) $after['lessons'] === 1, 'completed lesson not counted');
        p14sExpect((int) $after['minutes'] === 10, 'minutes ' . $after['minutes']);
        p14sExpect((int) $after['lessons_percent'] === 20, 'lesson percent ' . $after['lessons_percent']);
        p14sExpect((int) $after['minutes_percent'] === 17, 'minute percent ' . $after['minutes_percent']);

        p14sExpect(Goals::stop($studentA) === true, 'stop failed');
        p14sExpect(Goals::current($studentA) === null, 'goal still active after stop');
        p14sExpect(count(Goals::history($studentA)) >= 1, 'history empty');

        return '1 lesson / 10 min';
    });

    // --------------------------------------------------------- achievements

    p14sCheck('achievements require real events, award once and never on view', function () use (
        $studentRole, $emailBase, $course
    ) {
        $fresh = p14sUser($studentRole, 'Fresh', $emailBase . 'fresh@novavix.test', 'Phase14Svc12345');

        $awardedBefore = Achievements::evaluate($fresh);
        p14sExpect($awardedBefore === [], 'achievement granted without an event: ' . implode(',', array_map(
            static fn (array $row): string => (string) $row['slug'],
            $awardedBefore
        )));

        foreach (Achievements::forUser($fresh) as $definition) {
            p14sExpect(
                !($definition['slug'] === 'first_course_started' && (bool) $definition['earned']),
                'first_course_started marked earned without an enrolment'
            );
        }

        p14sEnroll($fresh, $course['id']);
        Achievements::evaluate($fresh);
        Achievements::evaluate($fresh);

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_user_achievements ua
             INNER JOIN nv_achievements a ON a.id = ua.achievement_id
             WHERE ua.user_id = ? AND a.slug = ?',
            [$fresh, 'first_course_started']
        );
        p14sExpect($count === 1, 'first_course_started rows ' . $count);

        $earned = Achievements::earnedCount($fresh);
        p14sExpect($earned >= 1, 'earned count ' . $earned);

        return 'awarded once after enrolment only';
    });

    // -------------------------------------------------------- notifications

    p14sCheck('notifications dedupe, respect ownership and track unread', function () use ($studentA, $studentB) {
        $before = Notifications::unread($studentB);

        Notifications::notify($studentB, 'general', 'phase14.notifications.admin_title', [], '', [], '', 'p14svc-dedupe');
        Notifications::notify($studentB, 'general', 'phase14.notifications.admin_title', [], '', [], '', 'p14svc-dedupe');

        $after = Notifications::unread($studentB);
        p14sExpect($after === $before + 1, 'dedupe failed: ' . $before . ' -> ' . $after);

        $id = (int) DB::scalar(
            'SELECT id FROM nv_notifications WHERE user_id = ? AND dedupe_key = ?',
            [$studentB, 'p14svc-dedupe']
        );
        p14sExpect($id > 0, 'notification row missing');

        p14sExpect(Notifications::markRead($studentA ?? 0, $id) === false, 'foreign markRead accepted');
        p14sExpect(Notifications::delete($studentA ?? 0, $id) === false, 'foreign delete accepted');
        p14sExpect(Notifications::markRead($studentB, $id) === true, 'own markRead failed');
        p14sExpect(Notifications::unread($studentB) === $before, 'unread not reduced');
        p14sExpect(Notifications::delete($studentB, $id) === true, 'own delete failed');

        return 'dedupe + ownership';
    });

    // ------------------------------------------------------------- workspace

    p14sCheck('notes and bookmarks require enrollment and toggle cleanly', function () use (
        $studentA, $studentB, $course
    ) {
        $lessonId = $course['lessons'][0];

        $foreignNote = Study::addNote($studentB, $lessonId, 'Hidden note');
        p14sExpect(($foreignNote['ok'] ?? true) === false, 'non-enrolled note accepted');

        $ownNote = Study::addNote($studentA, $lessonId, 'My note');
        p14sExpect(($ownNote['ok'] ?? false) === true, 'own note failed');

        $foreignBookmark = Study::toggleBookmark($studentB, $lessonId);
        p14sExpect(($foreignBookmark['ok'] ?? true) === false, 'non-enrolled bookmark accepted');

        $on = Study::toggleBookmark($studentA, $lessonId);
        p14sExpect(($on['bookmarked'] ?? false) === true, 'bookmark on failed');
        p14sExpect(Study::isBookmarked($studentA, $lessonId) === true, 'isBookmarked false after on');

        $off = Study::toggleBookmark($studentA, $lessonId);
        p14sExpect(($off['bookmarked'] ?? true) === false, 'bookmark off failed');
        p14sExpect(Study::isBookmarked($studentA, $lessonId) === false, 'isBookmarked true after off');

        return 'enrolled only';
    });

    p14sCheck('instructor analytics stay inside course ownership', function () use ($tutor, $tutor2, $course, $foreign) {
        $ownSlug   = (string) DB::scalar('SELECT slug FROM nv_courses WHERE id = ?', [$course['id']]);
        $otherSlug = (string) DB::scalar('SELECT slug FROM nv_courses WHERE id = ?', [$foreign['id']]);

        $own = Analytics::instructor($tutor);
        $ownSlugs = array_map(static fn (array $row): string => (string) $row['slug'], $own['courses']);
        p14sExpect((int) $own['metrics']['courses'] >= 1, 'own course count missing');
        p14sExpect(in_array($ownSlug, $ownSlugs, true), 'own course missing from analytics');
        p14sExpect(!in_array($otherSlug, $ownSlugs, true), 'analytics leaked a foreign course');

        $other = Analytics::instructor($tutor2);
        $otherSlugs = array_map(static fn (array $row): string => (string) $row['slug'], $other['courses']);
        p14sExpect(in_array($otherSlug, $otherSlugs, true), 'foreign instructor course missing');
        p14sExpect(!in_array($ownSlug, $otherSlugs, true), 'foreign instructor sees another course');

        return 'ownership scoped';
    });
} finally {
    // ---------------------------------------------------------------- cleanup

    $ids = array_map('intval', DB::fetchAll(
        'SELECT id FROM nv_users WHERE email LIKE ?',
        [$emailBase . '%']
    ) ?: []);

    if ($ids !== []) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        DB::execute('DELETE FROM nv_courses WHERE slug LIKE ?', [$slugBase . '%']);
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $in . ')', $ids);
    }
}

// ------------------------------------------------------------------- report

$passed = 0;
$failed = 0;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo "[PASS] {$result['name']}" . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$result['name']} — {$result['detail']}" . PHP_EOL;
    }
}

echo PHP_EOL . "Phase 14 services: {$passed} passed, {$failed} failed." . PHP_EOL;

exit($failed === 0 ? 0 : 1);
