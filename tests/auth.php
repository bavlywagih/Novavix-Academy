<?php

declare(strict_types=1);

/**
 * Phase 1 — authentication, authorization and password recovery tests.
 * Run: php tests/auth.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database as DB;
use App\Core\Router;
use App\Services\Auth;
use App\Services\LoginThrottle;
use App\Services\PasswordReset;

$results = [];

function check(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function expect($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function testEmail(string $suffix): string
{
    return 'phase1.qa.' . $suffix . '.' . substr((string) time(), -6) . '@novavix.test';
}

function cleanup(string $prefix = 'phase1.qa.'): void
{
    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', [$prefix . '%']);
    DB::execute('DELETE FROM nv_login_attempts WHERE email LIKE ?', [$prefix . '%']);
}

$email       = testEmail('main');
$password    = 'Secret12345';
$newPassword = 'Changed98765';

cleanup();

try {
    check('RBAC graph is seeded', static function () {
        expect((int) DB::scalar('SELECT COUNT(*) FROM nv_roles') === 4, 'expected 4 roles');
        expect((int) DB::scalar('SELECT COUNT(*) FROM nv_permissions') === 11, 'expected 11 permissions');

        $super = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_role_permissions rp JOIN nv_roles r ON r.id = rp.role_id WHERE r.name = 'super_admin'"
        );
        expect($super === 11, 'super_admin should hold all permissions');

        $adminRoleManage = DB::scalar(
            "SELECT COUNT(*) FROM nv_role_permissions rp
             JOIN nv_roles r ON r.id = rp.role_id
             JOIN nv_permissions p ON p.id = rp.permission_id
             WHERE r.name = 'admin' AND p.name = 'roles.manage'"
        );
        expect((int) $adminRoleManage === 0, 'admin must not manage roles');

        return '4 roles / 11 permissions';
    });

    check('Registration validates input', static function () use ($email) {
        $bad = Auth::createUser([
            'first_name'            => 'A',
            'last_name'             => 'B',
            'email'                 => 'not-an-email',
            'password'              => 'short',
            'password_confirmation' => 'different',
        ], 'student');

        expect(($bad['ok'] ?? true) === false, 'invalid data was accepted');
        expect(isset($bad['errors']['email'], $bad['errors']['password']), 'email/password errors missing');
        expect(isset($bad['errors']['password_confirmation']), 'mismatch error missing');

        return 'invalid email, weak password and mismatch rejected';
    });

    check('Registration creates a student with a hashed password', static function () use ($email, $password) {
        $result = Auth::register([
            'first_name'            => 'QA',
            'last_name'             => 'Student',
            'email'                 => $email,
            'password'              => $password,
            'password_confirmation' => $password,
        ]);

        expect(($result['ok'] ?? false) === true, 'registration failed');

        $row = DB::fetch(
            'SELECT u.email, u.password_hash, r.name AS role FROM nv_users u JOIN nv_roles r ON r.id = u.role_id WHERE u.id = ?',
            [(int) $result['id']]
        );

        expect($row !== null, 'user row missing');
        expect($row['role'] === 'student', 'new user is not a student');
        expect($row['password_hash'] !== $password, 'password stored in plaintext');
        expect(password_verify($password, (string) $row['password_hash']), 'hash does not verify');
        expect(strpos((string) $row['password_hash'], '$argon2id$') === 0, 'hash is not argon2id');

        return 'argon2id hash, student role';
    });

    check('Duplicate email is rejected', static function () use ($email, $password) {
        $result = Auth::register([
            'first_name'            => 'QA',
            'last_name'             => 'Duplicate',
            'email'                 => mb_strtoupper($email),
            'password'              => $password,
            'password_confirmation' => $password,
        ]);

        expect(($result['ok'] ?? true) === false, 'duplicate email was accepted');
        expect(($result['errors']['email'] ?? '') === 'email_taken', 'missing email_taken error');

        return 'case-insensitive duplicate blocked';
    });

    check('Wrong and unknown logins fail generically', static function () use ($email) {
        $_SESSION = [];
        Auth::refresh();
        $wrong = Auth::attempt($email, 'WrongPass123');
        expect($wrong['ok'] === false && $wrong['reason'] === 'invalid', 'wrong password not rejected');

        $unknown = Auth::attempt(testEmail('unknown'), 'Whatever123');
        expect($unknown['ok'] === false && $unknown['reason'] === 'invalid', 'unknown email not rejected');
        expect($wrong['reason'] === $unknown['reason'], 'responses differ between known and unknown accounts');

        return 'identical invalid reason';
    });

    check('Correct login establishes a session', static function () use ($email, $password) {
        $_SESSION = [];
        Auth::refresh();
        $result = Auth::attempt(mb_strtoupper($email), $password);
        expect($result['ok'] === true, 'valid login failed');
        expect(Auth::check(), 'Auth::check false after login');
        expect((int) ($_SESSION['auth_user_id'] ?? 0) > 0, 'session user id missing');
        expect(isset($_SESSION['auth_started_at'], $_SESSION['auth_last_seen']), 'session timestamps missing');
        expect(Auth::currentRoleName() === 'student', 'role mismatch');

        return 'session + student role';
    });

    check('Session version mismatch invalidates the session', static function () use ($email) {
        DB::execute('UPDATE nv_users SET session_version = session_version + 1 WHERE email = ?', [$email]);
        Auth::refresh();
        expect(Auth::check() === false, 'stale session version was accepted');

        return 'session_version enforced';
    });

    check('Idle timeout invalidates the session', static function () use ($email, $password) {
        $_SESSION = [];
        Auth::refresh();
        expect(Auth::attempt($email, $password)['ok'] === true, 're-login failed');
        $_SESSION['auth_last_seen'] = time() - 121 * 60;
        Auth::refresh();
        expect(Auth::check() === false, 'idle session was accepted');

        return 'idle timeout enforced';
    });

    check('Role permissions are enforced server-side', static function () {
        $cases = [
            'instructor' => ['courses.manage' => true, 'roles.manage' => false, 'admin.access' => false],
            'admin'      => ['admin.access' => true, 'roles.manage' => false, 'users.manage' => true],
            'super_admin' => ['roles.manage' => true, 'settings.manage' => true],
        ];

        foreach ($cases as $role => $permissions) {
            $created = Auth::createUser([
                'first_name'            => 'QA',
                'last_name'             => ucfirst(str_replace('_', '', $role)),
                'email'                 => testEmail('rbac.' . $role),
                'password'              => 'RoleCheck123',
                'password_confirmation' => 'RoleCheck123',
            ], $role);

            expect(($created['ok'] ?? false) === true, 'could not create ' . $role);
            $_SESSION = [];
            Auth::refresh();
            expect(Auth::loginById((int) $created['id']), 'could not log in as ' . $role);
            expect(Auth::hasRole($role), 'role name mismatch for ' . $role);

            foreach ($permissions as $permission => $expected) {
                expect(Auth::can($permission) === $expected, $role . ' permission ' . $permission . ' mismatch');
            }
        }

        Auth::logout();

        return 'instructor/admin/super_admin matrices';
    });

    check('Password reset: request, one-time use and expiry', static function () use ($email, $password, $newPassword) {
        $user = DB::fetch('SELECT id FROM nv_users WHERE email = ?', [$email]);
        expect($user !== null, 'test user missing');

        $token = PasswordReset::createToken((int) $user['id'], 60, '127.0.0.1');
        expect(preg_match('/^[a-f0-9]{64}$/', $token) === 1, 'token format wrong');
        expect(DB::fetch('SELECT id FROM nv_password_resets WHERE token_hash = ?', [$token]) === null, 'raw token was stored');
        expect(PasswordReset::findValid($token) !== null, 'valid token not found');

        $bad = PasswordReset::reset($token, 'Short', 'Short');
        expect(($bad['ok'] ?? true) === false, 'weak reset password accepted');

        $done = PasswordReset::reset($token, $newPassword, $newPassword);
        expect(($done['ok'] ?? false) === true, 'password reset failed');

        $row = DB::fetch('SELECT password_hash FROM nv_users WHERE id = ?', [(int) $user['id']]);
        expect(password_verify($newPassword, (string) $row['password_hash']), 'new password does not verify');
        expect(!password_verify($password, (string) $row['password_hash']), 'old password still valid');
        expect(PasswordReset::findValid($token) === null, 'used token still valid');

        $reuse = PasswordReset::reset($token, 'Another12345', 'Another12345');
        expect(($reuse['ok'] ?? true) === false, 'token was reusable');

        $expired = PasswordReset::createToken((int) $user['id'], -1, '127.0.0.1');
        expect(PasswordReset::findValid($expired) === null, 'expired token accepted');

        return 'hashed, single-use, expiring token';
    });

    check('Reset invalidates existing sessions', static function () use ($email, $newPassword) {
        $_SESSION = [];
        Auth::refresh();
        expect(Auth::attempt($email, $newPassword)['ok'] === true, 'login with reset password failed');

        $user = DB::fetch('SELECT id FROM nv_users WHERE email = ?', [$email]);
        $victim = PasswordReset::createToken((int) $user['id'], 60, '127.0.0.1');
        $fresh  = PasswordReset::createToken((int) $user['id'], 60, '127.0.0.1');
        PasswordReset::reset($fresh, 'ThirdPass12345', 'ThirdPass12345');

        Auth::refresh();
        expect(Auth::check() === false, 'old session survived a password reset');
        expect(PasswordReset::findValid($victim) === null, 'older token survived a newer request');

        return 'session_version bumped + older tokens revoked';
    });

    check('Changing a password requires the current one', static function () use ($email) {
        $user = DB::fetch('SELECT id, session_version FROM nv_users WHERE email = ?', [$email]);
        expect($user !== null, 'test user missing');
        $id = (int) $user['id'];

        $wrong = Auth::changePassword($id, 'NotTheCurrent123', 'FreshPass12345', 'FreshPass12345');
        expect(($wrong['ok'] ?? true) === false, 'wrong current password was accepted');
        expect(($wrong['errors']['current_password'] ?? '') === 'current_password', 'missing current-password error');

        $same = Auth::changePassword($id, 'ThirdPass12345', 'ThirdPass12345', 'ThirdPass12345');
        expect(($same['ok'] ?? true) === false, 'same password was accepted');
        expect(($same['errors']['new_password'] ?? '') === 'password_same', 'missing same-password error');

        $ok = Auth::changePassword($id, 'ThirdPass12345', 'FinalPass12345', 'FinalPass12345');
        expect(($ok['ok'] ?? false) === true, 'valid password change failed');

        $after = DB::fetch('SELECT session_version, password_hash FROM nv_users WHERE id = ?', [$id]);
        expect((int) $after['session_version'] === (int) $user['session_version'] + 1, 'session_version was not bumped');
        expect(password_verify('FinalPass12345', (string) $after['password_hash']), 'new password does not verify');

        $_SESSION = [];
        Auth::refresh();
        expect(Auth::attempt($email, 'ThirdPass12345')['ok'] === false, 'old password still logs in');
        expect(Auth::attempt($email, 'FinalPass12345')['ok'] === true, 'new password does not log in');

        return 'current required + version bump';
    });

    check('Login throttling blocks repeated failures', static function () {
        $throttleEmail = testEmail('throttle');
        $ip            = '203.0.113.77';

        for ($i = 0; $i < 5; $i++) {
            LoginThrottle::record($throttleEmail, $ip, false);
        }

        expect(LoginThrottle::tooMany($throttleEmail, $ip), 'sixth attempt was not blocked');

        LoginThrottle::clearFailures($throttleEmail, $ip);
        expect(!LoginThrottle::tooMany($throttleEmail, $ip), 'successful login did not clear failures');

        DB::execute('DELETE FROM nv_login_attempts WHERE email = ?', [$throttleEmail]);

        return 'email+IP ceiling + clearance';
    });

    check('Router runs middleware outside-in', static function () {
        $order = [];
        $router = new Router();
        $router->get('/probe', static function () use (&$order) {
            $order[] = 'handler';
            return 'ok';
        }, [
            static function (array $params, callable $next) use (&$order) {
                $order[] = 'first';
                return $next();
            },
            static function (array $params, callable $next) use (&$order) {
                $order[] = 'second';
                return $next();
            },
        ]);

        $result = $router->dispatch('GET', '/probe');
        expect($result === 'ok', 'handler did not run');
        expect($order === ['first', 'second', 'handler'], 'unexpected order: ' . implode(',', $order));

        return implode(' > ', $order);
    });
} finally {
    Auth::logout();
    cleanup();
}

$passed = 0;
foreach ($results as $row) {
    echo ($row['ok'] ? '  [ok]   ' : '  [FAIL] ') . $row['name'];
    echo $row['detail'] !== '' ? ' — ' . $row['detail'] : '';
    echo PHP_EOL;
    $passed += $row['ok'] ? 1 : 0;
}

echo PHP_EOL . $passed . '/' . count($results) . " checks passed.\n";
exit($passed === count($results) ? 0 : 1);
