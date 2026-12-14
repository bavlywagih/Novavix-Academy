<?php

declare(strict_types=1);

/**
 * Phase 21 — HTTP tests for the purchase-enquiry flow and instructor ratings.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase21.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase21.http.* e-mail prefix and p21http- slug prefix and are removed
 * afterwards. Payment methods are deactivated inside this run and restored in
 * the finally block.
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
$slugBase  = 'p21http-' . $suffix . '-';
$emailBase = 'phase21.http.' . $suffix . '.';
$password  = 'Phase21Http12345';

function p21hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p21hExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed>|null $data
 * @param array<int, string> $headers
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function p21hHttp(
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
                $raw[strtolower(trim($parts[0]))][] = trim($line === '' ? '' : trim($parts[1]));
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

function p21hHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function p21hToken(string $html, string $needle): string
{
    if (preg_match('/name="_token"\s+value="([a-f0-9]{32,})"/', $html, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException('missing CSRF token for ' . $needle);
}

function p21hLogin(string $base, string $jar, string $email, string $pass): void
{
    @unlink($jar);

    $form = p21hHttp($base, $jar, 'GET', '/ar/login');
    p21hExpect($form['status'] === 200, 'login page ' . $form['status']);

    $login = p21hHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => p21hToken($form['body'], 'login'),
        'email'    => $email,
        'password' => $pass,
    ]);

    p21hExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p21hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase21-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p21hRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p21hExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p21hUser(int $roleId, string $first, string $email, string $pass): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId, $first, 'Http', $email, password_hash($pass, PASSWORD_DEFAULT)]
    );

    return (int) DB::lastInsertId();
}

$studentId    = 0;
$instructorId = 0;
$adminId      = 0;
$courseId     = 0;
$methodsWere  = [];

try {
    $studentId    = p21hUser(p21hRoleId('student'), 'P21Student', $emailBase . 'student@novavix.test', $password);
    $instructorId = p21hUser(p21hRoleId('instructor'), 'P21Teacher', $emailBase . 'teacher@novavix.test', $password);
    $adminId      = p21hUser(p21hRoleId('admin'), 'P21Admin', $emailBase . 'admin@novavix.test', $password);

    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, price, status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        ['دورة اختبار HTTP 21', $slugBase . 'course', 'اختبار', '500.00', 'published', $instructorId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();
    $courseSlug = $slugBase . 'course';

    // Admin role permissions mirror the seeded admin role so the gate is real.
    $adminRoleId = (int) DB::scalar('SELECT role_id FROM nv_users WHERE id = ?', [$adminId]);
    $templateRoleId = (int) DB::scalar(
        'SELECT r.id FROM nv_roles r WHERE r.name = "admin" AND r.id <> ? LIMIT 1',
        [$adminRoleId]
    );

    if ($templateRoleId > 0 && $adminRoleId > 0) {
        DB::execute(
            'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id)
             SELECT ?, permission_id FROM nv_role_permissions WHERE role_id = ?',
            [$adminRoleId, $templateRoleId]
        );
    }

    $methodsWere = DB::fetchAll('SELECT id, is_active FROM nv_payment_methods');
    DB::execute('UPDATE nv_payment_methods SET is_active = 0');

    $studentJar = p21hJar('student');
    $adminJar   = p21hJar('admin');
    $guestJar   = p21hJar('guest');

    p21hCheck('the checkout page offers an enquiry form when no method is active', function () use ($base, $studentJar, $emailBase, $password, $courseSlug) {
        p21hLogin($base, $studentJar, $emailBase . 'student@novavix.test', $password);

        $page = p21hHttp($base, $studentJar, 'GET', '/ar/student/checkout/' . $courseSlug);
        p21hExpect($page['status'] === 200, 'checkout status ' . $page['status']);
        p21hExpect(str_contains($page['body'], 'checkout-request-form'), 'enquiry form missing');
        p21hExpect(str_contains($page['body'], 'لا توجد طرق دفع متاحة حاليًا'), 'Arabic empty state missing');
        p21hExpect(!str_contains($page['body'], 'name="payment_method_id"'), 'order form still rendered');

        return 'enquiry form shown';
    });

    p21hCheck('a student enquiry is stored and the page switches to the pending state', function () use ($base, $studentJar, $courseSlug, $studentId, $courseId) {
        $page = p21hHttp($base, $studentJar, 'GET', '/ar/student/checkout/' . $courseSlug);
        $sent = p21hHttp($base, $studentJar, 'POST', '/ar/student/purchase-requests', [
            '_token' => p21hToken($page['body'], 'purchase'),
            'slug'   => $courseSlug,
            'phone'  => '01099887766',
            'note'   => 'ملاحظة اختبار',
        ]);

        p21hExpect($sent['status'] === 302, 'submit status ' . $sent['status']);

        $row = DB::fetch('SELECT * FROM nv_purchase_requests WHERE user_id = ? AND course_id = ?', [$studentId, $courseId]);
        p21hExpect($row !== null && (string) $row['phone'] === '01099887766', 'enquiry row missing');
        p21hExpect((string) $row['status'] === 'new', 'enquiry status wrong');

        $after = p21hHttp($base, $studentJar, 'GET', '/ar/student/checkout/' . $courseSlug);
        p21hExpect(str_contains($after['body'], 'checkout-request-pending'), 'pending state missing');
        p21hExpect(!str_contains($after['body'], 'checkout-request-form'), 'form still offered after submitting');

        return 'stored + pending';
    });

    p21hCheck('guests and students cannot reach the admin enquiry page', function () use ($base, $guestJar, $studentJar) {
        $guest = p21hHttp($base, $guestJar, 'GET', '/ar/admin/purchase-requests');
        p21hExpect($guest['status'] === 302, 'guest status ' . $guest['status']);

        $student = p21hHttp($base, $studentJar, 'GET', '/ar/admin/purchase-requests');
        p21hExpect($student['status'] === 403 || $student['status'] === 302, 'student status ' . $student['status']);

        return 'admin only';
    });

    p21hCheck('an administrator sees the enquiry and can move it to contacted', function () use ($base, $adminJar, $emailBase, $password, $courseId) {
        p21hLogin($base, $adminJar, $emailBase . 'admin@novavix.test', $password);

        $page = p21hHttp($base, $adminJar, 'GET', '/ar/admin/purchase-requests');
        p21hExpect($page['status'] === 200, 'admin page ' . $page['status']);
        p21hExpect(str_contains($page['body'], '01099887766'), 'phone missing');
        p21hExpect(str_contains($page['body'], 'طلبات الشراء'), 'Arabic heading missing');

        $row = DB::fetch('SELECT id FROM nv_purchase_requests WHERE course_id = ? ORDER BY id DESC LIMIT 1', [$courseId]);
        p21hExpect($row !== null, 'fixture enquiry missing');

        $updated = p21hHttp($base, $adminJar, 'POST', '/ar/admin/purchase-requests/' . (int) $row['id'] . '/status', [
            '_token'  => p21hToken($page['body'], 'status'),
            'status'  => 'contacted',
            'admin_note' => 'تم الاتصال',
        ]);
        p21hExpect($updated['status'] === 302, 'update status ' . $updated['status']);

        $stored = DB::fetch('SELECT status, handled_by FROM nv_purchase_requests WHERE id = ?', [(int) $row['id']]);
        p21hExpect((string) ($stored['status'] ?? '') === 'contacted', 'status not stored');
        p21hExpect((int) ($stored['handled_by'] ?? 0) > 0, 'handler not audited');

        return 'admin review works';
    });

    p21hCheck('an un-enrolled student cannot rate an instructor through HTTP', function () use ($base, $studentJar, $instructorId) {
        $page = p21hHttp($base, $studentJar, 'GET', '/ar/instructors/' . $instructorId);
        p21hExpect($page['status'] === 200, 'instructor page ' . $page['status']);
        p21hExpect(str_contains($page['body'], 'instructor-ratings'), 'rating section missing');
        p21hExpect(!str_contains($page['body'], 'action="' . url('instructors/' . $instructorId . '/rating') . '"'), 'rating form offered without enrolment');

        $source = p21hHttp($base, $studentJar, 'GET', '/ar/student/profile');
        p21hExpect($source['status'] === 200, 'profile page ' . $source['status']);

        $denied = p21hHttp($base, $studentJar, 'POST', '/ar/instructors/' . $instructorId . '/rating', [
            '_token' => p21hToken($source['body'], 'profile'),
            'rating' => 5,
            'body'   => 'لا يجب أن يُحفظ',
        ]);
        p21hExpect($denied['status'] === 302, 'rating status ' . $denied['status']);
        p21hExpect(str_contains(p21hHeader($denied, 'location'), 'instructors/' . $instructorId), 'no redirect back to the instructor page');

        $count = (int) DB::scalar('SELECT COUNT(*) FROM nv_instructor_ratings WHERE instructor_id = ?', [$instructorId]);
        p21hExpect($count === 0, 'rating stored without enrolment');

        return 'enrolment enforced';
    });

    p21hCheck('after enrolment the rating saves and stays anonymous publicly', function () use ($base, $studentJar, $instructorId, $courseId, $studentId, $emailBase) {
        DB::execute(
            'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, completed_at)
             VALUES (?, ?, "active", "self", NOW())',
            [$studentId, $courseId]
        );

        $page = p21hHttp($base, $studentJar, 'GET', '/ar/instructors/' . $instructorId);
        $saved = p21hHttp($base, $studentJar, 'POST', '/ar/instructors/' . $instructorId . '/rating', [
            '_token' => p21hToken($page['body'], 'rating'),
            'rating' => 4,
            'body'   => 'شرح واضح',
        ]);
        p21hExpect($saved['status'] === 302, 'rating status ' . $saved['status']);

        $row = DB::fetch('SELECT rating FROM nv_instructor_ratings WHERE instructor_id = ?', [$instructorId]);
        p21hExpect($row !== null && (int) $row['rating'] === 4, 'rating not stored');

        $guestJar = p21hJar('guest-view');
        $public = p21hHttp($base, $guestJar, 'GET', '/ar/instructors/' . $instructorId);
        p21hExpect($public['status'] === 200, 'public page ' . $public['status']);
        p21hExpect(str_contains($public['body'], 'شرح واضح'), 'public comment missing');
        p21hExpect(!str_contains($public['body'], $emailBase . 'student@novavix.test'), 'reviewer e-mail leaked');
        p21hExpect(!str_contains($public['body'], 'P21Student'), 'reviewer name leaked');
        p21hExpect(str_contains($public['body'], 'طالب/ة'), 'anonymous label missing');

        return 'stored + anonymous';
    });

    p21hCheck('the rating prompts render only inside the signed-in dashboard', function () use ($base, $studentJar) {
        $page = p21hHttp($base, $studentJar, 'GET', '/ar/student');
        p21hExpect($page['status'] === 200, 'dashboard ' . $page['status']);
        p21hExpect(str_contains($page['body'], 'data-rating-prompts'), 'prompt container missing');
        p21hExpect(str_contains($page['body'], 'data-rating-prompt="course"'), 'course prompt missing');
        p21hExpect(str_contains(p21hHeader($page, 'cache-control'), 'no-store'), 'dashboard is cacheable');
        p21hExpect(substr_count($page['body'], 'data-rating-prompt=') === substr_count($page['body'], 'class="review-prompt"'), 'prompt markup unbalanced');

        $guestJar = p21hJar('guest-prompts');
        $guest = p21hHttp($base, $guestJar, 'GET', '/ar/student');
        p21hExpect($guest['status'] === 302, 'guest dashboard status ' . $guest['status']);
        p21hExpect(!str_contains($guest['body'], 'data-rating-prompts'), 'prompts leaked to guests');

        return 'prompts are private';
    });
} finally {
    foreach ([$GLOBALS['courseId'] ?? 0] as $cid) {
        if ($cid > 0) {
            DB::execute('DELETE FROM nv_purchase_requests WHERE course_id = ?', [$cid]);
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$cid]);
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$cid]);
        }
    }

    $iid = (int) ($GLOBALS['instructorId'] ?? 0);
    if ($iid > 0) {
        DB::execute('DELETE FROM nv_instructor_ratings WHERE instructor_id = ?', [$iid]);
    }

    foreach ([$GLOBALS['studentId'] ?? 0, $GLOBALS['instructorId'] ?? 0, $GLOBALS['adminId'] ?? 0] as $uid) {
        if ($uid > 0) {
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id = ?', [$uid]);
            DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$uid]);
            DB::execute('DELETE FROM nv_course_reviews WHERE user_id = ?', [$uid]);
            DB::execute('DELETE FROM nv_instructor_ratings WHERE user_id = ?', [$uid]);
            DB::execute('DELETE FROM nv_users WHERE id = ?', [$uid]);
        }
    }

    foreach ((array) $methodsWere as $method) {
        DB::execute('UPDATE nv_payment_methods SET is_active = ? WHERE id = ?', [(int) $method['is_active'], (int) $method['id']]);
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
