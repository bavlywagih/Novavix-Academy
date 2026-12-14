<?php

declare(strict_types=1);

/**
 * Phase 21 — official replies to course reviews.
 *
 * Runs against the TEST database only (tests/bootstrap.php loads config.test.php).
 * Every fixture row is removed in the finally block, including the review, so
 * the cascade behaviour is exercised as part of the cleanup.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\Announcements;
use App\Services\Reviews;
use App\Services\Schema;

$results = [];

function p21rCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p21rExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p21rRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p21rExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p21rUser(int $roleId, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId, 'رد', 'اختبار', $email, password_hash('Test12345!', PASSWORD_DEFAULT)]
    );

    return (int) DB::lastInsertId();
}

function p21rCourse(int $instructorId, int $adminId, string $slug): int
{
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, price, status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        ['كورس اختبار الردود', $slug, 'اختبار آلي', '0.00', 'published', $instructorId, $adminId, $adminId]
    );

    return (int) DB::lastInsertId();
}

function p21rEnroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, completed_at, last_activity_at)
         VALUES (?, ?, "completed", NOW(), NOW())
         ON DUPLICATE KEY UPDATE status = "completed", completed_at = NOW()',
        [$userId, $courseId]
    );
}

function p21rReview(int $userId, int $courseId, string $body): int
{
    DB::execute(
        'INSERT INTO nv_course_reviews (course_id, user_id, rating, body, status)
         VALUES (?, ?, 5, ?, "published")',
        [$courseId, $userId, $body]
    );

    return (int) DB::lastInsertId();
}

function p21rReplyCount(int $reviewId): int
{
    return (int) DB::scalar('SELECT COUNT(*) FROM nv_review_replies WHERE review_id = ?', [$reviewId]);
}

function p21rNotifications(int $userId): int
{
    return (int) DB::scalar(
        "SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = 'review_reply'",
        [$userId]
    );
}

function p21rPurge(array $userIds, array $courseIds): void
{
    if ($courseIds !== []) {
        $bind = implode(',', array_fill(0, count($courseIds), '?'));
        DB::execute('DELETE FROM nv_course_reviews WHERE course_id IN (' . $bind . ')', $courseIds);
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $bind . ')', $courseIds);
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $bind . ')', $courseIds);
    }

    foreach ($userIds as $userId) {
        DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$userId]);
        DB::execute('DELETE FROM nv_rate_limits WHERE identifier = ?', ['u' . $userId]);
        DB::execute('DELETE FROM nv_users WHERE id = ?', [$userId]);
    }
}

$suffix    = bin2hex(random_bytes(4));
$adminId   = 0;
$studentId = 0;
$ownerId   = 0;
$otherId   = 0;
$courseId  = 0;
$otherCourse = 0;
$reviewId  = 0;
$otherReview = 0;

try {
    $adminId   = p21rUser(p21rRoleId('admin'), "p21r.{$suffix}.admin@novavix.test");
    $studentId = p21rUser(p21rRoleId('student'), "p21r.{$suffix}.student@novavix.test");
    $ownerId   = p21rUser(p21rRoleId('instructor'), "p21r.{$suffix}.owner@novavix.test");
    $otherId   = p21rUser(p21rRoleId('instructor'), "p21r.{$suffix}.other@novavix.test");

    $courseId    = p21rCourse($ownerId, $adminId, 'p21r-own-' . $suffix);
    $otherCourse = p21rCourse($otherId, $adminId, 'p21r-other-' . $suffix);

    p21rEnroll($studentId, $courseId);
    p21rEnroll($studentId, $otherCourse);

    $reviewId    = p21rReview($studentId, $courseId, 'الشرح واضح ومفيد.');
    $otherReview = p21rReview($studentId, $otherCourse, 'الأمثلة قليلة.');

    $owner  = ['id' => $ownerId, 'role_name' => 'instructor'];
    $other  = ['id' => $otherId, 'role_name' => 'instructor'];
    $admin  = ['id' => $adminId, 'role_name' => 'admin'];
    $student = ['id' => $studentId, 'role_name' => 'student'];

    p21rCheck('the replies table and its guard are present', function (): string {
        p21rExpect(Schema::hasTable('nv_review_replies'), 'nv_review_replies missing');
        p21rExpect(Reviews::repliesAvailable(), 'repliesAvailable() is false');

        $sql = (string) file_get_contents(NV_BASE_PATH . '/database/migrations/024_review_replies.sql');
        p21rExpect(str_contains($sql, 'UNIQUE KEY uq_review_reply (review_id)'), 'one reply per review is not enforced');
        p21rExpect(str_contains($sql, 'REFERENCES nv_course_reviews (id)') && str_contains($sql, 'ON DELETE CASCADE'), 'cascade missing');
        p21rExpect(stripos($sql, 'TEST DATABASES ONLY') !== false, 'safety header missing');

        return 'table + unique + cascade';
    });

    p21rCheck('the owning instructor answers and the reply is readable', function () use ($owner, $reviewId, $courseId): string {
        $result = Reviews::saveReply($owner, $reviewId, 'شكرًا، أضفنا أمثلة جديدة.');
        p21rExpect(($result['ok'] ?? false) === true, 'owner reply refused: ' . ($result['error'] ?? '?'));
        p21rExpect(($result['created'] ?? false) === true, 'first save was reported as an edit');
        p21rExpect(p21rReplyCount($reviewId) === 1, 'reply row missing');

        $page = Reviews::pageForCourse($courseId, 1);
        $item = $page['items'][0] ?? null;
        p21rExpect(is_array($item) && is_array($item['reply'] ?? null), 'pageForCourse did not attach the reply');
        p21rExpect((string) $item['reply']['body'] === 'شكرًا، أضفنا أمثلة جديدة.', 'reply text mismatch');
        p21rExpect((string) $item['reply']['author_role'] === 'instructor', 'author role should be instructor');

        return 'reply visible on the public page';
    });

    p21rCheck('a second save edits the same reply instead of adding another', function () use ($owner, $reviewId): string {
        $result = Reviews::saveReply($owner, $reviewId, 'تم التحديث:أمثلة إضافية.');
        p21rExpect(($result['ok'] ?? false) === true, 'edit refused');
        p21rExpect(($result['created'] ?? false) === false, 'edit reported as a new reply');
        p21rExpect(p21rReplyCount($reviewId) === 1, 'a second reply row was created');

        $stored = Reviews::replyFor($reviewId);
        p21rExpect((string) ($stored['body'] ?? '') === 'تم التحديث:أمثلة إضافية.', 'body not updated');

        return 'single row, replaced body';
    });

    p21rCheck('a student or a non-owning instructor is refused without writing', function () use ($student, $other, $owner, $reviewId, $otherReview): string {
        $before = Reviews::replyFor($reviewId);

        $asStudent = Reviews::saveReply($student, $reviewId, 'رد من طالب.');
        p21rExpect(($asStudent['error'] ?? '') === 'forbidden', 'student reply accepted');

        $asOther = Reviews::saveReply($other, $reviewId, 'رد من مدرب آخر.');
        p21rExpect(($asOther['error'] ?? '') === 'forbidden', 'foreign instructor reply accepted');
        p21rExpect(Reviews::replyFor($reviewId)['body'] === $before['body'], 'a refused reply changed the stored body');

        // The other instructor does own that second course, so this must pass.
        $allowed = Reviews::saveReply($other, $otherReview, 'سأضيف تمارين.');
        p21rExpect(($allowed['ok'] ?? false) === true, 'owner of the second course was refused');

        return 'authorization enforced per course';
    });

    p21rCheck('an administrator answers any review and is labelled as admin', function () use ($admin, $otherReview): string {
        $result = Reviews::saveReply($admin, $otherReview, 'راجعنا التقييم مع المدرّب.');
        p21rExpect(($result['ok'] ?? false) === true, 'admin reply refused');

        $stored = Reviews::replyFor($otherReview);
        p21rExpect((string) ($stored['author_role'] ?? '') === 'admin', 'admin label missing');

        return 'admin reply stored';
    });

    p21rCheck('empty or oversized replies are rejected before storage', function () use ($owner, $reviewId): string {
        $empty = Reviews::saveReply($owner, $reviewId, "   \n  ");
        p21rExpect(($empty['error'] ?? '') === 'empty_body', 'empty reply accepted');

        $long = Reviews::saveReply($owner, $reviewId, str_repeat('س', Reviews::REPLY_MAX_LENGTH + 20));
        p21rExpect(($long['error'] ?? '') === 'body_too_long', 'oversized reply accepted');

        $edge = Reviews::saveReply($owner, $reviewId, str_repeat('س', Reviews::REPLY_MAX_LENGTH));
        p21rExpect(($edge['ok'] ?? false) === true, 'max-length reply refused');
        p21rExpect(mb_strlen((string) Reviews::replyFor($reviewId)['body']) === Reviews::REPLY_MAX_LENGTH, 'body length drifted');

        return 'validated at the limit';
    });

    p21rCheck('the reviewer is notified once, not on every edit', function () use ($owner, $studentId, $reviewId): string {
        $first = p21rNotifications($studentId);
        p21rExpect($first >= 1, 'no notification was created for the first reply');

        Reviews::saveReply($owner, $reviewId, 'تعديل لاحق لا يجب أن يُnotify.');
        Reviews::saveReply($owner, $reviewId, 'تعديل آخر.');

        p21rExpect(p21rNotifications($studentId) === $first, 'edits created extra notifications');

        return 'notify once per review';
    });

    p21rCheck('the reply can be deleted by its author scope only', function () use ($owner, $other, $reviewId): string {
        $wrong = Reviews::deleteReply($other, $reviewId);
        p21rExpect(($wrong['error'] ?? '') === 'forbidden', 'foreign instructor deleted the reply');
        p21rExpect(p21rReplyCount($reviewId) === 1, 'reply disappeared after a refused delete');

        $ok = Reviews::deleteReply($owner, $reviewId);
        p21rExpect(($ok['ok'] ?? false) === true, 'owner delete refused');
        p21rExpect(p21rReplyCount($reviewId) === 0, 'reply row survived the delete');

        $again = Reviews::deleteReply($owner, $reviewId);
        p21rExpect(($again['error'] ?? '') === 'not_found', 'missing reply reported as success');

        return 'delete scoped';
    });

    p21rCheck('deleting a review cascades its reply', function () use ($owner, $other, $admin, $ownerId, $otherId, $courseId, $otherCourse): string {
        $reviewA = p21rReview($ownerId, $courseId, 'تقييم للتصدير');
        $reviewB = p21rReview($otherId, $otherCourse, 'تقييم ثانٍ');
        Reviews::saveReply($admin, $reviewA, 'رد مؤقت');

        p21rExpect(p21rReplyCount($reviewA) === 1, 'reply was not stored before the cascade test');

        DB::execute('DELETE FROM nv_course_reviews WHERE id IN (?, ?)', [$reviewA, $reviewB]);

        p21rExpect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_review_replies WHERE review_id IN (?, ?)', [$reviewA, $reviewB]) === 0,
            'orphan replies survived the review delete'
        );

        return 'cascade clean';
    });

    p21rCheck('missing tables degrade instead of throwing', function () use ($adminId, $courseId): string {
        p21rExpect(Reviews::replyFor(0) === null, 'replyFor(0) should be null');
        p21rExpect(Reviews::canReply([], 0) === false, 'anonymous actor can reply');
        p21rExpect(Reviews::canReply(['id' => 1, 'role_name' => 'student'], 1) === false, 'student can reply');
        p21rExpect(
            Announcements::canManage(0, ['id' => $adminId, 'role_name' => 'admin']) === false,
            'course id 0 should not grant management'
        );
        p21rExpect(
            Reviews::canReply(['id' => $adminId, 'role_name' => 'admin'], $courseId) === true,
            'admin should be able to reply on a real course'
        );
        p21rExpect(Reviews::saveReply(['id' => $adminId, 'role_name' => 'admin'], 0, 'نص')['error'] === 'not_found',
            'unknown review should report not_found');

        return 'guards hold';
    });
} finally {
    p21rPurge([$adminId, $studentId, $ownerId, $otherId], array_filter([$courseId, $otherCourse]));
}

$failed = 0;

foreach ($results as $result) {
    if (!$result['ok']) {
        $failed += 1;
    }

    printf(
        "[%s] %s — %s\n",
        $result['ok'] ? 'PASS' : 'FAIL',
        $result['name'],
        $result['detail']
    );
}

printf("\nPhase 21 review replies: %d passed, %d failed.\n", count($results) - $failed, $failed);

exit($failed === 0 ? 0 : 1);
