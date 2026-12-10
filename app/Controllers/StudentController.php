<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Achievements;
use App\Services\AdminCourses;
use App\Services\Assignments;
use App\Services\Auth;
use App\Services\CodeLab;
use App\Services\CoursePricing;
use App\Services\Notifications;
use App\Services\OrderService;
use App\Services\PaymentMethodsService;
use App\Services\StudentLearning;
use Throwable;

/**
 * Student area: dashboard, my courses, profile and the progress endpoints
 * used by the lesson player.
 *
 * The student id is always read from the session. No endpoint accepts a
 * user id from the request.
 */
final class StudentController extends Controller
{
    private const STATUS_BY_ERROR = [
        'guest'                => 401,
        'not_found'            => 404,
        'not_available'        => 422,
        'payment_required'     => 422,
        'enrollment_required'  => 422,
        'position'             => 422,
        'method_required'      => 422,
        'method_unavailable'   => 422,
        'free_course'          => 422,
        'price_missing'        => 422,
        'invalid_state'        => 409,
        'reason_required'      => 422,
        'already_paid'         => 409,
        'already_enrolled'     => 409,
        'already_open'         => 409,
        'no_payment'           => 422,
        'no_proof'             => 422,
        'amount_mismatch'      => 409,
        'proof_required'       => 422,
        'proof_invalid_order'  => 422,
        'proof_upload_failed'  => 422,
        'proof_invalid_type'   => 422,
        'proof_too_large'      => 422,
        'proof_storage_failed' => 500,
        'server'               => 500,
    ];

    public function dashboard(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $userId = (int) $user['id'];
        $data = StudentLearning::dashboard($userId);

        return $this->privateView('student.dashboard', [
            'seo'        => $this->seo(__('student.dashboard.title'), __('student.dashboard.lead')),
            'active'     => 'dashboard',
            'firstName'  => (string) $user['first_name'],
            'fullName'   => trim((string) $user['first_name'] . ' ' . (string) $user['last_name']),
            'dashboard'  => $data,
            'ordersSummary' => OrderService::studentSummary($userId),
            'codeLab'    => CodeLab::summary((int) $user['id']),
            'assignmentsDashboard' => Assignments::dashboardForStudent($userId),
            'notifications' => [
                'unread' => Notifications::unread($userId),
                'items'  => Notifications::recent($userId, 3),
            ],
            'bodyClass'  => 'page-student',
        ]);
    }

    public function courses(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $data = StudentLearning::paginatedCourses((int) $user['id'], $this->courseFilters());

        return $this->privateView('student.courses', [
            'seo'          => $this->seo(__('student.courses.title'), __('student.courses.lead')),
            'active'       => 'courses',
            'items'        => (array) ($data['items'] ?? []),
            'pagination'   => (array) ($data['pagination'] ?? []),
            'query'        => (array) ($data['query'] ?? []),
            'counts'       => (array) ($data['counts'] ?? []),
            'enrolledTotal'=> (int) ($data['enrolled_total'] ?? 0),
            'bodyClass'    => 'page-student page-student-courses',
        ]);
    }

    /**
     * JSON feed for the My Courses search, status filter and pagination.
     * The HTML fragment is rendered on the server so every string stays
     * translated and escaped.
     */
    public function coursesData(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->jsonError('guest', __('student.errors.guest'), 401);
        }

