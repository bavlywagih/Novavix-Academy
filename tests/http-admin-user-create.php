<?php

declare(strict_types=1);

/**
 * Phase 3 — Step 2.5: create a student and issue one-time setup links over HTTP.
 *
 * Run: php tests/http-admin-user-create.php
 *
 * The runner only serves the isolated *_test database, uses one unique fixture
 * prefix, and restores permissions, triggers, tokens and users in a finally
 * block. No production connection is opened.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\Auth;
use App\Services\PasswordReset;

$base = rtrim((string) Config::get('app.url', ''), '/');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

final class CreateSkip extends RuntimeException
{
}

/** @var array<int, array{name: string, ok: bool, skip: bool, detail: string}> */
$results = [];
/** @var array<int, string> */
$allBodies = [];
/** @var array<int, string> */
$jars = [];
/** @var array<int, string> */
$tokens = [];

$suffix   = bin2hex(random_bytes(6));
$prefix   = 'phase3.http.create.' . $suffix . '.';
$password = 'HttpCreate12345';
$startedAt = time();

function createCheck(string $name, callable $test): void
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
    } catch (CreateSkip $skip) {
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

function createExpect(bool $condition, string $message): void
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
function createHttp(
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

function createTokenFromBody(string $body): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) !== 1) {
        throw new RuntimeException('CSRF token not found in page');
    }

    return $match[1];
}

function createLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);

    $form = createHttp($base, $jar, 'GET', '/en/login', null, ['Accept: text/html']);
    createExpect($form['status'] === 200, 'login page ' . $form['status']);

    $login = createHttp($base, $jar, 'POST', '/en/login', [
        '_token'   => createTokenFromBody($form['body']),
        'email'    => $email,
        'password' => $password,
    ], ['Accept: text/html']);

    createExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

/**
 * @return array<string, mixed>
 */
function createJson(array $response, string $label): array
{
    global $allBodies;

    $allBodies[] = $response['body'];
    $type = createHeader($response, 'content-type');

    createExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);
    createExpect(stripos($type, 'text/html') === false, $label . ' leaked an HTML content type');

    $data = json_decode($response['body'], true);
    createExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function createHeader(array $response, string $name): string
{
    $values = $response['headers'][$name] ?? [];

    return implode(' | ', array_map('strval', (array) $values));
}

function createExpectPrivate(array $response, string $label): void
{
    $cache = strtolower(createHeader($response, 'cache-control'));
    createExpect(
        strpos($cache, 'no-store') !== false && strpos($cache, 'private') !== false,
        $label . ' is cacheable: ' . $cache
    );

    $robots = strtolower(createHeader($response, 'x-robots-tag'));
    createExpect(
        strpos($robots, 'noindex') !== false && strpos($robots, 'nofollow') !== false,
        $label . ' is missing the noindex header: ' . $robots
    );
}

