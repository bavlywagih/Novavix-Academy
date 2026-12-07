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
$router->post('/admin/users', 'AdminUsersController@createAction', [
    new AdminApiWriteGate(),
]);

$router->post('/admin/users/{id}/setup-link', 'AdminUsersController@setupLinkAction', [
    new AdminApiWriteGate(),
]);

$router->post('/admin/users/{id}/profile', 'AdminUsersController@updateProfileAction', [
    new AdminApiWriteGate(),
]);

$router->post('/admin/users/{id}/role', 'AdminUsersController@updateRoleAction', [
    new AdminApiWriteGate(),
]);

$router->post('/admin/users/{id}/status', 'AdminUsersController@updateStatusAction', [
    new AdminApiWriteGate(),
]);

// Course catalogue. Reads require courses.view; every write requires
// courses.manage and a valid CSRF token at the transport layer. The service
// re-authorizes under row locks.
$router->get('/admin/courses', 'AdminCoursesController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->get('/admin/courses/data', 'AdminCoursesController@data', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->get('/admin/courses/{id}/data', 'AdminCoursesController@detail', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->post('/admin/courses', 'AdminCoursesController@createAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}', 'AdminCoursesController@updateAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/status', 'AdminCoursesController@statusAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

// Course category vocabulary. Reads require courses.view; writes require
// courses.manage and a valid CSRF token. Deleting a category cascades its
// course links but never deletes a course.
$router->get('/admin/course-categories', 'AdminCourseCategoriesController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->get('/admin/course-categories/data', 'AdminCourseCategoriesController@data', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->post('/admin/course-categories', 'AdminCourseCategoriesController@createAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/course-categories/{id}', 'AdminCourseCategoriesController@updateAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/course-categories/{id}/delete', 'AdminCourseCategoriesController@deleteAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

// Course content builder (sections, lessons, lesson media).
$router->get('/admin/courses/{id}/content', 'AdminCourseContentController@index', [    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->get('/admin/courses/{id}/content/data', 'AdminCourseContentController@data', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->post('/admin/courses/{id}/sections', 'AdminCourseContentController@createSection', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/sections/{sectionId}', 'AdminCourseContentController@updateSection', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/sections/{sectionId}/delete', 'AdminCourseContentController@deleteSection', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/sections/{sectionId}/move', 'AdminCourseContentController@moveSection', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/sections/{sectionId}/lessons', 'AdminCourseContentController@createLesson', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/lessons/{lessonId}', 'AdminCourseContentController@updateLesson', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/lessons/{lessonId}/delete', 'AdminCourseContentController@deleteLesson', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/lessons/{lessonId}/move', 'AdminCourseContentController@moveLesson', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/lessons/{lessonId}/files', 'AdminCourseContentController@uploadFiles', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/files/{fileId}/delete', 'AdminCourseContentController@deleteFile', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

// Learning-path management. Reads use the existing courses.view permission;
// every write requires courses.manage and a valid CSRF token. No new
// permission is introduced. Course links are edited incrementally so one
// save cannot silently drop another administrator's link.
$router->get('/admin/learning-paths', 'AdminLearningPathsController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->get('/admin/learning-paths/data', 'AdminLearningPathsController@data', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->get('/admin/learning-paths/{id}/data', 'AdminLearningPathsController@detail', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->get('/admin/learning-paths/{id}/courses', 'AdminLearningPathsController@courses', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->get('/admin/learning-paths/{id}/courses/data', 'AdminLearningPathsController@coursesData', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->post('/admin/learning-paths', 'AdminLearningPathsController@createAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/learning-paths/{id}', 'AdminLearningPathsController@updateAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/learning-paths/{id}/status', 'AdminLearningPathsController@statusAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/learning-paths/{id}/courses', 'AdminLearningPathsController@addCoursesAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/learning-paths/{id}/courses/order', 'AdminLearningPathsController@orderCoursesAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/learning-paths/{id}/courses/{courseId}/remove', 'AdminLearningPathsController@removeCourseAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

// Private media streaming. Authorization is decided per file in the service.
$router->get('/media/course/{id}/cover', 'CourseMediaController@courseCover');
$router->get('/media/path/{id}/cover', 'CourseMediaController@pathCover');
$router->get('/media/lesson/{id}', 'CourseMediaController@lessonFile');
$router->get('/media/thumb/{id}', 'CourseMediaController@lessonThumb');

// Public course catalogue and lesson player. These pages are open to guests;
// paid lesson bodies and files stay gated inside the content service.
$router->get('/courses', 'CourseController@index');
$router->get('/courses/data', 'CourseController@data');
$router->get('/courses/{slug}/lesson/{id}', 'CourseController@lesson');
$router->get('/courses/{slug}', 'CourseController@show');

// Public learning paths. Visible only when published and still containing at
// least one published course; the rule lives in PathCatalog.
$router->get('/paths', 'PathsController@index');
$router->get('/paths/data', 'PathsController@data');
$router->get('/paths/{slug}', 'PathsController@show');

$router->fallback('SiteController@notFound');
