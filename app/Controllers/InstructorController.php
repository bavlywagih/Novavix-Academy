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
            ? (locale() === 'ar'
                ? (string) ($profile['profile']['headline_ar'] ?? '')
                : ((string) ($profile['profile']['headline_en'] ?? '') !== ''
                    ? (string) $profile['profile']['headline_en']
                    : (string) ($profile['profile']['headline_ar'] ?? '')))
            : '';

        $seo = $this->seo(
            (string) $profile['name'],
            $headline !== '' ? $headline : (string) $profile['bio'],
            'index,follow'
        );
        $seo['alternates'] = [
            'ar' => url('instructors/' . $id, 'ar'),
            'en' => url('instructors/' . $id, 'en'),
        ];

        return $this->view('instructor.show', [
            'seo'       => $seo,
            'profile'   => $profile,
            'headline'  => $headline,
            'bodyClass' => 'page-instructor',
        ])->withHeader('Cache-Control', 'public, max-age=300');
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
            'headline_en'    => (string) Request::post('headline_en', ''),
            'specialties_ar' => (string) Request::post('specialties_ar', ''),
            'specialties_en' => (string) Request::post('specialties_en', ''),
            'experience_ar'  => (string) Request::post('experience_ar', ''),
            'experience_en'  => (string) Request::post('experience_en', ''),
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
                'SELECT id, slug, title_ar, title_en FROM nv_courses WHERE id = ?',
                [$courseId]
            );
        } catch (Throwable $exception) {
            $course = null;
        }

        if ($course === null) {
            return $this->abort(404, 'errors.404');
        }

        $title = locale() === 'ar'
            ? (string) $course['title_ar']
            : ((string) $course['title_en'] !== '' ? (string) $course['title_en'] : (string) $course['title_ar']);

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
