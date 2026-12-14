<?php

declare(strict_types=1);

/**
 * Phase 21 SP2 — HTTP tests for instructor rating moderation.
 *
 * Run (test server must already listen on 127.0.0.1:8099 with the test config):
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   php tests/http-phase21-ratings.php
 *
 * Test database only. Fixtures use the p21hrt- slug prefix and the
 * phase21.httpratings.* e-mail prefix and are removed in the finally block.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\InstructorRatings;

$base = rtrim((string) Config::get('app.url', ''), '');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];
$jars    = [];

$suffix    = bin2hex(random_bytes(6));
$slugBase  = 'p21hrt-' . $suffix . '-';
$emailBase = 'phase21.httpratings.' . $suffix . '.';
$password  = 'Phase21Http12345';
$bodyText  = 'الشرح واضح لكن الأمثلة تحتاج تحديثًا.';

function p21tCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p21tExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p21tHttp(string $jar, string $method, string $path, ?array $data = null): array
{
    global $base;

    $ch  = curl_init($base . $path);
    $raw = [];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => ['Accept: text/html'],
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$raw): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $raw[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }

            return strlen($line);
        },
    ];

    if ($method === 'POST') {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
    }

    curl_setopt_array($ch, $options);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function p21tHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][strtolower($name)] ?? [])));
}

function p21tToken(string $html): string
{
    if (preg_match('/name="_token"\s+value="([a-f0-9]{32,})"/', $html, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException('missing CSRF token in the rendered page');
}

function p21tLogin(string $jar, string $email): void
{
    global $password;

    @unlink($jar);

    $form = p21tHttp($jar, 'GET', '/ar/login');
    p21tExpect($form['status'] === 200, 'login page returned ' . $form['status']);

    $login = p21tHttp($jar, 'POST', '/ar/login', [
        '_token'   => p21tToken($form['body']),
        'email'    => $email,
        'password' => $password,
    ]);

    p21tExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p21tJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase21-ratings-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p21tRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p21tExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p21tUser(string $role, string $first, string $email): int
{
    global $password;

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p21tRoleId($role), $first, 'تقييم', $email, password_hash($password, PASSWORD_DEFAULT)]
    );

    return (int) DB::lastInsertId();
}

function p21tStatus(int $ratingId): string
{
    $row = DB::fetch('SELECT status FROM nv_instructor_ratings WHERE id = ?', [$ratingId]);

    return is_array($row) ? (string) $row['status'] : '';
}

function p21tAudit(int $ratingId): array
{
    $rows = DB::fetchAll(
        'SELECT action, metadata FROM nv_activity_log
         WHERE target_type = "instructor_rating" AND target_id = ? ORDER BY id DESC LIMIT 1',
        [$ratingId]
    );

    return $rows[0] ?? [];
}

/**
 * The moderation page always renders one form per row; pick the one that posts
 * to this rating id so the assertions cannot pass on an unrelated row.
 */
function p21tRatingForm(string $html, int $ratingId): string
{
    $pattern = '#<form[^>]*action="[^"]*/admin/instructor-ratings/' . $ratingId . '/status"[^>]*>(.*?)</form>#s';

    if (preg_match($pattern, $html, $match) !== 1) {
        throw new RuntimeException('no moderation form for rating ' . $ratingId);
    }

    return $match[0];
}

$adminId     = 0;
$adminTwoId  = 0;
$instructorId = 0;
$studentId   = 0;
$otherId     = 0;
$courseId    = 0;
$ratingId    = 0;
$userIds     = [];

