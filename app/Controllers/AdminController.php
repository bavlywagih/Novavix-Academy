<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Response;
use App\Services\Auth;

/**
 * Phase 1 authorization checkpoint. The full dashboard is Phase 2.
 */
final class AdminController extends Controller
{
    public function index(): Response
    {
        $user = Auth::user();
        $role = Auth::role();
        if ($user === null || $role === null) {
            return $this->redirect(url('login'));
        }

        $rows = Database::fetchAll(
            'SELECT p.name, p.label_ar, p.label_en
             FROM nv_role_permissions rp
             JOIN nv_permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = ?
             ORDER BY p.group_name, p.name',
            [(int) $user['role_id']]
        );

        $labels = [];
        foreach ($rows as $row) {
            $labels[] = locale() === 'ar' ? (string) $row['label_ar'] : (string) $row['label_en'];
        }

        return $this->view('admin.index', [
            'seo'       => $this->seo(__('auth.admin.title'), __('auth.admin.lead')),
            'roleLabel' => locale() === 'ar' ? $role['label_ar'] : $role['label_en'],
            'permissions' => $labels,
            'bodyClass' => 'page-admin',
        ]);
    }
}
