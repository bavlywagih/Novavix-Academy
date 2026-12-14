<?php

declare(strict_types=1);

/**
 * Phase 10 — site-wide HTTP route smoke matrix (test database only).
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-route-smoke.php
 *
 * Every GET route in app/routes.php is exercised as a guest, a student and a
 * super administrator. 401/403/404/419 are valid answers; 500 is not, and no
 * response may expose SQL, PDO or stack traces.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\OrderService;
use App\Services\PaymentMethodsService;

$base = rtrim((string) Config::get('app.url', ''), '/');

if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];
$jars = [];

function rsCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function rsExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rsHttp(string $base, string $jar, string $method, string $path, ?array $data = null, array $headers = ['Accept: text/html']): array
{
    $ch = curl_init($base . $path);

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => $headers,
    ];

    if ($method === 'POST') {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
    }

    curl_setopt_array($ch, $options);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body];
}

function rsJar(string $name): string
{
    global $jars;

    $jar = NV_BASE_PATH . '/storage/temp/phase10-route-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function rsUser(string $role): array
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);

    if ($roleId <= 0) {
        throw new RuntimeException('role missing: ' . $role);
    }

    $email = 'phase10.route.' . $role . '.' . bin2hex(random_bytes(4)) . '@novavix.test';

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase10', 'Route', $email, password_hash('Password12345', PASSWORD_DEFAULT), 'active']
    );

    return ['id' => (int) DB::lastInsertId(), 'email' => $email];
}

function rsLogin(string $base, string $jar, string $email): void
{
    $form = rsHttp($base, $jar, 'GET', '/ar/login');
    rsExpect($form['status'] === 200, 'login page ' . $form['status']);
    rsExpect(preg_match('/name="_token" value="([a-f0-9]{64})"/', $form['body'], $match) === 1, 'login token missing');

    $login = rsHttp($base, $jar, 'POST', '/ar/login', [
        '_token' => $match[1],
        'email' => $email,
        'password' => 'Password12345',
    ]);

    rsExpect($login['status'] === 302, 'login ' . $email . ' -> ' . $login['status']);
}

/**
 * @param array<int, int> $allowed
 */
function rsGet(string $base, string $jar, string $path, array $allowed, string $label): void
{
    $response = rsHttp($base, $jar, 'GET', $path);

    rsExpect(in_array($response['status'], $allowed, true), $label . ' [' . $path . '] status ' . $response['status']);

    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'Fatal error', 'Warning:', 'Notice:', 'Deprecated:'] as $needle) {
        rsExpect(stripos($response['body'], $needle) === false, $label . ' [' . $path . '] exposes ' . $needle);
    }
}

$super = rsUser('super_admin');
$student = rsUser('student');
$adminJar = rsJar('admin');
$studentJar = rsJar('student');
$guestJar = rsJar('guest');

rsLogin($base, $adminJar, $super['email']);
rsLogin($base, $studentJar, $student['email']);

$course = DB::fetch("SELECT id, slug FROM nv_courses WHERE status = 'published' ORDER BY id ASC LIMIT 1");
$paidCourse = DB::fetch("SELECT id, slug FROM nv_courses WHERE status = 'published' AND is_free = 0 ORDER BY id ASC LIMIT 1");
$lesson = null;
$freeLesson = null;

if ($course !== null) {
    $lesson = DB::fetch(
        "SELECT id FROM nv_course_lessons WHERE course_id = ? AND is_visible = 1 ORDER BY id ASC LIMIT 1",
        [(int) $course['id']]
    );
    $freeLesson = DB::fetch(
        "SELECT id FROM nv_course_lessons WHERE course_id = ? AND is_visible = 1 AND is_free = 1 ORDER BY id ASC LIMIT 1",
        [(int) $course['id']]
    );
}

$path = DB::fetch("SELECT slug FROM nv_learning_paths WHERE status = 'published' ORDER BY id ASC LIMIT 1");
$certificate = DB::fetch('SELECT verification_code FROM nv_certificates ORDER BY id DESC LIMIT 1');

