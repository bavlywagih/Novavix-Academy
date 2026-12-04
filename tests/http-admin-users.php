<?php

declare(strict_types=1);

/**
 * Phase 3 — Step 2.3: admin user directory over real HTTP.
 * Run: php tests/http-admin-users.php
 *
 * Serves only the isolated *_test database. Every fixture uses the unique
 * phase3.http.* e-mail prefix, every data assertion is scoped to that prefix,
 * and all fixtures are removed in a finally block.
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
$prefix  = 'phase3.http.' . $suffix . '.';
$password = 'HttpUsers12345';
$jars     = [];
$removedPermissions = [];
$adminRoleId = 0;
$viewPermissionId = 0;
$accessPermissionId = 0;

function usersHttpCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function usersHttpExpect(bool $condition, string $message): void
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
function usersHttp(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    array $headers = ['Accept: text/html']
): array {
    $ch      = curl_init($base . $path);
    $raw     = [];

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

function usersToken(string $body): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) !== 1) {
        throw new RuntimeException('CSRF token not found in page');
    }

    return $match[1];
}

function usersLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);

    $form = usersHttp($base, $jar, 'GET', '/en/login');
    usersHttpExpect($form['status'] === 200, 'login page ' . $form['status']);

    $login = usersHttp($base, $jar, 'POST', '/en/login', [
        '_token'   => usersToken($form['body']),
        'email'    => $email,
        'password' => $password,
    ]);

    usersHttpExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

/**
 * @return array<string, mixed>
 */
function usersJson(array $response, string $label): array
{
    $type = (string) ($response['headers']['content-type'] ?? '');
    usersHttpExpect(strpos($type, 'application/json') !== false, $label . ' content-type ' . $type);
    usersHttpExpect(strpos($type, 'text/html') === false, $label . ' leaked an HTML content type');

    $data = json_decode($response['body'], true);
    usersHttpExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function usersNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version', '/app/', 'Xdebug'] as $needle) {
        usersHttpExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function usersCleanup(string $prefix, array $jars): void
{
    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', [$prefix . '%']);
    DB::execute('DELETE FROM nv_login_attempts WHERE email LIKE ?', [$prefix . '%']);
    DB::execute(
        "DELETE FROM nv_rate_limits
         WHERE identifier LIKE ? OR ip IN ('127.0.0.1', '::1')",
        [$prefix . '%']
    );

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

function usersJar(string $prefix, string $name): string
{
    global $jars;

    $jar = NV_BASE_PATH . '/storage/temp/' . $prefix . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

usersCleanup($prefix, []);

$adminRoleId      = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['admin']);
$studentRoleId    = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['student']);
$instructorRoleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['instructor']);
$viewPermissionId = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', ['users.view']);
$accessPermissionId = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', ['admin.access']);

