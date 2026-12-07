<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use LogicException;
use PDOException;
use RuntimeException;

/**
 * Administrative user management service.
 *
 * Read methods use the current database-backed role graph through
 * AdminPolicy::actor()/permissions(). Write methods never use Auth::can(),
 * Auth::permissions() or AdminPolicy::permissions(): every write starts its own
 * transaction, calls AdminPolicy::lockWriteContext() first and then performs all
 * authorization with the locked actor, target and permissions.
 *
 * The caller (a future controller) must pass Auth::id() as the actor. The
 * service cannot verify that contract by itself; AdminPolicy binds the supplied
 * id to the authenticated session on every call.
 */
final class AdminUsers
{
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    public const DEFAULT_PER_PAGE = 25;
    public const MAX_PER_PAGE     = 100;
    public const MAX_SEARCH_LENGTH = 100;

    /** @var array<int, string> */
    private const PROFILE_FIELDS = ['first_name', 'last_name', 'phone', 'bio'];

    /** @var array<int, string> */
    private const STATUSES = [self::STATUS_ACTIVE, self::STATUS_SUSPENDED];

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function paginate(int $actorUserId, array $filters = []): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (!$auth['ok']) {
            return $auth;
        }

        $filters = self::normalizeFilters($filters);

        if (!$filters['valid']) {
            return [
                'ok'         => true,
                'items'      => [],
                'pagination' => [
                    'page'     => $filters['page'],
                    'per_page' => $filters['per_page'],
                    'total'    => 0,
                    'pages'    => 0,
                ],
            ];
        }

        $total = (int) Database::scalar(
            'SELECT COUNT(*)
             FROM nv_users u
             JOIN nv_roles r ON r.id = u.role_id
             ' . $filters['where'],
            $filters['params']
        );

        $perPage = $filters['per_page'];
        $pages   = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page    = $pages > 0 ? min($filters['page'], $pages) : 1;
        $offset  = ($page - 1) * $perPage;

        $rows = [];

        if ($total > 0) {
            $rows = Database::fetchAll(
                'SELECT u.id, u.first_name, u.last_name, u.email, u.status, u.role_id,
                        r.name AS role_name, r.label_ar, r.label_en,
                        u.last_login_at, u.created_at
                 FROM nv_users u
                 JOIN nv_roles r ON r.id = u.role_id
                 ' . $filters['where'] . '
                 ORDER BY u.id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $filters['params']
            );
        }

        $items = array_map(
            static fn (array $row): array => self::publicUser(
                $row,
                $auth['actor'],
                $auth['permissions'],
                false
            ),
            $rows
        );

        return [
            'ok'         => true,
            'items'      => $items,
            'pagination' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
                'pages'    => $pages,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function find(int $actorUserId, int $targetUserId): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (!$auth['ok']) {
            return $auth;
        }

        if ($targetUserId <= 0) {
            return self::failure('not_found');
        }

        $row = Database::fetch(
            'SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.bio,
                    u.status, u.role_id, u.last_login_at, u.created_at, u.updated_at,
                    r.name AS role_name, r.label_ar, r.label_en
             FROM nv_users u
             JOIN nv_roles r ON r.id = u.role_id
             WHERE u.id = ?',
            [$targetUserId]
        );

        if ($row === null) {
            return self::failure('not_found');
        }

        return [
            'ok'   => true,
            'user' => self::publicUser(
                $row,
                $auth['actor'],
                $auth['permissions'],
                true
            ),
        ];
    }

    /**
     * Roles available for the list filter.
     *
     * @return array<string, mixed>
     */
    public static function filterRoles(int $actorUserId): array
    {
        $auth = self::authorizeRead($actorUserId);
        if (!$auth['ok']) {
            return $auth;
        }

        $rows = Database::fetchAll(
            'SELECT id, name, label_ar, label_en
             FROM nv_roles
             ORDER BY id ASC'
        );

        return [
            'ok'    => true,
            'roles' => array_map(
                static fn (array $row): array => self::publicRole($row),
                $rows
            ),
        ];
    }