        try {
            $data = StudentLearning::paginatedCourses((int) $user['id'], $this->courseFilters());
            $html = View::render('student._course_results', [
                'items'         => (array) ($data['items'] ?? []),
                'pagination'    => (array) ($data['pagination'] ?? []),
                'query'         => (array) ($data['query'] ?? []),
                'counts'        => (array) ($data['counts'] ?? []),
                'enrolledTotal' => (int) ($data['enrolled_total'] ?? 0),
            ]);
        } catch (Throwable $exception) {
            Logger::error('student.courses_data_failed', [
                'user_id' => (int) $user['id'],
                'message' => $exception->getMessage(),
            ]);

            return $this->jsonError('server', __('student.courses.error'), 500);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'html'          => $html,
                'items'         => (array) ($data['items'] ?? []),
                'pagination'    => (array) ($data['pagination'] ?? []),
                'query'         => (array) ($data['query'] ?? []),
                'counts'        => (array) ($data['counts'] ?? []),
                'enrolled_total'=> (int) ($data['enrolled_total'] ?? 0),
            ],
        ]);
    }

    public function profile(): Response
    {
        return $this->profileView();
    }

    public function updateProfile(): Response
    {
        $user = $this->student();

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
            return $this->profileView($this->errorMessages($errors), $data, 422);
        }

        try {
            \App\Core\Database::execute(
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
        } catch (Throwable $exception) {
            Logger::error('student.profile_save_failed', [
                'user_id' => (int) $user['id'],
                'message' => $exception->getMessage(),
            ]);

            return $this->profileView(['form' => __('auth.errors.generic')], $data, 500);
        }

        Auth::refresh();
        flash_set('success', 'auth.flash.profile_saved');

        return $this->redirect(url('student/profile'));
    }

    public function changePassword(): Response
    {
        $user = $this->student();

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
            return $this->profileView($this->errorMessages($result['errors'] ?? []), null, 422);
        }

        flash_set('success', 'auth.flash.password_changed');

        return $this->redirect(url('student/profile'));
    }

    /**
     * Enroll the session's student in a free course. Works both as a normal
     * form post (redirect + flash) and as an AJAX call (JSON envelope).
     */
    public function enroll(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->jsonError('guest', __('student.errors.guest'), 401);
        }

        $slug   = (string) Request::post('slug', '');
        $result = StudentLearning::enroll((int) $user['id'], $slug);

        if (($result['ok'] ?? false) === true && !($result['already'] ?? false)) {
            $this->growthAfterEnrollment(
                (int) $user['id'],
                (int) ($result['course_id'] ?? 0),
                strtolower(trim($slug))
            );
        }

        if (Request::isAjax()) {
            if (($result['ok'] ?? false) !== true) {
                $code = (string) ($result['error'] ?? 'server');

                return $this->jsonError(
                    $code,
                    (string) __('student.errors.' . $code),
                    self::STATUS_BY_ERROR[$code] ?? 500
                );
            }

            return $this->json([
                'ok'   => true,
                'data' => [
                    'already'   => (bool) ($result['already'] ?? false),
                    'course_id' => (int) ($result['course_id'] ?? 0),
                    'message'   => (string) __('student.flash.enrolled'),
                    'course_url'=> url('courses/' . strtolower(trim($slug))),
                ],
            ]);
        }

        if (($result['ok'] ?? false) !== true) {
            $code = (string) ($result['error'] ?? 'server');
            flash_set('error', 'student.errors.' . $code);

            return $this->redirect($code === 'not_found' ? url('courses') : url('courses/' . strtolower(trim($slug))));
        }

        flash_set('success', 'student.flash.enrolled');

        return $this->redirect(url('courses/' . strtolower(trim($slug))));
    }

    /**
     * Checkout page for one paid course. A signed-in student only; guests are
     * redirected to login with a next URL by the route middleware.
     *
     * @param array<string, string> $params
     */
    public function checkout(array $params): Response
    {
        if (!OrderService::available()) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $slug = strtolower((string) ($params['slug'] ?? ''));

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        try {
            $result = AdminCourses::publicBySlug($slug);

            if (($result['ok'] ?? false) !== true) {
                return $this->privateResponse($this->abort(404, 'errors.404'));
            }

            $course  = (array) $result['course'];
            $pricing = CoursePricing::effective($course);

            if ((bool) $course['is_free']) {
                return $this->redirect(url('courses/' . $slug));
            }

            $open = OrderService::openOrder((int) $user['id'], (int) $course['id']);

            if ($open !== null) {
                return $this->redirect(url('student/orders/' . (int) $open['id']));
            }

            $methods = PaymentMethodsService::activeOptions();
        } catch (Throwable $exception) {
            Logger::error('student.checkout_failed', [
                'user_id' => (int) $user['id'],
                'course'  => $slug,
                'message' => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        return $this->privateView('student.checkout', [
            'seo'       => $this->seo(
                __('student.checkout.title'),
                __('student.checkout.lead')
            ),
            'active'    => 'orders',
            'course'    => [
                'id'          => (int) $course['id'],
                'slug'        => $slug,
                'title'       => locale() === 'ar'
                    ? (string) $course['title_ar']
                    : ((string) $course['title_en'] !== '' ? (string) $course['title_en'] : (string) $course['title_ar']),
                'summary'     => locale() === 'ar'
                    ? (string) $course['summary_ar']
                    : ((string) $course['summary_en'] !== '' ? (string) $course['summary_en'] : (string) $course['summary_ar']),
                'cover_url'   => (string) $course['cover_url'],
                'price'       => $pricing['price'],
                'price_display' => CoursePricing::format($pricing['price']),
                'discount_active' => (bool) $pricing['discount_active'],
                'discount_until'  => $pricing['discount_active']
                    ? CoursePricing::displayDate($pricing['ends_at'])
                    : null,
                'amount'      => $pricing['amount'],
                'amount_display' => CoursePricing::format($pricing['amount']),
                'currency'    => CoursePricing::currency(),
                'available'   => $pricing['amount'] !== null && (float) $pricing['amount'] > 0,
            ],
            'methods'   => $methods,
            'bodyClass' => 'page-student page-student-checkout',
        ]);
    }

    /**
     * Create the order from the checkout form. Works as a normal POST and as
     * an AJAX call.
     */
    public function createOrder(): Response
    {
        if (!OrderService::available()) {
            return $this->jsonError('not_found', __('student.errors.not_found'), 404);
        }

        $user = $this->student();

        if ($user === null) {
            return $this->jsonError('guest', __('student.errors.guest'), 401);
        }

        $slug     = (string) Request::post('slug', '');
        $methodId = (int) Request::post('payment_method_id', 0);

        try {
            $result = OrderService::create((int) $user['id'], $slug, $methodId);
        } catch (Throwable $exception) {
            Logger::error('student.order_create_failed', [
                'user_id' => (int) $user['id'],
                'message' => $exception->getMessage(),
            ]);

            return $this->orderFailure('server', $slug);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->orderFailure((string) ($result['reason'] ?? 'server'), $slug);
        }

        $orderId = (int) ($result['id'] ?? 0);
        $url     = url('student/orders/' . $orderId);

        if (Request::isAjax()) {
            return $this->json([
                'ok'   => true,
                'data' => [
                    'order_id'     => $orderId,
                    'order_number' => (string) ($result['order_number'] ?? ''),
                    'already'      => (bool) ($result['already'] ?? false),
                    'status'       => (string) ($result['status'] ?? OrderService::STATUS_PENDING),
                    'redirect'     => $url,
                    'message'      => (string) __('student.orders.created'),
                ],
            ]);
        }

        flash_set('success', 'student.orders.created');

        return $this->redirect($url);
    }

    public function orders(): Response
    {
        if (!OrderService::available()) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $filters = [
            'status' => Request::query('status', ''),
            'page'   => Request::query('page', '1'),
        ];

        $result = OrderService::studentOrders((int) $user['id'], $filters);

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        return $this->privateView('student.orders', [
            'seo'        => $this->seo(__('student.orders.title'), __('student.orders.lead')),
            'active'     => 'orders',
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => (array) ($result['pagination'] ?? []),
            'summary'    => (array) ($result['summary'] ?? []),
            'query'      => [
                'status' => is_scalar($filters['status']) ? strtolower(trim((string) $filters['status'])) : '',
            ],
            'bodyClass'  => 'page-student page-student-orders',
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function orderShow(array $params): Response
    {
        if (!OrderService::available()) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $orderId = $this->positiveId($params['id'] ?? '');

        if ($orderId === null) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $result = OrderService::studentOrder((int) $user['id'], $orderId);

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        return $this->privateView('student.order', [
            'seo'       => $this->seo(__('student.orders.detail_title'), __('student.orders.lead')),
            'active'    => 'orders',
            'order'     => (array) $result['order'],
            'bodyClass' => 'page-student page-student-order',
        ]);
    }

    /**
     * Attach a receipt to one of the session student's own orders.
     *
     * @param array<string, string> $params
     */
    public function submitProof(array $params): Response
    {
        if (!OrderService::available()) {
            return $this->jsonError('not_found', __('student.errors.not_found'), 404);
        }

        $user = $this->student();

        if ($user === null) {
            return $this->jsonError('guest', __('student.errors.guest'), 401);
        }

        $orderId = $this->positiveId($params['id'] ?? '');

        if ($orderId === null) {
            return $this->jsonError('not_found', __('student.errors.not_found'), 404);
        }

        $file = isset($_FILES['proof']) && is_array($_FILES['proof']) ? $_FILES['proof'] : [];

        try {
            $result = OrderService::submitProof((int) $user['id'], $orderId, $file);
        } catch (Throwable $exception) {
            Logger::error('student.proof_failed', [
                'user_id'  => (int) $user['id'],
                'order_id' => $orderId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->orderFailure('server', '', $orderId);
        }

        if (($result['ok'] ?? false) !== true) {
            $code = (string) ($result['reason'] ?? 'server');

            if (str_starts_with($code, 'proof_')) {
                return $this->orderFailure($code, '', $orderId);
            }

            return $this->orderFailure($code, '', $orderId);
        }

        if (Request::isAjax()) {
            $proofId = (int) ($result['proof_id'] ?? 0);

            return $this->json([
                'ok'   => true,
                'data' => [
                    'order_id' => $orderId,
                    'status'   => (string) ($result['status'] ?? OrderService::STATUS_SUBMITTED),
                    'message'  => (string) __('student.orders.proof_sent'),
                    'proof'    => $proofId > 0 ? [
                        'id'            => $proofId,
                        'name'          => (string) ($result['proof_name'] ?? ''),
                        'review_status' => 'pending',
                        'url'           => url('media/order-proof/' . $proofId),
                    ] : null,
                ],
            ]);
        }

        flash_set('success', 'student.orders.proof_sent');

        return $this->redirect(url('student/orders/' . $orderId));
    }

    /**
     * @param array<string, string> $params
     */
    public function cancelOrder(array $params): Response
    {
        if (!OrderService::available()) {
            return $this->jsonError('not_found', __('student.errors.not_found'), 404);
        }

        $user = $this->student();

        if ($user === null) {
            return $this->jsonError('guest', __('student.errors.guest'), 401);
        }

        $orderId = $this->positiveId($params['id'] ?? '');

        if ($orderId === null) {
            return $this->jsonError('not_found', __('student.errors.not_found'), 404);
        }

        $result = OrderService::studentCancel((int) $user['id'], $orderId);

        if (($result['ok'] ?? false) !== true) {
            return $this->orderFailure((string) ($result['reason'] ?? 'server'), '', $orderId);
        }

        if (Request::isAjax()) {
            return $this->json([
                'ok'   => true,
                'data' => [
                    'order_id' => $orderId,
                    'status'   => OrderService::STATUS_CANCELLED,
                    'message'  => (string) __('student.orders.cancelled'),
                ],
            ]);
        }

        flash_set('success', 'student.orders.cancelled');

        return $this->redirect(url('student/orders/' . $orderId));
    }

    private function orderFailure(string $code, string $slug, int $orderId = 0): Response
    {
        $status = self::STATUS_BY_ERROR[$code] ?? 500;
        $message = (string) __('student.errors.' . $code);

        if (Request::isAjax()) {
            return $this->jsonError($code, $message, $status);
        }

        flash_set('error', 'student.errors.' . $code);

        if ($orderId > 0) {
            return $this->redirect(url('student/orders/' . $orderId));
        }

        return $code === 'not_found'
            ? $this->redirect(url('courses'))
            : $this->redirect(url('student/checkout/' . strtolower(trim($slug))));
    }

    /**
     * Toggle the completed mark of one lesson. JSON only.
     *
     * @param array<string, string> $params
     */
    public function completeLesson(array $params): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->jsonError('guest', __('student.errors.guest'), 401);
        }

        $lessonId = $this->lessonId($params);

        if ($lessonId === null) {
            return $this->jsonError('not_found', __('student.errors.not_found'), 404);
        }

        $raw       = Request::post('completed', '0');
        $completed = in_array(strtolower(trim((string) $raw)), ['1', 'true', 'on', 'yes'], true);

        try {
            $result = StudentLearning::setCompleted((int) $user['id'], $lessonId, $completed);
        } catch (Throwable $exception) {
            Logger::error('student.complete_failed', [
                'user_id'   => (int) $user['id'],
                'lesson_id' => $lessonId,
                'message'   => $exception->getMessage(),
            ]);

            return $this->jsonError('server', __('student.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            $code = (string) ($result['error'] ?? 'server');

            return $this->jsonError($code, (string) __('student.errors.' . $code), self::STATUS_BY_ERROR[$code] ?? 500);
        }

        $progress = (array) ($result['progress'] ?? []);

        return $this->json([
            'ok'   => true,
            'data' => [
                'lesson_id' => $lessonId,
                'completed' => (bool) $result['completed'],
                'progress'  => [
                    'completed' => (int) ($progress['completed'] ?? 0),
                    'total'     => (int) ($progress['total'] ?? 0),
                    'percent'   => (int) ($progress['percent'] ?? 0),
                    'status'    => (string) ($progress['status'] ?? StudentLearning::LEARNING_NOT_STARTED),
                ],
                'message'   => (bool) $result['completed']
                    ? (string) __('student.player.completed_toast')
                    : (string) __('student.player.uncompleted_toast'),
            ],
        ]);
    }

    /**
     * Save the playback position of one lesson. JSON only; failures never
     * interfere with the video.
     *
     * @param array<string, string> $params
     */
    public function savePosition(array $params): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->jsonError('guest', __('student.errors.guest'), 401);
        }

        $lessonId = $this->lessonId($params);

        if ($lessonId === null) {
            return $this->jsonError('not_found', __('student.errors.not_found'), 404);
        }

        $result = StudentLearning::savePosition(
            (int) $user['id'],
            $lessonId,
            Request::post('position', '')
        );

        if (($result['ok'] ?? false) !== true) {
            $code = (string) ($result['error'] ?? 'server');

            return $this->jsonError($code, (string) __('student.errors.' . $code), self::STATUS_BY_ERROR[$code] ?? 500);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'lesson_id' => $lessonId,
                'position'  => (int) ($result['position'] ?? 0),
            ],
        ]);
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string>|null $old
     */
    private function profileView(array $errors = [], ?array $old = null, int $status = 200): Response
    {
        $user = $this->student();
        $role = Auth::role();

        if ($user === null || $role === null) {
            return $this->redirect(url('login'));
        }

        $roleLabel = locale() === 'ar' ? $role['label_ar'] : $role['label_en'];
        $old       = $old ?? [
            'first_name' => (string) $user['first_name'],
            'last_name'  => (string) $user['last_name'],
            'phone'      => (string) ($user['phone'] ?? ''),
            'bio'        => (string) ($user['bio'] ?? ''),
        ];

        return $this->privateView('student.profile', [
            'seo'       => $this->seo(__('student.profile.title'), __('student.profile.lead')),
            'active'    => 'profile',
            'user'      => $user,
            'roleLabel' => $roleLabel,
            'old'       => $old,
            'errors'    => $errors,
            'joined'    => date('Y-m-d', strtotime((string) $user['created_at'])),
            'bodyClass' => 'page-student page-student-profile',
        ], $status);
    }

    /**
     * @return array{search: mixed, filter: mixed, page: mixed}
     */
    private function courseFilters(): array
    {
        return [
            'search' => Request::query('q', ''),
            'filter' => Request::query('filter', 'all'),
            'page'   => Request::query('page', '1'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function student(): ?array
    {
        return Auth::check() ? Auth::user() : null;
    }

    /**
     * @param mixed $raw
     */
    private function positiveId($raw): ?int
    {
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }

        $raw = (string) $raw;

        if ($raw === '' || preg_match('/^[1-9][0-9]{0,15}$/', $raw) !== 1) {
            return null;
        }

        return (int) $raw;
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * @param array<string, string> $params
     */
    private function lessonId(array $params): ?int
    {
        $raw = (string) ($params['id'] ?? '');

        if (preg_match('/^\d{1,10}$/', $raw) !== 1) {
            return null;
        }

        $id = (int) $raw;

        return $id > 0 ? $id : null;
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

    /**
     * @param array<string, mixed> $data
     */
    private function privateView(string $view, array $data = [], int $status = 200): Response
    {
        return $this->view($view, $data, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): Response
    {
        return Response::json($data, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function jsonError(string $code, string $message, int $status): Response
    {
        return $this->json([
            'ok'    => false,
            'error' => ['code' => $code, 'message' => $message],
        ], $status);
    }

    /**
     * Enrollment side effects: one deduplicated in-site notification plus an
     * idempotent achievement evaluation. Never blocks the enrollment itself.
     */
    private function growthAfterEnrollment(int $userId, int $courseId, string $slug): void
    {
        if ($userId <= 0 || $courseId <= 0) {
            return;
        }

        try {
            $course = Database::fetch('SELECT title_ar, title_en FROM nv_courses WHERE id = ?', [$courseId]);
        } catch (Throwable $exception) {
            $course = null;
        }

        $title = '';

        if ($course !== null) {
            $ar = (string) ($course['title_ar'] ?? '');
            $en = (string) ($course['title_en'] ?? '');
            $title = locale() === 'ar' ? $ar : ($en !== '' ? $en : $ar);
        }

        Notifications::notify(
            $userId,
            'enrollment',
            'phase14.notifications.enrollment_title',
            ['course' => $title !== '' ? $title : (string) __('phase14.instructor.public_courses')],
            'phase14.notifications.enrollment_body',
            [],
            url('courses/' . $slug),
            'enrollment.' . $courseId
        );

        Achievements::evaluate($userId);
    }
}
