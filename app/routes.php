<?php

declare(strict_types=1);

/**
 * Route table. Paths are locale-free; the locale prefix is stripped by
 * index.php before dispatch. Admin routes arrive in Phase 1 and live under
 * a separate, locale-independent /admin prefix.
 */

use App\Core\Router;
use App\Http\Middleware\AdminApiGate;
use App\Http\Middleware\AdminApiWriteGate;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\Guest;
use App\Http\Middleware\Permission;
use App\Http\Middleware\Role;
use App\Http\Middleware\VerifyCsrf;

/** @var Router $router */

$auth  = new Authenticate();
$guest = new Guest();
$csrf  = new VerifyCsrf();

$router->get('/', 'SiteController@home');
$router->get('/skeleton', 'DevController@index');
$router->post('/skeleton/csrf', 'DevController@testCsrf', [$csrf]);

// Authentication
$router->get('/login', 'AuthController@loginForm', [$guest]);
$router->post('/login', 'AuthController@login', [$guest, $csrf]);
$router->get('/register', 'AuthController@registerForm', [$guest]);
$router->post('/register', 'AuthController@register', [$guest, $csrf]);
$router->post('/logout', 'AuthController@logout', [$auth, $csrf]);

// Google OpenID Connect. The callback is reachable without the guest/auth
// middleware because the signed, single-use state decides what it may do.
$router->get('/auth/google', 'GoogleAuthController@start', [$guest]);
$router->get('/auth/google/callback', 'GoogleAuthController@callback');

// Password recovery
$router->get('/forgot-password', 'AuthController@forgotForm');
$router->post('/forgot-password', 'AuthController@forgot', [$csrf]);
$router->get('/reset-password', 'AuthController@resetForm');
$router->post('/reset-password', 'AuthController@reset', [$csrf]);

// Authenticated account area
$router->get('/account', 'AccountController@show', [$auth]);
$router->post('/account/profile', 'AccountController@updateProfile', [$auth, $csrf]);
$router->post('/account/password', 'AccountController@changePassword', [$auth, $csrf]);
$router->post('/account/google/link', 'GoogleAuthController@link', [$auth, $csrf]);
$router->post('/account/google/unlink', 'GoogleAuthController@unlink', [$auth, $csrf]);

// Admin area
$router->get('/admin', 'AdminController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
]);

// Read-only user directory. Both endpoints require admin.access and users.view;
// the JSON endpoint repeats every check and answers with structured errors
// instead of an HTML redirect/error page.
$router->get('/admin/users', 'AdminUsersController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('users.view'),
]);

// The list endpoint must stay before the {id} route so "data" is never
// treated as a user id.
$router->get('/admin/users/data', 'AdminUsersController@data', [
    new AdminApiGate(['admin.access', 'users.view']),
]);

$router->get('/admin/users/{id}', 'AdminUsersController@show', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('users.view'),
]);

$router->get('/admin/users/{id}/data', 'AdminUsersController@detail', [
    new AdminApiGate(['admin.access', 'users.view']),
]);

// Administrative writes. Every endpoint is POST-only, repeats authentication,
// role and permission checks at the transport layer, and requires a valid CSRF
// token. The service layer re-authorizes under row locks.
$router->post('/admin/users/{id}/profile', 'AdminUsersController@updateProfileAction', [
    new AdminApiWriteGate(),
]);

$router->post('/admin/users/{id}/role', 'AdminUsersController@updateRoleAction', [
    new AdminApiWriteGate(),
]);

$router->post('/admin/users/{id}/status', 'AdminUsersController@updateStatusAction', [
    new AdminApiWriteGate(),
]);

$router->fallback('SiteController@notFound');
