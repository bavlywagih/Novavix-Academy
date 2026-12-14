<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\CertificateService;
use App\Services\LearningRules;
use Throwable;

/**
 * Administrative certificate management.
 *
 * Reads need admin.access + courses.view, revocation needs courses.manage and
 * a CSRF token. The service re-authorizes revocation under row locks. Core
 * certificate data (student, course, number, code, issue date) is read-only.
 */
final class AdminCertificatesController extends Controller
{
    public function index(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $filters = $this->rawFilters();

        try {
            $result = CertificateService::adminPaginate($actorId, $filters);
        } catch (Throwable $exception) {
            Logger::error('admin.certificates.index_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->privateResponse($this->abort(403, 'errors.403'));
        }

        $pagination = $this->pagination($result);
        $query      = $this->queryState($filters, $pagination['page']);
        $canManage  = Auth::check() && Auth::can('courses.manage');

        return $this->privateResponse($this->view('admin.certificates.index', [
            'seo'        => $this->seo(__('admin.certificates.title'), __('admin.certificates.lead')),
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => $pagination,
            'query'      => $query,
            'summary'    => $this->summary($pagination),
            'statuses'   => $this->statusOptions(),
            'canRevoke'  => $canManage,
            'canManage'  => $canManage,
            'policy'     => CertificateService::policy(),
            'autoCompletePercent' => LearningRules::autoCompletePercent(),
            'courses'    => $canManage ? CertificateService::adminCourseOptions($actorId) : [],
            'flash'      => flash_get(),
            'bodyClass'  => 'page-admin page-admin-certificates',
        ]));
    }

    public function data(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.certificates.errors.unauthenticated'), 401);
        }

        try {
            $result = CertificateService::adminPaginate($actorId, $this->rawFilters());
        } catch (Throwable $exception) {
            Logger::error('admin.certificates.data_failed', [
                'actor_id' => $actorId,
                'message'  => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.certificates.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->jsonError('forbidden', __('admin.certificates.errors.forbidden'), 403);
        }

        $pagination = $this->pagination($result);

        return $this->json([
            'ok'   => true,
            'data' => [
                'items'      => (array) ($result['items'] ?? []),
                'pagination' => $pagination,
                'query'      => $this->queryState($this->rawFilters(), $pagination['page']),
                'summary'    => $this->summary($pagination),
            ],
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function detail(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.certificates.errors.unauthenticated'), 401);
        }

        $id = $this->targetId($params);

        try {
            $result = CertificateService::adminFind($actorId, $id ?? 0);
        } catch (Throwable $exception) {
            Logger::error('admin.certificates.detail_failed', [
                'actor_id'       => $actorId,
                'certificate_id' => $id,
                'message'        => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.certificates.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'forbidden') {
                return $this->jsonError('forbidden', __('admin.certificates.errors.forbidden'), 403);
            }

            return $this->jsonError('not_found', __('admin.certificates.errors.not_found'), 404);
        }

        return $this->json(['ok' => true, 'data' => ['certificate' => $result['certificate']]]);
    }

    /**
     * @param array<string, string> $params
     */
    public function revokeAction(array $params): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->jsonError('unauthenticated', __('admin.certificates.errors.unauthenticated'), 401);
        }

        $id = $this->targetId($params);

        if ($id === null) {
            return $this->jsonError('not_found', __('admin.certificates.errors.not_found'), 404);
        }

        try {
            $result = CertificateService::adminRevoke(
                $actorId,
                $id,
                (string) Request::post('reason', '')
            );
        } catch (Throwable $exception) {
            Logger::error('admin.certificates.revoke_failed', [
                'actor_id'       => $actorId,
                'certificate_id' => $id,
                'message'        => $exception->getMessage(),
            ]);

            return $this->jsonError('server_error', __('admin.certificates.errors.server'), 500);
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? '');

            if ($reason === 'forbidden') {
                return $this->jsonError('forbidden', __('admin.certificates.errors.forbidden_manage'), 403);
            }

            if ($reason === 'stale_session') {
                return $this->jsonError('stale_session', __('admin.certificates.errors.stale_session'), 409);
            }

            if ($reason === 'already_revoked') {
                return $this->jsonError('already_revoked', __('admin.certificates.errors.already_revoked'), 409);
            }

            if ($reason === 'not_found') {
                return $this->jsonError('not_found', __('admin.certificates.errors.not_found'), 404);
            }

            if ($reason === 'validation') {
                return $this->jsonError(
                    'validation',
                    __('admin.certificates.errors.validation'),
                    422,
                    ['reason' => __('admin.certificates.errors.reason_required')]
                );
            }

            return $this->jsonError('server_error', __('admin.certificates.errors.server'), 500);
        }

        return $this->json([
            'ok'   => true,
            'data' => [
                'id'     => $id,
                'status' => (string) ($result['status'] ?? CertificateService::STATUS_REVOKED),
            ],
        ]);
    }

    public function savePolicyAction(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $result = CertificateService::savePolicy($actorId, [
            'progress_threshold'   => Request::post('progress_threshold', ''),
            'assignment_threshold' => Request::post('assignment_threshold', ''),
        ]);

        /*
         * One form, two settings domains: the watch threshold lives with the
         * learning rules, but it belongs beside the eligibility numbers an
         * administrator reasons about together. A bad value here must not let the
         * policy save look successful.
         */
        $learning = $result['ok'] === true
            ? LearningRules::saveAutoCompletePercent($actorId, Request::post('auto_complete_percent', ''))
            : ['ok' => true];

        if (($result['ok'] ?? false) !== true || ($learning['ok'] ?? false) !== true) {
            $error = ($result['ok'] ?? false) !== true
                ? (string) ($result['error'] ?? 'server')
                : (string) ($learning['error'] ?? 'server');
            $key   = in_array($error, ['forbidden', 'threshold'], true)
                ? 'admin.certificates.eligibility.errors.' . $error
                : 'admin.certificates.eligibility.errors.server';

            flash_set('error', $key);
        } else {
            flash_set('success', 'admin.certificates.eligibility.saved');
        }

        return $this->redirect(url('admin/certificates') . '#eligibility');
    }

    public function grantExceptionAction(): Response
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return $this->redirect(url('login'));
        }

        $student = CertificateService::findStudentByEmail((string) Request::post('student_email', ''));

        if ($student === null) {
            flash_set('error', 'admin.certificates.eligibility.errors.student');

            return $this->redirect(url('admin/certificates') . '#eligibility');
        }

        $courseId = filter_var(Request::post('course_id', 0), FILTER_VALIDATE_INT);

        $result = CertificateService::grantManualException(
            $actorId,
            $student['id'],
            is_int($courseId) ? $courseId : 0,
            (string) Request::post('reason', '')
        );

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'server');
            $allowed = ['forbidden', 'invalid', 'reason', 'not_enrolled', 'not_published', 'not_found', 'incomplete'];
            $key = in_array($reason, $allowed, true)
                ? 'admin.certificates.eligibility.errors.' . $reason
                : 'admin.certificates.eligibility.errors.server';

