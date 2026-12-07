<?php

declare(strict_types=1);

/**
 * Phase 3 — Step 2.2: AdminUsers service.
 * Run: php tests/admin-users.php
 *
 * Runs only against the isolated *_test database. Fixtures use the
 * phase3.users.* e-mail prefix and are removed in a finally block.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\AdminAudit;
use App\Services\AdminPolicy;
use App\Services\AdminUsers;
use App\Services\Auth;
use App\Services\PasswordPolicy;
use App\Services\PasswordReset;

final class UsersSkip extends RuntimeException
{
}

$results = [];

function usersCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (UsersSkip $exception) {
        $results[] = [
            'name'    => $name,
            'ok'      => true,
            'skipped' => true,
            'detail'  => $exception->getMessage(),
        ];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function usersExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function usersExpectThrowsType(callable $callback, string $class, string $message): void
{
    try {
        $callback();
    } catch (Throwable $exception) {
        if ($exception instanceof $class) {
            return;
        }

        throw new RuntimeException(
            $message . ' (received ' . get_class($exception) . ': ' . $exception->getMessage() . ')'
        );
    }

    throw new RuntimeException($message);
}

/**
 * The audit and overlap tests create temporary triggers. Check the account's
 * grants before any CREATE TRIGGER so an environment without the privilege
 * produces an explicit skip instead of a half-run test.
 */
function usersCanCreateTrigger(): bool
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

/**
 * @return array<int, int>
 */
function usersRolePermissionIds(int $roleId): array
{
    $rows = DB::fetchAll(
        'SELECT permission_id FROM nv_role_permissions WHERE role_id = ? ORDER BY permission_id',
        [$roleId]
    );

    return array_map(static fn (array $row): int => (int) $row['permission_id'], $rows);
}

/**
 * @param array<int, int> $permissionIds
 */
function usersRestoreRolePermissions(int $roleId, array $permissionIds): void
{
    DB::execute('DELETE FROM nv_role_permissions WHERE role_id = ?', [$roleId]);

    foreach ($permissionIds as $permissionId) {
        DB::execute(
            'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
            [$roleId, $permissionId]
        );
    }
}

/**
 * @return array<string, int>
 */
function usersPermissionIdsByName(): array
{
    $names = [
        'admin.access',
        'users.view',
        'users.manage',
        'roles.manage',
        'courses.view',
        'courses.manage',
        'students.manage',
        'orders.review',
        'settings.manage',
        'reports.view',
        'content.manage',
    ];

    $ids = [];

    foreach ($names as $name) {
        $id = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', [$name]);
        usersExpect($id > 0, 'missing seeded permission ' . $name);
        $ids[$name] = $id;
    }

    return $ids;
}

/**
 * @param array<string, mixed> $overrides
 */
function usersCreateUser(
    int $roleId,
    string $status,
    string $label,
    string $prefix,
    array $overrides = []
): int {
    $first = (string) ($overrides['first_name'] ?? 'Phase');
    $last  = (string) ($overrides['last_name'] ?? $label);
    $email = (string) ($overrides['email'] ?? ($prefix . '.' . $label . '@novavix.test'));

    DB::execute(
        'INSERT INTO nv_users
            (role_id, first_name, last_name, email, password_hash, phone, bio, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $roleId,
            $first,
            $last,
            $email,
            '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
            $overrides['phone'] ?? null,
            $overrides['bio'] ?? null,
            $status,
        ]
    );

    return DB::lastInsertId();
}

/**
 * @return array<string, mixed>
 */
function usersSnapshot(int $userId): array
{
    $row = DB::fetch(
        'SELECT id, role_id, first_name, last_name, email, phone, bio,
                status, session_version, password_hash
         FROM nv_users
         WHERE id = ?',
        [$userId]
    );

    if ($row === null) {
        throw new RuntimeException('fixture user #' . $userId . ' disappeared');
    }

    $row['id']              = (int) $row['id'];
    $row['role_id']         = (int) $row['role_id'];
    $row['session_version'] = (int) $row['session_version'];

    return $row;
}

/**
 * Replace a fixture's reset rows with new unused tokens.
 *
 * @return array<int, string> raw tokens
 */
function usersSeedResetTokens(int $userId, int $count = 1): array
{
    DB::execute('DELETE FROM nv_password_resets WHERE user_id = ?', [$userId]);

    $tokens = [];

    for ($i = 0; $i < $count; $i++) {
        $token = bin2hex(random_bytes(32));

        DB::execute(
            'INSERT INTO nv_password_resets (user_id, token_hash, expires_at, ip)
             VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 60 MINUTE), ?)',
            [$userId, hash('sha256', $token), '127.0.0.1']
        );

        $tokens[] = $token;
    }

    return $tokens;
}

/**
 * @return array<int, array{token_hash: string, used_at: string|null}>
 */
function usersResetTokenState(int $userId): array
{
    $rows = DB::fetchAll(
        'SELECT token_hash, used_at FROM nv_password_resets WHERE user_id = ? ORDER BY id ASC',
        [$userId]
    );

    return array_map(
        static fn (array $row): array => [
            'token_hash' => (string) $row['token_hash'],
            'used_at'    => $row['used_at'] === null ? null : (string) $row['used_at'],
        ],
        $rows
    );
}

function usersUnusedResetTokenCount(int $userId): int
{
    return (int) DB::scalar(
        'SELECT COUNT(*) FROM nv_password_resets WHERE user_id = ? AND used_at IS NULL',
        [$userId]
    );
}

/**
 * Pause a reset's password UPDATE and expose a named-lock marker so a test can
 * start its competing worker exactly while the reset holds the user row lock.
 * The reset worker must run SET @phase3_m3_reset = 1 on its own connection.
 */
function usersCreatePasswordPauseTrigger(string $trigger, int $targetId, string $lockName): void
{
    DB::execute('DROP TRIGGER IF EXISTS ' . $trigger);
    $target = (int) $targetId;
    $lock   = var_export($lockName, true);

    DB::execute(
        'CREATE TRIGGER ' . $trigger . '
         BEFORE UPDATE ON nv_users
         FOR EACH ROW
         SET @phase3_m3_lock_marker = IF(
                 NEW.id = ' . $target . ' AND @phase3_m3_reset = 1
                 AND OLD.password_hash <> NEW.password_hash,
                 GET_LOCK(' . $lock . ', 0),
                 NULL
             ),
             @phase3_m3_pause = IF(
                 NEW.id = ' . $target . ' AND @phase3_m3_reset = 1
                 AND OLD.password_hash <> NEW.password_hash,
                 SLEEP(2),
                 0
             )'
    );
}

function usersWaitForNamedLock(string $lockName, float $timeout = 5.0): bool
{
    $deadline = microtime(true) + $timeout;

    while (microtime(true) < $deadline) {
        if (DB::scalar('SELECT IS_USED_LOCK(?)', [$lockName]) !== null) {
            return true;
        }

        usleep(20000);
    }

    return false;
}

function usersAuditCount(int $targetId, ?string $action = null): int
{
    $sql    = 'SELECT COUNT(*) FROM nv_activity_log WHERE target_type = ? AND target_id = ?';
    $params = ['user', $targetId];

    if ($action !== null) {
        $sql .= ' AND action = ?';
        $params[] = $action;
    }

    return (int) DB::scalar($sql, $params);
}

/**
 * @return array<string, mixed>|null
 */
function usersAuditRow(int $targetId, string $action): ?array
{
    return DB::fetch(
        'SELECT * FROM nv_activity_log
         WHERE target_type = ? AND target_id = ? AND action = ?
         ORDER BY id DESC
         LIMIT 1',
        ['user', $targetId, $action]
    );
}

function usersSetSessionVersion(int $userId): int
{
    $version = (int) DB::scalar('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    $_SESSION['auth_session_version'] = $version;

    return $version;
}

/**
 * @return array{0: resource, 1: array<int, resource>}
 */
function usersOpenProcess(string $code): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=1', '-r', $code],
        $descriptors,
        $pipes
    );

    if (!is_resource($process)) {
        throw new RuntimeException('unable to start helper process');
    }

    fclose($pipes[0]);

    return [$process, $pipes];
}

/**
 * @param resource $process
 * @param array<int, resource> $pipes
 * @return array<string, mixed>
 */
function usersReadProcess($process, array $pipes): array
{
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exit = proc_close($process);

    if ($exit !== 0) {
        throw new RuntimeException(
            'helper process failed: exit ' . $exit
            . '; stdout: ' . trim($stdout)
            . '; stderr: ' . trim($stderr)
        );
    }

    $data = json_decode(trim($stdout), true);

    if (!is_array($data)) {
        throw new RuntimeException(
            'helper process returned invalid JSON: ' . trim($stdout)
            . '; stderr: ' . trim($stderr)
        );
    }

    return $data;
}

/**
 * @param resource|null $process
 * @param array<int, resource> $pipes
 */
function usersTerminateProcess($process, array $pipes): void
{
    if (!is_resource($process)) {
        return;
    }

    @proc_terminate($process);

    foreach ([1, 2] as $index) {
        if (isset($pipes[$index]) && is_resource($pipes[$index])) {
            @fclose($pipes[$index]);
        }
    }

    @proc_close($process);
}

function usersCleanupFixtures(string $prefix): void
{
    $like = $prefix . '%';

    DB::execute(
        'DELETE FROM nv_activity_log
         WHERE actor_user_id IN (SELECT id FROM nv_users WHERE email LIKE ?)
            OR (target_type = ? AND target_id IN (SELECT id FROM nv_users WHERE email LIKE ?))',
        [$like, 'user', $like]
    );

    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', [$like]);
}

/**
 * Assert that a worker did not surface an InnoDB deadlock/lock-order failure.
 *
 * @param array<string, mixed> $result
 */
function usersAssertNoDeadlock(array $result, string $label): void
{
    if (($result['ok'] ?? true) !== false) {
        return;
    }

    $driver = (int) ($result['driver_code'] ?? 0);
    $state  = (string) ($result['sqlstate'] ?? '');
    $message = (string) ($result['message'] ?? '');

    usersExpect(
        $driver !== 1213
            && $state !== '40001'
            && stripos($message, 'deadlock') === false,
        $label . ' hit a database conflict: ' . $message
    );
}

$suffix = substr((string) time(), -7) . bin2hex(random_bytes(3));
$prefix = 'phase3.users.' . $suffix;

usersCleanupFixtures($prefix);

$roleIds = [];

foreach (['super_admin', 'admin', 'instructor', 'student'] as $seededRole) {
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$seededRole]);
    usersExpect($roleId > 0, 'missing seeded role ' . $seededRole);
    $roleIds[$seededRole] = $roleId;
}

$permissionIds = usersPermissionIdsByName();

// Keep the seeded role graph deterministic even if a previous run was killed.
$allPermissionIds = array_values($permissionIds);
usersRestoreRolePermissions($roleIds['super_admin'], $allPermissionIds);

$adminPermissionNames = array_values(array_diff(array_keys($permissionIds), ['roles.manage']));
$adminPermissionIds   = array_map(
    static fn (string $name): int => $permissionIds[$name],
    $adminPermissionNames
);
usersRestoreRolePermissions($roleIds['admin'], $adminPermissionIds);

$baselinePermissions = [
    $roleIds['super_admin'] => $allPermissionIds,
    $roleIds['admin']       => $adminPermissionIds,
];

$ids = [];

