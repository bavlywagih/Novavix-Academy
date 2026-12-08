<?php

declare(strict_types=1);

/**
 * Phase 9 — HTTP tests for paid course checkout, manual payment orders,
 * private proof serving, the student order pages and admin order review,
 * plus manual payment method administration.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase9.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase9.http. e-mail prefix and p9http- slug prefix and are removed
 * afterwards, including private proof files.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\OrderService;

$base = rtrim((string) Config::get('app.url', ''));
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];
/** @var array<int, string> $jars */
$jars = [];
/** @var array<int, string> $tempFiles */
$tempFiles = [];

$suffix    = bin2hex(random_bytes(6));
$slugBase  = 'p9http-' . $suffix . '-';
$emailBase = 'phase9.http.' . $suffix . '.';
$password  = 'Phase9Http12345';

function h9Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function h9Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed>|null $data
 * @param array<int, string> $headers
 * @param array<string, array{path: string, name: string, mime: string}> $files
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function h9Http(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    array $headers = ['Accept: text/html'],
    array $files = []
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
        $options[CURLOPT_POST] = true;

        if ($files !== []) {
            $fields = [];
            foreach ((array) $data as $key => $value) {
                $fields[$key] = (string) $value;
            }
            foreach ($files as $key => $file) {
                $fields[$key] = new CURLFile($file['path'], $file['mime'], $file['name']);
            }
            $options[CURLOPT_POSTFIELDS] = $fields;
        } else {
            $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
        }
    }

    curl_setopt_array($ch, $options);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function h9Header(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function h9Json(array $response, string $label): array
{
    $type = h9Header($response, 'content-type');
    h9Expect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    h9Expect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function h9Private(array $response, string $label): void
{
    $cache = strtolower(h9Header($response, 'cache-control'));
    h9Expect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' cache: ' . $cache);

    $robots = strtolower(h9Header($response, 'x-robots-tag'));
    h9Expect(str_contains($robots, 'noindex'), $label . ' robots: ' . $robots);
}

function h9NoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version', 'file_path'] as $needle) {
        h9Expect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function h9Token(string $body, string $label = 'page'): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    if (preg_match('/data-csrf="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException($label . ' CSRF token not found');
}

function h9Login(string $base, string $jar, string $email, string $password, string $expected): void
{
    @unlink($jar);

    $form = h9Http($base, $jar, 'GET', '/en/login');
    h9Expect($form['status'] === 200, 'login page ' . $form['status']);

    $login = h9Http($base, $jar, 'POST', '/en/login', [
        '_token'   => h9Token($form['body'], 'login'),
        'email'    => $email,
        'password' => $password,
    ]);

    h9Expect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
    h9Expect(
        str_contains(h9Header($login, 'location'), $expected),
        'login did not land on ' . $expected . ': ' . h9Header($login, 'location')
    );
}

function h9Jar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase9-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function h9User(string $role, string $first, string $last, string $email, string $password): int
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    h9Expect($roleId > 0, 'missing role ' . $role);

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash($password, PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

/**
 * @param array<string, mixed> $overrides
 * @return array{id: int, lesson: int}
 */
function h9Course(string $slug, array $overrides = []): array
{
    $row = array_merge([
        'title_ar'        => 'كورس ' . $slug,
        'title_en'        => 'Course ' . $slug,
        'summary_ar'      => 'ملخص ' . $slug,
        'summary_en'      => 'Summary ' . $slug,
        'description_ar'  => 'وصف ' . $slug,
        'description_en'  => 'Description ' . $slug,
        'level'           => 'beginner',
        'duration'        => '2 hours',
        'price'           => null,
        'discount_price'  => null,
        'is_free'         => 0,
        'status'          => 'published',
    ], $overrides);

    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
             level, duration, price, discount_price, is_free, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $row['title_ar'], $row['title_en'], $slug,
            $row['summary_ar'], $row['summary_en'], $row['description_ar'], $row['description_en'],
            $row['level'], $row['duration'], $row['price'], $row['discount_price'],
            $row['is_free'], $row['status'],
        ]
    );
    $courseId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order) VALUES (?, ?, ?, ?)',
        [$courseId, 'القسم', 'Section', 0]
    );
    $sectionId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, title_en, content_type, duration_seconds, is_visible, is_free)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$courseId, $sectionId, 'درس مدفوع', 'P9 Paid Lesson', 'text', 600, 1, 0]
    );

    return ['id' => (int) $courseId, 'lesson' => (int) DB::lastInsertId()];
}

function h9Method(string $slug, string $nameAr, string $nameEn, bool $active = true, int $sort = 1): int
{
    DB::execute(
        'INSERT INTO nv_payment_methods
            (slug, name_ar, name_en, instructions_ar, instructions_en,
             details_ar, details_en, provider, is_active, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $slug, $nameAr, $nameEn,
            'حوّل المبلغ ثم ارفع إيصال التحويل.',
            'Transfer the amount, then upload the receipt.',
            'الحساب التجريبي 1234',
            'Test account 1234',
            'manual', $active ? 1 : 0, $sort,
        ]
    );

    return (int) DB::lastInsertId();
}

function h9TempFile(string $name, string $content): string
{
    global $tempFiles;

    $path = NV_BASE_PATH . '/storage/temp/' . $name . '-' . getmypid() . '-' . bin2hex(random_bytes(4));
    file_put_contents($path, $content);
    $tempFiles[] = $path;

    return $path;
}

function h9RemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = scandir($path);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $full = $path . DIRECTORY_SEPARATOR . $item;

        if (is_dir($full)) {
            h9RemoveTree($full);
        } elseif (is_file($full)) {
            @unlink($full);
        }
    }

    @rmdir($path);
}

// ------------------------------------------------------------------ fixtures

$courseIds   = [];
$accountIds  = [];
$methodIds   = [];
$orderIds    = [];
$proofsRoot  = NV_BASE_PATH . '/storage/private/uploads/orders';

$studentId = $otherId = $adminId = 0;
$methodId  = 0;

