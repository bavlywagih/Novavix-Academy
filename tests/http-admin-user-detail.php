<?php

declare(strict_types=1);

/**
 * Phase 3 — Step 2.4.1: read-only admin user details over real HTTP.
 * Run: php tests/http-admin-user-detail.php
 *
 * Serves only the isolated *_test database. Most fixtures share a unique
 * phase3.http.detail.* prefix, all assertions are scoped to it, and every
 * fixture and permission change is restored in a finally block.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\Auth;

$base = rtrim((string) Config::get('app.url', ''), '/');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];
$suffix  = bin2hex(random_bytes(6));
$prefix  = 'phase3.http.detail.' . $suffix . '.';
$password = 'HttpDetail12345';
$jars = [];
$adminRoleId = 0;
$viewPermissionId = 0;
$accessPermissionId = 0;

function detailCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function detailExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, string>|null $data
 * @param array<int, string> $headers
 * @return array{status: int, body: string, headers: array<string, string>}
 */
function detailHttp(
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
                $name  = strtolower(trim($parts[0]));
                $value = trim($parts[1]);

                $raw[$name] = $name === 'set-cookie' && isset($raw[$name])
                    ? $raw[$name] . ' | ' . $value
                    : $value;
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

function detailToken(string $body): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) !== 1) {
        throw new RuntimeException('CSRF token not found in page');
    }

    return $match[1];
}

function detailLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);

    $form = detailHttp($base, $jar, 'GET', '/ar/login');
    detailExpect($form['status'] === 200, 'login page ' . $form['status']);

    $login = detailHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => detailToken($form['body']),
        'email'    => $email,
        'password' => $password,
    ]);

    detailExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

/**
 * @return array<string, mixed>
 */
function detailJson(array $response, string $label): array
{
    $type = (string) ($response['headers']['content-type'] ?? '');
    detailExpect(strpos($type, 'application/json') !== false, $label . ' content-type ' . $type);
    detailExpect(strpos($type, 'text/html') === false, $label . ' leaked an HTML content type');

    $data = json_decode($response['body'], true);
    detailExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function detailHeader(array $response, string $name): string
{
    return strtolower((string) ($response['headers'][$name] ?? ''));
}

function detailExpectPrivate(array $response, string $label): void
{
    detailExpect(
        strpos(detailHeader($response, 'cache-control'), 'no-store') !== false
            && strpos(detailHeader($response, 'cache-control'), 'private') !== false,
        $label . ' is cacheable'
    );
    detailExpect(
        strpos(detailHeader($response, 'x-robots-tag'), 'noindex') !== false
            && strpos(detailHeader($response, 'x-robots-tag'), 'nofollow') !== false,
        $label . ' is missing the noindex header'
    );
}

/**
 * Transport-level rejections (AdminApiGate, Role, Permission) never run the
 * controller, so they keep their own headers. AdminApiGate already sends
 * "Cache-Control: no-store, private"; the shared 403 page carries the
 * noindex/nofollow robots meta instead of an X-Robots-Tag header. Denials are
 * asserted for that actual contract and for the absence of user data.
 */
function detailExpectNoStore(array $response, string $label): void
{
    detailExpect(
        strpos(detailHeader($response, 'cache-control'), 'no-store') !== false
            && strpos(detailHeader($response, 'cache-control'), 'private') !== false,
        $label . ' is cacheable'
    );
}

function detailNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version', '/app/', 'Xdebug'] as $needle) {
        detailExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function detailCleanup(string $prefix, array $jars): void
{
    // Only rows owned by this run are removed. Never touch a shared IP or
    // another suite's records: a parallel test may use the same database.
    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', [$prefix . '%']);
    DB::execute('DELETE FROM nv_login_attempts WHERE email LIKE ?', [$prefix . '%']);
    DB::execute('DELETE FROM nv_rate_limits WHERE identifier LIKE ?', [$prefix . '%']);

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

function detailJar(string $prefix, string $name): string
{
    global $jars;

    $jar = NV_BASE_PATH . '/storage/temp/' . $prefix . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

detailCleanup($prefix, []);

$adminRoleId      = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['admin']);
$superRoleId      = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['super_admin']);
$studentRoleId    = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['student']);
$instructorRoleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['instructor']);
$viewPermissionId = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', ['users.view']);
$accessPermissionId = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', ['admin.access']);

