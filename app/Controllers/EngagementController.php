<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\AdminCourses;
use App\Services\Announcements;
use App\Services\Auth;
use App\Services\Questions;
use App\Services\RateLimiter;
use App\Services\Reviews;
use Throwable;

/**
 * Public course feedback (reviews, questions and instructor answers) and
 * announcement management. Ownership and enrollment checks live in the
 * services; this controller only resolves the session user and the course.
 */
final class EngagementController extends Controller
{
    public function saveReview(array $params): Response
    {
        $user = $this->user();
        $slug = $this->slug($params);

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $course = $this->course($slug);

        if ($course === null) {
            return $this->abort(404, 'errors.404');
        }

        if (!$this->throttle('review_save', (int) $user['id'], 6, 20, 60)) {
            flash_set('error', 'phase14.common.rate_limited');

            return $this->back($slug, 'reviews');
        }

        $result = Reviews::save(
            (int) $user['id'],
            (int) $course['id'],
            Request::post('rating', 0),
            Request::post('body', '')
        );

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.reviews.saved'
                : 'phase14.reviews.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->back($slug, 'reviews');
    }

    public function deleteReview(array $params): Response
    {
        $user = $this->user();
        $slug = $this->slugFromPost();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $result = Reviews::remove((int) $user['id'], (int) ($params['id'] ?? 0));

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.reviews.deleted'
                : 'phase14.reviews.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->back($slug, 'reviews');
    }

    public function reportReview(array $params): Response
    {
        $user = $this->user();
        $slug = $this->slugFromPost();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        if (!$this->throttle('review_report', (int) $user['id'], 10, 30, 60)) {
            flash_set('error', 'phase14.common.rate_limited');

            return $this->back($slug, 'reviews');
        }

        $result = Reviews::report(
            (int) $user['id'],
            (int) ($params['id'] ?? 0),
            Request::post('reason', '')
        );

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.reviews.reported'
                : 'phase14.reviews.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->back($slug, 'reviews');
    }