try {
    $adminId      = p21tUser('admin', 'P21RTAdmin', $emailBase . 'admin@novavix.test');
    $adminTwoId   = p21tUser('admin', 'P21RTAdmin2', $emailBase . 'admin2@novavix.test');
    $instructorId = p21tUser('instructor', 'منى', $emailBase . 'inst@novavix.test');
    $studentId    = p21tUser('student', 'سارة', $emailBase . 'student@novavix.test');
    $otherId      = p21tUser('student', 'آخر', $emailBase . 'other@novavix.test');
    $userIds      = [$adminId, $adminTwoId, $instructorId, $studentId, $otherId];

    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, price, status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        ['كورس اختبار تقييم المدربين', $slugBase . 'course', 'اختبار', '0.00', 'published', $instructorId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, completed_at)
         VALUES (?, ?, "completed", "self", NOW())',
        [$studentId, $courseId]
    );

    $saved = InstructorRatings::save($studentId, $instructorId, 4, $bodyText);
    p21tExpect(($saved['ok'] ?? false) === true, 'rating fixture failed: ' . ($saved['error'] ?? '?'));
    $ratingId = (int) DB::scalar(
        'SELECT id FROM nv_instructor_ratings WHERE instructor_id = ? AND user_id = ?',
        [$instructorId, $studentId]
    );
    p21tExpect($ratingId > 0, 'rating fixture id missing');

    p21tCheck('the moderation page is closed to guests, students and instructors', function () use ($emailBase): void {
        $guest = p21tHttp(p21tJar('guest'), 'GET', '/ar/admin/instructor-ratings');
        p21tExpect($guest['status'] === 302, 'guest status ' . $guest['status']);
        p21tExpect(str_contains(p21tHeader($guest, 'Location'), '/ar/login'), 'guest was not sent to login');

        $student = p21tJar('student');
        p21tLogin($student, $emailBase . 'student@novavix.test');
        $asStudent = p21tHttp($student, 'GET', '/ar/admin/instructor-ratings');
        p21tExpect($asStudent['status'] === 403, 'student status ' . $asStudent['status']);

        $teacher = p21tJar('instructor');
        p21tLogin($teacher, $emailBase . 'inst@novavix.test');
        $asTeacher = p21tHttp($teacher, 'GET', '/ar/admin/instructor-ratings');
        p21tExpect($asTeacher['status'] === 403, 'instructor status ' . $asTeacher['status']);
    });

    p21tCheck('staff see the rating, both names and the live counts', function () use ($ratingId, $bodyText, $emailBase): void {
        $admin = p21tJar('admin');
        p21tLogin($admin, $emailBase . 'admin@novavix.test');

        $page = p21tHttp($admin, 'GET', '/ar/admin/instructor-ratings');
        p21tExpect($page['status'] === 200, 'admin page status ' . $page['status']);
        p21tExpect(str_contains($page['body'], $bodyText), 'rating body missing from the table');
        p21tExpect(str_contains($page['body'], 'منى'), 'instructor name missing');
        p21tExpect(str_contains($page['body'], 'سارة'), 'student name missing (staff must see it)');
        p21tExpect(str_contains($page['body'], 'تقييمات المدربين'), 'page heading missing');

        $form = p21tRatingForm($page['body'], $ratingId);
        p21tExpect(str_contains($form, 'value="hidden"'), 'the row does not offer to hide a published rating');
        p21tExpect(str_contains($form, 'data-guard-submit'), 'the moderation form is not double-submit guarded');
        p21tExpect(str_contains($page['body'], 'admin-filter-count'), 'tab counts missing');
    });

    p21tCheck('a decision without a CSRF token is refused and changes nothing', function () use (
        $ratingId, $emailBase
    ): void {
        $admin = p21tJar('admin2');
        p21tLogin($admin, $emailBase . 'admin2@novavix.test');

        $page = p21tHttp($admin, 'GET', '/ar/admin/instructor-ratings');
        $bad  = p21tHttp($admin, 'POST', '/ar/admin/instructor-ratings/' . $ratingId . '/status', [
            'status' => 'hidden',
        ]);

        p21tExpect($bad['status'] === 419, 'tokenless POST returned ' . $bad['status']);
        p21tExpect(p21tStatus($ratingId) === 'published', 'a tokenless POST changed the row');
        p21tExpect(p21tAudit($ratingId) === [], 'a tokenless POST wrote an audit row');
        p21tExpect($page['status'] === 200, 'precondition: admin page unavailable');
    });

    p21tCheck('an unknown status is refused with a visible Arabic reason', function () use (
        $ratingId, $emailBase
    ): void {
        $admin = p21tJar('admin3');
        p21tLogin($admin, $emailBase . 'admin@novavix.test');

        $page = p21tHttp($admin, 'GET', '/ar/admin/instructor-ratings');
        $sent = p21tHttp($admin, 'POST', '/ar/admin/instructor-ratings/' . $ratingId . '/status', [
            '_token'        => p21tToken($page['body']),
            'status'        => 'deleted',
            'return_status' => 'hidden',
        ]);

        p21tExpect($sent['status'] === 302, 'invalid status returned ' . $sent['status']);
        p21tExpect(str_contains(p21tHeader($sent, 'Location'), 'status=hidden'),
            'the redirect lost the requested tab: ' . p21tHeader($sent, 'Location'));
        p21tExpect(p21tStatus($ratingId) === 'published', 'an invalid status mutated the row');

        $back = p21tHttp($admin, 'GET', '/ar/admin/instructor-ratings?status=hidden');
        p21tExpect(str_contains($back['body'], 'حالة غير صالحة'), 'the refusal was not explained to staff');
    });

    p21tCheck('hiding through the form removes it from the public page but keeps it for staff', function () use (
        $ratingId, $bodyText, $instructorId, $emailBase
    ): void {
        $admin = p21tJar('admin4');
        p21tLogin($admin, $emailBase . 'admin@novavix.test');

        $page = p21tHttp($admin, 'GET', '/ar/admin/instructor-ratings');
        $sent = p21tHttp($admin, 'POST', '/ar/admin/instructor-ratings/' . $ratingId . '/status', [
            '_token'        => p21tToken($page['body']),
            'status'        => 'hidden',
            'return_status' => 'all',
            'return_q'      => 'منى',
        ]);

        p21tExpect($sent['status'] === 302, 'hide returned ' . $sent['status']);
        p21tExpect(str_contains(p21tHeader($sent, 'Location'), 'status=all'), 'tab lost in redirect');
        p21tExpect(str_contains(p21tHeader($sent, 'Location'), 'q='), 'search term lost in redirect');
        p21tExpect(p21tStatus($ratingId) === 'hidden', 'row not hidden');

        $audit = p21tAudit($ratingId);
        p21tExpect(($audit['action'] ?? '') === 'instructor_rating.status.update', 'audit action missing');
        p21tExpect(str_contains((string) ($audit['metadata'] ?? ''), '"new_status":"hidden"'), 'audit metadata wrong');

        $public = p21tHttp(p21tJar('anon'), 'GET', '/ar/instructors/' . $instructorId);
        p21tExpect($public['status'] === 200, 'public instructor page ' . $public['status']);
        p21tExpect(!str_contains($public['body'], $bodyText), 'the hidden rating is still public');

        $filtered = p21tHttp($admin, 'GET', '/ar/admin/instructor-ratings?status=hidden&q=' . rawurlencode('منى'));
        p21tExpect(str_contains($filtered['body'], $bodyText), 'hidden tab lost the row');
        $form = p21tRatingForm($filtered['body'], $ratingId);
        p21tExpect(str_contains($form, 'value="published"'), 'hidden row offers no restore');
        p21tExpect(str_contains($form, 'إظهار'), 'restore label missing');
        p21tExpect(str_contains($filtered['body'], 'مخفي'), 'status badge missing');
    });

    p21tCheck('a student edit cannot un-hide a moderated rating and says so', function () use (
        $ratingId, $instructorId, $emailBase
    ): void {
        $student = p21tJar('student2');
        p21tLogin($student, $emailBase . 'student@novavix.test');

        $page = p21tHttp($student, 'GET', '/ar/instructors/' . $instructorId);
        p21tExpect($page['status'] === 200, 'instructor page ' . $page['status']);

        $sent = p21tHttp($student, 'POST', '/ar/instructors/' . $instructorId . '/rating', [
            '_token' => p21tToken($page['body']),
            'rating' => '5',
            'body'   => 'عدّلت النص بعد الإخفاء',
        ]);

        p21tExpect($sent['status'] === 302, 'rating edit returned ' . $sent['status']);
        p21tExpect(p21tStatus($ratingId) === 'hidden', 'a student edit un-hid a moderated rating');

        $back = p21tHttp($student, 'GET', '/ar/instructors/' . $instructorId);
        p21tExpect(str_contains($back['body'], 'الإدارة راجعته وأخفته'), 'the student is not told the rating is hidden');
    });

    p21tCheck('a second admin restores the rating to public view', function () use (
        $ratingId, $bodyText, $instructorId, $emailBase
    ): void {
        $admin = p21tJar('admin5');
        p21tLogin($admin, $emailBase . 'admin2@novavix.test');

        $page = p21tHttp($admin, 'GET', '/ar/admin/instructor-ratings?status=hidden');
        $sent = p21tHttp($admin, 'POST', '/ar/admin/instructor-ratings/' . $ratingId . '/status', [
            '_token'        => p21tToken($page['body']),
            'status'        => 'published',
            'return_status' => 'published',
        ]);

        p21tExpect($sent['status'] === 302, 'restore returned ' . $sent['status']);
        p21tExpect(p21tStatus($ratingId) === 'published', 'row not restored');
        p21tExpect(str_contains(p21tHeader($sent, 'Location'), 'status=published'), 'restore lost the tab');

        $public = p21tHttp(p21tJar('anon2'), 'GET', '/ar/instructors/' . $instructorId);
        p21tExpect(str_contains($public['body'], 'عدّلت النص بعد الإخفاء'), 'restored rating is not public again');
        p21tExpect(str_contains($public['body'], 'طالب/ة س'), 'public view exposes more than the initial');
        p21tExpect(!str_contains($public['body'], 'سارة تقييم'), 'public view leaked the full student name');

        $flash = p21tHttp($admin, 'GET', '/ar/admin/instructor-ratings?status=published');
        p21tExpect(str_contains($flash['body'], 'أُظهر التقييم مرة أخرى'), 'no confirmation shown after restore');
    });

    p21tCheck('search and tabs stay consistent for staff across requests', function () use (
        $emailBase, $ratingId
    ): void {
        $admin = p21tJar('admin6');
        p21tLogin($admin, $emailBase . 'admin@novavix.test');

        $blank = p21tHttp($admin, 'GET', '/ar/admin/instructor-ratings?q=' . rawurlencode('%'));
        p21tExpect($blank['status'] === 200, 'symbol search returned ' . $blank['status']);
        p21tExpect(str_contains($blank['body'], 'لا توجد تقييمات مطابقة'), 'symbol search did not show the empty state');

        $student = p21tJar('other');
        p21tLogin($student, $emailBase . 'other@novavix.test');
        $denied = p21tHttp($student, 'POST', '/ar/admin/instructor-ratings/' . $ratingId . '/status', [
            '_token' => '0000000000111111111122222222223333333333',
            'status' => 'hidden',
        ]);
        p21tExpect(in_array($denied['status'], [403, 419], true), 'student moderation returned ' . $denied['status']);
        p21tExpect(p21tStatus($ratingId) === 'published', 'a denied request changed the row');
    });
} finally {
    if ($ratingId > 0) {
        try {
            DB::execute('DELETE FROM nv_activity_log WHERE target_type = "instructor_rating" AND target_id = ?', [$ratingId]);
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    try {
        if ($instructorId > 0) {
            DB::execute('DELETE FROM nv_instructor_ratings WHERE instructor_id = ?', [$instructorId]);
        }
        if ($courseId > 0) {
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$courseId]);
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
        }
    } catch (Throwable $exception) {
        // Best-effort fixture cleanup.
    }

    foreach ($userIds as $userId) {
        try {
            DB::execute('DELETE FROM nv_instructor_ratings WHERE user_id = ?', [$userId]);
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id = ?', [$userId]);
            DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$userId]);
            DB::execute('DELETE FROM nv_course_enrollments WHERE user_id = ?', [$userId]);
            DB::execute('DELETE FROM nv_rate_limits WHERE identifier = ?', ['u' . $userId]);
            DB::execute('DELETE FROM nv_users WHERE id = ?', [$userId]);
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$passed = 0;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'] . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo 'Result: ' . $passed . ' passed, ' . (count($results) - $passed) . ' failed, ' . count($results) . ' total' . PHP_EOL;

exit($passed === count($results) ? 0 : 1);
