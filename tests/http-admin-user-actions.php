<?php

declare(strict_types=1);

/**
 * Phase 3 — Step 2.4.2 (Step 1): administrative user writes over real HTTP.
 * Run: php tests/http-admin-user-actions.php
 *
 * Serves only the isolated *_test database. Every fixture shares a unique
 * phase3.http.actions.* prefix, all assertions are scoped to it, and fixtures,
 * audit rows, permission changes and temporary triggers are restored in a
 * finally block. The production database is never opened: the test bootstrap
 * refuses any non-*_test database and tests/server.php always selects
 * config/config.test.php.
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

final class ActionsSkip extends RuntimeException
{
}

/** @var array<int, array{name: string, ok: bool, skip: bool, detail: string}> */
$results = [];
/** @var array<int, string> */
$allBodies = [];
/** @var array<int, string> */
$jars = [];

$suffix   = bin2hex(random_bytes(6));
$prefix   = 'phase3.http.actions.' . $suffix . '.';
$password = 'HttpActions12345';

function actionsCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = [
            'name'   => $name,
            'ok'     => true,
            'skip'   => false,
            'detail' => is_string($detail) ? $detail : '',
        ];
    } catch (ActionsSkip $skip) {
        $results[] = [
            'name'   => $name,
            'ok'     => true,
            'skip'   => true,
            'detail' => $skip->getMessage(),
        ];
    } catch (Throwable $exception) {
        $results[] = [
            'name'   => $name,
            'ok'     => false,
            'skip'   => false,
            'detail' => $exception->getMessage(),
        ];
    }
}

function actionsExpect(bool $condition, string $message): void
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
function actionsHttp(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    array $headers = ['Accept: application/json']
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

function actionsToken(string $body): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) !== 1) {
        throw new RuntimeException('CSRF token not found in page');
    }

    return $match[1];
}

function actionsLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);

    $form = actionsHttp($base, $jar, 'GET', '/en/login', null, ['Accept: text/html']);
    actionsExpect($form['status'] === 200, 'login page ' . $form['status']);

    $login = actionsHttp($base, $jar, 'POST', '/en/login', [
        '_token'   => actionsToken($form['body']),
        'email'    => $email,
        'password' => $password,
    ], ['Accept: text/html']);

    actionsExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

/**
 * @return array<string, mixed>
 */
function actionsJson(array $response, string $label): array
{
    global $allBodies;

    $allBodies[] = $response['body'];
    $type = actionsHeader($response, 'content-type');

    actionsExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);
    actionsExpect(stripos($type, 'text/html') === false, $label . ' leaked an HTML content type');

    $data = json_decode($response['body'], true);
    actionsExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function actionsHeader(array $response, string $name): string
{
    $values = $response['headers'][$name] ?? [];

    return implode(' | ', array_map('strval', (array) $values));
}

/**
 * Every JSON write response, success or failure, must be uncacheable and
 * hidden from crawlers.
 */
function actionsExpectPrivate(array $response, string $label): void
{
    $cache = strtolower(actionsHeader($response, 'cache-control'));
    actionsExpect(
        strpos($cache, 'no-store') !== false && strpos($cache, 'private') !== false,
        $label . ' is cacheable: ' . $cache
    );

    $robots = strtolower(actionsHeader($response, 'x-robots-tag'));
    actionsExpect(
        strpos($robots, 'noindex') !== false && strpos($robots, 'nofollow') !== false,
        $label . ' is missing the noindex header: ' . $robots
    );
}

function actionsNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version', 'role_id', 'updated_at', 'Xdebug', 'phase3 http actions audit failure'] as $needle) {
        actionsExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

/**
 * @param array<string, mixed> $user
 */
function actionsExpectUserShape(array $user, string $label): void
{
    $allowed = ['id', 'name', 'first_name', 'last_name', 'initial', 'email', 'phone', 'bio', 'role', 'role_name', 'manageable', 'status', 'last_login', 'joined', 'title'];
    $keys    = array_keys($user);
    sort($keys);
    sort($allowed);
    actionsExpect($keys === $allowed, $label . ' unexpected user keys: ' . implode(',', $keys));

    $status = (array) ($user['status'] ?? []);
    $statusKeys = array_keys($status);
    sort($statusKeys);
    actionsExpect($statusKeys === ['label', 'tone', 'value'], $label . ' unexpected status keys');

    foreach (['role_id', 'session_version', 'updated_at', 'password_hash'] as $key) {
        actionsExpect(!array_key_exists($key, $user), $label . ' returned forbidden field ' . $key);
    }
}

/**
 * @return array<string, string>
 */
function actionsSnapshot(int $userId): array
{
    $row = DB::fetch(
        'SELECT first_name, last_name, email, phone, bio, status, role_id, session_version
         FROM nv_users
         WHERE id = ?',
        [$userId]
    );

    if ($row === null) {
        throw new RuntimeException('fixture user ' . $userId . ' is missing');
    }

    return array_map('strval', array_map(static fn ($value) => $value ?? '', $row));
}

function actionsAuditCount(int $targetId): int
{
    return (int) DB::scalar(
        "SELECT COUNT(*) FROM nv_activity_log WHERE target_type = 'user' AND target_id = ?",
        [$targetId]
    );
}

/**
 * @return array<string, mixed>|null
 */
function actionsLastAudit(int $targetId): ?array
{
    return DB::fetch(
        "SELECT id, actor_user_id, action, target_id, metadata
         FROM nv_activity_log
         WHERE target_type = 'user' AND target_id = ?
         ORDER BY id DESC
         LIMIT 1",
        [$targetId]
    );
}