try {
    $ids['superActor']    = usersCreateUser($roleIds['super_admin'], 'active', 'superActor', $prefix);
    $ids['superPeer']     = usersCreateUser($roleIds['super_admin'], 'active', 'superPeer', $prefix);
    $ids['adminActor']    = usersCreateUser($roleIds['admin'], 'active', 'adminActor', $prefix);
    $ids['adminPeer']     = usersCreateUser($roleIds['admin'], 'active', 'adminPeer', $prefix);
    $ids['instructor']    = usersCreateUser($roleIds['instructor'], 'active', 'instructor', $prefix);
    $ids['student']       = usersCreateUser($roleIds['student'], 'active', 'student', $prefix);

    $ids['profile']          = usersCreateUser($roleIds['student'], 'active', 'profile', $prefix);
    $ids['role']             = usersCreateUser($roleIds['student'], 'active', 'role', $prefix);
    $ids['roleSuper']        = usersCreateUser($roleIds['student'], 'active', 'roleSuper', $prefix);
    $ids['status']           = usersCreateUser($roleIds['student'], 'active', 'status', $prefix);
    $ids['pending']          = usersCreateUser($roleIds['student'], 'active', 'pending', $prefix);
    $ids['stale']            = usersCreateUser($roleIds['student'], 'active', 'stale', $prefix);
    $ids['rollbackProfile']  = usersCreateUser($roleIds['student'], 'active', 'rollbackProfile', $prefix);
    $ids['rollbackRole']     = usersCreateUser($roleIds['student'], 'active', 'rollbackRole', $prefix);
    $ids['rollbackStatus']   = usersCreateUser($roleIds['student'], 'active', 'rollbackStatus', $prefix);
    $ids['lock']             = usersCreateUser($roleIds['student'], 'active', 'lock', $prefix);
    $ids['concurrency']      = usersCreateUser($roleIds['student'], 'active', 'concurrency', $prefix);
    $ids['concurrencyA']     = usersCreateUser($roleIds['student'], 'active', 'concurrencyA', $prefix);
    $ids['concurrencyB']     = usersCreateUser($roleIds['student'], 'active', 'concurrencyB', $prefix);
    $ids['resetRace']        = usersCreateUser($roleIds['student'], 'active', 'resetRace', $prefix);
    $ids['resetInvalidated'] = usersCreateUser($roleIds['student'], 'active', 'resetInvalidated', $prefix);
    $ids['passwordLifecycle'] = usersCreateUser($roleIds['student'], 'active', 'passwordLifecycle', $prefix);
    $ids['passwordRace']     = usersCreateUser($roleIds['student'], 'active', 'passwordRace', $prefix);
    $ids['rehashRace']       = usersCreateUser($roleIds['student'], 'active', 'rehashRace', $prefix);
    $ids['sessionTarget']    = usersCreateUser($roleIds['student'], 'active', 'sessionTarget', $prefix);
    $ids['suspended']        = usersCreateUser($roleIds['student'], 'suspended', 'suspended', $prefix);

    $ids['read'] = usersCreateUser(
        $roleIds['student'],
        'active',
        'read',
        $prefix,
        [
            'first_name' => 'طالب',
            'last_name'  => 'قائمة',
            'phone'      => '+20 100 200 3000',
            'bio'        => 'Arabic profile fixture',
        ]
    );

    $ids['percent'] = usersCreateUser(
        $roleIds['student'],
        'active',
        'percent',
        $prefix,
        ['email' => $prefix . '.percent%tag@novavix.test']
    );

    $ids['underscore'] = usersCreateUser(
        $roleIds['student'],
        'active',
        'underscore',
        $prefix,
        ['email' => $prefix . '.under_score@novavix.test']
    );

    $emails = [];

    foreach ($ids as $label => $id) {
        $emails[$label] = (string) DB::scalar('SELECT email FROM nv_users WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------ environment

    usersCheck('Tests run against the dedicated test database', static function () {
        $name = (string) DB::databaseName();

        usersExpect($name === (string) Config::get('db.name'), 'config/database mismatch');
        usersExpect(str_ends_with($name, '_test'), 'database is not isolated');
        usersExpect(PHP_SAPI === 'cli', 'not running under CLI');
        usersExpect((string) Config::get('app.env') === 'testing', 'app.env is not testing');
        usersExpect(defined(AdminPolicy::TEST_BYPASS_CONSTANT), 'test bypass constant missing');
        usersExpect(constant(AdminPolicy::TEST_BYPASS_CONSTANT) === true, 'test bypass is not true');

        return $name;
    });

    // ------------------------------------------------------------------ reads

    usersCheck('List returns safe paged rows and manageable flags', static function () use (
        $ids,
        $emails
    ) {
        $result = AdminUsers::paginate($ids['adminActor'], ['per_page' => 2]);

        usersExpect($result['ok'] === true, 'list was denied');
        usersExpect(count($result['items']) === 2, 'unexpected page size');
        usersExpect($result['pagination']['page'] === 1, 'page mismatch');
        usersExpect($result['pagination']['per_page'] === 2, 'per_page mismatch');
        usersExpect($result['pagination']['total'] >= 10, 'fixture total is too small');
        usersExpect(
            $result['pagination']['pages'] === (int) ceil($result['pagination']['total'] / 2),
            'page count mismatch'
        );

        $item = $result['items'][0];

        foreach ([
            'id', 'first_name', 'last_name', 'email', 'status', 'role_id',
            'role_name', 'role_label_ar', 'role_label_en', 'last_login_at',
            'created_at', 'manageable',
        ] as $key) {
            usersExpect(array_key_exists($key, $item), 'missing list key ' . $key);
        }

        usersExpect(!array_key_exists('password_hash', $item), 'password hash exposed in list');
        usersExpect(!array_key_exists('session_version', $item), 'session version exposed in list');

        $self = AdminUsers::paginate($ids['adminActor'], ['search' => $emails['adminActor']]);
        usersExpect(count($self['items']) === 1, 'self search mismatch');
        usersExpect($self['items'][0]['manageable'] === false, 'self is manageable');

        $peer = AdminUsers::paginate($ids['adminActor'], ['search' => $emails['adminPeer']]);
        usersExpect(count($peer['items']) === 1, 'peer search mismatch');
        usersExpect($peer['items'][0]['manageable'] === false, 'peer admin is manageable');

        $super = AdminUsers::paginate($ids['adminActor'], ['search' => $emails['superPeer']]);
        usersExpect(count($super['items']) === 1, 'super search mismatch');
        usersExpect($super['items'][0]['manageable'] === false, 'super_admin is manageable');

        $target = AdminUsers::paginate($ids['adminActor'], ['search' => $emails['read']]);
        usersExpect(count($target['items']) === 1, 'target search mismatch');
        usersExpect($target['items'][0]['manageable'] === true, 'student target is not manageable');

        return 'safe list';
    });

    usersCheck('Search covers names, e-mail, full name and literal wildcards', static function () use (
        $ids,
        $emails
    ) {
        $byFirst = AdminUsers::paginate($ids['adminActor'], ['search' => 'طالب']);
        usersExpect(count($byFirst['items']) === 1, 'Arabic first-name search failed');
        usersExpect((int) $byFirst['items'][0]['id'] === $ids['read'], 'Arabic search target mismatch');

        $byFull = AdminUsers::paginate($ids['adminActor'], ['search' => 'طالب قائمة']);
        usersExpect(count($byFull['items']) === 1, 'full-name search failed');

        $byEmail = AdminUsers::paginate($ids['adminActor'], ['search' => strtoupper($emails['read'])]);
        usersExpect(count($byEmail['items']) === 1, 'case-insensitive e-mail search failed');

        $percent = AdminUsers::paginate($ids['adminActor'], ['search' => '%']);
        usersExpect(count($percent['items']) === 1, 'literal % search returned the wrong count');
        usersExpect(str_contains((string) $percent['items'][0]['email'], '%'), 'literal % search failed');

        $underscore = AdminUsers::paginate($ids['adminActor'], ['search' => '_']);
        usersExpect(count($underscore['items']) === 1, 'literal _ search returned the wrong count');
        usersExpect(str_contains((string) $underscore['items'][0]['email'], '_'), 'literal _ search failed');

        $backslash = AdminUsers::paginate($ids['adminActor'], ['search' => '\\']);
        usersExpect($backslash['pagination']['total'] === 0, 'backslash was treated as a wildcard');

        $bang = AdminUsers::paginate($ids['adminActor'], ['search' => '!']);
        usersExpect($bang['pagination']['total'] === 0, 'escape character was not literal');

        return '5 literals';
    });

    usersCheck('Filters and pagination normalize safely', static function () use (
        $ids,
        $emails
    ) {
        $students = AdminUsers::paginate($ids['adminActor'], ['role' => 'student']);
        usersExpect($students['ok'] === true, 'role filter denied');
        usersExpect($students['pagination']['total'] > 0, 'role filter returned no students');

        foreach ($students['items'] as $item) {
            usersExpect($item['role_name'] === 'student', 'role filter leaked another role');
        }

        $suspended = AdminUsers::paginate($ids['adminActor'], ['status' => 'suspended']);
        usersExpect($suspended['pagination']['total'] === 1, 'suspended filter mismatch');
        usersExpect((int) $suspended['items'][0]['id'] === $ids['suspended'], 'suspended target mismatch');

        $both = AdminUsers::paginate($ids['adminActor'], [
            'role'   => 'student',
            'status' => 'suspended',
        ]);
        usersExpect($both['pagination']['total'] === 1, 'combined filter mismatch');

        usersExpect(
            AdminUsers::paginate($ids['adminActor'], ['role' => 'no-such-role'])['pagination']['total'] === 0,
            'unknown role was accepted'
        );
        usersExpect(
            AdminUsers::paginate($ids['adminActor'], ['status' => 'no-such-status'])['pagination']['total'] === 0,
            'unknown status was accepted'
        );
        usersExpect(
            AdminUsers::paginate($ids['adminActor'], ['role' => []])['pagination']['total'] === 0,
            'array role filter was not rejected'
        );
        usersExpect(
            AdminUsers::paginate($ids['adminActor'], ['search' => []])['pagination']['total'] === 0,
            'array search filter was not rejected'
        );

        $defaults = AdminUsers::paginate($ids['adminActor'], ['page' => 0, 'per_page' => 0]);
        usersExpect($defaults['pagination']['page'] === 1, 'page zero was not normalized');
        usersExpect($defaults['pagination']['per_page'] === 25, 'per_page zero was not normalized');

        $capped = AdminUsers::paginate($ids['adminActor'], ['per_page' => 1000]);
        usersExpect($capped['pagination']['per_page'] === 100, 'per_page was not capped at 100');

        $last = AdminUsers::paginate($ids['adminActor'], ['page' => 999, 'per_page' => 2]);
        usersExpect($last['pagination']['page'] === $last['pagination']['pages'], 'page was not clamped');
        usersExpect(count($last['items']) > 0, 'clamped page is empty');

        $pageOne = AdminUsers::paginate($ids['adminActor'], ['page' => 1, 'per_page' => 2]);
        $pageTwo = AdminUsers::paginate($ids['adminActor'], ['page' => 2, 'per_page' => 2]);
        usersExpect(
            $pageOne['items'][0]['id'] !== $pageTwo['items'][0]['id'],
            'pagination did not advance'
        );

        $single = AdminUsers::paginate($ids['adminActor'], ['search' => $emails['read']]);
        usersExpect($single['pagination']['total'] === 1, 'single target filter mismatch');

        return 'filters';
    });

    usersCheck('Detail returns safe fields and honors the read scope', static function () use (
        $ids
    ) {
        $detail = AdminUsers::find($ids['adminActor'], $ids['read']);

        usersExpect($detail['ok'] === true, 'detail was denied');
        usersExpect((int) $detail['user']['id'] === $ids['read'], 'detail id mismatch');
        usersExpect((string) $detail['user']['role_name'] === 'student', 'detail role mismatch');
        usersExpect($detail['user']['manageable'] === true, 'detail target is not manageable');
        usersExpect(!array_key_exists('password_hash', $detail['user']), 'password hash exposed');
        usersExpect(!array_key_exists('session_version', $detail['user']), 'session version exposed');
        usersExpect($detail['user']['phone'] !== null, 'phone missing from detail');
        usersExpect($detail['user']['bio'] !== null, 'bio missing from detail');

        $super = AdminUsers::find($ids['adminActor'], $ids['superPeer']);
        usersExpect($super['ok'] === true, 'admin cannot view a super_admin detail');
        usersExpect($super['user']['role_name'] === 'super_admin', 'super detail role mismatch');
        usersExpect($super['user']['manageable'] === false, 'super_admin is manageable');

        $peer = AdminUsers::find($ids['adminActor'], $ids['adminPeer']);
        usersExpect($peer['ok'] === true, 'admin cannot view a peer detail');
        usersExpect($peer['user']['manageable'] === false, 'peer admin is manageable');

        $self = AdminUsers::find($ids['adminActor'], $ids['adminActor']);
        usersExpect($self['ok'] === true, 'admin cannot view own detail');
        usersExpect($self['user']['manageable'] === false, 'self is manageable');

        usersExpect(
            AdminUsers::find($ids['adminActor'], 99999999)['reason'] === 'not_found',
            'missing detail was not not_found'
        );
        usersExpect(
            AdminUsers::find($ids['instructor'], $ids['read'])['reason'] === 'forbidden',
            'instructor viewed a detail'
        );

        return 'detail';
    });

    usersCheck('Role option lists follow the policy', static function () use ($ids) {
        $filter = AdminUsers::filterRoles($ids['adminActor']);
        usersExpect($filter['ok'] === true, 'filterRoles was denied');

        $filterNames = array_column($filter['roles'], 'name');
        sort($filterNames, SORT_STRING);
        $expected = ['admin', 'instructor', 'student', 'super_admin'];
        sort($expected, SORT_STRING);
        usersExpect($filterNames === $expected, 'filterRoles did not return every role');

        $admin = AdminUsers::assignableRoles($ids['adminActor']);
        usersExpect($admin['ok'] === true, 'admin assignableRoles was denied');
        usersExpect(
            array_column($admin['roles'], 'name') === ['instructor', 'student'],
            'admin assignable roles mismatch'
        );

        $super = AdminUsers::assignableRoles($ids['superActor']);
        usersExpect($super['ok'] === true, 'super assignableRoles was denied');
        usersExpect(
            array_column($super['roles'], 'name') === ['admin', 'instructor', 'student'],
            'super assignable roles mismatch'
        );

        usersExpect(
            AdminUsers::assignableRoles($ids['instructor'])['reason'] === 'forbidden',
            'instructor received assignable roles'
        );
        usersExpect(
            AdminUsers::filterRoles($ids['instructor'])['reason'] === 'forbidden',
            'instructor received filter roles'
        );

        return '4/2/3';
    });

    usersCheck('Read access requires users.view and a valid actor', static function () use ($ids) {
        usersExpect(
            AdminUsers::paginate($ids['instructor'])['reason'] === 'forbidden',
            'instructor listed users'
        );
        usersExpect(
            AdminUsers::paginate(0)['reason'] === 'forbidden',
            'zero actor listed users'
        );
        usersExpect(
            AdminUsers::paginate(99999999)['reason'] === 'forbidden',
            'missing actor listed users'
        );
        usersExpect(
            AdminUsers::find($ids['student'], $ids['read'])['reason'] === 'forbidden',
            'student viewed a detail'
        );

        return '4 denied';
    });

    // ---------------------------------------------------------- authorization

    usersCheck('Writes deny self, peers, higher roles and non-managers', static function () use (
        $ids
    ) {
        $cases = [
            ['self', $ids['adminActor'], $ids['adminActor'], static fn (): array => AdminUsers::updateProfile(
                $ids['adminActor'],
                $ids['adminActor'],
                ['first_name' => 'Denied']
            ), 'forbidden'],
            ['peer admin', $ids['adminActor'], $ids['adminPeer'], static fn (): array => AdminUsers::changeRole(
                $ids['adminActor'],
                $ids['adminPeer'],
                'instructor'
            ), 'forbidden'],
            ['higher super', $ids['adminActor'], $ids['superPeer'], static fn (): array => AdminUsers::suspend(
                $ids['adminActor'],
                $ids['superPeer']
            ), 'forbidden'],
            ['super peer', $ids['superActor'], $ids['superPeer'], static fn (): array => AdminUsers::changeRole(
                $ids['superActor'],
                $ids['superPeer'],
                'admin'
            ), 'forbidden'],
            ['instructor actor', $ids['instructor'], $ids['read'], static fn (): array => AdminUsers::suspend(
                $ids['instructor'],
                $ids['read']
            ), 'forbidden'],
            ['student actor', $ids['student'], $ids['read'], static fn (): array => AdminUsers::changeRole(
                $ids['student'],
                $ids['read'],
                'student'
            ), 'forbidden'],
            ['missing target', $ids['adminActor'], 99999999, static fn (): array => AdminUsers::suspend(
                $ids['adminActor'],
                99999999
            ), 'not_found'],
            ['zero target', $ids['adminActor'], 0, static fn (): array => AdminUsers::suspend(
                $ids['adminActor'],
                0
            ), 'not_found'],
            ['zero actor', 0, $ids['read'], static fn (): array => AdminUsers::suspend(
                0,
                $ids['read']
            ), 'forbidden'],
        ];

        foreach ($cases as $case) {
            [$label, $actorId, $targetId, $callback, $reason] = $case;

            if ($actorId > 0) {
                usersSetSessionVersion($actorId);
            }

            $targetExists = $targetId > 0
                && (int) DB::scalar('SELECT COUNT(*) FROM nv_users WHERE id = ?', [$targetId]) === 1;
            $before       = $targetExists ? usersSnapshot($targetId) : null;
            $auditBefore  = $targetExists ? usersAuditCount($targetId) : 0;
            $result       = $callback();

            usersExpect($result['ok'] === false, 'denied case passed: ' . $label);
            usersExpect(($result['reason'] ?? '') === $reason, 'unexpected reason for ' . $label);

            if ($targetExists) {
                usersExpect(usersSnapshot($targetId) === $before, 'denied write changed ' . $label);
                usersExpect(usersAuditCount($targetId) === $auditBefore, 'denied write audited ' . $label);
            }
        }

        return count($cases) . ' denied';
    });

    usersCheck('An arbitrary actor cannot be selected without the bypass', static function () use (
        $ids
    ) {
        $code = 'putenv(' . var_export('NV_CONFIG_FILE=' . NV_BASE_PATH . '/config/config.test.php', true) . ');'
            . 'require ' . var_export(NV_BASE_PATH . '/app/bootstrap.php', true) . ';'
            . '$result = App\\Services\\AdminUsers::updateProfile('
            . $ids['adminActor'] . ', ' . $ids['read'] . ', ["first_name" => "Subprocess"]);'
            . 'echo json_encode($result);';

        $before      = usersSnapshot($ids['read']);
        $auditBefore = usersAuditCount($ids['read']);

        $process = usersOpenProcess($code);
        $data    = usersReadProcess($process[0], $process[1]);

        usersExpect($data['ok'] === false, 'no-bypass subprocess wrote a profile');
        usersExpect(($data['reason'] ?? '') === 'forbidden', 'no-bypass subprocess reason mismatch');
        usersExpect(usersSnapshot($ids['read']) === $before, 'no-bypass subprocess changed the target');
        usersExpect(usersAuditCount($ids['read']) === $auditBefore, 'no-bypass subprocess audited');

        return 'denied';
    });

    // -------------------------------------------------------------- profile

    usersCheck('Profile updates only four fields and audits changed names', static function () use (
        $ids
    ) {
        usersSetSessionVersion($ids['adminActor']);

        $before = usersSnapshot($ids['profile']);
        $auditBefore = usersAuditCount($ids['profile']);

        $result = AdminUsers::updateProfile($ids['adminActor'], $ids['profile'], [
            'first_name'      => 'طالب',
            'last_name'       => 'محدث',
            'phone'           => '+20 100 200 3000',
            'bio'            => 'Profile updated',
            'email'           => 'hacked@example.test',
            'role_id'         => $ids['adminActor'],
            'status'          => 'suspended',
            'password_hash'   => 'hacked-hash',
            'session_version' => 999,
        ]);

        usersExpect($result['ok'] === true, 'profile update failed');
        usersExpect($result['changed'] === true, 'profile update reported no change');
        usersExpect(!array_key_exists('user', $result), 'profile response leaked a user object');
        usersExpect(!array_key_exists('email', $result), 'profile response leaked e-mail');

        $after = usersSnapshot($ids['profile']);

        usersExpect($after['first_name'] === 'طالب', 'first_name was not updated');
        usersExpect($after['last_name'] === 'محدث', 'last_name was not updated');
        usersExpect($after['phone'] === '+20 100 200 3000', 'phone was not updated');
        usersExpect($after['bio'] === 'Profile updated', 'bio was not updated');
        usersExpect($after['email'] === $before['email'], 'email was changed');
        usersExpect($after['role_id'] === $before['role_id'], 'role was changed through profile');
        usersExpect($after['status'] === $before['status'], 'status was changed through profile');
        usersExpect($after['password_hash'] === $before['password_hash'], 'password hash was changed');
        usersExpect($after['session_version'] === $before['session_version'], 'profile bumped session_version');

        $audit = usersAuditRow($ids['profile'], AdminAudit::USER_PROFILE_UPDATE);
        usersExpect($audit !== null, 'profile audit missing');
        usersExpect((int) $audit['actor_user_id'] === $ids['adminActor'], 'profile audit actor mismatch');

        $metadata = json_decode((string) $audit['metadata'], true);
        usersExpect(is_array($metadata), 'profile audit metadata is not JSON');

        $fields = $metadata['fields'];
        sort($fields, SORT_STRING);
        usersExpect(
            $fields === ['bio', 'first_name', 'last_name', 'phone'],
            'profile audit fields mismatch'
        );
        usersExpect((string) $audit['ip'] === '', 'CLI profile audit stored an IP');
        usersExpect(usersAuditCount($ids['profile']) === $auditBefore + 1, 'profile audit count mismatch');

        return 'four fields';
    });

    usersCheck('Profile ignores e-mail-only input and supports partial updates', static function () use (
        $ids
    ) {
        usersSetSessionVersion($ids['adminActor']);

        $before      = usersSnapshot($ids['profile']);
        $auditBefore = usersAuditCount($ids['profile']);

        $emailOnly = AdminUsers::updateProfile($ids['adminActor'], $ids['profile'], [
            'email' => 'email-only@example.test',
        ]);

        usersExpect($emailOnly['ok'] === true, 'e-mail-only update failed');
        usersExpect($emailOnly['changed'] === false, 'e-mail-only update was treated as a change');
        usersExpect(usersSnapshot($ids['profile']) === $before, 'e-mail-only input changed the row');
        usersExpect(usersAuditCount($ids['profile']) === $auditBefore, 'e-mail-only input audited');

        $partial = AdminUsers::updateProfile($ids['adminActor'], $ids['profile'], [
            'first_name' => 'PartialOnly',
        ]);

        usersExpect($partial['ok'] === true && $partial['changed'] === true, 'partial update failed');

        $after = usersSnapshot($ids['profile']);
        usersExpect($after['first_name'] === 'PartialOnly', 'partial first_name mismatch');
        usersExpect($after['last_name'] === $before['last_name'], 'partial update changed last_name');
        usersExpect($after['phone'] === $before['phone'], 'partial update changed phone');
        usersExpect($after['bio'] === $before['bio'], 'partial update changed bio');
        usersExpect($after['email'] === $before['email'], 'partial update changed email');

        $audit = usersAuditRow($ids['profile'], AdminAudit::USER_PROFILE_UPDATE);
        $metadata = json_decode((string) $audit['metadata'], true);
        usersExpect($metadata['fields'] === ['first_name'], 'partial audit fields mismatch');

        return 'partial';
    });

    usersCheck('Profile validation and no-op do not write or audit', static function () use ($ids) {
        usersSetSessionVersion($ids['adminActor']);

        $before      = usersSnapshot($ids['profile']);
        $auditBefore = usersAuditCount($ids['profile']);

        $invalidName = AdminUsers::updateProfile($ids['adminActor'], $ids['profile'], [
            'first_name' => 'A',
        ]);
        usersExpect($invalidName['reason'] === 'validation', 'short name was accepted');
        usersExpect(isset($invalidName['errors']['first_name']), 'short name error missing');

        $invalidPhone = AdminUsers::updateProfile($ids['adminActor'], $ids['profile'], [
            'phone' => 'abc',
        ]);
        usersExpect($invalidPhone['reason'] === 'validation', 'invalid phone was accepted');

        $invalidBio = AdminUsers::updateProfile($ids['adminActor'], $ids['profile'], [
            'bio' => str_repeat('x', 501),
        ]);
        usersExpect($invalidBio['reason'] === 'validation', 'oversized bio was accepted');

        $invalidShape = AdminUsers::updateProfile($ids['adminActor'], $ids['profile'], [
            'first_name' => ['bad'],
        ]);
        usersExpect($invalidShape['reason'] === 'validation', 'array name was accepted');

        usersExpect(usersSnapshot($ids['profile']) === $before, 'invalid profile changed the row');
        usersExpect(usersAuditCount($ids['profile']) === $auditBefore, 'invalid profile audited');

        $noChange = AdminUsers::updateProfile($ids['adminActor'], $ids['profile'], [
            'first_name' => $before['first_name'],
            'last_name'  => $before['last_name'],
            'phone'      => $before['phone'],
            'bio'        => $before['bio'],
        ]);

        usersExpect($noChange['ok'] === true && $noChange['changed'] === false, 'no-op was not a no-op');
        usersExpect(usersSnapshot($ids['profile']) === $before, 'no-op changed the row');
        usersExpect(usersAuditCount($ids['profile']) === $auditBefore, 'no-op audited');

        $empty = AdminUsers::updateProfile($ids['adminActor'], $ids['profile'], [
            'phone' => '   ',
            'bio'   => '   ',
        ]);
        usersExpect($empty['ok'] === true && $empty['changed'] === true, 'empty phone/bio update failed');

        $cleared = usersSnapshot($ids['profile']);
        usersExpect($cleared['phone'] === null, 'empty phone was not stored as null');
        usersExpect($cleared['bio'] === null, 'empty bio was not stored as null');

        return '4 rejected';
    });

    // ----------------------------------------------------------------- role

    usersCheck('Admin changes a lower role and bumps session_version once', static function () use (
        $ids,
        $roleIds
    ) {
        $beforeVersion = usersSetSessionVersion($ids['adminActor']);
        $before        = usersSnapshot($ids['role']);
        $auditBefore   = usersAuditCount($ids['role'], AdminAudit::USER_ROLE_UPDATE);
        $tokens        = usersSeedResetTokens($ids['role'], 2);

        $result = AdminUsers::changeRole($ids['adminActor'], $ids['role'], 'instructor');

        usersExpect($result['ok'] === true && $result['changed'] === true, 'role change failed');
        usersExpect(!array_key_exists('user', $result), 'role response leaked a user object');
        usersExpect(!array_key_exists('email', $result), 'role response leaked e-mail');

        $after = usersSnapshot($ids['role']);
        usersExpect($after['role_id'] === $roleIds['instructor'], 'role id was not updated');
        usersExpect(
            $after['session_version'] === $before['session_version'] + 1,
            'role change did not bump session_version exactly once'
        );

        $audit = usersAuditRow($ids['role'], AdminAudit::USER_ROLE_UPDATE);
        usersExpect($audit !== null, 'role audit missing');
        usersExpect((int) $audit['actor_user_id'] === $ids['adminActor'], 'role audit actor mismatch');

        $metadata = json_decode((string) $audit['metadata'], true);
        usersExpect($metadata['old_role'] === 'student', 'old role metadata mismatch');
        usersExpect($metadata['new_role'] === 'instructor', 'new role metadata mismatch');
        usersExpect(
            usersAuditCount($ids['role'], AdminAudit::USER_ROLE_UPDATE) === $auditBefore + 1,
            'role audit count mismatch'
        );

        usersExpect(usersUnusedResetTokenCount($ids['role']) === 0, 'role change left unused reset tokens');

        foreach ($tokens as $token) {
            usersExpect(PasswordReset::findValid($token) === null, 'role change kept a reset token valid');
        }

        $noOpTokens = usersSeedResetTokens($ids['role'], 1);
        $noOp = AdminUsers::changeRole($ids['adminActor'], $ids['role'], 'instructor');
        usersExpect($noOp['ok'] === true && $noOp['changed'] === false, 'same-role no-op failed');
        usersExpect(usersSnapshot($ids['role']) === $after, 'same-role no-op changed the row');
        usersExpect(
            usersAuditCount($ids['role'], AdminAudit::USER_ROLE_UPDATE) === $auditBefore + 1,
            'same-role no-op audited'
        );
        usersExpect(
            usersUnusedResetTokenCount($ids['role']) === 1
                && PasswordReset::findValid($noOpTokens[0]) !== null,
            'same-role no-op invalidated reset tokens'
        );

        return 'instructor +1; 2 revoked; no-op kept 1';
    });

    usersCheck('Role assignment rules reject admin and super_admin', static function () use ($ids) {
        usersSetSessionVersion($ids['adminActor']);

        $before      = usersSnapshot($ids['role']);
        $auditBefore = usersAuditCount($ids['role'], AdminAudit::USER_ROLE_UPDATE);

        foreach (['admin', 'super_admin', 'not_a_role'] as $roleName) {
            $result = AdminUsers::changeRole($ids['adminActor'], $ids['role'], $roleName);
            usersExpect($result['ok'] === false, 'forbidden role was accepted: ' . $roleName);
            usersExpect($result['reason'] === 'invalid_role', 'wrong reason for role ' . $roleName);
        }

        usersExpect(usersSnapshot($ids['role']) === $before, 'invalid role changed the row');
        usersExpect(
            usersAuditCount($ids['role'], AdminAudit::USER_ROLE_UPDATE) === $auditBefore,
            'invalid role audited'
        );

        return '3 rejected';
    });

    usersCheck('Super changes a lower role and cannot create super_admin', static function () use (
        $ids,
        $roleIds
    ) {
        usersSetSessionVersion($ids['superActor']);
        $before = usersSnapshot($ids['roleSuper']);
        $setupTokens = usersSeedResetTokens($ids['roleSuper'], 1);

        $result = AdminUsers::changeRole($ids['superActor'], $ids['roleSuper'], 'admin');
        usersExpect($result['ok'] === true && $result['changed'] === true, 'super role change failed');

        $after = usersSnapshot($ids['roleSuper']);
        usersExpect($after['role_id'] === $roleIds['admin'], 'super role id mismatch');
        usersExpect(
            $after['session_version'] === $before['session_version'] + 1,
            'super role change did not bump session_version'
        );
        usersExpect(
            PasswordReset::findValid($setupTokens[0]) === null,
            'admin promotion left the old setup link valid'
        );

        $audit = usersAuditRow($ids['roleSuper'], AdminAudit::USER_ROLE_UPDATE);
        usersExpect((int) $audit['actor_user_id'] === $ids['superActor'], 'super audit actor mismatch');
        $metadata = json_decode((string) $audit['metadata'], true);
        usersExpect($metadata['old_role'] === 'student', 'super old role mismatch');
        usersExpect($metadata['new_role'] === 'admin', 'super new role mismatch');

        $rejectedTokens = usersSeedResetTokens($ids['roleSuper'], 1);
        $superRole = AdminUsers::changeRole($ids['superActor'], $ids['roleSuper'], 'super_admin');
        usersExpect($superRole['ok'] === false, 'super_admin role was assigned');
        usersExpect($superRole['reason'] === 'invalid_role', 'super_admin reason mismatch');

        usersExpect(usersSnapshot($ids['roleSuper']) === $after, 'rejected super_admin changed the row');
        usersExpect(
            PasswordReset::findValid($rejectedTokens[0]) !== null,
            'rejected super_admin invalidated a setup link'
        );

        return 'admin +1; setup link revoked; rejected kept 1';
    });

    usersCheck('No-op and stale role writes do not write', static function () use ($ids) {
        usersSetSessionVersion($ids['adminActor']);
        $before = usersSnapshot($ids['role']);

        $noOp = AdminUsers::changeRole($ids['adminActor'], $ids['role'], 'instructor');
        usersExpect($noOp['ok'] === true && $noOp['changed'] === false, 'role no-op failed');
        usersExpect(usersSnapshot($ids['role']) === $before, 'role no-op changed the row');

        $adminVersion = (int) DB::scalar(
            'SELECT session_version FROM nv_users WHERE id = ?',
            [$ids['adminActor']]
        );
        $_SESSION['auth_session_version'] = max(0, $adminVersion - 1);

        $auditBefore = usersAuditCount($ids['role'], AdminAudit::USER_ROLE_UPDATE);
        $stale       = AdminUsers::changeRole($ids['adminActor'], $ids['role'], 'student');

        usersExpect($stale['ok'] === false, 'stale role change was accepted');
        usersExpect($stale['reason'] === 'stale_session', 'stale role reason mismatch');
        usersExpect(usersSnapshot($ids['role']) === $before, 'stale role change wrote the row');
        usersExpect(
            usersAuditCount($ids['role'], AdminAudit::USER_ROLE_UPDATE) === $auditBefore,
            'stale role change audited'
        );

        usersSetSessionVersion($ids['adminActor']);

        return 'stale';
    });

    // --------------------------------------------------------------- status

    usersCheck('Status changes bump session_version and audit each transition', static function () use (
        $ids
    ) {
        usersSetSessionVersion($ids['adminActor']);
        $before = usersSnapshot($ids['status']);
        $suspendTokens = usersSeedResetTokens($ids['status'], 2);

        $suspend = AdminUsers::suspend($ids['adminActor'], $ids['status']);
        usersExpect($suspend['ok'] === true && $suspend['changed'] === true, 'suspend failed');
        usersExpect(!array_key_exists('user', $suspend), 'suspend response leaked a user object');

        $suspended = usersSnapshot($ids['status']);
        usersExpect($suspended['status'] === 'suspended', 'status was not suspended');
        usersExpect(
            $suspended['session_version'] === $before['session_version'] + 1,
            'suspend did not bump session_version exactly once'
        );
        usersExpect(usersUnusedResetTokenCount($ids['status']) === 0, 'suspend left unused reset tokens');
        foreach ($suspendTokens as $token) {
            usersExpect(PasswordReset::findValid($token) === null, 'suspend kept a reset token valid');
        }

        $suspendAudit = usersAuditRow($ids['status'], AdminAudit::USER_STATUS_SUSPEND);
        usersExpect($suspendAudit !== null, 'suspend audit missing');
        $metadata = json_decode((string) $suspendAudit['metadata'], true);
        usersExpect($metadata['old_status'] === 'active', 'suspend old status mismatch');
        usersExpect($metadata['new_status'] === 'suspended', 'suspend new status mismatch');

        $suspendedOnly = usersSeedResetTokens($ids['status'], 1);
        $suspendNoOpState = usersResetTokenState($ids['status']);
        $noOp = AdminUsers::suspend($ids['adminActor'], $ids['status']);
        usersExpect($noOp['ok'] === true && $noOp['changed'] === false, 'suspend no-op failed');
        usersExpect(usersSnapshot($ids['status']) === $suspended, 'suspend no-op changed the row');
        usersExpect(
            usersUnusedResetTokenCount($ids['status']) === 1
                && usersResetTokenState($ids['status']) === $suspendNoOpState,
            'suspend no-op invalidated reset tokens'
        );

        $activate = AdminUsers::activate($ids['adminActor'], $ids['status']);
        usersExpect($activate['ok'] === true && $activate['changed'] === true, 'activate failed');

        $active = usersSnapshot($ids['status']);
        usersExpect($active['status'] === 'active', 'status was not activated');
        usersExpect(
            $active['session_version'] === $before['session_version'] + 2,
            'activate did not bump session_version exactly once'
        );
        usersExpect(usersUnusedResetTokenCount($ids['status']) === 0, 'activate left unused reset tokens');
        foreach ($suspendTokens as $token) {
            usersExpect(PasswordReset::findValid($token) === null, 'reactivation revived an old reset token');
        }
        $revivedRow = DB::fetch(
            'SELECT used_at FROM nv_password_resets WHERE token_hash = ?',
            [hash('sha256', $suspendedOnly[0])]
        );
        usersExpect(
            $revivedRow !== null && $revivedRow['used_at'] !== null,
            'reactivation revived a token issued while suspended'
        );

        $activateAudit = usersAuditRow($ids['status'], AdminAudit::USER_STATUS_ACTIVATE);
        usersExpect($activateAudit !== null, 'activate audit missing');
        $metadata = json_decode((string) $activateAudit['metadata'], true);
        usersExpect($metadata['old_status'] === 'suspended', 'activate old status mismatch');
        usersExpect($metadata['new_status'] === 'active', 'activate new status mismatch');

        $activeOnly = usersSeedResetTokens($ids['status'], 1);
        $noOp = AdminUsers::activate($ids['adminActor'], $ids['status']);
        usersExpect($noOp['ok'] === true && $noOp['changed'] === false, 'activate no-op failed');
        usersExpect(usersSnapshot($ids['status']) === $active, 'activate no-op changed the row');
        usersExpect(
            usersUnusedResetTokenCount($ids['status']) === 1
                && PasswordReset::findValid($activeOnly[0]) !== null,
            'activate no-op invalidated reset tokens'
        );

        return '+2; suspend revoked 2; no-op kept 1; activate revoked 1; no revival';
    });

    usersCheck('Invalid state and denied status writes do not write', static function () use ($ids) {
        DB::execute('UPDATE nv_users SET status = ? WHERE id = ?', ['pending', $ids['pending']]);
        usersSetSessionVersion($ids['adminActor']);

        $pending = usersSnapshot($ids['pending']);
        $auditBefore = usersAuditCount($ids['pending']);

        $invalid = AdminUsers::activate($ids['adminActor'], $ids['pending']);
        usersExpect($invalid['ok'] === false, 'invalid state was accepted');
        usersExpect($invalid['reason'] === 'invalid_state', 'invalid state reason mismatch');
        usersExpect(usersSnapshot($ids['pending']) === $pending, 'invalid state changed the row');
        usersExpect(usersAuditCount($ids['pending']) === $auditBefore, 'invalid state audited');

        $denied = [
            ['self', $ids['adminActor'], $ids['adminActor']],
            ['peer', $ids['adminActor'], $ids['adminPeer']],
            ['super', $ids['adminActor'], $ids['superPeer']],
            ['super peer', $ids['superActor'], $ids['superPeer']],
            ['instructor', $ids['instructor'], $ids['status']],
        ];

        foreach ($denied as [$label, $actorId, $targetId]) {
            usersSetSessionVersion($actorId);
            $before = usersSnapshot($targetId);
            $audit  = usersAuditCount($targetId);

            $result = AdminUsers::suspend($actorId, $targetId);

            usersExpect($result['ok'] === false, 'denied status write passed: ' . $label);
            usersExpect($result['reason'] === 'forbidden', 'wrong reason for ' . $label);
            usersExpect(usersSnapshot($targetId) === $before, 'denied status changed ' . $label);
            usersExpect(usersAuditCount($targetId) === $audit, 'denied status audited ' . $label);
        }

        return 'invalid + 5 denied';
    });

    usersCheck('Stale actor sessions are rejected before any write', static function () use ($ids) {
        $before      = usersSnapshot($ids['stale']);
        $auditBefore = usersAuditCount($ids['stale']);

        $adminVersion = (int) DB::scalar(
            'SELECT session_version FROM nv_users WHERE id = ?',
            [$ids['adminActor']]
        );
        $_SESSION['auth_session_version'] = max(0, $adminVersion - 1);

        $profile = AdminUsers::updateProfile($ids['adminActor'], $ids['stale'], [
            'first_name' => 'Stale',
        ]);
        usersExpect($profile['ok'] === false, 'stale profile write was accepted');
        usersExpect($profile['reason'] === 'stale_session', 'stale profile reason mismatch');

        unset($_SESSION['auth_session_version']);
        $status = AdminUsers::suspend($ids['adminActor'], $ids['stale']);
        usersExpect($status['ok'] === false, 'session-less status write was accepted');
        usersExpect($status['reason'] === 'stale_session', 'session-less reason mismatch');

        usersExpect(usersSnapshot($ids['stale']) === $before, 'stale write changed the row');
        usersExpect(usersAuditCount($ids['stale']) === $auditBefore, 'stale write audited');

        usersSetSessionVersion($ids['adminActor']);

        return '2 denied';
    });

    usersCheck('Session version must be present, integer and positive', static function () use ($ids) {
        $target      = $ids['stale'];
        $before      = usersSnapshot($target);
        $auditBefore = usersAuditCount($target);

        $cases = [
            ['missing', null, false],
            ['zero', 0, true],
            ['negative', -1, true],
            ['invalid string', 'not-a-version', true],
            ['float', 1.5, true],
            ['array', [1], true],
            ['boolean', true, true],
        ];

        foreach ($cases as $case) {
            [$label, $value, $set] = $case;

            unset($_SESSION['auth_session_version']);

            if ($set) {
                $_SESSION['auth_session_version'] = $value;
            }

            $result = AdminUsers::suspend($ids['adminActor'], $target);

            usersExpect($result['ok'] === false, 'invalid session was accepted: ' . $label);
            usersExpect(
                $result['reason'] === 'stale_session',
                'wrong rejection reason for ' . $label
            );
            usersExpect(usersSnapshot($target) === $before, 'invalid session changed ' . $label);
            usersExpect(usersAuditCount($target) === $auditBefore, 'invalid session audited ' . $label);
        }

        usersSetSessionVersion($ids['adminActor']);

        return count($cases) . ' rejected';
    });

    usersCheck('A role change invalidates only the target old session end-to-end', static function () use (
        $ids,
        $roleIds
    ) {
        $target      = $ids['sessionTarget'];
        $before      = usersSnapshot($target);
        $actorBefore = usersSnapshot($ids['adminActor']);
        $auditBefore = usersAuditCount($target);

        usersSetSessionVersion($ids['adminActor']);

        Auth::refresh();
        $_SESSION['auth_user_id']         = $target;
        $_SESSION['auth_session_version'] = $before['session_version'];
        $_SESSION['auth_started_at']      = time();
        $_SESSION['auth_last_seen']       = time();

        $targetUser = Auth::user();
        usersExpect(
            $targetUser !== null && (int) $targetUser['id'] === $target,
            'target session was not valid before the role change'
        );

        $result = AdminUsers::changeRole($ids['adminActor'], $target, 'instructor');
        usersExpect($result['ok'] === true && $result['changed'] === true, 'role change failed');

        $after      = usersSnapshot($target);
        $actorAfter = usersSnapshot($ids['adminActor']);

        usersExpect($after['role_id'] === $roleIds['instructor'], 'target role was not changed');
        usersExpect(
            $after['session_version'] === $before['session_version'] + 1,
            'target session was not invalidated exactly once'
        );
        usersExpect(
            $actorAfter['session_version'] === $actorBefore['session_version'],
            'actor session version changed'
        );
        usersExpect(usersAuditCount($target) === $auditBefore + 1, 'role audit count mismatch');

        Auth::refresh();
        $_SESSION['auth_user_id']         = $target;
        $_SESSION['auth_session_version'] = $before['session_version'];
        $_SESSION['auth_started_at']      = time();
        $_SESSION['auth_last_seen']       = time();

        usersExpect(Auth::user() === null, 'old target session was accepted after the role change');

        Auth::refresh();
        $_SESSION['auth_user_id']         = $ids['adminActor'];
        $_SESSION['auth_session_version'] = $actorAfter['session_version'];
        $_SESSION['auth_started_at']      = time();
        $_SESSION['auth_last_seen']       = time();

        $actorUser = Auth::user();
        usersExpect(
            $actorUser !== null && (int) $actorUser['id'] === $ids['adminActor'],
            'actor session was invalidated'
        );

        Auth::refresh();
        unset(
            $_SESSION['auth_user_id'],
            $_SESSION['auth_session_version'],
            $_SESSION['auth_started_at'],
            $_SESSION['auth_last_seen']
        );

        return 'target +1, actor intact';
    });

    // ---------------------------------------------------------------- audit

    usersCheck('Audit failures roll back profile, role and status writes', static function () use (
        $ids
    ) {
        if (!usersCanCreateTrigger()) {
            throw new UsersSkip('TRIGGER privilege unavailable; audit rollback test skipped.');
        }

        usersSetSessionVersion($ids['adminActor']);

        $profileBefore = usersSnapshot($ids['rollbackProfile']);
        $roleBefore    = usersSnapshot($ids['rollbackRole']);
        $statusBefore  = usersSnapshot($ids['rollbackStatus']);
        $roleTokens    = usersSeedResetTokens($ids['rollbackRole'], 2);
        $statusTokens  = usersSeedResetTokens($ids['rollbackStatus'], 1);
        $roleTokenState   = usersResetTokenState($ids['rollbackRole']);
        $statusTokenState = usersResetTokenState($ids['rollbackStatus']);

        DB::execute('DROP TRIGGER IF EXISTS trg_phase3_users_audit_fail');
        DB::execute(
            "CREATE TRIGGER trg_phase3_users_audit_fail
             BEFORE INSERT ON nv_activity_log
             FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'phase3 users audit failure'"
        );

        try {
            usersExpectThrowsType(
                static fn () => AdminUsers::updateProfile(
                    $ids['adminActor'],
                    $ids['rollbackProfile'],
                    ['first_name' => 'Rollback']
                ),
                PDOException::class,
                'profile audit failure did not propagate'
            );

            usersExpectThrowsType(
                static fn () => AdminUsers::changeRole(
                    $ids['adminActor'],
                    $ids['rollbackRole'],
                    'instructor'
                ),
                PDOException::class,
                'role audit failure did not propagate'
            );

            usersExpectThrowsType(
                static fn () => AdminUsers::suspend(
                    $ids['adminActor'],
                    $ids['rollbackStatus']
                ),
                PDOException::class,
                'status audit failure did not propagate'
            );
        } finally {
            DB::execute('DROP TRIGGER IF EXISTS trg_phase3_users_audit_fail');
        }

        usersExpect(usersSnapshot($ids['rollbackProfile']) === $profileBefore, 'profile rollback failed');
        usersExpect(usersSnapshot($ids['rollbackRole']) === $roleBefore, 'role rollback failed');
        usersExpect(usersSnapshot($ids['rollbackStatus']) === $statusBefore, 'status rollback failed');

        usersExpect(
            usersResetTokenState($ids['rollbackRole']) === $roleTokenState,
            'role rollback changed reset token state'
        );
        usersExpect(
            usersResetTokenState($ids['rollbackStatus']) === $statusTokenState,
            'status rollback changed reset token state'
        );
        foreach ($roleTokens as $token) {
            usersExpect(PasswordReset::findValid($token) !== null, 'role rollback revoked a reset token');
        }
        foreach ($statusTokens as $token) {
            usersExpect(PasswordReset::findValid($token) !== null, 'status rollback revoked a reset token');
        }

        usersExpect(usersAuditCount($ids['rollbackProfile']) === 0, 'profile rollback left an audit row');
        usersExpect(usersAuditCount($ids['rollbackRole']) === 0, 'role rollback left an audit row');
        usersExpect(usersAuditCount($ids['rollbackStatus']) === 0, 'status rollback left an audit row');

        return '3 rolled back; tokens restored';
    });

    usersCheck('Audit rows contain no secrets, e-mail or IP addresses', static function () use (
        $prefix,
        $ids,
        $emails
    ) {
        $rows = DB::fetchAll(
            'SELECT action, metadata, ip
             FROM nv_activity_log
             WHERE actor_user_id IN (SELECT id FROM nv_users WHERE email LIKE ?)
                OR (target_type = ? AND target_id IN (SELECT id FROM nv_users WHERE email LIKE ?))',
            [$prefix . '%', 'user', $prefix . '%']
        );

        usersExpect($rows !== [], 'no fixture audit rows found');

        $haystack = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        usersExpect(is_string($haystack), 'could not encode audit rows');

        foreach (array_values($emails) as $email) {
            usersExpect(!str_contains($haystack, $email), 'e-mail leaked into audit');
        }

        foreach (['$2y$', 'token', 'session_id', 'csrf', 'hacked-hash'] as $secret) {
            usersExpect(!str_contains($haystack, $secret), 'secret leaked into audit: ' . $secret);
        }

        foreach ($rows as $row) {
            usersExpect((string) $row['ip'] === '', 'CLI audit stored an IP address');
        }

        return count($rows) . ' rows clean';
    });

    // ------------------------------------------------- token lifecycle (M3)

    usersCheck('Password change invalidates all reset tokens only on a real change', static function () use (
        $ids
    ) {
        $target = $ids['passwordLifecycle'];
        $seed   = 'LifecycleSeed12345';
        $next   = 'LifecycleNext12345';

        DB::execute(
            'UPDATE nv_users SET password_hash = ?, session_version = 0 WHERE id = ?',
            [PasswordPolicy::hash($seed), $target]
        );

        $before = usersSnapshot($target);
        $tokens = usersSeedResetTokens($target, 2);

        $wrong = Auth::changePassword($target, 'WrongCurrent12345', $next, $next);
        usersExpect($wrong['ok'] === false, 'wrong current password was accepted');
        usersExpect(
            ($wrong['errors']['current_password'] ?? null) === 'current_password',
            'wrong current password reason mismatch'
        );
        usersExpect(usersSnapshot($target) === $before, 'wrong current password changed the row');
        usersExpect(usersUnusedResetTokenCount($target) === 2, 'wrong current password invalidated tokens');
        foreach ($tokens as $token) {
            usersExpect(PasswordReset::findValid($token) !== null, 'wrong current password revoked a token');
        }

        $same = Auth::changePassword($target, $seed, $seed, $seed);
        usersExpect($same['ok'] === false, 'same password was accepted');
        usersExpect(
            ($same['errors']['new_password'] ?? null) === 'password_same',
            'same password reason mismatch'
        );
        usersExpect(usersSnapshot($target) === $before, 'same password changed the row');
        usersExpect(usersUnusedResetTokenCount($target) === 2, 'same password invalidated tokens');

        $ok = Auth::changePassword($target, $seed, $next, $next);
        usersExpect($ok['ok'] === true, 'password change failed');

        $after = usersSnapshot($target);
        usersExpect(
            $after['session_version'] === $before['session_version'] + 1,
            'password change did not bump session_version exactly once'
        );
        usersExpect(password_verify($next, (string) $after['password_hash']), 'new password does not verify');
        usersExpect(!password_verify($seed, (string) $after['password_hash']), 'old password survived');
        usersExpect(usersUnusedResetTokenCount($target) === 0, 'password change left unused reset tokens');
        foreach ($tokens as $token) {
            usersExpect(PasswordReset::findValid($token) === null, 'password change kept a reset token valid');
        }

        return 'wrong/same kept 2; success revoked 2';
    });

    usersCheck('Password change rolls back when reset token invalidation fails', static function () use (
        $ids
    ) {
        if (!usersCanCreateTrigger()) {
            throw new UsersSkip('TRIGGER privilege unavailable; token rollback test skipped.');
        }

        $target = $ids['rollbackProfile'];
        $seed   = 'RollbackSeed12345';
        $next   = 'RollbackNext12345';
        $trigger = 'trg_phase3_m3_tokens_fail';

        DB::execute('UPDATE nv_users SET password_hash = ? WHERE id = ?', [PasswordPolicy::hash($seed), $target]);

        $before     = usersSnapshot($target);
        $tokens     = usersSeedResetTokens($target, 2);
        $tokenState = usersResetTokenState($target);

        DB::execute('DROP TRIGGER IF EXISTS ' . $trigger);
        DB::execute(
            "CREATE TRIGGER " . $trigger . "
             BEFORE UPDATE ON nv_password_resets
             FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'phase3 m3 token invalidation failure'"
        );

        try {
            usersExpectThrowsType(
                static fn () => Auth::changePassword($target, $seed, $next, $next),
                PDOException::class,
                'token invalidation failure did not propagate'
            );
        } finally {
            DB::execute('DROP TRIGGER IF EXISTS ' . $trigger);
        }

        usersExpect(usersSnapshot($target) === $before, 'token invalidation failure kept the password change');
        usersExpect(
            usersResetTokenState($target) === $tokenState,
            'token invalidation failure changed reset token state'
        );
        foreach ($tokens as $token) {
            usersExpect(PasswordReset::findValid($token) !== null, 'failed change revoked a reset token');
        }
        usersExpect(!DB::connection()->inTransaction(), 'failed change left a transaction open');

        return 'password/version/tokens rolled back';
    });

    // ------------------------------------------------------------ permissions

    usersCheck('Write authorization ignores the Auth permission cache', static function () use (
        $ids,
        $roleIds,
        $permissionIds,
        $baselinePermissions,
        $emails
    ) {
        usersSetSessionVersion($ids['adminActor']);

        $userProperty        = new ReflectionProperty(Auth::class, 'user');
        $resolvedProperty    = new ReflectionProperty(Auth::class, 'resolved');
        $permissionsProperty = new ReflectionProperty(Auth::class, 'permissions');

        $userProperty->setAccessible(true);
        $resolvedProperty->setAccessible(true);
        $permissionsProperty->setAccessible(true);

        $before      = usersSnapshot($ids['read']);
        $auditBefore = usersAuditCount($ids['read']);

        try {
            $userProperty->setValue(null, [
                'id'            => $ids['adminActor'],
                'role_id'       => $roleIds['admin'],
                'role_name'     => 'admin',
                'role_label_ar' => 'مدير',
                'role_label_en' => 'Admin',
                'status'        => 'active',
            ]);
            $resolvedProperty->setValue(null, true);
            $permissionsProperty->setValue(null, [
                'admin.access',
                'users.view',
                'users.manage',
            ]);

            usersExpect(Auth::can('users.manage'), 'Auth cache fixture is not stale');

            DB::execute(
                'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
                [$roleIds['admin'], $permissionIds['users.manage']]
            );

            $assignable = AdminUsers::assignableRoles($ids['adminActor']);
            usersExpect($assignable['ok'] === false, 'Auth cache granted assignable roles');
            usersExpect($assignable['reason'] === 'forbidden', 'assignable reason mismatch');

            $write = AdminUsers::updateProfile($ids['adminActor'], $ids['read'], [
                'first_name' => 'Cached',
            ]);
            usersExpect($write['ok'] === false, 'Auth cache granted a write');
            usersExpect($write['reason'] === 'forbidden', 'cached write reason mismatch');

            $read = AdminUsers::paginate($ids['adminActor'], ['search' => $emails['read']]);
            usersExpect($read['ok'] === true, 'users.view was lost with users.manage');

            usersExpect(usersSnapshot($ids['read']) === $before, 'cached write changed the target');
            usersExpect(usersAuditCount($ids['read']) === $auditBefore, 'cached write audited');
        } finally {
            usersRestoreRolePermissions($roleIds['admin'], $baselinePermissions[$roleIds['admin']]);
            $userProperty->setValue(null, null);
            $resolvedProperty->setValue(null, false);
            $permissionsProperty->setValue(null, []);
            Auth::refresh();
        }

        return 'DB only';
    });

    usersCheck('Permissions are re-read after the actor role lock', static function () use (
        $ids,
        $roleIds,
        $permissionIds,
        $baselinePermissions,
        $suffix
    ) {
        usersSetSessionVersion($ids['adminActor']);

        $before      = usersSnapshot($ids['lock']);
        $auditBefore = usersAuditCount($ids['lock']);

        $ready  = NV_BASE_PATH . '/storage/temp/phase3.users.lock.' . $suffix . '.ready';
        $roleId = $roleIds['admin'];
        $permId = $permissionIds['users.manage'];

        if (is_file($ready)) {
            unlink($ready);
        }

        $code = 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
            . '$pdo = App\\Core\\Database::connection();'
            . '$pdo->beginTransaction();'
            . '$pdo->prepare("SELECT id FROM nv_roles WHERE id = ? FOR UPDATE")->execute([' . $roleId . ']);'
            . '$pdo->prepare("DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?")'
            . '->execute([' . $roleId . ', ' . $permId . ']);'
            . 'file_put_contents(' . var_export($ready, true) . ', "ready");'
            . 'usleep(1500000);'
            . '$pdo->commit();'
            . 'echo json_encode(["ok" => true]);';

        $process = null;
        $pipes   = [];

        try {
            [$process, $pipes] = usersOpenProcess($code);

            $deadline = microtime(true) + 5;
            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(20000);
            }

            usersExpect(is_file($ready), 'lock helper did not become ready');

            $start  = microtime(true);
            $result = AdminUsers::changeRole($ids['adminActor'], $ids['lock'], 'instructor');
            $waited = microtime(true) - $start;

            usersExpect($result['ok'] === false, 'write passed while users.manage was being revoked');
            usersExpect($result['reason'] === 'forbidden', 'lock race reason mismatch');
            usersExpect(
                $waited >= 0.8,
                'write did not wait for the actor role lock (' . round($waited, 3) . 's)'
            );

            $read = AdminUsers::paginate($ids['adminActor'], ['per_page' => 1]);
            usersExpect($read['ok'] === true, 'users.view was lost during the permission race');

            $assignable = AdminUsers::assignableRoles($ids['adminActor']);
            usersExpect($assignable['ok'] === false, 'revoked users.manage remained active');
            usersExpect($assignable['reason'] === 'forbidden', 'revoked assignable reason mismatch');

            $helper = usersReadProcess($process, $pipes);
            $process = null;
            $pipes   = [];

            usersExpect($helper['ok'] === true, 'lock helper failed');
            usersExpect(usersSnapshot($ids['lock']) === $before, 'race write changed the target');
            usersExpect(usersAuditCount($ids['lock']) === $auditBefore, 'race write audited');
        } finally {
            if ($process !== null) {
                usersTerminateProcess($process, $pipes);
            }

            if (is_file($ready)) {
                unlink($ready);
            }

            usersRestoreRolePermissions($roleIds['admin'], $baselinePermissions[$roleIds['admin']]);
            Auth::refresh();
        }

        return 'blocked then denied';
    });

    // ------------------------------------------------------------- concurrency

    usersCheck('Concurrent status writes do not deadlock or double-increment', static function () use (
        $ids
    ) {
        $before = usersSnapshot($ids['concurrency']);

        $helper = 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
            . 'require ' . var_export(NV_BASE_PATH . '/tests/support/admin-test-bypass.php', true) . ';'
            . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 5");'
            . '$_SESSION["auth_session_version"] = (int) App\\Core\\Database::scalar('
            . '"SELECT session_version FROM nv_users WHERE id = ?", [%ACTOR%]);'
            . 'echo json_encode(App\\Services\\AdminUsers::suspend(%ACTOR%, ' . $ids['concurrency'] . '));';

        $first  = null;
        $second = null;

        try {
            $first  = usersOpenProcess(str_replace('%ACTOR%', (string) $ids['adminActor'], $helper));
            $second = usersOpenProcess(str_replace('%ACTOR%', (string) $ids['adminPeer'], $helper));

            $firstResult  = usersReadProcess($first[0], $first[1]);
            $secondResult = usersReadProcess($second[0], $second[1]);
            $first  = null;
            $second = null;

            usersExpect($firstResult['ok'] === true, 'first concurrent suspend failed');
            usersExpect($secondResult['ok'] === true, 'second concurrent suspend failed');

            $after = usersSnapshot($ids['concurrency']);

            usersExpect($after['status'] === 'suspended', 'concurrent status mismatch');
            usersExpect(
                $after['session_version'] === $before['session_version'] + 1,
                'concurrent writes incremented session_version more than once'
            );
            usersExpect(
                usersAuditCount($ids['concurrency'], AdminAudit::USER_STATUS_SUSPEND) >= 1,
                'concurrent suspend was not audited'
            );
        } finally {
            if ($first !== null) {
                usersTerminateProcess($first[0], $first[1]);
            }

            if ($second !== null) {
                usersTerminateProcess($second[0], $second[1]);
            }
        }

        return '2 serialized';
    });

    usersCheck('Reset and setup-link reissue serialize without deadlock', static function () use (
        $ids,
        $roleIds,
        $suffix
    ) {
        $target     = $ids['resetRace'];
        $actor      = $ids['adminActor'];
        $iterations = 15;

        for ($i = 0; $i < $iterations; $i++) {
            $seed = 'RaceSeed12345';
            $next = 'RaceNext' . $i . '12345';

            DB::execute(
                'UPDATE nv_users SET role_id = ?, status = ?, password_hash = ? WHERE id = ?',
                [$roleIds['student'], 'active', PasswordPolicy::hash($seed), $target]
            );

            $token = PasswordReset::createToken($target, 60, '127.0.0.1');
            $before = usersSnapshot($target);
            $auditBefore = usersAuditCount($target, AdminAudit::USER_SETUP_LINK_ISSUED);

            $base    = NV_BASE_PATH . '/storage/temp/phase3.users.reset-race.' . $suffix
                . '.a' . $i;
            $barrier = $base . '.barrier';
            $readyA  = $base . '.readyA';
            $readyB  = $base . '.readyB';
            $files   = [$barrier, $readyA, $readyB];

            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            $resetCode = 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
                . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
                . 'file_put_contents(' . var_export($readyA, true) . ', "ready");'
                . '$deadline = microtime(true) + 5;'
                . 'while (!is_file(' . var_export($barrier, true) . ')) {'
                . '    if (microtime(true) >= $deadline) {'
                . '        echo json_encode(["ok" => false, "message" => "barrier_timeout"]);'
                . '        exit(0);'
                . '    }'
                . '    usleep(10000);'
                . '}'
                . 'try {'
                . '    $result = App\\Services\\PasswordReset::reset('
                . var_export($token, true) . ', ' . var_export($next, true) . ', '
                . var_export($next, true) . ');'
                . '    echo json_encode(["ok" => true, "result" => $result]);'
                . '} catch (\\Throwable $e) {'
                . '    $driver = $e instanceof \\PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;'
                . '    $state = $e instanceof \\PDOException ? (string) ($e->errorInfo[0] ?? "") : "";'
                . '    echo json_encode(["ok" => false, "message" => $e->getMessage(),'
                . '        "driver_code" => $driver, "sqlstate" => $state]);'
                . '}';

            $reissueCode = 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
                . 'require ' . var_export(NV_BASE_PATH . '/tests/support/admin-test-bypass.php', true) . ';'
                . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
                . '$_SESSION["auth_session_version"] = (int) App\\Core\\Database::scalar('
                . '"SELECT session_version FROM nv_users WHERE id = ?", [' . $actor . ']);'
                . 'file_put_contents(' . var_export($readyB, true) . ', "ready");'
                . '$deadline = microtime(true) + 5;'
                . 'while (!is_file(' . var_export($barrier, true) . ')) {'
                . '    if (microtime(true) >= $deadline) {'
                . '        echo json_encode(["ok" => false, "message" => "barrier_timeout"]);'
                . '        exit(0);'
                . '    }'
                . '    usleep(10000);'
                . '}'
                . 'try {'
                . '    $result = App\\Services\\AdminUsers::issueSetupLink(' . $actor . ', ' . $target . ');'
                . '    echo json_encode(["ok" => true, "result" => $result]);'
                . '} catch (\\Throwable $e) {'
                . '    $driver = $e instanceof \\PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;'
                . '    $state = $e instanceof \\PDOException ? (string) ($e->errorInfo[0] ?? "") : "";'
                . '    echo json_encode(["ok" => false, "message" => $e->getMessage(),'
                . '        "driver_code" => $driver, "sqlstate" => $state]);'
                . '}';

            $first  = null;
            $second = null;

            try {
                $first  = usersOpenProcess($resetCode);
                $second = usersOpenProcess($reissueCode);

                $deadline = microtime(true) + 5;

                while ((!is_file($readyA) || !is_file($readyB)) && microtime(true) < $deadline) {
                    usleep(20000);
                }

                usersExpect(
                    is_file($readyA) && is_file($readyB),
                    'reset race helpers did not become ready'
                );

                file_put_contents($barrier, 'go');

                $resetOutcome   = usersReadProcess($first[0], $first[1]);
                $first          = null;
                $reissueOutcome = usersReadProcess($second[0], $second[1]);
                $second         = null;

                usersAssertNoDeadlock($resetOutcome, 'reset worker');
                usersAssertNoDeadlock($reissueOutcome, 'reissue worker');

                $reissueResult = $reissueOutcome['result'] ?? [];
                usersExpect(
                    ($reissueResult['ok'] ?? false) === true,
                    'setup-link reissue failed during reset race'
                );

                $resetResult = $resetOutcome['result'] ?? [];
                $resetOk     = ($resetResult['ok'] ?? false) === true;

                if (!$resetOk) {
                    usersExpect(
                        ($resetResult['errors']['token'] ?? null) === 'token',
                        'reset failed for an unexpected reason'
                    );
                }

                $after = usersSnapshot($target);

                if ($resetOk) {
                    usersExpect(
                        password_verify($next, (string) $after['password_hash']),
                        'winning reset password does not verify'
                    );
                    usersExpect(
                        !password_verify($seed, (string) $after['password_hash']),
                        'seed password survived a winning reset'
                    );
                    usersExpect(
                        $after['session_version'] === $before['session_version'] + 1,
                        'winning reset did not increment session_version exactly once'
                    );
                } else {
                    usersExpect(
                        password_verify($seed, (string) $after['password_hash']),
                        'losing reset changed the password'
                    );
                    usersExpect(
                        $after['session_version'] === $before['session_version'],
                        'losing reset changed session_version'
                    );
                }

                $oldRow = DB::fetch(
                    'SELECT used_at FROM nv_password_resets WHERE token_hash = ?',
                    [hash('sha256', $token)]
                );

                usersExpect(
                    $oldRow !== null && $oldRow['used_at'] !== null,
                    'old reset token was not invalidated'
                );
                usersExpect(
                    PasswordReset::findValid($token) === null,
                    'old reset token is still usable'
                );

                $newToken = (string) ($reissueResult['setup']['token'] ?? '');
                usersExpect(
                    preg_match('/^[a-f0-9]{64}$/', $newToken) === 1,
                    'reissue did not return a token'
                );
                usersExpect(
                    PasswordReset::findValid($newToken) !== null,
                    'reissued token is not usable after the race'
                );
                usersExpect(
                    usersAuditCount($target, AdminAudit::USER_SETUP_LINK_ISSUED) === $auditBefore + 1,
                    'reissue was not audited exactly once'
                );
            } finally {
                if ($first !== null) {
                    usersTerminateProcess($first[0], $first[1]);
                }

                if ($second !== null) {
                    usersTerminateProcess($second[0], $second[1]);
                }

                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
        }

        return $iterations . ' barrier iterations';
    });

    usersCheck('Reset refuses a token invalidated while waiting for the user lock', static function () use (
        $ids,
        $roleIds,
        $suffix
    ) {
        $target = $ids['resetInvalidated'];
        $seed   = 'WaitSeed12345';
        $next   = 'WaitNext12345';

        DB::execute(
            'UPDATE nv_users SET role_id = ?, status = ?, password_hash = ? WHERE id = ?',
            [$roleIds['student'], 'active', PasswordPolicy::hash($seed), $target]
        );

        $token = PasswordReset::createToken($target, 60, '127.0.0.1');
        $before = usersSnapshot($target);

        $base   = NV_BASE_PATH . '/storage/temp/phase3.users.reset-race.' . $suffix . '.b1';
        $ready  = $base . '.ready';
        $files  = [$ready];

        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $helperCode = 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
            . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
            . '$pdo = App\\Core\\Database::connection();'
            . '$pdo->beginTransaction();'
            . 'try {'
            . '    App\\Core\\Database::fetch("SELECT id FROM nv_users WHERE id = ? FOR UPDATE", [' . $target . ']);'
            . '    App\\Core\\Database::execute('
            . '"UPDATE nv_password_resets SET used_at = NOW() WHERE token_hash = ? AND used_at IS NULL", '
            . '[' . var_export(hash('sha256', $token), true) . ']);'
            . '    file_put_contents(' . var_export($ready, true) . ', "ready");'
            . '    usleep(2000000);'
            . '    $pdo->commit();'
            . '    echo json_encode(["ok" => true]);'
            . '} catch (\\Throwable $e) {'
            . '    if ($pdo->inTransaction()) { $pdo->rollBack(); }'
            . '    $driver = $e instanceof \\PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;'
            . '    $state = $e instanceof \\PDOException ? (string) ($e->errorInfo[0] ?? "") : "";'
            . '    echo json_encode(["ok" => false, "message" => $e->getMessage(),'
            . '        "driver_code" => $driver, "sqlstate" => $state]);'
            . '}';

        $resetCode = 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
            . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
            . 'try {'
            . '    $start = microtime(true);'
            . '    $result = App\\Services\\PasswordReset::reset('
            . var_export($token, true) . ', ' . var_export($next, true) . ', '
            . var_export($next, true) . ');'
            . '    $end = microtime(true);'
            . '    echo json_encode(["ok" => true, "result" => $result, "start" => $start, "end" => $end]);'
            . '} catch (\\Throwable $e) {'
            . '    $driver = $e instanceof \\PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;'
            . '    $state = $e instanceof \\PDOException ? (string) ($e->errorInfo[0] ?? "") : "";'
            . '    echo json_encode(["ok" => false, "message" => $e->getMessage(),'
            . '        "driver_code" => $driver, "sqlstate" => $state]);'
            . '}';

        $helper = usersOpenProcess($helperCode);
        $reset  = null;

        try {
            $deadline = microtime(true) + 5;

            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(20000);
            }

            usersExpect(is_file($ready), 'invalidation helper did not become ready');

            $reset = usersOpenProcess($resetCode);

            $resetOutcome  = usersReadProcess($reset[0], $reset[1]);
            $reset         = null;
            $helperOutcome = usersReadProcess($helper[0], $helper[1]);
            $helper        = null;

            usersAssertNoDeadlock($resetOutcome, 'waiting reset worker');
            usersAssertNoDeadlock($helperOutcome, 'invalidation helper');

            usersExpect(($helperOutcome['ok'] ?? false) === true, 'invalidation helper failed');

            $resetResult = $resetOutcome['result'] ?? [];
            usersExpect(
                ($resetResult['ok'] ?? true) === false,
                'reset accepted a token invalidated while waiting'
            );
            usersExpect(
                ($resetResult['errors']['token'] ?? null) === 'token',
                'reset failed for an unexpected reason'
            );

            $waited = (float) ($resetOutcome['end'] ?? 0) - (float) ($resetOutcome['start'] ?? 0);
            usersExpect($waited >= 1.0, 'reset did not wait on the user lock');

            $after = usersSnapshot($target);
            usersExpect(
                password_verify($seed, (string) $after['password_hash']),
                'invalidated reset changed the password'
            );
            usersExpect(
                $after['session_version'] === $before['session_version'],
                'invalidated reset changed session_version'
            );

            $oldRow = DB::fetch(
                'SELECT used_at FROM nv_password_resets WHERE token_hash = ?',
                [hash('sha256', $token)]
            );

            usersExpect(
                $oldRow !== null && $oldRow['used_at'] !== null,
                'token was not marked used by the helper'
            );
        } finally {
            if ($reset !== null) {
                usersTerminateProcess($reset[0], $reset[1]);
            }

            if (is_resource($helper[0] ?? null)) {
                usersTerminateProcess($helper[0], $helper[1] ?? []);
            }

            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        return 'waited ' . number_format($waited, 2) . 's';
    });

    usersCheck('Reset refuses a token reissued while waiting for the user lock', static function () use (
        $ids,
        $roleIds,
        $suffix
    ) {
        $target = $ids['resetInvalidated'];
        $seed   = 'WaitSeed12345';
        $next   = 'WaitReissued12345';

        DB::execute(
            'UPDATE nv_users SET role_id = ?, status = ?, password_hash = ? WHERE id = ?',
            [$roleIds['student'], 'active', PasswordPolicy::hash($seed), $target]
        );

        $token = PasswordReset::createToken($target, 60, '127.0.0.1');
        $before = usersSnapshot($target);

        $base  = NV_BASE_PATH . '/storage/temp/phase3.users.reset-race.' . $suffix . '.b2';
        $ready = $base . '.ready';
        $files = [$ready];

        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $helperCode = 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
            . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
            . '$pdo = App\\Core\\Database::connection();'
            . '$pdo->beginTransaction();'
            . 'try {'
            . '    App\\Core\\Database::fetch("SELECT id FROM nv_users WHERE id = ? FOR UPDATE", [' . $target . ']);'
            . '    $setup = App\\Services\\PasswordReset::createTokenInTransaction('
            . $target . ', 1440, "127.0.0.1");'
            . '    file_put_contents(' . var_export($ready, true) . ', "ready");'
            . '    usleep(2000000);'
            . '    $pdo->commit();'
            . '    echo json_encode(["ok" => true, "token" => $setup["token"]]);'
            . '} catch (\\Throwable $e) {'
            . '    if ($pdo->inTransaction()) { $pdo->rollBack(); }'
            . '    $driver = $e instanceof \\PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;'
            . '    $state = $e instanceof \\PDOException ? (string) ($e->errorInfo[0] ?? "") : "";'
            . '    echo json_encode(["ok" => false, "message" => $e->getMessage(),'
            . '        "driver_code" => $driver, "sqlstate" => $state]);'
            . '}';

        $resetCode = 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
            . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
            . 'try {'
            . '    $start = microtime(true);'
            . '    $result = App\\Services\\PasswordReset::reset('
            . var_export($token, true) . ', ' . var_export($next, true) . ', '
            . var_export($next, true) . ');'
            . '    $end = microtime(true);'
            . '    echo json_encode(["ok" => true, "result" => $result, "start" => $start, "end" => $end]);'
            . '} catch (\\Throwable $e) {'
            . '    $driver = $e instanceof \\PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;'
            . '    $state = $e instanceof \\PDOException ? (string) ($e->errorInfo[0] ?? "") : "";'
            . '    echo json_encode(["ok" => false, "message" => $e->getMessage(),'
            . '        "driver_code" => $driver, "sqlstate" => $state]);'
            . '}';

        $helper = usersOpenProcess($helperCode);
        $reset  = null;

        try {
            $deadline = microtime(true) + 5;

            while (!is_file($ready) && microtime(true) < $deadline) {
                usleep(20000);
            }

            usersExpect(is_file($ready), 'reissue helper did not become ready');

            $reset = usersOpenProcess($resetCode);

            $resetOutcome  = usersReadProcess($reset[0], $reset[1]);
            $reset         = null;
            $helperOutcome = usersReadProcess($helper[0], $helper[1]);
            $helper        = null;

            usersAssertNoDeadlock($resetOutcome, 'waiting reset worker');
            usersAssertNoDeadlock($helperOutcome, 'reissue helper');

            usersExpect(($helperOutcome['ok'] ?? false) === true, 'reissue helper failed');

            $resetResult = $resetOutcome['result'] ?? [];
            usersExpect(
                ($resetResult['ok'] ?? true) === false,
                'reset accepted a token reissued while waiting'
            );
            usersExpect(
                ($resetResult['errors']['token'] ?? null) === 'token',
                'reset failed for an unexpected reason'
            );

            $waited = (float) ($resetOutcome['end'] ?? 0) - (float) ($resetOutcome['start'] ?? 0);
            usersExpect($waited >= 1.0, 'reset did not wait on the user lock');

            $after = usersSnapshot($target);
            usersExpect(
                password_verify($seed, (string) $after['password_hash']),
                'reissued-token reset changed the password'
            );
            usersExpect(
                $after['session_version'] === $before['session_version'],
                'reissued-token reset changed session_version'
            );

            $newToken = (string) ($helperOutcome['token'] ?? '');
            usersExpect(
                preg_match('/^[a-f0-9]{64}$/', $newToken) === 1,
                'reissue helper did not return a token'
            );
            usersExpect(
                PasswordReset::findValid($newToken) !== null,
                'reissued token is not usable after the reset was refused'
            );
        } finally {
            if ($reset !== null) {
                usersTerminateProcess($reset[0], $reset[1]);
            }

            if (is_resource($helper[0] ?? null)) {
                usersTerminateProcess($helper[0], $helper[1] ?? []);
            }

            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        return 'waited ' . number_format($waited, 2) . 's';
    });

    usersCheck('Password reset wins a race against a stale password change', static function () use (
        $ids,
        $suffix
    ) {
        if (!usersCanCreateTrigger()) {
            throw new UsersSkip('TRIGGER privilege unavailable; password change race test skipped.');
        }

        $target    = $ids['passwordRace'];
        $old       = 'StaleSeed12345';
        $resetPass = 'RaceReset12345';
        $changePass = 'RaceChange12345';
        $trigger   = 'trg_phase3_m3_pwrace_pause';
        $lock      = 'phase3.m3.pwrace.' . preg_replace('/[^a-z0-9]/i', '', $suffix);

        DB::execute(
            'UPDATE nv_users SET password_hash = ?, session_version = 0 WHERE id = ?',
            [PasswordPolicy::hash($old), $target]
        );

        $before     = usersSnapshot($target);
        $tokens     = usersSeedResetTokens($target, 2);
        $resetToken = $tokens[0];

        usersCreatePasswordPauseTrigger($trigger, $target, $lock);

        $bootstrap = var_export(NV_BASE_PATH . '/tests/bootstrap.php', true);

        $resetCode = 'require ' . $bootstrap . ';'
            . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
            . 'App\\Core\\Database::connection()->exec("SET @phase3_m3_reset = 1");'
            . 'try {'
            . '    $result = App\\Services\\PasswordReset::reset('
            . var_export($resetToken, true) . ', '
            . var_export($resetPass, true) . ', '
            . var_export($resetPass, true) . ');'
            . '    echo json_encode(["ok" => true, "result" => $result]);'
            . '} catch (\\Throwable $e) {'
            . '    echo json_encode(["ok" => false, "message" => $e->getMessage()]);'
            . '}';

        $changeCode = 'require ' . $bootstrap . ';'
            . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
            . 'try {'
            . '    $result = App\\Services\\Auth::changePassword('
            . $target . ', ' . var_export($old, true) . ', '
            . var_export($changePass, true) . ', ' . var_export($changePass, true) . ');'
            . '    echo json_encode(["ok" => true, "result" => $result]);'
            . '} catch (\\Throwable $e) {'
            . '    echo json_encode(["ok" => false, "message" => $e->getMessage()]);'
            . '}';

        $reset  = null;
        $change = null;

        try {
            $reset = usersOpenProcess($resetCode);

            usersExpect(
                usersWaitForNamedLock($lock),
                'reset worker never reached the locked password update'
            );

            $change = usersOpenProcess($changeCode);

            $resetOutcome  = usersReadProcess($reset[0], $reset[1]);
            $reset         = null;
            $changeOutcome = usersReadProcess($change[0], $change[1]);
            $change        = null;

            usersAssertNoDeadlock($resetOutcome, 'reset worker');
            usersAssertNoDeadlock($changeOutcome, 'password change worker');

            usersExpect(($resetOutcome['result']['ok'] ?? false) === true, 'racing reset did not succeed');

            $changeResult = $changeOutcome['result'] ?? [];
            usersExpect(($changeResult['ok'] ?? true) === false, 'stale password change was accepted');
            usersExpect(
                ($changeResult['errors']['current_password'] ?? null) === 'current_password',
                'stale password change reason mismatch'
            );

            $after = usersSnapshot($target);
            usersExpect(
                password_verify($resetPass, (string) $after['password_hash']),
                'reset password did not survive the race'
            );
            usersExpect(!password_verify($old, (string) $after['password_hash']), 'old password survived the race');
            usersExpect(
                !password_verify($changePass, (string) $after['password_hash']),
                'losing password change overwrote the reset password'
            );
            usersExpect(
                $after['session_version'] === $before['session_version'] + 1,
                'race changed session_version more than once'
            );
            usersExpect(usersUnusedResetTokenCount($target) === 0, 'race left unused reset tokens');
        } finally {
            if ($reset !== null) {
                usersTerminateProcess($reset[0], $reset[1]);
            }

            if ($change !== null) {
                usersTerminateProcess($change[0], $change[1]);
            }

            DB::execute('DROP TRIGGER IF EXISTS ' . $trigger);
        }

        return 'reset kept commit; change rejected current_password';
    });

    usersCheck('Login rehash never overwrites a concurrent reset password', static function () use (
        $ids,
        $emails,
        $suffix
    ) {
        if (!usersCanCreateTrigger()) {
            throw new UsersSkip('TRIGGER privilege unavailable; rehash race test skipped.');
        }

        $target   = $ids['rehashRace'];
        $old      = 'RehashSeed12345';
        $resetPass = 'RehashReset12345';
        $trigger  = 'trg_phase3_m3_rehash_pause';
        $lock     = 'phase3.m3.rehash.' . preg_replace('/[^a-z0-9]/i', '', $suffix);
        $legacy   = password_hash($old, PASSWORD_BCRYPT, ['cost' => 4]);

        DB::execute(
            'UPDATE nv_users SET password_hash = ?, session_version = 0 WHERE id = ?',
            [$legacy, $target]
        );

        usersExpect(
            PasswordPolicy::needsRehash($legacy),
            'seeded legacy hash unexpectedly does not need a rehash'
        );

        $before     = usersSnapshot($target);
        $tokens     = usersSeedResetTokens($target, 1);
        $resetToken = $tokens[0];

        usersCreatePasswordPauseTrigger($trigger, $target, $lock);

        $bootstrap = var_export(NV_BASE_PATH . '/tests/bootstrap.php', true);

        $resetCode = 'require ' . $bootstrap . ';'
            . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
            . 'App\\Core\\Database::connection()->exec("SET @phase3_m3_reset = 1");'
            . 'try {'
            . '    $result = App\\Services\\PasswordReset::reset('
            . var_export($resetToken, true) . ', '
            . var_export($resetPass, true) . ', '
            . var_export($resetPass, true) . ');'
            . '    echo json_encode(["ok" => true, "result" => $result]);'
            . '} catch (\\Throwable $e) {'
            . '    echo json_encode(["ok" => false, "message" => $e->getMessage()]);'
            . '}';

        $loginCode = 'require ' . $bootstrap . ';'
            . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 8");'
            . 'try {'
            . '    $result = App\\Services\\Auth::attempt('
            . var_export($emails['rehashRace'], true) . ', ' . var_export($old, true) . ');'
            . '    echo json_encode(["ok" => true, "result" => $result]);'
            . '} catch (\\Throwable $e) {'
            . '    echo json_encode(["ok" => false, "message" => $e->getMessage()]);'
            . '}';

        $reset = null;
        $login = null;

        try {
            $reset = usersOpenProcess($resetCode);

            usersExpect(
                usersWaitForNamedLock($lock),
                'reset worker never reached the locked password update'
            );

            $login = usersOpenProcess($loginCode);

            $resetOutcome = usersReadProcess($reset[0], $reset[1]);
            $reset        = null;
            $loginOutcome = usersReadProcess($login[0], $login[1]);
            $login        = null;

            usersAssertNoDeadlock($resetOutcome, 'reset worker');
            usersAssertNoDeadlock($loginOutcome, 'login worker');

            usersExpect(($resetOutcome['result']['ok'] ?? false) === true, 'racing reset did not succeed');
            usersExpect(($loginOutcome['result']['ok'] ?? false) === true, 'login failed during rehash race');

            $after = usersSnapshot($target);
            usersExpect(
                password_verify($resetPass, (string) $after['password_hash']),
                'rehash overwrote the reset password'
            );
            usersExpect(!password_verify($old, (string) $after['password_hash']), 'legacy password survived the reset');
            usersExpect(
                PasswordPolicy::needsRehash((string) $after['password_hash']) === false,
                'rehash replaced the reset hash'
            );
            usersExpect(
                $after['session_version'] === $before['session_version'] + 1,
                'rehash race changed session_version more than once'
            );
            usersExpect(usersUnusedResetTokenCount($target) === 0, 'rehash race revived a reset token');
        } finally {
            if ($reset !== null) {
                usersTerminateProcess($reset[0], $reset[1]);
            }

            if ($login !== null) {
                usersTerminateProcess($login[0], $login[1]);
            }

            DB::execute('DROP TRIGGER IF EXISTS ' . $trigger);
        }

        return 'legacy login kept reset hash';
    });

    usersCheck('Concurrent writes on different targets overlap without deadlock', static function () use (
        $ids,
        $suffix
    ) {
        if (!usersCanCreateTrigger()) {
            throw new UsersSkip('TRIGGER privilege unavailable; overlap concurrency test skipped.');
        }

        $firstTarget  = $ids['concurrencyA'];
        $secondTarget = $ids['concurrencyB'];
        $firstActor   = $ids['adminActor'];
        $secondActor  = $ids['superActor'];

        $firstBefore  = usersSnapshot($firstTarget);
        $secondBefore = usersSnapshot($secondTarget);
        $firstAudit   = usersAuditCount($firstTarget, AdminAudit::USER_STATUS_SUSPEND);
        $secondAudit  = usersAuditCount($secondTarget, AdminAudit::USER_STATUS_SUSPEND);

        $base    = NV_BASE_PATH . '/storage/temp/phase3.users.overlap.' . $suffix;
        $barrier = $base . '.barrier';
        $readyA  = $base . '.readyA';
        $readyB  = $base . '.readyB';
        $files   = [$barrier, $readyA, $readyB];

        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $trigger = 'trg_phase3_users_overlap_sleep';

        $helper = static function (int $actorId, int $targetId, string $readyFile) use ($barrier): string {
            return 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
                . 'require ' . var_export(NV_BASE_PATH . '/tests/support/admin-test-bypass.php', true) . ';'
                . 'App\\Core\\Database::connection()->exec("SET SESSION innodb_lock_wait_timeout = 5");'
                . '$_SESSION["auth_session_version"] = (int) App\\Core\\Database::scalar('
                . '"SELECT session_version FROM nv_users WHERE id = ?", [' . $actorId . ']);'
                . 'file_put_contents(' . var_export($readyFile, true) . ', "ready");'
                . '$deadline = microtime(true) + 5;'
                . 'while (!is_file(' . var_export($barrier, true) . ')) {'
                . '    if (microtime(true) >= $deadline) {'
                . '        echo json_encode(["ok" => false, "reason" => "barrier_timeout"]);'
                . '        exit(1);'
                . '    }'
                . '    usleep(10000);'
                . '}'
                . '$start = microtime(true);'
                . '$result = App\\Services\\AdminUsers::suspend(' . $actorId . ', ' . $targetId . ');'
                . '$end = microtime(true);'
                . 'echo json_encode(["result" => $result, "start" => $start, "end" => $end]);';
        };

        $first  = null;
        $second = null;

        try {
            DB::execute('DROP TRIGGER IF EXISTS ' . $trigger);
            DB::execute(
                'CREATE TRIGGER ' . $trigger . '
                 BEFORE UPDATE ON nv_users
                 FOR EACH ROW
                 SET @phase3_overlap_sleep = IF(
                     NEW.id IN (' . $firstTarget . ', ' . $secondTarget . '),
                     SLEEP(0.8),
                     0
                 )'
            );

            $first  = usersOpenProcess($helper($firstActor, $firstTarget, $readyA));
            $second = usersOpenProcess($helper($secondActor, $secondTarget, $readyB));

            $deadline = microtime(true) + 5;

            while ((!is_file($readyA) || !is_file($readyB)) && microtime(true) < $deadline) {
                usleep(20000);
            }

            usersExpect(is_file($readyA) && is_file($readyB), 'overlap helpers did not become ready');

            file_put_contents($barrier, 'go');

            $firstResult  = usersReadProcess($first[0], $first[1]);
            $first        = null;
            $secondResult = usersReadProcess($second[0], $second[1]);
            $second       = null;

            usersExpect(
                ($firstResult['result']['ok'] ?? false) === true,
                'first overlap write failed'
            );
            usersExpect(
                ($secondResult['result']['ok'] ?? false) === true,
                'second overlap write failed'
            );
            usersExpect(
                ($firstResult['result']['changed'] ?? false) === true,
                'first overlap write was a no-op'
            );
            usersExpect(
                ($secondResult['result']['changed'] ?? false) === true,
                'second overlap write was a no-op'
            );

            $startA = (float) ($firstResult['start'] ?? 0);
            $endA   = (float) ($firstResult['end'] ?? 0);
            $startB = (float) ($secondResult['start'] ?? 0);
            $endB   = (float) ($secondResult['end'] ?? 0);
            $waited = $endA - $startA;
            $other  = $endB - $startB;
            $overlap = min($endA, $endB) - max($startA, $startB);

            usersExpect($waited >= 0.6, 'first write did not wait on the overlap trigger');
            usersExpect($other >= 0.6, 'second write did not wait on the overlap trigger');
            usersExpect($overlap > 0.4, 'writes did not overlap in time');

            $firstAfter  = usersSnapshot($firstTarget);
            $secondAfter = usersSnapshot($secondTarget);

            usersExpect($firstAfter['status'] === 'suspended', 'first overlap target status mismatch');
            usersExpect($secondAfter['status'] === 'suspended', 'second overlap target status mismatch');
            usersExpect(
                $firstAfter['session_version'] === $firstBefore['session_version'] + 1,
                'first overlap target session version mismatch'
            );
            usersExpect(
                $secondAfter['session_version'] === $secondBefore['session_version'] + 1,
                'second overlap target session version mismatch'
            );
            usersExpect(
                usersAuditCount($firstTarget, AdminAudit::USER_STATUS_SUSPEND) === $firstAudit + 1,
                'first overlap target audit count mismatch'
            );
            usersExpect(
                usersAuditCount($secondTarget, AdminAudit::USER_STATUS_SUSPEND) === $secondAudit + 1,
                'second overlap target audit count mismatch'
            );

            return sprintf(
                'overlap %.2fs; waits %.2fs/%.2fs',
                $overlap,
                $waited,
                $other
            );
        } finally {
            if ($first !== null) {
                usersTerminateProcess($first[0], $first[1]);
            }

            if ($second !== null) {
                usersTerminateProcess($second[0], $second[1]);
            }

            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            DB::execute('DROP TRIGGER IF EXISTS ' . $trigger);
        }
    });

    usersCheck('Writes refuse to nest inside an existing transaction', static function () use ($ids) {
        usersSetSessionVersion($ids['adminActor']);

        $before      = usersSnapshot($ids['read']);
        $auditBefore = usersAuditCount($ids['read']);

        usersExpectThrowsType(
            static function () use ($ids): void {
                DB::transaction(static function () use ($ids): void {
                    AdminUsers::updateProfile($ids['adminActor'], $ids['read'], [
                        'first_name' => 'Nested',
                    ]);
                });
            },
            LogicException::class,
            'nested write was accepted'
        );

        usersExpect(usersSnapshot($ids['read']) === $before, 'nested write changed the target');
        usersExpect(usersAuditCount($ids['read']) === $auditBefore, 'nested write audited');
        usersExpect(!DB::connection()->inTransaction(), 'nested profile left a transaction open');

        return 'LogicException';
    });

    usersCheck('Role changes refuse to nest inside an existing transaction', static function () use ($ids) {
        usersSetSessionVersion($ids['adminActor']);

        $target      = $ids['rollbackRole'];
        $before      = usersSnapshot($target);
        $auditBefore = usersAuditCount($target);

        usersExpectThrowsType(
            static function () use ($ids, $target): void {
                DB::transaction(static function () use ($ids, $target): void {
                    AdminUsers::changeRole($ids['adminActor'], $target, 'instructor');
                });
            },
            LogicException::class,
            'nested role change was accepted'
        );

        usersExpect(usersSnapshot($target) === $before, 'nested role change modified the target');
        usersExpect(usersAuditCount($target) === $auditBefore, 'nested role change audited');
        usersExpect(!DB::connection()->inTransaction(), 'nested role change left a transaction open');

        return 'LogicException';
    });

    usersCheck('Status changes refuse to nest inside an existing transaction', static function () use ($ids) {
        usersSetSessionVersion($ids['adminActor']);

        $target      = $ids['rollbackStatus'];
        $before      = usersSnapshot($target);
        $auditBefore = usersAuditCount($target);

        usersExpectThrowsType(
            static function () use ($ids, $target): void {
                DB::transaction(static function () use ($ids, $target): void {
                    AdminUsers::suspend($ids['adminActor'], $target);
                });
            },
            LogicException::class,
            'nested status change was accepted'
        );

        usersExpect(usersSnapshot($target) === $before, 'nested status change modified the target');
        usersExpect(usersAuditCount($target) === $auditBefore, 'nested status change audited');
        usersExpect(!DB::connection()->inTransaction(), 'nested status change left a transaction open');

        return 'LogicException';
    });

    usersCheck('Password changes refuse to nest inside an existing transaction', static function () use ($ids) {
        $target = $ids['passwordLifecycle'];
        $seed   = 'NestedSeed12345';
        $next   = 'NestedNext12345';

        DB::execute('UPDATE nv_users SET password_hash = ? WHERE id = ?', [PasswordPolicy::hash($seed), $target]);

        $before     = usersSnapshot($target);
        $tokens     = usersSeedResetTokens($target, 1);
        $tokenState = usersResetTokenState($target);

        usersExpectThrowsType(
            static function () use ($target, $seed, $next): void {
                DB::transaction(static function () use ($target, $seed, $next): void {
                    Auth::changePassword($target, $seed, $next, $next);
                });
            },
            LogicException::class,
            'nested password change was accepted'
        );

        usersExpect(usersSnapshot($target) === $before, 'nested password change modified the target');
        usersExpect(
            usersResetTokenState($target) === $tokenState,
            'nested password change modified reset tokens'
        );
        usersExpect(PasswordReset::findValid($tokens[0]) !== null, 'nested password change revoked a token');
        usersExpect(!DB::connection()->inTransaction(), 'nested password change left a transaction open');

        return 'LogicException';
    });
} finally {
    if (usersCanCreateTrigger()) {
        DB::execute('DROP TRIGGER IF EXISTS trg_phase3_users_audit_fail');
        DB::execute('DROP TRIGGER IF EXISTS trg_phase3_users_overlap_sleep');
        DB::execute('DROP TRIGGER IF EXISTS trg_phase3_m3_tokens_fail');
        DB::execute('DROP TRIGGER IF EXISTS trg_phase3_m3_pwrace_pause');
        DB::execute('DROP TRIGGER IF EXISTS trg_phase3_m3_rehash_pause');
    }

    foreach (['.barrier', '.readyA', '.readyB'] as $extension) {
        $file = NV_BASE_PATH . '/storage/temp/phase3.users.overlap.' . $suffix . $extension;

        if (is_file($file)) {
            unlink($file);
        }
    }

    foreach (glob(NV_BASE_PATH . '/storage/temp/phase3.users.reset-race.' . $suffix . '.*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }

    foreach ($baselinePermissions as $roleId => $permissionIds) {
        usersRestoreRolePermissions((int) $roleId, $permissionIds);
    }

    Auth::refresh();
    unset(
        $_SESSION['auth_user_id'],
        $_SESSION['auth_session_version'],
        $_SESSION['auth_started_at'],
        $_SESSION['auth_last_seen']
    );

    usersCleanupFixtures($prefix);
}

// -------------------------------------------------------------------- report

$passed  = 0;
$failed  = 0;
$skipped = 0;

echo PHP_EOL . 'Novavix Academy — Phase 3 AdminUsers test suite' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if (!empty($result['skipped'])) {
        $skipped++;
        echo '[SKIP] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
        continue;
    }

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
echo sprintf(
    'Result: %d passed, %d failed, %d skipped, %d total',
    $passed,
    $failed,
    $skipped,
    count($results)
) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
