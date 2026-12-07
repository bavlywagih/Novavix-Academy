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

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Router;
use App\Services\Auth;
use App\Services\LoginThrottle;
use App\Services\Mailer;
use App\Services\PasswordPolicy;
use App\Services\PasswordReset;
use App\Services\RateLimiter;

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
    DB::execute(
        "DELETE FROM nv_rate_limits
         WHERE identifier LIKE ? OR ip LIKE ? OR bucket LIKE 'qa.%'",
        [$prefix . '%', '203.0.113.%']
    );
}

/**
 * Throw from a function that received a password. With argument capture
 * enabled, the raw trace would contain this value.
 */
function qa_exception_with_password(string $password): void
{
    throw new RuntimeException('qa exception password probe');
}

/**
 * Throw from a function that received a reset token. With argument capture
 * enabled, the raw trace would contain this value.
 */
function qa_exception_with_token(string $token): void
{
    throw new RuntimeException('qa exception token probe');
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

    check('Unknown-email verification is timing-neutral', static function () use ($email) {
        $real = DB::scalar('SELECT password_hash FROM nv_users WHERE email = ?', [$email]);
        expect(is_string($real) && $real !== '', 'real password hash missing');

        $constant = new ReflectionClassConstant(Auth::class, 'DUMMY_HASH');
        $dummy    = (string) $constant->getValue();

        $realInfo  = password_get_info($real);
        $dummyInfo = password_get_info($dummy);

        expect(($realInfo['algoName'] ?? '') === 'argon2id', 'real hash is not argon2id');
        expect(($dummyInfo['algoName'] ?? '') === 'argon2id', 'dummy hash is not argon2id');
        expect($realInfo['options'] === $dummyInfo['options'], 'dummy hash options differ from real hashes');

        $median = static function (string $hash): float {
            $samples = [];

            for ($i = 0; $i < 7; $i++) {
                $start   = hrtime(true);
                password_verify('WrongPass123', $hash);
                $samples[] = (hrtime(true) - $start) / 1e6;
            }

            sort($samples);

            return $samples[3];
        };

        $realMs  = $median($real);
        $dummyMs = $median($dummy);
        expect($realMs >= 50.0 && $dummyMs >= 50.0, 'verification was too fast to compare');

        $ratio = $dummyMs / $realMs;
        expect(
            $ratio >= 0.5 && $ratio <= 2.0,
            sprintf('dummy/real timing ratio is exploitable: %.2fx', $ratio)
        );

        return sprintf('argon2id, real %.1fms, dummy %.1fms (%.2fx)', $realMs, $dummyMs, $ratio);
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

    check('Absolute timeout invalidates the session', static function () use ($email, $password) {
        $_SESSION = [];
        Auth::refresh();
        expect(Auth::attempt($email, $password)['ok'] === true, 're-login failed');

        $_SESSION['auth_started_at'] = time() - 721 * 60;
        $_SESSION['auth_last_seen']  = time();
        Auth::refresh();
        expect(Auth::check() === false, 'absolute-expired session was accepted');

        return 'absolute timeout enforced';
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

    check('Reset links keep the token out of the query string', static function () {
        $token = str_repeat('a', 64);
        $link  = PasswordReset::link($token);

        expect(strpos($link, '#token=' . $token) !== false, 'token is not in the fragment');
        expect(strpos($link, '?token=') === false, 'token is still in the query string');

        return 'fragment-only link';
    });

    check('Reset requests are throttled and reissue revokes old tokens', static function () use ($email) {
        $user = DB::fetch('SELECT id FROM nv_users WHERE email = ?', [$email]);
        expect($user !== null, 'test user missing');
        $id = (int) $user['id'];
        $ip = '203.0.113.89';

        RateLimiter::clear('reset_request', $email, $ip);

        $old = PasswordReset::createToken($id, 60, $ip);
        $baseline = (int) DB::scalar('SELECT COUNT(*) FROM nv_password_resets WHERE user_id = ?', [$id]);
        $max      = max(1, (int) Config::get('security.reset_request_max_attempts', 3));

        PasswordReset::request($email, $ip);
        expect(PasswordReset::findValid($old) === null, 'a new request did not revoke the old token');

        for ($i = 1; $i < $max; $i++) {
            PasswordReset::request($email, $ip);
        }

        $after = (int) DB::scalar('SELECT COUNT(*) FROM nv_password_resets WHERE user_id = ?', [$id]);
        expect($after === $baseline + $max, 'unexpected number of reset tokens was created');

        PasswordReset::request($email, $ip);
        $throttled = (int) DB::scalar('SELECT COUNT(*) FROM nv_password_resets WHERE user_id = ?', [$id]);
        expect($throttled === $after, 'a throttled request still created a token');

        RateLimiter::clear('reset_request', $email, $ip);

        return 'old token revoked; ' . $max . ' requests allowed, then suppressed';
    });

    check('Forgot password ignores inactive accounts without throwing or issuing tokens', static function () {
        $email = testEmail('inactive-reset');
        $ip    = '203.0.113.90';
        $role  = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', ['student']);

        expect($role > 0, 'student role missing');

        DB::execute(
            'INSERT INTO nv_users
                (role_id, first_name, last_name, email, password_hash, status)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $role,
                'Inactive',
                'Reset',
                $email,
                PasswordPolicy::hash('Secret12345'),
                'suspended',
            ]
        );

        $id = (int) DB::scalar('SELECT id FROM nv_users WHERE email = ?', [$email]);
        expect($id > 0, 'inactive fixture missing');

        RateLimiter::clear('reset_request', $email, $ip);
        PasswordReset::request($email, $ip);

        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_password_resets WHERE user_id = ?',
            [$id]
        );
        expect($count === 0, 'forgot password created a token for an inactive account');

        $threw = false;

        try {
            PasswordReset::createToken($id, 60, $ip);
        } catch (\UnexpectedValueException $exception) {
            $threw = true;
        }

        expect($threw, 'token creation accepted an inactive account');
        expect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_password_resets WHERE user_id = ?', [$id]) === 0,
            'rejected token creation left a token behind'
        );

        return 'generic no-op; no token';
    });

    check('Application and mail logs omit tokens and passwords', static function () {
        $secret = str_repeat('c', 64);
        $marker = 'qa.secret.probe.' . bin2hex(random_bytes(4));

        Logger::info('qa.secret_probe', [
            'marker'   => $marker,
            'token'    => $secret,
            'password' => 'PlainSecret123',
            'note'     => 'https://example.test/reset?token=' . $secret . '#token=' . $secret,
        ]);

        $appFile = NV_BASE_PATH . '/storage/logs/app-' . date('Y-m-d') . '.log';
        expect(is_file($appFile), 'application log missing');

        $probe = null;
        foreach (array_reverse(file($appFile, FILE_IGNORE_NEW_LINES) ?: []) as $line) {
            if (strpos($line, $marker) !== false) {
                $probe = $line;
                break;
            }
        }

        expect($probe !== null, 'log probe not found');
        expect(strpos($probe, $secret) === false, 'token leaked into the application log');
        expect(strpos($probe, 'PlainSecret123') === false, 'password leaked into the application log');
        expect(strpos($probe, '[redacted]') !== false, 'redaction marker missing');
        expect(strpos(Logger::redact('/reset-password?token=' . $secret), $secret) === false, 'URI redaction failed');

        $mailTo = 'qa.secret.' . substr((string) time(), -6) . '@novavix.test';
        Mailer::send($mailTo, 'QA secret probe', 'Reset link: https://example.test/reset#token=' . $secret);

        $mailFile = NV_BASE_PATH . '/storage/logs/mail-' . date('Y-m-d') . '.log';
        expect(is_file($mailFile), 'mail log missing');

        $mailRecord = null;
        foreach (array_reverse(file($mailFile, FILE_IGNORE_NEW_LINES) ?: []) as $line) {
            $record = json_decode($line, true);
            if (is_array($record) && ($record['to'] ?? '') === $mailTo) {
                $mailRecord = $line;
                break;
            }
        }

        expect($mailRecord !== null, 'mail metadata not logged');
        expect(strpos($mailRecord, $secret) === false, 'token leaked into the mail log');
        expect(!isset(json_decode($mailRecord, true)['body']), 'mail body was logged');

        return 'app context + URI + mail metadata redacted';
    });

    check('Exception logs omit password and reset-token arguments', static function () {
        $password = 'QaExcPass.' . bin2hex(random_bytes(8));
        $token    = bin2hex(random_bytes(32));
        $marker   = 'qa.exception.args.' . bin2hex(random_bytes(4));

        // Simulate the vulnerable server setting to prove Logger::exception()
        // is safe on its own, not merely because PHP omits arguments.
        $previousArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            try {
                qa_exception_with_password($password);
            } catch (Throwable $exception) {
                Logger::exception($exception, ['marker' => $marker]);
            }

            try {
                qa_exception_with_token($token);
            } catch (Throwable $exception) {
                Logger::exception($exception, ['marker' => $marker]);
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previousArgs === false ? '0' : (string) $previousArgs);
        }

        $appFile = NV_BASE_PATH . '/storage/logs/app-' . date('Y-m-d') . '.log';
        expect(is_file($appFile), 'application log missing');

        $records = [];
        foreach (array_reverse(file($appFile, FILE_IGNORE_NEW_LINES) ?: []) as $line) {
            $record = json_decode($line, true);
            if (is_array($record) && ($record['context']['marker'] ?? '') === $marker) {
                $records[] = $record;
            }
        }

        expect(count($records) === 2, 'expected two exception log records');

        $payload = (string) json_encode($records, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        expect(strpos($payload, $password) === false, 'password leaked into the exception log');
        expect(strpos($payload, substr($password, 0, 15)) === false, 'password prefix leaked into the exception log');
        expect(strpos($payload, $token) === false, 'reset token leaked into the exception log');
        expect(strpos($payload, substr($token, 0, 15)) === false, 'reset token prefix leaked into the exception log');
        expect(strpos($payload, '"args"') === false, 'trace arguments were retained');
        expect(strpos($payload, '"trace"') === false, 'raw trace string was retained');

        foreach ($records as $record) {
            $context = $record['context'] ?? [];

            expect(($context['type'] ?? '') === RuntimeException::class, 'exception class missing');
            expect(($context['file'] ?? '') !== '', 'exception file missing');
            expect((int) ($context['line'] ?? 0) > 0, 'exception line missing');
            expect(isset($context['frames']) && is_array($context['frames']) && $context['frames'] !== [], 'safe frames missing');

            foreach ($context['frames'] as $frame) {
                expect(is_array($frame), 'invalid trace frame');
                expect(!array_key_exists('args', $frame), 'trace frame contains arguments');
            }
        }

        return 'arguments dropped; class, file, line and frames kept';
    });

    check('Exception context is scrubbed without losing diagnostics', static function () {
        $password = 'QaCtxPass.' . bin2hex(random_bytes(8));
        $token    = bin2hex(random_bytes(32));
        $marker   = 'qa.exception.context.' . bin2hex(random_bytes(4));

        try {
            qa_exception_with_password($password);
        } catch (Throwable $exception) {
            Logger::exception($exception, [
                'marker'   => $marker,
                'password' => $password,
                'token'    => $token,
                'note'     => 'https://example.test/reset?token=' . $token . '#token=' . $token,
                'nested'   => ['secret' => $password],
                // Caller-supplied raw traces must not override safe frames.
                'trace'    => 'raw args ' . $password,
                'args'     => [$password],
                'frames'   => [['args' => [$password]]],
            ]);
        }

        $appFile = NV_BASE_PATH . '/storage/logs/app-' . date('Y-m-d') . '.log';
        expect(is_file($appFile), 'application log missing');

        $record = null;
        foreach (array_reverse(file($appFile, FILE_IGNORE_NEW_LINES) ?: []) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded) && ($decoded['context']['marker'] ?? '') === $marker) {
                $record = $decoded;
                break;
            }
        }

        expect($record !== null, 'exception context record not found');

        $payload = (string) json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        expect(strpos($payload, $password) === false, 'password leaked into exception context');
        expect(strpos($payload, substr($password, 0, 15)) === false, 'password prefix leaked into exception context');
        expect(strpos($payload, $token) === false, 'reset token leaked into exception context');
        expect(strpos($payload, substr($token, 0, 15)) === false, 'reset token prefix leaked into exception context');
        expect(strpos($payload, '[redacted]') !== false, 'redaction marker missing');
        expect(strpos($payload, '"trace"') === false, 'caller-supplied raw trace was retained');
        expect(strpos($payload, '"args"') === false, 'caller-supplied arguments were retained');

        $context = $record['context'] ?? [];
        expect(($context['type'] ?? '') === RuntimeException::class, 'exception class missing');
        expect(($context['file'] ?? '') !== '', 'exception file missing');
        expect((int) ($context['line'] ?? 0) > 0, 'exception line missing');
        expect(isset($context['frames']) && is_array($context['frames']), 'safe frames missing');

        return 'context redacted; class, file, line and frames kept';
    });

    check('Rate limiter blocks and expires', static function () {
        $bucket     = 'qa.rate';
        $identifier = testEmail('limiter');
        $ip         = '203.0.113.88';

        RateLimiter::clear($bucket, $identifier, $ip);

        expect(RateLimiter::hit($bucket, $identifier, $ip, 2, 3, 1) === true, 'first hit blocked');
        expect(RateLimiter::hit($bucket, $identifier, $ip, 2, 3, 1) === true, 'second hit blocked');
        expect(RateLimiter::hit($bucket, $identifier, $ip, 2, 3, 1) === false, 'ceiling not enforced');

        DB::execute(
            'UPDATE nv_rate_limits SET created_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE)
             WHERE bucket = ? AND identifier = ?',
            [$bucket, $identifier]
        );

        expect(RateLimiter::hit($bucket, $identifier, $ip, 2, 3, 1) === true, 'limiter did not expire');

        RateLimiter::clear($bucket, $identifier, $ip);

        return '2 hits allowed, third blocked, expiry restores access';
    });

    check('Forwarded headers are trusted only from configured proxies', static function () {
        $originalConfig = Config::all();
        $originalServer = $_SERVER;

        try {
            Config::load(array_replace_recursive($originalConfig, [
                'security' => ['trusted_proxies' => []],
            ]));

            $_SERVER['REMOTE_ADDR']           = '198.51.100.10';
            $_SERVER['HTTP_X_FORWARDED_FOR']  = '203.0.113.5';
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            $_SERVER['HTTPS']                 = 'off';
            $_SERVER['SERVER_PORT']           = '80';

            expect(Request::ip() === '198.51.100.10', 'untrusted X-Forwarded-For was honoured');
            expect(Request::isHttps() === false, 'untrusted X-Forwarded-Proto was honoured');

            Config::load(array_replace_recursive($originalConfig, [
                'security' => ['trusted_proxies' => ['10.0.0.1']],
            ]));

            $_SERVER['REMOTE_ADDR']          = '10.0.0.1';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.5, 10.0.0.1';

            expect(Request::ip() === '203.0.113.5', 'trusted proxy chain was not resolved');
            expect(Request::isHttps() === true, 'trusted X-Forwarded-Proto was ignored');
        } finally {
            Config::load($originalConfig);
            $_SERVER = $originalServer;
        }

        return 'untrusted headers ignored; trusted chain resolved';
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

        DB::execute('DELETE FROM nv_password_resets WHERE user_id = ?', [$id]);
        $tokens = [];

        for ($i = 0; $i < 2; $i++) {
            $token = bin2hex(random_bytes(32));
            DB::execute(
                'INSERT INTO nv_password_resets (user_id, token_hash, expires_at, ip)
                 VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 60 MINUTE), ?)',
                [$id, hash('sha256', $token), '127.0.0.1']
            );
            $tokens[] = $token;
        }

        $wrong = Auth::changePassword($id, 'NotTheCurrent123', 'FreshPass12345', 'FreshPass12345');
        expect(($wrong['ok'] ?? true) === false, 'wrong current password was accepted');
        expect(($wrong['errors']['current_password'] ?? '') === 'current_password', 'missing current-password error');
        foreach ($tokens as $token) {
            expect(PasswordReset::findValid($token) !== null, 'wrong current password revoked a token');
        }

        $same = Auth::changePassword($id, 'ThirdPass12345', 'ThirdPass12345', 'ThirdPass12345');
        expect(($same['ok'] ?? true) === false, 'same password was accepted');
        expect(($same['errors']['new_password'] ?? '') === 'password_same', 'missing same-password error');
        foreach ($tokens as $token) {
            expect(PasswordReset::findValid($token) !== null, 'same password revoked a token');
        }

        $ok = Auth::changePassword($id, 'ThirdPass12345', 'FinalPass12345', 'FinalPass12345');
        expect(($ok['ok'] ?? false) === true, 'valid password change failed');

        $after = DB::fetch('SELECT session_version, password_hash FROM nv_users WHERE id = ?', [$id]);
        expect((int) $after['session_version'] === (int) $user['session_version'] + 1, 'session_version was not bumped');
        expect(password_verify('FinalPass12345', (string) $after['password_hash']), 'new password does not verify');
        foreach ($tokens as $token) {
            expect(PasswordReset::findValid($token) === null, 'successful password change kept a token valid');
        }

        $_SESSION = [];
        Auth::refresh();
        expect(Auth::attempt($email, 'ThirdPass12345')['ok'] === false, 'old password still logs in');
        expect(Auth::attempt($email, 'FinalPass12345')['ok'] === true, 'new password does not log in');

        return 'current required + version bump + 2 tokens revoked';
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
