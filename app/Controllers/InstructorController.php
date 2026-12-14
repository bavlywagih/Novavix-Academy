<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\Analytics;
use App\Services\Announcements;
use App\Services\Auth;
use App\Services\InstructorProfile;
use App\Services\InstructorRatings;
use App\Services\LearningInsights;
use Throwable;

/**
 * Public instructor profile, instructor dashboard, profile editor and
 * per-course announcement management.
 */
final class InstructorController extends Controller
{
    /** @param array<string, string> $params */
    public function show(array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);

        if ($id <= 0) {
            return $this->abort(404, 'errors.404');
        }

        $profile = InstructorProfile::find($id);

        if ($profile === null) {
            return $this->abort(404, 'errors.404');
        }

        $headline = InstructorProfile::available()
            ? (string) ($profile['profile']['headline_ar'] ?? '')
            : '';

        $seo = $this->seo(
            (string) $profile['name'],
            $headline !== '' ? $headline : (string) $profile['bio'],
            'index,follow'
        );

        $viewer = Auth::user();
        $viewerId = (int) ($viewer['id'] ?? 0);
        $ratingsAvailable = InstructorRatings::available();
        $canRate = $ratingsAvailable && $viewerId > 0
            ? InstructorRatings::canRate($viewerId, $id)
            : false;

        $response = $this->view('instructor.show', [
            'seo'            => $seo,
            'profile'        => $profile,
            'headline'       => $headline,
            'ratingsAvailable' => $ratingsAvailable,
            'instructorRatingSummary' => $ratingsAvailable ? InstructorRatings::summary($id) : null,
            'instructorRatings'       => $ratingsAvailable ? InstructorRatings::recent($id) : [],
            'ownInstructorRating'     => $canRate ? InstructorRatings::own($viewerId, $id) : null,
            'canRateInstructor'       => $canRate,
            'bodyClass'      => 'page-instructor',
        ]);

        return $response->withHeader(
            'Cache-Control',
            $viewerId > 0 ? 'no-store, private' : 'public, max-age=300'
        );
    }

    /** @param array<string, string> $params */
    public function rate(array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $viewer = Auth::user();

        if ($viewer === null) {
            return $this->redirect(url('login'));
        }

        if ($id <= 0 || !InstructorRatings::available()) {
            return $this->abort(404, 'errors.404');
        }

        $result = InstructorRatings::save(
            (int) $viewer['id'],
            $id,
            Request::post('rating', 0),
            (string) Request::post('body', '')
        );

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase21.instructor_rating.saved'
                : 'phase21.instructor_rating.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->redirect(url('instructors/' . $id) . '#instructor-ratings');
    }

    public function dashboard(): Response
    {
        $user = $this->instructor();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $data = Analytics::instructor((int) $user['id']);

        return $this->privateView('instructor.dashboard', [
            'seo'        => $this->seo(__('phase14.instructor.title'), __('phase14.instructor.lead')),
            'active'     => 'instructor',
            'report'     => $data,
            'insights'   => LearningInsights::forInstructor((int) $user['id']),
            'name'       => trim((string) $user['first_name'] . ' ' . (string) $user['last_name']),
            'bodyClass'  => 'page-instructor page-instructor-dashboard',
        ]);
    }

    /** @param array<string, string> $params */
    public function student(array $params): Response
    {
        $user = $this->instructor();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $studentId = (string) ($params['id'] ?? '');

        if (preg_match('/^\d{1,10}$/', $studentId) !== 1) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $detail = LearningInsights::instructorStudent((int) $user['id'], (int) $studentId);

        if ($detail === null) {
            return $this->privateResponse($this->abort(404, 'errors.404'));
        }

        $name = trim((string) $detail['student']['first_name'] . ' ' . (string) $detail['student']['last_name']);

        return $this->privateView('instructor.student', [
            'seo'        => $this->seo(__('phase14.instructor.student.title'), __('phase14.instructor.student.lead')),
            'active'     => 'instructor',
            'detail'     => $detail,
            'studentName'=> $name,
            'bodyClass'  => 'page-instructor page-instructor-student',
        ]);
    }

    public function profile(): Response
    {
        $user = $this->instructor();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        return $this->profileView((int) $user['id']);
    }

    public function updateProfile(): Response
    {
        $user = $this->instructor();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $result = InstructorProfile::save((int) $user['id'], [
            'headline_ar'    => (string) Request::post('headline_ar', ''),
            'specialties_ar' => (string) Request::post('specialties_ar', ''),
            'experience_ar'  => (string) Request::post('experience_ar', ''),
        ]);

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.instructor.saved'
                : 'phase14.instructor.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->redirect(url('instructor/profile'));
    }

    /** @param array<string, string> $params */
    public function announcements(array $params): Response
    {
        $user = $this->instructor();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $courseId = (int) ($params['id'] ?? 0);

        if (!Announcements::canManage($courseId, $user)) {
            return $this->abort(403, 'errors.403')
                ->withHeader('Cache-Control', 'no-store, private');
        }

        try {
            $course = Database::fetch(
                'SELECT id, slug, title_ar FROM nv_courses WHERE id = ?',
                [$courseId]
            );
        } catch (Throwable $exception) {
            $course = null;
        }

        if ($course === null) {
            return $this->abort(404, 'errors.404');
        }

        $title = (string) $course['title_ar'];

        return $this->privateView('instructor.announcements', [
            'seo'        => $this->seo(__('phase14.announcements.manage_title'), $title),
            'active'     => 'instructor',
            'course'     => [
                'id'    => (int) $course['id'],
                'slug'  => (string) $course['slug'],
                'title' => $title,
            ],
            'items'      => Announcements::forCourse($courseId, true, 100),
            'bodyClass'  => 'page-instructor page-instructor-announcements',
        ]);
    }

    private function profileView(int $userId): Response
    {
        $own = InstructorProfile::own($userId);

        if ($own === null) {
            return $this->redirect(url('login'));
        }

        return $this->privateView('instructor.profile', [
            'seo'        => $this->seo(__('phase14.instructor.profile_title'), __('phase14.instructor.profile_lead')),
            'active'     => 'instructor',
            'own'        => $own,
            'available'  => InstructorProfile::available(),
            'bodyClass'  => 'page-instructor page-instructor-profile',
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function instructor(): ?array
    {
        $user = Auth::user();

        if ($user === null) {
            return null;
        }

        return in_array((string) ($user['role_name'] ?? ''), ['instructor', 'admin', 'super_admin'], true)
            ? $user
            : null;
    }

    /** @param array<string, mixed> $data */
    private function privateView(string $view, array $data = [], int $status = 200): Response
    {
        return $this->privateResponse($this->view($view, $data, $status));
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