    /**
     * Official answer of the course owner (or an admin) to a student review.
     * The service re-checks ownership, so the coarse route role gate is only a
     * first filter and never the authority.
     */
    public function replyReview(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $slug     = $this->slugFromPost();
        $reviewId = (int) ($params['id'] ?? 0);

        if (!$this->throttle('review_reply', (int) $user['id'], 20, 60, 60)) {
            flash_set('error', 'phase14.common.rate_limited');

            return $this->returnAfterReply($slug, $user);
        }

        $result = Reviews::saveReply($user, $reviewId, (string) Request::post('body', ''));
        $ok     = ($result['ok'] ?? false) === true;

        flash_set(
            $ok ? 'success' : 'error',
            $ok
                ? (($result['created'] ?? false) === true
                    ? 'phase21.reviews.reply_saved'
                    : 'phase21.reviews.reply_updated')
                : 'phase21.reviews.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->returnAfterReply($slug, $user);
    }

    public function deleteReply(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $slug     = $this->slugFromPost();
        $reviewId = (int) ($params['id'] ?? 0);

        $result = Reviews::deleteReply($user, $reviewId);
        $ok     = ($result['ok'] ?? false) === true;

        flash_set(
            $ok ? 'success' : 'error',
            $ok
                ? 'phase21.reviews.reply_deleted'
                : 'phase21.reviews.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->returnAfterReply($slug, $user);
    }

    public function askQuestion(array $params): Response
    {        $user = $this->user();
        $slug = $this->slug($params);

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $course = $this->course($slug);

        if ($course === null) {
            return $this->abort(404, 'errors.404');
        }

        if (!$this->throttle('question_ask', (int) $user['id'], 8, 30, 60)) {
            flash_set('error', 'phase14.common.rate_limited');

            return $this->back($slug, 'questions');
        }

        $result = Questions::ask(
            (int) $user['id'],
            (int) $course['id'],
            Request::post('lesson_id', 0),
            Request::post('body', '')
        );

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.questions.asked'
                : 'phase14.questions.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->back($slug, 'questions');
    }

    public function answerQuestion(array $params): Response
    {
        $user = $this->user();
        $slug = $this->slugFromPost();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        if (!$this->throttle('question_answer', (int) $user['id'], 40, 80, 60)) {
            flash_set('error', 'phase14.common.rate_limited');

            return $this->back($slug, 'questions');
        }

        $result = Questions::answer(
            (int) ($params['id'] ?? 0),
            $user,
            Request::post('body', '')
        );

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.questions.answered'
                : 'phase14.questions.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->back($slug, 'questions');
    }

    public function deleteQuestion(array $params): Response
    {
        $user = $this->user();
        $slug = $this->slugFromPost();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $result = Questions::deleteOwn((int) $user['id'], (int) ($params['id'] ?? 0));

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.questions.deleted'
                : 'phase14.questions.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->back($slug, 'questions');
    }

    public function createAnnouncement(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $courseId = (int) ($params['id'] ?? 0);
        $result   = Announcements::create($courseId, $user, Request::post('announcement', []));

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.announcements.created'
                : 'phase14.announcements.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->redirect(url('instructor/courses/' . $courseId . '/announcements'));
    }

    public function updateAnnouncement(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $id       = (int) ($params['id'] ?? 0);
        $courseId = (int) Request::post('course_id', 0);
        $result   = Announcements::update($id, $user, Request::post('announcement', []));

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.announcements.updated'
                : 'phase14.announcements.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->redirect(url('instructor/courses/' . $courseId . '/announcements'));
    }

    public function deleteAnnouncement(array $params): Response
    {
        $user = $this->user();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $id       = (int) ($params['id'] ?? 0);
        $courseId = (int) Request::post('course_id', 0);
        $result   = Announcements::delete($id, $user);

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.announcements.deleted'
                : 'phase14.announcements.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->redirect(url('instructor/courses/' . $courseId . '/announcements'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function user(): ?array
    {
        return Auth::user();
    }

    /**
     * @param array<string, string> $params
     */
    private function slug(array $params): string
    {
        $slug = strtolower((string) ($params['slug'] ?? ''));

        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1 ? $slug : '';
    }

    private function slugFromPost(): string
    {
        $slug = strtolower(trim((string) Request::post('slug', '')));

        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1 ? $slug : '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function course(string $slug): ?array
    {
        if ($slug === '') {
            return null;
        }

        try {
            $result = AdminCourses::publicBySlug($slug);
        } catch (Throwable $exception) {
            return null;
        }

        return ($result['ok'] ?? false) === true ? (array) $result['course'] : null;
    }

    private function throttle(string $bucket, int $userId, int $perUser, int $perIp, int $minutes): bool
    {
        try {
            return RateLimiter::hit(
                'phase14.' . $bucket,
                'u' . $userId,
                Request::ip(),
                $perUser,
                $perIp,
                $minutes
            );
        } catch (Throwable $exception) {
            return true;
        }
    }

    private function back(string $slug, string $fragment = ''): Response
    {
        $target = $slug === '' ? url('courses') : url('courses/' . $slug);

        if ($fragment !== '') {
            $target .= '#' . $fragment;
        }

        return $this->redirect($target);
    }

    /**
     * Replies are posted from two places: the public course page (course owner)
     * and the moderation table (admin). Only these two fixed targets are ever
     * used, so the referer is never trusted as a redirect source.
     *
     * @param array<string, mixed> $user
     */
    private function returnAfterReply(string $slug, array $user): Response
    {
        $isAdmin = in_array((string) ($user['role_name'] ?? ''), ['super_admin', 'admin'], true);

        if ($isAdmin && (string) Request::post('from', '') === 'admin') {
            return $this->redirect(url('admin/reviews'));
        }

        return $this->back($slug, 'reviews');
    }
}
