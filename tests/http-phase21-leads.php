<?php

declare(strict_types=1);

/**
 * Phase 21 SP3 — HTTP tests for purchase enquiry notifications.
 *
 * Run (test server must already listen on 127.0.0.1:8099 with the test config):
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   php tests/http-phase21-leads.php
 *
 * Test database only. Fixtures use the p21hl- slug prefix and the
 * phase21.httpleads.* e-mail prefix; payment methods are deactivated for the
 * run and restored in the finally block.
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
$slug      = 'p21hl-' . $suffix;
$emailBase = 'phase21.httpleads.' . $suffix . '.';
$password  = 'Phase21Http12345';
$phone     = '01012345678';
$note      = 'أفضل التحويل البنكي أو الاستلام.';
$courseTitle = 'كورس تنبيهات الطلبات';

function p21hlCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p21hlExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p21hlHttp(string $jar, string $method, string $path, ?array $data = null): array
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

function p21hlHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][strtolower($name)] ?? [])));
}

function p21hlToken(string $html): string
{
    if (preg_match('/name="_token"\s+value="([a-f0-9]{32,})"/', $html, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException('missing CSRF token in the rendered page');
}

function p21hlLogin(string $jar, string $email): void
{
    global $password;

    @unlink($jar);

    $form = p21hlHttp($jar, 'GET', '/ar/login');
    p21hlExpect($form['status'] === 200, 'login page returned ' . $form['status']);

    $login = p21hlHttp($jar, 'POST', '/ar/login', [
        '_token'   => p21hlToken($form['body']),
        'email'    => $email,
        'password' => $password,
    ]);

    p21hlExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p21hlJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase21-leads-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p21hlRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p21hlExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p21hlUser(string $role, string $first, string $email): int
{
    global $password;

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p21hlRoleId($role), $first, 'طلب', $email, password_hash($password, PASSWORD_DEFAULT)]
    );

    return (int) DB::lastInsertId();
}

/**
 * @return array<int, array<string, mixed>>
 */
function p21hlNotifs(int $userId, string $type): array
{
    return DB::fetchAll(
        'SELECT * FROM nv_notifications WHERE user_id = ? AND type = ? ORDER BY id ASC',
        [$userId, $type]
    );
}

function p21hlRequestStatus(int $id): string
{
    $row = DB::fetch('SELECT status FROM nv_purchase_requests WHERE id = ?', [$id]);

    return is_array($row) ? (string) $row['status'] : '';
}

/** Re-reads the redirect target with the same cookie jar so the flash survives. */
function p21hlFollow(string $jar, array $response): array
{
    $location = p21hlHeader($response, 'location');

    if ($response['status'] !== 302 || $location === '') {
        return p21hlHttp($jar, 'GET', '/ar/admin/purchase-requests');
    }

    $path = str_starts_with($location, $GLOBALS['base'])
        ? substr($location, strlen($GLOBALS['base']))
        : (str_starts_with($location, '/') ? $location : '/' . $location);

    return p21hlHttp($jar, 'GET', $path);
}

$adminId      = 0;
$adminTwoId   = 0;
$instructorId = 0;
$studentId    = 0;
$otherId      = 0;
$courseId     = 0;
$requestId    = 0;
$userIds      = [];
$payments     = [];

