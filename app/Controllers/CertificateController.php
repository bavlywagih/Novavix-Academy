<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\CertificateService;
use Throwable;

/**
 * Student certificates and public certificate verification.
 *
 * The student id always comes from the session. The public verification page
 * accepts only the random code that appears in a link; it never accepts a user
 * id, certificate id or e-mail address.
 */
final class CertificateController extends Controller
{
    public function index(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        try {
            CertificateService::syncForStudent((int) $user['id']);
        } catch (Throwable $exception) {
            // Issuance failures must never block the certificates page.
            Logger::error('student.certificates_sync_failed', [
                'user_id' => (int) $user['id'],
                'message' => $exception->getMessage(),
            ]);
        }

        $items = CertificateService::listForStudent((int) $user['id']);

        return $this->privateView('student.certificates', [
            'seo'       => $this->seo(__('student.certificates.title'), __('student.certificates.lead')),
            'active'    => 'certificates',
            'items'     => $items,
            'bodyClass' => 'page-student page-student-certificates',
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function show(array $params): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $certificateId = $this->positiveId($params['id'] ?? null);

        if ($certificateId === null) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $certificate = CertificateService::findForStudent((int) $user['id'], $certificateId);

        if ($certificate === null || ($certificate['status'] ?? '') !== CertificateService::STATUS_VALID) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        return Response::view('certificates.show', [
            'seo'         => $this->seo($certificate['number'], __('certificate.meta_description')),
            'certificate' => $certificate,
            'backUrl'     => url('student/certificates'),
            'printMode'   => Request::query('print', '') === '1',
        ], 200, 'layouts.certificate')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Public verification by random code. Unknown and revoked codes render the
     * same generic result and expose no certificate, student or course data.
     *
     * @param array<string, string> $params
     */
    public function verify(array $params): Response
    {
        $result = CertificateService::verify((string) ($params['code'] ?? ''));
        $valid  = ($result['ok'] ?? false) === true;

        return $this->view('certificates.verify', [
            'seo'         => $this->seo(__('certificate.verify.title'), __('certificate.verify.lead')),
            'valid'       => $valid,
            'certificate' => $valid ? $result : null,
        ])
            ->withHeader('Cache-Control', 'no-store, max-age=0')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function student(): ?array
    {
        return Auth::check() ? Auth::user() : null;
    }

    /**
     * @param mixed $value
     */
    private function positiveId($value): ?int
    {
        if (!is_string($value) || preg_match('/^\d{1,10}$/', $value) !== 1) {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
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

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
