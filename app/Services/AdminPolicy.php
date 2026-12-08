<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use InvalidArgumentException;
use LogicException;

/**
 * Authoritative authorization policy for administrative services.
 *
 * Read-only UI checks may call the can*() helpers directly. Every write path
 * MUST call lockWriteContext() inside the same transaction as the business
 * write and use only the actor/permissions values it returns. This class never
 * consults Auth::can() or Auth::permissions(), because Auth caches permissions
 * for the request and treats super_admin as an unconditional allow. Both are
 * unsuitable for authorization decisions that must observe a concurrent
 * permission change.
 *
 * Lock order for every administrative write:
 *
 *   1. nv_users rows, ascending id, FOR UPDATE
 *   2. actor role row, FOR UPDATE
 *   3. actor role permissions, FOR UPDATE (current read)
 *   4. target role row (AdminRoles writes only), FOR UPDATE
 *   5. target role permissions (AdminRoles writes only), FOR UPDATE
 *
 * No transaction may acquire a user row after it has acquired a role row.
 */
final class AdminPolicy
{
    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_ADMIN       = 'admin';
    public const ROLE_INSTRUCTOR  = 'instructor';
    public const ROLE_STUDENT     = 'student';

    public const PERM_ADMIN_ACCESS = 'admin.access';
    public const PERM_USERS_VIEW   = 'users.view';
    public const PERM_USERS_MANAGE = 'users.manage';
    public const PERM_ROLES_MANAGE = 'roles.manage';
    public const PERM_COURSES_VIEW = 'courses.view';
    public const PERM_ORDERS_REVIEW = 'orders.review';
    public const PERM_SETTINGS_MANAGE = 'settings.manage';

    /**
     * Test runners may define this constant only through
     * tests/support/admin-test-bypass.php after proving the process is a CLI
     * test pointed at config/config.test.php and a *_test database.
     */
    public const TEST_BYPASS_CONSTANT = 'NV_ADMIN_TEST_ACTOR_BYPASS';

    /** @var array<string, int> */
    private const ROLE_RANKS = [
        self::ROLE_SUPER_ADMIN => 4,
        self::ROLE_ADMIN       => 3,
        self::ROLE_INSTRUCTOR  => 2,
        self::ROLE_STUDENT     => 1,
    ];

    /**
     * Load an active actor and bind it to the authenticated session identity.
     *
     * The returned row intentionally excludes e-mail, password hashes and
     * session metadata. Role labels come from the current database row.
     *
     * @return array<string, mixed>|null
     */
    public static function actor(int $actorUserId): ?array
    {
        if ($actorUserId <= 0) {
            return null;
        }

        if (!self::actorBindingAllowed($actorUserId)) {
            return null;
        }

        $row = Database::fetch(
            'SELECT u.id, u.role_id, u.status, u.session_version,
                    r.name AS role_name,
                    r.label_ar AS role_label_ar,
                    r.label_en AS role_label_en,
                    r.is_system AS role_is_system
             FROM nv_users u
             LEFT JOIN nv_roles r ON r.id = u.role_id
             WHERE u.id = ?',
            [$actorUserId]
        );

        if ($row === null
            || (string) ($row['status'] ?? '') !== 'active'
            || (string) ($row['role_name'] ?? '') === ''
        ) {
            return null;
        }

        $row['id']              = (int) $row['id'];
        $row['role_id']         = (int) $row['role_id'];
        $row['session_version'] = (int) $row['session_version'];
        $row['role_is_system']  = (int) $row['role_is_system'];

        return $row;
    }

