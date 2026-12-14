<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Auth;
use App\Services\CourseCatalog;
use App\Services\Search;
use Throwable;

/**
 * Global search page and its JSON feed. Search is public; results never
 * include paid lesson bodies or private account data.
 */
final class SearchController extends Controller
{
    public function index(): Response
    {
        $query   = Search::normalizeQuery(Request::query('q', ''));
        $type    = Search::normalizeType(Request::query('type', 'all'));
        $page    = max(1, (int) Request::query('page', '1'));
        $filters = $this->filters($type);

        $viewerId = (int) (Auth::id() ?? 0);
        $result = Search::run($query, $filters, $page, $viewerId);

        if ($query !== '') {
            Search::remember($query);
        }

        return $this->publicView($this->view('search.index', [
            'seo'        => $this->seo(__('phase14.search.title'), __('phase14.search.lead'), 'noindex,follow'),
            'result'     => $result,
            'query'      => $query,
            'type'       => $type,
            'filters'    => $filters,
            'recent'     => Search::recent(),
            'levels'     => Search::LEVELS,
            'categories' => CourseCatalog::categories(),
            'signedIn'   => $viewerId > 0,
            'bodyClass'  => 'page-search',
        ]));
    }

    public function clearRecent(): Response
    {
        Search::clearRecent();

        return $this->redirect(url('search'));
    }

    public function data(): Response
    {
        try {
            $query   = Search::normalizeQuery(Request::query('q', ''));
            $type    = Search::normalizeType(Request::query('type', 'all'));
            $page    = max(1, (int) Request::query('page', '1'));
            $filters = $this->filters($type);
            $result  = Search::run($query, $filters, $page, (int) (Auth::id() ?? 0));

            if ($query !== '') {
                Search::remember($query);
            }

            $html = View::render('search._results', [
                'result' => $result,
                'query'  => $query,
                'type'   => $type,
                'filters'=> $filters,
            ]);

            return Response::json([
                'ok'   => true,
                'data' => [
                    'html'  => $html,
                    'count' => $this->total($result),
                    'empty' => (bool) $result['empty'],
                ],
            ])->withHeader('Cache-Control', 'no-store, private')
              ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        } catch (Throwable $exception) {
            return Response::json([
                'ok'    => false,
                'error' => ['code' => 'server', 'message' => __('phase14.search.error')],
            ], 500)->withHeader('Cache-Control', 'no-store, private');
        }
    }

    /**
     * @return array{type: string, category: string, level: string, price: string, duration: string}
     */
    private function filters(string $type): array
    {
        $category = strtolower(trim((string) Request::query('category', '')));
        $level    = strtolower(trim((string) Request::query('level', '')));
        $price    = strtolower(trim((string) Request::query('price', '')));
        $duration = strtolower(trim((string) Request::query('duration', '')));

        if ($category !== '' && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $category) !== 1) {
            $category = '';
        }

        if (!in_array($level, Search::LEVELS, true)) {
            $level = '';
        }

        if (!in_array($price, ['', 'free', 'paid'], true)) {
            $price = '';
        }

        if (!in_array($duration, ['', 'short', 'medium', 'long'], true)) {
            $duration = '';
        }

        return [
            'type'     => $type,
            'category' => $category,
            'level'    => $level,
            'price'    => $price,
            'duration' => $duration,
        ];
    }

    /**
     * @param array<string, mixed> $result
     */
    private function total(array $result): int
    {
        $total = 0;

        foreach ((array) ($result['groups'] ?? []) as $group) {
            $total += (int) ($group['total'] ?? 0);
        }

        return $total;
    }

    private function publicView(Response $response): Response
    {
        return $response->withHeader('Cache-Control', 'no-store, private');
    }
}
