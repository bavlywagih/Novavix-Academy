<?php

declare(strict_types=1);

/**
 * Phase 1 — end-to-end HTTP flows through the real front controller.
 * Run: php tests/http-auth.php
 *
 * Requires the app to be reachable at config('app.url') and the auth tables
 * to exist (php bin/migrate.php).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$base = rtrim((string) Config::get('app.url', ''), '/');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];
$jar     = NV_BASE_PATH . '/storage/temp/http-auth-cookies.txt';
$prefix  = 'phase1.http.';
$email   = $prefix . substr((string) time(), -7) . '@novavix.test';
$pass    = 'HttpPass123';
$newPass = 'HttpReset98765';

function check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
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

/**
 * @param array<string, string>|null $data
 * @return array{status: int, body: string, headers: array<string, string>}
 */
function http(string $base, string $jar, string $method, string $path, ?array $data = null): array
{
    $ch      = curl_init($base . $path);
    $headers = [];

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $name  = strtolower(trim($parts[0]));
                $value = trim($parts[1]);

                // Multiple Set-Cookie headers must not overwrite each other.
                $headers[$name] = $name === 'set-cookie' && isset($headers[$name])
                    ? $headers[$name] . ' | ' . $value
                    : $value;
            }

            return strlen($line);
        },
        CURLOPT_HTTPHEADER     => ['Accept: text/html'],
    ]);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query((array) $data));
    }

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $headers];
}

function token(string $body): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) !== 1) {
        throw new RuntimeException('CSRF token not found in page');
    }

    return $match[1];
}

function cleanupHttp(string $prefix): void
{
    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', [$prefix . '%']);
    DB::execute('DELETE FROM nv_login_attempts WHERE email LIKE ?', [$prefix . '%']);
}

cleanupHttp($prefix);
@unlink($jar);