try {
    rsCheck('public routes answer without 500s', function () use ($base, $guestJar, $course, $lesson, $freeLesson, $path, $certificate) {
        $routes = [
            '/' => [200, 301, 302],
            '/ar' => [200],
            '/ar' => [200],
            '/skeleton' => [200, 302],
            '/ar/login' => [200, 302],
            '/ar/register' => [200, 302],
            '/ar/forgot-password' => [200],
            '/ar/reset-password' => [200],
            '/ar/courses' => [200],
            '/ar/courses' => [200],
            '/ar/courses/data' => [200],
            '/ar/paths' => [200],
            '/ar/paths/data' => [200],
            '/ar/account' => [302, 401],
            '/ar/student' => [302, 401],
            '/ar/admin' => [302, 401, 403],
            '/ar/code-lab' => [302, 401],
            '/ar/code-lab/data' => [302, 401],
            '/ar/code-lab/preview' => [302, 401],
            '/ar/code-lab/sql/tables' => [302, 401],
            '/ar/this-route-does-not-exist' => [404],
            '/ar/media/lesson/999999' => [403, 404],
            '/ar/media/thumb/999999' => [403, 404],
            '/ar/media/course/999999/cover' => [403, 404],
            '/ar/media/order-proof/999999' => [403, 404],
            '/ar/verify/NOPE-NOPE' => [200, 404],
        ];

        if ($course !== null) {
            $routes['/ar/courses/' . $course['slug']] = [200];
            $routes['/ar/courses/' . $course['slug']] = [200];
        }

        if ($course !== null && $lesson !== null) {
            $routes['/ar/courses/' . $course['slug'] . '/lesson/' . (int) $lesson['id']] = [200, 302];
            $routes['/ar/courses/' . $course['slug'] . '/lesson/999999'] = [302, 403, 404];
        }

        if ($path !== null) {
            $routes['/ar/paths/' . $path['slug']] = [200];
        }

        if ($certificate !== null) {
            $routes['/ar/verify/' . rawurlencode((string) $certificate['verification_code'])] = [200, 404];
        }

        foreach ($routes as $route => $allowed) {
            rsGet($base, $guestJar, $route, $allowed, 'guest');
        }

        return count($routes) . ' guest routes';
    });

    rsCheck('student routes answer without 500s', function () use ($base, $studentJar, $student, $freeLesson, $course) {
        // Without migration 012 the order pages deliberately answer 404.
        $orders = OrderService::available() ? [200] : [404];

        $routes = [
            '/ar/student' => [200],
            '/ar/student/courses' => [200],
            '/ar/student/certificates' => [200],
            '/ar/student/profile' => [200],
            '/ar/student/orders' => $orders,
            '/ar/student/checkout/does-not-exist' => [404],
            '/ar/student/orders/999999' => [403, 404],
            '/ar/admin' => [302, 401, 403],
            '/ar/code-lab' => [200],
            '/ar/code-lab/data' => [200],
            '/ar/code-lab/preview' => [200],
            '/ar/code-lab/projects/999999' => [404],
            '/ar/code-lab/sql/tables' => [200, 503],
            '/ar/code-lab/sql/table/definitely_missing' => [404, 422],
        ];

        if ($course !== null) {
            $routes['/ar/courses/' . $course['slug'] . '/lesson/999999'] = [302, 403, 404];
        }

        foreach ($routes as $route => $allowed) {
            rsGet($base, $studentJar, $route, $allowed, 'student');
        }

        return count($routes) . ' student routes';
    });

    rsCheck('administrator routes answer without 500s', function () use ($base, $adminJar, $course, $lesson) {
        $orders = OrderService::available() ? [200] : [404];
        $payments = PaymentMethodsService::available() ? [200] : [404];

        $routes = [
            '/ar/admin' => [200],
            '/ar/admin/users' => [200],
            '/ar/admin/users/data' => [200],
            '/ar/admin/courses' => [200],
            '/ar/admin/courses/data' => [200],
            '/ar/admin/course-categories' => [200],
            '/ar/admin/course-categories/data' => [200],
            '/ar/admin/learning-paths' => [200],
            '/ar/admin/learning-paths/data' => [200],
            '/ar/admin/certificates' => [200],
            '/ar/admin/certificates/data' => [200],
            '/ar/admin/orders' => $orders,
            '/ar/admin/orders/data' => $orders,
            '/ar/admin/payment-methods' => $payments,
            '/ar/admin/payment-methods/data' => $payments,
            '/ar/admin/commerce' => $orders,
            '/ar/admin/coupons' => [200],
            '/ar/admin/coupons/data' => [200],
            '/ar/student' => [200],
        ];

        if ($course !== null) {
            $routes['/ar/admin/courses/' . (int) $course['id'] . '/content'] = [200];
            $routes['/ar/admin/courses/' . (int) $course['id'] . '/content/data'] = [200];
            $routes['/ar/admin/courses/' . (int) $course['id'] . '/data'] = [200];
            $routes['/ar/admin/learning-paths'] = [200];
        }

        foreach ($routes as $route => $allowed) {
            rsGet($base, $adminJar, $route, $allowed, 'admin');
        }

        return count($routes) . ' admin routes';
    });

    rsCheck('JSON endpoints answer with the documented envelope', function () use ($base, $adminJar, $guestJar) {
        foreach ([
            ['guest', $guestJar, '/ar/courses/data'],
            ['admin', $adminJar, '/ar/admin/users/data'],
            ['admin', $adminJar, '/ar/admin/courses/data'],
        ] as $entry) {
            $response = rsHttp($base, $entry[1], 'GET', $entry[2], null, ['Accept: application/json']);
            rsExpect($response['status'] === 200, $entry[0] . ' ' . $entry[2] . ' status ' . $response['status']);
            $payload = json_decode($response['body'], true);
            rsExpect(is_array($payload) && array_key_exists('ok', $payload), $entry[2] . ' is not a JSON envelope');
        }

        return '3 envelopes';
    });

    rsCheck('unauthenticated writes never return 500', function () use ($base, $guestJar) {
        $posts = [
            '/ar/login',
            '/ar/register',
            '/ar/student/enroll',
            '/ar/student/orders',
            '/ar/admin/users',
            '/ar/admin/courses',
            '/ar/admin/payment-methods',
        ];

        foreach ($posts as $route) {
            $response = rsHttp($base, $guestJar, 'POST', $route, ['email' => '', 'password' => '']);

            rsExpect(
                in_array($response['status'], [302, 400, 401, 403, 419, 422], true),
                'POST ' . $route . ' status ' . $response['status']
            );
            rsExpect(stripos($response['body'], 'SQLSTATE') === false, 'POST ' . $route . ' leaks SQL');
        }

        return count($posts) . ' guarded writes';
    });
} finally {
    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase10.route.%@novavix.test'");

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$passed = 0;
$failed = 0;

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
echo 'Result: ' . $passed . ' passed, ' . $failed . ' failed, ' . count($results) . ' total' . PHP_EOL;

exit($failed > 0 ? 1 : 0);
