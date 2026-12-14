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
use App\Http\Middleware\ApiRoleGate;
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

// Student area. Every read and write resolves the student from the session;
// no route accepts a user id. Enrollment and progress writes require CSRF.
$router->get('/student', 'StudentController@dashboard', [$auth]);
$router->get('/student/courses', 'StudentController@courses', [$auth]);
$router->get('/student/courses/data', 'StudentController@coursesData', [$auth]);
$router->get('/student/certificates', 'CertificateController@index', [$auth]);
$router->get('/student/certificates/{id}', 'CertificateController@show', [$auth]);
$router->get('/student/profile', 'StudentController@profile', [$auth]);
$router->post('/student/profile', 'StudentController@updateProfile', [$auth, $csrf]);
$router->post('/student/password', 'StudentController@changePassword', [$auth, $csrf]);
$router->post('/student/enroll', 'StudentController@enroll', [$auth, $csrf]);

// Paid course checkout and manual payment orders. Writes are CSRF protected;
// every read/write resolves the student from the session and re-authorizes the
// order owner inside OrderService.
$router->get('/student/checkout/{slug}', 'StudentController@checkout', [$auth]);
$router->get('/student/orders', 'StudentController@orders', [$auth]);
$router->post('/student/orders', 'StudentController@createOrder', [$auth, $csrf]);
$router->post('/student/purchase-requests', 'StudentController@requestPurchase', [$auth, $csrf]);
$router->post('/student/orders/coupon', 'StudentController@previewCoupon', [$auth, $csrf]);
$router->get('/student/orders/{id}', 'StudentController@orderShow', [$auth]);
$router->post('/student/orders/{id}/proof', 'StudentController@submitProof', [$auth, $csrf]);
$router->post('/student/orders/{id}/cancel', 'StudentController@cancelOrder', [$auth, $csrf]);
$router->post('/student/orders/{id}/mock-pay', 'StudentController@mockPay', [$auth, $csrf]);
$router->post('/student/lessons/{id}/complete', 'StudentController@completeLesson', [$auth, $csrf]);
$router->post('/student/lessons/{id}/position', 'StudentController@savePosition', [$auth, $csrf]);

// Provider callbacks. Outside the session on purpose; security is the
// adapter's signature verification plus idempotent event ids, and no request
// field can choose the order amount or activate a course by itself.
$router->post('/payments/{provider}/callback', 'PaymentCallbackController@handle');

// Phase 14 growth area. Every read resolves the student from the session.
$router->get('/student/workspace', 'GrowthController@workspace', [$auth]);
$router->get('/student/notifications', 'GrowthController@notifications', [$auth]);
$router->post('/student/notifications/read-all', 'GrowthController@readAll', [$auth, $csrf]);
$router->post('/student/notifications/{id}/read', 'GrowthController@readNotification', [$auth, $csrf]);
$router->post('/student/notifications/{id}/delete', 'GrowthController@deleteNotification', [$auth, $csrf]);
$router->get('/student/achievements', 'GrowthController@achievements', [$auth]);
$router->get('/student/goals', 'GrowthController@goals', [$auth]);
$router->post('/student/goals', 'GrowthController@saveGoal', [$auth, $csrf]);
$router->post('/student/goals/update', 'GrowthController@updateGoal', [$auth, $csrf]);
$router->post('/student/goals/stop', 'GrowthController@stopGoal', [$auth, $csrf]);
$router->get('/student/activity', 'GrowthController@activity', [$auth]);
$router->post('/student/workspace/notes', 'GrowthController@addNote', [$auth, $csrf]);
$router->post('/student/workspace/notes/{id}/delete', 'GrowthController@deleteNote', [$auth, $csrf]);
$router->post('/student/workspace/bookmarks', 'GrowthController@toggleBookmark', [$auth, $csrf]);

// Phase 27 manual lesson attendance.
$router->get('/student/attendance', 'AttendanceController@student', [$auth]);

