<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\AdminCourses;
use App\Services\PathCatalog;
use Throwable;

/**
 * Public learning-path pages: catalogue, filtered JSON feed and details.
 *
 * Everything is read-only and open to guests. Visibility (published path with
 * at least one published course) lives in PathCatalog, never in the template.
 */
final class PathsController extends Controller
{
    public function index(): Response
    {
        $filters = $this->filters();

        try {
            $result = PathCatalog::publicPaginate($filters);
        } catch (Throwable $exception) {
            Logger::error('paths.index_failed', ['message' => $exception->getMessage()]);

            return $this->catalogView($filters, [], $this->emptyPagination(), true, 500);
        }

        $pagination = $this->pagination($result);

        return $this->catalogView(
            $filters,
            (array) ($result['items'] ?? []),
            $pagination,
            false
        );
    }

    /**
     * JSON feed for in-page search, filters and pagination. The HTML fragment
     * is rendered by PHP so every string stays translated and escaped.
     */
    public function data(): Response
    {
        try {
            $filters = $this->filters();
            $result  = PathCatalog::publicPaginate($filters);

            if (($result['ok'] ?? false) !== true) {
                return $this->jsonError('server_error', __('paths.error_lead'), 500);
            }

            $pagination = $this->pagination($result);
            $query      = $this->queryState($filters, $pagination['page']);
            $items      = (array) ($result['items'] ?? []);
            $html       = View::render('paths._grid', [
                'items'      => $items,
                'pagination' => $pagination,
                'query'      => $query,
                'summary'    => $this->summary($pagination),
                'loadError'  => false,
            ]);

            return $this->json([
                'ok'   => true,
                'data' => [
                    'html'       => $html,
                    'items'      => $items,
                    'pagination' => $pagination,
                    'query'      => $query,
                ],
            ]);
        } catch (Throwable $exception) {
            Logger::error('paths.data_failed', ['message' => $exception->getMessage()]);

            return $this->jsonError('server_error', __('paths.error_lead'), 500);
        }
    }