function createNoLeak(string $body, string $label): void
{
    foreach ([
        'SQLSTATE',
        'PDOException',
        'Stack trace',
        'password_hash',
        'session_version',
        'role_id',
        'updated_at',
        'token_hash',
        'Xdebug',
        'phase3 create audit failure',
    ] as $needle) {
        createExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

/**
 * @param array<string, mixed> $user
 */
function createExpectUserShape(array $user, string $label): void
{
    $allowed = ['id', 'name', 'first_name', 'last_name', 'initial', 'email', 'phone', 'bio', 'role', 'role_name', 'manageable', 'status', 'last_login', 'joined', 'title'];
    $keys    = array_keys($user);
    sort($keys);
    sort($allowed);
    createExpect($keys === $allowed, $label . ' unexpected user keys: ' . implode(',', $keys));

    $status = (array) ($user['status'] ?? []);
    $statusKeys = array_keys($status);
    sort($statusKeys);
    createExpect($statusKeys === ['label', 'tone', 'value'], $label . ' unexpected status keys');

    foreach (['role_id', 'session_version', 'updated_at', 'password_hash'] as $key) {
        createExpect(!array_key_exists($key, $user), $label . ' returned forbidden field ' . $key);
    }
}

/**
 * @param array<string, mixed> $setup
 */
function createExpectSetupShape(array $setup, string $label): void
{
    $keys = array_keys($setup);
    sort($keys);
    createExpect(
        $keys === ['expires_at', 'expires_in_minutes', 'link'],
        $label . ' unexpected setup keys: ' . implode(',', $keys)
    );

    createExpect(
        is_string($setup['link']) && preg_match('/#token=([a-f0-9]{64})$/', $setup['link']) === 1,
        $label . ' setup link shape is invalid'
    );
    createExpect(
        (int) ($setup['expires_in_minutes'] ?? 0) === 1440,
        $label . ' setup ttl is not 24 hours'
    );
    createExpect(
        is_string($setup['expires_at']) && $setup['expires_at'] !== '',
        $label . ' setup expiry is missing'
    );
}

function createTokenFromLink(string $link): string
{
    if (preg_match('/#token=([a-f0-9]{64})$/', $link, $match) !== 1) {
        throw new RuntimeException('setup token not found in link');
    }

    return $match[1];
}

function createEmailCount(string $email): int
{
    return (int) DB::scalar('SELECT COUNT(*) FROM nv_users WHERE email = ?', [strtolower($email)]);
}

/**
 * @return array<string, mixed>|null
 */
function createLatestReset(int $userId): ?array
{
    return DB::fetch(
        'SELECT id, token_hash, expires_at, used_at
         FROM nv_password_resets
         WHERE user_id = ?
         ORDER BY id DESC
         LIMIT 1',
        [$userId]
    );
}

/**
 * @return array<int, array<string, mixed>>
 */
function createAuditRows(int $targetId): array
{
    return DB::fetchAll(
        "SELECT actor_user_id, action, metadata
         FROM nv_activity_log
         WHERE target_type = 'user' AND target_id = ?
         ORDER BY id ASC",
        [$targetId]
    );
}

function createJar(string $prefix, string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/' . $prefix . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

/**
 * @param array<int, int> $userIds
 * @param array<int, string> $triggerNames
 */
function createCleanup(string $prefix, array $jars, array $userIds, array $triggerNames): void
{
    foreach ($triggerNames as $trigger) {
        try {
            DB::connection()->exec('DROP TRIGGER IF EXISTS `' . str_replace('`', '', $trigger) . '`');
        } catch (Throwable $exception) {
            // The trigger may not exist if creation failed.
        }
    }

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

function createCanCreateTrigger(): bool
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
/** @var array<int, int> $createdIds */
$createdIds = [];
/** @var array<int, string> $triggerNames */
$triggerNames = [];
$adminJar = $studentJar = $instructorJar = $guestJar = '';
$adminToken = $studentToken = $instructorToken = '';

try {
    createExpect(
        $adminRoleId > 0 && $superRoleId > 0 && $studentRoleId > 0 && $instructorRoleId > 0,
        'system roles are missing'
    );
    createExpect(
        $accessPermissionId > 0 && $viewPermissionId > 0 && $managePermissionId > 0,
        'administrative permissions are missing'
    );
    createExpect(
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

        createExpect(($result['ok'] ?? false) === true, 'could not create ' . $role . ' ' . $email);

        return (int) $result['id'];
    };

    $hash = password_hash($password, PASSWORD_DEFAULT);
    createExpect(is_string($hash) && $hash !== '', 'could not create a fixture hash');

    $insert = static function (
        string $first,
        string $last,
        string $email,
        int $roleId,
        string $status = 'active'
    ) use ($hash): int {
        DB::execute(
            'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$roleId, $first, $last, $email, $hash, $status]
        );

        return (int) DB::lastInsertId();
    };

    $adminEmail      = $prefix . 'admin@novavix.test';
    $studentEmail    = $prefix . 'student@novavix.test';
    $instructorEmail = $prefix . 'instructor@novavix.test';

    $ids['adminActor']      = $created('admin', 'Create', 'Admin', $adminEmail);
    $ids['studentActor']    = $created('student', 'Create', 'Student', $studentEmail);
    $ids['instructorActor'] = $created('instructor', 'Create', 'Instructor', $instructorEmail);

    $ids['adminTarget']     = $insert('Create', 'AdminTarget', $prefix . 'target-admin@novavix.test', $adminRoleId);
    $ids['superTarget']     = $insert('Create', 'SuperTarget', $prefix . 'target-super@novavix.test', $superRoleId);
    $ids['setupTarget']     = $insert('Create', 'SetupTarget', $prefix . 'target-setup@novavix.test', $studentRoleId);
    $ids['suspendedTarget'] = $insert('Create', 'SuspendedTarget', $prefix . 'target-suspended@novavix.test', $studentRoleId, 'suspended');
    $ids['dupeTarget']      = $insert('Create', 'DupeTarget', $prefix . 'target-dupe@novavix.test', $studentRoleId);

    $guestJar      = createJar($prefix, 'guest');
    $studentJar    = createJar($prefix, 'student');
    $instructorJar = createJar($prefix, 'instructor');
    $adminJar      = createJar($prefix, 'admin');

    createLogin($base, $studentJar, $studentEmail, $password);
    createLogin($base, $instructorJar, $instructorEmail, $password);
    createLogin($base, $adminJar, $adminEmail, $password);

    $account = createHttp($base, $adminJar, 'GET', '/en/account', null, ['Accept: text/html']);
    createExpect($account['status'] === 200, 'account page ' . $account['status']);
    $adminToken = createTokenFromBody($account['body']);

    $studentAccount = createHttp($base, $studentJar, 'GET', '/en/account', null, ['Accept: text/html']);
    createExpect($studentAccount['status'] === 200, 'student account page ' . $studentAccount['status']);
    $studentToken = createTokenFromBody($studentAccount['body']);

    $instructorAccount = createHttp($base, $instructorJar, 'GET', '/en/account', null, ['Accept: text/html']);
    createExpect($instructorAccount['status'] === 200, 'instructor account page ' . $instructorAccount['status']);
    $instructorToken = createTokenFromBody($instructorAccount['body']);

    $adminPost = static function (string $path, array $data) use ($base, $adminJar, $adminToken): array {
        return createHttp($base, $adminJar, 'POST', $path, array_merge(['_token' => $adminToken], $data));
    };

    $createPath = '/en/admin/users';
    $setupPath  = static fn (int $id): string => '/en/admin/users/' . $id . '/setup-link';

    // ------------------------------------------------------------ UI markup

    createCheck('The users page ships the create dialog without a role or password field', static function () use (
        $base,
        $adminJar
    ): string {
        $page = createHttp($base, $adminJar, 'GET', '/en/admin/users', null, ['Accept: text/html']);
        createExpect($page['status'] === 200, 'users page ' . $page['status']);
        createExpect(
            strpos($page['body'], 'id="admin-user-create-open"') !== false,
            'create button is missing'
        );
        createExpect(
            strpos($page['body'], 'id="admin-user-create-dialog"') !== false,
            'create dialog is missing'
        );
        createExpect(
            preg_match('/id="admin-user-create-form".*?<\/form>/s', $page['body'], $match) === 1,
            'create form is missing'
        );

        $form = $match[0];
        createExpect(strpos($form, 'name="role"') === false, 'create form exposes a role field');
        createExpect(strpos($form, 'name="role_id"') === false, 'create form exposes a role_id field');
        createExpect(strpos($form, 'name="password"') === false, 'create form exposes a password field');
        createExpect(strpos($page['body'], 'data-setup-link') !== false, 'setup link output is missing');
        createExpect(strpos($page['body'], 'readonly') !== false, 'setup link output is not readonly');

        $js = (string) file_get_contents(NV_BASE_PATH . '/assets/js/admin-users.js');
        createExpect(strpos($js, 'localStorage') === false, 'create UI uses localStorage');
        createExpect(strpos($js, 'sessionStorage') === false, 'create UI uses sessionStorage');

        return 'dialog, no role/password fields, no web storage';
    });

    // ------------------------------------------------------------ Transport

    createCheck('Guests receive 401 on create', static function () use ($base, $guestJar): string {
        $response = createHttp($base, $guestJar, 'POST', '/en/admin/users', [
            'first_name' => 'Guest',
            'last_name'  => 'Create',
            'email'      => 'guest@example.test',
            'phone'      => '',
        ]);
        createExpect($response['status'] === 401, 'guest status ' . $response['status']);
        createExpectPrivate($response, 'guest create');
        $json = createJson($response, 'guest create');
        createExpect(($json['error']['code'] ?? '') === 'unauthenticated', 'guest error code');

        return '401';
    });

    createCheck('Students and instructors receive 403 on create', static function () use (
        $base,
        $studentJar,
        $studentToken,
        $instructorJar,
        $instructorToken,
        $prefix
    ): string {
        foreach ([[$studentJar, $studentToken, 'student'], [$instructorJar, $instructorToken, 'instructor']] as $row) {
            $email = $prefix . 'denied-' . $row[2] . '@novavix.test';
            $response = createHttp($base, $row[0], 'POST', '/en/admin/users', [
                '_token'     => $row[1],
                'first_name' => 'Denied',
                'last_name'  => 'Create',
                'email'      => $email,
                'phone'      => '',
            ]);
            createExpect($response['status'] === 403, $row[2] . ' status ' . $response['status']);
            createExpectPrivate($response, $row[2] . ' create');
            $json = createJson($response, $row[2] . ' create');
            createExpect(($json['error']['code'] ?? '') === 'forbidden', $row[2] . ' error code');
            createExpect(createEmailCount($email) === 0, $row[2] . ' created a user');
        }

        return 'student 403, instructor 403';
    });

    createCheck('Removing users.manage denies create until restored', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $prefix,
        $adminRoleId,
        $managePermissionId,
        $restorePermission
    ): string {
        $email = $prefix . 'denied-manage@novavix.test';

        DB::execute(
            'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
            [$adminRoleId, $managePermissionId]
        );

        try {
            $response = createHttp($base, $adminJar, 'POST', '/en/admin/users', [
                '_token'     => $adminToken,
                'first_name' => 'Denied',
                'last_name'  => 'Manage',
                'email'      => $email,
                'phone'      => '',
            ]);
            createExpect($response['status'] === 403, 'denied manage status ' . $response['status']);
            createExpectPrivate($response, 'denied manage create');
            createExpect(createEmailCount($email) === 0, 'denied manage created a user');
        } finally {
            $restorePermission($managePermissionId);
        }

        return '403 while removed';
    });

    createCheck('Create requires a valid CSRF token', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $prefix
    ): string {
        $email = $prefix . 'csrf@novavix.test';
        $payload = [
            'first_name' => 'Csrf',
            'last_name'  => 'Create',
            'email'      => $email,
            'phone'      => '',
        ];

        $missing = createHttp($base, $adminJar, 'POST', '/en/admin/users', $payload);
        createExpect($missing['status'] === 419, 'missing csrf status ' . $missing['status']);
        createExpectPrivate($missing, 'missing csrf');
        $json = createJson($missing, 'missing csrf');
        createExpect(($json['error']['code'] ?? '') === 'csrf', 'missing csrf code');

        $wrong = createHttp($base, $adminJar, 'POST', '/en/admin/users', array_merge([
            '_token' => str_repeat('0', 64),
        ], $payload));
        createExpect($wrong['status'] === 419, 'wrong csrf status ' . $wrong['status']);
        createExpect(createEmailCount($email) === 0, 'csrf failure created a user');

        return '419 without/with a wrong token';
    });

    createCheck('GET on the setup-link write path is a 404', static function () use (
        $base,
        $adminJar,
        $ids,
        $setupPath
    ): string {
        $response = createHttp($base, $adminJar, 'GET', $setupPath($ids['setupTarget']), null, ['Accept: text/html']);
        createExpect($response['status'] === 404, 'GET setup-link status ' . $response['status']);
        createExpect(
            createLatestReset($ids['setupTarget']) === null,
            'GET setup-link issued a token'
        );

        return '404';
    });

    createCheck('Create validates names, phone and email, including non-scalar input', static function () use (
        $base,
        $adminPost,
        $prefix
    ): string {
        $empty = $adminPost('/en/admin/users', [
            'first_name' => '',
            'last_name'  => '',
            'email'      => '',
            'phone'      => '',
        ]);
        createExpect($empty['status'] === 422, 'empty status ' . $empty['status']);
        createExpectPrivate($empty, 'empty create');
        $json = createJson($empty, 'empty create');
        createExpect(($json['error']['code'] ?? '') === 'validation', 'empty error code');
        foreach (['first_name', 'last_name', 'email'] as $field) {
            createExpect(isset($json['error']['fields'][$field]), 'empty create missing field ' . $field);
        }

        $badEmail = $adminPost('/en/admin/users', [
            'first_name' => 'Bad',
            'last_name'  => 'Email',
            'email'      => 'not-an-email',
            'phone'      => '',
        ]);
        createExpect($badEmail['status'] === 422, 'bad email status ' . $badEmail['status']);

        $badPhone = $adminPost('/en/admin/users', [
            'first_name' => 'Bad',
            'last_name'  => 'Phone',
            'email'      => $prefix . 'bad-phone@novavix.test',
            'phone'      => 'abc',
        ]);
        createExpect($badPhone['status'] === 422, 'bad phone status ' . $badPhone['status']);
        createExpect(createEmailCount($prefix . 'bad-phone@novavix.test') === 0, 'bad phone created a user');

        $nonScalar = $adminPost('/en/admin/users', [
            'first_name' => 'Array',
            'last_name'  => 'Email',
            'email'      => ['array@example.test'],
            'phone'      => '',
        ]);
        createExpect($nonScalar['status'] === 422, 'non-scalar email status ' . $nonScalar['status']);
        createExpect(createEmailCount('array@example.test') === 0, 'non-scalar email created a user');

        return '422 for empty, malformed and non-scalar values';
    });

    createCheck('Duplicate email is case-insensitive and returns fields.email', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $ids
    ): string {
        $row = DB::fetch('SELECT email FROM nv_users WHERE id = ?', [$ids['dupeTarget']]);
        createExpect($row !== null, 'duplicate fixture is missing');
        $email = strtoupper((string) $row['email']);
        $beforeAudit = count(createAuditRows($ids['dupeTarget']));

        $response = createHttp($base, $adminJar, 'POST', '/en/admin/users', [
            '_token'     => $adminToken,
            'first_name' => 'Duplicate',
            'last_name'  => 'Email',
            'email'      => $email,
            'phone'      => '',
        ]);
        createExpect($response['status'] === 422, 'duplicate status ' . $response['status']);
        createExpectPrivate($response, 'duplicate create');
        $json = createJson($response, 'duplicate create');
        createExpect(($json['error']['code'] ?? '') === 'validation', 'duplicate error code');
        createExpect(
            isset($json['error']['fields']['email']) && $json['error']['fields']['email'] !== '',
            'duplicate field error is missing'
        );
        createExpect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_users WHERE email = ?', [strtolower($email)]) === 1,
            'duplicate email created another row'
        );
        createExpect(count(createAuditRows($ids['dupeTarget'])) === $beforeAudit, 'duplicate wrote audit');

        return '422 fields.email, no write';
    });

    createCheck('A successful create is student-only, atomic and audited', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $adminPost,
        $ids,
        $prefix,
        &$createdIds,
        &$tokens
    ): string {
        $email = $prefix . 'new@novavix.test';
        $response = createHttp($base, $adminJar, 'POST', '/en/admin/users', [
            '_token'     => $adminToken,
            'first_name' => '  New   Member ',
            'last_name'  => ' Student ',
            'email'      => strtoupper($email),
            'phone'      => '+20 100 000 0000',
        ]);
        createExpect($response['status'] === 201, 'create status ' . $response['status']);
        createExpectPrivate($response, 'create success');
        createNoLeak($response['body'], 'create success');

        $json = createJson($response, 'create success');
        createExpect(($json['ok'] ?? false) === true, 'create ok flag');
        createExpect(($json['data']['changed'] ?? false) === true, 'create changed flag');
        createExpect(($json['data']['action'] ?? '') === 'user.create', 'create action');
        createExpect(is_string($json['message'] ?? null) && $json['message'] !== '', 'create message');

        createExpectUserShape((array) ($json['data']['user'] ?? []), 'created user');
        createExpectSetupShape((array) ($json['data']['setup'] ?? []), 'created setup');

        $user = (array) $json['data']['user'];
        $setup = (array) $json['data']['setup'];
        $id = (int) ($user['id'] ?? 0);
        createExpect($id > 0, 'created id is missing');
        $createdIds[] = $id;

        createExpect(($user['role_name'] ?? '') === 'student', 'created role is not student');
        createExpect(($user['status']['value'] ?? '') === 'active', 'created status is not active');
        createExpect(($user['first_name'] ?? '') === 'New Member', 'first name was not normalized');
        createExpect(($user['last_name'] ?? '') === 'Student', 'last name was not normalized');

        $db = DB::fetch(
            'SELECT role_id, status, phone, password_hash FROM nv_users WHERE id = ?',
            [$id]
        );
        createExpect($db !== null, 'created user is missing from the database');
        createExpect((int) $db['role_id'] === (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['student']), 'database role is not student');
        createExpect((string) $db['status'] === 'active', 'database status is not active');
        createExpect((string) $db['phone'] === '+20 100 000 0000', 'phone was not stored');
        createExpect(
            is_string($db['password_hash']) && $db['password_hash'] !== '',
            'random password hash was not stored'
        );

        $token = createTokenFromLink((string) $setup['link']);
        $tokens[] = $token;

        $reset = createLatestReset($id);
        createExpect($reset !== null, 'setup token row is missing');
        createExpect((string) $reset['token_hash'] === hash('sha256', $token), 'token is not stored as a hash');
        createExpect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_password_resets WHERE token_hash = ?', [$token]) === 0,
            'the raw token was stored'
        );
        createExpect($reset['used_at'] === null, 'new setup token is already used');
        createExpect(
            strtotime((string) $reset['expires_at']) >= time() + (23 * 3600),
            'setup token does not last 24 hours'
        );

        $audit = createAuditRows($id);
        createExpect(count($audit) === 2, 'created user audit row count ' . count($audit));
        createExpect((string) $audit[0]['action'] === 'user.create', 'first audit action');
        createExpect((string) $audit[1]['action'] === 'user.setup_link_issued', 'second audit action');
        createExpect((int) $audit[0]['actor_user_id'] === $ids['adminActor'], 'audit actor is wrong');
        createExpect((int) $audit[1]['actor_user_id'] === $ids['adminActor'], 'setup audit actor is wrong');
        createExpect($audit[0]['metadata'] === null, 'create audit metadata is not null');
        createExpect($audit[1]['metadata'] === null, 'setup audit metadata is not null');

        $detail = createHttp($base, $adminJar, 'GET', '/en/admin/users/' . $id . '/data');
        createExpect($detail['status'] === 200, 'detail status ' . $detail['status']);
        createExpectPrivate($detail, 'created detail');
        createNoLeak($detail['body'], 'created detail');
        createExpect(strpos($detail['body'], $token) === false, 'detail repeats the setup token');
        $detailJson = createJson($detail, 'created detail');
        createExpectUserShape((array) ($detailJson['data']['user'] ?? []), 'created detail');

        return '201, student, hash-only token, audit x2, no detail leak';
    });

    createCheck('Client-supplied role, role_id, status and password are ignored', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $ids,
        $prefix,
        $superRoleId,
        &$createdIds
    ): string {
        $email = $prefix . 'ignored@novavix.test';
        $response = createHttp($base, $adminJar, 'POST', '/en/admin/users', [
            '_token'     => $adminToken,
            'first_name' => 'Ignored',
            'last_name'  => 'Fields',
            'email'      => $email,
            'phone'      => '',
            'role'       => 'super_admin',
            'role_id'    => (string) $superRoleId,
            'status'     => 'suspended',
            'password'   => 'AdminChosen12345',
        ]);
        createExpect($response['status'] === 201, 'ignored fields status ' . $response['status']);
        $json = createJson($response, 'ignored fields');
        $user = (array) ($json['data']['user'] ?? []);
        $id = (int) ($user['id'] ?? 0);
        $createdIds[] = $id;

        createExpect(($user['role_name'] ?? '') === 'student', 'client role was applied');
        createExpect(($user['status']['value'] ?? '') === 'active', 'client status was applied');

        $db = DB::fetch('SELECT role_id, status FROM nv_users WHERE id = ?', [$id]);
        createExpect($db !== null, 'ignored-fields user is missing');
        createExpect(
            (int) $db['role_id'] === (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['student']),
            'client role_id was applied'
        );
        createExpect((string) $db['status'] === 'active', 'client status reached the database');

        return 'student/active despite role, role_id, status and password input';
    });

    createCheck('The setup token is single-use and signs the new member in after reset', static function () use (
        $base,
        $createdIds,
        &$tokens
    ): string {
        createExpect(count($createdIds) >= 1, 'created fixture is missing');
        // The first created account in this run owns the first token.
        $user = DB::fetch(
            'SELECT id, email FROM nv_users WHERE id = ?',
            [$createdIds[0]]
        );
        createExpect($user !== null, 'first created user is missing');
        $id = (int) $user['id'];

        $reset = createLatestReset($id);
        createExpect($reset !== null, 'first created token is missing');
        $token = '';
        foreach ($tokens as $candidate) {
            if (hash('sha256', $candidate) === (string) $reset['token_hash']) {
                $token = $candidate;
            }
        }
        createExpect($token !== '', 'first created token is unavailable');
        createExpect(PasswordReset::findValid($token) !== null, 'setup token is not valid before use');

        // Follow the browser flow: the page is opened without the fragment and
        // the script submits the token in the POST body.
        $jar  = createJar('phase3.http.create.', 'reset-flow');
        $page = createHttp($base, $jar, 'GET', '/en/reset-password', null, ['Accept: text/html']);
        createExpect($page['status'] === 200, 'reset page ' . $page['status']);
        createExpect(strpos($page['body'], $token) === false, 'reset page repeats the token without the fragment');
        $csrf = createTokenFromBody($page['body']);

        $first = createHttp($base, $jar, 'POST', '/en/reset-password', [
            '_token'                => $csrf,
            'token'                 => $token,
            'password'              => 'FreshPass12345',
            'password_confirmation' => 'FreshPass12345',
        ], ['Accept: text/html']);
        createExpect($first['status'] === 302, 'first reset status ' . $first['status']);
        createExpect(PasswordReset::findValid($token) === null, 'setup token survived its first use');

        $second = createHttp($base, $jar, 'POST', '/en/reset-password', [
            '_token'                => $csrf,
            'token'                 => $token,
            'password'              => 'FreshPass12345',
            'password_confirmation' => 'FreshPass12345',
        ], ['Accept: text/html']);
        createExpect($second['status'] === 410, 'second reset status ' . $second['status']);

        $loginJar = createJar('phase3.http.create.', 'created-login');
        createLogin($base, $loginJar, (string) $user['email'], 'FreshPass12345');

        return 'reset once through HTTP, 410 on reuse, login works';
    });

    createCheck('An expired setup token is rejected', static function () use (
        $adminPost,
        $prefix,
        &$createdIds,
        &$tokens
    ): string {
        $email = $prefix . 'expired@novavix.test';
        $response = $adminPost('/en/admin/users', [
            'first_name' => 'Expired',
            'last_name'  => 'Token',
            'email'      => $email,
            'phone'      => '',
        ]);
        createExpect($response['status'] === 201, 'expired fixture status ' . $response['status']);
        $json = createJson($response, 'expired fixture');
        $id = (int) ($json['data']['user']['id'] ?? 0);
        $token = createTokenFromLink((string) ($json['data']['setup']['link'] ?? ''));
        $createdIds[] = $id;
        $tokens[] = $token;

        DB::execute(
            'UPDATE nv_password_resets SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE user_id = ?',
            [$id]
        );

        createExpect(PasswordReset::findValid($token) === null, 'expired token is still valid');
        $result = PasswordReset::reset($token, 'FreshPass12345', 'FreshPass12345');
        createExpect(($result['ok'] ?? false) === false, 'expired token was accepted');

        return 'expired token rejected';
    });

    createCheck('Reissuing a setup link invalidates the previous link and accepts the CSRF header', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $ids,
        $setupPath,
        &$tokens
    ): string {
        $first = createHttp($base, $adminJar, 'POST', $setupPath($ids['setupTarget']), [
            '_token' => $adminToken,
        ]);
        createExpect($first['status'] === 200, 'first setup-link status ' . $first['status']);
        createExpectPrivate($first, 'first setup-link');
        createNoLeak($first['body'], 'first setup-link');
        $firstJson = createJson($first, 'first setup-link');
        createExpectSetupShape((array) ($firstJson['data']['setup'] ?? []), 'first setup-link');
        createExpect(($firstJson['data']['action'] ?? '') === 'user.setup_link_issued', 'first setup action');
        $token1 = createTokenFromLink((string) $firstJson['data']['setup']['link']);
        $tokens[] = $token1;
        createExpect(PasswordReset::findValid($token1) !== null, 'first setup token is invalid');

        // No _token field: the header alone must satisfy CSRF.
        $second = createHttp(
            $base,
            $adminJar,
            'POST',
            $setupPath($ids['setupTarget']),
            [],
            [
                'Accept: application/json',
                'X-Requested-With: XMLHttpRequest',
                'X-CSRF-Token: ' . $adminToken,
            ]
        );
        createExpect($second['status'] === 200, 'header setup-link status ' . $second['status']);
        createExpectPrivate($second, 'header setup-link');
        $secondJson = createJson($second, 'header setup-link');
        $token2 = createTokenFromLink((string) ($secondJson['data']['setup']['link'] ?? ''));
        $tokens[] = $token2;

        createExpect(PasswordReset::findValid($token1) === null, 'previous setup token survived reissue');
        createExpect(PasswordReset::findValid($token2) !== null, 'new setup token is invalid');
        createExpect(
            (int) DB::scalar(
                'SELECT COUNT(*) FROM nv_password_resets WHERE user_id = ? AND used_at IS NULL',
                [$ids['setupTarget']]
            ) === 1,
            'more than one unused token exists after reissue'
        );

        $actions = array_map(
            static fn (array $row): string => (string) $row['action'],
            createAuditRows($ids['setupTarget'])
        );
        createExpect(
            count(array_filter($actions, static fn (string $action): bool => $action === 'user.setup_link_issued')) === 2,
            'setup issuance audit rows are missing'
        );

        return 'two 200s, old invalid, one unused token, header CSRF';
    });

    createCheck('Setup links are refused for admins, super admins and suspended students', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $ids,
        $setupPath
    ): string {
        foreach ([
            [$ids['adminTarget'], 'admin', 403, 'forbidden'],
            [$ids['superTarget'], 'super admin', 403, 'forbidden'],
            [$ids['suspendedTarget'], 'suspended student', 409, 'invalid_state'],
        ] as $row) {
            $before = createLatestReset($row[0]);
            $response = createHttp($base, $adminJar, 'POST', $setupPath($row[0]), [
                '_token' => $adminToken,
            ]);
            createExpect($response['status'] === $row[2], $row[1] . ' setup status ' . $response['status']);
            createExpectPrivate($response, $row[1] . ' setup');
            $json = createJson($response, $row[1] . ' setup');
            createExpect(($json['error']['code'] ?? '') === $row[3], $row[1] . ' setup code');
            createExpect(createLatestReset($row[0]) === $before, $row[1] . ' setup issued a token');
        }

        $missing = createHttp($base, $adminJar, 'POST', '/en/admin/users/999999999/setup-link', [
            '_token' => $adminToken,
        ]);
        createExpect($missing['status'] === 404, 'missing target status ' . $missing['status']);

        return '403 for admin/super targets, 409 suspended, 404 missing';
    });

    createCheck('Setup-link issuance requires authentication and management permission', static function () use (
        $base,
        $guestJar,
        $studentJar,
        $studentToken,
        $ids,
        $setupPath
    ): string {
        $guest = createHttp($base, $guestJar, 'POST', $setupPath($ids['setupTarget']), [
            '_token' => str_repeat('a', 64),
        ]);
        createExpect($guest['status'] === 401, 'guest setup status ' . $guest['status']);

        $student = createHttp($base, $studentJar, 'POST', $setupPath($ids['setupTarget']), [
            '_token' => $studentToken,
        ]);
        createExpect($student['status'] === 403, 'student setup status ' . $student['status']);

        return '401 guest, 403 student';
    });

    createCheck('An audit failure rolls back user creation and token issuance', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $prefix,
        $ids,
        $setupPath,
        &$triggerNames
    ): string {
        if (!createCanCreateTrigger()) {
            throw new CreateSkip('CREATE TRIGGER is not available');
        }

        $createTrigger = 'nv_trg_create_' . bin2hex(random_bytes(4));
        DB::connection()->exec(
            'CREATE TRIGGER `' . $createTrigger . '` BEFORE INSERT ON nv_activity_log
             FOR EACH ROW BEGIN
                 IF NEW.action = \'user.create\' THEN
                     SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'phase3 create audit failure\';
                 END IF;
             END'
        );
        $triggerNames[] = $createTrigger;

        $email = $prefix . 'rollback@novavix.test';
        $response = createHttp($base, $adminJar, 'POST', '/en/admin/users', [
            '_token'     => $adminToken,
            'first_name' => 'Rollback',
            'last_name'  => 'Create',
            'email'      => $email,
            'phone'      => '',
        ]);
        createExpect($response['status'] === 500, 'rollback create status ' . $response['status']);
        createExpectPrivate($response, 'rollback create');
        createNoLeak($response['body'], 'rollback create');
        createExpect(createEmailCount($email) === 0, 'rollback create left a user');
        createExpect(
            (int) DB::scalar(
                'SELECT COUNT(*) FROM nv_password_resets pr
                 JOIN nv_users u ON u.id = pr.user_id
                 WHERE u.email = ?',
                [$email]
            ) === 0,
            'rollback create left a token'
        );

        DB::connection()->exec('DROP TRIGGER IF EXISTS `' . str_replace('`', '', $createTrigger) . '`');

        $beforeReset = createLatestReset($ids['setupTarget']);
        createExpect($beforeReset !== null, 'setup target token is missing before audit rollback');

        $setupTrigger = 'nv_trg_setup_' . bin2hex(random_bytes(4));
        DB::connection()->exec(
            'CREATE TRIGGER `' . $setupTrigger . '` BEFORE INSERT ON nv_activity_log
             FOR EACH ROW BEGIN
                 IF NEW.action = \'user.setup_link_issued\' THEN
                     SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'phase3 create audit failure\';
                 END IF;
             END'
        );
        $triggerNames[] = $setupTrigger;

        $beforeAudit = count(array_filter(
            createAuditRows($ids['setupTarget']),
            static fn (array $row): bool => (string) $row['action'] === 'user.setup_link_issued'
        ));

        $setupResponse = createHttp($base, $adminJar, 'POST', $setupPath($ids['setupTarget']), [
            '_token' => $adminToken,
        ]);
        createExpect($setupResponse['status'] === 500, 'rollback setup status ' . $setupResponse['status']);
        createExpectPrivate($setupResponse, 'rollback setup');

        $afterReset = createLatestReset($ids['setupTarget']);
        createExpect($afterReset !== null, 'rollback setup removed the old token row');
        createExpect(
            (string) $afterReset['id'] === (string) $beforeReset['id'],
            'rollback setup inserted a new token'
        );
        createExpect(
            count(array_filter(
                createAuditRows($ids['setupTarget']),
                static fn (array $row): bool => (string) $row['action'] === 'user.setup_link_issued'
            )) === $beforeAudit,
            'rollback setup left an audit row'
        );

        DB::connection()->exec('DROP TRIGGER IF EXISTS `' . str_replace('`', '', $setupTrigger) . '`');

        return '500; no user, no token, old token preserved, no extra audit';
    });

    createCheck('Setup tokens never reach logs or audit metadata', static function () use (
        $prefix,
        $startedAt,
        $tokens
    ): string {
        createExpect($tokens !== [], 'no setup tokens were collected');

        foreach (DB::fetchAll(
            "SELECT metadata FROM nv_activity_log
             WHERE target_type = 'user' AND metadata IS NOT NULL
               AND (action = 'user.create' OR action = 'user.setup_link_issued')"
        ) as $row) {
            $metadata = (string) ($row['metadata'] ?? '');
            foreach ($tokens as $token) {
                createExpect(strpos($metadata, $token) === false, 'audit metadata contains a setup token');
            }
        }

        $logDir = NV_BASE_PATH . '/storage/logs';
        $files = glob($logDir . '/*.log') ?: [];
        $scanned = 0;

        foreach ($files as $file) {
            $mtime = @filemtime($file);
            if ($mtime === false || $mtime < $startedAt) {
                continue;
            }

            $content = @file_get_contents($file, false, null, 0, 2 * 1024 * 1024);
            if (!is_string($content)) {
                continue;
            }

            $scanned++;
            foreach ($tokens as $token) {
                createExpect(strpos($content, $token) === false, 'log ' . basename($file) . ' contains a setup token');
            }
        }

        return $scanned === 0 ? 'no recent log files; audit clean' : $scanned . ' log file(s) and audit clean';
    });

    createCheck('Every setup token appears in exactly one response body', static function () use (
        &$tokens,
        &$allBodies
    ): string {
        createExpect($tokens !== [], 'no setup tokens were collected');
        createExpect($allBodies !== [], 'no JSON bodies were captured');

        foreach ($tokens as $token) {
            $count = 0;
            foreach ($allBodies as $body) {
                if (strpos($body, $token) !== false) {
                    $count++;
                }
            }

            createExpect($count === 1, 'a setup token appeared in ' . $count . ' response bodies');
        }

        return count($tokens) . ' token(s) returned once';
    });

    // ------------------------------------------------------------ Regression

    createCheck('Existing user management pages and writes still work', static function () use (
        $base,
        $adminJar,
        $adminToken,
        $ids
    ): string {
        $list = createHttp($base, $adminJar, 'GET', '/en/admin/users', null, ['Accept: text/html']);
        createExpect($list['status'] === 200, 'users list status ' . $list['status']);

        $data = createHttp($base, $adminJar, 'GET', '/en/admin/users/data?page=1');
        createExpect($data['status'] === 200, 'users data status ' . $data['status']);
        $json = createJson($data, 'users data');
        createExpect(($json['ok'] ?? false) === true, 'users data ok');

        $detail = createHttp($base, $adminJar, 'GET', '/en/admin/users/' . $ids['setupTarget'] . '/data');
        createExpect($detail['status'] === 200, 'user detail status ' . $detail['status']);

        $profile = createHttp($base, $adminJar, 'POST', '/en/admin/users/' . $ids['setupTarget'] . '/profile', [
            '_token'     => $adminToken,
            'first_name' => 'Create',
            'last_name'  => 'SetupTarget',
            'phone'      => '',
            'bio'        => '',
        ]);
        createExpect($profile['status'] === 200, 'profile write status ' . $profile['status']);

        return 'list, data, detail and profile write';
    });
} finally {
    createCleanup($prefix, $jars, array_merge(array_values($ids), $createdIds), $triggerNames);
}

