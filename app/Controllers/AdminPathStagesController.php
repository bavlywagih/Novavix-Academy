<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\PathStages;
use Throwable;

/**
 * Phase 27 — learning path stages admin editor.
 */
final class AdminPathStagesController extends Controller
{
    /** @param array<string, string> $params */
    public function index(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }
        $pathId = (int) ($params['id'] ?? 0);
        $result = PathStages::adminData($actorId, $pathId);

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'forbidden');
            if ($reason === 'unavailable') {
                return $this->privateResponse($this->view('admin.learning-paths.stages', [
                    'seo'      => $this->seo(__('admin.path_stages.title'), __('admin.path_stages.lead')),
                    'supported'=> false,
                    'path'     => ['id' => $pathId, 'title' => '', 'slug' => ''],
                    'stages'   => [],
                    'courses'  => [],
                    'canManage'=> false,
                    'flash'    => flash_get(),
                    'bodyClass'=> 'page-admin page-admin-paths page-admin-path-stages',
                ]));
            }
            return $this->privateResponse($this->abort($reason === 'not_found' ? 404 : 403, $reason === 'not_found' ? 'errors.404' : 'errors.403'));
        }

        return $this->privateResponse($this->view('admin.learning-paths.stages', [
            'seo'       => $this->seo(__('admin.path_stages.title') . ' — ' . (string) $result['path']['title'], __('admin.path_stages.lead')),
            'supported' => true,
            'path'      => $result['path'],
            'stages'    => $result['stages'],
            'courses'   => $result['courses'],
            'canManage' => (bool) $result['can_manage'],
            'flash'     => flash_get(),
            'bodyClass' => 'page-admin page-admin-paths page-admin-path-stages',
        ]));
    }

    /** @param array<string, string> $params */
    public function save(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }
        $pathId = (int) ($params['id'] ?? 0);
        $stageId = (int) Request::post('stage_id', 0);
        $raw = Request::post('course_ids', []);
        $courseIds = [];
        if (is_array($raw)) {
            foreach ($raw as $cid) {
                $cid = (int) $cid;
                if ($cid > 0) {
                    $courseIds[] = $cid;
                }
            }
        }

        try {
            $result = PathStages::saveStage($actorId, $pathId, $stageId, [
                'title'          => (string) Request::post('title', ''),
                'description'    => (string) Request::post('description', ''),
                'target_skills'  => (string) Request::post('target_skills', ''),
                'prerequisites'  => (string) Request::post('prerequisites', ''),
                'sort_order'     => (int) Request::post('sort_order', 0),
                'is_published'   => Request::post('is_published', '0'),
                'course_ids'     => $courseIds,
            ]);
        } catch (Throwable $exception) {
            $result = ['ok' => false, 'reason' => 'failed'];
        }

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['reason'] ?? 'failed');
            $key = match ($reason) {
                'forbidden' => 'admin.path_stages.flash.forbidden',
                'not_found' => 'admin.path_stages.flash.not_found',
                'unavailable' => 'admin.path_stages.flash.unavailable',
                'validation' => 'admin.path_stages.flash.invalid',
                default => 'admin.path_stages.flash.failed',
            };
            flash_set('error', $key);
        } else {
            flash_set('success', $stageId > 0 ? 'admin.path_stages.flash.updated' : 'admin.path_stages.flash.created');
        }

        return $this->redirect(url('admin/learning-paths/' . $pathId . '/stages'));
    }

    /** @param array<string, string> $params */
    public function delete(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }
        $pathId = (int) ($params['id'] ?? 0);
        $stageId = (int) ($params['stageId'] ?? 0);
        try {
            $result = PathStages::deleteStage($actorId, $pathId, $stageId);
        } catch (Throwable $exception) {
            $result = ['ok' => false, 'reason' => 'failed'];
        }
        flash_set(($result['ok'] ?? false) === true ? 'success' : 'error',
            ($result['ok'] ?? false) === true ? 'admin.path_stages.flash.deleted' : 'admin.path_stages.flash.failed');
        return $this->redirect(url('admin/learning-paths/' . $pathId . '/stages'));
    }

    /** @param array<string, string> $params */
    public function move(array $params): Response
    {
        $actorId = Auth::id();
        if ($actorId === null) {
            return $this->redirect(url('login'));
        }
        $pathId = (int) ($params['id'] ?? 0);
        $stageId = (int) ($params['stageId'] ?? 0);
        $direction = (string) Request::post('direction', 'up');
        try {
            PathStages::moveStage($actorId, $pathId, $stageId, $direction);
        } catch (Throwable $exception) {
            // Redirect with the current order; nothing partial is expected.
        }
        return $this->redirect(url('admin/learning-paths/' . $pathId . '/stages'));
    }

    private function privateResponse(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
