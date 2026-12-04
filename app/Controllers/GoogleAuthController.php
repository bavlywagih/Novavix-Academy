<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\GoogleAccount;
use App\Services\GoogleOAuth;

/**
 * Google sign-in, registration and account linking (OpenID Connect).
 */
final class GoogleAuthController extends Controller
{
    public function __construct(private ?GoogleOAuth $oauth = null)
    {
    }

    private function oauth(): GoogleOAuth
    {
        return $this->oauth ??= new GoogleOAuth();
    }

    private const ERROR_REASONS = [
        'config'           => 'not_configured',
        'state'            => 'state',
        'state_expired'    => 'state',
        'cancelled'        => 'cancelled',
        'exchange'         => 'network',
        'jwks'             => 'network',
        'malformed'        => 'verification',
        'unsupported_alg'  => 'verification',
        'key_not_found'    => 'verification',
        'key_invalid'      => 'verification',
        'signature'        => 'verification',
        'issuer'           => 'verification',
        'audience'         => 'verification',
        'expired'          => 'verification',
        'issued_at'        => 'verification',
        'nonce'            => 'verification',
        'email_unverified' => 'email_unverified',
        'email_missing'    => 'verification',
        'subject_missing'  => 'verification',
        'email_exists'     => 'email_exists',
        'identity_taken'   => 'identity_taken',
        'already_linked'   => 'already_linked',
        'rate_limited'     => 'rate_limited',
        'suspended'        => 'suspended',
        'session'          => 'session',
        'not_linked'       => 'not_linked',
        'password'         => 'password',
        'identity'         => 'verification',
        'generic'          => 'generic',
    ];

    public function start(): Response
    {
        $oauth = $this->oauth();

        if (!$oauth->configured()) {
            flash_set('error', 'auth.google.errors.not_configured');

            return $this->redirect(url('login'));
        }

        $next = safe_next_path(Request::query('next'));
        $result = $oauth->start('login', locale(), $next);

        if (!$result['ok']) {
            flash_set('error', 'auth.google.errors.' . (self::ERROR_REASONS[$result['reason']] ?? 'generic'));

            return $this->redirect(url('login'));
        }

        return $this->redirect($result['url']);
    }

    public function link(): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $oauth = $this->oauth();

        if (!$oauth->configured()) {
            flash_set('error', 'auth.google.errors.not_configured');

            return $this->redirect(url('account'));
        }

        $result = $oauth->start('link', locale(), url('account'), (int) $user['id']);

        if (!$result['ok']) {
            flash_set('error', 'auth.google.errors.' . (self::ERROR_REASONS[$result['reason']] ?? 'generic'));

            return $this->redirect(url('account'));
        }

        return $this->redirect($result['url']);
    }

    public function callback(): Response
    {
        $oauth = $this->oauth();
        $consume = $oauth->consumeState((string) Request::query('state', ''));

        if (!$consume['ok']) {
            flash_set('error', 'auth.google.errors.state');

            return $this->redirect(url('login'));
        }

        $state = $consume['state'];
        $mode = (string) ($state['mode'] ?? 'login');
        $locale = $this->safeLocale((string) ($state['locale'] ?? ''));
        $next = $mode === 'login' ? safe_next_path($state['next'] ?? null) : null;
        $userId = $mode === 'link' ? (int) ($state['user_id'] ?? 0) : 0;

        $googleError = Request::query('error');
        if (is_string($googleError) && $googleError !== '') {
            flash_set('error', 'auth.google.errors.cancelled');

            return $this->redirect($mode === 'link' ? url('account', $locale) : url('login', $locale));
        }

        $code = Request::query('code');
        if (!is_string($code) || $code === '') {
            flash_set('error', 'auth.google.errors.generic');

            return $this->redirect($mode === 'link' ? url('account', $locale) : url('login', $locale));
        }

        $complete = $oauth->complete($code, $state);
        if (!$complete['ok']) {
            Logger::warning('auth.google_failed', [
                'reason' => $complete['reason'],
                'mode'   => $mode,
                'ip'     => Request::ip(),
            ]);
            flash_set('error', 'auth.google.errors.' . (self::ERROR_REASONS[$complete['reason']] ?? 'generic'));

            return $this->redirect($mode === 'link' ? url('account', $locale) : url('login', $locale));
        }

        $identity = $complete['identity'];

        if ($mode === 'link') {
            return $this->completeLink($identity, $userId, $locale);
        }

        if (Auth::check()) {
            flash_set('info', 'auth.google.errors.already_logged_in');

            return $this->redirect(url('account', $locale));
        }

        $result = GoogleAccount::signIn($identity);
        if (!$result['ok']) {
            $reason = (string) ($result['reason'] ?? 'generic');
            Logger::warning('auth.google_signin_rejected', [
                'reason' => $reason,
                'ip'     => Request::ip(),
            ]);
            flash_set('error', 'auth.google.errors.' . (self::ERROR_REASONS[$reason] ?? 'generic'));

            return $this->redirect(url('login', $locale));
        }

        if (!Auth::loginById((int) $result['user_id'])) {
            flash_set('error', 'auth.google.errors.generic');

            return $this->redirect(url('login', $locale));
        }

        Logger::info('auth.google_login', [
            'user_id' => (int) $result['user_id'],
            'created' => $result['created'],
        ]);

        flash_set('success', $result['created'] ? 'auth.flash.google_registered' : 'auth.flash.google_logged_in');

        return $this->redirect($next !== null ? base_url() . $next : url('account', $locale));
    }

    public function unlink(): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $result = GoogleAccount::unlink((int) $user['id'], (string) Request::post('current_password', ''));

        if (!$result['ok']) {
            $reason = (string) ($result['reason'] ?? 'generic');
            flash_set('error', 'auth.google.errors.' . (self::ERROR_REASONS[$reason] ?? 'generic'));

            return $this->redirect(url('account'));
        }

        Logger::info('auth.google_unlinked', ['user_id' => (int) $user['id']]);
        flash_set('success', 'auth.flash.google_unlinked');

        return $this->redirect(url('account'));
    }

    /**
     * @param array<string, mixed> $identity
     */
    private function completeLink(array $identity, int $stateUserId, string $locale): Response
    {
        // The local session must still belong to the account that started the
        // link flow. A stale or switched session can never attach an identity.
        if (!Auth::check() || Auth::id() === null || Auth::id() !== $stateUserId) {
            flash_set('error', 'auth.google.errors.session');

            return $this->redirect(url('login', $locale));
        }

        $result = GoogleAccount::link($stateUserId, $identity);
        if (!$result['ok']) {
            $reason = (string) ($result['reason'] ?? 'generic');
            Logger::warning('auth.google_link_rejected', [
                'reason' => $reason,
                'user_id' => $stateUserId,
            ]);
            flash_set('error', 'auth.google.errors.' . (self::ERROR_REASONS[$reason] ?? 'generic'));

            return $this->redirect(url('account', $locale));
        }

        Logger::info('auth.google_linked', ['user_id' => $stateUserId]);
        flash_set('success', $result['already'] ? 'auth.flash.google_already_linked' : 'auth.flash.google_linked');

        return $this->redirect(url('account', $locale));
    }

    private function safeLocale(string $locale): string
    {
        $supported = array_keys(\App\Core\Locale::supported());

        return in_array($locale, $supported, true) ? $locale : \App\Core\Locale::default();
    }
}