function actionsJar(string $prefix, string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/' . $prefix . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

/**
 * @param array<int, int> $userIds
 */
function actionsCleanup(string $prefix, array $jars, array $userIds): void
{
    // Remove this run's audit rows before the users they point at, so the
    // fixture delete never trips the actor foreign key.
    if ($userIds !== []) {
        $placeholders = implode(', ', array_fill(0, count($userIds), '?'));
        DB::execute(
            'DELETE FROM nv_activity_log
             WHERE target_id IN (' . $placeholders . ')
                OR actor_user_id IN (' . $placeholders . ')',
            array_merge($userIds, $userIds)
        );
    }

    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', [$prefix . '%']);
    DB::execute('DELETE FROM nv_login_attempts WHERE email LIKE ?', [$prefix . '%']);
    DB::execute('DELETE FROM nv_rate_limits WHERE identifier LIKE ?', [$prefix . '%']);

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

/**
 * The audit rollback test needs CREATE TRIGGER. Prove the privilege before
 * creating anything, so an environment without it produces one explicit skip
 * instead of a half-run or a misleading pass.
 */
function actionsCanCreateTrigger(): bool
{
    static $allowed = null;

    if ($allowed !== null) {
        return $allowed;
    }

    try {
        $grants = DB::connection()->query('SHOW GRANTS')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $exception) {
        return $allowed = false;
    }

    foreach ($grants as $grant) {
        $line = strtoupper(implode(' ', array_map('strval', array_values($grant))));

        if (str_contains($line, 'ALL PRIVILEGES')
            || preg_match('/\bTRIGGER\b/', $line) === 1
        ) {
            return $allowed = true;
        }
    }

    return $allowed = false;
}

// ---------------------------------------------------------------- Fixtures

$adminRoleId        = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['admin']);
$superRoleId        = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['super_admin']);
$studentRoleId      = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['student']);
$instructorRoleId   = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['instructor']);
$accessPermissionId = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', ['admin.access']);
$viewPermissionId   = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', ['users.view']);
$managePermissionId = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', ['users.manage']);

$restorePermission = static function (int $permissionId) use ($adminRoleId): void {
    if ($adminRoleId > 0 && $permissionId > 0) {
        DB::execute(
            'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
            [$adminRoleId, $permissionId]
        );
    }
};

/** @var array<string, int> $ids */
$ids = [];
$adminJar = $studentJar = $instructorJar = $guestJar = '';
$adminToken = '';

