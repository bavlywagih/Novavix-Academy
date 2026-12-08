<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Request;
use LogicException;
use PDOException;
use RuntimeException;

/**
 * Authentication, session identity and RBAC checks.
 *
 * The authenticated user is cached per request. Every permission check reads
 * the database-backed role_permissions graph; the UI only mirrors the result.
 */
final class Auth
{
    /**
     * Valid Argon2id hash used to keep failed logins timing-neutral.
     *
     * It was generated once with the same password_hash() options as
     * PasswordPolicy::hash() (memory_cost 65536, time_cost 4, threads 1).
     * Never replace this with a cheaper algorithm: unknown-email attempts must
     * pay the same verification cost as real accounts.
     */
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$bVJXUGF5Q0dBSnBVbVpiVQ$Jna+DOmnlUOEmMO0XGmUmH4LGK1/EzjyyXOOPr2f/lI';

    /** @var array<string, mixed>|null */
    private static ?array $user = null;

    private static bool $resolved = false;

    /** @var array<int, string> */
    private static array $permissions = [];

    /**
     * @return array<string, mixed>|null
     */
    public static function user(): ?array
    {
        if (self::$resolved) {
            return self::$user;
        }

        self::$resolved = true;

        $id = (int) ($_SESSION['auth_user_id'] ?? 0);
        if ($id <= 0) {
            return null;
        }

        $row = Database::fetch(
            'SELECT u.*, r.name AS role_name, r.label_ar AS role_label_ar, r.label_en AS role_label_en
             FROM nv_users u
             JOIN nv_roles r ON r.id = u.role_id
             WHERE u.id = ?',
            [$id]
        );

        if ($row === null || (string) ($row['status'] ?? '') !== 'active') {
            self::logout();

            return null;
        }

        if ((int) ($_SESSION['auth_session_version'] ?? 0) !== (int) ($row['session_version'] ?? 0)) {
            self::logout();

            return null;
        }

        $now       = time();
        $lastSeen  = (int) ($_SESSION['auth_last_seen'] ?? 0);
        $startedAt = (int) ($_SESSION['auth_started_at'] ?? 0);
        $idle      = (int) Config::get('security.session_idle_minutes', 120);
        $absolute  = (int) Config::get('security.session_absolute_minutes', 720);

        if ($lastSeen <= 0 || $startedAt <= 0) {
            self::logout();

            return null;
        }

        if (($idle > 0 && $now - $lastSeen > $idle * 60)
            || ($absolute > 0 && $now - $startedAt > $absolute * 60)
        ) {
            Logger::info('auth.session_expired', ['user_id' => $id]);
            self::logout();

            return null;
        }

        $_SESSION['auth_last_seen'] = $now;

        unset($row['password_hash']);
        self::$user = $row;

        return self::$user;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function id(): ?int
    {
        $user = self::user();

        return $user === null ? null : (int) $user['id'];
    }

    /**
     * @return array{name: string, label_ar: string, label_en: string}|null
     */
    public static function role(): ?array
    {
        $user = self::user();
        if ($user === null) {
            return null;
        }

        return [
            'name'     => (string) $user['role_name'],
            'label_ar' => (string) $user['role_label_ar'],
            'label_en' => (string) $user['role_label_en'],
        ];
    }

    public static function currentRoleName(): ?string
    {
        $role = self::role();

        return $role['name'] ?? null;
    }

    /**
     * Where a signed-in account belongs after authentication. Students land
     * on their learning dashboard; everyone else keeps the account page.
     */
    public static function homeUrl(?string $locale = null): string
    {
        return self::hasRole('student') ? url('student', $locale) : url('account', $locale);
    }

    /**
     * @param string|array<int, string> $roles
     */
    public static function hasRole($roles): bool
    {
        $current = self::currentRoleName();
        if ($current === null) {
            return false;
        }

        return is_array($roles) ? in_array($current, $roles, true) : $current === $roles;
    }

    /**
     * @return array<int, string>
     */
    public static function permissions(): array
    {
        $user = self::user();
        if ($user === null) {
            return [];
        }

        if (self::$permissions !== []) {
            return self::$permissions;
        }

        $rows = Database::fetchAll(
            'SELECT p.name
             FROM nv_role_permissions rp
             JOIN nv_permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = ?
             ORDER BY p.name',
            [(int) $user['role_id']]
        );

        return self::$permissions = array_map(
            static fn (array $row): string => (string) $row['name'],
            $rows
        );
    }

    public static function can(string $permission): bool
    {
        if (!self::check()) {
            return false;
        }

        if (self::currentRoleName() === 'super_admin') {
            return true;
        }

        return in_array($permission, self::permissions(), true);
    }

    /**
     * @return array{ok: bool, reason?: string, user?: array<string, mixed>}
     */
    public static function attempt(string $email, string $password): array
    {
        $email = self::normalizeEmail($email);
        $ip    = Request::ip();

        if ($email === '' || $password === '') {
            return ['ok' => false, 'reason' => 'invalid'];
        }

        if (LoginThrottle::tooMany($email, $ip)) {
            return ['ok' => false, 'reason' => 'rate_limited'];
        }

        $row = Database::fetch(
            'SELECT u.*, r.name AS role_name, r.label_ar AS role_label_ar, r.label_en AS role_label_en
             FROM nv_users u
             JOIN nv_roles r ON r.id = u.role_id
             WHERE u.email = ?',
            [$email]
        );

        $hash  = $row !== null ? (string) $row['password_hash'] : self::DUMMY_HASH;
        $valid = password_verify($password, $hash);

        if ($row === null || !$valid) {
            LoginThrottle::record($email, $ip, false);
            Logger::warning('auth.login_failed', ['ip' => $ip]);

            return ['ok' => false, 'reason' => 'invalid'];
        }

        if ((string) $row['status'] !== 'active') {
            LoginThrottle::record($email, $ip, false);
            Logger::warning('auth.login_suspended', ['user_id' => (int) $row['id'], 'ip' => $ip]);

            return ['ok' => false, 'reason' => 'suspended'];
        }

        if (PasswordPolicy::needsRehash($hash)) {
            // Only replace the exact hash that was verified. A concurrent reset
            // or password change must never be overwritten by a stale rehash.
            Database::execute(
                'UPDATE nv_users
                 SET password_hash = ?
                 WHERE id = ? AND password_hash = ?',
                [PasswordPolicy::hash($password), (int) $row['id'], $hash]
            );
        }

        LoginThrottle::record($email, $ip, true);
        LoginThrottle::clearFailures($email, $ip);

        self::establishSession($row);
        Database::execute('UPDATE nv_users SET last_login_at = NOW() WHERE id = ?', [(int) $row['id']]);
        Logger::info('auth.login', ['user_id' => (int) $row['id'], 'ip' => $ip]);

        self::refresh();

        return ['ok' => true];
    }

    public static function loginById(int $userId): bool
    {
        $row = Database::fetch(
            'SELECT u.*, r.name AS role_name, r.label_ar AS role_label_ar, r.label_en AS role_label_en
             FROM nv_users u
             JOIN nv_roles r ON r.id = u.role_id
             WHERE u.id = ? AND u.status = ?',
            [$userId, 'active']
        );

        if ($row === null) {
            return false;
        }

        self::establishSession($row);
        Database::execute('UPDATE nv_users SET last_login_at = NOW() WHERE id = ?', [$userId]);
        self::refresh();

        return true;
    }

    public static function logout(): void
    {
        self::$user        = null;
        self::$resolved    = true;
        self::$permissions = [];

        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        Csrf::regenerate();
    }

    public static function refresh(): void
    {
        self::$user        = null;
        self::$resolved    = false;
        self::$permissions = [];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{ok: bool, id?: int, errors?: array<string, string>}
     */
    public static function register(array $data): array
    {
        return self::createUser($data, 'student');
    }

    /**
     * Create an account with an explicit system role. Controllers must only
     * call this with 'student'; privileged accounts are created from the CLI.
     *
     * @param array<string, mixed> $data
     * @return array{ok: bool, id?: int, errors?: array<string, string>}
     */
    public static function createUser(array $data, string $roleName): array
    {
        $errors = self::validateProfile($data);

        $password = (string) ($data['password'] ?? '');
        $confirm  = (string) ($data['password_confirmation'] ?? '');
        if ($confirm !== '' && $password !== $confirm) {
            $errors['password_confirmation'] = 'password_confirmation';
        }

        $email = self::normalizeEmail((string) ($data['email'] ?? ''));
        if ($email !== '' && self::emailExists($email)) {
            $errors['email'] = 'email_taken';
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        $role = Database::fetch('SELECT id, name FROM nv_roles WHERE name = ?', [$roleName]);
        if ($role === null) {
            return ['ok' => false, 'errors' => ['form' => 'generic']];
        }

        $first = self::cleanName((string) $data['first_name']);
        $last  = self::cleanName((string) $data['last_name']);
        $phone = trim((string) ($data['phone'] ?? ''));
        $bio   = trim((string) ($data['bio'] ?? ''));

        try {
            Database::execute(
                'INSERT INTO nv_users
                    (role_id, first_name, last_name, email, password_hash, phone, bio, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    (int) $role['id'],
                    $first,
                    $last,
                    $email,
                    PasswordPolicy::hash($password),
                    $phone === '' ? null : $phone,
                    $bio === '' ? null : $bio,
                    'active',
                ]
            );
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                return ['ok' => false, 'errors' => ['email' => 'email_taken']];
            }

            throw $exception;
        }

        $id = Database::lastInsertId();
        Logger::info('auth.registered', ['user_id' => $id, 'role' => $roleName]);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * @return array{ok: bool, errors?: array<string, string>}
     */
    public static function changePassword(int $userId, string $current, string $new, string $confirm): array
    {
        if (Database::connection()->inTransaction()) {
            throw new LogicException(
                'Auth::changePassword() must not be called inside an active transaction.'
            );
        }

        $row = Database::fetch('SELECT password_hash FROM nv_users WHERE id = ?', [$userId]);
        if ($row === null || !password_verify($current, (string) $row['password_hash'])) {
            return ['ok' => false, 'errors' => ['current_password' => 'current_password']];
        }

        if ($new !== $confirm) {
            return ['ok' => false, 'errors' => ['password_confirmation' => 'password_confirmation']];
        }

        if (($error = PasswordPolicy::error($new)) !== null) {
            return ['ok' => false, 'errors' => ['new_password' => $error]];
        }

        if (password_verify($new, (string) $row['password_hash'])) {
            return ['ok' => false, 'errors' => ['new_password' => 'password_same']];
        }

        $result = Database::transaction(static function () use (
            $userId,
            $current,
            $new
        ): array {
            // Re-read under the user lock: the pre-check above may have raced
            // with a reset or another password change. The locked hash is the
            // only acceptable authority for the current-password check.
            $locked = Database::fetch(
                'SELECT id, password_hash, session_version
                 FROM nv_users
                 WHERE id = ?
                 FOR UPDATE',
                [$userId]
            );

            if ($locked === null || !password_verify($current, (string) $locked['password_hash'])) {
                return ['ok' => false, 'errors' => ['current_password' => 'current_password']];
            }

            if (password_verify($new, (string) $locked['password_hash'])) {
                return ['ok' => false, 'errors' => ['new_password' => 'password_same']];
            }

            $affected = Database::execute(
                'UPDATE nv_users
                 SET password_hash = ?, session_version = session_version + 1
                 WHERE id = ?',
                [PasswordPolicy::hash($new), $userId]
            );

            if ($affected !== 1) {
                throw new RuntimeException('Password change updated an unexpected row count.');
            }

            PasswordReset::invalidateUnusedForUser($userId);

            return [
                'ok'              => true,
                'session_version' => (int) $locked['session_version'] + 1,
            ];
        });

        if (($result['ok'] ?? false) !== true) {
            return $result;
        }

        // Session and CSRF state are only advanced after a successful commit.
        $_SESSION['auth_session_version'] = (int) $result['session_version'];
        Csrf::regenerate();

        Logger::info('auth.password_changed', ['user_id' => $userId]);
        self::refresh();

        return ['ok' => true];
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    private static function emailExists(string $email, ?int $exceptId = null): bool
    {
        $sql    = 'SELECT id FROM nv_users WHERE email = ?';
        $params = [$email];

        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }

        return Database::fetch($sql, $params) !== null;
    }

    /**
     * Basic profile fields shared by registration and account editing.
     *
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    public static function profileErrors(array $data): array
    {
        $errors = [];

        if (!self::validName(self::cleanName((string) ($data['first_name'] ?? '')))) {
            $errors['first_name'] = 'name';
        }
        if (!self::validName(self::cleanName((string) ($data['last_name'] ?? '')))) {
            $errors['last_name'] = 'name';
        }

        $phone = trim((string) ($data['phone'] ?? ''));
        if ($phone !== '' && preg_match('/^[0-9+()\-\s]{5,30}$/', $phone) !== 1) {
            $errors['phone'] = 'phone';
        }

        if (mb_strlen(trim((string) ($data['bio'] ?? ''))) > 500) {
            $errors['bio'] = 'bio';
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    private static function validateProfile(array $data): array
    {
        $errors = self::profileErrors($data);

        $email = self::normalizeEmail((string) ($data['email'] ?? ''));
        if ($email === '' || mb_strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'email';
        }

        if (($error = PasswordPolicy::error((string) ($data['password'] ?? ''))) !== null) {
            $errors['password'] = $error;
        }

        return $errors;
    }

    private static function validName(string $name): bool
    {
        $length = mb_strlen($name);

        return $length >= 2 && $length <= 60
            && preg_match('/^[\p{L}\p{M}][\p{L}\p{M}\s\'’.-]*$/u', $name) === 1;
    }

    private static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function establishSession(array $row): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $_SESSION['auth_user_id']         = (int) $row['id'];
        $_SESSION['auth_session_version'] = (int) $row['session_version'];
        $_SESSION['auth_started_at']      = time();
        $_SESSION['auth_last_seen']       = time();

        Csrf::regenerate();
    }
}
