<?php

declare(strict_types=1);

/**
 * Phase 3 — Step 2.1: AdminPolicy rules and write-context locks.
 * Run: php tests/admin-services.php
 *
 * The suite runs only against the isolated *_test database. Fixtures use the
 * phase3.policy.* e-mail prefix and are removed in a finally block.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\AdminPolicy;
use App\Services\Auth;

$results = [];

function policyCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function policyExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function policyExpectThrowsType(callable $callback, string $class, string $message): void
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

function policyExpectLockTimeout(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (PDOException $exception) {
        $code = (int) ($exception->errorInfo[1] ?? 0);

        if ($code === 1205 || strpos($exception->getMessage(), 'Lock wait timeout') !== false) {
            return;
        }

        throw new RuntimeException(
            $message . ' (unexpected PDO error: ' . $exception->getMessage() . ')'
        );
    }

    throw new RuntimeException($message);
}

/**
 * @return array<int, int>
 */
function policyRolePermissionIds(int $roleId): array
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
function policyRestoreRolePermissions(int $roleId, array $permissionIds): void
{
    DB::execute('DELETE FROM nv_role_permissions WHERE role_id = ?', [$roleId]);

    foreach ($permissionIds as $permissionId) {
        DB::execute(
            'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
            [$roleId, $permissionId]
        );
    }
}

function policyCreateUser(
    int $roleId,
    string $status,
    string $label,
    string $prefix
): int {
    DB::execute(
        'INSERT INTO nv_users
            (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [
            $roleId,
            'Policy',
            $label,
            $prefix . '.' . $label . '@novavix.test',
            '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
            $status,
        ]
    );

    return DB::lastInsertId();
}

/**
 * Deliberate FK-invalid fixture: proves a missing role fails closed.
 */
function policyCreateOrphanUser(string $email): int
{
    DB::execute('SET FOREIGN_KEY_CHECKS=0');

    try {
        DB::execute(
            'INSERT INTO nv_users
                (role_id, first_name, last_name, email, password_hash, status)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                999999,
                'Policy',
                'Orphan',
                $email,
                '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
                'active',
            ]
        );

        return DB::lastInsertId();
    } finally {
        DB::execute('SET FOREIGN_KEY_CHECKS=1');
    }
}

function policySecondConnection(): PDO
{
    $config = Config::get('db', []);
    $name   = (string) ($config['name'] ?? '');

    policyExpect(str_ends_with($name, '_test'), 'second connection is not a test database');

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        (string) ($config['host'] ?? '127.0.0.1'),
        (int) ($config['port'] ?? 3306),
        $name,
        (string) ($config['charset'] ?? 'utf8mb4')
    );

    $pdo = new PDO(
        $dsn,
        (string) ($config['user'] ?? ''),
        (string) ($config['pass'] ?? ''),
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );

    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

    return $pdo;
}

$suffix   = substr((string) time(), -7) . bin2hex(random_bytes(3));
$prefix   = 'phase3.policy.' . $suffix;
$roleName = 'phase3_role_' . $suffix;

// Remove only this suite's leftover fixtures from a previous interrupted run.
DB::execute('DELETE FROM nv_users WHERE email LIKE ?', ['phase3.policy.%']);
DB::execute('DELETE FROM nv_roles WHERE name LIKE ?', ['phase3_role_%']);

$roleIds = [];

foreach (['super_admin', 'admin', 'instructor', 'student'] as $seededRole) {
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$seededRole]);
    policyExpect($roleId > 0, 'missing seeded role ' . $seededRole);
    $roleIds[$seededRole] = $roleId;
}

$permissionIds = [];

foreach ([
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
] as $permission) {
    $permissionId = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', [$permission]);
    policyExpect($permissionId > 0, 'missing seeded permission ' . $permission);
    $permissionIds[$permission] = $permissionId;
}

$baselinePermissions = [];

foreach ($roleIds as $roleId) {
    $baselinePermissions[$roleId] = policyRolePermissionIds($roleId);
}

$studentLabelOriginal = (string) DB::scalar(
    'SELECT label_en FROM nv_roles WHERE id = ?',
    [$roleIds['student']]
);

$customRoleId       = 0;
$super1Id           = 0;
$super2Id           = 0;
$admin1Id           = 0;
$admin2Id           = 0;
$instructor1Id      = 0;
$student1Id         = 0;
$suspendedAdminId   = 0;
$unknownRoleUserId  = 0;
$orphanUserId       = 0;
$otherSuperStatuses = [];