    /**
     * Read the actor's current permissions directly from the database.
     *
     * This is safe for display/read checks. Write checks must use the
     * permissions returned by lockWriteContext() instead.
     *
     * @param array<string, mixed> $actor
     * @return array<int, string>
     */
    public static function permissions(array $actor): array
    {
        $roleId = (int) ($actor['role_id'] ?? 0);
        if ($roleId <= 0) {
            return [];
        }

        $rows = Database::fetchAll(
            'SELECT p.name
             FROM nv_role_permissions rp
             JOIN nv_permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = ?
             ORDER BY p.name',
            [$roleId]
        );

        return array_map(
            static fn (array $row): string => (string) $row['name'],
            $rows
        );
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<int, string>|null $permissions
     */
    public static function canAccessAdmin(array $actor, ?array $permissions = null): bool
    {
        if ((string) ($actor['status'] ?? '') !== 'active') {
            return false;
        }

        $roleName = (string) ($actor['role_name'] ?? '');
        if (!in_array($roleName, [self::ROLE_SUPER_ADMIN, self::ROLE_ADMIN], true)) {
            return false;
        }

        return in_array(
            self::PERM_ADMIN_ACCESS,
            $permissions ?? self::permissions($actor),
            true
        );
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<int, string>|null $permissions
     */
    public static function canViewUsers(array $actor, ?array $permissions = null): bool
    {
        $permissions ??= self::permissions($actor);

        return self::canAccessAdmin($actor, $permissions)
            && in_array(self::PERM_USERS_VIEW, $permissions, true);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<int, string>|null $permissions
     */
    public static function canManageUsers(array $actor, ?array $permissions = null): bool
    {
        $permissions ??= self::permissions($actor);

        return self::canAccessAdmin($actor, $permissions)
            && in_array(self::PERM_USERS_MANAGE, $permissions, true);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<int, string>|null $permissions
     */
    public static function canViewCourses(array $actor, ?array $permissions = null): bool
    {
        $permissions ??= self::permissions($actor);

        return self::canAccessAdmin($actor, $permissions)
            && in_array(self::PERM_COURSES_VIEW, $permissions, true);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<int, string>|null $permissions
     */
    public static function canReviewOrders(array $actor, ?array $permissions = null): bool
    {
        $permissions ??= self::permissions($actor);

        return self::canAccessAdmin($actor, $permissions)
            && in_array(self::PERM_ORDERS_REVIEW, $permissions, true);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<int, string>|null $permissions
     */
    public static function canManageSettings(array $actor, ?array $permissions = null): bool
    {
        $permissions ??= self::permissions($actor);

        return self::canAccessAdmin($actor, $permissions)
            && in_array(self::PERM_SETTINGS_MANAGE, $permissions, true);
    }

    /**
     * Admins may manage only lower-ranked users, never themselves.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $target
     * @param array<int, string>|null $permissions
     */
    public static function canManageTarget(
        array $actor,
        array $target,
        ?array $permissions = null
    ): bool {
        if (!self::canManageUsers($actor, $permissions)) {
            return false;
        }

        $actorId  = (int) ($actor['id'] ?? 0);
        $targetId = (int) ($target['id'] ?? 0);

        if ($actorId <= 0 || $targetId <= 0 || $actorId === $targetId) {
            return false;
        }

        $actorRank  = self::roleRank((string) ($actor['role_name'] ?? ''));
        $targetRank = self::roleRank((string) ($target['role_name'] ?? ''));

        return $targetRank > 0 && $actorRank > $targetRank;
    }

    /**
     * Roles this actor may assign through user management.
     *
     * super_admin is never assignable. Instructors and students cannot manage
     * users at all, so their list is empty. The result is ordered strongest
     * first.
     *
     * @param array<string, mixed> $actor
     * @param array<int, string>|null $permissions
     * @return array<int, string>
     */
    public static function assignableRoleNames(
        array $actor,
        ?array $permissions = null
    ): array {
        if (!self::canManageUsers($actor, $permissions)) {
            return [];
        }

        $actorRank = self::roleRank((string) ($actor['role_name'] ?? ''));
        if ($actorRank <= 0) {
            return [];
        }

        $roles = [];

        foreach (self::ROLE_RANKS as $name => $rank) {
            if ($rank > 0 && $rank < $actorRank && $name !== self::ROLE_SUPER_ADMIN) {
                $roles[] = $name;
            }
        }

        return $roles;
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<int, string>|null $permissions
     */
    public static function canAssignRole(
        array $actor,
        string $roleName,
        ?array $permissions = null
    ): bool {
        $permissions ??= self::permissions($actor);

        if (!self::canManageUsers($actor, $permissions)) {
            return false;
        }

        return in_array($roleName, self::assignableRoleNames($actor, $permissions), true);
    }

    /**
     * Only a super_admin with the real roles.manage permission may edit the
     * role/permission matrix. Being super_admin is not sufficient by itself.
     *
     * @param array<string, mixed> $actor
     * @param array<int, string>|null $permissions
     */
    public static function canManageRoles(array $actor, ?array $permissions = null): bool
    {
        if ((string) ($actor['role_name'] ?? '') !== self::ROLE_SUPER_ADMIN) {
            return false;
        }

        $permissions ??= self::permissions($actor);

        return self::canAccessAdmin($actor, $permissions)
            && in_array(self::PERM_ROLES_MANAGE, $permissions, true);
    }

    /**
     * Defense-in-depth invariant: never remove the last active super_admin.
     *
     * Must run inside an open transaction so the active super_admin set cannot
     * change between the check and the caller's write. It acquires user-row
     * locks, so call it only before any role-row lock in the transaction. The
     * current user rules make super_admin targets unreachable, so services
     * should not need this helper; it remains an independent invariant for
     * future callers.
     *
     * @param array<string, mixed> $target
     */
    public static function canRemoveActiveSuperAdmin(
        array $target,
        ?string $newRoleName = null,
        ?string $newStatus = null
    ): bool {
        self::requireTransaction('AdminPolicy::canRemoveActiveSuperAdmin()');

        $targetRole   = (string) ($target['role_name'] ?? '');
        $targetStatus = (string) ($target['status'] ?? '');

        if ($targetRole !== self::ROLE_SUPER_ADMIN || $targetStatus !== 'active') {
            return true;
        }

        $targetId = (int) ($target['id'] ?? 0);
        if ($targetId <= 0) {
            return false;
        }

        $resultRole   = $newRoleName ?? $targetRole;
        $resultStatus = $newStatus ?? $targetStatus;

        if ($resultRole === self::ROLE_SUPER_ADMIN && $resultStatus === 'active') {
            return true;
        }

        $superRoleId = (int) Database::scalar(
            'SELECT id FROM nv_roles WHERE name = ?',
            [self::ROLE_SUPER_ADMIN]
        );

        if ($superRoleId <= 0) {
            return false;
        }

        $rows = Database::fetchAll(
            'SELECT id
             FROM nv_users
             WHERE role_id = ? AND status = ?
             ORDER BY id ASC
             FOR UPDATE',
            [$superRoleId, 'active']
        );

        $activeIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $rows
        );

        // If the supposed target is not in the locked set, fail closed.
        if (!in_array($targetId, $activeIds, true)) {
            return false;
        }

        return count($activeIds) > 1;
    }

    /**
     * Decide whether an actor id may be used for this request.
     *
     * Normal requests require an authenticated session with exactly this id.
     * The explicit test bypass still requires CLI, the testing environment and
     * a *_test database; a bypass that is defined but ineligible is treated as
     * a hard configuration error, never as an allow.
     */
    public static function sessionActorMatches(
        int $actorUserId,
        ?int $sessionActorId,
        string $sapi,
        string $env,
        ?string $databaseName,
        bool $testBypassDefined
    ): bool {
        if ($actorUserId <= 0) {
            return false;
        }

        if ($testBypassDefined) {
            return $sapi === 'cli'
                && $env === 'testing'
                && is_string($databaseName)
                && preg_match('/^[a-z][a-z0-9_]*_test$/', $databaseName) === 1;
        }

        return $sessionActorId !== null && $sessionActorId === $actorUserId;
    }

    /**
     * Lock the requested user rows in ascending id order and return fresh rows.
     *
     * Missing ids are omitted (callers report not_found). Invalid ids are a
     * programming error and throw. Role data is loaded from the current
     * database rows after the user locks; a missing/invalid role yields a null
     * role_name and every authorization check fails closed.
     *
     * Must run inside an open transaction and before any role-row lock in that
     * transaction; this method acquires user-row locks.
     *
     * @param array<int, int> $userIds
     * @return array<int, array<string, mixed>> keyed by user id, ascending
     */
    public static function lockUsers(array $userIds): array
    {
        self::requireTransaction('AdminPolicy::lockUsers()');

        $ids = [];

        foreach ($userIds as $userId) {
            if (!is_int($userId) || $userId <= 0) {
                throw new InvalidArgumentException('User ids must be positive integers.');
            }

            $ids[$userId] = $userId;
        }

        if ($ids === []) {
            return [];
        }

        $ids = array_values($ids);
        sort($ids, SORT_NUMERIC);

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        $userRows = Database::fetchAll(
            'SELECT id, role_id, status, session_version
             FROM nv_users
             WHERE id IN (' . $placeholders . ')
             ORDER BY id ASC
             FOR UPDATE',
            $ids
        );

        if ($userRows === []) {
            return [];
        }

        $roleIds = [];

        foreach ($userRows as $row) {
            $roleId = (int) $row['role_id'];
            if ($roleId > 0) {
                $roleIds[$roleId] = $roleId;
            }
        }

        $roles = [];

        if ($roleIds !== []) {
            $roleIds = array_values($roleIds);
            sort($roleIds, SORT_NUMERIC);

            // Role definitions are system-managed and immutable through the
            // application. This read only enriches the locked user rows; the
            // authorization-critical actor role is then locked separately in
            // lockWriteContext().
            $rolePlaceholders = implode(', ', array_fill(0, count($roleIds), '?'));
            $roleRows = Database::fetchAll(
                'SELECT id, name, label_ar, label_en, is_system
                 FROM nv_roles
                 WHERE id IN (' . $rolePlaceholders . ')
                 ORDER BY id ASC',
                $roleIds
            );

            foreach ($roleRows as $roleRow) {
                $roles[(int) $roleRow['id']] = $roleRow;
            }
        }

        $users = [];

        foreach ($userRows as $row) {
            $id     = (int) $row['id'];
            $roleId = (int) $row['role_id'];
            $role   = $roles[$roleId] ?? null;

            $users[$id] = [
                'id'              => $id,
                'role_id'         => $roleId,
                'status'          => (string) $row['status'],
                'session_version' => (int) $row['session_version'],
                'role_name'       => $role === null ? null : (string) $role['name'],
                'role_label_ar'   => $role === null ? null : (string) $role['label_ar'],
                'role_label_en'   => $role === null ? null : (string) $role['label_en'],
                'role_is_system'  => $role === null ? null : (int) $role['is_system'],
            ];
        }

        return $users;
    }

    /**
     * Authoritative write context.
     *
     * Locks the actor and every target user row in one ascending-id pass, then
     * locks the actor's role row and reads the actor's permissions with a
     * current read (FOR UPDATE). The returned permissions are safe for the
     * rest of the surrounding transaction: a concurrent permission revocation
     * waits on the actor role row until this transaction ends.
     *
     * Returns actor=null when the session identity does not match or the actor
     * does not exist/active. Callers must deny the write in that case.
     *
     * @param array<int, int> $targetUserIds
     * @return array{
     *     actor: array<string, mixed>|null,
     *     users: array<int, array<string, mixed>>,
     *     actor_role: array<string, mixed>|null,
     *     permissions: array<int, string>
     * }
     */
    public static function lockWriteContext(int $actorUserId, array $targetUserIds = []): array
    {
        self::requireTransaction('AdminPolicy::lockWriteContext()');

        if ($actorUserId <= 0) {
            throw new InvalidArgumentException('Actor id must be a positive integer.');
        }

        $targets = [];

        foreach ($targetUserIds as $targetId) {
            if (!is_int($targetId) || $targetId <= 0) {
                throw new InvalidArgumentException('Target ids must be positive integers.');
            }

            $targets[$targetId] = $targetId;
        }

        if (!self::actorBindingAllowed($actorUserId)) {
            return [
                'actor'       => null,
                'users'       => [],
                'actor_role'  => null,
                'permissions' => [],
            ];
        }

        $ids   = array_values($targets);
        $ids[] = $actorUserId;
        $ids   = array_values(array_unique($ids));

        $users = self::lockUsers($ids);
        $actor = $users[$actorUserId] ?? null;

        if ($actor === null || (string) ($actor['status'] ?? '') !== 'active') {
            return [
                'actor'       => null,
                'users'       => $users,
                'actor_role'  => null,
                'permissions' => [],
            ];
        }

        $roleId = (int) $actor['role_id'];
        $role   = null;

        if ($roleId > 0) {
            $role = Database::fetch(
                'SELECT id, name, label_ar, label_en, is_system
                 FROM nv_roles
                 WHERE id = ?
                 FOR UPDATE',
                [$roleId]
            );
        }

        if ($role === null) {
            $users[$actorUserId]['role_name']      = null;
            $users[$actorUserId]['role_label_ar']  = null;
            $users[$actorUserId]['role_label_en']  = null;
            $users[$actorUserId]['role_is_system'] = null;

            return [
                'actor'       => $users[$actorUserId],
                'users'       => $users,
                'actor_role'  => null,
                'permissions' => [],
            ];
        }

        $actor['role_name']      = (string) $role['name'];
        $actor['role_label_ar']  = (string) $role['label_ar'];
        $actor['role_label_en']  = (string) $role['label_en'];
        $actor['role_is_system'] = (int) $role['is_system'];
        $users[$actorUserId]     = $actor;

        $permissions = self::lockedPermissions($roleId);

        return [
            'actor'       => $actor,
            'users'       => $users,
            'actor_role'  => $role,
            'permissions' => $permissions,
        ];
    }

    private static function roleRank(string $roleName): int
    {
        return self::ROLE_RANKS[$roleName] ?? 0;
    }

    /**
     * @return array<int, string>
     */
    private static function lockedPermissions(int $roleId): array
    {
        $rows = Database::fetchAll(
            'SELECT p.name
             FROM nv_role_permissions rp
             JOIN nv_permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = ?
             ORDER BY p.name
             FOR UPDATE',
            [$roleId]
        );

        return array_map(
            static fn (array $row): string => (string) $row['name'],
            $rows
        );
    }

    private static function actorBindingAllowed(int $actorUserId): bool
    {
        $bypass = defined(self::TEST_BYPASS_CONSTANT)
            && constant(self::TEST_BYPASS_CONSTANT) === true;

        if ($bypass && !self::testConfigSelected()) {
            throw new LogicException(
                'The administrative test actor bypass is only valid with config/config.test.php.'
            );
        }

        $matches = self::sessionActorMatches(
            $actorUserId,
            Auth::id(),
            PHP_SAPI,
            (string) Config::get('app.env', ''),
            Database::databaseName(),
            $bypass
        );

        if (!$matches && $bypass) {
            throw new LogicException(
                'The administrative test actor bypass is only valid for CLI tests '
                . 'using config/config.test.php and a *_test database.'
            );
        }

        return $matches;
    }

    private static function testConfigSelected(): bool
    {
        $selected = getenv('NV_CONFIG_FILE');
        $selected = is_string($selected) ? realpath($selected) : false;
        $expected = realpath(NV_BASE_PATH . '/config/config.test.php');

        return $selected !== false
            && $expected !== false
            && $selected === $expected;
    }

    private static function requireTransaction(string $method): void
    {
        if (!Database::connection()->inTransaction()) {
            throw new LogicException($method . ' must be called inside Database::transaction().');
        }
    }
}