try {
    actionsExpect(
        $adminRoleId > 0 && $superRoleId > 0 && $studentRoleId > 0 && $instructorRoleId > 0,
        'system roles are missing'
    );
    actionsExpect(
        $accessPermissionId > 0 && $viewPermissionId > 0 && $managePermissionId > 0,
        'administrative permissions are missing'
    );
    actionsExpect(
        DB::fetch(
            'SELECT 1 FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $managePermissionId]
        ) !== null,
        'admin role does not start with users.manage'
    );

    $created = static function (string $role, string $first, string $last, string $email) use ($password): int {
        $result = Auth::createUser([
            'first_name'            => $first,
            'last_name'             => $last,
            'email'                 => $email,
            'password'              => $password,
            'password_confirmation' => $password,
        ], $role);

        actionsExpect(($result['ok'] ?? false) === true, 'could not create ' . $role . ' ' . $email);

        return (int) $result['id'];
    };

    $hash = password_hash($password, PASSWORD_DEFAULT);
    actionsExpect(is_string($hash) && $hash !== '', 'could not create a fixture hash');

    $insert = static function (
        string $first,
        string $last,
        string $email,
        int $roleId,
        string $status = 'active',
        ?string $phone = null,
        ?string $bio = null
    ) use ($hash): int {
        DB::execute(
            'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, phone, bio, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$roleId, $first, $last, $email, $hash, $phone, $bio, $status]
        );

        return (int) DB::lastInsertId();
    };

    $adminEmail      = $prefix . 'admin@novavix.test';
    $studentEmail    = $prefix . 'student@novavix.test';
    $instructorEmail = $prefix . 'instructor@novavix.test';

    $ids['adminActor']      = $created('admin', 'Actions', 'Admin', $adminEmail);
    $ids['studentActor']    = $created('student', 'Actions', 'Student', $studentEmail);
    $ids['instructorActor'] = $created('instructor', 'Actions', 'Instructor', $instructorEmail);

    $ids['peerAdmin']     = $insert('Peer', 'Admin', $prefix . 'peer@novavix.test', $adminRoleId);
    $ids['superTarget']   = $insert('Super', 'Target', $prefix . 'super@novavix.test', $superRoleId);
    $ids['profileTarget'] = $insert('Profile', 'Target', $prefix . 'profile@novavix.test', $studentRoleId, 'active', '+201000000001', 'Initial bio');
    $ids['partialTarget'] = $insert('Partial', 'Target', $prefix . 'partial@novavix.test', $studentRoleId, 'active', '+201000000099', 'Original bio');
    $ids['roleTarget']    = $insert('Role', 'Target', $prefix . 'role@novavix.test', $studentRoleId);
    $ids['statusTarget']  = $insert('Status', 'Target', $prefix . 'status@novavix.test', $studentRoleId);
    $ids['noopTarget']    = $insert('Noop', 'Target', $prefix . 'noop@novavix.test', $instructorRoleId);
    $ids['validationTarget'] = $insert('Validation', 'Target', $prefix . 'validation@novavix.test', $studentRoleId);
    $ids['injectionTarget']  = $insert('Injection', 'Target', $prefix . 'injection@novavix.test', $studentRoleId);
    $ids['rollbackProfile']  = $insert('Rollback', 'Profile', $prefix . 'rollback-profile@novavix.test', $studentRoleId);
    $ids['rollbackRole']     = $insert('Rollback', 'Role', $prefix . 'rollback-role@novavix.test', $studentRoleId);
    $ids['rollbackStatus']   = $insert('Rollback', 'Status', $prefix . 'rollback-status@novavix.test', $studentRoleId);
    $ids['invalidStateTarget'] = $insert('Invalid', 'State', $prefix . 'invalid-state@novavix.test', $studentRoleId, 'pending');

    $guestJar      = actionsJar($prefix, 'guest');
    $studentJar    = actionsJar($prefix, 'student');
    $instructorJar = actionsJar($prefix, 'instructor');
    $adminJar      = actionsJar($prefix, 'admin');

    actionsLogin($base, $studentJar, $studentEmail, $password);
    actionsLogin($base, $instructorJar, $instructorEmail, $password);
    actionsLogin($base, $adminJar, $adminEmail, $password);

    $account = actionsHttp($base, $adminJar, 'GET', '/en/account', null, ['Accept: text/html']);
    actionsExpect($account['status'] === 200, 'account page ' . $account['status']);
    $adminToken = actionsToken($account['body']);

    $post = static function (string $path, array $data, bool $withToken = true) use (
        $base,
        $adminJar,
        $adminToken
    ): array {
        if ($withToken) {
            $data = array_merge(['_token' => $adminToken], $data);
        }

        return actionsHttp($base, $adminJar, 'POST', $path, $data);
    };

    $profilePath = static fn (int $id): string => '/en/admin/users/' . $id . '/profile';
    $rolePath    = static fn (int $id): string => '/en/admin/users/' . $id . '/role';
    $statusPath  = static fn (int $id): string => '/en/admin/users/' . $id . '/status';

    $fullProfile = static function (int $id): array {
        $row = DB::fetch('SELECT first_name, last_name, phone, bio FROM nv_users WHERE id = ?', [$id]);
        actionsExpect($row !== null, 'missing profile fixture ' . $id);

        return [
            'first_name' => (string) ($row['first_name'] ?? ''),
            'last_name'  => (string) ($row['last_name'] ?? ''),
            'phone'      => (string) ($row['phone'] ?? ''),
            'bio'        => (string) ($row['bio'] ?? ''),
        ];
    };

    // ------------------------------------------------------------ Checks

    actionsCheck('The test process is bound to the isolated *_test database', static function (): string {
        $name = (string) DB::databaseName();

        actionsExpect(str_ends_with($name, '_test'), 'not a test database: ' . $name);
        actionsExpect((string) Config::get('app.env') === 'testing', 'app.env is not testing');
        actionsExpect($name === (string) Config::get('db.name'), 'database name mismatch');

        return $name;
    });

    actionsCheck('Guest POST is rejected with JSON 401 and no fixture change', static function () use (
        $base,
        $guestJar,
        $ids,
        $profilePath,
        $rolePath,
        $statusPath
    ): string {
        $before = actionsSnapshot($ids['profileTarget']);
        $audit  = actionsAuditCount($ids['profileTarget']);

        $attempts = [
            [$profilePath($ids['profileTarget']), ['first_name' => 'Guest', 'last_name' => 'Guest', 'phone' => '', 'bio' => '']],
            [$rolePath($ids['profileTarget']), ['role' => 'instructor']],
            [$statusPath($ids['profileTarget']), ['status' => 'suspended']],
        ];

        foreach ($attempts as [$path, $data]) {
            $response = actionsHttp($base, $guestJar, 'POST', $path, $data);
            actionsExpect($response['status'] === 401, $path . ' status ' . $response['status']);
            actionsExpect(actionsHeader($response, 'location') === '', $path . ' redirected');
            actionsExpectPrivate($response, $path . ' guest');
            $json = actionsJson($response, $path . ' guest');
            actionsExpect(($json['ok'] ?? null) === false, $path . ' ok flag');
            actionsExpect(($json['error']['code'] ?? '') === 'unauthenticated', $path . ' error code');
            actionsExpect(trim((string) ($json['error']['message'] ?? '')) !== '', $path . ' error message');
            actionsNoLeak($response['body'], $path . ' guest');
        }

        // A browser-style Accept header must not turn the denial into an HTML
        // redirect: the write gate always answers JSON.
        $html = actionsHttp(
            $base,
            $guestJar,
            'POST',
            $profilePath($ids['profileTarget']),
            ['first_name' => 'Guest', 'last_name' => 'Guest', 'phone' => '', 'bio' => ''],
            ['Accept: text/html']
        );
        actionsExpect($html['status'] === 401, 'HTML-accept guest status ' . $html['status']);
        actionsExpect(actionsHeader($html, 'location') === '', 'HTML-accept guest redirected');
        $htmlJson = actionsJson($html, 'HTML-accept guest');
        actionsExpect(($htmlJson['error']['code'] ?? '') === 'unauthenticated', 'HTML-accept guest error code');

        actionsExpect(actionsSnapshot($ids['profileTarget']) === $before, 'guest request changed the target');
        actionsExpect(actionsAuditCount($ids['profileTarget']) === $audit, 'guest request wrote an audit row');

        return '3 endpoints + HTML Accept';
    });

    actionsCheck('Student and instructor actors are rejected with JSON 403', static function () use (
        $base,
        $studentJar,
        $instructorJar,
        $ids,
        $profilePath
    ): string {
        foreach ([['student', $studentJar], ['instructor', $instructorJar]] as [$label, $jar]) {
            $response = actionsHttp($base, $jar, 'POST', $profilePath($ids['profileTarget']), [
                'first_name' => 'Denied',
                'last_name'  => 'Actor',
                'phone'      => '',
                'bio'        => '',
            ]);

            actionsExpect($response['status'] === 403, $label . ' status ' . $response['status']);
            actionsExpectPrivate($response, $label . ' write');
            $json = actionsJson($response, $label . ' write');
            actionsExpect(($json['error']['code'] ?? '') === 'forbidden', $label . ' error code');
            actionsNoLeak($response['body'], $label . ' write');
        }

        return 'student + instructor';
    });

    actionsCheck('Removing users.manage denies the write until it is restored', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $ids,
        $profilePath,
        $adminRoleId,
        $managePermissionId,
        $restorePermission,
        $post,
        $fullProfile
    ): string {
        $before = actionsSnapshot($ids['profileTarget']);

        DB::execute(
            'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $managePermissionId]
        );

        try {
            $denied = actionsHttp($base, $adminJar, 'POST', $profilePath($ids['profileTarget']), [
                '_token'     => $adminToken,
                'first_name' => 'Denied',
                'last_name'  => 'Manage',
                'phone'      => '',
                'bio'        => '',
            ]);

            actionsExpect($denied['status'] === 403, 'denied status ' . $denied['status']);
            actionsExpectPrivate($denied, 'denied manage write');
            $json = actionsJson($denied, 'denied manage write');
            actionsExpect(($json['error']['code'] ?? '') === 'forbidden', 'denied manage error code');
            actionsExpect(actionsSnapshot($ids['profileTarget']) === $before, 'denied write changed the target');
        } finally {
            $restorePermission($managePermissionId);
        }

        $restored = $post($profilePath($ids['profileTarget']), $fullProfile($ids['profileTarget']));
        actionsExpect($restored['status'] === 200, 'restored write status ' . $restored['status']);
        $json = actionsJson($restored, 'restored no-op');
        actionsExpect(($json['data']['changed'] ?? null) === false, 'restored no-op changed flag');

        return '403 while removed, 200 after restore';
    });

    actionsCheck('GET on a write path is a 404 and performs no write', static function () use (
        $base,
        $adminJar,
        $ids,
        $profilePath,
        $rolePath,
        $statusPath
    ): string {
        $snapshot = actionsSnapshot($ids['profileTarget']);
        $audit    = actionsAuditCount($ids['profileTarget']);

        foreach ([$profilePath($ids['profileTarget']), $rolePath($ids['profileTarget']), $statusPath($ids['profileTarget'])] as $path) {
            $response = actionsHttp($base, $adminJar, 'GET', $path);
            actionsExpect($response['status'] === 404, $path . ' GET status ' . $response['status']);
            actionsExpect(
                stripos(actionsHeader($response, 'content-type'), 'application/json') === false,
                $path . ' GET unexpectedly returned JSON'
            );
        }

        actionsExpect(actionsSnapshot($ids['profileTarget']) === $snapshot, 'GET changed the target');
        actionsExpect(actionsAuditCount($ids['profileTarget']) === $audit, 'GET wrote an audit row');

        return '3 paths';
    });

    actionsCheck('Missing and wrong CSRF tokens are rejected with JSON 419', static function () use (
        $base,
        $adminJar,
        $ids,
        $profilePath,
        $fullProfile,
        $post
    ): string {
        $target   = $ids['noopTarget'];
        $before   = actionsSnapshot($target);
        $audit    = actionsAuditCount($target);
        $payload  = array_merge($fullProfile($target), ['first_name' => 'CsrfAttempt']);

        $missing = $post($profilePath($target), $payload, false);
        actionsExpect($missing['status'] === 419, 'missing token status ' . $missing['status']);
        actionsExpectPrivate($missing, 'missing token');
        $json = actionsJson($missing, 'missing token');
        actionsExpect(($json['ok'] ?? null) === false, 'missing token ok flag');
        actionsExpect(($json['error']['code'] ?? '') === 'csrf', 'missing token error code');
        actionsNoLeak($missing['body'], 'missing token');

        $wrong = actionsHttp($base, $adminJar, 'POST', $profilePath($target), array_merge(
            ['_token' => str_repeat('0', 64)],
            $payload
        ));
        actionsExpect($wrong['status'] === 419, 'wrong token status ' . $wrong['status']);
        actionsExpectPrivate($wrong, 'wrong token');
        $json = actionsJson($wrong, 'wrong token');
        actionsExpect(($json['error']['code'] ?? '') === 'csrf', 'wrong token error code');
        actionsNoLeak($wrong['body'], 'wrong token');

        // Even a browser-form Accept header gets JSON, never the HTML 419 page.
        $html = actionsHttp($base, $adminJar, 'POST', $profilePath($target), $payload, ['Accept: text/html']);
        actionsExpect($html['status'] === 419, 'HTML-accept 419 status ' . $html['status']);
        actionsExpect(actionsHeader($html, 'location') === '', 'HTML-accept 419 redirected');
        $htmlJson = actionsJson($html, 'HTML-accept 419');
        actionsExpect(($htmlJson['error']['code'] ?? '') === 'csrf', 'HTML-accept 419 error code');

        actionsExpect(actionsSnapshot($target) === $before, 'CSRF failure changed the target');
        actionsExpect(actionsAuditCount($target) === $audit, 'CSRF failure wrote an audit row');

        return 'missing + wrong + HTML Accept';
    });

    actionsCheck('The X-CSRF-Token header is accepted instead of the form field', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $ids,
        $profilePath,
        $fullProfile
    ): string {
        $target = $ids['noopTarget'];
        $before = actionsSnapshot($target);

        $response = actionsHttp(
            $base,
            $adminJar,
            'POST',
            $profilePath($target),
            $fullProfile($target),
            ['Accept: application/json', 'X-CSRF-Token: ' . $adminToken]
        );

        actionsExpect($response['status'] === 200, 'status ' . $response['status']);
        $json = actionsJson($response, 'header token');
        actionsExpect(($json['data']['changed'] ?? null) === false, 'changed flag');
        actionsExpect(actionsSnapshot($target) === $before, 'header no-op changed the target');

        return 'header accepted';
    });

    actionsCheck('Invalid and unknown targets return 404 without side effects', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $ids,
        $profilePath,
        $rolePath,
        $statusPath
    ): string {
        $targetSnapshots = [];
        foreach ($ids as $id) {
            $targetSnapshots[$id] = actionsSnapshot($id);
        }

        $profile = ['first_name' => 'Target', 'last_name' => 'Check', 'phone' => '', 'bio' => ''];
        $paths   = [
            '/en/admin/users/abc/profile',
            '/en/admin/users/0/profile',
            '/en/admin/users/00/profile',
            '/en/admin/users/01/profile',
            '/en/admin/users/-1/profile',
            '/en/admin/users/1.5/profile',
            '/en/admin/users/99999999999999/profile',
            '/en/admin/users/999999/profile',
        ];

        foreach ($paths as $path) {
            $response = actionsHttp($base, $adminJar, 'POST', $path, array_merge(['_token' => $adminToken], $profile));
            actionsExpect($response['status'] === 404, $path . ' status ' . $response['status']);
            actionsExpectPrivate($response, $path);
            $json = actionsJson($response, $path);
            actionsExpect(($json['error']['code'] ?? '') === 'not_found', $path . ' error code');
            actionsNoLeak($response['body'], $path);
        }

        foreach ([
            [$rolePath(999999), ['role' => 'instructor']],
            [$statusPath(999999), ['status' => 'suspended']],
        ] as [$path, $data]) {
            $response = actionsHttp($base, $adminJar, 'POST', $path, array_merge(['_token' => $adminToken], $data));
            actionsExpect($response['status'] === 404, $path . ' status ' . $response['status']);
            $json = actionsJson($response, $path);
            actionsExpect(($json['error']['code'] ?? '') === 'not_found', $path . ' error code');
        }

        foreach ($ids as $id) {
            actionsExpect(actionsSnapshot($id) === $targetSnapshots[$id], 'invalid target request changed user ' . $id);
        }

        return count($paths) . ' profile paths + role/status';
    });

    actionsCheck('Profile validation failures return 422 fields and never audit', static function () use (
        $post,
        $ids,
        $profilePath,
        $fullProfile
    ): string {
        $target   = $ids['validationTarget'];
        $snapshot = actionsSnapshot($target);
        $base     = $fullProfile($target);

        $cases = [
            ['bad name', array_merge($base, ['first_name' => 'A']), 'first_name'],
            ['bad phone', array_merge($base, ['phone' => 'not-a-phone']), 'phone'],
            ['long bio', array_merge($base, ['bio' => str_repeat('x', 501)]), 'bio'],
            ['array field', array_merge($base, ['first_name' => ['Array']]), 'first_name'],
        ];

        foreach ($cases as [$label, $data, $field]) {
            $response = $post($profilePath($target), $data);
            actionsExpect($response['status'] === 422, $label . ' status ' . $response['status']);
            actionsExpectPrivate($response, $label);
            $json = actionsJson($response, $label);
            actionsExpect(($json['error']['code'] ?? '') === 'validation', $label . ' error code');
            actionsExpect(
                isset($json['error']['fields'][$field]) && trim((string) $json['error']['fields'][$field]) !== '',
                $label . ' field message missing'
            );
            actionsNoLeak($response['body'], $label);
        }

        actionsExpect(actionsSnapshot($target) === $snapshot, 'validation changed the target');
        actionsExpect(actionsAuditCount($target) === 0, 'validation wrote an audit row');

        return '4 invalid profiles';
    });

    actionsCheck('Profile HTTP payload requires all four keys and preserves omitted data', static function () use (
        $post,
        $ids,
        $profilePath,
        $fullProfile
    ): string {
        $target  = $ids['partialTarget'];
        $original = actionsSnapshot($target);
        $version = (int) $original['session_version'];
        $audit   = actionsAuditCount($target);

        $complete = array_merge($fullProfile($target), [
            'first_name' => 'PartialComplete',
            'phone'      => '+201000000098',
        ]);

        $response = $post($profilePath($target), $complete);
        actionsExpect($response['status'] === 200, 'complete status ' . $response['status']);
        actionsExpectPrivate($response, 'complete profile');
        $json = actionsJson($response, 'complete profile');
        actionsExpect(($json['data']['changed'] ?? null) === true, 'complete changed flag');
        actionsExpectUserShape((array) ($json['data']['user'] ?? []), 'complete profile');
        actionsNoLeak($response['body'], 'complete profile');

        $afterComplete = actionsSnapshot($target);
        actionsExpect($afterComplete['first_name'] === 'PartialComplete', 'complete first name');
        actionsExpect($afterComplete['phone'] === '+201000000098', 'complete phone');
        actionsExpect($afterComplete['bio'] === 'Original bio', 'complete bio');
        actionsExpect((int) $afterComplete['session_version'] === $version, 'complete bumped the session version');
        actionsExpect(actionsAuditCount($target) === $audit + 1, 'complete audit count');

        $auditAfterComplete = actionsAuditCount($target);

        $rejects = [
            ['first_name only', ['first_name' => 'Solo'], ['last_name', 'phone', 'bio']],
            ['missing last_name', [
                'first_name' => 'NoLast',
                'phone'      => $afterComplete['phone'],
                'bio'        => $afterComplete['bio'],
            ], ['last_name']],
            ['missing phone', [
                'first_name' => 'NoPhone',
                'last_name'  => $afterComplete['last_name'],
                'bio'        => $afterComplete['bio'],
            ], ['phone']],
            ['missing bio', [
                'first_name' => 'NoBio',
                'last_name'  => $afterComplete['last_name'],
                'phone'      => $afterComplete['phone'],
            ], ['bio']],
        ];

        foreach ($rejects as [$label, $data, $missingFields]) {
            $response = $post($profilePath($target), $data);
            actionsExpect($response['status'] === 422, $label . ' status ' . $response['status']);
            actionsExpectPrivate($response, $label);
            $json = actionsJson($response, $label);
            actionsExpect(($json['error']['code'] ?? '') === 'validation', $label . ' error code');

            $fields = (array) ($json['error']['fields'] ?? []);
            foreach ($missingFields as $field) {
                actionsExpect(
                    isset($fields[$field]) && trim((string) $fields[$field]) !== '',
                    $label . ' missing field message for ' . $field
                );
            }

            actionsExpect(actionsSnapshot($target) === $afterComplete, $label . ' changed the target');
            actionsExpect(actionsAuditCount($target) === $auditAfterComplete, $label . ' wrote an audit row');
            actionsNoLeak($response['body'], $label);
        }

        $empty = array_merge($fullProfile($target), ['phone' => '', 'bio' => '']);
        $response = $post($profilePath($target), $empty);
        actionsExpect($response['status'] === 200, 'explicit empty status ' . $response['status']);
        $json = actionsJson($response, 'explicit empty profile');
        actionsExpect(($json['data']['changed'] ?? null) === true, 'explicit empty changed flag');

        $afterEmpty = actionsSnapshot($target);
        actionsExpect($afterEmpty['phone'] === '', 'explicit empty phone was not stored');
        actionsExpect($afterEmpty['bio'] === '', 'explicit empty bio was not stored');
        actionsExpect((int) $afterEmpty['session_version'] === $version, 'explicit empty bumped the session version');
        actionsExpect(actionsAuditCount($target) === $auditAfterComplete + 1, 'explicit empty audit count');

        return 'complete + 4 rejected payloads + explicit empty';
    });

    actionsCheck('Forbidden and unknown roles return 422 without side effects', static function () use (
        $post,
        $ids,
        $rolePath
    ): string {
        $target   = $ids['validationTarget'];
        $snapshot = actionsSnapshot($target);
        $before   = actionsAuditCount($target);

        foreach ([
            ['super_admin', ['role' => 'super_admin']],
            ['equal role', ['role' => 'admin']],
            ['unknown role', ['role' => 'ghost_role']],
            ['array role', ['role' => ['instructor']]],
        ] as [$label, $data]) {
            $response = $post($rolePath($target), $data);
            actionsExpect($response['status'] === 422, $label . ' status ' . $response['status']);
            actionsExpectPrivate($response, $label);
            $json = actionsJson($response, $label);
            actionsExpect(($json['error']['code'] ?? '') === 'invalid_role', $label . ' error code');
            actionsNoLeak($response['body'], $label);
        }

        actionsExpect(actionsSnapshot($target) === $snapshot, 'invalid role changed the target');
        actionsExpect(actionsAuditCount($target) === $before, 'invalid role wrote an audit row');

        return '4 invalid roles';
    });

    actionsCheck('Invalid statuses return 422 without side effects', static function () use (
        $post,
        $ids,
        $statusPath
    ): string {
        $target   = $ids['validationTarget'];
        $snapshot = actionsSnapshot($target);
        $before   = actionsAuditCount($target);

        foreach ([
            ['unknown', ['status' => 'pending']],
            ['empty', ['status' => '']],
            ['array', ['status' => ['active']]],
        ] as [$label, $data]) {
            $response = $post($statusPath($target), $data);
            actionsExpect($response['status'] === 422, $label . ' status ' . $response['status']);
            actionsExpectPrivate($response, $label);
            $json = actionsJson($response, $label);
            actionsExpect(($json['error']['code'] ?? '') === 'validation', $label . ' error code');
            actionsNoLeak($response['body'], $label);
        }

        actionsExpect(actionsSnapshot($target) === $snapshot, 'invalid status changed the target');
        actionsExpect(actionsAuditCount($target) === $before, 'invalid status wrote an audit row');

        return '3 invalid statuses';
    });

    actionsCheck('A target in an unknown state returns 409 invalid_state', static function () use (
        $post,
        $ids,
        $statusPath
    ): string {
        $target   = $ids['invalidStateTarget'];
        $before   = actionsSnapshot($target);

        actionsExpect($before['status'] === 'pending', 'fixture status is not pending');

        foreach (['active', 'suspended'] as $status) {
            $response = $post($statusPath($target), ['status' => $status]);
            actionsExpect($response['status'] === 409, $status . ' status ' . $response['status']);
            actionsExpectPrivate($response, $status . ' invalid_state');
            $json = actionsJson($response, $status . ' invalid_state');
            actionsExpect(($json['error']['code'] ?? '') === 'invalid_state', $status . ' error code');
            actionsNoLeak($response['body'], $status . ' invalid_state');
        }

        actionsExpect(actionsSnapshot($target) === $before, 'invalid_state changed the target');
        actionsExpect(actionsAuditCount($target) === 0, 'invalid_state wrote an audit row');

        return 'active + suspended rejected';
    });

    actionsCheck('Profile update succeeds, audits once and keeps the session version', static function () use (
        $post,
        $ids,
        $profilePath,
        $fullProfile
    ): string {
        $target   = $ids['profileTarget'];
        $before   = actionsSnapshot($target);
        $version  = (int) $before['session_version'];
        $payload  = array_merge($fullProfile($target), [
            'first_name' => 'Profiled',
            'phone'      => '+201234567890',
        ]);

        $response = $post($profilePath($target), $payload);
        actionsExpect($response['status'] === 200, 'status ' . $response['status']);
        actionsExpectPrivate($response, 'profile success');

        $json = actionsJson($response, 'profile success');
        actionsExpect(($json['ok'] ?? null) === true, 'ok flag');
        actionsExpect(($json['data']['changed'] ?? null) === true, 'changed flag');
        actionsExpect(($json['data']['action'] ?? '') === 'profile.update', 'action code');
        actionsExpect((string) ($json['message'] ?? '') === 'User details saved.', 'message');

        $user = (array) ($json['data']['user'] ?? []);
        actionsExpectUserShape($user, 'profile success');
        actionsExpect((string) ($user['name'] ?? '') === 'Profiled Target', 'name not refreshed');
        actionsExpect((string) ($user['phone'] ?? '') === '+201234567890', 'phone not refreshed');
        actionsExpect((string) ($user['bio'] ?? '') === 'Initial bio', 'bio changed unexpectedly');
        actionsExpect((string) ($user['status']['value'] ?? '') === 'active', 'status changed unexpectedly');
        actionsNoLeak($response['body'], 'profile success');

        $after = actionsSnapshot($target);
        actionsExpect($after['first_name'] === 'Profiled', 'first name not stored');
        actionsExpect($after['phone'] === '+201234567890', 'phone not stored');
        actionsExpect($after['bio'] === 'Initial bio', 'bio not preserved');
        actionsExpect($after['email'] === $before['email'], 'email changed');
        actionsExpect((int) $after['session_version'] === $version, 'profile update bumped the session version');

        actionsExpect(actionsAuditCount($target) === 1, 'expected exactly one audit row');
        $audit = actionsLastAudit($target);
        actionsExpect($audit !== null, 'audit row missing');
        actionsExpect((string) ($audit['action'] ?? '') === 'user.profile.update', 'audit action');
        actionsExpect((int) ($audit['actor_user_id'] ?? 0) === $ids['adminActor'], 'audit actor');
        $metadata = json_decode((string) ($audit['metadata'] ?? ''), true);
        actionsExpect(is_array($metadata) && ($metadata['fields'] ?? null) === ['first_name', 'phone'], 'audit fields');

        return 'version ' . $version . ', one audit row';
    });

    actionsCheck('Profile no-op returns 200 changed=false without write or audit', static function () use (
        $post,
        $ids,
        $profilePath,
        $fullProfile
    ): string {
        $target   = $ids['profileTarget'];
        $before   = actionsSnapshot($target);
        $audit    = actionsAuditCount($target);

        $response = $post($profilePath($target), $fullProfile($target));
        actionsExpect($response['status'] === 200, 'status ' . $response['status']);
        $json = actionsJson($response, 'profile no-op');
        actionsExpect(($json['data']['changed'] ?? null) === false, 'changed flag');
        actionsExpect((string) ($json['message'] ?? '') === 'There are no changes to save.', 'message');
        actionsExpectUserShape((array) ($json['data']['user'] ?? []), 'profile no-op');

        actionsExpect(actionsSnapshot($target) === $before, 'no-op changed the target');
        actionsExpect(actionsAuditCount($target) === $audit, 'no-op wrote an audit row');

        return 'no write';
    });

    actionsCheck('Role change succeeds, invalidates the target session and audits', static function () use (
        $post,
        $ids,
        $rolePath,
        $instructorRoleId,
        $superRoleId,
        $prefix
    ): string {
        $target  = $ids['roleTarget'];
        $before  = actionsSnapshot($target);
        $version = (int) $before['session_version'];
        $peer    = actionsSnapshot($ids['peerAdmin']);

        // Body fields other than "role" must be ignored: no actor or target
        // override is honoured.
        $response = $post($rolePath($target), [
            'role'      => 'instructor',
            'actor_id'  => $ids['peerAdmin'],
            'id'        => $ids['injectionTarget'],
            'role_id'   => $superRoleId,
            'email'     => $prefix . 'hacked@novavix.test',
        ]);

        actionsExpect($response['status'] === 200, 'status ' . $response['status']);
        actionsExpectPrivate($response, 'role success');
        $json = actionsJson($response, 'role success');
        actionsExpect(($json['data']['changed'] ?? null) === true, 'changed flag');
        actionsExpect(($json['data']['action'] ?? '') === 'role.update', 'action code');
        actionsExpect((string) ($json['message'] ?? '') === 'User role updated.', 'message');

        $user = (array) ($json['data']['user'] ?? []);
        actionsExpectUserShape($user, 'role success');
        actionsExpect((string) ($user['role'] ?? '') === 'Instructor', 'role label not refreshed');
        actionsExpect((int) ($user['id'] ?? 0) === $target, 'wrong target returned');
        actionsNoLeak($response['body'], 'role success');

        $after = actionsSnapshot($target);
        actionsExpect((int) $after['role_id'] === $instructorRoleId, 'role not stored');
        actionsExpect((int) $after['session_version'] === $version + 1, 'role change did not bump the target session');
        actionsExpect($after['email'] === $before['email'], 'email changed');
        actionsExpect(strpos($after['email'], 'hacked') === false, 'body email override reached the database');

        actionsExpect(actionsAuditCount($target) === 1, 'expected one role audit row');
        $audit = actionsLastAudit($target);
        actionsExpect((string) ($audit['action'] ?? '') === 'user.role.update', 'audit action');
        actionsExpect((int) ($audit['actor_user_id'] ?? 0) === $ids['adminActor'], 'audit actor was not Auth::id()');
        $metadata = json_decode((string) ($audit['metadata'] ?? ''), true);
        actionsExpect(is_array($metadata)
            && ($metadata['old_role'] ?? '') === 'student'
            && ($metadata['new_role'] ?? '') === 'instructor', 'audit roles');

        actionsExpect(actionsSnapshot($ids['peerAdmin']) === $peer, 'peer admin changed');

        return 'version ' . ($version + 1) . ', instructor';
    });

    actionsCheck('Role no-op returns 200 changed=false without bump or audit', static function () use (
        $post,
        $ids,
        $rolePath
    ): string {
        $target = $ids['roleTarget'];
        $before = actionsSnapshot($target);
        $audit  = actionsAuditCount($target);

        $response = $post($rolePath($target), ['role' => 'instructor']);
        actionsExpect($response['status'] === 200, 'status ' . $response['status']);
        $json = actionsJson($response, 'role no-op');
        actionsExpect(($json['data']['changed'] ?? null) === false, 'changed flag');
        actionsExpect((string) ($json['message'] ?? '') === 'There are no changes to save.', 'message');

        actionsExpect(actionsSnapshot($target) === $before, 'no-op changed the target');
        actionsExpect(actionsAuditCount($target) === $audit, 'no-op wrote an audit row');

        return 'no write';
    });

    actionsCheck('Suspend, edit while suspended, then activate', static function () use (
        $post,
        $ids,
        $statusPath,
        $profilePath
    ): string {
        $target  = $ids['statusTarget'];
        $start   = actionsSnapshot($target);
        $version = (int) $start['session_version'];

        $suspend = $post($statusPath($target), ['status' => 'suspended']);
        actionsExpect($suspend['status'] === 200, 'suspend status ' . $suspend['status']);
        actionsExpectPrivate($suspend, 'suspend');
        $json = actionsJson($suspend, 'suspend');
        actionsExpect(($json['data']['changed'] ?? null) === true, 'suspend changed flag');
        actionsExpect(($json['data']['action'] ?? '') === 'status.suspend', 'suspend action');
        actionsExpect((string) ($json['message'] ?? '') === 'Account suspended.', 'suspend message');
        actionsExpect((string) ($json['data']['user']['status']['value'] ?? '') === 'suspended', 'suspend payload status');
        actionsExpectUserShape((array) ($json['data']['user'] ?? []), 'suspend');
        actionsNoLeak($suspend['body'], 'suspend');

        $suspended = actionsSnapshot($target);
        actionsExpect($suspended['status'] === 'suspended', 'status not stored');
        actionsExpect((int) $suspended['session_version'] === $version + 1, 'suspend did not bump the target session');
        actionsExpect(actionsAuditCount($target) === 1, 'suspend audit missing');

        // Approved decision: profile edits stay allowed while suspended.
        $edit = $post($profilePath($target), [
            'first_name' => 'SuspendedEdit',
            'last_name'  => 'Target',
            'phone'      => '',
            'bio'        => '',
        ]);
        actionsExpect($edit['status'] === 200, 'suspended profile status ' . $edit['status']);
        $editJson = actionsJson($edit, 'suspended profile');
        actionsExpect(($editJson['data']['changed'] ?? null) === true, 'suspended profile changed flag');
        actionsExpect((string) ($editJson['data']['user']['name'] ?? '') === 'SuspendedEdit Target', 'suspended profile name');
        $edited = actionsSnapshot($target);
        actionsExpect($edited['first_name'] === 'SuspendedEdit', 'suspended profile not stored');
        actionsExpect($edited['status'] === 'suspended', 'suspended profile changed status');
        actionsExpect((int) $edited['session_version'] === $version + 1, 'suspended profile bumped the session');

        $activate = $post($statusPath($target), ['status' => 'active']);
        actionsExpect($activate['status'] === 200, 'activate status ' . $activate['status']);
        $activateJson = actionsJson($activate, 'activate');
        actionsExpect(($activateJson['data']['changed'] ?? null) === true, 'activate changed flag');
        actionsExpect(($activateJson['data']['action'] ?? '') === 'status.activate', 'activate action');
        actionsExpect((string) ($activateJson['message'] ?? '') === 'Account activated.', 'activate message');
        actionsExpect((string) ($activateJson['data']['user']['status']['value'] ?? '') === 'active', 'activate payload status');

        $active = actionsSnapshot($target);
        actionsExpect($active['status'] === 'active', 'activation not stored');
        actionsExpect((int) $active['session_version'] === $version + 2, 'activation did not bump the target session');
        actionsExpect(actionsAuditCount($target) === 3, 'suspend/profile/activate audit count');

        $actions = DB::fetchAll(
            "SELECT action FROM nv_activity_log WHERE target_type = 'user' AND target_id = ? ORDER BY id ASC",
            [$target]
        );
        $actions = array_map(static fn (array $row): string => (string) $row['action'], $actions);
        actionsExpect($actions === ['user.status.suspend', 'user.profile.update', 'user.status.activate'], 'audit order ' . implode(',', $actions));

        return 'suspend + edit + activate';
    });

    actionsCheck('Status no-op returns 200 changed=false without bump or audit', static function () use (
        $post,
        $ids,
        $statusPath
    ): string {
        $target = $ids['statusTarget'];
        $before = actionsSnapshot($target);
        $audit  = actionsAuditCount($target);

        $response = $post($statusPath($target), ['status' => 'active']);
        actionsExpect($response['status'] === 200, 'status ' . $response['status']);
        $json = actionsJson($response, 'status no-op');
        actionsExpect(($json['data']['changed'] ?? null) === false, 'changed flag');
        actionsExpect((string) ($json['message'] ?? '') === 'There are no changes to save.', 'message');

        actionsExpect(actionsSnapshot($target) === $before, 'no-op changed the target');
        actionsExpect(actionsAuditCount($target) === $audit, 'no-op wrote an audit row');

        return 'no write';
    });

    actionsCheck('Self, equal-rank and super_admin targets are forbidden', static function () use (
        $post,
        $ids,
        $profilePath,
        $fullProfile
    ): string {
        foreach ([
            ['self', $ids['adminActor']],
            ['equal rank', $ids['peerAdmin']],
            ['super_admin', $ids['superTarget']],
        ] as [$label, $target]) {
            $before = actionsSnapshot($target);
            $audit  = actionsAuditCount($target);

            $response = $post($profilePath($target), array_merge($fullProfile($target), [
                'first_name' => 'Forbidden',
            ]));

            actionsExpect($response['status'] === 403, $label . ' status ' . $response['status']);
            actionsExpectPrivate($response, $label . ' target');
            $json = actionsJson($response, $label . ' target');
            actionsExpect(($json['error']['code'] ?? '') === 'forbidden', $label . ' error code');
            actionsNoLeak($response['body'], $label . ' target');

            actionsExpect(actionsSnapshot($target) === $before, $label . ' target changed');
            actionsExpect(actionsAuditCount($target) === $audit, $label . ' target audited');
        }

        return 'self + admin + super_admin';
    });

    actionsCheck('Body actor, target, email and status overrides are ignored', static function () use (
        $post,
        $ids,
        $profilePath,
        $fullProfile,
        $prefix
    ): string {
        $target     = $ids['profileTarget'];
        $victim     = $ids['injectionTarget'];
        $targetOld  = actionsSnapshot($target);
        $victimOld  = actionsSnapshot($victim);
        $auditOld   = actionsAuditCount($target);

        $payload = array_merge($fullProfile($target), [
            'first_name' => 'OnlyTarget',
            'id'         => $victim,
            'actor_id'   => $ids['peerAdmin'],
            'email'      => $prefix . 'stolen@novavix.test',
            'status'     => 'suspended',
            'role'       => 'super_admin',
            'password'   => 'Hacked12345',
        ]);

        $response = $post($profilePath($target), $payload);
        actionsExpect($response['status'] === 200, 'status ' . $response['status']);
        $json = actionsJson($response, 'override profile');
        actionsExpect(($json['data']['changed'] ?? null) === true, 'changed flag');

        $after = actionsSnapshot($target);
        actionsExpect($after['first_name'] === 'OnlyTarget', 'route target not updated');
        actionsExpect($after['email'] === $targetOld['email'], 'email override reached the target');
        actionsExpect($after['status'] === $targetOld['status'], 'status override reached the target');
        actionsExpect((int) $after['role_id'] === (int) $targetOld['role_id'], 'role override reached the target');
        actionsExpect(actionsSnapshot($victim) === $victimOld, 'body target was modified');
        actionsExpect(actionsAuditCount($target) === $auditOld + 1, 'audit count');
        $audit = actionsLastAudit($target);
        actionsExpect((int) ($audit['actor_user_id'] ?? 0) === $ids['adminActor'], 'audit actor honoured a body override');

        return 'route target only';
    });

    actionsCheck('Triggered audit failure returns JSON 500 and rolls every write back', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $ids,
        $profilePath,
        $rolePath,
        $statusPath,
        $fullProfile
    ): string {
        if (!actionsCanCreateTrigger()) {
            throw new ActionsSkip('TRIGGER privilege unavailable; HTTP rollback test skipped.');
        }

        $snapshots = [
            $ids['rollbackProfile'] => actionsSnapshot($ids['rollbackProfile']),
            $ids['rollbackRole']    => actionsSnapshot($ids['rollbackRole']),
            $ids['rollbackStatus']  => actionsSnapshot($ids['rollbackStatus']),
        ];

        DB::execute('DROP TRIGGER IF EXISTS trg_phase3_http_actions_audit_fail');
        DB::execute(
            "CREATE TRIGGER trg_phase3_http_actions_audit_fail
             BEFORE INSERT ON nv_activity_log
             FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'phase3 http actions audit failure'"
        );

        try {
            $requests = [
                [$profilePath($ids['rollbackProfile']), array_merge($fullProfile($ids['rollbackProfile']), ['first_name' => 'RollbackChanged'])],
                [$rolePath($ids['rollbackRole']), ['role' => 'instructor']],
                [$statusPath($ids['rollbackStatus']), ['status' => 'suspended']],
            ];

            foreach ($requests as [$path, $data]) {
                $response = actionsHttp($base, $adminJar, 'POST', $path, array_merge(['_token' => $adminToken], $data));
                actionsExpect($response['status'] === 500, $path . ' status ' . $response['status']);
                actionsExpectPrivate($response, $path . ' audit failure');
                $json = actionsJson($response, $path . ' audit failure');
                actionsExpect(($json['ok'] ?? null) === false, $path . ' ok flag');
                actionsExpect(($json['error']['code'] ?? '') === 'server_error', $path . ' error code');
                actionsExpect(trim((string) ($json['error']['message'] ?? '')) !== '', $path . ' error message');
                actionsNoLeak($response['body'], $path . ' audit failure');
            }
        } finally {
            DB::execute('DROP TRIGGER IF EXISTS trg_phase3_http_actions_audit_fail');
        }

        foreach ($snapshots as $id => $snapshot) {
            actionsExpect(actionsSnapshot($id) === $snapshot, 'rollback failed for user ' . $id);
            actionsExpect(actionsAuditCount($id) === 0, 'rollback left an audit row for user ' . $id);
        }

        return '3 writes rolled back';
    });

    actionsCheck('Collected JSON never exposes sensitive fields', static function (): string {
        global $allBodies;

        actionsExpect($allBodies !== [], 'no JSON bodies were collected');

        foreach ($allBodies as $index => $body) {
            actionsNoLeak($body, 'body #' . ($index + 1));
        }

        return count($allBodies) . ' JSON bodies scanned';
    });
} finally {
    $restorePermission($accessPermissionId);
    $restorePermission($viewPermissionId);
    $restorePermission($managePermissionId);
    DB::execute('DROP TRIGGER IF EXISTS trg_phase3_http_actions_audit_fail');
    actionsCleanup($prefix, $jars, array_values($ids));
}

actionsCheck('Cleanup leaves no fixture users or audit rows behind', static function () use ($prefix, $ids): string {
    $users = (int) DB::scalar('SELECT COUNT(*) FROM nv_users WHERE email LIKE ?', [$prefix . '%']);
    actionsExpect($users === 0, 'fixture users remain: ' . $users);

    foreach ($ids as $id) {
        $remaining = (int) DB::scalar('SELECT COUNT(*) FROM nv_users WHERE id = ?', [$id]);
        actionsExpect($remaining === 0, 'fixture user ' . $id . ' remains');
        actionsExpect(actionsAuditCount($id) === 0, 'audit rows remain for user ' . $id);
    }

    return '0 users, 0 audit rows';
});

// ---------------------------------------------------------------- Report

$passed = 0;
$failed = 0;
$skipped = 0;

echo PHP_EOL . 'Novavix Academy — Step 2.4.2 HTTP write tests' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if ($result['skip']) {
        $skipped++;
        echo '[SKIP] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    } elseif ($result['ok']) {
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
echo sprintf(
    'Result: %d passed, %d failed, %d skipped, %d total',
    $passed,
    $failed,
    $skipped,
    count($results)
) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
