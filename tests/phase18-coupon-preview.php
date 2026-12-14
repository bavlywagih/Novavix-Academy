<?php

declare(strict_types=1);

/**
 * Phase 18 follow-up — coupon preview endpoint over real HTTP.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/phase18-coupon-preview.php
 *
 * Everything runs against the isolated *_test database. Fixtures use the
 * phase18cp. e-mail prefix, p18cp- course slugs and p18cp- payment methods and
 * are removed at the end.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Lang;
use App\Core\Locale;
use App\Services\CouponService;
use App\Services\CoursePricing;
use App\Services\OrderService;

$base = rtrim((string) Config::get('app.url', ''), '/');

if ($base === '') {
    fwrite(STDERR, "app.url is not configured.\n");
    exit(1);
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];
$jars = [];

function cpCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function cpExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function cpJar(string $name): string
{
    global $jars;

    $jar = NV_BASE_PATH . '/storage/temp/phase18cp-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

/**
 * @param array<string, string> $data
 * @param array<int, string>    $headers
 *
 * @return array{status: int, body: string, headers: array<string, string>}
 */
function cpHttp(string $base, string $jar, string $method, string $path, array $data = [], array $headers = [], bool $ajax = true): array
{
    $ch = curl_init($base . $path);

    if ($ajax) {
        $headers[] = 'Accept: application/json';
        $headers[] = 'X-Requested-With: XMLHttpRequest';
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_HEADER         => true,
    ];

    if ($method === 'POST') {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($data);
    }

    curl_setopt_array($ch, $options);

    $raw     = (string) curl_exec($ch);
    $status  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    $headerText = substr($raw, 0, $headerSize);
    $body       = substr($raw, $headerSize);
    $parsed     = [];

    foreach (preg_split('/\r\n|\n|\r/', $headerText) ?: [] as $line) {
        if (strpos($line, ':') !== false) {
            [$key, $value] = explode(':', $line, 2);
            $parsed[strtolower(trim($key))] = trim($value);
        }
    }

    return ['status' => $status, 'body' => $body, 'headers' => $parsed];
}

/**
 * @return array{status: int, payload: array<string, mixed>, headers: array<string, string>}
 */
function cpPost(string $base, string $jar, string $path, array $data): array
{
    $response = cpHttp($base, $jar, 'POST', $path, $data);
    $payload  = json_decode($response['body'], true);

    cpExpect(
        is_array($payload),
        'non-JSON response from ' . $path . ' (' . $response['status'] . '): ' . substr($response['body'], 0, 120)
    );

    return ['status' => $response['status'], 'payload' => $payload, 'headers' => $response['headers']];
}

function cpLogin(string $base, string $jar, string $email, string $password = 'Phase18Cp12345'): string
{
    $form = cpHttp($base, $jar, 'GET', '/ar/login', [], [], false);
    cpExpect($form['status'] === 200, 'login page ' . $form['status']);
    cpExpect(
        preg_match('/name="_token" value="([a-f0-9]{64})"/', $form['body'], $match) === 1,
        'login token missing'
    );

    $login = cpHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $password,
    ], [], false);

    cpExpect($login['status'] === 302, 'login ' . $email . ' -> ' . $login['status']);

    // A fresh CSRF token from an authenticated form.
    $profile = cpHttp($base, $jar, 'GET', '/ar/student/profile', [], [], false);
    cpExpect($profile['status'] === 200, 'student profile ' . $profile['status']);
    cpExpect(
        preg_match('/name="_token" value="([a-f0-9]{64})"/', $profile['body'], $csrf) === 1,
        'authenticated CSRF token missing'
    );

    return $csrf[1];
}

function cpRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    cpExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function cpUser(int $roleId, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase18', 'Preview', $email, password_hash('Phase18Cp12345', PASSWORD_DEFAULT), 'active']
    );

    return (int) DB::lastInsertId();
}