// Phase 16C assignments. Students must have an active enrollment; the service
// re-checks it for every read, submission and private file download.
$router->get('/student/assignments', 'StudentAssignmentsController@index', [$auth]);
$router->post('/student/assignments/{id}/submit', 'StudentAssignmentsController@submit', [$auth, $csrf]);
$router->get('/student/submissions/{fileId}', 'StudentAssignmentsController@file', [$auth]);
$router->post('/student/assignments/submissions/{submissionId}/delete', 'StudentAssignmentsController@deleteSubmission', [$auth, $csrf]);
$router->get('/assignments/{assignmentId}/resources/{resourceId}', 'StudentAssignmentsController@resource', [$auth]);

// Phase 23 quizzes. Students only see published quizzes in published courses
// where they have an active enrollment; every attempt is owned by the session
// user and graded on the server.
$router->get('/student/quizzes', 'StudentQuizzesController@index', [$auth]);
$router->get('/student/quizzes/{id}', 'StudentQuizzesController@show', [$auth]);
$router->post('/student/quizzes/{id}/start', 'StudentQuizzesController@start', [$auth, $csrf]);
$router->get('/student/quizzes/{id}/attempts/{attemptId}', 'StudentQuizzesController@attempt', [$auth]);
$router->post('/student/quizzes/{id}/attempts/{attemptId}/submit', 'StudentQuizzesController@submit', [$auth, $csrf]);
$router->get('/student/quizzes/{id}/attempts/{attemptId}/result', 'StudentQuizzesController@result', [$auth]);

// Global search. Public; the JSON feed returns a server-rendered fragment.
$router->get('/search', 'SearchController@index');
$router->get('/search/data', 'SearchController@data');
$router->post('/search/recent/clear', 'SearchController@clearRecent', [$csrf]);

// Course feedback. Ownership, enrollment and answer rights are re-checked in
// the service layer; every write requires a CSRF token.
$router->post('/courses/{slug}/reviews', 'EngagementController@saveReview', [$auth, $csrf]);
$router->post('/reviews/{id}/delete', 'EngagementController@deleteReview', [$auth, $csrf]);
$router->post('/reviews/{id}/report', 'EngagementController@reportReview', [$auth, $csrf]);
$router->post('/courses/{slug}/questions', 'EngagementController@askQuestion', [$auth, $csrf]);
$router->post('/questions/{id}/answer', 'EngagementController@answerQuestion', [$auth, $csrf]);
$router->post('/questions/{id}/delete', 'EngagementController@deleteQuestion', [$auth, $csrf]);

// Official reply to a review (Phase 21). The coarse role gate keeps students
// out of the endpoint; the service still verifies that this exact actor owns
// the course, so a stale instructor_id can never answer another teacher's
// reviews. One answer per review, edited in place.
$router->post('/reviews/{id}/reply', 'EngagementController@replyReview', [
    $auth,
    new Role(['super_admin', 'admin', 'instructor']),
    $csrf,
]);
$router->post('/reviews/{id}/reply/delete', 'EngagementController@deleteReply', [
    $auth,
    new Role(['super_admin', 'admin', 'instructor']),
    $csrf,
]);