try {
    usersHttpExpect($adminRoleId > 0 && $studentRoleId > 0 && $instructorRoleId > 0, 'system roles are missing');
    usersHttpExpect($viewPermissionId > 0, 'users.view permission is missing');
    usersHttpExpect($accessPermissionId > 0, 'admin.access permission is missing');
    usersHttpExpect(
        DB::fetch(
            'SELECT 1 FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $viewPermissionId]
        ) !== null,
        'admin role does not start with users.view'
    );
    usersHttpExpect(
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
        ['email' => $adminEmail, 'role' => 'admin', 'first' => 'Http', 'last' => 'Admin'],
        ['email' => $studentEmail, 'role' => 'student', 'first' => 'Http', 'last' => 'Student'],
        ['email' => $instructorEmail, 'role' => 'instructor', 'first' => 'Http', 'last' => 'Instructor'],
    ] as $fixture) {
        $created = Auth::createUser([
            'first_name'            => $fixture['first'],
            'last_name'             => $fixture['last'],
            'email'                 => $fixture['email'],
            'password'              => $password,
            'password_confirmation' => $password,
        ], $fixture['role']);

        usersHttpExpect(($created['ok'] ?? false) === true, 'could not create ' . $fixture['role']);
    }

    $directHash = password_hash($password, PASSWORD_DEFAULT);
    usersHttpExpect(is_string($directHash) && $directHash !== '', 'could not create a fixture hash');

    $insert = static function (
        int $roleId,
        string $firstName,
        string $lastName,
        string $email,
        string $status = 'active'
    ) use ($directHash): void {
        DB::execute(
            'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$roleId, $firstName, $lastName, $email, $directHash, $status]
        );
    };

    // Deterministic role/status filter set.
    $insert($studentRoleId, 'Filter', 'Active', $prefix . 'filter.student.active@novavix.test');
    $insert($studentRoleId, 'Filter', 'Suspended', $prefix . 'filter.student.suspended@novavix.test', 'suspended');
    $insert($instructorRoleId, 'Filter', 'Instructor', $prefix . 'filter.instructor.active@novavix.test');

    // 26 rows make two pages at the 25-per-page default.
    for ($i = 1; $i <= 26; $i++) {
        $insert(
            $studentRoleId,
            'Page',
            'User' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            $prefix . 'page.user' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . '@novavix.test'
        );
    }

    // A stored name that would execute if a view ever used innerHTML.
    $xssEmail = $prefix . 'xss@novavix.test';
    $insert($studentRoleId, '<img src=x onerror=window.__xss=1>', 'XSS', $xssEmail);

    // One literal underscore lets the LIKE tests distinguish escaped
    // wildcards from wildcard expansion without depending on other fixtures.
    $insert($studentRoleId, 'Literal', 'Underscore', $prefix . '_literal@novavix.test');

    $guestJar      = usersJar($prefix, 'guest');
    $studentJar    = usersJar($prefix, 'student');
    $instructorJar = usersJar($prefix, 'instructor');
    $adminJar      = usersJar($prefix, 'admin');

    usersLogin($base, $studentJar, $studentEmail, $password);
    usersLogin($base, $instructorJar, $instructorEmail, $password);
    usersLogin($base, $adminJar, $adminEmail, $password);

    usersHttpCheck('Guest is redirected from the page and gets JSON 401', static function () use ($base, $guestJar) {
        $page = usersHttp($base, $guestJar, 'GET', '/en/admin/users');
        usersHttpExpect($page['status'] === 302, 'page status ' . $page['status']);
        usersHttpExpect(
            strpos((string) ($page['headers']['location'] ?? ''), '/en/login?next=') !== false,
            'page redirect target missing'
        );

        $json = usersHttp($base, $guestJar, 'GET', '/en/admin/users/data', null, ['Accept: application/json']);
        usersHttpExpect($json['status'] === 401, 'JSON status ' . $json['status']);
        usersHttpExpect(
            stripos((string) ($json['headers']['cache-control'] ?? ''), 'no-store') !== false
                && stripos((string) ($json['headers']['cache-control'] ?? ''), 'private') !== false,
            'guest JSON is cacheable'
        );
        $data = usersJson($json, 'guest JSON');
        usersHttpExpect(($data['ok'] ?? null) === false, 'guest JSON ok flag');
        usersHttpExpect(($data['error']['code'] ?? '') === 'unauthenticated', 'guest JSON error code');
        usersNoLeak($json['body'], 'guest JSON');

        return '302 + JSON 401';
    });

    usersHttpCheck('Student is rejected from HTML and JSON', static function () use ($base, $studentJar) {
        $page = usersHttp($base, $studentJar, 'GET', '/en/admin/users');
        usersHttpExpect($page['status'] === 403, 'page status ' . $page['status']);

        $json = usersHttp($base, $studentJar, 'GET', '/en/admin/users/data', null, ['Accept: application/json']);
        usersHttpExpect($json['status'] === 403, 'JSON status ' . $json['status']);
        $data = usersJson($json, 'student JSON');
        usersHttpExpect(($data['error']['code'] ?? '') === 'forbidden', 'student JSON error code');
        usersNoLeak($json['body'], 'student JSON');

        return '403 + JSON 403';
    });

    usersHttpCheck('Instructor is rejected from HTML and JSON', static function () use ($base, $instructorJar) {
        $page = usersHttp($base, $instructorJar, 'GET', '/ar/admin/users');
        usersHttpExpect($page['status'] === 403, 'page status ' . $page['status']);

        $json = usersHttp($base, $instructorJar, 'GET', '/ar/admin/users/data', null, ['Accept: application/json']);
        usersHttpExpect($json['status'] === 403, 'JSON status ' . $json['status']);
        $data = usersJson($json, 'instructor JSON');
        usersHttpExpect(($data['error']['code'] ?? '') === 'forbidden', 'instructor JSON error code');

        return '403 + JSON 403';
    });

    usersHttpCheck('Admin page renders the Arabic directory shell', static function () use ($base, $adminJar, $prefix) {
        $path = '/ar/admin/users?' . http_build_query(['q' => $prefix . 'page.']);
        $page = usersHttp($base, $adminJar, 'GET', $path);
        usersHttpExpect($page['status'] === 200, 'page status ' . $page['status']);
        usersHttpExpect(
            stripos((string) ($page['headers']['cache-control'] ?? ''), 'no-store') !== false
                && stripos((string) ($page['headers']['cache-control'] ?? ''), 'private') !== false,
            'page is cacheable'
        );

        $body = $page['body'];
        usersHttpExpect(strpos($body, 'lang="ar"') !== false && strpos($body, 'dir="rtl"') !== false, 'RTL markup missing');
        usersHttpExpect(strpos($body, 'id="admin-users"') !== false, 'directory root missing');
        usersHttpExpect(strpos($body, 'data-endpoint="') !== false && strpos($body, '/ar/admin/users/data"') !== false, 'JSON endpoint attribute missing');
        usersHttpExpect(strpos($body, 'assets/js/admin-users.js') !== false, 'directory script missing');
        usersHttpExpect(strpos($body, 'id="admin-users-q"') !== false, 'search field missing');
        usersHttpExpect(strpos($body, 'id="admin-users-role"') !== false, 'role filter missing');
        usersHttpExpect(strpos($body, 'id="admin-users-status"') !== false, 'status filter missing');
        usersHttpExpect(strpos($body, 'id="admin-users-row-template"') !== false, 'row template missing');
        usersHttpExpect(strpos($body, 'المستخدمون') !== false, 'Arabic title missing');
        usersHttpExpect(strpos($body, 'لوحة التحكم الكاملة') === false, 'stale phase copy is still visible');
        usersHttpExpect(strpos($body, 'content="noindex,nofollow"') !== false, 'admin page is indexable');
        usersHttpExpect(strpos($body, $prefix . 'page.user26@novavix.test') !== false, 'scoped page is missing newest rows');
        usersHttpExpect(preg_match('#\d{2}/\d{2}/\d{4}#', $body) === 1, 'dd/mm/yyyy date missing');

        return '200 + RTL shell';
    });

    usersHttpCheck('Admin JSON is structured, localized and minimal', static function () use ($base, $adminJar, $prefix) {
        $path = '/ar/admin/users/data?' . http_build_query(['q' => $prefix . 'filter.student.active']);
        $json = usersHttp($base, $adminJar, 'GET', $path, null, ['Accept: application/json']);
        usersHttpExpect($json['status'] === 200, 'status ' . $json['status']);
        usersHttpExpect(
            stripos((string) ($json['headers']['cache-control'] ?? ''), 'no-store') !== false,
            'Cache-Control is not no-store'
        );
        usersHttpExpect(
            stripos((string) ($json['headers']['cache-control'] ?? ''), 'private') !== false,
            'Cache-Control is not private'
        );

        $data = usersJson($json, 'admin JSON');
        usersHttpExpect(($data['ok'] ?? null) === true, 'ok flag');
        usersHttpExpect(is_array($data['data']['items'] ?? null) && count($data['data']['items']) === 1, 'item count');
        usersHttpExpect((int) ($data['data']['pagination']['total'] ?? -1) === 1, 'total');
        usersHttpExpect(($data['data']['query']['q'] ?? '') === $prefix . 'filter.student.active', 'query echo');

        $item = $data['data']['items'][0];
        $keys = array_keys($item);
        sort($keys);
        usersHttpExpect(
            $keys === ['email', 'id', 'initial', 'joined', 'last_login', 'name', 'role', 'status'],
            'unexpected item fields: ' . implode(',', $keys)
        );
        usersHttpExpect(($item['email'] ?? '') === $prefix . 'filter.student.active@novavix.test', 'item email');
        usersHttpExpect(($item['role'] ?? '') === 'طالب', 'role label is not Arabic');
        usersHttpExpect(($item['status']['value'] ?? '') === 'active', 'status value');
        usersHttpExpect(($item['status']['label'] ?? '') === 'نشط', 'status label is not Arabic');
        usersHttpExpect(($item['status']['tone'] ?? '') === 'ok', 'status tone');
        usersHttpExpect(preg_match('#^\d{2}/\d{2}/\d{4}$#', (string) ($item['joined'] ?? '')) === 1, 'joined date format');
        usersHttpExpect(
            preg_match('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$#', (string) ($item['last_login'] ?? '')) === 1
                || ($item['last_login'] ?? '') === 'لم يسجل الدخول',
            'last login format'
        );
        usersNoLeak($json['body'], 'admin JSON');

        return '200 + 8 whitelisted fields';
    });

    usersHttpCheck('Search is literal, trimmed and escapes LIKE metacharacters', static function () use ($base, $adminJar, $prefix) {
        $email = $prefix . 'filter.student.active@novavix.test';

        foreach (['  ' . $email . '  ', $email] as $term) {
            $path = '/ar/admin/users/data?' . http_build_query(['q' => $term]);
            $data = usersJson(usersHttp($base, $adminJar, 'GET', $path, null, ['Accept: application/json']), 'search JSON');
            usersHttpExpect((int) ($data['data']['pagination']['total'] ?? -1) === 1, 'trimmed search total');
        }

        // Scoped fixtures contain one literal underscore and no literal
        // percent, so wildcard expansion would change these counts.
        foreach ([
            $prefix . '%' => 0,
            $prefix . '_' => 1,
            $prefix . '%_%' => 0,
        ] as $term => $expected) {
            $path = '/ar/admin/users/data?' . http_build_query(['q' => $term]);
            $data = usersJson(usersHttp($base, $adminJar, 'GET', $path, null, ['Accept: application/json']), 'LIKE JSON');
            usersHttpExpect(
                (int) ($data['data']['pagination']['total'] ?? -1) === $expected,
                'LIKE meta ' . $term . ' expected ' . $expected
            );
        }

        return 'trim + 3 scoped metacharacters';
    });

    usersHttpCheck('Role and status filters combine without a reload contract', static function () use ($base, $adminJar, $prefix) {
        $q = $prefix . 'filter.';
        $cases = [
            ['role' => 'student', 'expected' => 2],
            ['role' => 'instructor', 'expected' => 1],
            ['status' => 'suspended', 'expected' => 1],
            ['role' => 'student', 'status' => 'active', 'expected' => 1],
            ['role' => 'student', 'status' => 'suspended', 'expected' => 1],
        ];

        foreach ($cases as $case) {
            $expected = $case['expected'];
            unset($case['expected']);
            $path = '/ar/admin/users/data?' . http_build_query(array_merge(['q' => $q], $case));
            $data = usersJson(usersHttp($base, $adminJar, 'GET', $path, null, ['Accept: application/json']), 'filter JSON');
            usersHttpExpect(
                (int) ($data['data']['pagination']['total'] ?? -1) === $expected,
                'filter ' . http_build_query($case) . ' expected ' . $expected
            );
        }

        return '5 combinations';
    });

    usersHttpCheck('Pagination pages 1/2 preserve search and clamp overflow', static function () use ($base, $adminJar, $prefix) {
        $q = $prefix . 'page.';
        $firstPath = '/ar/admin/users/data?' . http_build_query(['q' => $q, 'page' => 1]);
        $first = usersJson(usersHttp($base, $adminJar, 'GET', $firstPath, null, ['Accept: application/json']), 'page 1');

        usersHttpExpect((int) ($first['data']['pagination']['total'] ?? 0) === 26, 'total 26');
        usersHttpExpect((int) ($first['data']['pagination']['pages'] ?? 0) === 2, 'pages 2');
        usersHttpExpect((int) ($first['data']['pagination']['per_page'] ?? 0) === 25, 'per_page 25');
        usersHttpExpect(count($first['data']['items']) === 25, 'page 1 item count');
        usersHttpExpect(($first['data']['query']['q'] ?? '') === $q, 'page 1 lost q');

        $secondPath = '/ar/admin/users/data?' . http_build_query(['q' => $q, 'page' => 2]);
        $second = usersJson(usersHttp($base, $adminJar, 'GET', $secondPath, null, ['Accept: application/json']), 'page 2');

        usersHttpExpect(count($second['data']['items']) === 1, 'page 2 item count');
        usersHttpExpect((int) ($second['data']['pagination']['page'] ?? 0) === 2, 'page 2 number');
        usersHttpExpect(($second['data']['query']['q'] ?? '') === $q, 'page 2 lost q');

        $firstEmails = array_column($first['data']['items'], 'email');
        $secondEmails = array_column($second['data']['items'], 'email');
        usersHttpExpect(array_intersect($firstEmails, $secondEmails) === [], 'pages overlap');

        $overflowPath = '/ar/admin/users/data?' . http_build_query(['q' => $q, 'page' => 999]);
        $overflow = usersJson(usersHttp($base, $adminJar, 'GET', $overflowPath, null, ['Accept: application/json']), 'overflow');
        usersHttpExpect((int) ($overflow['data']['pagination']['page'] ?? 0) === 2, 'overflow page was not clamped');
        usersHttpExpect((int) ($overflow['data']['pagination']['total'] ?? 0) === 26, 'overflow total changed');

        return '25 + 1, no overlap, 999 -> 2';
    });

    usersHttpCheck('Invalid filters are validated server-side without leaks', static function () use ($base, $adminJar) {
        $emptyPaths = [
            '/ar/admin/users/data?status=deleted',
            '/ar/admin/users/data?role[]=admin',
            '/ar/admin/users/data?q[]=' . rawurlencode('<script>alert(1)</script>'),
            '/ar/admin/users/data?role=' . str_repeat('a', 51),
        ];

        foreach ($emptyPaths as $path) {
            $response = usersHttp($base, $adminJar, 'GET', $path, null, ['Accept: application/json']);
            usersHttpExpect($response['status'] === 200, $path . ' status ' . $response['status']);
            $data = usersJson($response, $path);
            usersHttpExpect(($data['ok'] ?? null) === true, $path . ' ok flag');
            usersHttpExpect((int) ($data['data']['pagination']['total'] ?? -1) === 0, $path . ' total');
            usersHttpExpect((int) ($data['data']['pagination']['page'] ?? 0) === 1, $path . ' page');
            usersNoLeak($response['body'], $path);
        }

        foreach (['/ar/admin/users/data?page[]=2', '/ar/admin/users/data?page=-1'] as $path) {
            $response = usersHttp($base, $adminJar, 'GET', $path, null, ['Accept: application/json']);
            usersHttpExpect($response['status'] === 200, $path . ' status ' . $response['status']);
            $data = usersJson($response, $path);
            usersHttpExpect((int) ($data['data']['pagination']['page'] ?? 0) === 1, $path . ' page fallback');
            usersHttpExpect((int) ($data['data']['pagination']['total'] ?? 0) > 0, $path . ' should fall back to page 1');
            usersNoLeak($response['body'], $path);
        }

        return '4 rejected + 2 page fallbacks';
    });

    usersHttpCheck('Stored HTML is escaped in the page and stays JSON in the API', static function () use ($base, $adminJar, $prefix) {
        $email = $prefix . 'xss@novavix.test';
        $pagePath = '/en/admin/users?' . http_build_query(['q' => $email]);
        $page = usersHttp($base, $adminJar, 'GET', $pagePath);

        usersHttpExpect($page['status'] === 200, 'page status ' . $page['status']);
        usersHttpExpect(strpos($page['body'], '<img src=x onerror=window.__xss=1>') === false, 'raw stored HTML reached the page');
        usersHttpExpect(strpos($page['body'], '&lt;img src=x onerror=window.__xss=1&gt;') !== false, 'escaped stored HTML missing');

        $jsonPath = '/en/admin/users/data?' . http_build_query(['q' => $email]);
        $json = usersHttp($base, $adminJar, 'GET', $jsonPath, null, ['Accept: application/json']);
        usersHttpExpect($json['status'] === 200, 'JSON status ' . $json['status']);
        $type = (string) ($json['headers']['content-type'] ?? '');
        usersHttpExpect(strpos($type, 'application/json') !== false && strpos($type, 'text/html') === false, 'JSON content type');
        $data = usersJson($json, 'XSS JSON');
        usersHttpExpect(count($data['data']['items']) === 1, 'XSS row missing');
        usersHttpExpect(
            strpos((string) ($data['data']['items'][0]['name'] ?? ''), '<img src=x onerror=window.__xss=1>') !== false,
            'JSON did not return the stored name'
        );

        return 'escaped HTML + JSON-only';
    });

    usersHttpCheck('Removing admin.access blocks both endpoints while users.view remains', static function () use (
        $base,
        $adminJar,
        $adminRoleId,
        $viewPermissionId,
        $accessPermissionId
    ) {
        global $removedPermissions;

        DB::execute(
            'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $accessPermissionId]
        );
        $removedPermissions[$accessPermissionId] = true;

        try {
            usersHttpExpect(
                DB::fetch(
                    'SELECT 1 FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
                    [$adminRoleId, $viewPermissionId]
                ) !== null,
                'users.view was removed with admin.access'
            );

            $page = usersHttp($base, $adminJar, 'GET', '/en/admin/users');
            usersHttpExpect($page['status'] === 403, 'page status ' . $page['status']);

            $json = usersHttp($base, $adminJar, 'GET', '/en/admin/users/data', null, ['Accept: application/json']);
            usersHttpExpect($json['status'] === 403, 'JSON status ' . $json['status']);
            usersHttpExpect(
                stripos((string) ($json['headers']['cache-control'] ?? ''), 'no-store') !== false
                    && stripos((string) ($json['headers']['cache-control'] ?? ''), 'private') !== false,
                'accessless JSON is cacheable'
            );
            $data = usersJson($json, 'accessless JSON');
            usersHttpExpect(($data['error']['code'] ?? '') === 'forbidden', 'accessless JSON error code');
            usersNoLeak($json['body'], 'accessless JSON');
        } finally {
            DB::execute(
                'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
                [$adminRoleId, $accessPermissionId]
            );
            unset($removedPermissions[$accessPermissionId]);
        }

        $again = usersHttp($base, $adminJar, 'GET', '/en/admin/users/data', null, ['Accept: application/json']);
        usersHttpExpect($again['status'] === 200, 'restored JSON status ' . $again['status']);

        return '403 -> restore -> 200';
    });

    usersHttpCheck('Removing users.view blocks both endpoints while admin.access remains', static function () use (
        $base,
        $adminJar,
        $adminRoleId,
        $viewPermissionId,
        $accessPermissionId
    ) {
        global $removedPermissions;

        DB::execute(
            'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $viewPermissionId]
        );
        $removedPermissions[$viewPermissionId] = true;

        try {
            usersHttpExpect(
                DB::fetch(
                    'SELECT 1 FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
                    [$adminRoleId, $accessPermissionId]
                ) !== null,
                'admin.access was removed with users.view'
            );

            $page = usersHttp($base, $adminJar, 'GET', '/en/admin/users');
            usersHttpExpect($page['status'] === 403, 'page status ' . $page['status']);

            $json = usersHttp($base, $adminJar, 'GET', '/en/admin/users/data', null, ['Accept: application/json']);
            usersHttpExpect($json['status'] === 403, 'JSON status ' . $json['status']);
            usersHttpExpect(
                stripos((string) ($json['headers']['cache-control'] ?? ''), 'no-store') !== false
                    && stripos((string) ($json['headers']['cache-control'] ?? ''), 'private') !== false,
                'viewless JSON is cacheable'
            );
            $data = usersJson($json, 'viewless JSON');
            usersHttpExpect(($data['error']['code'] ?? '') === 'forbidden', 'viewless JSON error code');
            usersNoLeak($json['body'], 'viewless JSON');
        } finally {
            DB::execute(
                'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
                [$adminRoleId, $viewPermissionId]
            );
            unset($removedPermissions[$viewPermissionId]);
        }

        $again = usersHttp($base, $adminJar, 'GET', '/en/admin/users/data', null, ['Accept: application/json']);
        usersHttpExpect($again['status'] === 200, 'restored JSON status ' . $again['status']);

        return '403 -> restore -> 200';
    });
} finally {
    if ($adminRoleId > 0) {
        foreach (array_keys($removedPermissions) as $permissionId) {
            DB::execute(
                'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
                [$adminRoleId, (int) $permissionId]
            );
        }
    }

    usersCleanup($prefix, $jars);
}

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 3 / Step 2.3 user directory HTTP tests' . PHP_EOL;
echo str_repeat('-', 72) . PHP_EOL;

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

echo str_repeat('-', 72) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