try {
    $studentId = h9User('student', 'Nour', 'Sami', $emailBase . 'student@novavix.test', $password);
    $otherId   = h9User('student', 'Hany', 'Adel', $emailBase . 'other@novavix.test', $password);
    $adminId   = h9User('admin', 'Phase9', 'Admin', $emailBase . 'admin@novavix.test', $password);
    $accountIds = [$studentId, $otherId, $adminId];

    $paidA  = h9Course($slugBase . 'alpha', ['price' => '500.00', 'discount_price' => '400.00']);
    $paidB  = h9Course($slugBase . 'beta', ['price' => '300.00']);
    $paidC  = h9Course($slugBase . 'gamma', ['price' => '100.00']);
    $paidD  = h9Course($slugBase . 'delta', ['price' => '50.00']);
    $freeE  = h9Course($slugBase . 'epsilon', ['is_free' => 1]);
    $courseIds = [$paidA['id'], $paidB['id'], $paidC['id'], $paidD['id'], $freeE['id']];

    $methodId   = h9Method($slugBase . 'manual', 'تحويل بنكي تجريبي', 'P9 Manual Transfer');
    $methodIds  = [$methodId];

    $guestJar   = h9Jar('guest');
    $studentJar = h9Jar('student');
    $otherJar   = h9Jar('other');
    $adminJar   = h9Jar('admin');

    // -------------------------------------------------------- guest + student

    h9Check('a guest is redirected away from the student order pages', function () use ($base, $guestJar, $slugBase, $paidA) {
        $orders = h9Http($base, $guestJar, 'GET', '/en/student/orders');
        h9Expect($orders['status'] === 302, 'orders status ' . $orders['status']);
        h9Expect(str_contains(h9Header($orders, 'location'), '/login'), 'orders did not redirect to login');

        $checkout = h9Http($base, $guestJar, 'GET', '/en/student/checkout/' . $slugBase . 'alpha');
        h9Expect($checkout['status'] === 302, 'checkout status ' . $checkout['status']);

        $order = h9Http($base, $guestJar, 'GET', '/en/student/orders/1');
        h9Expect($order['status'] === 302, 'order status ' . $order['status']);

        return 'redirected to login';
    });

    h9Login($base, $studentJar, $emailBase . 'student@novavix.test', $password, '/en/student');

    h9Check('the checkout page shows the live discounted price and manual instructions', function () use ($base, $studentJar, $slugBase) {
        $response = h9Http($base, $studentJar, 'GET', '/en/student/checkout/' . $slugBase . 'alpha');
        h9Expect($response['status'] === 200, 'status ' . $response['status']);
        h9Private($response, 'checkout');
        h9NoLeak($response['body'], 'checkout');

        h9Expect(str_contains($response['body'], '400.00'), 'discounted amount missing');
        h9Expect(str_contains($response['body'], 'P9 Manual Transfer'), 'method name missing');
        h9Expect(str_contains($response['body'], 'Transfer the amount, then upload the receipt.'), 'instructions missing');
        h9Expect(str_contains($response['body'], 'student/orders'), 'form action or nav missing');

        return '400.00 + method + instructions';
    });

    h9Check('a free course never opens the paid checkout', function () use ($base, $studentJar, $slugBase) {
        $response = h9Http($base, $studentJar, 'GET', '/en/student/checkout/' . $slugBase . 'epsilon');
        h9Expect($response['status'] === 302, 'status ' . $response['status']);
        h9Expect(str_contains(h9Header($response, 'location'), 'courses/' . $slugBase . 'epsilon'), 'not sent to the course page');

        return 'redirected to the free course';
    });

    $studentToken = '';

    h9Check('creating an order without a CSRF token is rejected', function () use ($base, $studentJar, $slugBase, $methodId) {
        $response = h9Http($base, $studentJar, 'POST', '/en/student/orders', [
            'slug'              => $slugBase . 'alpha',
            'payment_method_id' => $methodId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        h9Expect($response['status'] === 419, 'status ' . $response['status']);

        return '419';
    });

    $orderA = [];

    h9Check('a student creates a pending order and the discount is snapshotted', function () use ($base, $studentJar, $slugBase, $methodId, &$studentToken, &$orderA) {
        $page = h9Http($base, $studentJar, 'GET', '/en/student/orders');
        h9Expect($page['status'] === 200, 'orders page ' . $page['status']);
        h9Private($page, 'student orders');

        $checkout = h9Http($base, $studentJar, 'GET', '/en/student/checkout/' . $slugBase . 'alpha');
        h9Expect($checkout['status'] === 200, 'checkout page ' . $checkout['status']);
        $studentToken = h9Token($checkout['body'], 'checkout');

        $response = h9Http($base, $studentJar, 'POST', '/en/student/orders', [
            '_token'            => $studentToken,
            'slug'              => $slugBase . 'alpha',
            'payment_method_id' => $methodId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        h9Expect($response['status'] === 200, 'status ' . $response['status'] . ' ' . $response['body']);
        $payload = h9Json($response, 'create order');
        h9Expect(($payload['ok'] ?? null) === true, 'create not ok');
        $data = (array) ($payload['data'] ?? []);
        h9Expect((string) ($data['status'] ?? '') === OrderService::STATUS_PENDING, 'status ' . ($data['status'] ?? ''));
        h9Expect(preg_match('/^NV-\d{8}-[0-9A-F]{8}$/', (string) ($data['order_number'] ?? '')) === 1, 'order number ' . ($data['order_number'] ?? ''));
        h9Expect(str_contains((string) ($data['redirect'] ?? ''), '/student/orders/'), 'redirect missing');

        $orderA = ['id' => (int) $data['order_id'], 'number' => (string) $data['order_number']];

        $row = DB::fetch('SELECT price, discount_price, amount, status FROM nv_course_orders WHERE id = ?', [$orderA['id']]);
        h9Expect($row !== null, 'order row missing');
        h9Expect((string) $row['amount'] === '400.00', 'amount ' . $row['amount']);
        h9Expect((string) $row['discount_price'] === '400.00', 'discount ' . $row['discount_price']);
        h9Expect((string) $row['price'] === '500.00', 'price ' . $row['price']);

        return $orderA['number'];
    });

    h9Check('a second checkout reuses the open order instead of duplicating it', function () use ($base, $studentJar, $slugBase, $methodId, $studentToken, $orderA) {
        $response = h9Http($base, $studentJar, 'POST', '/en/student/orders', [
            '_token'            => $studentToken,
            'slug'              => $slugBase . 'alpha',
            'payment_method_id' => $methodId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        h9Expect($response['status'] === 200, 'status ' . $response['status']);
        $payload = h9Json($response, 'duplicate order');
        h9Expect(($payload['data']['already'] ?? null) === true, 'not flagged already');
        h9Expect((int) ($payload['data']['order_id'] ?? 0) === $orderA['id'], 'different order id');

        $count = (int) DB::scalar('SELECT COUNT(*) FROM nv_course_orders WHERE user_id = ? AND course_id = ?', [
            (int) DB::scalar('SELECT user_id FROM nv_course_orders WHERE id = ?', [$orderA['id']]),
            (int) DB::scalar('SELECT course_id FROM nv_course_orders WHERE id = ?', [$orderA['id']]),
        ]);
        h9Expect($count === 1, 'open orders ' . $count);

        return 'same #' . $orderA['id'];
    });

    h9Check('the order page explains the payment and offers the proof form', function () use ($base, $studentJar, $orderA) {
        $response = h9Http($base, $studentJar, 'GET', '/en/student/orders/' . $orderA['id']);
        h9Expect($response['status'] === 200, 'status ' . $response['status']);
        h9Private($response, 'order page');
        h9NoLeak($response['body'], 'order page');

        h9Expect(str_contains($response['body'], $orderA['number']), 'order number missing');
        h9Expect(str_contains($response['body'], 'data-status="' . OrderService::STATUS_PENDING . '"'), 'status attribute missing');
        h9Expect(str_contains($response['body'], 'Transfer the amount, then upload the receipt.'), 'instructions missing');
        h9Expect(str_contains($response['body'], 'Test account 1234'), 'receiving details missing');
        h9Expect(str_contains($response['body'], 'id="student-proof-form"'), 'proof form missing');
        h9Expect(str_contains($response['body'], 'data-order-cancel'), 'cancel action missing');

        return 'pending + form';
    });

    h9Login($base, $otherJar, $emailBase . 'other@novavix.test', $password, '/en/student');

    h9Check('another student can never see or touch the order', function () use ($base, $otherJar, $studentToken, $orderA, $slugBase) {
        $list = h9Http($base, $otherJar, 'GET', '/en/student/orders');
        h9Expect($list['status'] === 200, 'other orders ' . $list['status']);
        h9Expect(!str_contains($list['body'], $orderA['number']), 'other order number leaked');

        $page = h9Http($base, $otherJar, 'GET', '/en/student/orders/' . $orderA['id']);
        h9Expect($page['status'] === 404, 'other order status ' . $page['status']);

        $checkout = h9Http($base, $otherJar, 'GET', '/en/student/checkout/' . $slugBase . 'alpha');
        h9Expect($checkout['status'] === 200, 'other checkout ' . $checkout['status']);
        $otherToken = h9Token($checkout['body'], 'other checkout');

        $cancel = h9Http($base, $otherJar, 'POST', '/en/student/orders/' . $orderA['id'] . '/cancel', [
            '_token' => $otherToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($cancel['status'] === 404, 'cross cancel status ' . $cancel['status']);
        $payload = h9Json($cancel, 'cross cancel');
        h9Expect(($payload['ok'] ?? null) === false, 'cross cancel ok');
        h9Expect((string) DB::scalar('SELECT status FROM nv_course_orders WHERE id = ?', [$orderA['id']]) === OrderService::STATUS_PENDING, 'order changed');

        return '404 + untouched';
    });

    $proofId = 0;
    $proofPath = '';

    h9Check('a proof upload without a file and with an invalid type is refused', function () use ($base, $studentJar, $orderA, $studentToken) {
        $empty = h9Http($base, $studentJar, 'POST', '/en/student/orders/' . $orderA['id'] . '/proof', [
            '_token' => $studentToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($empty['status'] === 422, 'empty status ' . $empty['status']);
        $payload = h9Json($empty, 'empty proof');
        h9Expect((string) ($payload['error']['code'] ?? '') === 'proof_required', 'empty code ' . ($payload['error']['code'] ?? ''));

        $txt = h9TempFile('p9-bad', "just some text\n");
        $bad = h9Http($base, $studentJar, 'POST', '/en/student/orders/' . $orderA['id'] . '/proof', [
            '_token' => $studentToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'], [
            'proof' => ['path' => $txt, 'name' => 'note.txt', 'mime' => 'text/plain'],
        ]);
        h9Expect($bad['status'] === 422, 'bad type status ' . $bad['status']);
        $payload = h9Json($bad, 'bad proof');
        h9Expect((string) ($payload['error']['code'] ?? '') === 'proof_invalid_type', 'bad code ' . ($payload['error']['code'] ?? ''));

        return 'proof_required + proof_invalid_type';
    });

    h9Check('a real receipt upload stores the file privately and moves the order to proof submitted', function () use ($base, $studentJar, $orderA, $studentToken, &$proofId, &$proofPath) {
        $pdf = h9TempFile('p9-receipt', "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        $response = h9Http($base, $studentJar, 'POST', '/en/student/orders/' . $orderA['id'] . '/proof', [
            '_token' => $studentToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'], [
            'proof' => ['path' => $pdf, 'name' => 'transfer-receipt.pdf', 'mime' => 'application/pdf'],
        ]);

        h9Expect($response['status'] === 200, 'status ' . $response['status'] . ' ' . $response['body']);
        h9Private($response, 'proof upload');
        $payload = h9Json($response, 'proof upload');
        h9Expect(($payload['ok'] ?? null) === true, 'proof not ok');
        h9Expect((string) ($payload['data']['status'] ?? '') === OrderService::STATUS_SUBMITTED, 'status ' . ($payload['data']['status'] ?? ''));

        $proof = (array) ($payload['data']['proof'] ?? []);
        $proofId = (int) ($proof['id'] ?? 0);
        h9Expect($proofId > 0, 'proof id missing');
        h9Expect((string) ($proof['name'] ?? '') === 'transfer-receipt.pdf', 'proof name ' . ($proof['name'] ?? ''));

        $row = DB::fetch('SELECT file_path, mime, size_bytes FROM nv_payment_proofs WHERE id = ?', [$proofId]);
        h9Expect($row !== null, 'proof row missing');
        h9Expect((string) $row['mime'] === 'application/pdf', 'stored mime ' . $row['mime']);
        $proofPath = (string) $row['file_path'];
        h9Expect(preg_match('#^orders/\d+/proofs/[a-f0-9]{32}\.pdf$#', $proofPath) === 1, 'unexpected path ' . $proofPath);
        h9Expect(is_file(NV_BASE_PATH . '/storage/private/uploads/' . $proofPath), 'stored file missing');

        $status = (string) DB::scalar('SELECT status FROM nv_course_orders WHERE id = ?', [$orderA['id']]);
        h9Expect($status === OrderService::STATUS_SUBMITTED, 'order status ' . $status);

        return 'proof #' . $proofId;
    });

    h9Check('the receipt is served only to its owner and an administrator', function () use ($base, $studentJar, $otherJar, $guestJar, $proofId, $orderA) {
        $owner = h9Http($base, $studentJar, 'GET', '/en/media/order-proof/' . $proofId);
        h9Expect($owner['status'] === 200, 'owner status ' . $owner['status']);
        h9Private($owner, 'proof owner');
        h9Expect(str_starts_with($owner['body'], '%PDF-1.4'), 'owner body is not the receipt');

        $other = h9Http($base, $otherJar, 'GET', '/en/media/order-proof/' . $proofId);
        h9Expect($other['status'] === 404, 'other status ' . $other['status']);

        $guest = h9Http($base, $guestJar, 'GET', '/en/media/order-proof/' . $proofId);
        h9Expect($guest['status'] === 404, 'guest status ' . $guest['status']);

        $page = h9Http($base, $studentJar, 'GET', '/en/student/orders/' . $orderA['id']);
        h9Expect(str_contains($page['body'], 'transfer-receipt.pdf'), 'proof name missing on the order page');
        h9Expect(str_contains($page['body'], 'data-status="' . OrderService::STATUS_SUBMITTED . '"'), 'submitted status missing');
        h9Expect(!str_contains($page['body'], 'id="student-proof-form"'), 'proof form still offered');
        h9Expect(preg_match('/data-order-cancel(?![-\w])/', $page['body']) !== 1, 'cancel still offered after review starts');

        return 'owner 200, others 404';
    });

    h9Check('the paid lesson stays locked before approval', function () use ($base, $studentJar, $slugBase, $paidA) {
        $response = h9Http($base, $studentJar, 'GET', '/en/courses/' . $slugBase . 'alpha/lesson/' . $paidA['lesson']);
        h9Expect($response['status'] === 302, 'lesson status ' . $response['status']);
        h9Expect(str_contains(h9Header($response, 'location'), 'courses/' . $slugBase . 'alpha'), 'not returned to the course page');

        $course = h9Http($base, $studentJar, 'GET', '/en/courses/' . $slugBase . 'alpha');
        h9Expect($course['status'] === 200, 'course page ' . $course['status']);
        h9Expect(str_contains($course['body'], '400.00'), 'discount missing on the course page');

        return 'locked';
    });

    // -------------------------------------------------------------- admin side

    h9Login($base, $adminJar, $emailBase . 'admin@novavix.test', $password, '/en/account');
    $adminToken = '';

    h9Check('the admin orders page lists the order privately', function () use ($base, $adminJar, $orderA, $slugBase) {
        $response = h9Http($base, $adminJar, 'GET', '/en/admin/orders');
        h9Expect($response['status'] === 200, 'status ' . $response['status']);
        h9Private($response, 'admin orders');
        h9NoLeak($response['body'], 'admin orders');

        h9Expect(str_contains($response['body'], $orderA['number']), 'order number missing');
        h9Expect(str_contains($response['body'], 'Nour Sami'), 'student name missing');
        h9Expect(str_contains($response['body'], 'Course ' . $slugBase . 'alpha'), 'course title missing');
        h9Expect(str_contains($response['body'], 'id="admin-orders"'), 'admin root missing');

        return 'listed';
    });

    h9Check('a student cannot reach the admin order API', function () use ($base, $studentJar) {
        $response = h9Http($base, $studentJar, 'GET', '/en/admin/orders/data', null, ['Accept: application/json']);
        h9Expect(in_array($response['status'], [302, 403], true), 'status ' . $response['status']);

        $write = h9Http($base, $studentJar, 'POST', '/en/admin/orders/1/approve', [], ['Accept: application/json']);
        h9Expect(in_array($write['status'], [302, 403], true), 'write status ' . $write['status']);

        return 'blocked';
    });

    h9Check('admin search and detail return the order with its proof and timeline', function () use ($base, $adminJar, $orderA, $proofId, &$adminToken) {
        $page = h9Http($base, $adminJar, 'GET', '/en/admin/orders');
        $adminToken = h9Token($page['body'], 'admin orders');

        $search = h9Http($base, $adminJar, 'GET', '/en/admin/orders/data?q=' . urlencode($orderA['number']), null, ['Accept: application/json']);
        h9Expect($search['status'] === 200, 'search status ' . $search['status']);
        h9Private($search, 'admin search');
        $payload = h9Json($search, 'admin search');
        $items = (array) ($payload['data']['items'] ?? []);
        h9Expect(count($items) === 1, 'expected one order, got ' . count($items));
        h9Expect((string) $items[0]['number'] === $orderA['number'], 'wrong order');
        h9Expect((int) ($items[0]['proof_count'] ?? 0) === 1, 'proof count ' . ($items[0]['proof_count'] ?? '?'));

        $detail = h9Http($base, $adminJar, 'GET', '/en/admin/orders/' . $orderA['id'] . '/data', null, ['Accept: application/json']);
        h9Expect($detail['status'] === 200, 'detail status ' . $detail['status']);
        h9Private($detail, 'admin detail');
        $payload = h9Json($detail, 'admin detail');
        $order = (array) ($payload['data']['order'] ?? []);
        h9Expect((string) ($order['number'] ?? '') === $orderA['number'], 'detail number');
        h9Expect((string) ($order['status'] ?? '') === OrderService::STATUS_SUBMITTED, 'detail status');
        h9Expect(count((array) ($order['payments'] ?? [])) === 1, 'payments missing');
        h9Expect((int) ($order['payments'][0]['proofs'][0]['id'] ?? 0) === $proofId, 'proof missing in detail');
        h9Expect(count((array) ($order['events'] ?? [])) >= 2, 'events missing');
        h9Expect((string) ($order['enrollment_status'] ?? '') === 'none', 'enrollment should be none');

        $proof = h9Http($base, $adminJar, 'GET', '/en/media/order-proof/' . $proofId);
        h9Expect($proof['status'] === 200, 'admin proof status ' . $proof['status']);
        h9Private($proof, 'admin proof');
        h9Expect(str_starts_with($proof['body'], '%PDF-1.4'), 'admin proof body');

        return 'search + detail + proof';
    });

    h9Check('approving without a CSRF token is rejected', function () use ($base, $adminJar, $orderA) {
        $response = h9Http($base, $adminJar, 'POST', '/en/admin/orders/' . $orderA['id'] . '/approve', [], ['Accept: application/json']);
        h9Expect($response['status'] === 419, 'status ' . $response['status']);

        return '419';
    });

    h9Check('approving marks the order paid, enrolls the student and unlocks the lesson', function () use ($base, $adminJar, $studentJar, $orderA, $studentId, $paidA, &$adminToken) {
        $response = h9Http($base, $adminJar, 'POST', '/en/admin/orders/' . $orderA['id'] . '/approve', [
            '_token' => $adminToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        h9Expect($response['status'] === 200, 'status ' . $response['status'] . ' ' . $response['body']);
        h9Private($response, 'approve');
        $payload = h9Json($response, 'approve');
        h9Expect(($payload['ok'] ?? null) === true, 'approve not ok');
        h9Expect((string) ($payload['data']['status'] ?? '') === OrderService::STATUS_PAID, 'status ' . ($payload['data']['status'] ?? ''));

        $enrollment = DB::fetch(
            'SELECT id, status FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
            [$studentId, $paidA['id']]
        );
        h9Expect($enrollment !== null, 'enrollment missing');
        h9Expect((string) $enrollment['status'] === 'active', 'enrollment status ' . $enrollment['status']);

        $audit = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_activity_log WHERE action = 'order.approve' AND target_id = ?",
            [$orderA['id']]
        );
        h9Expect($audit === 1, 'approve audit rows ' . $audit);

        $player = h9Http($base, $studentJar, 'GET', '/en/courses/' . (string) DB::scalar('SELECT slug FROM nv_courses WHERE id = ?', [$paidA['id']]) . '/lesson/' . $paidA['lesson']);
        h9Expect($player['status'] === 200, 'player status ' . $player['status']);
        h9Expect(str_contains($player['body'], 'P9 Paid Lesson'), 'lesson title missing');

        $again = h9Http($base, $adminJar, 'POST', '/en/admin/orders/' . $orderA['id'] . '/approve', [
            '_token' => $adminToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($again['status'] === 409, 'second approve status ' . $again['status']);

        return 'paid + enrolled + unlocked';
    });

    h9Check('an enrolled student is refused a second order for the same course', function () use ($base, $studentJar, $slugBase, $methodId, $studentToken, $studentId, $paidA) {
        $response = h9Http($base, $studentJar, 'POST', '/en/student/orders', [
            '_token'            => $studentToken,
            'slug'              => $slugBase . 'alpha',
            'payment_method_id' => $methodId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        h9Expect($response['status'] === 409, 'duplicate purchase status ' . $response['status']);
        $payload = h9Json($response, 'duplicate purchase');
        h9Expect((string) ($payload['error']['code'] ?? '') === 'already_enrolled', 'code ' . ($payload['error']['code'] ?? ''));

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_orders WHERE user_id = ? AND course_id = ?',
            [$studentId, $paidA['id']]
        );
        h9Expect($count === 1, 'order rows ' . $count);

        return 'already_enrolled';
    });

    // -------------------------------------------------- amount mismatch / reject

    $orderB = [];

    h9Check('an amount mismatch blocks approval and preserves the proof', function () use ($base, $studentJar, $adminJar, $slugBase, $methodId, $studentToken, &$adminToken, &$orderB) {
        $created = h9Http($base, $studentJar, 'POST', '/en/student/orders', [
            '_token'            => $studentToken,
            'slug'              => $slugBase . 'beta',
            'payment_method_id' => $methodId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($created['status'] === 200, 'create B ' . $created['status']);
        $payload = h9Json($created, 'create B');
        $orderB = ['id' => (int) ($payload['data']['order_id'] ?? 0)];
        h9Expect($orderB['id'] > 0, 'order B id missing');

        $pdf = h9TempFile('p9-receipt-b', "%PDF-1.4\n%%EOF\n");
        $upload = h9Http($base, $studentJar, 'POST', '/en/student/orders/' . $orderB['id'] . '/proof', [
            '_token' => $studentToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'], [
            'proof' => ['path' => $pdf, 'name' => 'beta-receipt.pdf', 'mime' => 'application/pdf'],
        ]);
        h9Expect($upload['status'] === 200, 'upload B ' . $upload['status'] . ' ' . $upload['body']);

        DB::execute(
            "UPDATE nv_order_payments SET amount = '299.00' WHERE order_id = ? AND status = 'submitted'",
            [$orderB['id']]
        );

        $blocked = h9Http($base, $adminJar, 'POST', '/en/admin/orders/' . $orderB['id'] . '/approve', [
            '_token' => $adminToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($blocked['status'] === 409, 'mismatch status ' . $blocked['status']);
        $payload = h9Json($blocked, 'mismatch');
        h9Expect((string) ($payload['error']['code'] ?? '') === 'amount_mismatch', 'code ' . ($payload['error']['code'] ?? ''));
        h9Expect((int) DB::scalar('SELECT COUNT(*) FROM nv_payment_proofs WHERE order_id = ?', [$orderB['id']]) === 1, 'proof lost');

        $status = (string) DB::scalar('SELECT status FROM nv_course_orders WHERE id = ?', [$orderB['id']]);
        h9Expect($status === OrderService::STATUS_SUBMITTED, 'status after mismatch ' . $status);

        return 'amount_mismatch';
    });

    h9Check('rejection requires a reason and allows a fresh receipt', function () use ($base, $studentJar, $adminJar, $orderB, $studentToken, &$adminToken) {
        $empty = h9Http($base, $adminJar, 'POST', '/en/admin/orders/' . $orderB['id'] . '/reject', [
            '_token' => $adminToken,
            'reason' => '  ',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($empty['status'] === 422, 'empty reason status ' . $empty['status']);
        $payload = h9Json($empty, 'empty reason');
        h9Expect((string) ($payload['error']['code'] ?? '') === 'reason_required', 'code ' . ($payload['error']['code'] ?? ''));

        $reject = h9Http($base, $adminJar, 'POST', '/en/admin/orders/' . $orderB['id'] . '/reject', [
            '_token' => $adminToken,
            'reason' => 'The receipt is unreadable, please upload a clearer copy.',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($reject['status'] === 200, 'reject status ' . $reject['status'] . ' ' . $reject['body']);
        $payload = h9Json($reject, 'reject');
        h9Expect((string) ($payload['data']['status'] ?? '') === OrderService::STATUS_REJECTED, 'status ' . ($payload['data']['status'] ?? ''));

        $page = h9Http($base, $studentJar, 'GET', '/en/student/orders/' . $orderB['id']);
        h9Expect($page['status'] === 200, 'rejected page ' . $page['status']);
        h9Expect(str_contains($page['body'], 'The receipt is unreadable'), 'reason not shown');
        h9Expect(str_contains($page['body'], 'id="student-proof-form"'), 're-upload form missing');

        $pdf = h9TempFile('p9-receipt-b2', "%PDF-1.4\n%%EOF\n");
        $upload = h9Http($base, $studentJar, 'POST', '/en/student/orders/' . $orderB['id'] . '/proof', [
            '_token' => $studentToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'], [
            'proof' => ['path' => $pdf, 'name' => 'beta-receipt-2.pdf', 'mime' => 'application/pdf'],
        ]);
        h9Expect($upload['status'] === 200, 're-upload status ' . $upload['status']);
        h9Expect((int) DB::scalar('SELECT COUNT(*) FROM nv_payment_proofs WHERE order_id = ?', [$orderB['id']]) === 2, 'old proof not preserved');

        return 'rejected + re-uploaded';
    });

    h9Check('resubmitting an old rejected order cannot collide with a newer open order', function () use ($base, $studentJar, $adminJar, $orderB, $slugBase, $methodId, $studentToken, &$adminToken) {
        $reject = h9Http($base, $adminJar, 'POST', '/en/admin/orders/' . $orderB['id'] . '/reject', [
            '_token' => $adminToken,
            'reason' => 'A clearer receipt is still required.',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($reject['status'] === 200, 'second reject ' . $reject['status']);

        $fresh = h9Http($base, $studentJar, 'POST', '/en/student/orders', [
            '_token'            => $studentToken,
            'slug'              => $slugBase . 'beta',
            'payment_method_id' => $methodId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($fresh['status'] === 200, 'new open order ' . $fresh['status']);
        $freshPayload = h9Json($fresh, 'new open order');
        $freshId = (int) ($freshPayload['data']['order_id'] ?? 0);
        h9Expect($freshId > 0 && $freshId !== $orderB['id'], 'new order id');

        $beforeProofs = (int) DB::scalar('SELECT COUNT(*) FROM nv_payment_proofs WHERE order_id = ?', [$orderB['id']]);

        $pdf = h9TempFile('p9-receipt-b3', "%PDF-1.4\n%%EOF\n");
        $upload = h9Http($base, $studentJar, 'POST', '/en/student/orders/' . $orderB['id'] . '/proof', [
            '_token' => $studentToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'], [
            'proof' => ['path' => $pdf, 'name' => 'beta-receipt-3.pdf', 'mime' => 'application/pdf'],
        ]);

        h9Expect($upload['status'] === 409, 'collision status ' . $upload['status'] . ' ' . $upload['body']);
        $payload = h9Json($upload, 'collision');
        h9Expect((string) ($payload['error']['code'] ?? '') === 'already_open', 'code ' . ($payload['error']['code'] ?? ''));

        $afterProofs = (int) DB::scalar('SELECT COUNT(*) FROM nv_payment_proofs WHERE order_id = ?', [$orderB['id']]);
        h9Expect($afterProofs === $beforeProofs, 'a proof row leaked');
        h9Expect(
            (string) DB::scalar('SELECT status FROM nv_course_orders WHERE id = ?', [$orderB['id']]) === OrderService::STATUS_REJECTED,
            'order status changed'
        );

        return 'already_open, no orphan proof';
    });

    // ---------------------------------------------------------------- cancel

    $orderC = [];
    $orderD = [];

    h9Check('an administrator can cancel an unpaid order and the audit records it', function () use ($base, $studentJar, $adminJar, $slugBase, $methodId, $studentToken, &$adminToken, &$orderC) {
        $created = h9Http($base, $studentJar, 'POST', '/en/student/orders', [
            '_token'            => $studentToken,
            'slug'              => $slugBase . 'gamma',
            'payment_method_id' => $methodId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($created['status'] === 200, 'create C ' . $created['status']);
        $payload = h9Json($created, 'create C');
        $orderC = ['id' => (int) ($payload['data']['order_id'] ?? 0)];

        $cancel = h9Http($base, $adminJar, 'POST', '/en/admin/orders/' . $orderC['id'] . '/cancel', [
            '_token' => $adminToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($cancel['status'] === 200, 'cancel status ' . $cancel['status'] . ' ' . $cancel['body']);
        $payload = h9Json($cancel, 'cancel');
        h9Expect((string) ($payload['data']['status'] ?? '') === OrderService::STATUS_CANCELLED, 'status ' . ($payload['data']['status'] ?? ''));

        $audit = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_activity_log WHERE action = 'order.cancel' AND target_id = ?",
            [$orderC['id']]
        );
        h9Expect($audit === 1, 'cancel audit rows ' . $audit);

        return 'cancelled + audited';
    });

    h9Check('a student can cancel an unpaid order and loses the proof form', function () use ($base, $studentJar, $slugBase, $methodId, $studentToken, &$orderD) {
        $created = h9Http($base, $studentJar, 'POST', '/en/student/orders', [
            '_token'            => $studentToken,
            'slug'              => $slugBase . 'delta',
            'payment_method_id' => $methodId,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($created['status'] === 200, 'create D ' . $created['status']);
        $payload = h9Json($created, 'create D');
        $orderD = ['id' => (int) ($payload['data']['order_id'] ?? 0)];

        $noToken = h9Http($base, $studentJar, 'POST', '/en/student/orders/' . $orderD['id'] . '/cancel', [], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($noToken['status'] === 419, 'cancel no token ' . $noToken['status']);

        $cancel = h9Http($base, $studentJar, 'POST', '/en/student/orders/' . $orderD['id'] . '/cancel', [
            '_token' => $studentToken,
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($cancel['status'] === 200, 'cancel D ' . $cancel['status'] . ' ' . $cancel['body']);
        $payload = h9Json($cancel, 'cancel D');
        h9Expect((string) ($payload['data']['status'] ?? '') === OrderService::STATUS_CANCELLED, 'status ' . ($payload['data']['status'] ?? ''));

        $page = h9Http($base, $studentJar, 'GET', '/en/student/orders/' . $orderD['id']);
        h9Expect(str_contains($page['body'], 'data-status="' . OrderService::STATUS_CANCELLED . '"'), 'cancelled status missing');
        h9Expect(!str_contains($page['body'], 'id="student-proof-form"'), 'proof form still shown');
        h9Expect(preg_match('/data-order-cancel(?![-\w])/', $page['body']) !== 1, 'cancel still shown');

        $lesson = h9Http($base, $studentJar, 'GET', '/en/courses/' . $slugBase . 'delta/lesson/' . (int) DB::scalar('SELECT id FROM nv_course_lessons WHERE course_id = ? LIMIT 1', [(int) DB::scalar('SELECT course_id FROM nv_course_orders WHERE id = ?', [$orderD['id']])]));
        h9Expect($lesson['status'] === 302, 'cancelled order unlocked the lesson: ' . $lesson['status']);

        return 'cancelled, still locked';
    });

    // -------------------------------------------------------- free courses

    h9Check('free course enrollment keeps working exactly as before', function () use ($base, $studentJar, $slugBase, $studentId, $freeE, $studentToken) {
        $before = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
            [$studentId, $freeE['id']]
        );
        h9Expect($before === 0, 'fixture enrollment already present');

        $response = h9Http($base, $studentJar, 'POST', '/en/student/enroll', [
            '_token' => $studentToken,
            'slug'   => $slugBase . 'epsilon',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);

        h9Expect($response['status'] === 200, 'enroll status ' . $response['status'] . ' ' . $response['body']);
        $payload = h9Json($response, 'enroll');
        h9Expect(($payload['ok'] ?? null) === true, 'enroll not ok');

        $after = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_enrollments WHERE user_id = ? AND course_id = ?',
            [$studentId, $freeE['id']]
        );
        h9Expect($after === 1, 'enrollment rows ' . $after);

        $lesson = h9Http($base, $studentJar, 'GET', '/en/courses/' . $slugBase . 'epsilon/lesson/' . $freeE['lesson']);
        h9Expect($lesson['status'] === 200, 'free lesson status ' . $lesson['status']);

        return 'free enroll unaffected';
    });

    // ------------------------------------------------- payment method admin

    h9Check('the payment methods page and data endpoint are administrator-only', function () use ($base, $adminJar, $studentJar, $methodId) {
        $page = h9Http($base, $adminJar, 'GET', '/en/admin/payment-methods');
        h9Expect($page['status'] === 200, 'status ' . $page['status']);
        h9Private($page, 'payment methods page');
        h9NoLeak($page['body'], 'payment methods page');
        h9Expect(str_contains($page['body'], 'id="admin-payment-methods"'), 'root missing');
        h9Expect(str_contains($page['body'], 'P9 Manual Transfer'), 'seeded method missing');

        $data = h9Http($base, $adminJar, 'GET', '/en/admin/payment-methods/data', null, ['Accept: application/json']);
        h9Expect($data['status'] === 200, 'data status ' . $data['status']);
        $payload = h9Json($data, 'payment methods data');
        $ids = array_map(static fn (array $item): int => (int) ($item['id'] ?? 0), (array) ($payload['data']['items'] ?? []));
        h9Expect(in_array($methodId, $ids, true), 'fixture method missing from list');

        $student = h9Http($base, $studentJar, 'GET', '/en/admin/payment-methods/data', null, ['Accept: application/json']);
        h9Expect(in_array($student['status'], [302, 403], true), 'student status ' . $student['status']);

        return 'admin only';
    });

    $newMethodId = 0;

    h9Check('a payment method is created with CSRF, validated and toggled', function () use ($base, $adminJar, $slugBase, &$adminToken, &$newMethodId, &$methodIds) {
        $noToken = h9Http($base, $adminJar, 'POST', '/en/admin/payment-methods', [
            'slug'    => $slugBase . 'wallet',
            'name_ar' => 'محفظة تجريبية',
            'name_en' => 'P9 Test Wallet',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($noToken['status'] === 419, 'no token status ' . $noToken['status']);

        $created = h9Http($base, $adminJar, 'POST', '/en/admin/payment-methods', [
            '_token'   => $adminToken,
            'slug'     => $slugBase . 'wallet',
            'name_ar'  => 'محفظة تجريبية',
            'name_en'  => 'P9 Test Wallet',
            'instructions_ar' => 'حوّل على المحفظة.',
            'instructions_en' => 'Send to the wallet.',
            'details_ar'      => 'رقم تجريبي 555',
            'details_en'      => 'Test number 555',
            'is_active' => '1',
            'sort_order' => '5',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect(in_array($created['status'], [200, 201], true), 'create status ' . $created['status'] . ' ' . $created['body']);
        $payload = h9Json($created, 'create method');
        $newMethodId = (int) ($payload['data']['id'] ?? 0);
        h9Expect($newMethodId > 0, 'new method id missing');
        $methodIds[] = $newMethodId;

        $dup = h9Http($base, $adminJar, 'POST', '/en/admin/payment-methods', [
            '_token'   => $adminToken,
            'slug'     => $slugBase . 'wallet',
            'name_ar'  => 'مكرر',
            'name_en'  => 'Duplicate',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($dup['status'] === 422, 'duplicate status ' . $dup['status']);
        $payload = h9Json($dup, 'duplicate method');
        h9Expect((string) trim((string) ($payload['error']['fields']['slug'] ?? '')) !== '', 'duplicate field error missing');

        $toggle = h9Http($base, $adminJar, 'POST', '/en/admin/payment-methods/' . $newMethodId . '/toggle', [
            '_token' => $adminToken,
            'active' => '0',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($toggle['status'] === 200, 'toggle status ' . $toggle['status']);
        h9Expect((int) DB::scalar('SELECT is_active FROM nv_payment_methods WHERE id = ?', [$newMethodId]) === 0, 'toggle did not persist');

        $active = (int) DB::scalar('SELECT COUNT(*) FROM nv_payment_methods WHERE id = ? AND is_active = 1', [$newMethodId]);
        h9Expect($active === 0, 'inactive method still active');

        $enable = h9Http($base, $adminJar, 'POST', '/en/admin/payment-methods/' . $newMethodId . '/toggle', [
            '_token' => $adminToken,
            'active' => '1',
        ], ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        h9Expect($enable['status'] === 200, 're-enable status ' . $enable['status']);

        return 'created + duplicate 422 + toggled';
    });

    h9Check('Arabic pages keep RTL and the new screens are localised', function () use ($base, $studentJar, $adminJar, $orderA) {
        $student = h9Http($base, $studentJar, 'GET', '/ar/student/orders/' . $orderA['id']);
        h9Expect($student['status'] === 200, 'ar order status ' . $student['status']);
        h9Expect(str_contains($student['body'], 'dir="rtl"'), 'student rtl missing');
        h9Expect(str_contains($student['body'], 'المدفوعات'), 'student Arabic copy missing');

        $admin = h9Http($base, $adminJar, 'GET', '/ar/admin/orders');
        h9Expect($admin['status'] === 200, 'ar admin status ' . $admin['status']);
        h9Expect(str_contains($admin['body'], 'dir="rtl"'), 'admin rtl missing');
        h9NoLeak($admin['body'], 'ar admin orders');

        return 'ar + rtl';
    });

    $orderIds = array_values(array_filter([$orderA['id'] ?? 0, $orderB['id'] ?? 0, $orderC['id'] ?? 0, $orderD['id'] ?? 0]));
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    try {
        $orderIds = array_map(static fn (array $row): int => (int) $row['id'], DB::fetchAll(
            'SELECT id FROM nv_course_orders WHERE user_id IN (?, ?, ?)',
            [$studentId, $otherId, $adminId]
        ));

        $targets = $orderIds;

        $orderIn  = $orderIds === [] ? '0' : implode(',', array_fill(0, count($orderIds), '?'));
        $sql      = "DELETE FROM nv_activity_log
                     WHERE actor_user_id IN (?, ?, ?)
                        OR (target_type = 'order' AND target_id IN (" . $orderIn . '))';
        $params   = array_merge([$studentId, $otherId, $adminId], $targets);

        if ($methodIds !== []) {
            $methodIn = implode(',', array_fill(0, count($methodIds), '?'));
            $sql .= " OR (target_type = 'payment_method' AND target_id IN (" . $methodIn . '))';
            $params = array_merge($params, $methodIds);
        }

        DB::execute($sql, $params);

        DB::execute('DELETE FROM nv_course_orders WHERE user_id IN (?, ?, ?)', [$studentId, $otherId, $adminId]);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'order cleanup: ' . $exception->getMessage() . "\n");
    }

    foreach ($orderIds as $orderId) {
        h9RemoveTree($proofsRoot . DIRECTORY_SEPARATOR . $orderId);
    }

    if ($methodIds !== []) {
        try {
            $placeholders = implode(',', array_fill(0, count($methodIds), '?'));
            DB::execute('DELETE FROM nv_payment_methods WHERE id IN (' . $placeholders . ')', $methodIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'method cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    if ($courseIds !== []) {
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

        try {
            DB::execute('DELETE FROM nv_lesson_progress WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_lessons WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $courseIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'course cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    if ($accountIds !== []) {
        try {
            DB::execute('DELETE FROM nv_users WHERE id IN (?, ?, ?)', $accountIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'user cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    foreach ($tempFiles as $file) {
        @unlink($file);
    }

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$failed = 0;

foreach ($results as $result) {
    echo ($result['ok'] ? 'PASS' : 'FAIL') . '  ' . $result['name'];

    if ($result['detail'] !== '') {
        echo ' — ' . $result['detail'];
    }

    echo "\n";

    if (!$result['ok']) {
        $failed++;
    }
}

echo "\n" . (count($results) - $failed) . '/' . count($results) . " checks passed\n";
exit($failed === 0 ? 0 : 1);