            flash_set('error', $key);

            return $this->redirect(url('admin/certificates') . '#eligibility');
        }

        flash_set(
            'success',
            ($result['already'] ?? false) === true
                ? 'admin.certificates.eligibility.already'
                : 'admin.certificates.eligibility.granted',
            ['student' => $student['name']]
        );

        return $this->redirect(url('admin/certificates') . '#eligibility');
    }

    /**
     * @return array{q: string, status: string, page: string}
     */
    private function rawFilters(): array
    {
        return [
            'search' => Request::query('q', ''),
            'status' => Request::query('status', ''),
            'page'   => Request::query('page', '1'),
        ];
    }

    /**
     * @param array<string, mixed> $result
     * @return array{page: int, per_page: int, total: int, pages: int}
     */
    private function pagination(array $result): array
    {
        $pagination = (array) ($result['pagination'] ?? []);

        return [
            'page'     => max(1, (int) ($pagination['page'] ?? 1)),
            'per_page' => max(1, (int) ($pagination['per_page'] ?? CertificateService::DEFAULT_PER_PAGE)),
            'total'    => max(0, (int) ($pagination['total'] ?? 0)),
            'pages'    => max(0, (int) ($pagination['pages'] ?? 0)),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @param int $page
     * @return array{q: string, status: string, page: int}
     */
    private function queryState(array $filters, int $page): array
    {
        $search = is_scalar($filters['search'] ?? null) ? trim((string) $filters['search']) : '';
        $status = is_scalar($filters['status'] ?? null) ? strtolower(trim((string) $filters['status'])) : '';

        if (!in_array($status, CertificateService::STATUSES, true)) {
            $status = '';
        }

        return [
            'q'      => mb_substr($search, 0, CertificateService::MAX_SEARCH_LENGTH),
            'status' => $status,
            'page'   => max(1, $page),
        ];
    }

    /**
     * @param array{page: int, per_page: int, total: int, pages: int} $pagination
     */
    private function summary(array $pagination): string
    {
        if ($pagination['total'] <= 0) {
            return (string) __('admin.certificates.summary_empty');
        }

        $from = (($pagination['page'] - 1) * $pagination['per_page']) + 1;
        $to   = min($pagination['total'], $pagination['page'] * $pagination['per_page']);

        return (string) __('admin.certificates.summary', [
            'from'  => $from,
            'to'    => $to,
            'total' => $pagination['total'],
        ]);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        return [
            ['value' => CertificateService::STATUS_VALID, 'label' => __('admin.certificates.status.valid')],
            ['value' => CertificateService::STATUS_REVOKED, 'label' => __('admin.certificates.status.revoked')],
        ];
    }

    /**
     * @param array<string, string> $params
     */
    private function targetId(array $params): ?int
    {
        $raw = (string) ($params['id'] ?? '');

        if (preg_match('/^\d{1,10}$/', $raw) !== 1) {
            return null;
        }

        $id = (int) $raw;

        return $id > 0 ? $id : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function privateResponse(Response $response): Response
    {
        return $response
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

    /**
     * @param array<string, string> $fields
     */
    private function jsonError(
        string $code,
        string $message,
        int $status,
        array $fields = []
    ): Response {
        $error = ['code' => $code, 'message' => $message];

        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return $this->json(['ok' => false, 'error' => $error], $status);
    }
}