try {
    $adminId      = p21hlUser('admin', 'P21HLAdmin', $emailBase . 'admin@novavix.test');
    $adminTwoId   = p21hlUser('admin', 'P21HLAdmin2', $emailBase . 'admin2@novavix.test');
    $instructorId = p21hlUser('instructor', 'منى', $emailBase . 'inst@novavix.test');
    $studentId    = p21hlUser('student', 'سارة', $emailBase . 'student@novavix.test');
    $otherId      = p21hlUser('student', 'آخر', $emailBase . 'other@novavix.test');
    $userIds      = [$adminId, $adminTwoId, $instructorId, $studentId, $otherId];

    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, price, status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, 950, "published", ?, ?, ?)',
        [$courseTitle, $slug, 'ملخص', 'وصف قصير.', $instructorId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();

    // The enquiry surface only appears when a paid course has no live payment
    // method, so the suite turns them off and puts them back afterwards.
    if (DB::scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = "nv_payment_methods"') > 0) {
        $payments = array_map('intval', array_column(
            DB::fetchAll('SELECT id FROM nv_payment_methods WHERE is_active = 1'),
            'id'
        ));
        DB::execute('UPDATE nv_payment_methods SET is_active = 0 WHERE is_active = 1');
    } else {
        $payments = [-1];
    }

    p21hlCheck('the queue and the enquiry endpoint are closed to guests and students', function () use ($emailBase, $slug): void {
        $guest = p21hlHttp(p21hlJar('guest'), 'GET', '/ar/admin/purchase-requests');
        p21hlExpect($guest['status'] === 302, 'guest queue status ' . $guest['status']);
        p21hlExpect(str_contains(p21hlHeader($guest, 'Location'), '/ar/login'), 'guest was not sent to login');

        $student = p21hlJar('student-gate');
        p21hlLogin($student, $emailBase . 'student@novavix.test');
        $asStudent = p21hlHttp($student, 'GET', '/ar/admin/purchase-requests');
        p21hlExpect($asStudent['status'] === 403, 'student queue status ' . $asStudent['status']);

        $guestSend = p21hlHttp(p21hlJar('guest-send'), 'POST', '/ar/student/purchase-requests', [
            'slug' => $slug, 'phone' => $GLOBALS['phone'], 'note' => '',
        ]);
        p21hlExpect($guestSend['status'] === 302, 'guest send status ' . $guestSend['status']);
        p21hlExpect(str_contains(p21hlHeader($guestSend, 'Location'), '/ar/login'), 'guest enquiry was not sent to login');

        $teacher = p21hlJar('instructor');
        p21hlLogin($teacher, $emailBase . 'inst@novavix.test');
        $asTeacher = p21hlHttp($teacher, 'GET', '/ar/admin/purchase-requests');
        p21hlExpect($asTeacher['status'] === 403, 'instructor queue status ' . $asTeacher['status']);
    });

    p21hlCheck('checkout offers the enquiry form while no payment method is live', function () use ($emailBase, $slug): void {
        $student = p21hlJar('student-checkout');
        p21hlLogin($student, $emailBase . 'student@novavix.test');

        $page = p21hlHttp($student, 'GET', '/ar/student/checkout/' . $slug);
        p21hlExpect($page['status'] === 200, 'checkout status ' . $page['status']);
        p21hlExpect(str_contains($page['body'], 'checkout-request-form'), 'enquiry form missing');
        p21hlExpect(str_contains($page['body'], 'name="phone"'), 'phone field missing');
        p21hlExpect(str_contains($page['body'], '/ar/student/purchase-requests'), 'form action missing');
    });

    p21hlCheck('a submitted enquiry reaches staff and appears in the queue', function () use ($emailBase, $slug, $phone, $note, $courseTitle): void {
        $student = p21hlJar('student-send');
        p21hlLogin($student, $emailBase . 'student@novavix.test');

        $page  = p21hlHttp($student, 'GET', '/ar/student/checkout/' . $slug);
        $token = p21hlToken($page['body']);

        $sent = p21hlHttp($student, 'POST', '/ar/student/purchase-requests', [
            '_token' => $token, 'slug' => $slug, 'phone' => $phone, 'note' => $note,
        ]);
        p21hlExpect($sent['status'] === 302, 'send status ' . $sent['status']);
        p21hlExpect(str_contains(p21hlHeader($sent, 'Location'), '/ar/student/checkout/' . $slug), 'wrong redirect target');

        $after = p21hlHttp($student, 'GET', '/ar/student/checkout/' . $slug);
        p21hlExpect(str_contains($after['body'], 'تم إرسال طلبك') || str_contains($after['body'], 'قيد المتابعة'), 'no confirmation for the student');
        p21hlExpect(str_contains($after['body'], 'checkout-request-pending'), 'pending panel missing');

        $requestId = (int) DB::scalar(
            'SELECT id FROM nv_purchase_requests WHERE user_id = ? AND course_id = ? ORDER BY id DESC LIMIT 1',
            [$GLOBALS['studentId'], $GLOBALS['courseId']]
        );
        $GLOBALS['requestId'] = $requestId;
        p21hlExpect($requestId > 0, 'enquiry row was not stored');

        // Both fixture admins are active staff, so both must have been told.
        foreach (['admin' => $GLOBALS['adminId'], 'admin2' => $GLOBALS['adminTwoId']] as $label => $id) {
            $rows = p21hlNotifs($id, 'purchase_request');
            p21hlExpect(count($rows) === 1, $label . ' got ' . count($rows) . ' staff notifications');
            p21hlExpect(str_contains((string) $rows[0]['title_ar'], $courseTitle), 'staff title missing the course');
            p21hlExpect(str_contains((string) $rows[0]['body_ar'], $phone), 'staff body missing the phone');
        }

        p21hlExpect(p21hlNotifs($GLOBALS['instructorId'], 'purchase_request') === [], 'instructor was notified');
        p21hlExpect(p21hlNotifs($GLOBALS['studentId'], 'purchase_request') === [], 'student got the staff copy');

        $admin = p21hlJar('admin');
        p21hlLogin($admin, $emailBase . 'admin@novavix.test');
        $queue = p21hlHttp($admin, 'GET', '/ar/admin/purchase-requests?status=new');
        p21hlExpect($queue['status'] === 200, 'queue status ' . $queue['status']);
        p21hlExpect(str_contains($queue['body'], $phone), 'phone missing from the queue');
        p21hlExpect(str_contains($queue['body'], $note), 'note missing from the queue');
        p21hlExpect(str_contains($queue['body'], 'سارة'), 'student name missing');
        p21hlExpect(str_contains($queue['body'], 'id="purchase-' . $requestId . '"'), 'row anchor missing');
        p21hlExpect(str_contains($queue['body'], 'admin-subnav-count'), 'sidebar badge missing');

        // The staff bell shows the new lead.
        $bell = p21hlHttp($admin, 'GET', '/ar/student/notifications');
        p21hlExpect($bell['status'] === 200, 'staff notifications status ' . $bell['status']);
        p21hlExpect(str_contains($bell['body'], 'طلب شراء جديد'), 'staff notification not rendered');
    });

    p21hlCheck('a duplicate enquiry is refused without a second notification', function () use ($emailBase, $slug, $phone): void {
        $student = p21hlJar('student-dup');
        p21hlLogin($student, $emailBase . 'student@novavix.test');

        // The checkout page now shows the pending panel instead of a second
        // form, so the CSRF token is taken from another page of the session.
        $checkout = p21hlHttp($student, 'GET', '/ar/student/checkout/' . $slug);
        p21hlExpect(str_contains($checkout['body'], 'checkout-request-pending'), 'pending panel missing after the first enquiry');
        p21hlExpect(!str_contains($checkout['body'], 'checkout-request-form'), 'a second form was offered while a lead is open');

        $forms = p21hlHttp($student, 'GET', '/ar/student/profile');
        $token = p21hlToken($forms['body']);
        $count = (int) DB::scalar('SELECT COUNT(*) FROM nv_purchase_requests WHERE course_id = ?', [$GLOBALS['courseId']]);

        $again = p21hlHttp($student, 'POST', '/ar/student/purchase-requests', [
            '_token' => $token, 'slug' => $slug, 'phone' => $phone, 'note' => 'محاولة ثانية',
        ]);
        p21hlExpect($again['status'] === 302, 'duplicate status ' . $again['status']);

        $after = p21hlHttp($student, 'GET', '/ar/student/checkout/' . $slug);
        p21hlExpect(str_contains($after['body'], 'لديك طلب شراء مفتوح'), 'duplicate was not explained to the student');
        p21hlExpect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_purchase_requests WHERE course_id = ?', [$GLOBALS['courseId']]) === $count,
            'duplicate row was stored'
        );
        p21hlExpect(count(p21hlNotifs($GLOBALS['adminId'], 'purchase_request')) === 1, 'duplicate notified staff again');
    });

    p21hlCheck('staff moderation without a CSRF token changes nothing', function () use ($emailBase): void {
        $student = p21hlJar('student-forge');
        p21hlLogin($student, $emailBase . 'student@novavix.test');
        $asStudent = p21hlHttp($student, 'POST', '/ar/admin/purchase-requests/' . $GLOBALS['requestId'] . '/status', [
            'status' => 'closed', 'admin_note' => '', 'return_status' => 'new',
        ]);
        p21hlExpect($asStudent['status'] === 403, 'student moderation status ' . $asStudent['status']);
        p21hlExpect(p21hlRequestStatus($GLOBALS['requestId']) === 'new', 'student moved the enquiry');

        $admin = p21hlJar('admin-token');
        p21hlLogin($admin, $emailBase . 'admin@novavix.test');
        $page  = p21hlHttp($admin, 'GET', '/ar/admin/purchase-requests?status=new');
        p21hlExpect(str_contains($page['body'], 'name="_token"'), 'no token on the queue page');

        $noToken = p21hlHttp($admin, 'POST', '/ar/admin/purchase-requests/' . $GLOBALS['requestId'] . '/status', [
            'status' => 'closed', 'admin_note' => '', 'return_status' => 'new',
        ]);
        p21hlExpect($noToken['status'] === 419, 'tokenless moderation status ' . $noToken['status']);
        p21hlExpect(p21hlRequestStatus($GLOBALS['requestId']) === 'new', 'tokenless POST still moved the status');
        p21hlExpect(p21hlNotifs($GLOBALS['studentId'], 'purchase_update') === [], 'tokenless POST still notified the student');
    });

    p21hlCheck('contacting the student is visible in their notification centre', function () use ($emailBase, $courseTitle): void {
        $admin = p21hlJar('admin-act');
        p21hlLogin($admin, $emailBase . 'admin@novavix.test');
        $page  = p21hlHttp($admin, 'GET', '/ar/admin/purchase-requests?status=new');

        $sent = p21hlHttp($admin, 'POST', '/ar/admin/purchase-requests/' . $GLOBALS['requestId'] . '/status', [
            '_token' => p21hlToken($page['body']),
            'status' => 'contacted',
            'admin_note' => 'اتصلنا بها، ستدفع تحويلًا.',
            'return_status' => 'new',
        ]);
        p21hlExpect($sent['status'] === 302, 'status POST returned ' . $sent['status']);
        p21hlExpect(str_contains(p21hlHeader($sent, 'Location'), 'status=new'), 'return tab was ignored');
        p21hlExpect(p21hlRequestStatus($GLOBALS['requestId']) === 'contacted', 'status did not move');

        $back = p21hlHttp($admin, 'GET', '/ar/admin/purchase-requests?status=contacted');
        p21hlExpect(str_contains($back['body'], 'تم تحديث طلب الشراء'), 'success flash missing');
        p21hlExpect(str_contains($back['body'], 'اتصلنا بها'), 'admin note was not kept');
        p21hlExpect(str_contains($back['body'], 'id="purchase-' . $GLOBALS['requestId'] . '"'), 'moved row is not anchorable');

        $rows = p21hlNotifs($GLOBALS['studentId'], 'purchase_update');
        p21hlExpect(count($rows) === 1, 'student has ' . count($rows) . ' updates');
        p21hlExpect(str_contains((string) $rows[0]['title_ar'], $courseTitle), 'student title missing the course');

        $centre = p21hlJar('student-centre');
        p21hlLogin($centre, $emailBase . 'student@novavix.test');
        $seen = p21hlHttp($centre, 'GET', '/ar/student/notifications');
        p21hlExpect($seen['status'] === 200, 'student centre status ' . $seen['status']);
        p21hlExpect(str_contains($seen['body'], 'تحديث طلب الشراء'), 'student does not see the update');

        $checkout = p21hlJar('student-checkout2');
        p21hlLogin($checkout, $emailBase . 'student@novavix.test');
        $page = p21hlHttp($checkout, 'GET', '/ar/student/checkout/' . $GLOBALS['slug']);
        p21hlExpect(str_contains($page['body'], 'is-contacted'), 'checkout does not show the contacted stage');
        p21hlExpect(str_contains($page['body'], 'تابع فريق الأكاديمية طلبك'), 'contacted wording missing');
    });

    p21hlCheck('closing tells the student again and reopens the enquiry form', function () use ($emailBase): void {
        $admin = p21hlJar('admin-close');
        p21hlLogin($admin, $emailBase . 'admin@novavix.test');
        $page  = p21hlHttp($admin, 'GET', '/ar/admin/purchase-requests?status=contacted');

        $closed = p21hlHttp($admin, 'POST', '/ar/admin/purchase-requests/' . $GLOBALS['requestId'] . '/status', [
            '_token' => p21hlToken($page['body']),
            'status' => 'closed',
            'admin_note' => 'تم الدفع خارج المنصة.',
            'return_status' => 'contacted',
        ]);
        p21hlExpect($closed['status'] === 302, 'close status ' . $closed['status']);
        p21hlExpect(p21hlRequestStatus($GLOBALS['requestId']) === 'closed', 'enquiry was not closed');

        $rows = p21hlNotifs($GLOBALS['studentId'], 'purchase_update');
        p21hlExpect(count($rows) === 2, 'expected two student updates, got ' . count($rows));
        p21hlExpect(str_contains((string) $rows[1]['title_ar'], 'أُغلق'), 'closing wording missing from the notification');

        $student = p21hlJar('student-after-close');
        p21hlLogin($student, $emailBase . 'student@novavix.test');
        $checkout = p21hlHttp($student, 'GET', '/ar/student/checkout/' . $GLOBALS['slug']);
        p21hlExpect(str_contains($checkout['body'], 'checkout-request-form'), 'closed enquiry did not free the form');

        // A no-op decision must not ping the student a third time.
        $repeatPage = p21hlHttp($admin, 'GET', '/ar/admin/purchase-requests?status=closed');
        $repeat = p21hlHttp($admin, 'POST', '/ar/admin/purchase-requests/' . $GLOBALS['requestId'] . '/status', [
            '_token' => p21hlToken($repeatPage['body']),
            'status' => 'closed',
            'admin_note' => 'تم الدفع خارج المنصة.',
            'return_status' => 'closed',
        ]);
        p21hlExpect($repeat['status'] === 302, 'repeat status ' . $repeat['status']);
        p21hlExpect(count(p21hlNotifs($GLOBALS['studentId'], 'purchase_update')) === 2, 'a no-op notified the student again');
    });

    p21hlCheck('an invalid status is refused and explained', function () use ($emailBase): void {
        $admin = p21hlJar('admin-invalid');
        p21hlLogin($admin, $emailBase . 'admin@novavix.test');
        $page  = p21hlHttp($admin, 'GET', '/ar/admin/purchase-requests?status=closed');

        $bad = p21hlHttp($admin, 'POST', '/ar/admin/purchase-requests/' . $GLOBALS['requestId'] . '/status', [
            '_token' => p21hlToken($page['body']),
            'status' => 'deleted',
            'admin_note' => '',
            'return_status' => 'closed',
        ]);
        p21hlExpect($bad['status'] === 302, 'invalid status code ' . $bad['status']);

        $seen = p21hlFollow($admin, $bad);
        p21hlExpect(str_contains($seen['body'], 'حالة غير صالحة'), 'invalid status flash missing');
        p21hlExpect(p21hlRequestStatus($GLOBALS['requestId']) === 'closed', 'invalid status changed the row');

        $missing = p21hlHttp($admin, 'POST', '/ar/admin/purchase-requests/99999999/status', [
            '_token' => p21hlToken($page['body']),
            'status' => 'contacted',
            'admin_note' => '',
            'return_status' => 'closed',
        ]);
        p21hlExpect($missing['status'] === 302, 'unknown id status ' . $missing['status']);
        $missPage = p21hlFollow($admin, $missing);
        p21hlExpect(str_contains($missPage['body'], 'الطلب غير موجود'), 'unknown id was not reported to staff');
        p21hlExpect(count(p21hlNotifs($GLOBALS['studentId'], 'purchase_update')) === 2, 'an unknown id changed the notification trail');

        // A note longer than the column must be refused instead of truncated
        // silently, and the enquiry has to keep its previous state.
        $long = p21hlHttp($admin, 'POST', '/ar/admin/purchase-requests/' . $GLOBALS['requestId'] . '/status', [
            '_token' => p21hlToken($page['body']),
            'status' => 'closed',
            'admin_note' => str_repeat('م', 1001),
            'return_status' => 'closed',
        ]);
        p21hlExpect($long['status'] === 302, 'oversized note status ' . $long['status']);
        $longPage = p21hlFollow($admin, $long);
        p21hlExpect(str_contains($longPage['body'], 'الملاحظة أطول من الحد المسموح'), 'oversized note was not explained');
        p21hlExpect((string) DB::scalar('SELECT admin_note FROM nv_purchase_requests WHERE id = ?', [$GLOBALS['requestId']]) === 'تم الدفع خارج المنصة.', 'oversized note overwrote the stored one');
    });
} finally {
    if ($payments !== []) {
        $bind = implode(',', array_fill(0, count($payments), '?'));
        DB::execute('UPDATE nv_payment_methods SET is_active = 1 WHERE id IN (' . $bind . ')', $payments);
    }

    foreach ($userIds as $id) {
        if ($id > 0) {
            try {
                DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_purchase_requests WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_course_enrollments WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_users WHERE id = ?', [$id]);
            } catch (Throwable $exception) {
                // Best-effort fixture cleanup.
            }
        }
    }

    foreach ([
        'purchase-request.staff.' . $requestId,
        'purchase-request.contacted.' . $requestId,
        'purchase-request.closed.' . $requestId,
    ] as $key) {
        try {
            DB::execute(
                'DELETE FROM nv_notifications WHERE type IN ("purchase_request", "purchase_update") AND dedupe_key = ?',
                [$key]
            );
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    try {
        if ($courseId > 0) {
            DB::execute('DELETE FROM nv_purchase_requests WHERE course_id = ?', [$courseId]);
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
        }
        DB::execute('DELETE FROM nv_courses WHERE slug = ?', [$slug]);
        DB::execute('DELETE FROM nv_users WHERE email LIKE ?', ['phase21.httpleads.' . $suffix . '%']);
    } catch (Throwable $exception) {
        // Best-effort fixture cleanup.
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
