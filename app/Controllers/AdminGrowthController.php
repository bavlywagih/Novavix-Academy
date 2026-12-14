<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminAudit;
use App\Services\Analytics;
use App\Services\Auth;
use App\Services\InstructorRatings;
use App\Services\LearningInsights;
use App\Services\Questions;
use App\Services\Reviews;

/**
 * Admin-only growth monitoring: analytics, review moderation and the Q&A
 * monitor. The route table repeats role, permission and CSRF checks.
 */
final class AdminGrowthController extends Controller
{
    public function analytics(): Response
    {
        return $this->privateView('admin.analytics', [
            'seo'       => $this->seo(__('phase14.admin.analytics_title'), __('phase14.admin.analytics_lead')),
            'active'    => 'analytics',
            'report'    => Analytics::admin(),
            'insights'  => LearningInsights::forAdmin(),
            'bodyClass' => 'page-admin page-admin-analytics',
        ]);
    }

    public function reviews(): Response
    {
        $status = strtolower(trim((string) Request::query('status', 'all')));
        $page   = max(1, (int) Request::query('page', '1'));
        $result = Reviews::moderation($page, $status);

        return $this->privateView('admin.reviews', [
            'seo'        => $this->seo(__('phase14.admin.reviews_title'), __('phase14.admin.reviews_lead')),
            'active'     => 'reviews',
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => (array) ($result['pagination'] ?? []),
            'status'     => in_array($status, ['published', 'hidden'], true) ? $status : 'all',
            'available'  => Reviews::available(),
            'bodyClass'  => 'page-admin page-admin-reviews',
        ]);
    }

    public function setReviewStatus(array $params): Response
    {
        $id     = (int) ($params['id'] ?? 0);
        $status = strtolower((string) Request::post('status', ''));

        if (!in_array($status, ['published', 'hidden'], true)) {
            flash_set('error', 'phase14.admin.errors.invalid');

            return $this->redirect(url('admin/reviews'));
        }

        $result = Reviews::setStatus($id, $status);

        if (($result['ok'] ?? false) === true) {
            $user = Auth::user();
            Logger::info('growth.review_moderated', [
                'review_id' => $id,
                'status'    => $status,
                'actor_id'  => (int) ($user['id'] ?? 0),
            ]);
            flash_set('success', 'phase14.admin.review_saved');
        } else {
            flash_set('error', 'phase14.admin.errors.' . (string) ($result['error'] ?? 'server'));
        }

        return $this->redirect(url('admin/reviews'));
    }

    public function instructorRatings(): Response
    {
        $status = strtolower(trim((string) Request::query('status', 'all')));
        $search = trim((string) Request::query('q', ''));
        $page   = max(1, (int) Request::query('page', '1'));
        $result = InstructorRatings::moderation($page, $status, $search);

        return $this->privateView('admin.instructor-ratings', [
            'seo'        => $this->seo(__('phase21.admin.ratings_title'), __('phase21.admin.ratings_lead')),
            'active'     => 'instructor-ratings',
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => (array) ($result['pagination'] ?? []),
            'counts'     => (array) ($result['counts'] ?? []),
            'status'     => in_array($status, ['published', 'hidden'], true) ? $status : 'all',
            'search'     => $search,
            'available'  => InstructorRatings::available(),
            'bodyClass'  => 'page-admin page-admin-instructor-ratings',
        ]);
    }

    public function setInstructorRatingStatus(array $params): Response
    {
        $id        = (int) ($params['id'] ?? 0);
        $status    = strtolower((string) Request::post('status', ''));
        $back      = strtolower(trim((string) Request::post('return_status', 'all')));
        $back      = in_array($back, ['published', 'hidden'], true) ? $back : 'all';
        $backQuery = trim((string) Request::post('return_q', ''));
        $actorId   = (int) (Auth::id() ?? 0);
        $result    = InstructorRatings::setStatus($id, $status, $actorId);

        if (($result['ok'] ?? false) === true) {
            Logger::info('admin.instructor_rating_moderated', [
                'rating_id' => $id,
                'status'    => $status,
                'actor_id'  => $actorId,
            ]);
            flash_set('success', (string) ($result['changed'] ?? false)
                ? 'phase21.admin.rating_' . $status
                : 'phase21.admin.rating_unchanged');
        } else {
            flash_set('error', 'phase21.admin.rating_errors.' . (string) ($result['error'] ?? 'server'));
        }

        return $this->redirect(url('admin/instructor-ratings') . '?' . http_build_query([
            'status' => $back,
            'q'      => $backQuery !== '' ? $backQuery : null,
        ]));
    }

    public function activityLog(): Response
    {
        $page   = max(1, (int) Request::query('page', '1'));
        $action = strtolower(trim((string) Request::query('action', '')));
        $actor  = max(0, (int) Request::query('actor', '0'));
        $from   = $this->auditDate((string) Request::query('from', ''));
        $to     = $this->auditDate((string) Request::query('to', ''));

        $result = AdminAudit::page($page, AdminAudit::PER_PAGE, [
            'action' => $action,
            'actor'  => $actor,
            'from'   => $from,
            'to'     => $to,
        ]);

        return $this->privateView('admin.activity-log', [
            'seo'        => $this->seo(__('phase24.audit.title'), __('phase24.audit.lead')),
            'active'     => 'activity-log',
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => (array) ($result['pagination'] ?? []),
            'filters'    => (array) ($result['filters'] ?? []),
            'actions'    => (array) ($result['actions'] ?? []),
            'actors'     => (array) ($result['actors'] ?? []),
            'available'  => AdminAudit::available(),
            'bodyClass'  => 'page-admin page-admin-audit',
        ]);
    }

    private function auditDate(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $value) === 1) {
            [$day, $month, $year] = array_map('intval', explode('/', $value));
            if (checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }

            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            return $date !== false && $date->format('Y-m-d') === $value ? $value : '';
        }

        return '';
    }

    public function questions(): Response
    {
        $status = strtolower(trim((string) Request::query('status', 'open')));
        $page   = max(1, (int) Request::query('page', '1'));
        $result = Questions::adminPage($page, $status);

        return $this->privateView('admin.questions', [
            'seo'        => $this->seo(__('phase14.admin.questions_title'), __('phase14.admin.questions_lead')),
            'active'     => 'questions',
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => (array) ($result['pagination'] ?? []),
            'status'     => in_array($status, ['open', 'answered'], true) ? $status : 'open',
            'available'  => Questions::available(),
            'bodyClass'  => 'page-admin page-admin-questions',
        ]);
    }

    /** @param array<string, mixed> $data */
    private function privateView(string $view, array $data = [], int $status = 200): Response
    {
        return $this->view($view, $data, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
