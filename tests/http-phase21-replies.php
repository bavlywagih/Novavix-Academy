<?php

declare(strict_types=1);

/**
 * Phase 21 — HTTP tests for official replies to course reviews.
 *
 * Run (test server must already listen on 127.0.0.1:8099 with the test config):
 *   php -S 127.0.0.1:8099 -t . tests/server.php
 *   php tests/http-phase21-replies.php
 *
 * Only the isolated *_test database is touched. Fixtures use the p21hr- slug
 * prefix and phase21.httpreplies.* e-mail prefix and are removed in finally.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;

$base = rtrim((string) Config::get('app.url', ''), '');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];
$jars    = [];

$suffix    = bin2hex(random_bytes(6));
$slugBase  = 'p21hr-' . $suffix . '-';
$emailBase = 'phase21.httpreplies.' . $suffix . '.';
$password  = 'Phase21Http12345';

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

function p21rHttp(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    array $headers = ['Accept: text/html']
): array {
    $ch  = curl_init($base . $path);
    $raw = [];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => $headers,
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

function p21rHeader(array $response, string $name): string
{
    // Stored header names are lower-cased by the curl header callback.
    return implode(' | ', array_map('strval', (array) ($response['headers'][strtolower($name)] ?? [])));
}

function p21rToken(string $html): string
{
    if (preg_match('/name="_token"\s+value="([a-f0-9]{32,})"/', $html, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException('missing CSRF token in the rendered page');
}

function p21rLogin(string $base, string $jar, string $email, string $pass): void
{
    @unlink($jar);

    $form = p21rHttp($base, $jar, 'GET', '/ar/login');
    if ($form['status'] !== 200) {
        throw new RuntimeException('login page ' . $form['status']);
    }

    $login = p21rHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => p21rToken($form['body']),
        'email'    => $email,
        'password' => $pass,
    ]);

    if ($login['status'] !== 302) {
        throw new RuntimeException('login for ' . $email . ' returned ' . $login['status']);
    }
}

function p21rJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase21-replies-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p21rRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    if ($id <= 0) {
        throw new RuntimeException('missing role ' . $name);
    }

    return $id;
}

function p21rUser(int $roleId, string $first, string $email): int
{
    global $password;

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId, $first, 'ردود', $email, password_hash($password, PASSWORD_DEFAULT)]
    );

    return (int) DB::lastInsertId();
}

function p21rReplyBody(int $reviewId): string
{
    $row = DB::fetch('SELECT body FROM nv_review_replies WHERE review_id = ?', [$reviewId]);

    return is_array($row) ? (string) $row['body'] : '';
}

function p21rReplyRole(int $reviewId): string
{
    $row = DB::fetch('SELECT author_role FROM nv_review_replies WHERE review_id = ?', [$reviewId]);

    return is_array($row) ? (string) $row['author_role'] : '';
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

$ownerId = 0;
$otherId = 0;
$adminId = 0;
$studentId = 0;
$courseId = 0;
$courseSlug = '';
$reviewId = 0;

try {
    $ownerId   = p21rUser(p21rRoleId('instructor'), 'P21Owner', $emailBase . 'owner@novavix.test');
    $otherId   = p21rUser(p21rRoleId('instructor'), 'P21Other', $emailBase . 'other@novavix.test');
    $adminId   = p21rUser(p21rRoleId('admin'), 'P21Admin', $emailBase . 'admin@novavix.test');
    $studentId = p21rUser(p21rRoleId('student'), 'P21Student', $emailBase . 'student@novavix.test');

    $courseSlug = $slugBase . 'course';
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, price, status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        ['كورس اختبار الردود HTTP', $courseSlug, 'اختبار', '0.00', 'published', $ownerId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, completed_at, last_activity_at)
         VALUES (?, ?, "completed", NOW(), NOW())',
        [$studentId, $courseId]
    );

    DB::execute(
        'INSERT INTO nv_course_reviews (course_id, user_id, rating, body, status)
         VALUES (?, ?, 5, ?, "published")',
        [$courseId, $studentId, 'الشرح ممتاز لكن الأمثلة قليلة.']
    );
    $reviewId = (int) DB::lastInsertId();

    // Admin fixtures inherit the seeded admin permissions so the real gate runs.
    $adminRoleId = (int) DB::scalar('SELECT role_id FROM nv_users WHERE id = ?', [$adminId]);
    $templateRoleId = (int) DB::scalar(
        'SELECT r.id FROM nv_roles r WHERE r.name = "admin" AND r.id <> ? LIMIT 1',
        [$adminRoleId]
    );
    if ($adminRoleId > 0 && $templateRoleId > 0) {
        DB::execute(
            'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id)
             SELECT ?, permission_id FROM nv_role_permissions WHERE role_id = ?',
            [$adminRoleId, $templateRoleId]
        );
    }

    $ownerJar   = p21rJar('owner');
    $otherJar   = p21rJar('other');
    $adminJar   = p21rJar('admin');
    $studentJar = p21rJar('student');
    $guestJar   = p21rJar('guest');
    $replyPath  = '/ar/reviews/' . $reviewId . '/reply';
    $replyText  = 'أضفنا خمسة أمثلة جديدة في الوحدة الثالثة.';

    p21rCheck('a guest is sent to the login page before any reply is written', function () use ($base, $guestJar, $replyPath, $courseSlug) {
        $response = p21rHttp($base, $guestJar, 'POST', $replyPath, [
            'slug' => $courseSlug,
            'body' => 'رد من زائر',
        ]);

        if ($response['status'] !== 302) {
            throw new RuntimeException('guest reply status ' . $response['status']);
        }

        if (!str_contains(p21rHeader($response, 'Location'), '/ar/login')) {
            throw new RuntimeException('guest was not redirected to login');
        }

        return 'redirected to login';
    });

    p21rCheck('a signed-in student is refused by the route role gate', function () use ($base, $studentJar, $emailBase, $password, $replyPath, $courseSlug, $reviewId) {
        p21rLogin($base, $studentJar, $emailBase . 'student@novavix.test', $password);

        $page   = p21rHttp($base, $studentJar, 'GET', '/ar/courses/' . $courseSlug);
        $token  = p21rToken($page['body']);
        $denied = p21rHttp($base, $studentJar, 'POST', $replyPath, [
            '_token' => $token,
            'slug'   => $courseSlug,
            'body'   => 'رد من طالب',
        ]);

        if ($denied['status'] !== 403) {
            throw new RuntimeException('student reply status ' . $denied['status']);
        }

        if (p21rReplyBody($reviewId) !== '') {
            throw new RuntimeException('a refused student reply was stored');
        }

        return '403 for students';
    });

    p21rCheck('the course owner sees a reply form on the public review', function () use ($base, $ownerJar, $emailBase, $password, $courseSlug) {
        p21rLogin($base, $ownerJar, $emailBase . 'owner@novavix.test', $password);

        $page = p21rHttp($base, $ownerJar, 'GET', '/ar/courses/' . $courseSlug);

        if ($page['status'] !== 200) {
            throw new RuntimeException('course page ' . $page['status']);
        }

        if (!str_contains($page['body'], 'review-reply-form')) {
            throw new RuntimeException('reply form missing for the course owner');
        }

        return 'form rendered';
    });

    p21rCheck('a missing CSRF token is rejected with 419 and stores nothing', function () use ($base, $ownerJar, $replyPath, $courseSlug, $reviewId) {
        $response = p21rHttp($base, $ownerJar, 'POST', $replyPath, [
            'slug' => $courseSlug,
            'body' => 'رد بدون توكن',
        ]);

        if ($response['status'] !== 419) {
            throw new RuntimeException('statusless-token reply returned ' . $response['status']);
        }

        if (p21rReplyBody($reviewId) !== '') {
            throw new RuntimeException('an unauthenticated write was stored');
        }

        return '419 + no write';
    });

    p21rCheck('the owner publishes a reply that the public page renders', function () use ($base, $ownerJar, $replyPath, $courseSlug, $replyText, $reviewId) {
        $page  = p21rHttp($base, $ownerJar, 'GET', '/ar/courses/' . $courseSlug);
        $saved = p21rHttp($base, $ownerJar, 'POST', $replyPath, [
            '_token' => p21rToken($page['body']),
            'slug'   => $courseSlug,
            'body'   => $replyText,
        ]);

        if ($saved['status'] !== 302) {
            throw new RuntimeException('owner reply status ' . $saved['status']);
        }

        if (p21rReplyBody($reviewId) !== $replyText) {
            throw new RuntimeException('reply not stored: ' . p21rReplyBody($reviewId));
        }

        $guestView = p21rHttp($base, p21rJar('anon'), 'GET', '/ar/courses/' . $courseSlug);

        if (!str_contains($guestView['body'], $replyText) || !str_contains($guestView['body'], 'رد المدرّب')) {
            throw new RuntimeException('public page does not show the instructor reply');
        }

        return 'stored + visible to visitors';
    });

    p21rCheck('another instructor cannot overwrite the reply of a course they do not own', function () use ($base, $otherJar, $emailBase, $password, $replyPath, $courseSlug, $reviewId, $replyText) {
        p21rLogin($base, $otherJar, $emailBase . 'other@novavix.test', $password);

        $page   = p21rHttp($base, $otherJar, 'GET', '/ar/courses/' . $courseSlug);
        $stolen = p21rHttp($base, $otherJar, 'POST', $replyPath, [
            '_token' => p21rToken($page['body']),
            'slug'   => $courseSlug,
            'body'   => 'رد منتحل من مدرب آخر',
        ]);

        if ($stolen['status'] !== 302) {
            throw new RuntimeException('foreign reply status ' . $stolen['status']);
        }

        if (p21rReplyBody($reviewId) !== $replyText) {
            throw new RuntimeException('a foreign instructor changed the stored reply');
        }

        return 'ownership enforced over HTTP';
    });

    p21rCheck('an empty reply body is refused and leaves the reply untouched', function () use ($base, $ownerJar, $replyPath, $courseSlug, $reviewId, $replyText) {
        $page = p21rHttp($base, $ownerJar, 'GET', '/ar/courses/' . $courseSlug);

        p21rHttp($base, $ownerJar, 'POST', $replyPath, [
            '_token' => p21rToken($page['body']),
            'slug'   => $courseSlug,
            'body'   => "   \n  ",
        ]);

        if (p21rReplyBody($reviewId) !== $replyText) {
            throw new RuntimeException('an empty body wiped the stored reply');
        }

        return 'validated server-side';
    });

    p21rCheck('the student is notified in the notification center', function () use ($base, $studentJar, $courseSlug) {
        $page = p21rHttp($base, $studentJar, 'GET', '/ar/student/notifications');

        if ($page['status'] !== 200) {
            throw new RuntimeException('notifications page ' . $page['status']);
        }

        if (!str_contains($page['body'], 'وصلك رد على تقييمك')) {
            throw new RuntimeException('reply notification missing');
        }

        if (!str_contains($page['body'], $courseSlug)) {
            throw new RuntimeException('notification does not link back to the course');
        }

        return 'notification delivered';
    });

    p21rCheck('the admin table exposes the reply editor and labels admin answers', function () use ($base, $adminJar, $emailBase, $password, $replyPath, $reviewId) {
        p21rLogin($base, $adminJar, $emailBase . 'admin@novavix.test', $password);

        $page = p21rHttp($base, $adminJar, 'GET', '/ar/admin/reviews');

        if ($page['status'] !== 200) {
            throw new RuntimeException('admin reviews page ' . $page['status']);
        }

        if (!str_contains($page['body'], 'admin-reply-editor')) {
            throw new RuntimeException('admin reply editor missing');
        }

        if (!str_contains($page['body'], 'رد الأكاديمية')) {
            throw new RuntimeException('reply column header missing');
        }

        $saved = p21rHttp($base, $adminJar, 'POST', $replyPath, [
            '_token' => p21rToken($page['body']),
            'from'   => 'admin',
            'body'   => 'راجعت الإدارة التقييم مع المدرّب.',
        ]);

        if ($saved['status'] !== 302 || !str_contains(p21rHeader($saved, 'Location'), '/ar/admin/reviews')) {
            throw new RuntimeException('admin reply did not return to the table: ' . p21rHeader($saved, 'Location'));
        }

        if (p21rReplyRole($reviewId) !== 'admin') {
            throw new RuntimeException('admin author role not recorded');
        }

        return 'admin answer stored';
    });

    p21rCheck('deleting the reply removes it from the table and the page', function () use ($base, $ownerJar, $courseSlug, $reviewId, $replyPath) {
        $page = p21rHttp($base, $ownerJar, 'GET', '/ar/courses/' . $courseSlug);
        $row  = DB::fetch('SELECT id FROM nv_review_replies WHERE review_id = ?', [$reviewId]);
        if (!is_array($row)) {
            throw new RuntimeException('reply row missing before the delete');
        }

        $deleted = p21rHttp($base, $ownerJar, 'POST', $replyPath . '/delete', [
            '_token' => p21rToken($page['body']),
            'slug'   => $courseSlug,
        ]);

        if ($deleted['status'] !== 302) {
            throw new RuntimeException('delete status ' . $deleted['status']);
        }

        if (p21rReplyBody($reviewId) !== '') {
            throw new RuntimeException('reply survived the delete');
        }

        $after = p21rHttp($base, $ownerJar, 'GET', '/ar/courses/' . $courseSlug);
        if (str_contains($after['body'], 'راجعت الإدارة التقييم مع المدرّب.')) {
            throw new RuntimeException('deleted reply still rendered');
        }

        return 'removed end to end';
    });
} finally {
    p21rPurge(array_filter([$ownerId, $otherId, $adminId, $studentId]), array_filter([$courseId]));

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$failed = 0;

foreach ($results as $result) {
    if (!$result['ok']) {
        $failed += 1;
    }

    printf("[%s] %s — %s\n", $result['ok'] ? 'PASS' : 'FAIL', $result['name'], $result['detail']);
}

printf("\nPhase 21 reply HTTP: %d passed, %d failed.\n", count($results) - $failed, $failed);

exit($failed === 0 ? 0 : 1);
