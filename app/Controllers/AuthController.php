<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\PasswordReset;
use App\Services\RateLimiter;

/**
 * Registration, login, logout and password recovery.
 */
final class AuthController extends Controller
{
    public function loginForm(): Response
    {
        return $this->view('auth.login', [
            'seo'   => $this->seo(__('auth.login.title'), __('auth.login.lead')),
            'old'   => ['email' => ''],
            'errors' => [],
            'next'  => safe_next_path((string) Request::query('next', '')) ?? '',
            'bodyClass' => 'page-auth',
        ]);
    }

    public function login(): Response
    {
        $email = (string) Request::post('email', '');
        $next  = safe_next_path(Request::string('next'));

        if (trim($email) === '' || (string) Request::post('password', '') === '') {
            return $this->loginError(
                ['form' => __('auth.errors.credentials')],
                ['email' => $email],
                $next,
                422
            );
        }

        $result = Auth::attempt($email, (string) Request::post('password', ''));

        if (!$result['ok']) {
            $reason = (string) ($result['reason'] ?? 'invalid');

            if ($reason === 'rate_limited') {
                $minutes = max(1, (int) Config::get('security.login_lockout_minutes', 15));

                return $this->loginError(
                    ['form' => __('auth.errors.rate_limited', ['minutes' => $minutes])],
                    ['email' => $email],
                    $next,
                    429
                );
            }

            if ($reason === 'suspended') {
                return $this->loginError(
                    ['form' => __('auth.errors.suspended')],
                    ['email' => $email],
                    $next,
                    422
                );
            }

            return $this->loginError(
                ['form' => __('auth.errors.credentials')],
                ['email' => $email],
                $next,
                422
            );
        }

        flash_set('success', 'auth.flash.logged_in');

        return $this->redirect($next !== null ? base_url() . $next : Auth::homeUrl());
    }

    public function registerForm(): Response
    {
        return $this->view('auth.register', [
            'seo'       => $this->seo(__('auth.register.title'), __('auth.register.lead')),
            'old'       => ['first_name' => '', 'last_name' => '', 'email' => ''],
            'errors'    => [],
            'next'      => safe_next_path((string) Request::query('next', '')) ?? '',
            'bodyClass' => 'page-auth',
        ]);
    }

    public function register(): Response
    {
        $next = safe_next_path(Request::string('next'));

        $data = [
            'first_name'            => (string) Request::post('first_name', ''),
            'last_name'             => (string) Request::post('last_name', ''),
            'email'                 => (string) Request::post('email', ''),
            'password'              => (string) Request::post('password', ''),
            'password_confirmation' => (string) Request::post('password_confirmation', ''),
        ];

        $ip      = Request::ip();
        $max     = max(1, (int) Config::get('security.registration_max_attempts', 10));
        $minutes = max(1, (int) Config::get('security.registration_window_minutes', 60));

        if (!RateLimiter::hit('register', '', $ip, 0, $max, $minutes)) {
            Logger::info('auth.registration_throttled', ['ip' => $ip]);

            return $this->view('auth.register', [
                'seo'       => $this->seo(__('auth.register.title'), __('auth.register.lead')),
                'old'       => $data,
                'errors'    => ['form' => __('auth.errors.rate_limited', ['minutes' => $minutes])],
                'next'      => $next ?? '',
                'bodyClass' => 'page-auth',
            ], 429);
        }

        $result = Auth::register($data);

        if (!$result['ok']) {
            return $this->view('auth.register', [
                'seo'       => $this->seo(__('auth.register.title'), __('auth.register.lead')),
                'old'       => $data,
                'errors'    => $this->errorMessages($result['errors'] ?? []),
                'next'      => $next ?? '',
                'bodyClass' => 'page-auth',
            ], 422);
        }

        Auth::loginById((int) $result['id']);
        flash_set('success', 'auth.flash.registered');

        return $this->redirect($next !== null ? base_url() . $next : Auth::homeUrl());
    }

    public function logout(): Response
    {
        Auth::logout();
        flash_set('success', 'auth.flash.logged_out');

        return $this->redirect(url());
    }

    public function forgotForm(): Response
    {
        return $this->view('auth.forgot', [
            'seo'       => $this->seo(__('auth.forgot.title'), __('auth.forgot.lead')),
            'old'       => ['email' => ''],
            'errors'    => [],
            'bodyClass' => 'page-auth',
        ]);
    }

    public function forgot(): Response
    {
        $email = (string) Request::post('email', '');

        if (trim($email) === '' || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            return $this->view('auth.forgot', [
                'seo'       => $this->seo(__('auth.forgot.title'), __('auth.forgot.lead')),
                'old'       => ['email' => $email],
                'errors'    => ['email' => __('auth.errors.email')],
                'bodyClass' => 'page-auth',
            ], 422);
        }

        PasswordReset::request($email, Request::ip());
        flash_set('success', 'auth.flash.reset_requested');

        return $this->redirect(url('forgot-password'));
    }

    public function resetForm(): Response
    {
        // The token lives in the URL fragment and is read by the page script.
        // It is intentionally never read from the query string here, because
        // that would put it into Apache access logs.
        return $this->view('auth.reset', [
            'seo'       => $this->seo(__('auth.reset.title'), __('auth.reset.lead')),
            'token'     => '',
            'invalid'   => false,
            'errors'    => [],
            'bodyClass' => 'page-auth',
        ]);
    }

    public function reset(): Response
    {
        $token    = (string) Request::post('token', '');
        $password = (string) Request::post('password', '');
        $confirm  = (string) Request::post('password_confirmation', '');

        if (PasswordReset::findValid($token) === null) {
            return $this->view('auth.reset', [
                'seo'       => $this->seo(__('auth.reset.invalid_title'), __('auth.reset.invalid_lead')),
                'token'     => '',
                'invalid'   => true,
                'errors'    => ['token' => __('auth.errors.token')],
                'bodyClass' => 'page-auth',
            ], 410);
        }

        $result = PasswordReset::reset($token, $password, $confirm);

        if (!$result['ok']) {
            return $this->view('auth.reset', [
                'seo'       => $this->seo(__('auth.reset.title'), __('auth.reset.lead')),
                'token'     => $token,
                'invalid'   => false,
                'errors'    => $this->errorMessages($result['errors'] ?? []),
                'bodyClass' => 'page-auth',
            ], 422);
        }

        flash_set('success', 'auth.flash.password_reset');

        return $this->redirect(url('login'));
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $old
     */
    private function loginError(array $errors, array $old, ?string $next, int $status): Response
    {
        return $this->view('auth.login', [
            'seo'       => $this->seo(__('auth.login.title'), __('auth.login.lead')),
            'old'       => $old,
            'errors'    => $errors,
            'next'      => $next ?? '',
            'bodyClass' => 'page-auth',
        ], $status);
    }

    /**
     * @param array<string, string> $errors
     * @return array<string, string>
     */
    private function errorMessages(array $errors): array
    {
        $messages = [];

        foreach ($errors as $field => $key) {
            $messages[$field] = $key === 'generic'
                ? __('auth.errors.generic')
                : __('auth.errors.' . $key);
        }

        return $messages;
    }
}
