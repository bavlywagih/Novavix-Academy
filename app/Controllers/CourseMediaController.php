<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Response;
use App\Services\AdminCourseContent;
use App\Services\AdminLearningPaths;
use App\Services\Auth;
use App\Services\OrderService;

/**
 * Streams private course media. No file under storage/private is exposed by
 * the web server; every request passes the same lesson/course access rules.
 */
final class CourseMediaController extends Controller
{
    /** @param array<string, string> $params */
    public function courseCover(array $params): Response
    {
        $courseId = $this->id($params, 'id');
        $asset = AdminCourseContent::coverForServing($courseId, (int) (Auth::id() ?? 0));

        return $asset === null
            ? $this->notFound()
            : $this->stream($asset['path'], $asset['mime'], $asset['name']);
    }

    /** @param array<string, string> $params */
    public function pathCover(array $params): Response
    {
        $pathId = $this->id($params, 'id');
        $asset = AdminLearningPaths::coverForServing($pathId, (int) (Auth::id() ?? 0));

        return $asset === null
            ? $this->notFound()
            : $this->stream($asset['path'], $asset['mime'], $asset['name']);
    }

    /** @param array<string, string> $params */
    public function lessonFile(array $params): Response
    {
        $asset = AdminCourseContent::lessonFileForServing(
            $this->id($params, 'id'),
            (int) (Auth::id() ?? 0)
        );

        return $asset === null
            ? $this->notFound()
            : $this->stream($asset['path'], $asset['mime'], $asset['name']);
    }

    /** @param array<string, string> $params */
    public function lessonThumb(array $params): Response
    {
        $asset = AdminCourseContent::lessonThumbForServing(
            $this->id($params, 'id'),
            (int) (Auth::id() ?? 0)
        );

        return $asset === null
            ? $this->notFound()
            : $this->stream($asset['path'], $asset['mime'], $asset['name']);
    }

    /**
     * Manual payment receipts are private: only the owning student and an
     * administrator with orders.review can stream one, and nothing is cached.
     *
     * @param array<string, string> $params
     */
    public function orderProof(array $params): Response
    {
        $actorId = (int) (Auth::id() ?? 0);
        $asset   = OrderService::proofForServing($this->id($params, 'id'), $actorId);

        if ($asset === null) {
            return $this->notFound();
        }

        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $asset['name']) ?: 'receipt';

        return Response::file($asset['path'], $asset['mime'])
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', 'inline; filename="' . $name . '"');
    }

    private function stream(string $path, string $mime, string $name): Response
    {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'file';

        return Response::file($path, $mime)
            ->withHeader('Cache-Control', 'private, max-age=300')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', 'inline; filename="' . $name . '"');
    }

    private function notFound(): Response
    {
        return Response::html('', 404)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @param array<string, string> $params */
    private function id(array $params, string $key): int
    {
        $value = (string) ($params[$key] ?? '');

        return preg_match('/^\d{1,10}$/', $value) === 1 ? (int) $value : 0;
    }
}