$restorePermission = static function (int $permissionId) use ($adminRoleId): void {
    if ($adminRoleId > 0 && $permissionId > 0) {
        DB::execute(
            'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
            [$adminRoleId, $permissionId]
        );
    }
};

try {
    detailExpect(
        $adminRoleId > 0 && $superRoleId > 0 && $studentRoleId > 0 && $instructorRoleId > 0,
        'system roles are missing'
    );
    detailExpect($viewPermissionId > 0, 'users.view permission is missing');
    detailExpect($accessPermissionId > 0, 'admin.access permission is missing');
    detailExpect(
        DB::fetch(
            'SELECT 1 FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $viewPermissionId]
        ) !== null,
        'admin role does not start with users.view'
    );
    detailExpect(
        DB::fetch(
            'SELECT 1 FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $accessPermissionId]
        ) !== null,
        'admin role does not start with admin.access'
    );

    $adminEmail      = $prefix . 'admin@novavix.test';
    $studentEmail    = $prefix . 'student@novavix.test';
    $instructorEmail = $prefix . 'instructor@novavix.test';

    foreach ([
        ['email' => $adminEmail, 'role' => 'admin', 'first' => 'Detail', 'last' => 'Admin'],
        ['email' => $studentEmail, 'role' => 'student', 'first' => 'Detail', 'last' => 'Student'],
        ['email' => $instructorEmail, 'role' => 'instructor', 'first' => 'Detail', 'last' => 'Instructor'],
    ] as $fixture) {
        $created = Auth::createUser([
            'first_name'            => $fixture['first'],
            'last_name'             => $fixture['last'],
            'email'                 => $fixture['email'],
            'password'              => $password,
            'password_confirmation' => $password,
        ], $fixture['role']);

        detailExpect(($created['ok'] ?? false) === true, 'could not create ' . $fixture['role']);
    }

    $superEmail = $prefix . 'super@novavix.test';
    $superCreated = Auth::createUser([
        'first_name'            => 'Detail',
        'last_name'             => 'Super',
        'email'                 => $superEmail,
        'password'              => $password,
        'password_confirmation' => $password,
    ], 'super_admin');
    detailExpect(($superCreated['ok'] ?? false) === true, 'could not create super_admin');

    $directHash = password_hash($password, PASSWORD_DEFAULT);
    detailExpect(is_string($directHash) && $directHash !== '', 'could not create a fixture hash');

    $insert = static function (
        int $roleId,
        string $firstName,
        string $lastName,
        string $email,
        string $status = 'active',
        ?string $phone = null,
        ?string $bio = null
    ) use ($directHash): int {
        DB::execute(
            'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, phone, bio, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$roleId, $firstName, $lastName, $email, $directHash, $phone, $bio, $status]
        );

        return (int) DB::lastInsertId();
    };

    $targetId = $insert(
        $studentRoleId,
        'Detail',
        'Target',
        $prefix . 'target@novavix.test',
        'active',
        '+201000000000',
        "سطر أول\nSecond line"
    );

    $suspendedId = $insert(
        $studentRoleId,
        'Suspended',
        'Target',
        $prefix . 'suspended@novavix.test',
        'suspended'
    );

    $zeroId = $insert(
        $studentRoleId,
        'Zero',
        'Value',
        $prefix . 'zero@novavix.test',
        'active',
        '0',
        '0'
    );

    $xssId = $insert(
        $studentRoleId,
        '<img src=x onerror=window.__xss=1>',
        'XSS',
        $prefix . 'xss@novavix.test',
        'active',
        '123456',
        "<b>bold</b>\n<script>alert(1)</script>"
    );

    $superTargetId = $insert(
        $superRoleId,
        'Super',
        'Target',
        $prefix . 'supertarget@novavix.test',
        'active',
        '+201111111111',
        "سطر أول\nSecond line"
    );

    $guestJar      = detailJar($prefix, 'guest');
    $studentJar    = detailJar($prefix, 'student');
    $instructorJar = detailJar($prefix, 'instructor');
    $adminJar      = detailJar($prefix, 'admin');
    $superJar      = detailJar($prefix, 'super');

    detailLogin($base, $studentJar, $studentEmail, $password);
    detailLogin($base, $instructorJar, $instructorEmail, $password);
    detailLogin($base, $adminJar, $adminEmail, $password);
    detailLogin($base, $superJar, $superEmail, $password);

    detailCheck('Guest is redirected from HTML and rejected from JSON', static function () use (
        $base,
        $guestJar,
        $targetId
    ) {
        $page = detailHttp($base, $guestJar, 'GET', '/ar/admin/users/' . $targetId);
        detailExpect($page['status'] === 302, 'page status ' . $page['status']);
        detailExpect(
            strpos((string) ($page['headers']['location'] ?? ''), '/ar/login?next=') !== false,
            'page redirect target missing'
        );

        $json = detailHttp(
            $base,
            $guestJar,
            'GET',
            '/ar/admin/users/' . $targetId . '/data',
            null,
            ['Accept: application/json']
        );

        detailExpect($json['status'] === 401, 'JSON status ' . $json['status']);
        detailExpectNoStore($json, 'guest JSON');
        $data = detailJson($json, 'guest JSON');
        detailExpect(($data['ok'] ?? null) === false, 'guest JSON ok flag');
        detailExpect(($data['error']['code'] ?? '') === 'unauthenticated', 'guest JSON error code');
        detailNoLeak($json['body'], 'guest JSON');

        return '302 + JSON 401';
    });

    detailCheck('Student is rejected from HTML and JSON', static function () use (
        $base,
        $studentJar,
        $targetId
    ) {
        $page = detailHttp($base, $studentJar, 'GET', '/ar/admin/users/' . $targetId);
        detailExpect($page['status'] === 403, 'page status ' . $page['status']);

        $json = detailHttp(
            $base,
            $studentJar,
            'GET',
            '/ar/admin/users/' . $targetId . '/data',
            null,
            ['Accept: application/json']
        );

        detailExpect($json['status'] === 403, 'JSON status ' . $json['status']);
        $data = detailJson($json, 'student JSON');
        detailExpect(($data['error']['code'] ?? '') === 'forbidden', 'student JSON error code');
        detailNoLeak($json['body'], 'student JSON');

        return '403 + JSON 403';
    });

    detailCheck('Instructor is rejected from HTML and JSON', static function () use (
        $base,
        $instructorJar,
        $targetId
    ) {
        $page = detailHttp($base, $instructorJar, 'GET', '/ar/admin/users/' . $targetId);
        detailExpect($page['status'] === 403, 'page status ' . $page['status']);

        $json = detailHttp(
            $base,
            $instructorJar,
            'GET',
            '/ar/admin/users/' . $targetId . '/data',
            null,
            ['Accept: application/json']
        );

        detailExpect($json['status'] === 403, 'JSON status ' . $json['status']);
        $data = detailJson($json, 'instructor JSON');
        detailExpect(($data['error']['code'] ?? '') === 'forbidden', 'instructor JSON error code');

        return '403 + JSON 403';
    });

    detailCheck('Admin detail page renders the Arabic read-only view', static function () use (
        $base,
        $adminJar,
        $targetId,
        $prefix
    ) {
        $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users/' . $targetId);
        detailExpect($page['status'] === 200, 'page status ' . $page['status']);
        detailExpectPrivate($page, 'detail page');

        $body = $page['body'];
        detailExpect(strpos($body, 'lang="ar"') !== false && strpos($body, 'dir="rtl"') !== false, 'RTL markup missing');
        detailExpect(strpos($body, 'admin-detail-head') !== false, 'detail header missing');
        detailExpect(strpos($body, 'admin-detail-grid') !== false, 'detail grid missing');
        detailExpect(strpos($body, 'id="admin-user-detail-title"') === false, 'list layer leaked into SSR page');
        detailExpect(strpos($body, 'admin-users.js') === false, 'list script loaded on the SSR page');
        detailExpect(strpos($body, 'بيانات الاتصال') !== false, 'Arabic contact heading missing');
        detailExpect(strpos($body, 'بيانات الحساب') !== false, 'Arabic account heading missing');
        detailExpect(strpos($body, $prefix . 'target@novavix.test') !== false, 'target e-mail missing');
        detailExpect(strpos($body, '+201000000000') !== false, 'target phone missing');
        detailExpect(strpos($body, 'سطر أول') !== false, 'target bio missing');
        detailExpect(strpos($body, 'content="noindex,nofollow"') !== false, 'detail page is indexable');
        detailExpect(strpos($body, 'updated_at') === false, 'updated_at leaked into the page');
        detailExpect(preg_match('#\d{2}/\d{2}/\d{4}#', $body) === 1, 'dd/mm/yyyy date missing');

        return '200 + Arabic detail';
    });

    detailCheck('Legacy English detail URL redirects to the Arabic view', static function () use ($base, $adminJar, $targetId) {
        $legacy = detailHttp($base, $adminJar, 'GET', '/en/admin/users/' . $targetId);
        detailExpect($legacy['status'] === 301, 'legacy page status ' . $legacy['status']);
        detailExpect(
            str_ends_with((string) ($legacy['headers']['location'] ?? ''), '/ar/admin/users/' . $targetId),
            'legacy redirect missing'
        );

        $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users/' . $targetId);
        detailExpect($page['status'] === 200, 'page status ' . $page['status']);
        detailExpect(strpos($page['body'], 'lang="ar"') !== false, 'Arabic lang attribute missing');
        detailExpect(strpos($page['body'], 'dir="rtl"') !== false, 'RTL markup missing');
        detailExpect(strpos($page['body'], 'Contact details') === false, 'English contact heading still rendered');
        detailExpect(strpos($page['body'], 'Account details') === false, 'English account heading still rendered');

        return '301 + Arabic detail';
    });

    detailCheck('Admin JSON exposes only the whitelisted detail fields', static function () use (
        $base,
        $adminJar,
        $targetId
    ) {
        $json = detailHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/users/' . $targetId . '/data',
            null,
            ['Accept: application/json']
        );

        detailExpect($json['status'] === 200, 'JSON status ' . $json['status']);
        detailExpectPrivate($json, 'detail JSON');

        $data = detailJson($json, 'detail JSON');
        detailExpect(($data['ok'] ?? null) === true, 'detail JSON ok flag');

        $user = (array) ($data['data']['user'] ?? []);
        $allowed = ['id', 'name', 'first_name', 'last_name', 'initial', 'email', 'phone', 'bio', 'role', 'role_name', 'manageable', 'status', 'last_login', 'joined', 'title'];
        $keys = array_keys($user);
        sort($keys);
        sort($allowed);
        detailExpect($keys === $allowed, 'unexpected detail keys: ' . implode(',', $keys));

        $status = (array) ($user['status'] ?? []);
        $statusKeys = array_keys($status);
        sort($statusKeys);
        detailExpect($statusKeys === ['label', 'tone', 'value'], 'unexpected status keys');

        foreach (['role_id', 'session_version', 'updated_at', 'password_hash'] as $key) {
            detailExpect(!array_key_exists($key, $user), 'forbidden field ' . $key);
        }

        detailNoLeak($json['body'], 'detail JSON');
        detailExpect(strpos($json['body'], 'updated_at') === false, 'updated_at leaked into JSON');

        return '200 + 15 whitelisted fields';
    });

    detailCheck('Invalid and missing ids return 404 without a server error', static function () use (
        $base,
        $adminJar
    ) {
        $paths = [
            '/ar/admin/users/abc',
            '/ar/admin/users/0',
            '/ar/admin/users/00',
            '/ar/admin/users/01',
            '/ar/admin/users/-1',
            '/ar/admin/users/1.5',
            '/ar/admin/users/99999999999999',
            '/ar/admin/users/999999',
        ];

        foreach ($paths as $path) {
            $json = detailHttp($base, $adminJar, 'GET', $path . '/data', null, ['Accept: application/json']);
            detailExpect($json['status'] === 404, $path . ' JSON status ' . $json['status']);
            detailExpectPrivate($json, $path . ' JSON');
            $data = detailJson($json, $path . ' JSON');
            detailExpect(($data['error']['code'] ?? '') === 'not_found', $path . ' JSON error code');
            detailNoLeak($json['body'], $path . ' JSON');

            $page = detailHttp($base, $adminJar, 'GET', $path);
            detailExpect($page['status'] === 404, $path . ' page status ' . $page['status']);
            detailExpectPrivate($page, $path . ' page');
        }

        return count($paths) . ' invalid ids';
    });

    detailCheck('Suspended users are viewable and their status is localized', static function () use (
        $base,
        $adminJar,
        $suspendedId
    ) {
        $json = detailHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/users/' . $suspendedId . '/data',
            null,
            ['Accept: application/json']
        );

        detailExpect($json['status'] === 200, 'JSON status ' . $json['status']);
        $data = detailJson($json, 'suspended JSON');
        $user = (array) ($data['data']['user'] ?? []);
        detailExpect(($user['status']['value'] ?? '') === 'suspended', 'status value');
        detailExpect(($user['status']['tone'] ?? '') === 'fail', 'status tone');
        detailExpect(($user['status']['label'] ?? '') === 'موقوف', 'status label');
        detailExpect(array_key_exists('phone', $user) && $user['phone'] === null, 'empty phone is not null');
        detailExpect(array_key_exists('bio', $user) && $user['bio'] === null, 'empty bio is not null');

        $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users/' . $suspendedId);
        detailExpect($page['status'] === 200, 'suspended page status ' . $page['status']);
        detailExpect(strpos($page['body'], 'غير متوفر') !== false, 'empty profile placeholder missing');
        detailExpect(
            strpos(
                $page['body'],
                '<dd class="admin-detail-bio"><span class="admin-detail-empty">غير متوفر</span></dd>'
            ) !== false,
            'empty bio marker is not a nested span'
        );
        detailExpect(
            preg_match(
                '#<dd>\s*<span class="admin-detail-empty">غير متوفر</span>\s*</dd>#',
                $page['body']
            ) === 1,
            'empty phone marker is not a nested span'
        );

        return '200 + suspended';
    });

    detailCheck('Zero-only optional values stay visible in SSR and JSON', static function () use (
        $base,
        $adminJar,
        $zeroId
    ) {
        $json = detailHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/users/' . $zeroId . '/data',
            null,
            ['Accept: application/json']
        );
        detailExpect($json['status'] === 200, 'JSON status ' . $json['status']);
        $data = detailJson($json, 'zero JSON');
        $user = (array) ($data['data']['user'] ?? []);
        detailExpect(($user['phone'] ?? null) === '0', 'JSON phone dropped the zero value');
        detailExpect(($user['bio'] ?? null) === '0', 'JSON bio dropped the zero value');

        $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users/' . $zeroId);
        detailExpect($page['status'] === 200, 'page status ' . $page['status']);
        detailExpect(
            strpos($page['body'], '<span dir="ltr">0</span>') !== false,
            'SSR phone dropped the zero value'
        );
        detailExpect(
            strpos($page['body'], '<dd class="admin-detail-bio">0</dd>') !== false,
            'SSR bio dropped the zero value'
        );
        detailExpect(strpos($page['body'], 'غير متوفر') === false, 'zero value rendered as empty');

        return '0 kept in both fields';
    });

    detailCheck('Stored XSS is escaped in HTML and kept inert in JSON', static function () use (
        $base,
        $adminJar,
        $xssId
    ) {
        $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users/' . $xssId);
        detailExpect($page['status'] === 200, 'page status ' . $page['status']);
        detailExpect(strpos($page['body'], '<img src=x onerror=window.__xss=1>') === false, 'raw img tag survived');
        detailExpect(strpos($page['body'], '&lt;img src=x onerror=window.__xss=1&gt;') !== false, 'escaped name missing');
        detailExpect(strpos($page['body'], '<script>alert(1)</script>') === false, 'raw script tag survived');
        detailExpect(strpos($page['body'], '&lt;script&gt;alert(1)&lt;/script&gt;') !== false, 'escaped bio missing');

        $json = detailHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/users/' . $xssId . '/data',
            null,
            ['Accept: application/json']
        );

        detailExpect($json['status'] === 200, 'JSON status ' . $json['status']);
        $data = detailJson($json, 'xss JSON');
        $user = (array) ($data['data']['user'] ?? []);
        detailExpect(strpos((string) ($user['name'] ?? ''), '<img src=x') === 0, 'JSON name changed');
        detailExpect(strpos((string) ($user['bio'] ?? ''), '<script>alert(1)</script>') !== false, 'JSON bio changed');

        return 'escaped HTML + inert JSON';
    });

    detailCheck('The list JSON endpoint still returns the directory', static function () use (
        $base,
        $adminJar,
        $prefix
    ) {
        $path = '/ar/admin/users/data?' . http_build_query(['q' => $prefix . 'target']);
        $json = detailHttp($base, $adminJar, 'GET', $path, null, ['Accept: application/json']);
        detailExpect($json['status'] === 200, 'list JSON status ' . $json['status']);
        $data = detailJson($json, 'list JSON');
        detailExpect(isset($data['data']['items']) && is_array($data['data']['items']), 'list items missing');
        detailExpect(!isset($data['data']['user']), 'list endpoint returned a detail payload');
        detailExpect(count($data['data']['items']) >= 1, 'scoped list is empty');

        return 'list endpoint unchanged';
    });

    detailCheck('The list page ships the accessible detail scaffolding', static function () use (
        $base,
        $adminJar
    ) {
        $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users');
        detailExpect($page['status'] === 200, 'list page status ' . $page['status']);

        $body = $page['body'];
        detailExpect(strpos($body, 'role="region"') !== false, 'detail layer has no region role');
        detailExpect(
            strpos($body, 'aria-labelledby="admin-user-detail-title"') !== false,
            'detail layer is not labelled by its title'
        );
        detailExpect(
            preg_match('#id="admin-user-detail-loading"[^>]*tabindex="-1"#s', $body) === 1,
            'loading state is not focusable'
        );
        detailExpect(
            preg_match('#id="admin-user-detail-error"[^>]*tabindex="-1"#s', $body) === 1,
            'error state is not focusable'
        );
        detailExpect(strpos($body, 'data-detail-error-title=') !== false, 'error title is not provided');
        detailExpect(strpos($body, 'data-detail-not-found-title=') !== false, 'not-found title is not provided');
        detailExpect(
            strpos($body, '<dd class="admin-detail-bio"><span data-field="bio"></span></dd>') !== false,
            'AJAX bio field is not a nested span'
        );
        detailExpect(
            preg_match('#<dd>\s*<span dir="ltr" data-field="phone"></span>\s*</dd>#', $body) === 1,
            'AJAX phone field is missing its LTR direction'
        );

        return 'region, focus targets, phone direction';
    });

    detailCheck('The list page ships the AJAX write UI without client-side state or HTML injection', static function () use (
        $base,
        $adminJar
    ) {
        $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users');
        detailExpect($page['status'] === 200, 'list page status ' . $page['status']);

        $body = $page['body'];

        detailExpect(
            preg_match('#id="admin-users-csrf"[^>]*name="_token"[^>]*value="([a-f0-9]{64})"#s', $body) === 1,
            'page CSRF token input is missing'
        );
        detailExpect(strpos($body, 'data-login-url=') !== false, 'login redirect target is missing');
        detailExpect(strpos($body, 'data-action="edit-profile"') !== false, 'profile edit control is missing');
        detailExpect(strpos($body, 'data-action="save-role"') !== false, 'role control is missing');
        detailExpect(strpos($body, 'data-action="suspend"') !== false, 'suspend control is missing');
        detailExpect(strpos($body, 'data-action="activate"') !== false, 'activate control is missing');

        detailExpect(
            preg_match('#<select id="admin-user-role"[^>]*>(.*?)</select>#s', $body, $select) === 1,
            'role select is missing'
        );
        preg_match_all('#<option value="([^"]*)"#', $select[1], $options);
        $roleNames = $options[1] ?? [];
        sort($roleNames);
        detailExpect($roleNames === ['instructor', 'student'], 'assignable roles leak: ' . implode(',', $roleNames));
        detailExpect(!in_array('super_admin', $roleNames, true), 'super_admin is assignable in the UI');

        $script = (string) file_get_contents(NV_BASE_PATH . '/assets/js/admin-users.js');
        detailExpect($script !== '', 'admin-users.js is missing');
        detailExpect(stripos($script, 'innerHTML') === false, 'user data may be written with innerHTML');
        detailExpect(stripos($script, 'localStorage') === false, 'token may be stored in localStorage');
        detailExpect(stripos($script, 'sessionStorage') === false, 'token may be stored in sessionStorage');
        detailExpect(strpos($script, 'X-CSRF-Token') !== false, 'CSRF header is not sent');
        detailExpect(strpos($script, '_token') !== false, 'CSRF field is not sent');
        detailExpect(strpos($script, 'textContent') !== false, 'textContent rendering is missing');
        detailExpect(strpos($script, 'importNode') !== false, 'template cloning is missing');

        $token = '';
        if (preg_match('#id="admin-users-csrf"[^>]*name="_token"[^>]*value="([a-f0-9]{64})"#s', $body, $match) === 1) {
            $token = $match[1];
        }
        detailExpect($token !== '' && strpos($script, $token) === false, 'CSRF token was baked into JavaScript');

        return 'CSRF, controls, policy roles, text-only rendering';
    });

    detailCheck('SSR and JSON keep each bio line break exactly once', static function () use (
        $base,
        $adminJar,
        $targetId
    ) {
        $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users/' . $targetId);
        detailExpect($page['status'] === 200, 'page status ' . $page['status']);
        detailExpect(
            preg_match('#<dd class="admin-detail-bio">(.*?)</dd>#s', $page['body'], $match) === 1,
            'bio block missing'
        );
        detailExpect(strpos($match[1], '<br') === false, 'bio still renders <br> markers');
        detailExpect(
            $match[1] === "سطر أول\nSecond line",
            'SSR bio must contain only the text (no template whitespace, no extra line)'
        );

        $json = detailHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/users/' . $targetId . '/data',
            null,
            ['Accept: application/json']
        );
        $data = detailJson($json, 'bio JSON');
        $bio  = (string) ($data['data']['user']['bio'] ?? '');
        detailExpect(substr_count($bio, "\n") === 1, 'JSON bio newline count changed');

        return 'single newline in SSR and JSON';
    });

    detailCheck('super_admin accounts are visible to viewers and may view everyone', static function () use (
        $base,
        $adminJar,
        $superJar,
        $targetId,
        $superTargetId,
        $prefix
    ) {
        // The approved policy lets any users.view holder open a super_admin.
        $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users/' . $superTargetId);
        detailExpect($page['status'] === 200, 'admin -> super_admin page ' . $page['status']);
        detailExpectPrivate($page, 'admin -> super_admin page');
        detailExpect(
            strpos($page['body'], $prefix . 'supertarget@novavix.test') !== false,
            'super_admin target details are missing'
        );

        $json = detailHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/users/' . $superTargetId . '/data',
            null,
            ['Accept: application/json']
        );
        detailExpect($json['status'] === 200, 'admin -> super_admin JSON ' . $json['status']);
        $data = detailJson($json, 'super target JSON');
        $user = (array) ($data['data']['user'] ?? []);
        detailExpect((int) ($user['id'] ?? 0) === $superTargetId, 'wrong super target id');
        detailExpect((string) ($user['role'] ?? '') !== '', 'super target role label missing');

        // A super_admin keeps the same read access in both locales.
        foreach (['/ar/admin/users/' . $targetId, '/ar/admin/users/' . $superTargetId] as $path) {
            $page = detailHttp($base, $superJar, 'GET', $path);
            detailExpect($page['status'] === 200, 'super -> ' . $path . ' page ' . $page['status']);

            $json = detailHttp($base, $superJar, 'GET', $path . '/data', null, ['Accept: application/json']);
            detailExpect($json['status'] === 200, 'super -> ' . $path . ' JSON ' . $json['status']);
            $data = detailJson($json, 'super JSON');
            detailExpect(($data['ok'] ?? null) === true, 'super JSON ok flag');
        }

        return 'admin sees super_admin, super_admin sees both';
    });

    detailCheck('Cleanup removes only rate limits owned by the current run', static function () use (
        $prefix,
        $suffix
    ) {
        $probe    = $prefix . 'cleanup-probe.';
        $sentinel = 'phase3.sentinel.' . $suffix;

        try {
            DB::execute(
                "INSERT INTO nv_rate_limits (bucket, identifier, ip) VALUES ('login', ?, '127.0.0.1')",
                [$probe . 'own-a']
            );
            DB::execute(
                "INSERT INTO nv_rate_limits (bucket, identifier, ip) VALUES ('login', ?, '203.0.113.7')",
                [$probe . 'own-b']
            );
            DB::execute(
                "INSERT INTO nv_rate_limits (bucket, identifier, ip) VALUES ('login', ?, '127.0.0.1')",
                [$sentinel]
            );

            detailCleanup($probe, []);

            $own = (int) DB::scalar('SELECT COUNT(*) FROM nv_rate_limits WHERE identifier LIKE ?', [$probe . '%']);
            $foreign = (int) DB::scalar('SELECT COUNT(*) FROM nv_rate_limits WHERE identifier = ?', [$sentinel]);

            detailExpect($own === 0, 'cleanup kept its own rate-limit rows');
            detailExpect($foreign === 1, 'cleanup deleted a rate limit owned by another run');
        } finally {
            DB::execute('DELETE FROM nv_rate_limits WHERE identifier = ?', [$sentinel]);
        }

        return 'own rows removed, foreign localhost row kept';
    });

    detailCheck('users.view alone is enforced for HTML and JSON', static function () use (
        $base,
        $adminJar,
        $targetId,
        $adminRoleId,
        $viewPermissionId,
        $restorePermission,
        $prefix
    ) {
        DB::execute(
            'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $viewPermissionId]
        );

        try {
            $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users/' . $targetId);
            detailExpect($page['status'] === 403, 'page status ' . $page['status']);
            detailExpect(
                stripos($page['body'], 'name="robots" content="noindex') !== false,
                'denied page is missing the noindex robots meta'
            );
            detailExpect(
                stripos($page['body'], $prefix . 'target@novavix.test') === false,
                'denied page exposes the target email'
            );

            $json = detailHttp(
                $base,
                $adminJar,
                'GET',
                '/ar/admin/users/' . $targetId . '/data',
                null,
                ['Accept: application/json']
            );
            detailExpect($json['status'] === 403, 'JSON status ' . $json['status']);
            detailExpectNoStore($json, 'denied JSON');
            $data = detailJson($json, 'denied JSON');
            detailExpect(($data['error']['code'] ?? '') === 'forbidden', 'denied JSON error code');
            detailNoLeak($json['body'], 'denied JSON');
        } finally {
            $restorePermission($viewPermissionId);
        }

        $after = detailHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/users/' . $targetId . '/data',
            null,
            ['Accept: application/json']
        );
        detailExpect($after['status'] === 200, 'restored users.view still denied');

        return '403 while removed, 200 after restore';
    });

    detailCheck('admin.access alone is enforced for HTML and JSON', static function () use (
        $base,
        $adminJar,
        $targetId,
        $adminRoleId,
        $accessPermissionId,
        $restorePermission
    ) {
        DB::execute(
            'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $accessPermissionId]
        );

        try {
            $page = detailHttp($base, $adminJar, 'GET', '/ar/admin/users/' . $targetId);
            detailExpect($page['status'] === 403, 'page status ' . $page['status']);

            $json = detailHttp(
                $base,
                $adminJar,
                'GET',
                '/ar/admin/users/' . $targetId . '/data',
                null,
                ['Accept: application/json']
            );
            detailExpect($json['status'] === 403, 'JSON status ' . $json['status']);
            $data = detailJson($json, 'denied JSON');
            detailExpect(($data['error']['code'] ?? '') === 'forbidden', 'denied JSON error code');
        } finally {
            $restorePermission($accessPermissionId);
        }

        $after = detailHttp(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/users/' . $targetId . '/data',
            null,
            ['Accept: application/json']
        );
        detailExpect($after['status'] === 200, 'restored admin.access still denied');

        return '403 while removed, 200 after restore';
    });
} finally {
    $restorePermission($viewPermissionId);
    $restorePermission($accessPermissionId);
    detailCleanup($prefix, $jars);
}

// ---------------------------------------------------------------- Report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Step 2.4.1 user detail HTTP tests' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'];
        if ($result['detail'] !== '') {
            echo ' — ' . $result['detail'];
        }
        echo PHP_EOL;
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
