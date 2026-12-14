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
function http(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    ?string $cookie = null
): array {
    $ch      = curl_init($base . $path);
    $headers = [];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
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
    ];

    if ($cookie === null) {
        $options[CURLOPT_COOKIEJAR]  = $jar;
        $options[CURLOPT_COOKIEFILE] = $jar;
    } else {
        $options[CURLOPT_COOKIE] = $cookie;
    }

    curl_setopt_array($ch, $options);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query((array) $data));
    }

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $headers];
}

function sessionCookie(array $headers): ?string
{
    $cookie = (string) ($headers['set-cookie'] ?? '');
    if (preg_match('/nv_session=([^;|]+)/', $cookie, $match) !== 1) {
        return null;
    }

    return 'nv_session=' . $match[1];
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
    DB::execute(
        "DELETE FROM nv_rate_limits
         WHERE identifier LIKE ? OR ip IN ('127.0.0.1', '::1')",
        [$prefix . '%']
    );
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

    check('Google sign-in is offered in Arabic only', static function () use ($base, $jar) {
        $login = http($base, $jar, 'GET', '/ar/login');
        $register = http($base, $jar, 'GET', '/ar/register');

        expect(strpos($login['body'], 'المتابعة باستخدام Google') !== false, 'Arabic Google button missing');
        expect(strpos($login['body'], 'Continue with Google') === false, 'English Google button still rendered');
        expect(strpos($register['body'], 'المتابعة باستخدام Google') !== false, 'register Google button missing');
        expect(substr_count($login['body'], 'auth/google') >= 1, 'Google action URL missing');
        expect(strpos($login['body'], 'lang-switch') === false, 'language switch still rendered');

        return 'login + register, AR only';
    });

    check('Google routes are gated and a forged state is rejected', static function () use ($base, $jar) {
        $guestLink = http($base, $jar, 'POST', '/ar/account/google/link');
        expect($guestLink['status'] === 302, 'guest link start ' . $guestLink['status']);
        expect(strpos((string) ($guestLink['headers']['location'] ?? ''), '/ar/login?next=') !== false, 'guest link redirect missing next');

        $guestUnlink = http($base, $jar, 'POST', '/ar/account/google/unlink', ['current_password' => 'x']);
        expect($guestUnlink['status'] === 302, 'guest unlink ' . $guestUnlink['status']);

        $forged = http($base, $jar, 'GET', '/ar/auth/google/callback?state=forged&code=fake');
        expect($forged['status'] === 302, 'forged callback ' . $forged['status']);
        expect(str_ends_with((string) ($forged['headers']['location'] ?? ''), '/ar/login'), 'forged callback did not return to login');

        $login = http($base, $jar, 'GET', '/ar/login');
        expect(strpos($login['body'], 'انتهت صلاحية طلب Google') !== false, 'safe state error missing');

        return 'guest gates + forged state';
    });

    check('CSRF-less POST is rejected with 419', static function () use ($base, $jar) {
        $page = http($base, $jar, 'POST', '/ar/login', ['email' => 'x@example.com', 'password' => 'Whatever12']);
        expect($page['status'] === 419, 'status ' . $page['status']);

        return '419';
    });

    check('Registration creates a session and lands on the student dashboard', static function () use ($base, $jar, $email, $pass) {
        $form = http($base, $jar, 'GET', '/ar/register');
        expect($form['status'] === 200, 'register page ' . $form['status']);
        expect(strpos($form['body'], 'lang="ar"') !== false && strpos($form['body'], 'dir="rtl"') !== false, 'RTL Arabic markup missing');

        $created = http($base, $jar, 'POST', '/ar/register', [
            '_token'                => token($form['body']),
            'first_name'            => 'HTTP',
            'last_name'             => 'Student',
            'email'                 => $email,
            'password'              => $pass,
            'password_confirmation' => $pass,
            'role_id'               => '1',
            'status'                => 'suspended',
        ]);

        expect($created['status'] === 302, 'expected 302, got ' . $created['status']);
        expect(str_ends_with((string) ($created['headers']['location'] ?? ''), '/ar/student'), 'redirect target missing');

        $account = http($base, $jar, 'GET', '/ar/account');
        expect($account['status'] === 200, 'account page ' . $account['status']);
        expect(strpos($account['body'], $email) !== false, 'account does not show the email');
        expect(stripos($account['body'], 'student') !== false, 'role label missing');
        expect(strpos($account['body'], 'http-auth-cookies') === false, 'cookie jar leaked');
        expect(token($account['body']) !== token($form['body']), 'CSRF token was not rotated after login');
        expect(strpos($account['body'], 'role_id') === false, 'password form exposes a role field');

        $row = DB::fetch('SELECT status, role_id FROM nv_users WHERE email = ?', [$email]);
        expect($row !== null, 'registered user missing');
        expect($row['status'] === 'active', 'registration status was tampered with');
        expect((int) $row['role_id'] === 4, 'registration role was tampered with');

        return '302 -> /ar/student + CSRF rotation + student/active';
    });

    check('The account page shows Google status and protects unlinking', static function () use ($base, $jar) {
        $account = http($base, $jar, 'GET', '/ar/account');
        expect($account['status'] === 200, 'account ' . $account['status']);
        expect(strpos($account['body'], 'تسجيل الدخول بـ Google') !== false, 'Google card missing');
        expect(strpos($account['body'], 'غير مرتبط') !== false, 'Google link status missing');
        expect(strpos($account['body'], 'Sign in with Google') === false, 'English Google card still rendered');

        $link = http($base, $jar, 'POST', '/ar/account/google/link', ['_token' => token($account['body'])]);
        expect($link['status'] === 302, 'authenticated link start ' . $link['status']);
        $target = (string) ($link['headers']['location'] ?? '');
        expect(strpos($target, 'accounts.google.com') !== false || str_ends_with($target, '/ar/account'), 'unexpected link target ' . $target);

        $unlink = http($base, $jar, 'POST', '/ar/account/google/unlink', ['current_password' => 'HttpPass123']);
        expect($unlink['status'] === 419, 'unlink without CSRF ' . $unlink['status']);

        return 'card + link start + 419 unlink';
    });

    check('A student is denied the admin gate (403)', static function () use ($base, $jar) {
        $admin = http($base, $jar, 'GET', '/ar/admin');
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

        $account = http($base, $jar, 'GET', '/ar/account');
        expect($account['status'] === 200, 'account ' . $account['status']);
        expect(strpos($account['body'], 'dir="rtl"') !== false, 'Arabic locale lost after login');

        return '302 + Arabic session';
    });

    check('Login rotates the session id and rejects the old cookie', static function () use ($base, $prefix, $jar) {
        $fixEmail = $prefix . 'fix.' . substr((string) time(), -7) . '@novavix.test';
        $fixPass  = 'FixPass12345';

        $created = Auth::createUser([
            'first_name'            => 'Fix',
            'last_name'             => 'Session',
            'email'                 => $fixEmail,
            'password'              => $fixPass,
            'password_confirmation' => $fixPass,
        ], 'student');
        expect(($created['ok'] ?? false) === true, 'fixation test user could not be created');

        $fixJar = $jar . '.fix';
        @unlink($fixJar);

        $form = http($base, $fixJar, 'GET', '/ar/login');
        expect($form['status'] === 200, 'login page ' . $form['status']);
        $oldCookie = sessionCookie($form['headers']);
        expect($oldCookie !== null, 'initial session cookie missing');

        $login = http($base, $fixJar, 'POST', '/ar/login', [
            '_token'   => token($form['body']),
            'email'    => $fixEmail,
            'password' => $fixPass,
        ]);
        expect($login['status'] === 302, 'login ' . $login['status']);

        $newCookie = sessionCookie($login['headers']);
        expect($newCookie !== null, 'rotated session cookie missing');
        expect($newCookie !== $oldCookie, 'session id was not regenerated on login');

        $fresh = http($base, $fixJar, 'GET', '/ar/account', null, $newCookie);
        expect($fresh['status'] === 200, 'new session cookie was rejected');

        $old = http($base, $fixJar, 'GET', '/ar/account', null, $oldCookie);
        expect($old['status'] === 302, 'old session cookie still authenticated');

        @unlink($fixJar);

        return 'id rotated; old cookie rejected';
    });

    check('A logged-in user is bounced away from login/register', static function () use ($base, $jar) {
        foreach (['/ar/login', '/ar/register'] as $path) {
            $page = http($base, $jar, 'GET', $path);
            expect($page['status'] === 302, $path . ' status ' . $page['status']);
        }

        return 'guest-only middleware';
    });

    check('Duplicate registration is rejected with 422', static function () use ($base, $jar, $email, $pass) {
        $account = http($base, $jar, 'GET', '/ar/account');
        http($base, $jar, 'POST', '/ar/logout', ['_token' => token($account['body'])]);

        $form = http($base, $jar, 'GET', '/ar/register');
        $dupe = http($base, $jar, 'POST', '/ar/register', [
            '_token'                => token($form['body']),
            'first_name'            => 'HTTP',
            'last_name'             => 'Student',
            'email'                 => $email,
            'password'              => $pass,
            'password_confirmation' => $pass,
        ]);

        expect($dupe['status'] === 422, 'status ' . $dupe['status']);
        expect(strpos($dupe['body'], 'هذا البريد الإلكتروني مسجل بالفعل') !== false, 'duplicate message missing');

        return '422 duplicate';
    });

    check('Protected routes enforce every role through HTTP', static function () use ($base, $prefix) {
        $roles = [
            'instructor'  => 403,
            'admin'       => 200,
            'super_admin' => 200,
        ];
        $password = 'RoleHttp12345';

        foreach ($roles as $role => $expected) {
            $roleEmail = $prefix . 'role.' . $role . '.' . substr((string) time(), -6) . '@novavix.test';
            $created   = Auth::createUser([
                'first_name'            => 'Role',
                'last_name'             => ucfirst(str_replace('_', '', $role)),
                'email'                 => $roleEmail,
                'password'              => $password,
                'password_confirmation' => $password,
            ], $role);
            expect(($created['ok'] ?? false) === true, 'could not create ' . $role);

            $roleJar = $prefix . 'role-' . $role . '.cookies';
            @unlink($roleJar);

            $form = http($base, $roleJar, 'GET', '/ar/login');
            $login = http($base, $roleJar, 'POST', '/ar/login', [
                '_token'   => token($form['body']),
                'email'    => $roleEmail,
                'password' => $password,
            ]);
            expect($login['status'] === 302, $role . ' login ' . $login['status']);

            $admin = http($base, $roleJar, 'GET', '/ar/admin');
            expect($admin['status'] === $expected, $role . ' /admin status ' . $admin['status']);

            @unlink($roleJar);
        }

        return 'instructor 403; admin/super_admin 200';
    });

    check('Password reset works without exposing the token in logs', static function () use ($base, $jar, $email, $newPass) {
        $form = http($base, $jar, 'GET', '/ar/forgot-password');
        $sent = http($base, $jar, 'POST', '/ar/forgot-password', [
            '_token' => token($form['body']),
            'email'  => $email,
        ]);

        expect($sent['status'] === 302, 'forgot status ' . $sent['status']);

        $mailFile = NV_BASE_PATH . '/storage/logs/mail-' . date('Y-m-d') . '.log';
        expect(is_file($mailFile), 'mail log missing');

        $mailRecord = null;
        foreach (array_reverse(file($mailFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) as $line) {
            $record = json_decode($line, true);
            if (is_array($record) && ($record['to'] ?? '') === $email) {
                $mailRecord = $line;
                break;
            }
        }

        expect($mailRecord !== null, 'forgot-password did not write mail metadata');
        expect(preg_match('/[a-f0-9]{64}/', $mailRecord) !== 1, 'reset token was written to the mail log');
        expect(!isset(json_decode($mailRecord, true)['body']), 'mail body was written to the mail log');

        $user = DB::fetch('SELECT id FROM nv_users WHERE email = ?', [$email]);
        expect($user !== null, 'reset user missing');

        // Simulate opening the emailed link: the raw token is only in that mail.
        $token = PasswordReset::createToken((int) $user['id'], 60, '127.0.0.1');

        $resetPage = http($base, $jar, 'GET', '/ar/reset-password');
        expect($resetPage['status'] === 200, 'reset page ' . $resetPage['status']);
        expect(strpos($resetPage['body'], 'id="reset-token"') !== false, 'reset token field missing');
        expect(strpos($resetPage['body'], $token) === false, 'token was rendered before the fragment was read');

        $done = http($base, $jar, 'POST', '/ar/reset-password', [
            '_token'                => token($resetPage['body']),
            'token'                 => $token,
            'password'              => $newPass,
            'password_confirmation' => $newPass,
        ]);
        expect($done['status'] === 302, 'reset status ' . $done['status']);

        $reusePage = http($base, $jar, 'GET', '/ar/reset-password');
        $reuse     = http($base, $jar, 'POST', '/ar/reset-password', [
            '_token'                => token($reusePage['body']),
            'token'                 => $token,
            'password'              => 'AnotherPass123',
            'password_confirmation' => 'AnotherPass123',
        ]);
        expect($reuse['status'] === 410, 'used token status ' . $reuse['status']);

        $loginForm = http($base, $jar, 'GET', '/ar/login');
        $login     = http($base, $jar, 'POST', '/ar/login', [
            '_token'   => token($loginForm['body']),
            'email'    => $email,
            'password' => $newPass,
        ]);
        expect($login['status'] === 302, 'login with new password ' . $login['status']);

        return 'bodyless mail -> fragment/POST reset -> 410 reuse -> new login';
    });

    check('Profile POST requires CSRF even when authenticated', static function () use ($base, $jar) {
        $page = http($base, $jar, 'GET', '/ar/account');
        expect($page['status'] === 200, 'account ' . $page['status']);

        $noToken = http($base, $jar, 'POST', '/ar/account/profile', [
            'first_name' => 'No',
            'last_name'  => 'Token',
        ]);
        expect($noToken['status'] === 419, 'status ' . $noToken['status']);

        return '419';
    });

    check('Profile editing cannot change email, role or status', static function () use ($base, $jar, $email) {
        $page = http($base, $jar, 'GET', '/ar/account');
        $saved = http($base, $jar, 'POST', '/ar/account/profile', [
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
        $page = http($base, $jar, 'GET', '/ar/account');
        expect($page['status'] === 200, 'account ' . $page['status']);
        expect(strpos($page['body'], '/ar/admin"') === false, 'admin link rendered for a student');
        expect(strpos($page['body'], 'حسابي') !== false, 'account navigation missing');

        return 'no admin link in header';
    });

    check('Repeated login failures return 429', static function () use ($base, $jar, $prefix) {
        $account = http($base, $jar, 'GET', '/ar/account');
        if ($account['status'] === 200) {
            http($base, $jar, 'POST', '/ar/logout', ['_token' => token($account['body'])]);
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

    check('Registration attempts are rate-limited per IP', static function () use ($base, $jar) {
        $max = max(1, (int) Config::get('security.registration_max_attempts', 10));

        DB::execute("DELETE FROM nv_rate_limits WHERE bucket = 'register'");

        $form = http($base, $jar, 'GET', '/ar/register');
        expect($form['status'] === 200, 'register page ' . $form['status']);
        $csrf = token($form['body']);

        for ($i = 0; $i < $max; $i++) {
            $attempt = http($base, $jar, 'POST', '/ar/register', [
                '_token'                => $csrf,
                'first_name'            => 'A',
                'last_name'             => 'B',
                'email'                 => 'invalid-' . $i . '@example.com',
                'password'              => 'short',
                'password_confirmation' => 'short',
            ]);
            expect($attempt['status'] === 422, 'attempt ' . ($i + 1) . ' status ' . $attempt['status']);
        }

        $blocked = http($base, $jar, 'POST', '/ar/register', [
            '_token'                => $csrf,
            'first_name'            => 'A',
            'last_name'             => 'B',
            'email'                 => 'invalid-blocked@example.com',
            'password'              => 'short',
            'password_confirmation' => 'short',
        ]);

        expect($blocked['status'] === 429, 'rate-limited registration status ' . $blocked['status']);
        expect(strpos($blocked['body'], 'محاولات كثيرة') !== false, 'registration rate-limit message missing');

        DB::execute("DELETE FROM nv_rate_limits WHERE bucket = 'register'");

        return $max . ' attempts allowed, then 429';
    });

    check('Internal auth tooling is blocked from the web', static function () use ($base, $jar) {
        foreach (['/bin/create-admin.php', '/config/config.local.php', '/app/Services/Auth.php'] as $path) {
            $response = http($base, $jar, 'GET', $path);
            expect($response['status'] === 403, $path . ' returned ' . $response['status']);
        }

        return 'bin/config/app return 403';
    });

    check('Security headers and session cookie flags are set', static function () use ($base, $jar) {
        $fresh = $jar . '.fresh';
        @unlink($fresh);
        $page = http($base, $fresh, 'GET', '/ar');
        @unlink($fresh);
        expect(($page['headers']['x-content-type-options'] ?? '') === 'nosniff', 'nosniff missing');
        expect(($page['headers']['x-frame-options'] ?? '') === 'SAMEORIGIN', 'frame options missing');
        expect(isset($page['headers']['content-security-policy']), 'CSP missing');
        expect(
            preg_match('/^[a-f0-9]{16}$/', (string) ($page['headers']['x-request-id'] ?? '')) === 1,
            'X-Request-Id missing or malformed'
        );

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
