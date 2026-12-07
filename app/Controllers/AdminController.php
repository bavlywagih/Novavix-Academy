<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Response;
use App\Services\Auth;

/**
 * Admin area landing page: the authenticated actor's role and permissions.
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
            'seo'          => $this->seo(__('auth.admin.title'), __('auth.admin.lead')),
            'roleLabel'    => locale() === 'ar' ? $role['label_ar'] : $role['label_en'],
            'permissions'  => $labels,
            'canViewUsers' => Auth::can('admin.access') && Auth::can('users.view'),
            'canViewCourses' => Auth::can('courses.view'),
            'bodyClass'    => 'page-admin page-admin-dashboard',
        ]);
    }
}