try {
    DB::execute(
        'INSERT INTO nv_roles (name, label_ar, label_en, is_system)
         VALUES (?, ?, ?, 0)',
        [$roleName, 'دور اختبار', 'Test role']
    );
    $customRoleId = DB::lastInsertId();
    policyExpect($customRoleId > 0, 'custom role insert failed');

    $super1Id          = policyCreateUser($roleIds['super_admin'], 'active', 'super1', $prefix);
    $super2Id          = policyCreateUser($roleIds['super_admin'], 'active', 'super2', $prefix);
    $admin1Id          = policyCreateUser($roleIds['admin'], 'active', 'admin1', $prefix);
    $admin2Id          = policyCreateUser($roleIds['admin'], 'active', 'admin2', $prefix);
    $instructor1Id     = policyCreateUser($roleIds['instructor'], 'active', 'instructor1', $prefix);
    $student1Id        = policyCreateUser($roleIds['student'], 'active', 'student1', $prefix);
    $suspendedAdminId  = policyCreateUser($roleIds['admin'], 'suspended', 'suspendedAdmin', $prefix);
    $unknownRoleUserId = policyCreateUser($customRoleId, 'active', 'unknownRole', $prefix);
    $orphanUserId      = policyCreateOrphanUser($prefix . '.orphan@novavix.test');

    // Keep the last-super-admin cases deterministic even if another suite left
    // an unrelated active super_admin behind.
    $otherSupers = DB::fetchAll(
        'SELECT id FROM nv_users
         WHERE role_id = ? AND status = ? AND id NOT IN (?, ?)
         ORDER BY id',
        [$roleIds['super_admin'], 'active', $super1Id, $super2Id]
    );

    foreach ($otherSupers as $row) {
        $otherSuperStatuses[(int) $row['id']] = 'active';
        DB::execute('UPDATE nv_users SET status = ? WHERE id = ?', ['suspended', (int) $row['id']]);
    }

    // ------------------------------------------------------------ bypass

    policyCheck('Test bypass is active only under the isolated test config', static function () {
        policyExpect(defined(AdminPolicy::TEST_BYPASS_CONSTANT), 'bypass constant not defined');
        policyExpect(constant(AdminPolicy::TEST_BYPASS_CONSTANT) === true, 'bypass constant is not true');
        policyExpect(PHP_SAPI === 'cli', 'bypass is not running under CLI');
        policyExpect((string) Config::get('app.env') === 'testing', 'app.env is not testing');

        $database = (string) DB::databaseName();
        policyExpect(
            preg_match('/^[a-z][a-z0-9_]*_test$/', $database) === 1,
            'database is not isolated'
        );

        $selected = getenv('NV_CONFIG_FILE');
        $selected = is_string($selected) ? realpath($selected) : false;
        $expected = realpath(NV_BASE_PATH . '/config/config.test.php');

        policyExpect($selected !== false, 'NV_CONFIG_FILE is not set');
        policyExpect($expected !== false, 'config/config.test.php is missing');
        policyExpect($selected === $expected, 'bypass config is not config.test.php');

        return $database;
    });

    policyCheck('Session actor matching and bypass eligibility', static function () {
        $cases = [
            ['bypass eligible', 10, null, 'cli', 'testing', 'novavix_academy_test', true, true],
            ['bypass ignores session', 10, 99, 'cli', 'testing', 'novavix_academy_test', true, true],
            ['bypass web sapi', 10, null, 'apache2handler', 'testing', 'novavix_academy_test', true, false],
            ['bypass cli-server', 10, null, 'cli-server', 'testing', 'novavix_academy_test', true, false],
            ['bypass production env', 10, null, 'cli', 'production', 'novavix_academy_test', true, false],
            ['bypass live database', 10, null, 'cli', 'testing', 'novavix_academy', true, false],
            ['bypass uppercase database', 10, null, 'cli', 'testing', 'Novavix_test', true, false],
            ['bypass null database', 10, null, 'cli', 'testing', null, true, false],
            ['bypass zero actor', 0, null, 'cli', 'testing', 'novavix_academy_test', true, false],
            ['session match', 10, 10, 'cli', 'testing', 'novavix_academy_test', false, true],
            ['session mismatch', 10, 11, 'cli', 'testing', 'novavix_academy_test', false, false],
            ['session missing', 10, null, 'cli', 'testing', 'novavix_academy_test', false, false],
        ];

        foreach ($cases as $case) {
            [$label, $actorId, $sessionId, $sapi, $env, $database, $bypass, $expected] = $case;

            $actual = AdminPolicy::sessionActorMatches(
                $actorId,
                $sessionId,
                $sapi,
                $env,
                $database,
                $bypass
            );

            policyExpect($actual === $expected, 'unexpected result for case: ' . $label);
        }

        return count($cases) . ' cases';
    });

    policyCheck('Activated bypass is rejected outside the test config', static function () use (
        $super1Id
    ) {
        $previous = getenv('NV_CONFIG_FILE');

        try {
            putenv('NV_CONFIG_FILE=' . NV_BASE_PATH . '/config/config.php');

            policyExpectThrowsType(
                static fn () => AdminPolicy::actor($super1Id),
                LogicException::class,
                'bypass accepted a non-test config'
            );
        } finally {
            if ($previous === false) {
                putenv('NV_CONFIG_FILE');
            } else {
                putenv('NV_CONFIG_FILE=' . $previous);
            }
        }

        return 'LogicException';
    });

    // ------------------------------------------------------------- actor

    policyCheck('Active actor is loaded with fresh role labels and no secrets', static function () use ($super1Id) {
        $actor = AdminPolicy::actor($super1Id);

        policyExpect($actor !== null, 'active actor was not loaded');
        policyExpect((int) $actor['id'] === $super1Id, 'actor id mismatch');
        policyExpect((string) $actor['role_name'] === 'super_admin', 'role name mismatch');
        policyExpect((string) $actor['status'] === 'active', 'status mismatch');
        policyExpect((string) $actor['role_label_en'] !== '', 'role label missing');
        policyExpect(!array_key_exists('password_hash', $actor), 'password hash exposed');
        policyExpect(!array_key_exists('email', $actor), 'email exposed');

        return 'user #' . $super1Id;
    });

    policyCheck('Missing, suspended and invalid-role actors are rejected', static function () use (
        $suspendedAdminId,
        $orphanUserId
    ) {
        policyExpect(AdminPolicy::actor(0) === null, 'zero actor was accepted');
        policyExpect(AdminPolicy::actor(99999999) === null, 'missing actor was accepted');
        policyExpect(AdminPolicy::actor($suspendedAdminId) === null, 'suspended actor was accepted');
        policyExpect(AdminPolicy::actor($orphanUserId) === null, 'orphan-role actor was accepted');

        return '4 rejected';
    });

    policyCheck('Unknown role has no administrative authority', static function () use ($unknownRoleUserId) {
        $actor = AdminPolicy::actor($unknownRoleUserId);

        policyExpect($actor !== null, 'unknown-role actor was not loaded');
        policyExpect(AdminPolicy::permissions($actor) === [], 'unknown role has permissions');
        policyExpect(!AdminPolicy::canAccessAdmin($actor), 'unknown role entered admin');
        policyExpect(!AdminPolicy::canManageUsers($actor), 'unknown role managed users');
        policyExpect(AdminPolicy::assignableRoleNames($actor) === [], 'unknown role can assign roles');

        return 'denied';
    });

    // --------------------------------------------------------- permissions

    policyCheck('Seeded role permissions are read from the database', static function () use (
        $super1Id,
        $admin1Id,
        $instructor1Id,
        $student1Id
    ) {
        $super      = AdminPolicy::permissions(AdminPolicy::actor($super1Id) ?? []);
        $admin      = AdminPolicy::permissions(AdminPolicy::actor($admin1Id) ?? []);
        $instructor = AdminPolicy::permissions(AdminPolicy::actor($instructor1Id) ?? []);
        $student    = AdminPolicy::permissions(AdminPolicy::actor($student1Id) ?? []);

        $all = [
            'admin.access', 'content.manage', 'courses.manage', 'courses.view',
            'orders.review', 'reports.view', 'roles.manage', 'settings.manage',
            'students.manage', 'users.manage', 'users.view',
        ];
        sort($all, SORT_STRING);

        policyExpect($super === $all, 'super_admin permission set mismatch');

        $adminExpected = array_values(array_diff($all, ['roles.manage']));
        policyExpect($admin === $adminExpected, 'admin permission set mismatch');

        $instructorExpected = ['courses.manage', 'courses.view', 'reports.view', 'students.manage'];
        sort($instructorExpected, SORT_STRING);
        policyExpect($instructor === $instructorExpected, 'instructor permission set mismatch');

        policyExpect($student === ['courses.view'], 'student permission set mismatch');

        return count($all) . '/' . count($adminExpected) . '/' . count($instructorExpected) . '/1';
    });

    policyCheck('Admin access, view and manage gates follow permissions', static function () use (
        $super1Id,
        $admin1Id,
        $instructor1Id,
        $student1Id,
        $suspendedAdminId,
        $unknownRoleUserId
    ) {
        $super      = AdminPolicy::actor($super1Id);
        $admin      = AdminPolicy::actor($admin1Id);
        $instructor = AdminPolicy::actor($instructor1Id);
        $student    = AdminPolicy::actor($student1Id);
        $suspended  = AdminPolicy::actor($suspendedAdminId);
        $unknown    = AdminPolicy::actor($unknownRoleUserId);

        policyExpect($super !== null && $admin !== null && $instructor !== null && $student !== null, 'fixture actor missing');
        policyExpect($suspended === null, 'suspended fixture loaded');
        policyExpect($unknown !== null, 'unknown fixture missing');

        policyExpect(AdminPolicy::canAccessAdmin($super), 'super cannot access admin');
        policyExpect(AdminPolicy::canAccessAdmin($admin), 'admin cannot access admin');
        policyExpect(!AdminPolicy::canAccessAdmin($instructor), 'instructor entered admin');
        policyExpect(!AdminPolicy::canAccessAdmin($student), 'student entered admin');
        policyExpect(!AdminPolicy::canAccessAdmin($unknown), 'unknown role entered admin');
        policyExpect(!AdminPolicy::canAccessAdmin($admin, []), 'empty permission list entered admin');

        policyExpect(AdminPolicy::canViewUsers($super), 'super cannot view users');
        policyExpect(AdminPolicy::canViewUsers($admin), 'admin cannot view users');
        policyExpect(!AdminPolicy::canViewUsers($instructor), 'instructor viewed users');

        policyExpect(AdminPolicy::canManageUsers($super), 'super cannot manage users');
        policyExpect(AdminPolicy::canManageUsers($admin), 'admin cannot manage users');
        policyExpect(!AdminPolicy::canManageUsers($instructor), 'instructor managed users');
        policyExpect(!AdminPolicy::canManageUsers($admin, ['admin.access']), 'missing users.manage was accepted');

        return 'matrix';
    });

    policyCheck('Target and role assignment rules enforce rank and self', static function () use (
        $super1Id,
        $admin1Id,
        $admin2Id,
        $instructor1Id
    ) {
        $super      = AdminPolicy::actor($super1Id);
        $admin      = AdminPolicy::actor($admin1Id);
        $admin2     = AdminPolicy::actor($admin2Id);
        $instructor = AdminPolicy::actor($instructor1Id);

        policyExpect($super !== null && $admin !== null && $admin2 !== null && $instructor !== null, 'fixture actor missing');

        policyExpect(AdminPolicy::canManageTarget($admin, $instructor), 'admin cannot manage instructor');
        policyExpect(!AdminPolicy::canManageTarget($admin, $admin2), 'admin managed a peer admin');
        policyExpect(!AdminPolicy::canManageTarget($admin, $admin), 'admin managed self');
        policyExpect(!AdminPolicy::canManageTarget($admin, $super), 'admin managed super_admin');
        policyExpect(!AdminPolicy::canManageTarget($instructor, $admin), 'instructor managed admin');

        policyExpect(AdminPolicy::canManageTarget($super, $admin), 'super cannot manage admin');
        policyExpect(AdminPolicy::canManageTarget($super, $instructor), 'super cannot manage instructor');
        policyExpect(!AdminPolicy::canManageTarget($super, $super), 'super managed self');
        policyExpect(!AdminPolicy::canManageTarget($super, $admin, ['admin.access']), 'missing users.manage was accepted');

        $missingRoleTarget = ['id' => 99999999, 'role_name' => null];
        policyExpect(!AdminPolicy::canManageTarget($admin, $missingRoleTarget), 'target without a role was accepted');

        $assignableAdmin = AdminPolicy::assignableRoleNames($admin);
        policyExpect($assignableAdmin === ['instructor', 'student'], 'admin assignable roles mismatch');

        $assignableSuper = AdminPolicy::assignableRoleNames($super);
        policyExpect($assignableSuper === ['admin', 'instructor', 'student'], 'super assignable roles mismatch');

        policyExpect(AdminPolicy::assignableRoleNames($instructor) === [], 'instructor can assign roles');

        policyExpect(AdminPolicy::canAssignRole($admin, 'student'), 'admin cannot assign student');
        policyExpect(AdminPolicy::canAssignRole($admin, 'instructor'), 'admin cannot assign instructor');
        policyExpect(!AdminPolicy::canAssignRole($admin, 'admin'), 'admin can assign admin');
        policyExpect(!AdminPolicy::canAssignRole($admin, 'super_admin'), 'admin can assign super_admin');
        policyExpect(AdminPolicy::canAssignRole($super, 'admin'), 'super cannot assign admin');
        policyExpect(!AdminPolicy::canAssignRole($super, 'super_admin'), 'super can assign super_admin');
        policyExpect(!AdminPolicy::canAssignRole($instructor, 'student'), 'instructor can assign student');

        return 'rank rules';
    });

    policyCheck('Role management requires super_admin role and roles.manage', static function () use (
        $super1Id,
        $admin1Id,
        $instructor1Id
    ) {
        $super      = AdminPolicy::actor($super1Id);
        $admin      = AdminPolicy::actor($admin1Id);
        $instructor = AdminPolicy::actor($instructor1Id);

        policyExpect($super !== null && $admin !== null && $instructor !== null, 'fixture actor missing');

        policyExpect(AdminPolicy::canManageRoles($super), 'super cannot manage roles');
        policyExpect(!AdminPolicy::canManageRoles($admin), 'admin managed roles');
        policyExpect(!AdminPolicy::canManageRoles($instructor), 'instructor managed roles');
        policyExpect(!AdminPolicy::canManageRoles($super, []), 'empty permissions managed roles');

        return 'role gate';
    });

    policyCheck('Super admin is not an unconditional permission bypass', static function () use (
        $super1Id,
        $roleIds,
        $permissionIds
    ) {
        $original = policyRolePermissionIds($roleIds['super_admin']);

        try {
            DB::execute(
                'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
                [$roleIds['super_admin'], $permissionIds['admin.access']]
            );

            $super = AdminPolicy::actor($super1Id);
            policyExpect($super !== null, 'super fixture missing');
            policyExpect(!AdminPolicy::canAccessAdmin($super), 'super entered admin without admin.access');

            policyRestoreRolePermissions($roleIds['super_admin'], $original);
            DB::execute(
                'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
                [$roleIds['super_admin'], $permissionIds['roles.manage']]
            );

            $super = AdminPolicy::actor($super1Id);
            policyExpect($super !== null, 'super fixture missing');
            policyExpect(AdminPolicy::canAccessAdmin($super), 'admin.access was lost unexpectedly');
            policyExpect(!AdminPolicy::canManageRoles($super), 'super managed roles without roles.manage');
        } finally {
            policyRestoreRolePermissions($roleIds['super_admin'], $original);
        }

        return 'both permissions required';
    });

    policyCheck('Admin roles.manage does not grant role-matrix control', static function () use (
        $admin1Id,
        $roleIds,
        $permissionIds
    ) {
        $original = policyRolePermissionIds($roleIds['admin']);

        try {
            DB::execute(
                'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
                [$roleIds['admin'], $permissionIds['roles.manage']]
            );

            $admin = AdminPolicy::actor($admin1Id);
            policyExpect($admin !== null, 'admin fixture missing');
            policyExpect(
                in_array('roles.manage', AdminPolicy::permissions($admin), true),
                'fixture permission was not granted'
            );
            policyExpect(!AdminPolicy::canManageRoles($admin), 'admin controlled the role matrix');
        } finally {
            policyRestoreRolePermissions($roleIds['admin'], $original);
        }

        return 'role gate wins';
    });

    policyCheck('AdminPolicy never reads the Auth permission cache', static function () use (
        $admin1Id,
        $roleIds
    ) {
        $userProperty       = new ReflectionProperty(Auth::class, 'user');
        $resolvedProperty   = new ReflectionProperty(Auth::class, 'resolved');
        $permissionsProperty = new ReflectionProperty(Auth::class, 'permissions');

        $userProperty->setAccessible(true);
        $resolvedProperty->setAccessible(true);
        $permissionsProperty->setAccessible(true);

        try {
            $userProperty->setValue(null, [
                'id'           => $admin1Id,
                'role_id'      => $roleIds['admin'],
                'role_name'    => 'admin',
                'role_label_ar' => 'مدير',
                'role_label_en' => 'Admin',
                'status'       => 'active',
            ]);
            $resolvedProperty->setValue(null, true);
            $permissionsProperty->setValue(null, [
                'admin.access',
                'roles.manage',
                'users.manage',
            ]);

            policyExpect(Auth::can('roles.manage'), 'Auth cache fixture is not stale');
            policyExpect(in_array('roles.manage', Auth::permissions(), true), 'Auth cache fixture missing');

            $admin = AdminPolicy::actor($admin1Id);
            policyExpect($admin !== null, 'admin fixture missing');
            policyExpect(!AdminPolicy::canManageRoles($admin), 'policy trusted the Auth cache');

            DB::transaction(static function () use ($admin1Id): void {
                $context = AdminPolicy::lockWriteContext($admin1Id);
                policyExpect(
                    !in_array('roles.manage', $context['permissions'], true),
                    'write context trusted the Auth cache'
                );
            });
        } finally {
            $userProperty->setValue(null, null);
            $resolvedProperty->setValue(null, false);
            $permissionsProperty->setValue(null, []);
        }

        return 'DB only';
    });

    // ---------------------------------------------------------- user locks

    policyCheck('User and write-context locks require an open transaction', static function () use ($admin1Id) {
        policyExpectThrowsType(
            static fn () => AdminPolicy::lockUsers([$admin1Id]),
            LogicException::class,
            'lockUsers ran outside a transaction'
        );

        policyExpectThrowsType(
            static fn () => AdminPolicy::lockWriteContext($admin1Id),
            LogicException::class,
            'lockWriteContext ran outside a transaction'
        );

        policyExpectThrowsType(
            static fn () => AdminPolicy::canRemoveActiveSuperAdmin([
                'id' => $admin1Id,
                'role_name' => 'admin',
                'status' => 'active',
            ]),
            LogicException::class,
            'canRemoveActiveSuperAdmin ran outside a transaction'
        );

        return '3 rejected';
    });

    policyCheck('lockUsers deduplicates, orders and omits missing ids', static function () use (
        $admin1Id,
        $student1Id
    ) {
        return DB::transaction(static function () use ($admin1Id, $student1Id): string {
            $users = AdminPolicy::lockUsers([$student1Id, $admin1Id, $student1Id]);

            $expected = [$admin1Id, $student1Id];
            sort($expected, SORT_NUMERIC);

            policyExpect(array_keys($users) === $expected, 'locked ids are not ascending');

            $expectedKeys = [
                'id', 'role_id', 'status', 'session_version',
                'role_name', 'role_label_ar', 'role_label_en', 'role_is_system',
            ];
            policyExpect(array_keys($users[$student1Id]) === $expectedKeys, 'unexpected locked row keys');
            policyExpect((string) $users[$student1Id]['role_name'] === 'student', 'student role mismatch');
            policyExpect(!array_key_exists('email', $users[$student1Id]), 'email leaked from lockUsers');

            $partial = AdminPolicy::lockUsers([$student1Id, 99999999]);
            policyExpect(array_keys($partial) === [$student1Id], 'missing id was not omitted');

            policyExpect(AdminPolicy::lockUsers([]) === [], 'empty lock request did not return an empty set');

            policyExpectThrowsType(
                static fn () => AdminPolicy::lockUsers([0]),
                InvalidArgumentException::class,
                'zero user id was accepted'
            );

            return '3 cases';
        });
    });

    policyCheck('lockUsers reads current role data from the database', static function () use (
        $student1Id,
        $roleIds,
        $studentLabelOriginal,
        $suffix
    ) {
        $changed = 'Policy label ' . $suffix;

        try {
            DB::execute('UPDATE nv_roles SET label_en = ? WHERE id = ?', [$changed, $roleIds['student']]);

            return DB::transaction(static function () use ($student1Id, $changed): string {
                $users = AdminPolicy::lockUsers([$student1Id]);
                policyExpect(
                    (string) $users[$student1Id]['role_label_en'] === $changed,
                    'lockUsers returned a stale role label'
                );

                return 'fresh label';
            });
        } finally {
            DB::execute(
                'UPDATE nv_roles SET label_en = ? WHERE id = ?',
                [$studentLabelOriginal, $roleIds['student']]
            );
        }
    });

    policyCheck('Write context loads actor, targets and current permissions', static function () use (
        $admin1Id,
        $student1Id,
        $instructor1Id
    ) {
        return DB::transaction(static function () use ($admin1Id, $student1Id, $instructor1Id): string {
            $context = AdminPolicy::lockWriteContext($admin1Id, [
                $student1Id,
                $instructor1Id,
                $student1Id,
            ]);

            policyExpect($context['actor'] !== null, 'write actor missing');
            policyExpect((int) $context['actor']['id'] === $admin1Id, 'write actor id mismatch');
            policyExpect((string) $context['actor']['role_name'] === 'admin', 'write actor role mismatch');
            policyExpect($context['actor_role'] !== null, 'actor role row missing');
            policyExpect((string) $context['actor_role']['name'] === 'admin', 'locked actor role mismatch');

            $expectedIds = [$admin1Id, $instructor1Id, $student1Id];
            sort($expectedIds, SORT_NUMERIC);
            policyExpect(array_keys($context['users']) === $expectedIds, 'write target ids mismatch');

            $fresh = AdminPolicy::permissions(AdminPolicy::actor($admin1Id) ?? []);
            policyExpect($context['permissions'] === $fresh, 'write permissions differ from fresh DB read');
            policyExpect(
                !in_array('roles.manage', $context['permissions'], true),
                'admin write context has roles.manage'
            );

            $missing = AdminPolicy::lockWriteContext($admin1Id, [99999999]);
            policyExpect($missing['actor'] !== null, 'missing target removed the actor');
            policyExpect(array_keys($missing['users']) === [$admin1Id], 'missing target was not omitted');

            return 'context';
        });
    });

    policyCheck('Write context fails closed for a missing actor', static function () use ($student1Id) {
        return DB::transaction(static function () use ($student1Id): string {
            $context = AdminPolicy::lockWriteContext(99999999, [$student1Id]);

            policyExpect($context['actor'] === null, 'missing actor was accepted');
            policyExpect($context['actor_role'] === null, 'missing actor has a role');
            policyExpect($context['permissions'] === [], 'missing actor has permissions');
            policyExpect(array_key_exists($student1Id, $context['users']), 'target was not locked');

            return 'actor null';
        });
    });

    policyCheck('Write context fails closed for a suspended actor', static function () use (
        $suspendedAdminId,
        $student1Id
    ) {
        return DB::transaction(static function () use ($suspendedAdminId, $student1Id): string {
            $context = AdminPolicy::lockWriteContext($suspendedAdminId, [$student1Id]);

            policyExpect($context['actor'] === null, 'suspended actor was accepted');
            policyExpect($context['actor_role'] === null, 'suspended actor has a role');
            policyExpect($context['permissions'] === [], 'suspended actor has permissions');
            policyExpect(array_key_exists($suspendedAdminId, $context['users']), 'suspended user was not locked');
            policyExpect(array_key_exists($student1Id, $context['users']), 'target was not locked');

            return 'actor null';
        });
    });

    policyCheck('Write context fails closed for an invalid or unknown actor role', static function () use (
        $orphanUserId,
        $unknownRoleUserId
    ) {
        return DB::transaction(static function () use ($orphanUserId, $unknownRoleUserId): string {
            $orphan = AdminPolicy::lockWriteContext($orphanUserId);

            policyExpect($orphan['actor'] !== null, 'orphan actor row missing');
            policyExpect($orphan['actor_role'] === null, 'orphan role was accepted');
            policyExpect($orphan['permissions'] === [], 'orphan role has permissions');
            policyExpect(!AdminPolicy::canAccessAdmin($orphan['actor'], $orphan['permissions']), 'orphan entered admin');

            $unknown = AdminPolicy::lockWriteContext($unknownRoleUserId);

            policyExpect($unknown['actor'] !== null, 'unknown actor row missing');
            policyExpect($unknown['actor_role'] !== null, 'unknown role row missing');
            policyExpect($unknown['permissions'] === [], 'unknown role has permissions');
            policyExpect(!AdminPolicy::canAccessAdmin($unknown['actor'], $unknown['permissions']), 'unknown entered admin');

            return 'both denied';
        });
    });

    policyCheck('Write context locks user, role and permission rows', static function () use (
        $admin1Id,
        $student1Id
    ) {
        $second = policySecondConnection();

        try {
            DB::transaction(static function () use ($admin1Id, $student1Id, $second): void {
                $context = AdminPolicy::lockWriteContext($admin1Id, [$student1Id]);

                policyExpect($context['actor_role'] !== null, 'actor role missing');
                $roleId = (int) $context['actor_role']['id'];

                policyExpectLockTimeout(
                    static fn () => $second->query(
                        'SELECT id FROM nv_users WHERE id = ' . $student1Id . ' FOR UPDATE'
                    ),
                    'target user row is not locked'
                );

                policyExpectLockTimeout(
                    static fn () => $second->query(
                        'SELECT id FROM nv_roles WHERE id = ' . $roleId . ' FOR UPDATE'
                    ),
                    'actor role row is not locked'
                );

                policyExpectLockTimeout(
                    static fn () => $second->query(
                        'SELECT permission_id FROM nv_role_permissions
                         WHERE role_id = ' . $roleId . ' LIMIT 1 FOR UPDATE'
                    ),
                    'actor role permissions are not locked'
                );
            });
        } finally {
            $second->exec('ROLLBACK');
            $second = null;
        }

        return '3 locks';
    });

    // ----------------------------------------------- last super admin guard

    policyCheck('Last active super_admin is protected', static function () use (
        $super1Id,
        $super2Id
    ) {
        $super1 = AdminPolicy::actor($super1Id);
        $super2 = AdminPolicy::actor($super2Id);

        policyExpect($super1 !== null && $super2 !== null, 'super fixtures missing');

        DB::transaction(static function () use ($super1, $super2): void {
            policyExpect(
                AdminPolicy::canRemoveActiveSuperAdmin($super1),
                'no-op removal was denied'
            );
            policyExpect(
                AdminPolicy::canRemoveActiveSuperAdmin($super1, null, 'suspended'),
                'suspending one of two supers was denied'
            );
            policyExpect(
                AdminPolicy::canRemoveActiveSuperAdmin($super1, 'admin', null),
                'demoting one of two supers was denied'
            );
            policyExpect(
                AdminPolicy::canRemoveActiveSuperAdmin($super2),
                'second super no-op was denied'
            );
        });

        DB::execute('UPDATE nv_users SET status = ? WHERE id = ?', ['suspended', $super2Id]);

        try {
            $suspendedSuper2 = $super2;
            $suspendedSuper2['status'] = 'suspended';

            DB::transaction(static function () use ($super1, $suspendedSuper2): void {
                policyExpect(
                    !AdminPolicy::canRemoveActiveSuperAdmin($super1, null, 'suspended'),
                    'last active super_admin was suspended'
                );
                policyExpect(
                    !AdminPolicy::canRemoveActiveSuperAdmin($super1, 'admin', null),
                    'last active super_admin was demoted'
                );
                policyExpect(
                    AdminPolicy::canRemoveActiveSuperAdmin($super1),
                    'no-op on the last super_admin was denied'
                );
                policyExpect(
                    AdminPolicy::canRemoveActiveSuperAdmin($suspendedSuper2),
                    'suspended super_admin removal was denied'
                );
                policyExpect(
                    !AdminPolicy::canRemoveActiveSuperAdmin([
                        'id'        => 0,
                        'role_name' => 'super_admin',
                        'status'    => 'active',
                    ]),
                    'unknown active super_admin was treated as removable'
                );
            });
        } finally {
            DB::execute('UPDATE nv_users SET status = ? WHERE id = ?', ['active', $super2Id]);
        }

        return '2 -> 1';
    });

    // ------------------------------------------------ no free actor

    policyCheck('An arbitrary actor cannot be selected without the bypass', static function () use (
        $student1Id
    ) {
        $code = 'putenv(' . var_export('NV_CONFIG_FILE=' . NV_BASE_PATH . '/config/config.test.php', true) . ');'
            . 'require ' . var_export(NV_BASE_PATH . '/app/bootstrap.php', true) . ';'
            . '$actor = App\\Services\\AdminPolicy::actor(' . $student1Id . ');'
            . 'echo json_encode(['
            . '"bypass" => defined("NV_ADMIN_TEST_ACTOR_BYPASS"),'
            . '"actor" => $actor === null ? null : (int) $actor["id"]'
            . ']);';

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

        policyExpect(is_resource($process), 'unable to start the no-bypass subprocess');

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        policyExpect($exit === 0, 'no-bypass subprocess failed: ' . trim($stderr));

        $data = json_decode(trim($stdout), true);
        policyExpect(is_array($data), 'no-bypass subprocess returned invalid JSON: ' . trim($stdout));
        policyExpect($data['bypass'] === false, 'bypass was defined without the support file');
        policyExpect($data['actor'] === null, 'actor was selected without the bypass');

        return 'denied';
    });
} finally {
    foreach ($baselinePermissions as $roleId => $permissionIds) {
        policyRestoreRolePermissions((int) $roleId, $permissionIds);
    }

    DB::execute(
        'UPDATE nv_roles SET label_en = ? WHERE id = ?',
        [$studentLabelOriginal, $roleIds['student']]
    );

    foreach ($otherSuperStatuses as $userId => $status) {
        DB::execute('UPDATE nv_users SET status = ? WHERE id = ?', [$status, $userId]);
    }

    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', ['phase3.policy.%']);
    DB::execute('DELETE FROM nv_roles WHERE name LIKE ?', ['phase3_role_%']);
}

// -------------------------------------------------------------------- report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 3 AdminPolicy test suite' . PHP_EOL;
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