try {
    check('Guest sees the login page in Arabic with CSRF', static function () use ($base, $jar) {
        $page = http($base, $jar, 'GET', '/ar/login');
        expect($page['status'] === 200, 'status ' . $page['status']);
        expect(strpos($page['body'], 'dir="rtl"') !== false && strpos($page['body'], 'lang="ar"') !== false, 'RTL markup missing');
        expect(strpos($page['body'], 'name="_token"') !== false, 'CSRF field missing');

        return '200 + rtl';
    });

    check('CSRF-less POST is rejected with 419', static function () use ($base, $jar) {
        $page = http($base, $jar, 'POST', '/en/login', ['email' => 'x@example.com', 'password' => 'Whatever12']);
        expect($page['status'] === 419, 'status ' . $page['status']);

        return '419';
    });

    check('Registration creates a session and lands on the account page', static function () use ($base, $jar, $email, $pass) {
        $form = http($base, $jar, 'GET', '/en/register');
        expect($form['status'] === 200, 'register page ' . $form['status']);
        expect(strpos($form['body'], 'lang="en"') !== false && strpos($form['body'], 'dir="ltr"') !== false, 'LTR markup missing');

        $created = http($base, $jar, 'POST', '/en/register', [
            '_token'                => token($form['body']),
            'first_name'            => 'HTTP',
            'last_name'             => 'Student',
            'email'                 => $email,
            'password'              => $pass,
            'password_confirmation' => $pass,
        ]);

        expect($created['status'] === 302, 'expected 302, got ' . $created['status']);
        expect(str_ends_with((string) ($created['headers']['location'] ?? ''), '/en/account'), 'redirect target missing');

        $account = http($base, $jar, 'GET', '/en/account');
        expect($account['status'] === 200, 'account page ' . $account['status']);
        expect(strpos($account['body'], $email) !== false, 'account does not show the email');
        expect(stripos($account['body'], 'student') !== false, 'role label missing');
        expect(strpos($account['body'], 'http-auth-cookies') === false, 'cookie jar leaked');
        expect(token($account['body']) !== token($form['body']), 'CSRF token was not rotated after login');
        expect(strpos($account['body'], 'role_id') === false, 'password form exposes a role field');

        return '302 -> /en/account + CSRF rotation';
    });

    check('A student is denied the admin gate (403)', static function () use ($base, $jar) {
        $admin = http($base, $jar, 'GET', '/en/admin');
        expect($admin['status'] === 403, 'status ' . $admin['status']);
        expect(strpos($admin['body'], '403') !== false, '403 page missing');

        return '403';
    });

    check('Logout is POST-only and clears the session', static function () use ($base, $jar) {
        $account = http($base, $jar, 'GET', '/ar/account');
        expect($account['status'] === 200, 'account page ' . $account['status']);

        $get = http($base, $jar, 'GET', '/ar/logout');
        expect($get['status'] === 404, 'GET logout should not route, got ' . $get['status']);

        $out = http($base, $jar, 'POST', '/ar/logout', ['_token' => token($account['body'])]);
        expect($out['status'] === 302, 'logout ' . $out['status']);

        $after = http($base, $jar, 'GET', '/ar/account');
        expect($after['status'] === 302, 'account still accessible after logout');
        expect(strpos((string) ($after['headers']['location'] ?? ''), '/ar/login?next=') !== false, 'guest redirect missing next');

        return '302 + protected redirect';
    });

    check('Wrong credentials return a generic 422 error', static function () use ($base, $jar, $email) {
        $form = http($base, $jar, 'GET', '/ar/login');
        $bad  = http($base, $jar, 'POST', '/ar/login', [
            '_token'   => token($form['body']),
            'email'    => $email,
            'password' => 'WrongPass123',
        ]);

        expect($bad['status'] === 422, 'status ' . $bad['status']);
        expect(strpos($bad['body'], 'البريد الإلكتروني أو كلمة المرور غير صحيحة') !== false, 'generic Arabic message missing');
        expect(strpos($bad['body'], 'غير مسجل') === false, 'page hints whether the account exists');

        return '422 generic';
    });

    check('Correct credentials log in and keep the session across locales', static function () use ($base, $jar, $email, $pass) {
        $form = http($base, $jar, 'GET', '/ar/login');
        $ok   = http($base, $jar, 'POST', '/ar/login', [
            '_token'   => token($form['body']),
            'email'    => $email,
            'password' => $pass,
        ]);

        expect($ok['status'] === 302, 'status ' . $ok['status']);

        $account = http($base, $jar, 'GET', '/en/account');
        expect($account['status'] === 200, 'EN account ' . $account['status']);
        expect(strpos($account['body'], 'dir="ltr"') !== false, 'locale lost after login');

        return '302 + EN session';
    });

    check('A logged-in user is bounced away from login/register', static function () use ($base, $jar) {
        foreach (['/ar/login', '/en/register'] as $path) {
            $page = http($base, $jar, 'GET', $path);
            expect($page['status'] === 302, $path . ' status ' . $page['status']);
        }

        return 'guest-only middleware';
    });

    check('Duplicate registration is rejected with 422', static function () use ($base, $jar, $email, $pass) {
        $account = http($base, $jar, 'GET', '/en/account');
        http($base, $jar, 'POST', '/en/logout', ['_token' => token($account['body'])]);

        $form = http($base, $jar, 'GET', '/en/register');
        $dupe = http($base, $jar, 'POST', '/en/register', [
            '_token'                => token($form['body']),
            'first_name'            => 'HTTP',
            'last_name'             => 'Student',
            'email'                 => $email,
            'password'              => $pass,
            'password_confirmation' => $pass,
        ]);

        expect($dupe['status'] === 422, 'status ' . $dupe['status']);
        expect(strpos($dupe['body'], 'already registered') !== false, 'duplicate message missing');

        return '422 duplicate';
    });

    check('Password reset works through the mail log and is single-use', static function () use ($base, $jar, $email, $newPass) {
        $form = http($base, $jar, 'GET', '/ar/forgot-password');
        $sent = http($base, $jar, 'POST', '/ar/forgot-password', [
            '_token' => token($form['body']),
            'email'  => $email,
        ]);

        expect($sent['status'] === 302, 'forgot status ' . $sent['status']);

        $mailFile = NV_BASE_PATH . '/storage/logs/mail-' . date('Y-m-d') . '.log';
        expect(is_file($mailFile), 'mail log missing');

        $lines = file($mailFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $token = null;

        foreach (array_reverse($lines) as $line) {
            $record = json_decode($line, true);
            if (is_array($record) && ($record['to'] ?? '') === $email
                && preg_match('/token=([a-f0-9]{64})/', (string) ($record['body'] ?? ''), $match) === 1
            ) {
                $token = $match[1];
                break;
            }
        }

        expect(is_string($token) && strlen($token) === 64, 'reset token not found in log mail');

        $resetPage = http($base, $jar, 'GET', '/ar/reset-password?token=' . $token);
        expect($resetPage['status'] === 200, 'reset page ' . $resetPage['status']);

        $done = http($base, $jar, 'POST', '/ar/reset-password', [
            '_token'                => token($resetPage['body']),
            'token'                 => $token,
            'password'              => $newPass,
            'password_confirmation' => $newPass,
        ]);
        expect($done['status'] === 302, 'reset status ' . $done['status']);

        $reuse = http($base, $jar, 'GET', '/ar/reset-password?token=' . $token);
        expect($reuse['status'] === 410, 'used token page status ' . $reuse['status']);

        $loginForm = http($base, $jar, 'GET', '/ar/login');
        $login     = http($base, $jar, 'POST', '/ar/login', [
            '_token'   => token($loginForm['body']),
            'email'    => $email,
            'password' => $newPass,
        ]);
        expect($login['status'] === 302, 'login with new password ' . $login['status']);

        return 'log token -> reset -> 410 reuse -> new login';
    });

    check('Profile POST requires CSRF even when authenticated', static function () use ($base, $jar) {
        $page = http($base, $jar, 'GET', '/en/account');
        expect($page['status'] === 200, 'account ' . $page['status']);

        $noToken = http($base, $jar, 'POST', '/en/account/profile', [
            'first_name' => 'No',
            'last_name'  => 'Token',
        ]);
        expect($noToken['status'] === 419, 'status ' . $noToken['status']);

        return '419';
    });

    check('Profile editing cannot change email, role or status', static function () use ($base, $jar, $email) {
        $page = http($base, $jar, 'GET', '/en/account');
        $saved = http($base, $jar, 'POST', '/en/account/profile', [
            '_token'    => token($page['body']),
            'first_name' => 'Updated',
            'last_name'  => 'Name',
            'email'      => 'attacker@example.com',
            'role_id'    => '1',
            'status'     => 'suspended',
        ]);
        expect($saved['status'] === 302, 'status ' . $saved['status']);

        $row = DB::fetch('SELECT first_name, email, status, role_id FROM nv_users WHERE email = ?', [$email]);
        expect($row !== null, 'user missing');
        expect($row['first_name'] === 'Updated', 'profile name did not save');
        expect($row['email'] === $email, 'email was changed through the profile form');
        expect($row['status'] === 'active', 'status was changed through the profile form');
        expect((int) $row['role_id'] === 4, 'role was changed through the profile form');

        return 'only profile columns updated';
    });

    check('The student UI does not mirror the hidden admin link', static function () use ($base, $jar) {
        $page = http($base, $jar, 'GET', '/en/account');
        expect($page['status'] === 200, 'account ' . $page['status']);
        expect(strpos($page['body'], '/en/admin"') === false, 'admin link rendered for a student');
        expect(strpos($page['body'], 'My account') !== false, 'account navigation missing');

        return 'no admin link in header';
    });

    check('Repeated login failures return 429', static function () use ($base, $jar, $prefix) {
        $account = http($base, $jar, 'GET', '/en/account');
        if ($account['status'] === 200) {
            http($base, $jar, 'POST', '/en/logout', ['_token' => token($account['body'])]);
        }

        $rateEmail = $prefix . 'rate.' . substr((string) time(), -6) . '@novavix.test';
        $form      = http($base, $jar, 'GET', '/ar/login');
        expect($form['status'] === 200, 'login page ' . $form['status']);
        $csrf      = token($form['body']);
        $last      = null;

        for ($i = 0; $i < 6; $i++) {
            $last = http($base, $jar, 'POST', '/ar/login', [
                '_token'   => $csrf,
                'email'    => $rateEmail,
                'password' => 'WrongPass123',
            ]);
        }

        expect($last !== null && $last['status'] === 429, 'sixth attempt status ' . ($last['status'] ?? 0));
        expect(strpos((string) $last['body'], 'محاولات كثيرة') !== false, 'rate-limit message missing');

        DB::execute('DELETE FROM nv_login_attempts WHERE email = ?', [$rateEmail]);

        return '429 after 5 failures';
    });

    check('Security headers and session cookie flags are set', static function () use ($base, $jar) {
        $fresh = $jar . '.fresh';
        @unlink($fresh);
        $page = http($base, $fresh, 'GET', '/en');
        @unlink($fresh);
        expect(($page['headers']['x-content-type-options'] ?? '') === 'nosniff', 'nosniff missing');
        expect(($page['headers']['x-frame-options'] ?? '') === 'SAMEORIGIN', 'frame options missing');
        expect(isset($page['headers']['content-security-policy']), 'CSP missing');

        $cookie = strtolower((string) ($page['headers']['set-cookie'] ?? ''));
        expect(preg_match('/nv_session=[^|]*/', $cookie, $match) === 1, 'session cookie missing');
        expect(strpos($match[0], 'httponly') !== false, 'session cookie is not HttpOnly');
        expect(strpos($match[0], 'samesite=lax') !== false, 'session cookie is not SameSite=Lax');

        return 'nosniff + SAMEORIGIN + CSP + HttpOnly + SameSite';
    });
} finally {
    cleanupHttp($prefix);
    @unlink($jar);
}

$passed = 0;
foreach ($results as $row) {
    echo ($row['ok'] ? '  [ok]   ' : '  [FAIL] ') . $row['name'];
    echo $row['detail'] !== '' ? ' — ' . $row['detail'] : '';
    echo PHP_EOL;
    $passed += $row['ok'] ? 1 : 0;
}

echo PHP_EOL . $passed . '/' . count($results) . " HTTP checks passed.\n";
exit($passed === count($results) ? 0 : 1);
