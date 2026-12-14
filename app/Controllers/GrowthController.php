<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\Achievements;
use App\Services\Auth;
use App\Services\CodeLab;
use App\Services\Goals;
use App\Services\LearningTimeline;
use App\Services\Notifications;
use App\Services\Study;
use Throwable;

/**
 * Student growth area: workspace, notifications, achievements and weekly
 * goals. Every read and write uses the session user; no route accepts a
 * student id.
 */
final class GrowthController extends Controller
{
    public function workspace(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $userId = (int) $user['id'];
        $goal   = Goals::current($userId);
        $notifications = Notifications::page($userId, 1, 5);
        $achievements  = Achievements::forUser($userId);
        $earned        = array_values(array_filter(
            $achievements,
            static fn (array $row): bool => (bool) ($row['earned'] ?? false)
        ));

        try {
            $lab = CodeLab::summary($userId);
        } catch (Throwable $exception) {
            $lab = ['available' => false, 'projects' => 0];
        }

        return $this->privateView('student.workspace', [
            'seo'          => $this->seo(__('phase14.workspace.title'), __('phase14.workspace.lead')),
            'active'       => 'workspace',
            'lastLessons'  => Study::lastLessons($userId, 5),
            'history'      => Study::lastLessons($userId, 10),
            'notes'        => Study::notes($userId, 20),
            'bookmarks'    => Study::bookmarks($userId, 30),
            'resources'    => Study::resources($userId, 10),
            'lessons'      => Study::enrolledLessons($userId),
            'goal'         => $goal,
            'goalProgress' => Goals::progress($userId, $goal),
            'achievements' => array_slice($earned, 0, 4),
            'earnedCount'  => Achievements::earnedCount($userId),
            'notifications'=> (array) ($notifications['items'] ?? []),
            'unread'       => (int) ($notifications['unread'] ?? 0),
            'lab'          => $lab,
            'bodyClass'    => 'page-student page-student-workspace',
        ]);
    }

    public function notifications(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $page   = (int) Request::query('page', '1');
        $type   = strtolower(trim((string) Request::query('type', '')));
        $status = strtolower(trim((string) Request::query('status', 'all')));
        if (!in_array($status, ['all', 'unread', 'read'], true)) {
            $status = 'all';
        }

        if (preg_match('/^[a-z0-9_]{1,40}$/', $type) !== 1) {
            $type = '';
        }

        try {
            Notifications::syncDueSoon((int) $user['id']);
        } catch (Throwable $ignored) {
            // Reminder generation is best-effort and never blocks the page.
        }

        $result = Notifications::page((int) $user['id'], $page, Notifications::PER_PAGE, [
            'type'   => $type,
            'status' => $status,
        ]);

        return $this->privateView('student.notifications', [
            'seo'        => $this->seo(__('phase14.notifications.title'), __('phase14.notifications.lead')),
            'active'     => 'notifications',
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => (array) ($result['pagination'] ?? []),
            'unread'     => (int) ($result['unread'] ?? 0),
            'types'      => (array) ($result['types'] ?? []),
            'type'       => (string) ($result['type'] ?? ''),
            'status'     => (string) ($result['status'] ?? 'all'),
            'bodyClass'  => 'page-student page-student-notifications',
        ]);
    }

    public function activity(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $filter = LearningTimeline::normalizeFilter((string) Request::query('type', 'all'));
        $page   = max(1, (int) Request::query('page', '1'));
        $result = LearningTimeline::page((int) $user['id'], $filter, $page);

        return $this->privateView('student.activity', [
            'seo'        => $this->seo(__('phase24.timeline.title'), __('phase24.timeline.lead')),
            'active'     => 'activity',
            'items'      => (array) ($result['items'] ?? []),
            'pagination' => (array) ($result['pagination'] ?? []),
            'filter'     => (string) ($result['filter'] ?? 'all'),
            'summary'    => (array) ($result['summary'] ?? []),
            'filters'    => LearningTimeline::FILTERS,
            'available'  => LearningTimeline::available(),
            'bodyClass'  => 'page-student page-student-activity',
        ]);
    }

    public function readNotification(array $params): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $id = (int) ($params['id'] ?? 0);

        if ($id > 0) {
            Notifications::markRead((int) $user['id'], $id);
        }