/** @param array<string, mixed> $overrides */
function cpCourse(string $slug, array $overrides = []): int
{
    $row = array_merge([
        'title_ar'           => 'كورس ' . $slug,
        'slug'               => $slug,
        'summary_ar'         => 'ملخص ' . $slug,
        'description_ar'     => 'وصف ' . $slug,
        'level'              => 'beginner',
        'duration'           => '2 hours',
        'price'              => '500.00',
        'discount_price'     => null,
        'discount_starts_at' => null,
        'discount_ends_at'   => null,
        'is_free'            => 0,
        'status'             => 'published',
        'price_visible'      => 1,
        'sales_enabled'      => 1,
        'enrollment_open'    => 1,
    ], $overrides);

    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, slug, summary_ar, description_ar,
             level, duration, price, discount_price, discount_starts_at, discount_ends_at,
             is_free, status, price_visible, sales_enabled, enrollment_open)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $row['title_ar'], $row['slug'],
            $row['summary_ar'], $row['description_ar'],
            $row['level'], $row['duration'],
            $row['price'], $row['discount_price'],
            $row['discount_starts_at'], $row['discount_ends_at'],
            $row['is_free'], $row['status'],
            (int) $row['price_visible'], (int) $row['sales_enabled'], (int) $row['enrollment_open'],
        ]
    );

    return (int) DB::lastInsertId();
}

function cpMethod(string $slug): int
{
    DB::execute(
        'INSERT INTO nv_payment_methods
            (slug, name_ar, name_en, instructions_ar, details_ar, provider, is_active, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$slug, 'طريقة ' . $slug, '', null, null, 'manual', 1, 0]
    );

    return (int) DB::lastInsertId();
}

/** @param array<string, mixed> $input */
function cpCouponInput(string $code, array $input = []): array
{
    return array_merge([
        'code'                 => $code,
        'name_ar'              => 'كوبون ' . $code,
        'discount_type'        => 'percent',
        'discount_value'       => '10',
        'description_ar'       => '',
        'starts_at'            => '',
        'ends_at'              => '',
        'max_uses'             => '',
        'max_uses_per_student' => '',
        'min_order_amount'     => '0',
        'scope'                => 'all',
        'is_active'            => '1',
    ], $input);
}

/**
 * Bind the CLI process to an admin actor the way an authenticated session
 * would, so CouponService write authorization sees a matching session version.
 */