// ---------------------------------------------------------------- Report

$passed = 0;
$skipped = 0;
$failed = 0;

foreach ($results as $result) {
    if ($result['ok'] && $result['skip']) {
        $skipped++;
        echo 'SKIP ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    } elseif ($result['ok']) {
        $passed++;
        echo 'PASS ' . $result['name'] . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        $failed++;
        echo 'FAIL ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

$leftUsers = (int) DB::scalar('SELECT COUNT(*) FROM nv_users WHERE email LIKE ?', [$prefix . '%']);
$leftAudit = 0;
if ($createdIds !== []) {
    $placeholders = implode(', ', array_fill(0, count($createdIds), '?'));
    $leftAudit = (int) DB::scalar(
        "SELECT COUNT(*) FROM nv_activity_log
         WHERE target_type = 'user' AND target_id IN (" . $placeholders . ')',
        $createdIds
    );
}

echo PHP_EOL . 'Summary: ' . $passed . ' passed, ' . $failed . ' failed, ' . $skipped . ' skipped, '
    . count($results) . ' checks.' . PHP_EOL;
echo 'Test DB after cleanup: ' . $leftUsers . ' prefixed users, ' . $leftAudit . ' audit rows for created users.' . PHP_EOL;

if ($failed > 0 || $leftUsers > 0 || $leftAudit > 0) {
    exit(1);
}
