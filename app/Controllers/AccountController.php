<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\GoogleAccount;
use App\Services\GoogleOAuth;

/**
 * Authenticated account area: profile, password and session controls.
 */
final class AccountController extends Controller
{
    public function show(): Response
    {
        return $this->accountView();
    }

    public function updateProfile(): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $data = [
            'first_name' => (string) Request::post('first_name', ''),
            'last_name'  => (string) Request::post('last_name', ''),
            'phone'      => (string) Request::post('phone', ''),
            'bio'        => (string) Request::post('bio', ''),
        ];

        $errors = Auth::profileErrors($data);
        if ($errors !== []) {
            return $this->accountView($this->errorMessages($errors), $data, 422);
        }

        // Only profile columns are touched: role, status and email are ignored.
        Database::execute(
            'UPDATE nv_users
             SET first_name = ?, last_name = ?, phone = ?, bio = ?
             WHERE id = ?',
            [
                trim((string) preg_replace('/\s+/u', ' ', $data['first_name'])),
                trim((string) preg_replace('/\s+/u', ' ', $data['last_name'])),
                trim($data['phone']) === '' ? null : trim($data['phone']),
                trim($data['bio']) === '' ? null : trim($data['bio']),
                (int) $user['id'],
            ]
        );

        Auth::refresh();
        flash_set('success', 'auth.flash.profile_saved');

        return $this->redirect(url('account'));
    }

    public function changePassword(): Response
    {
        $user = Auth::user();
        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $result = Auth::changePassword(
            (int) $user['id'],
            (string) Request::post('current_password', ''),
            (string) Request::post('new_password', ''),
            (string) Request::post('password_confirmation', '')
        );

        if (!$result['ok']) {
            return $this->accountView($this->errorMessages($result['errors'] ?? []), null, 422);
        }

        flash_set('success', 'auth.flash.password_changed');

        return $this->redirect(url('account'));
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string>|null $old
     */
    private function accountView(array $errors = [], ?array $old = null, int $status = 200): Response
    {
        $user = Auth::user();
        $role = Auth::role();
        if ($user === null || $role === null) {
            return $this->redirect(url('login'));
        }

        $roleLabel = locale() === 'ar' ? $role['label_ar'] : $role['label_en'];
        $old      = $old ?? [
            'first_name' => (string) $user['first_name'],
            'last_name'  => (string) $user['last_name'],
            'phone'      => (string) ($user['phone'] ?? ''),
            'bio'        => (string) ($user['bio'] ?? ''),
        ];

        return $this->view('account.show', [
            'seo'       => $this->seo(__('auth.account.title'), __('auth.account.lead')),
            'user'      => $user,
            'role'      => $role,
            'roleLabel' => $roleLabel,
            'statusLabel' => (string) $user['status'] === 'active'
                ? __('auth.account.status_active')
                : __('auth.account.status_suspended'),
            'old'       => $old,
            'errors'    => $errors,
            'canAdmin'  => Auth::can('admin.access'),
            'google'    => GoogleAccount::forUser((int) $user['id']),
            'googleConfigured' => (new GoogleOAuth())->configured(),
            'joined'    => date('Y-m-d', strtotime((string) $user['created_at'])),
            'bodyClass' => 'page-account',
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
            $messages[$field] = __('auth.errors.' . $key);
        }

        return $messages;
    }
}