    /** @param array<string, string> $params */
    public function show(array $params): Response
    {
        $slug = (string) ($params['slug'] ?? '');

        try {
            $result = PathCatalog::publicBySlug($slug);
        } catch (Throwable $exception) {
            Logger::error('paths.show_failed', [
                'slug'    => $slug,
                'message' => $exception->getMessage(),
            ]);

            return $this->privateResponse($this->abort(500, 'errors.500'));
        }

        if (($result['ok'] ?? false) !== true) {
            return $this->abort(404, 'errors.404');
        }

        $path    = (array) $result['path'];
        $courses = (array) $result['courses'];
        $seo     = $this->seo(
            (string) $path['title'],
            $path['summary'] !== '' ? (string) $path['summary'] : (string) __('paths.title'),
            'index,follow'
        );
        $seo['alternates'] = $this->alternates('paths/' . $path['slug']);
        $seo['image']      = $path['image_url'];

        return $this->publicResponse($this->view('paths.show', [
            'seo'       => $seo,
            'path'      => $path,
            'courses'   => $courses,
            'startUrl'  => $courses !== [] ? (string) $courses[0]['url'] : url('courses'),
            'bodyClass' => 'page-path-detail',
        ]));
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<int, array<string, mixed>> $items
     * @param array{page: int, per_page: int, total: int, pages: int} $pagination
     */
    private function catalogView(
        array $filters,
        array $items,
        array $pagination,
        bool $loadError,
        int $status = 200
    ): Response {
        $seo = $this->seo(
            (string) __('paths.title'),
            (string) __('paths.lead'),
            'index,follow'
        );
        $seo['alternates'] = $this->alternates('paths');

        return $this->publicResponse($this->view('paths.index', [
            'seo'        => $seo,
            'items'      => $items,
            'pagination' => $pagination,
            'query'      => $this->queryState($filters, $pagination['page']),
            'summary'    => $this->summary($pagination),
            'levels'     => $this->levelOptions(),
            'categories' => PathCatalog::categories(),
            'sorts'      => $this->sortOptions(),
            'loadError'  => $loadError,
            'bodyClass'  => 'page-paths',
        ], $status));
    }

    /**
     * @return array{search: string, level: string, category: string, sort: string, page: string}
     */
    private function filters(): array
    {
        return [
            'search'   => Request::query('q', ''),
            'level'    => Request::query('level', ''),
            'category' => Request::query('category', ''),
            'sort'     => Request::query('sort', ''),
            'page'     => Request::query('page', '1'),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{q: string, level: string, category: string, sort: string, page: int}
     */
    private function queryState(array $filters, int $page): array
    {
        $search = is_scalar($filters['search'] ?? null)
            ? mb_substr(trim((string) $filters['search']), 0, PathCatalog::MAX_SEARCH_LENGTH)
            : '';

        $level = is_scalar($filters['level'] ?? null)
            ? strtolower(trim((string) $filters['level']))
            : '';

        if (!in_array($level, AdminCourses::LEVELS, true)) {
            $level = '';
        }

        $category = is_scalar($filters['category'] ?? null)
            ? strtolower(trim((string) $filters['category']))
            : '';

        if ($category !== '' && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $category) !== 1) {
            $category = '';
        }

        $sort = is_scalar($filters['sort'] ?? null)
            ? strtolower(trim((string) $filters['sort']))
            : '';

        if (!in_array($sort, ['', 'default', 'newest'], true)) {
            $sort = '';
        }

        return [
            'q'        => $search,
            'level'    => $level,
            'category' => $category,
            'sort'     => $sort,
            'page'     => max(1, $page),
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
            'per_page' => max(1, (int) ($pagination['per_page'] ?? PathCatalog::PER_PAGE)),
            'total'    => max(0, (int) ($pagination['total'] ?? 0)),
            'pages'    => max(0, (int) ($pagination['pages'] ?? 0)),
        ];
    }

    /**
     * @return array{page: int, per_page: int, total: int, pages: int}
     */
    private function emptyPagination(): array
    {
        return ['page' => 1, 'per_page' => PathCatalog::PER_PAGE, 'total' => 0, 'pages' => 0];
    }

    /**
     * @param array{page: int, per_page: int, total: int, pages: int} $pagination
     */
    private function summary(array $pagination): string
    {
        if ($pagination['total'] === 0) {
            return '';
        }

        return (string) __('paths.summary', [
            'from'  => (($pagination['page'] - 1) * $pagination['per_page']) + 1,
            'to'    => min($pagination['total'], $pagination['page'] * $pagination['per_page']),
            'total' => $pagination['total'],
        ]);
    }

    /** @return array<int, array{value: string, label: string}> */
    private function levelOptions(): array
    {
        $options = [];

        foreach (AdminCourses::LEVELS as $level) {
            $options[] = [
                'value' => $level,
                'label' => (string) __('admin.courses.levels.' . $level),
            ];
        }

        return $options;
    }

    /** @return array<int, array{value: string, label: string}> */
    private function sortOptions(): array
    {
        return [
            ['value' => '', 'label' => (string) __('paths.sort_default')],
            ['value' => 'newest', 'label' => (string) __('paths.sort_newest')],
        ];
    }

    /** @return array<string, string> */
    private function alternates(string $path): array
    {
        return [
            'ar'        => url($path, 'ar'),
            'en'        => url($path, 'en'),
            'x-default' => url($path, 'ar'),
        ];
    }

    /** @param array<string, mixed> $data */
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

    private function publicResponse(Response $response): Response
    {
        return $response->withHeader('Cache-Control', 'no-store, private');
    }

    private function privateResponse(Response $response): Response
    {
        return $this->publicResponse($response)->withHeader('X-Robots-Tag', 'noindex, follow');
    }
}