        return $this->redirect(url('student/notifications'));
    }

    public function readAll(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        Notifications::markAllRead((int) $user['id']);
        flash_set('success', 'phase14.notifications.all_read');

        return $this->redirect(url('student/notifications'));
    }

    public function deleteNotification(array $params): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $id = (int) ($params['id'] ?? 0);

        if ($id > 0) {
            Notifications::delete((int) $user['id'], $id);
            flash_set('success', 'phase14.notifications.deleted');
        }

        return $this->redirect(url('student/notifications'));
    }

    public function achievements(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        return $this->privateView('student.achievements', [
            'seo'       => $this->seo(__('phase14.achievements.title'), __('phase14.achievements.lead')),
            'active'    => 'achievements',
            'items'     => Achievements::forUser((int) $user['id']),
            'earned'    => Achievements::earnedCount((int) $user['id']),
            'bodyClass' => 'page-student page-student-achievements',
        ]);
    }

    public function goals(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $goal = Goals::current((int) $user['id']);

        return $this->privateView('student.goals', [
            'seo'        => $this->seo(__('phase14.goals.title'), __('phase14.goals.lead')),
            'active'     => 'goals',
            'goal'       => $goal,
            'progress'   => Goals::progress((int) $user['id'], $goal),
            'history'    => Goals::history((int) $user['id']),
            'bodyClass'  => 'page-student page-student-goals',
        ]);
    }

    public function saveGoal(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $result = Goals::save(
            (int) $user['id'],
            Request::post('weekly_minutes', '0'),
            Request::post('weekly_lessons', '0')
        );

        if (($result['ok'] ?? false) !== true) {
            flash_set('error', 'phase14.goals.errors.' . (string) ($result['error'] ?? 'server'));

            return $this->redirect(url('student/goals'));
        }

        flash_set('success', 'phase14.goals.saved');

        return $this->redirect(url('student/goals'));
    }

    public function updateGoal(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $result = Goals::update(
            (int) $user['id'],
            Request::post('weekly_minutes', '0'),
            Request::post('weekly_lessons', '0')
        );

        if (($result['ok'] ?? false) !== true) {
            flash_set('error', 'phase14.goals.errors.' . (string) ($result['error'] ?? 'server'));

            return $this->redirect(url('student/goals'));
        }

        flash_set('success', 'phase14.goals.updated');

        return $this->redirect(url('student/goals'));
    }

    public function stopGoal(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        Goals::stop((int) $user['id']);
        flash_set('success', 'phase14.goals.stopped');

        return $this->redirect(url('student/goals'));
    }

    public function addNote(): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        $result = Study::addNote(
            (int) $user['id'],
            (int) Request::post('lesson_id', 0),
            Request::post('body', '')
        );

        flash_set(
            ($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true
                ? 'phase14.workspace.note_saved'
                : 'phase14.workspace.errors.' . (string) ($result['error'] ?? 'server')
        );

        return $this->redirect(url('student/workspace') . '#notes');
    }

    public function deleteNote(array $params): Response
    {
        $user = $this->student();

        if ($user === null) {
            return $this->redirect(url('login'));
        }

        if (Study::deleteNote((int) $user['id'], (int) ($params['id'] ?? 0))) {
            flash_set('success', 'phase14.workspace.note_deleted');
        }

        return $this->redirect(url('student/workspace') . '#notes');
    }

    public function toggleBookmark(): Response
    {
        $user = $this->student();

        if ($user === null) {
            if (Request::isAjax()) {
                return $this->json(['ok' => false, 'error' => __('student.errors.guest')], 401);
            }

            return $this->redirect(url('login'));
        }

        $result = Study::toggleBookmark((int) $user['id'], (int) Request::post('lesson_id', 0));

        if (Request::isAjax()) {
            return $this->json([
                'ok'         => (bool) ($result['ok'] ?? false),
                'bookmarked' => (bool) ($result['bookmarked'] ?? false),
                'message'    => (bool) ($result['bookmarked'] ?? false)
                    ? __('phase14.workspace.bookmarked')
                    : __('phase14.workspace.unbookmarked'),
            ], ($result['ok'] ?? false) ? 200 : 422);
        }

        if (($result['ok'] ?? false) === true) {
            flash_set('success', (bool) $result['bookmarked']
                ? 'phase14.workspace.bookmarked'
                : 'phase14.workspace.unbookmarked');
        }

        return $this->redirect(url('student/workspace') . '#bookmarks');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function student(): ?array
    {
        $user = Auth::user();

        if ($user === null) {
            return null;
        }

        if (!in_array((string) ($user['role_name'] ?? ''), ['student', 'instructor', 'admin', 'super_admin'], true)) {
            return null;
        }

        return $user;
    }

    /** @param array<string, mixed> $data */
    private function privateView(string $view, array $data = [], int $status = 200): Response
    {
        return $this->view($view, $data, $status)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function json(array $data, int $status = 200): Response
    {
        return Response::json($data, $status)
            ->withHeader('Cache-Control', 'no-store, private');
    }
}