// Instructor area. Announcement rights are checked per course in the service.
$router->get('/instructors/{id}', 'InstructorController@show');
$router->post('/instructors/{id}/rating', 'InstructorController@rate', [$auth, $csrf]);
$router->get('/instructor', 'InstructorController@dashboard', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
// Phase 27 manual lesson attendance (staff roster, reports, CSV export).
$router->get('/instructor/attendance', 'AttendanceController@index', [
    $auth, new Role(['instructor', 'admin', 'super_admin']),
]);
$router->get('/attendance', 'AttendanceController@index', [
    $auth, new Role(['instructor', 'admin', 'super_admin']),
]);
$router->get('/admin/attendance', 'AttendanceController@index', [
    $auth, new Role(['admin', 'super_admin']),
]);
$router->get('/attendance/lesson/{id}', 'AttendanceController@roster', [
    $auth, new Role(['instructor', 'admin', 'super_admin']),
]);
$router->post('/attendance/lesson/{id}/save', 'AttendanceController@save', [
    $auth, new Role(['instructor', 'admin', 'super_admin']), $csrf,
]);
$router->get('/attendance/export', 'AttendanceController@export', [
    $auth, new Role(['instructor', 'admin', 'super_admin']),
]);
$router->get('/instructor/profile', 'InstructorController@profile', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
$router->post('/instructor/profile', 'InstructorController@updateProfile', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->get('/instructor/students/{id}', 'InstructorController@student', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
$router->get('/instructor/courses/{id}/announcements', 'InstructorController@announcements', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
$router->post('/instructor/courses/{id}/announcements', 'EngagementController@createAnnouncement', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/announcements/{id}', 'EngagementController@updateAnnouncement', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/announcements/{id}/delete', 'EngagementController@deleteAnnouncement', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);

$router->get('/instructor/assignments', 'InstructorAssignmentsController@index', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
$router->post('/instructor/assignments', 'InstructorAssignmentsController@create', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->get('/instructor/assignments/{id}', 'InstructorAssignmentsController@detail', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
$router->post('/instructor/assignments/{id}/delete', 'InstructorAssignmentsController@delete', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/assignments/{id}/submissions/{submissionId}/grade', 'InstructorAssignmentsController@grade', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);

$router->post('/instructor/assignments/{id}', 'InstructorAssignmentsController@update', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/assignments/{id}/submissions/{submissionId}/correction', 'InstructorAssignmentsController@correction', [
    $auth,
    new Role(['super_admin', 'admin', 'instructor']),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/instructor/assignments/{id}/submissions/{submissionId}/review', 'InstructorAssignmentsController@review', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/assignments/{id}/submissions/{submissionId}/resubmission', 'InstructorAssignmentsController@requestResubmission', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/assignments/{id}/resources/{resourceId}/delete', 'InstructorAssignmentsController@deleteResource', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/assignments/{id}/exemptions', 'InstructorAssignmentsController@addExemption', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/assignments/{id}/exemptions/{exemptionId}/delete', 'InstructorAssignmentsController@removeExemption', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
// Phase 23 instructor quizzes. Ownership is enforced inside Quizzes; admins
// keep access through their course permissions. Role gate also stops students.
$router->get('/instructor/quizzes', 'InstructorQuizzesController@index', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
$router->post('/instructor/quizzes', 'InstructorQuizzesController@create', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->get('/instructor/quizzes/{id}', 'InstructorQuizzesController@show', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
$router->post('/instructor/quizzes/{id}', 'InstructorQuizzesController@update', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/quizzes/{id}/status', 'InstructorQuizzesController@status', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/quizzes/{id}/delete', 'InstructorQuizzesController@delete', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/quizzes/{id}/questions', 'InstructorQuizzesController@addQuestion', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/quizzes/{id}/questions/{questionId}', 'InstructorQuizzesController@updateQuestion', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->post('/instructor/quizzes/{id}/questions/{questionId}/delete', 'InstructorQuizzesController@deleteQuestion', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
    $csrf,
]);
$router->get('/instructor/quizzes/{id}/results', 'InstructorQuizzesController@results', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);

// Phase 22 course student management. Pages are role-gated here; the
// controller and service re-check ownership/permissions per course so these
// URLs never expose another course's students. JSON endpoints answer with
// machine-readable 401/403 instead of an HTML error page.
$router->get('/instructor/courses/{id}/students', 'CourseStudentsController@index', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
$router->get('/instructor/courses/{id}/students/data', 'CourseStudentsController@data', [
    new ApiRoleGate(['instructor', 'admin', 'super_admin']),
]);
$router->get('/instructor/courses/{id}/students/export', 'CourseStudentsController@export', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);
$router->get('/instructor/courses/{id}/students/{studentId}/data', 'CourseStudentsController@detailData', [
    new ApiRoleGate(['instructor', 'admin', 'super_admin']),
]);
$router->get('/instructor/courses/{id}/students/{studentId}', 'CourseStudentsController@show', [
    $auth,
    new Role(['instructor', 'admin', 'super_admin']),
]);

// Code Lab. The preview shell is a bare document assembled from the URL
// fragment inside the browser; student code is stored as data only. Every
// write is CSRF protected and every read resolves the user from the session.
$router->get('/code-lab', 'CodeLabController@index', [$auth]);
$router->get('/code-lab/preview', 'CodeLabController@preview', [$auth]);
$router->get('/code-lab/data', 'CodeLabController@data', [$auth]);
$router->get('/code-lab/projects/{id}', 'CodeLabController@project', [$auth]);
$router->get('/code-lab/projects/{id}/export', 'CodeLabController@exportProject', [$auth]);
$router->get('/code-lab/assignment/{id}', 'CodeLabController@assignment', [$auth]);
$router->post('/code-lab/assignment/{id}/submit', 'CodeLabController@submitAssignment', [$auth, $csrf]);
$router->post('/code-lab/projects', 'CodeLabController@createProject', [$auth, $csrf]);
$router->post('/code-lab/projects/{id}/rename', 'CodeLabController@renameProject', [$auth, $csrf]);
$router->post('/code-lab/projects/{id}/duplicate', 'CodeLabController@duplicateProject', [$auth, $csrf]);
$router->post('/code-lab/projects/{id}/delete', 'CodeLabController@deleteProject', [$auth, $csrf]);
$router->post('/code-lab/projects/{id}/files', 'CodeLabController@createFile', [$auth, $csrf]);
$router->post('/code-lab/files/{id}', 'CodeLabController@saveFile', [$auth, $csrf]);
$router->post('/code-lab/files/{id}/delete', 'CodeLabController@deleteFile', [$auth, $csrf]);
$router->get('/code-lab/sql/tables', 'CodeLabController@sqlTables', [$auth]);
$router->get('/code-lab/sql/table/{name}', 'CodeLabController@sqlTable', [$auth]);
$router->post('/code-lab/sql/execute', 'CodeLabController@sqlExecute', [$auth, $csrf]);
$router->post('/code-lab/sql/reset', 'CodeLabController@sqlReset', [$auth, $csrf]);
$router->post('/code-lab/php/execute', 'CodeLabController@executePhp', [$auth, $csrf]);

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

// Phase 22 student management inside the admin course workspace.
$router->get('/admin/courses/{id}/students', 'CourseStudentsController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);
$router->get('/admin/courses/{id}/students/data', 'CourseStudentsController@data', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);
$router->get('/admin/courses/{id}/students/export', 'CourseStudentsController@export', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);
$router->get('/admin/courses/{id}/students/{studentId}/data', 'CourseStudentsController@detailData', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);
$router->get('/admin/courses/{id}/students/{studentId}', 'CourseStudentsController@show', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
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

// Resumable chunked uploads for large lesson videos. The token is bound to the
// actor/course/lesson; the assembled file still passes the normal media checks.
$router->post('/admin/courses/{id}/lessons/{lessonId}/uploads/init', 'AdminCourseContentController@uploadChunkInit', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/lessons/{lessonId}/uploads/chunk', 'AdminCourseContentController@uploadChunk', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/lessons/{lessonId}/uploads/complete', 'AdminCourseContentController@uploadChunkComplete', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/files/{fileId}/delete', 'AdminCourseContentController@deleteFile', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

// Reusable private media library (migration 016). Reads need courses.view;
// uploads/attachments/deletes need courses.manage. Lesson attachment copies
// the item into the lesson directory so the two copies are independent.
$router->get('/admin/media-library/data', 'AdminMediaLibraryController@data', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->post('/admin/media-library', 'AdminMediaLibraryController@upload', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/media-library/{mediaId}/delete', 'AdminMediaLibraryController@delete', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->get('/admin/media-library/{mediaId}/file', 'AdminMediaLibraryController@file', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->get('/admin/media-library/{mediaId}/thumb', 'AdminMediaLibraryController@thumb', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->post('/admin/courses/{id}/lessons/{lessonId}/library/{mediaId}', 'AdminMediaLibraryController@attach', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

// Assignments (migration 017). Reads need courses.view; writes need
// courses.manage and a valid CSRF token. Students keep every attempt, and the
// best grade is derived from MAX(score).
$router->get('/admin/assignments', 'AdminAssignmentsController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->post('/admin/assignments', 'AdminAssignmentsController@create', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);

$router->get('/admin/assignments/{id}', 'AdminAssignmentsController@detail', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->post('/admin/assignments/{id}/delete', 'AdminAssignmentsController@delete', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);

$router->post('/admin/assignments/{id}/submissions/{submissionId}/grade', 'AdminAssignmentsController@grade', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);

$router->post('/admin/assignments/{id}', 'AdminAssignmentsController@update', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/assignments/{id}/submissions/{submissionId}/correction', 'AdminAssignmentsController@correction', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/assignments/{id}/submissions/{submissionId}/review', 'AdminAssignmentsController@review', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/assignments/{id}/submissions/{submissionId}/resubmission', 'AdminAssignmentsController@requestResubmission', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/assignments/{id}/resources/{resourceId}/delete', 'AdminAssignmentsController@deleteResource', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/assignments/{id}/exemptions', 'AdminAssignmentsController@addExemption', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/assignments/{id}/exemptions/{exemptionId}/delete', 'AdminAssignmentsController@removeExemption', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
// Phase 23 admin quizzes (migration 025). Same permission split as
// assignments: reads need admin.access + courses.view, writes courses.manage.
$router->get('/admin/quizzes', 'AdminQuizzesController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);
$router->post('/admin/quizzes', 'AdminQuizzesController@create', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->get('/admin/quizzes/{id}', 'AdminQuizzesController@show', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);
$router->post('/admin/quizzes/{id}', 'AdminQuizzesController@update', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/quizzes/{id}/status', 'AdminQuizzesController@status', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/quizzes/{id}/delete', 'AdminQuizzesController@delete', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/quizzes/{id}/questions', 'AdminQuizzesController@addQuestion', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/quizzes/{id}/questions/{questionId}', 'AdminQuizzesController@updateQuestion', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->post('/admin/quizzes/{id}/questions/{questionId}/delete', 'AdminQuizzesController@deleteQuestion', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);
$router->get('/admin/quizzes/{id}/results', 'AdminQuizzesController@results', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

// Ordered content blocks inside a lesson (migration 013). The service answers
// "unavailable" while the runtime database is still at migration 011.
$router->post('/admin/courses/{id}/lessons/{lessonId}/blocks', 'AdminCourseContentController@createBlock', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/blocks/{blockId}', 'AdminCourseContentController@updateBlock', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/blocks/{blockId}/delete', 'AdminCourseContentController@deleteBlock', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

$router->post('/admin/courses/{id}/blocks/{blockId}/move', 'AdminCourseContentController@moveBlock', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

// Certificate management. Reads use courses.view; revoking a certificate
// requires courses.manage, a CSRF token and a reason. No new permission and no
// route can edit the core certificate data or issue one manually.
$router->get('/admin/certificates', 'AdminCertificatesController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->get('/admin/certificates/data', 'AdminCertificatesController@data', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->get('/admin/certificates/{id}/data', 'AdminCertificatesController@detail', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->post('/admin/certificates/{id}/revoke', 'AdminCertificatesController@revokeAction', [
    new AdminApiWriteGate(['admin.access', 'courses.manage']),
]);

// Certificate eligibility policy and manual exceptions. Both are form posts
// (redirect back with a flash) requiring courses.manage and a valid CSRF token;
// the service re-authorizes and validates every value server-side.
$router->post('/admin/certificates/policy', 'AdminCertificatesController@savePolicyAction', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);

$router->post('/admin/certificates/exceptions', 'AdminCertificatesController@grantExceptionAction', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);

// Per-course assessment policy (Phase 25.8). Reads need courses.view, writes
// need courses.manage and CSRF; validation and audit live in AssessmentPolicy.
$router->get('/admin/certificates/course-policy', 'AdminCertificatesController@coursePolicyAction', [
    new AdminApiGate(['admin.access', 'courses.view']),
]);

$router->post('/admin/certificates/course-policy', 'AdminCertificatesController@saveCoursePolicyAction', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);

// Order review. Reads need admin.access + orders.review; approve/reject/cancel
// repeat that permission at the transport layer, require CSRF and are
// re-authorized under row locks in OrderService. Prices are never editable.
$router->get('/admin/orders', 'AdminOrdersController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('orders.review'),
]);

$router->get('/admin/orders/data', 'AdminOrdersController@data', [
    new AdminApiGate(['admin.access', 'orders.review']),
]);

$router->get('/admin/orders/{id}/data', 'AdminOrdersController@detail', [
    new AdminApiGate(['admin.access', 'orders.review']),
]);

$router->post('/admin/orders/{id}/approve', 'AdminOrdersController@approveAction', [
    new AdminApiWriteGate(['admin.access', 'orders.review']),
]);

$router->post('/admin/orders/{id}/reject', 'AdminOrdersController@rejectAction', [
    new AdminApiWriteGate(['admin.access', 'orders.review']),
]);

$router->post('/admin/orders/{id}/cancel', 'AdminOrdersController@cancelAction', [
    new AdminApiWriteGate(['admin.access', 'orders.review']),
]);

// Commerce overview and coupons (migration 018). Reads/writes require
// admin.access + orders.review; coupon writes are re-authorized under locks
// and all discount math stays server-side. The pages answer 404 until the
// coupon schema is migrated, so the runtime stays usable before approval.
$router->get('/admin/commerce', 'AdminCommerceController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('orders.review'),
]);

$router->get('/admin/coupons', 'AdminCouponsController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('orders.review'),
]);

$router->get('/admin/coupons/data', 'AdminCouponsController@data', [
    new AdminApiGate(['admin.access', 'orders.review']),
]);

$router->get('/admin/coupons/{id}/data', 'AdminCouponsController@detail', [
    new AdminApiGate(['admin.access', 'orders.review']),
]);

$router->post('/admin/coupons', 'AdminCouponsController@createAction', [
    new AdminApiWriteGate(['admin.access', 'orders.review']),
]);

$router->post('/admin/coupons/{id}', 'AdminCouponsController@updateAction', [
    new AdminApiWriteGate(['admin.access', 'orders.review']),
]);

$router->post('/admin/coupons/{id}/toggle', 'AdminCouponsController@toggleAction', [
    new AdminApiWriteGate(['admin.access', 'orders.review']),
]);

// Purchase enquiries (lead flow) when no payment method is active. Reads and
// writes reuse admin.access + orders.review; the page answers 404 until the
// enquiry schema is migrated, so the runtime stays usable before approval.
$router->get('/admin/purchase-requests', 'AdminPurchaseRequestsController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('orders.review'),
]);

$router->post('/admin/purchase-requests/{id}/status', 'AdminPurchaseRequestsController@setStatus', [
    new AdminApiWriteGate(['admin.access', 'orders.review']),
]);

// Admin SEO controls (Phase 25.3): site-wide defaults and per-course
// overrides stored in nv_settings. Writes require settings.manage + CSRF.
$router->get('/admin/seo', 'AdminSeoController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
]);

$router->post('/admin/seo/site', 'AdminSeoController@saveSite', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
    $csrf,
]);

$router->post('/admin/seo/course', 'AdminSeoController@saveCourse', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
    $csrf,
]);

// Manual payment methods. Only administrators with settings.manage may edit
// them. No external provider credentials exist anywhere in this flow.
$router->get('/admin/payment-methods', 'AdminPaymentMethodsController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
]);

$router->get('/admin/payment-methods/data', 'AdminPaymentMethodsController@data', [
    new AdminApiGate(['admin.access', 'settings.manage']),
]);

$router->get('/admin/payment-methods/{id}/data', 'AdminPaymentMethodsController@detail', [
    new AdminApiGate(['admin.access', 'settings.manage']),
]);

$router->post('/admin/payment-methods', 'AdminPaymentMethodsController@createAction', [
    new AdminApiWriteGate(['admin.access', 'settings.manage']),
]);

$router->post('/admin/payment-methods/{id}', 'AdminPaymentMethodsController@updateAction', [
    new AdminApiWriteGate(['admin.access', 'settings.manage']),
]);

$router->post('/admin/payment-methods/{id}/toggle', 'AdminPaymentMethodsController@toggleAction', [
    new AdminApiWriteGate(['admin.access', 'settings.manage']),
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

// Phase 27 — learning path stages (stations) editor. Reads need courses.view,
// every write needs courses.manage plus a CSRF token.
$router->get('/admin/learning-paths/{id}/stages', 'AdminPathStagesController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.view'),
]);

$router->post('/admin/learning-paths/{id}/stages', 'AdminPathStagesController@save', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);

$router->post('/admin/learning-paths/{id}/stages/{stageId}/delete', 'AdminPathStagesController@delete', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);

$router->post('/admin/learning-paths/{id}/stages/{stageId}/move', 'AdminPathStagesController@move', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('courses.manage'),
    $csrf,
]);

// Phase 27 — external PHP runner settings. The shared secret token is never
// stored or displayed here; it only lives in server-side config.
$router->get('/admin/php-runner', 'AdminPhpRunnerController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
]);

$router->post('/admin/php-runner', 'AdminPhpRunnerController@save', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
    $csrf,
]);

// Phase 27 — site theme manager (base + extensible themes with scheduling).
// Preview is a per-admin session flag resolved server-side in ThemeManager.
$router->get('/admin/themes', 'AdminThemeController@index', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
]);

$router->post('/admin/themes/save', 'AdminThemeController@save', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
    $csrf,
]);

$router->post('/admin/themes/activate', 'AdminThemeController@activate', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
    $csrf,
]);

$router->post('/admin/themes/deactivate', 'AdminThemeController@deactivate', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    new Permission('settings.manage'),
    $csrf,
]);

// Phase 14 growth monitoring. Read pages use admin.access; moderation writes
// repeat role, permission and CSRF checks and are audited in the log.
$router->get('/admin/analytics', 'AdminGrowthController@analytics', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
]);

$router->get('/admin/reviews', 'AdminGrowthController@reviews', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
]);

$router->post('/admin/reviews/{id}/status', 'AdminGrowthController@setReviewStatus', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    $csrf,
]);

// Instructor ratings are moderated by staff only: instructors never see the
// student names, and the public page hides rows staff have hidden.
$router->get('/admin/instructor-ratings', 'AdminGrowthController@instructorRatings', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
]);

$router->post('/admin/instructor-ratings/{id}/status', 'AdminGrowthController@setInstructorRatingStatus', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
    $csrf,
]);

$router->get('/admin/questions', 'AdminGrowthController@questions', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
]);

$router->get('/admin/activity-log', 'AdminGrowthController@activityLog', [
    $auth,
    new Role(['super_admin', 'admin']),
    new Permission('admin.access'),
]);

// Private media streaming. Authorization is decided per file in the service.
$router->get('/media/course/{id}/cover', 'CourseMediaController@courseCover');
$router->get('/media/path/{id}/cover', 'CourseMediaController@pathCover');
$router->get('/media/lesson/{id}', 'CourseMediaController@lessonFile');
$router->get('/media/thumb/{id}', 'CourseMediaController@lessonThumb');
$router->get('/media/order-proof/{id}', 'CourseMediaController@orderProof');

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

// Public certificate verification by random code. No login; the controller
// never accepts a certificate id or an e-mail address. The printable sheet is
// addressed by the same random code, never by a sequential certificate id.
$router->get('/verify/{code}/print', 'CertificateController@printable');
$router->get('/verify/{code}', 'CertificateController@verify');

// Crawler endpoints. They live outside the locale prefix so search engines can
// fetch them from the site root; index.php dispatches them before locale
// resolution.
$router->get('/robots.txt', 'SeoController@robots');
$router->get('/sitemap.xml', 'SeoController@sitemap');

$router->fallback('SiteController@notFound');