function cpSession(int $userId): void
{
    $version = (int) DB::scalar('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);

    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = $version;
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

function cpRedemptionCount(int $couponId, int $userId = 0): int{
    if ($userId > 0) {
        return (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_coupon_redemptions WHERE coupon_id = ? AND user_id = ?',
            [$couponId, $userId]
        );
    }

    return (int) DB::scalar('SELECT COUNT(*) FROM nv_coupon_redemptions WHERE coupon_id = ?', [$couponId]);
}

function cpOrderCount(int $userId): int
{
    return (int) DB::scalar('SELECT COUNT(*) FROM nv_course_orders WHERE user_id = ?', [$userId]);
}

function cpExpectError(array $result, int $status, string $code, string $label): void
{
    cpExpect($result['status'] === $status, $label . ' status ' . $result['status'] . ' (want ' . $status . ')');
    cpExpect(($result['payload']['ok'] ?? null) === false, $label . ' ok !== false');

    $actual = (string) ($result['payload']['error_code'] ?? $result['payload']['error']['code'] ?? '');
    cpExpect($actual === $code, $label . ' code ' . $actual . ' (want ' . $code . ')');
    cpExpect(
        is_string($result['payload']['error']['message'] ?? null)
        && trim((string) $result['payload']['error']['message']) !== '',
        $label . ' message missing'
    );

    $noStore = strtolower((string) ($result['headers']['cache-control'] ?? ''));
    cpExpect(str_contains($noStore, 'no-store'), $label . ' cache-control ' . $noStore);
    cpExpect(
        stripos($result['payload']['error']['message'], 'SQLSTATE') === false,
        $label . ' leaks SQL'
    );
}

$status = null;

try {
    // The server must already be running.
    $probe = cpHttp($base, cpJar('probe'), 'GET', '/ar', [], [], false);
    cpExpect($probe['status'] === 200, 'test server not reachable at ' . $base . ' (' . $probe['status'] . ')');

    $suffix    = bin2hex(random_bytes(3));
    $slugBase  = 'p18cp-' . $suffix . '-';
    $codeBase  = 'P18CP' . strtoupper($suffix);
    $userIds   = [];
    $courseIds = [];
    $couponIds = [];
    $orderIds  = [];

    $adminId   = cpUser(cpRoleId('super_admin'), 'phase18cp.admin.' . $suffix . '@novavix.test');
    $studentId = cpUser(cpRoleId('student'), 'phase18cp.student.' . $suffix . '@novavix.test');
    $otherId   = cpUser(cpRoleId('student'), 'phase18cp.other.' . $suffix . '@novavix.test');
    $userIds   = [$adminId, $studentId, $otherId];

    cpSession($adminId);

    $courseA = cpCourse($slugBase . 'a');
    $courseB = cpCourse($slugBase . 'b');
    $courseC = cpCourse($slugBase . 'c');
    $paused  = cpCourse($slugBase . 'paused', ['sales_enabled' => 0]);
    $closed  = cpCourse($slugBase . 'closed', ['enrollment_open' => 0]);
    $free    = cpCourse($slugBase . 'free', ['is_free' => 1, 'price' => null]);
    $noPrice = cpCourse($slugBase . 'noprice', ['price' => null]);
    $courseIds = [$courseA, $courseB, $courseC, $paused, $closed, $free, $noPrice];

    $methodId = cpMethod($slugBase . 'manual');

    $create = static function (string $code, array $input = []) use ($adminId, &$couponIds): int {
        $created = CouponService::create($adminId, cpCouponInput($code, $input));
        cpExpect(
            ($created['ok'] ?? false) === true,
            'coupon create failed: ' . $code . ' ' . json_encode($created['errors'] ?? $created)
        );
        $couponIds[] = (int) $created['id'];

        return (int) $created['id'];
    };

    $validId  = $create($codeBase . 'V10');
    $create($codeBase . 'OLD', [
        'starts_at' => date('Y-m-d', strtotime('-10 days')),
        'ends_at'   => date('Y-m-d', strtotime('-2 days')),
    ]);
    $create($codeBase . 'SOON', ['starts_at' => date('Y-m-d', strtotime('+2 days'))]);
    $create($codeBase . 'SCOPE', ['scope' => 'courses', 'course_ids' => [$courseA]]);
    $maxId = $create($codeBase . 'MAX1', ['max_uses' => '1']);
    $perId = $create($codeBase . 'PER1', ['max_uses_per_student' => '1']);

    // Reserve the only global use with another student's order.
    $exhaustSeed = OrderService::create($otherId, $slugBase . 'a', $methodId, $codeBase . 'MAX1');
    cpExpect(($exhaustSeed['ok'] ?? false) === true, 'exhaust fixture order failed');
    $orderIds[] = (int) $exhaustSeed['id'];

    // Reserve this student's only personal use on a different course.
    $perSeed = OrderService::create($studentId, $slugBase . 'b', $methodId, $codeBase . 'PER1');
    cpExpect(($perSeed['ok'] ?? false) === true, 'per-student fixture order failed');
    $orderIds[] = (int) $perSeed['id'];

    $studentJar = cpJar('student');
    $otherJar   = cpJar('other');
    $guestJar   = cpJar('guest');

    $csrf = cpLogin($base, $studentJar, 'phase18cp.student.' . $suffix . '@novavix.test');
    cpLogin($base, $otherJar, 'phase18cp.other.' . $suffix . '@novavix.test');

    $post = static function (string $path, array $data) use ($base, $studentJar): array {
        return cpPost($base, $studentJar, $path, $data);
    };

    $preview = static function (array $overrides = []) use ($post, $csrf, $courseA): array {
        return $post('/ar/student/orders/coupon', array_merge([
            '_token'      => $csrf,
            'coupon_code' => '',
            'course_id'   => (string) $courseA,
        ], $overrides));
    };

    cpCheck('valid coupon returns the full preview contract', function () use ($preview, $codeBase) {
        $result = $preview(['coupon_code' => $codeBase . 'V10']);
        cpExpect($result['status'] === 200, 'status ' . $result['status']);
        cpExpect(($result['payload']['ok'] ?? null) === true, 'ok !== true');

        $data = (array) ($result['payload']['data'] ?? []);
        cpExpect(($data['valid'] ?? null) === true, 'valid missing');
        cpExpect((string) ($data['coupon_code'] ?? '') === $codeBase . 'V10', 'coupon_code ' . ($data['coupon_code'] ?? ''));
        cpExpect((string) ($data['original_amount'] ?? '') === '500.00', 'original ' . ($data['original_amount'] ?? ''));
        cpExpect((string) ($data['discount_amount'] ?? '') === '50.00', 'discount ' . ($data['discount_amount'] ?? ''));
        cpExpect((string) ($data['final_amount'] ?? '') === '450.00', 'final ' . ($data['final_amount'] ?? ''));
        cpExpect((string) ($data['currency'] ?? '') === CoursePricing::currency(), 'currency ' . ($data['currency'] ?? ''));

        return '500.00 − 50.00 = 450.00 ' . $data['currency'];
    });

    cpCheck('unknown, expired and not-yet-started coupons map to 422', function () use ($preview, $codeBase) {
        cpExpectError($preview(['coupon_code' => 'NO-SUCH-CODE']), 422, 'coupon_not_found', 'unknown');
        cpExpectError($preview(['coupon_code' => $codeBase . 'OLD']), 422, 'coupon_expired', 'expired');
        cpExpectError($preview(['coupon_code' => $codeBase . 'SOON']), 422, 'coupon_not_started', 'future');

        return 'not_found + expired + not_started';
    });

    cpCheck('course scope, total usage and per-student limits map to 422', function () use ($preview, $courseB, $codeBase) {
        cpExpectError(
            $preview(['coupon_code' => $codeBase . 'SCOPE', 'course_id' => (string) $courseB]),
            422,
            'coupon_scope',
            'scope'
        );
        cpExpectError($preview(['coupon_code' => $codeBase . 'MAX1']), 422, 'coupon_exhausted', 'max uses');
        cpExpectError($preview(['coupon_code' => $codeBase . 'PER1']), 422, 'coupon_per_student_limit', 'per student');

        return 'scope + exhausted + per_student_limit';
    });

    cpCheck('purchasability gates answer 422 with course error codes', function () use ($preview, $paused, $closed, $free, $noPrice, $codeBase) {
        $code = $codeBase . 'V10';
        cpExpectError($preview(['coupon_code' => $code, 'course_id' => (string) $paused]), 422, 'sales_paused', 'paused');
        cpExpectError($preview(['coupon_code' => $code, 'course_id' => (string) $closed]), 422, 'enrollment_closed', 'closed');
        cpExpectError($preview(['coupon_code' => $code, 'course_id' => (string) $free]), 422, 'course_free', 'free');
        cpExpectError($preview(['coupon_code' => $code, 'course_id' => (string) $noPrice]), 422, 'price_missing', 'no price');

        return 'sales_paused + enrollment_closed + course_free + price_missing';
    });

    cpCheck('missing course, unknown course and missing coupon are rejected', function () use ($preview, $codeBase) {
        cpExpectError($preview(['coupon_code' => $codeBase . 'V10', 'course_id' => '']), 422, 'course_required', 'no course');
        cpExpectError($preview(['coupon_code' => $codeBase . 'V10', 'course_id' => '99999999']), 404, 'course_not_found', 'unknown course');
        cpExpectError($preview(['coupon_code' => '   ']), 422, 'coupon_required', 'no coupon');

        return 'course_required + 404 + coupon_required';
    });

    cpCheck('guests get 401 and a bad CSRF token gets 419', function () use ($base, $guestJar, $studentJar, $courseA) {
        $guest = cpPost($base, $guestJar, '/ar/student/orders/coupon', [
            '_token'      => str_repeat('a', 64),
            'coupon_code' => 'ANYTHING',
            'course_id'   => (string) $courseA,
        ]);
        cpExpect($guest['status'] === 401, 'guest status ' . $guest['status']);
        cpExpect(($guest['payload']['error']['code'] ?? '') === 'guest', 'guest code');
        cpExpect(str_contains(strtolower((string) ($guest['headers']['cache-control'] ?? '')), 'no-store'), 'guest cache');

        $csrf = cpPost($base, $studentJar, '/ar/student/orders/coupon', [
            'coupon_code' => 'ANYTHING',
            'course_id'   => (string) $courseA,
        ]);
        cpExpect($csrf['status'] === 419, 'csrf status ' . $csrf['status']);
        cpExpect(($csrf['payload']['error']['code'] ?? '') === 'csrf', 'csrf code');

        return 'guest 401 + csrf 419';
    });

    cpCheck('browser-sent prices are ignored', function () use ($preview, $codeBase) {
        $result = $preview([
            'coupon_code' => $codeBase . 'V10',
            'price'       => '1.00',
            'amount'      => '1.00',
            'total'       => '0.10',
            'discount'    => '499.00',
        ]);
        cpExpect($result['status'] === 200, 'status ' . $result['status']);
        $data = (array) ($result['payload']['data'] ?? []);
        cpExpect((string) ($data['original_amount'] ?? '') === '500.00', 'original tampered: ' . ($data['original_amount'] ?? ''));
        cpExpect((string) ($data['discount_amount'] ?? '') === '50.00', 'discount tampered: ' . ($data['discount_amount'] ?? ''));
        cpExpect((string) ($data['final_amount'] ?? '') === '450.00', 'final tampered: ' . ($data['final_amount'] ?? ''));

        return 'price/amount/total fields ignored';
    });

    cpCheck('repeated previews never write coupon usage or orders', function () use ($preview, $validId, $studentId, $codeBase) {
        $beforeRedemptions = cpRedemptionCount($validId, $studentId);
        $beforeOrders      = cpOrderCount($studentId);

        for ($i = 0; $i < 3; $i++) {
            $result = $preview(['coupon_code' => $codeBase . 'V10']);
            cpExpect($result['status'] === 200, 'preview ' . $i . ' status ' . $result['status']);
        }

        cpExpect(cpRedemptionCount($validId, $studentId) === $beforeRedemptions, 'redemptions were written');
        cpExpect(cpOrderCount($studentId) === $beforeOrders, 'orders were written');

        return '3 previews, 0 writes';
    });

    cpCheck('a coupon changed after preview is blocked at order creation', function () use ($base, $studentJar, $csrf, $preview, $validId, $courseA, $methodId, $slugBase, $studentId, $codeBase) {
        $previewed = $preview(['coupon_code' => $codeBase . 'V10']);
        cpExpect($previewed['status'] === 200, 'preview status ' . $previewed['status']);

        DB::execute('UPDATE nv_coupons SET ends_at = ? WHERE id = ?', [date('Y-m-d', strtotime('-1 day')), $validId]);

        try {
            $beforeOrders = cpOrderCount($studentId);

            $order = cpPost($base, $studentJar, '/ar/student/orders', [
                '_token'            => $csrf,
                'slug'              => $slugBase . 'a',
                'course_id'         => (string) $courseA,
                'payment_method_id' => (string) $methodId,
                'coupon_code'       => $codeBase . 'V10',
            ]);

            cpExpect($order['status'] === 422, 'order status ' . $order['status']);
            cpExpect(($order['payload']['error']['code'] ?? '') === 'coupon_expired', 'order code ' . ($order['payload']['error']['code'] ?? ''));
            cpExpect(cpOrderCount($studentId) === $beforeOrders, 'an order was created with an invalid coupon');

            cpExpectError($preview(['coupon_code' => $codeBase . 'V10']), 422, 'coupon_expired', 're-preview');
        } finally {
            DB::execute('UPDATE nv_coupons SET ends_at = NULL WHERE id = ?', [$validId]);
        }

        return 'preview 200 → expiry → order 422';
    });

    cpCheck('preview totals equal the persisted order totals', function () use ($base, $studentJar, $csrf, $preview, $courseA, $methodId, $slugBase, $studentId, $codeBase, &$orderIds) {
        $previewed = $preview(['coupon_code' => $codeBase . 'V10']);
        cpExpect($previewed['status'] === 200, 'preview status ' . $previewed['status']);
        $data = (array) ($previewed['payload']['data'] ?? []);

        $order = cpPost($base, $studentJar, '/ar/student/orders', [
            '_token'            => $csrf,
            'slug'              => $slugBase . 'a',
            'course_id'         => (string) $courseA,
            'payment_method_id' => (string) $methodId,
            'coupon_code'       => $codeBase . 'V10',
        ]);

        cpExpect($order['status'] === 200, 'order status ' . $order['status']);
        cpExpect(($order['payload']['ok'] ?? null) === true, 'order ok');
        cpExpect((string) ($order['payload']['data']['total'] ?? '') === (string) ($data['final_amount'] ?? ''), 'order total differs from preview');
        cpExpect((string) ($order['payload']['data']['discount'] ?? '') === (string) ($data['discount_amount'] ?? ''), 'order discount differs from preview');

        $orderId = (int) ($order['payload']['data']['order_id'] ?? 0);
        $orderIds[] = $orderId;

        $row = DB::fetch(
            'SELECT price, amount, coupon_discount, coupon_code FROM nv_course_orders WHERE id = ? AND user_id = ?',
            [$orderId, $studentId]
        );
        cpExpect($row !== null, 'order row missing');
        cpExpect((string) $row['amount'] === (string) $data['final_amount'], 'stored amount ' . $row['amount']);
        cpExpect((string) $row['coupon_discount'] === (string) $data['discount_amount'], 'stored discount ' . $row['coupon_discount']);

        return 'preview 450.00 == order 450.00';
    });

    cpCheck('unknown coupon uses 422 on preview and on order creation', function () use ($base, $studentJar, $csrf, $preview, $slugBase, $courseC, $methodId, $studentId) {
        cpExpectError($preview(['coupon_code' => 'NO-SUCH-CODE', 'course_id' => (string) $courseC]), 422, 'coupon_not_found', 'preview');

        $before = cpOrderCount($studentId);

        $order = cpPost($base, $studentJar, '/ar/student/orders', [
            '_token'            => $csrf,
            'slug'              => $slugBase . 'c',
            'course_id'         => (string) $courseC,
            'payment_method_id' => (string) $methodId,
            'coupon_code'       => 'NO-SUCH-CODE',
        ]);

        cpExpect($order['status'] === 422, 'order status ' . $order['status']);
        cpExpect(($order['payload']['error']['code'] ?? '') === 'coupon_not_found', 'order code ' . ($order['payload']['error']['code'] ?? ''));
        cpExpect(cpOrderCount($studentId) === $before, 'order was created with an unknown coupon');

        return '422 on both surfaces';
    });

    cpCheck('Coupon links return one Arabic message regardless of the legacy locale path', function () use ($base, $studentJar, $csrf, $codeBase, $courseA) {
        $first = cpPost($base, $studentJar, '/ar/student/orders/coupon', [
            '_token'      => $csrf,
            'coupon_code' => $codeBase . 'OLD',
            'course_id'   => (string) $courseA,
        ]);
        $second = cpPost($base, $studentJar, '/ar/student/orders/coupon', [
            '_token'      => $csrf,
            'coupon_code' => $codeBase . 'OLD',
            'course_id'   => (string) $courseA,
        ]);

        cpExpectError($first, 422, 'coupon_expired', 'first');
        cpExpectError($second, 422, 'coupon_expired', 'second');

        $firstMessage = (string) ($first['payload']['error']['message'] ?? '');
        $secondMessage = (string) ($second['payload']['error']['message'] ?? '');
        cpExpect($firstMessage === $secondMessage, 'messages changed between requests');
        cpExpect(preg_match('/[\x{0600}-\x{06FF}]/u', $firstMessage) === 1, 'message is not Arabic');
        cpExpect(stripos($firstMessage, 'coupon') === false, 'English fallback leaked into the message');

        $okFirst = cpPost($base, $studentJar, '/ar/student/orders/coupon', [
            '_token'      => $csrf,
            'coupon_code' => $codeBase . 'V10',
            'course_id'   => (string) $courseA,
        ]);
        $okSecond = cpPost($base, $studentJar, '/ar/student/orders/coupon', [
            '_token'      => $csrf,
            'coupon_code' => $codeBase . 'V10',
            'course_id'   => (string) $courseA,
        ]);
        cpExpect($okFirst['status'] === 200 && $okSecond['status'] === 200, 'coupon success statuses');
        cpExpect(
            (string) ($okFirst['payload']['data']['final_amount'] ?? '') === (string) ($okSecond['payload']['data']['final_amount'] ?? ''),
            'amounts differ between requests'
        );

        return 'Arabic error, identical amount';
    });

    cpCheck('translation keys resolve in the Arabic interface', function () {
        $keys = [
            'student.errors.coupon_required',
            'student.errors.course_required',
            'student.errors.course_not_found',
            'student.checkout.coupon_checking',
            'student.checkout.coupon_remove',
        ];

        $original = Locale::current();

        try {
            foreach (array_keys(Locale::supported()) as $locale) {
                Locale::set($locale);

                foreach ($keys as $key) {
                    $value = (string) __('' . $key);
                    cpExpect($value !== '' && $value !== $key, $locale . ' missing ' . $key);
                }
            }
        } finally {
            Locale::set($original);
        }

        return count($keys) . ' keys × ' . count(Locale::supported()) . ' locale';
    });

    cpCheck('every response is private and free of SQL/trace leaks', function () use ($base, $studentJar, $csrf, $codeBase, $courseA) {
        $paths = ['/ar/student/orders/coupon', '/ar/student/orders/coupon'];

        foreach ($paths as $path) {
            foreach ([$codeBase . 'V10', 'NOPE-NOPE'] as $code) {
                $response = cpHttp($base, $studentJar, 'POST', $path, [
                    '_token'      => $csrf,
                    'coupon_code' => $code,
                    'course_id'   => (string) $courseA,
                ]);

                cpExpect(in_array($response['status'], [200, 422], true), $path . ' status ' . $response['status']);
                cpExpect(
                    str_contains(strtolower((string) ($response['headers']['cache-control'] ?? '')), 'no-store'),
                    $path . ' cache-control'
                );
                cpExpect(
                    str_contains(strtolower((string) ($response['headers']['x-robots-tag'] ?? '')), 'noindex'),
                    $path . ' robots'
                );

                foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'Fatal error'] as $needle) {
                    cpExpect(stripos($response['body'], $needle) === false, $path . ' leaks ' . $needle);
                }
            }
        }

        return '4 responses clean';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'unexpected fixture failure', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    try {
        $userList   = implode(',', array_map('intval', array_filter(array_unique($userIds ?? []))));
        $courseList = implode(',', array_map('intval', array_filter(array_unique($courseIds ?? []))));
        $couponList = implode(',', array_map('intval', array_filter(array_unique($couponIds ?? []))));

        if ($userList !== '') {
            $orders = '(SELECT id FROM nv_course_orders WHERE user_id IN (' . $userList . '))';
            DB::execute('DELETE FROM nv_payment_proofs WHERE order_id IN ' . $orders);
            DB::execute('DELETE FROM nv_payment_provider_events WHERE order_id IN ' . $orders);
            DB::execute('DELETE FROM nv_order_events WHERE order_id IN ' . $orders);
            DB::execute('DELETE FROM nv_coupon_redemptions WHERE order_id IN ' . $orders);
            DB::execute('DELETE FROM nv_order_payments WHERE order_id IN ' . $orders);
            DB::execute('DELETE FROM nv_course_orders WHERE user_id IN (' . $userList . ')');
        }

        if ($couponList !== '') {
            DB::execute('DELETE FROM nv_coupon_redemptions WHERE coupon_id IN (' . $couponList . ')');
            DB::execute('DELETE FROM nv_coupon_courses WHERE coupon_id IN (' . $couponList . ')');
            DB::execute('DELETE FROM nv_coupon_categories WHERE coupon_id IN (' . $couponList . ')');
            DB::execute('DELETE FROM nv_coupons WHERE id IN (' . $couponList . ')');
        }

        if ($courseList !== '') {
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $courseList . ')');
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $courseList . ')');
        }

        if (isset($methodId) && $methodId > 0) {
            DB::execute('DELETE FROM nv_payment_methods WHERE id = ?', [$methodId]);
        }

        if ($userList !== '') {
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $userList . ')');
            DB::execute('DELETE FROM nv_users WHERE id IN (' . $userList . ')');
        }
    } catch (Throwable $cleanup) {
        fwrite(STDERR, 'Cleanup warning: ' . $cleanup->getMessage() . "\n");
    }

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

echo str_repeat('-', 72) . PHP_EOL;
echo 'Result: ' . $passed . ' passed, ' . $failed . ' failed, ' . count($results) . ' total' . PHP_EOL;

exit($failed > 0 ? 1 : 0);
