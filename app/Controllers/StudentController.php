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
use App\Services\CouponService;
use App\Services\CoursePricing;
use App\Services\InstructorRatings;
use App\Services\LearningRules;
use App\Services\LearningTimeline;
use App\Services\Notifications;
use App\Services\OrderService;
use App\Services\PaymentMethodsService;
use App\Services\PurchaseRequests;
use App\Services\Quizzes;
use App\Services\Reviews;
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
        'coupon_unavailable'   => 422,
        'coupon_invalid'       => 422,
        'coupon_not_found'     => 422,
        'coupon_inactive'      => 422,
        'coupon_not_started'   => 422,
        'coupon_expired'       => 422,
        'coupon_exhausted'     => 422,
        'coupon_per_student_limit' => 422,
        'coupon_min_order'     => 422,
        'coupon_scope'         => 422,
        'coupon_discount_exceeds_amount' => 422,
        'invalid_code'         => 422,
        'sales_paused'         => 422,
        'enrollment_closed'    => 422,
        'provider_unavailable' => 422,
        'manual_method'        => 422,
    ];

    public function dashboard(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $userId = (int) $user['id'];

        try {
            Notifications::syncDueSoon($userId);
        } catch (Throwable $ignored) {
            // Derived reminders must never block the dashboard.
        }

        $data = StudentLearning::dashboard($userId);
        $timeline = LearningTimeline::page($userId, 'all', 1, 5);
        $quizzesDashboard = Quizzes::dashboardForStudent($userId);

        return $this->privateView('student.dashboard', [
            'seo'        => $this->seo(__('student.dashboard.title'), __('student.dashboard.lead')),
            'active'     => 'dashboard',
            'firstName'  => (string) $user['first_name'],
            'fullName'   => trim((string) $user['first_name'] . ' ' . (string) $user['last_name']),
            'dashboard'  => $data,
            'ordersSummary' => OrderService::studentSummary($userId),
            'codeLab'    => CodeLab::summary((int) $user['id']),
            'assignmentsDashboard' => Assignments::dashboardForStudent($userId),
            'quizzesDashboard' => $quizzesDashboard,
            'timelineRecent' => (array) ($timeline['items'] ?? []),
            'timelineTotal' => (int) (($timeline['summary']['total'] ?? 0)),
            'notifications' => [
                'unread' => Notifications::unread($userId),
                'items'  => Notifications::recent($userId, 3),
            ],
            'ratingPromptCourse'      => Reviews::pendingForStudent($userId),
            'instructorRatingPrompts' => InstructorRatings::pendingForStudent($userId, 3),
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
                'title'       => (string) $course['title_ar'],
                'summary'     => (string) $course['summary_ar'],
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
            'requestsAvailable' => PurchaseRequests::available(),
            'myRequest' => PurchaseRequests::openFor((int) $user['id'], (int) $course['id']),
            'bodyClass' => 'page-student page-student-checkout',
        ]);
    }

    /**
     * Send a purchase enquiry when a paid course has no active payment method.
     * Normal form POST only; the response is always a redirect back.
     */
    public function requestPurchase(): Response
    {
        if (!PurchaseRequests::available()) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $slug = strtolower(trim((string) Request::post('slug', '')));

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        try {
            $result = AdminCourses::publicBySlug($slug);

            if (($result['ok'] ?? false) !== true) {
                return $this->privateResponse($this->abort(404, 'errors.404'));
            }

            $course = (array) $result['course'];

            $created = PurchaseRequests::create(
                (int) $user['id'],
                (int) $course['id'],
                (string) Request::post('phone', ''),
                (string) Request::post('note', '')
            );
        } catch (Throwable $exception) {
            Logger::error('student.purchase_request_failed', [
                'user_id' => (int) $user['id'],
                'course'  => $slug,
                'message' => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($created['ok'] ?? false) === true) {
            flash_set('success', 'student.checkout.request_sent');
        } else {
            flash_set('error', 'student.checkout.request_errors.' . (string) ($created['error'] ?? 'server'));
        }

        return $this->redirect(url('student/checkout/' . $slug));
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
        $coupon   = (string) Request::post('coupon_code', '');

        try {
            $result = OrderService::create((int) $user['id'], $slug, $methodId, $coupon);
        } catch (Throwable $exception) {
            Logger::error('student.order_create_failed', [
                'user_id' => (int) $user['id'],
                'message' => $exception->getMessage(),
            ]);

            return $this->orderFailure('server', $slug);
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'server');

            if ($coupon !== '') {
                $reason = [
                    'invalid_code'            => 'coupon_invalid',
                    'inactive'                => 'coupon_inactive',
                    'not_started'             => 'coupon_not_started',
                    'expired'                 => 'coupon_expired',
                    'exhausted'               => 'coupon_exhausted',
                    'per_student_limit'       => 'coupon_per_student_limit',
                    'min_order'               => 'coupon_min_order',
                    'scope'                   => 'coupon_scope',
                    'not_applicable'          => 'coupon_scope',
                    'discount_exceeds_amount' => 'coupon_discount_exceeds_amount',
                    'unavailable'             => 'coupon_unavailable',
                ][$reason] ?? $reason;
            }

            return $this->orderFailure($reason, $slug);
        }

        $orderId = (int) ($result['id'] ?? 0);
        $url     = url('student/orders/' . $orderId);
        $redirect = $url;

        if (($result['already'] ?? false) !== true
            && in_array((string) ($result['provider'] ?? 'manual'), ['mock', 'fawry'], true)
        ) {
            try {
                $started = OrderService::startProvider($orderId);

                if (($started['ok'] ?? false) === true && !empty($started['redirect_url'])) {
                    $redirect = (string) $started['redirect_url'];
                }
            } catch (Throwable $exception) {
                Logger::error('student.provider_start_failed', [
                    'user_id'  => (int) $user['id'],
                    'order_id' => $orderId,
                    'message'  => $exception->getMessage(),
                ]);
            }
        }

        if (Request::isAjax()) {
            return $this->json([
                'ok'   => true,
                'data' => [
                    'order_id'     => $orderId,
                    'order_number' => (string) ($result['order_number'] ?? ''),
                    'already'      => (bool) ($result['already'] ?? false),
                    'status'       => (string) ($result['status'] ?? OrderService::STATUS_PENDING),
                    'provider'     => (string) ($result['provider'] ?? 'manual'),
                    'discount'     => (string) ($result['coupon_discount'] ?? '0.00'),
                    'total'        => (string) ($result['total'] ?? '0.00'),
                    'redirect'     => $redirect,
                    'message'      => (string) __('student.orders.created'),
                ],
            ]);
        }

        flash_set('success', 'student.orders.created');

        return $this->redirect($url);
    }

    /**
     * Test-only mock payment for the student's own mock order. The mock
     * adapter is disabled unless explicitly enabled outside production, so
     * this route answers 404 everywhere else. It produces a signed callback
     * through the same verification path a real provider would use.
     *
     * @param array<string, string> $params
     */
    public function mockPay(array $params): Response
    {
        $mock = new \App\Services\Payments\MockPaymentProvider();

        if (!OrderService::available() || !$mock->isConfigured()) {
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

        try {
            $result = OrderService::simulateMockPayment(
                (int) $user['id'],
                $orderId,
                (string) Request::post('status', 'paid')
            );
        } catch (Throwable $exception) {
            Logger::error('student.mock_pay_failed', [
                'user_id'  => (int) $user['id'],
                'order_id' => $orderId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server', __('student.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->jsonError(
                (string) ($result['reason'] ?? 'server'),
                __('student.errors.' . (string) ($result['reason'] ?? 'server')),
                422
            );
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'order_id' => $orderId,
                'status'   => (string) ($result['status'] ?? ''),
                'message'  => (string) __('student.orders.mock_result'),
            ],
        ]);
    }

    /**
     * Validate a coupon against one paid course for the signed-in student and
     * return the recomputed total. The discount is never computed in the
     * browser: this endpoint and order creation use the same server code.
     */
    public function previewCoupon(): Response
    {
        if (!OrderService::available()) {
            return $this->couponError('not_found', __('student.errors.not_found'), 404);
        }

        $user = $this->student();

        if ($user === null) {
            return $this->couponError('guest', __('student.errors.guest'), 401);
        }

        $code = trim((string) Request::post('coupon_code', ''));

        if ($code === '') {
            return $this->couponError('coupon_required', __('student.errors.coupon_required'), 422);
        }

        $rawCourseId = trim((string) Request::post('course_id', ''));
        $courseId    = $rawCourseId === '' ? null : $this->positiveId($rawCourseId);

        if ($rawCourseId !== '' && $courseId === null) {
            return $this->couponError('course_required', __('student.errors.course_required'), 422);
        }

        try {
            if ($courseId === null) {
                // Older checkout markup posts the slug; resolve it the same way
                // the checkout page does, then continue with the id contract.
                $slug = strtolower(trim((string) Request::post('slug', '')));
                $bySlug = $slug !== '' ? AdminCourses::publicBySlug($slug) : null;

                if ($bySlug !== null && ($bySlug['ok'] ?? false) === true) {
                    $courseId = (int) $bySlug['course']['id'];
                }
            }

            if ($courseId === null) {
                return $this->couponError('course_required', __('student.errors.course_required'), 422);
            }

            $courseResult = AdminCourses::publicById($courseId);

            if (($courseResult['ok'] ?? false) !== true) {
                return $this->couponError('course_not_found', __('student.errors.course_not_found'), 404);
            }

            $course = (array) $courseResult['course'];

            if ((bool) ($course['is_free'] ?? false)) {
                return $this->couponError('course_free', __('student.errors.free_course'), 422);
            }

            // Same availability gate OrderService::create() applies, so a
            // preview can never promise a price the order would refuse.
            $block = CoursePricing::checkoutBlockReason($course, true);

            if ($block === 'sales_paused') {
                return $this->couponError('sales_paused', __('student.errors.sales_paused'), 422);
            }

            if ($block === 'enrollment_closed') {
                return $this->couponError('enrollment_closed', __('student.errors.enrollment_closed'), 422);
            }

            if ($block === 'price_missing') {
                return $this->couponError('price_missing', __('student.errors.price_missing'), 422);
            }

            $pricing = CoursePricing::effective($course);

            if ($pricing['amount'] === null || (float) $pricing['amount'] <= 0) {
                return $this->couponError('price_missing', __('student.errors.price_missing'), 422);
            }

            $preview = CouponService::preview(
                $code,
                (int) $user['id'],
                $courseId,
                (string) $pricing['amount']
            );
        } catch (Throwable $exception) {
            Logger::error('student.coupon_preview_failed', [
                'user_id' => (int) $user['id'],
                'message' => $exception->getMessage(),
            ]);

            return $this->couponError('server', __('student.errors.server'), 500);
        }

        if (($preview['ok'] ?? false) !== true) {
            $reason = (string) ($preview['reason'] ?? 'invalid_code');
            $errorCode = [
                'not_found'               => 'coupon_not_found',
                'invalid_code'            => 'coupon_invalid',
                'invalid_amount'          => 'coupon_invalid',
                'inactive'                => 'coupon_inactive',
                'not_started'             => 'coupon_not_started',
                'expired'                 => 'coupon_expired',
                'exhausted'               => 'coupon_exhausted',
                'per_student_limit'       => 'coupon_per_student_limit',
                'min_order'               => 'coupon_min_order',
                'scope'                   => 'coupon_scope',
                'not_applicable'          => 'coupon_scope',
                'discount_exceeds_amount' => 'coupon_discount_exceeds_amount',
                'unavailable'             => 'coupon_unavailable',
            ][$reason] ?? 'coupon_invalid';

            return $this->couponError($errorCode, __('student.errors.' . $errorCode), 422);
        }

        $original = (string) $pricing['amount'];
        $discount = (string) $preview['discount'];
        $final    = (string) $preview['total'];
        $currency = (string) ($preview['currency'] ?? CoursePricing::currency());

        return $this->json([
            'ok'   => true,
            'data' => [
                'valid'            => true,
                'coupon_code'      => (string) $preview['code'],
                'original_amount'  => $original,
                'discount_amount'  => $discount,
                'final_amount'     => $final,
                'currency'         => $currency,
                'original_display' => CoursePricing::format($original),
                'discount_display' => CoursePricing::format($discount),
                'final_display'    => CoursePricing::format($final),
                'message'          => (string) __('student.checkout.coupon_applied'),
                // Kept for markup written before the course_id contract.
                'code'             => (string) $preview['code'],
                'discount'         => CoursePricing::format($discount),
                'total'            => CoursePricing::format($final),
                'raw_discount'     => $discount,
                'raw_total'        => $final,
            ],
        ]);
    }

    /**
     * Coupon preview errors always expose a stable machine code twice: the
     * project envelope (error.code) plus a flat error_code for simple clients.
     */
    private function couponError(string $code, string $message, int $status): Response
    {
        return $this->json([
            'ok'         => false,
            'error_code' => $code,
            'error'      => ['code' => $code, 'message' => $message],
        ], $status);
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
            'mockEnabled' => (new \App\Services\Payments\MockPaymentProvider())->isConfigured(),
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
            Request::post('position', ''),
            Request::post('watched', 0),
            Request::post('duration', 0),
            Request::post('media_key', '')
        );

        if (($result['ok'] ?? false) !== true) {
            $code = (string) ($result['error'] ?? 'server');

            return $this->jsonError($code, (string) __('student.errors.' . $code), self::STATUS_BY_ERROR[$code] ?? 500);
        }

        $progress = $result['progress'] ?? null;

        return $this->json([
            'ok'   => true,
            'data' => [
                'lesson_id'        => $lessonId,
                'position'         => (int) ($result['position'] ?? 0),
                'watched_seconds'  => (int) ($result['watched_seconds'] ?? 0),
                'watch_percent'    => (int) ($result['watch_percent'] ?? 0),
                'completed'        => (bool) ($result['completed'] ?? false),
                'auto_completed'   => (bool) ($result['auto_completed'] ?? false),
                'auto_complete_at' => LearningRules::autoCompletePercent(),
                'progress'         => is_array($progress) ? [
                    'percent'   => (int) ($progress['percent'] ?? 0),
                    'completed' => (int) ($progress['completed'] ?? 0),
                    'total'     => (int) ($progress['total'] ?? 0),
                    'status'    => (string) ($progress['status'] ?? ''),
                ] : null,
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

        $roleLabel = (string) $role['label_ar'];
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
            $course = Database::fetch('SELECT title_ar FROM nv_courses WHERE id = ?', [$courseId]);
        } catch (Throwable $exception) {
            $course = null;
        }

        $title = '';

        if ($course !== null) {
            $title = (string) ($course['title_ar'] ?? '');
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