    /**
     * Roles the actor may assign through changeRole().
     *
     * @return array<string, mixed>
     */
    public static function assignableRoles(int $actorUserId): array
    {
        $auth = self::authorizeAssignable($actorUserId);
        if (!$auth['ok']) {
            return $auth;
        }

        $names = AdminPolicy::assignableRoleNames(
            $auth['actor'],
            $auth['permissions']
        );

        if ($names === []) {
            return ['ok' => true, 'roles' => []];
        }

        $placeholders = implode(', ', array_fill(0, count($names), '?'));
        $rows         = Database::fetchAll(
            'SELECT id, name, label_ar, label_en
             FROM nv_roles
             WHERE name IN (' . $placeholders . ')
             ORDER BY id ASC',
            $names
        );

        $byName = [];
        foreach ($rows as $row) {
            $byName[(string) $row['name']] = $row;
        }

        $roles = [];
        foreach ($names as $name) {
            if (isset($byName[$name])) {
                $roles[] = self::publicRole($byName[$name]);
            }
        }

        return ['ok' => true, 'roles' => $roles];
    }

    /**
     * Create a student account with an unusable random password and a one-time
     * setup link. The account, the setup token and both audit rows commit or
     * roll back together. The client cannot choose the role; it is always the
     * database-backed "student" role.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function createStudent(int $actorUserId, array $input): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        return Database::transaction(static function () use ($actorUserId, $input): array {
            $context = AdminPolicy::lockWriteContext($actorUserId);
            $actor   = $context['actor'];

            if ($actor === null || $context['actor_role'] === null) {
                return self::failure('forbidden');
            }

            $sessionVersion = self::sessionVersion();

            if ($sessionVersion === null || $sessionVersion !== (int) $actor['session_version']) {
                return self::failure('stale_session');
            }

            if (!AdminPolicy::canManageUsers($actor, $context['permissions'])) {
                return self::failure('forbidden');
            }

            $raw    = [];
            $errors = [];
            $fieldError = [
                'first_name' => 'name',
                'last_name'  => 'name',
                'email'      => 'email',
                'phone'      => 'phone',
            ];

            foreach ($fieldError as $field => $reason) {
                $value = $input[$field] ?? null;

                if ($value === null) {
                    $raw[$field] = '';
                    continue;
                }

                if (!is_scalar($value)) {
                    $errors[$field] = $reason;
                    $raw[$field]    = '';
                    continue;
                }

                $raw[$field] = trim((string) $value);
            }

            $values = [
                'first_name' => self::cleanName($raw['first_name'] ?? ''),
                'last_name'  => self::cleanName($raw['last_name'] ?? ''),
                'phone'      => $raw['phone'] ?? '',
            ];

            $profileErrors = Auth::profileErrors($values);

            foreach ($profileErrors as $field => $reason) {
                $errors[$field] = $reason;
            }

            $email = Auth::normalizeEmail($raw['email'] ?? '');

            if ($email === ''
                || mb_strlen($email) > 191
                || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            ) {
                $errors['email'] = 'email';
            }

            if ($errors !== []) {
                return [
                    'ok'     => false,
                    'reason' => 'validation',
                    'errors' => $errors,
                ];
            }

            // Optional pre-check for a friendly response; the unique index below
            // still closes the race between two concurrent creates.
            if (Database::fetch('SELECT id FROM nv_users WHERE email = ? LIMIT 1', [$email]) !== null) {
                return [
                    'ok'     => false,
                    'reason' => 'validation',
                    'errors' => ['email' => 'email_taken'],
                ];
            }

            $role = Database::fetch(
                'SELECT id FROM nv_roles WHERE name = ?',
                ['student']
            );

            if ($role === null) {
                throw new RuntimeException('Student role is missing.');
            }

            $phone = $values['phone'] === '' ? null : $values['phone'];

            try {
                Database::execute(
                    'INSERT INTO nv_users
                        (role_id, first_name, last_name, email, phone, password_hash, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        (int) $role['id'],
                        $values['first_name'],
                        $values['last_name'],
                        $email,
                        $phone,
                        PasswordPolicy::hash(bin2hex(random_bytes(32))),
                        self::STATUS_ACTIVE,
                    ]
                );
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                    return [
                        'ok'     => false,
                        'reason' => 'validation',
                        'errors' => ['email' => 'email_taken'],
                    ];
                }

                throw $exception;
            }

            $targetUserId = Database::lastInsertId();

            if ($targetUserId <= 0) {
                throw new RuntimeException('Unable to determine the created user id.');
            }

            $minutes = max(1, (int) Config::get('security.invite_ttl_minutes', 1440));
            $setup   = PasswordReset::createTokenInTransaction(
                $targetUserId,
                $minutes,
                Request::ip()
            );

            AdminAudit::record($actorUserId, AdminAudit::USER_CREATED, $targetUserId, []);
            AdminAudit::record(
                $actorUserId,
                AdminAudit::USER_SETUP_LINK_ISSUED,
                $targetUserId,
                []
            );

            $row = Database::fetch(
                'SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.bio,
                        u.status, u.role_id, u.last_login_at, u.created_at, u.updated_at,
                        r.name AS role_name, r.label_ar, r.label_en
                 FROM nv_users u
                 JOIN nv_roles r ON r.id = u.role_id
                 WHERE u.id = ?',
                [$targetUserId]
            );

            if ($row === null) {
                throw new RuntimeException('Unable to read the created user.');
            }

            return [
                'ok'      => true,
                'changed' => true,
                'user'    => self::publicUser(
                    $row,
                    $actor,
                    $context['permissions'],
                    true
                ),
                'setup'   => $setup,
            ];
        });
    }

    /**
     * Issue a fresh setup link for an existing active student. Issuing a new
     * token invalidates every earlier unused token for that account.
     *
     * @return array<string, mixed>
     */
    public static function issueSetupLink(int $actorUserId, int $targetUserId): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($targetUserId <= 0) {
            return self::failure('not_found');
        }

        return Database::transaction(static function () use (
            $actorUserId,
            $targetUserId
        ): array {
            $auth = self::authorizeWrite($actorUserId, $targetUserId);
            if (!$auth['ok']) {
                return $auth;
            }

            $target = $auth['target'];

            if ((string) ($target['role_name'] ?? '') !== 'student'
                || (string) ($target['status'] ?? '') !== self::STATUS_ACTIVE
            ) {
                return self::failure('invalid_state');
            }

            $minutes = max(1, (int) Config::get('security.invite_ttl_minutes', 1440));
            $setup   = PasswordReset::createTokenInTransaction(
                $targetUserId,
                $minutes,
                Request::ip()
            );

            AdminAudit::record(
                $actorUserId,
                AdminAudit::USER_SETUP_LINK_ISSUED,
                $targetUserId,
                []
            );

            $row = Database::fetch(
                'SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.bio,
                        u.status, u.role_id, u.last_login_at, u.created_at, u.updated_at,
                        r.name AS role_name, r.label_ar, r.label_en
                 FROM nv_users u
                 JOIN nv_roles r ON r.id = u.role_id
                 WHERE u.id = ?',
                [$targetUserId]
            );

            if ($row === null) {
                throw new RuntimeException('Unable to read the setup-link user.');
            }

            return [
                'ok'      => true,
                'changed' => true,
                'user'    => self::publicUser(
                    $row,
                    $auth['actor'],
                    $auth['permissions'],
                    true
                ),
                'setup'   => $setup,
            ];
        });
    }

    /**
     * Update the four editable profile fields only.
     *
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    public static function updateProfile(int $actorUserId, int $targetUserId, array $profile): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($targetUserId <= 0) {
            return self::failure('not_found');
        }

        return Database::transaction(static function () use ($actorUserId, $targetUserId, $profile): array {
            $auth = self::authorizeWrite($actorUserId, $targetUserId);
            if (!$auth['ok']) {
                return $auth;
            }

            $current = self::lockedProfile($targetUserId);
            if ($current === null) {
                return self::failure('not_found');
            }

            $normalized = self::normalizeProfile($profile, $current);
            if (!$normalized['ok']) {
                return $normalized;
            }

            if ($normalized['fields'] === []) {
                return ['ok' => true, 'changed' => false];
            }

            $affected = Database::execute(
                'UPDATE nv_users
                 SET first_name = ?, last_name = ?, phone = ?, bio = ?
                 WHERE id = ?',
                [
                    $normalized['values']['first_name'],
                    $normalized['values']['last_name'],
                    $normalized['values']['phone'],
                    $normalized['values']['bio'],
                    $targetUserId,
                ]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Administrative profile update changed an unexpected row count.');
            }

            AdminAudit::record(
                $actorUserId,
                AdminAudit::USER_PROFILE_UPDATE,
                $targetUserId,
                ['fields' => $normalized['fields']]
            );

            return ['ok' => true, 'changed' => true];
        });
    }

    /**
     * Change a target role and invalidate their sessions once.
     *
     * @return array<string, mixed>
     */
    public static function changeRole(int $actorUserId, int $targetUserId, string $newRoleName): array
    {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($targetUserId <= 0) {
            return self::failure('not_found');
        }

        $newRoleName = trim($newRoleName);

        return Database::transaction(static function () use (
            $actorUserId,
            $targetUserId,
            $newRoleName
        ): array {
            $auth = self::authorizeWrite($actorUserId, $targetUserId);
            if (!$auth['ok']) {
                return $auth;
            }

            $oldRole = (string) ($auth['target']['role_name'] ?? '');

            if ($oldRole === '') {
                return self::failure('forbidden');
            }

            if ($newRoleName === $oldRole) {
                return ['ok' => true, 'changed' => false];
            }

            if ($newRoleName === ''
                || !AdminPolicy::canAssignRole(
                    $auth['actor'],
                    $newRoleName,
                    $auth['permissions']
                )
            ) {
                return self::failure('invalid_role');
            }

            $role = Database::fetch(
                'SELECT id, name FROM nv_roles WHERE name = ?',
                [$newRoleName]
            );

            if ($role === null || (string) $role['name'] !== $newRoleName) {
                return self::failure('invalid_role');
            }

            $affected = Database::execute(
                'UPDATE nv_users
                 SET role_id = ?, session_version = session_version + 1
                 WHERE id = ?',
                [(int) $role['id'], $targetUserId]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Administrative role update changed an unexpected row count.');
            }

            PasswordReset::invalidateUnusedForUser($targetUserId);

            AdminAudit::record(
                $actorUserId,
                AdminAudit::USER_ROLE_UPDATE,
                $targetUserId,
                [
                    'old_role' => $oldRole,
                    'new_role' => (string) $role['name'],
                ]
            );

            return ['ok' => true, 'changed' => true];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function activate(int $actorUserId, int $targetUserId): array
    {
        return self::changeStatus($actorUserId, $targetUserId, self::STATUS_ACTIVE);
    }

    /**
     * @return array<string, mixed>
     */
    public static function suspend(int $actorUserId, int $targetUserId): array
    {
        return self::changeStatus($actorUserId, $targetUserId, self::STATUS_SUSPENDED);
    }

    /**
     * @return array<string, mixed>
     */
    private static function changeStatus(
        int $actorUserId,
        int $targetUserId,
        string $newStatus
    ): array {
        self::assertNoActiveTransaction();

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($targetUserId <= 0) {
            return self::failure('not_found');
        }

        return Database::transaction(static function () use (
            $actorUserId,
            $targetUserId,
            $newStatus
        ): array {
            $auth = self::authorizeWrite($actorUserId, $targetUserId);
            if (!$auth['ok']) {
                return $auth;
            }

            $oldStatus = (string) ($auth['target']['status'] ?? '');

            if (!in_array($oldStatus, self::STATUSES, true)) {
                return self::failure('invalid_state');
            }

            if ($oldStatus === $newStatus) {
                return ['ok' => true, 'changed' => false];
            }

            $affected = Database::execute(
                'UPDATE nv_users
                 SET status = ?, session_version = session_version + 1
                 WHERE id = ?',
                [$newStatus, $targetUserId]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Administrative status update changed an unexpected row count.');
            }

            PasswordReset::invalidateUnusedForUser($targetUserId);

            $action = $newStatus === self::STATUS_ACTIVE
                ? AdminAudit::USER_STATUS_ACTIVATE
                : AdminAudit::USER_STATUS_SUSPEND;

            AdminAudit::record(
                $actorUserId,
                $action,
                $targetUserId,
                [
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                ]
            );

            return ['ok' => true, 'changed' => true];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function authorizeRead(int $actorUserId): array
    {
        $auth = self::authorizeActor($actorUserId);
        if (!$auth['ok']) {
            return $auth;
        }

        if (!AdminPolicy::canViewUsers($auth['actor'], $auth['permissions'])) {
            return self::failure('forbidden');
        }

        return $auth;
    }

    /**
     * @return array<string, mixed>
     */
    private static function authorizeAssignable(int $actorUserId): array
    {
        $auth = self::authorizeActor($actorUserId);
        if (!$auth['ok']) {
            return $auth;
        }

        if (!AdminPolicy::canManageUsers($auth['actor'], $auth['permissions'])) {
            return self::failure('forbidden');
        }

        return $auth;
    }

    /**
     * Read-only actor authorization. Write paths use lockWriteContext instead.
     *
     * @return array<string, mixed>
     */
    private static function authorizeActor(int $actorUserId): array
    {
        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $actor = AdminPolicy::actor($actorUserId);
        if ($actor === null) {
            return self::failure('forbidden');
        }

        return [
            'ok'          => true,
            'actor'       => $actor,
            'permissions' => AdminPolicy::permissions($actor),
        ];
    }

    /**
     * Locked write authorization. Never consults the Auth permission cache.
     *
     * @return array<string, mixed>
     */
    private static function authorizeWrite(int $actorUserId, int $targetUserId): array
    {
        $context = AdminPolicy::lockWriteContext($actorUserId, [$targetUserId]);
        $actor   = $context['actor'];

        if ($actor === null) {
            return self::failure('forbidden');
        }

        if ($context['actor_role'] === null) {
            return self::failure('forbidden');
        }

        $target = $context['users'][$targetUserId] ?? null;
        if ($target === null) {
            return self::failure('not_found');
        }

        $sessionVersion = self::sessionVersion();

        if ($sessionVersion === null || $sessionVersion !== (int) $actor['session_version']) {
            return self::failure('stale_session');
        }

        if (!AdminPolicy::canManageTarget($actor, $target, $context['permissions'])) {
            return self::failure('forbidden');
        }

        return [
            'ok'          => true,
            'actor'       => $actor,
            'target'      => $target,
            'permissions' => $context['permissions'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function lockedProfile(int $targetUserId): ?array
    {
        return Database::fetch(
            'SELECT id, first_name, last_name, email, phone, bio
             FROM nv_users
             WHERE id = ?',
            [$targetUserId]
        );
    }

    /**
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private static function normalizeProfile(array $profile, array $current): array
    {
        $input = [];
        $fieldErrors = [
            'first_name' => 'name',
            'last_name'  => 'name',
            'phone'      => 'phone',
            'bio'        => 'bio',
        ];

        foreach (self::PROFILE_FIELDS as $field) {
            if (!array_key_exists($field, $profile)) {
                $input[$field] = (string) ($current[$field] ?? '');
                continue;
            }

            $value = $profile[$field];

            if ($value === null) {
                $value = '';
            }

            if (!is_scalar($value)) {
                return [
                    'ok'     => false,
                    'reason' => 'validation',
                    'errors' => [$field => $fieldErrors[$field]],
                ];
            }

            $input[$field] = (string) $value;
        }

        $values = [
            'first_name' => self::cleanName($input['first_name']),
            'last_name'  => self::cleanName($input['last_name']),
            'phone'      => trim($input['phone']),
            'bio'        => trim($input['bio']),
        ];

        $errors = Auth::profileErrors($values);
        if ($errors !== []) {
            return [
                'ok'     => false,
                'reason' => 'validation',
                'errors' => $errors,
            ];
        }

        $new = [
            'first_name' => $values['first_name'],
            'last_name'  => $values['last_name'],
            'phone'      => $values['phone'] === '' ? null : $values['phone'],
            'bio'        => $values['bio'] === '' ? null : $values['bio'],
        ];

        $changed = [];

        foreach (self::PROFILE_FIELDS as $field) {
            $oldValue = (string) ($current[$field] ?? '');
            $newValue = (string) ($new[$field] ?? '');

            if ($oldValue !== $newValue) {
                $changed[] = $field;
            }
        }

        return [
            'ok'     => true,
            'values' => $new,
            'fields' => $changed,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $actor
     * @param array<int, string> $permissions
     * @return array<string, mixed>
     */
    private static function publicUser(
        array $row,
        array $actor,
        array $permissions,
        bool $detail
    ): array {
        $user = [
            'id'            => (int) $row['id'],
            'first_name'    => (string) $row['first_name'],
            'last_name'     => (string) $row['last_name'],
            'email'         => (string) $row['email'],
            'status'        => (string) $row['status'],
            'role_id'       => (int) $row['role_id'],
            'role_name'     => (string) $row['role_name'],
            'role_label_ar' => (string) $row['label_ar'],
            'role_label_en' => (string) $row['label_en'],
            'last_login_at' => $row['last_login_at'] === null
                ? null
                : (string) $row['last_login_at'],
            'created_at'    => (string) $row['created_at'],
            'manageable'    => AdminPolicy::canManageTarget($actor, $row, $permissions),
        ];

        if ($detail) {
            $user['phone']      = $row['phone'] === null ? null : (string) $row['phone'];
            $user['bio']        = $row['bio'] === null ? null : (string) $row['bio'];
            $user['updated_at'] = (string) $row['updated_at'];
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function publicRole(array $row): array
    {
        return [
            'id'       => (int) $row['id'],
            'name'     => (string) $row['name'],
            'label_ar' => (string) $row['label_ar'],
            'label_en' => (string) $row['label_en'],
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{valid: bool, where: string, params: array<int, mixed>, page: int, per_page: int}
     */
    private static function normalizeFilters(array $filters): array
    {
        $page    = self::positiveInt($filters['page'] ?? null, 1);
        $perPage = min(
            self::MAX_PER_PAGE,
            self::positiveInt($filters['per_page'] ?? null, self::DEFAULT_PER_PAGE)
        );

        $valid  = true;
        $search = '';
        $role   = '';
        $status = '';

        if (array_key_exists('search', $filters)) {
            $value = $filters['search'];

            if ($value === null) {
                $value = '';
            }

            if (!is_scalar($value)) {
                $valid = false;
            } else {
                $search = mb_substr(trim((string) $value), 0, self::MAX_SEARCH_LENGTH);
            }
        }

        if (array_key_exists('role', $filters)) {
            $value = $filters['role'];

            if ($value === null) {
                $value = '';
            }

            if (!is_scalar($value)) {
                $valid = false;
            } else {
                $role = trim((string) $value);
                if (strlen($role) > 50) {
                    $valid = false;
                }
            }
        }

        if (array_key_exists('status', $filters)) {
            $value = $filters['status'];

            if ($value === null) {
                $value = '';
            }

            if (!is_scalar($value)) {
                $valid = false;
            } else {
                $status = trim((string) $value);
                if ($status !== '' && !in_array($status, self::STATUSES, true)) {
                    $valid = false;
                }
            }
        }

        if (!$valid) {
            return [
                'valid'    => false,
                'where'    => '',
                'params'   => [],
                'page'     => $page,
                'per_page' => $perPage,
            ];
        }

        $conditions = [];
        $params     = [];

        if ($search !== '') {
            $pattern = self::likePattern($search);
            $conditions[] = '(u.first_name LIKE ? ESCAPE \'!\'
                OR u.last_name LIKE ? ESCAPE \'!\'
                OR u.email LIKE ? ESCAPE \'!\'
                OR CONCAT_WS(\' \', u.first_name, u.last_name) LIKE ? ESCAPE \'!\')';
            $params[] = $pattern;
            $params[] = $pattern;
            $params[] = $pattern;
            $params[] = $pattern;
        }

        if ($role !== '') {
            $conditions[] = 'r.name = ?';
            $params[]     = $role;
        }

        if ($status !== '') {
            $conditions[] = 'u.status = ?';
            $params[]     = $status;
        }

        return [
            'valid'    => true,
            'where'    => $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions),
            'params'   => $params,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * Escape LIKE wildcards so user input is matched literally. The SQL clauses
     * above declare '!' as the escape character.
     */
    private static function likePattern(string $term): string
    {
        $escaped = str_replace(
            ['!', '\\', '%', '_'],
            ['!!', '!\\', '!%', '!_'],
            $term
        );

        return '%' . $escaped . '%';
    }

    /**
     * @param mixed $value
     */
    private static function positiveInt($value, int $default): int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : $default;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $number = (int) $value;

            return $number > 0 ? $number : $default;
        }

        return $default;
    }

    private static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    private static function sessionVersion(): ?int
    {
        if (!isset($_SESSION)
            || !is_array($_SESSION)
            || !array_key_exists('auth_session_version', $_SESSION)
        ) {
            return null;
        }

        $version = $_SESSION['auth_session_version'];

        if (!is_int($version) || $version <= 0) {
            return null;
        }

        return $version;
    }

    private static function assertNoActiveTransaction(): void
    {
        if (Database::connection()->inTransaction()) {
            throw new LogicException(
                'AdminUsers write methods must own their transaction.'
            );
        }
    }

    /**
     * @return array{ok: false, reason: string}
     */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
