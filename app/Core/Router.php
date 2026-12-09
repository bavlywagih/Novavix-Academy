<?php

declare(strict_types=1);

namespace App\Core;

use App\Controllers\Controller;

/**
 * Small regex router. Patterns use {name} placeholders, e.g.
 *   /courses/{slug}
 * Handlers are "Controller@method" strings (App\Controllers namespace) or
 * any callable. Every handler receives the route parameters array.
 */
final class Router
{
    /** @var array<int, array{method: string, regex: string, handler: mixed, middleware: array<int, callable>}> */
    private array $routes = [];

    /** @var mixed */
    private $fallback = null;

    /**
     * @param mixed $handler
     * @param array<int, callable> $middleware
     */
    public function get(string $pattern, $handler, array $middleware = []): void
    {
        $this->add('GET', $pattern, $handler, $middleware);
    }

    /**
     * @param mixed $handler
     * @param array<int, callable> $middleware
     */
    public function post(string $pattern, $handler, array $middleware = []): void
    {
        $this->add('POST', $pattern, $handler, $middleware);
    }

    /**
     * @param mixed $handler
     * @param array<int, callable> $middleware
     */
    public function add(string $method, string $pattern, $handler, array $middleware = []): void
    {
        $this->routes[] = [
            'method'     => strtoupper($method),
            'regex'      => $this->compile($pattern),
            'handler'    => $handler,
            'middleware' => array_values($middleware),
        ];
    }

    /**
     * @param mixed $handler
     */
    public function fallback($handler): void
    {
        $this->fallback = $handler;
    }

    /**
     * @return Response
     */
    public function dispatch(string $method, string $path)
    {
        $path   = '/' . trim($path, '/');
        $method = strtoupper($method);

        // HTTP HEAD must behave like GET without a response body. Response::send
        // already suppresses the body for HEAD requests.
        if ($method === 'HEAD') {
            $method = 'GET';
        }

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            if (preg_match($route['regex'], $path, $matches) === 1) {
                $params = array_filter(
                    $matches,
                    static fn ($key) => is_string($key),
                    ARRAY_FILTER_USE_KEY
                );

                return $this->run($route['handler'], $params, $route['middleware']);
            }
        }

        return $this->run($this->fallback, []);
    }

    /**
     * @param mixed $handler
     * @param array<string, string> $params
     * @param array<int, callable> $middleware
     */
    private function run($handler, array $params, array $middleware = [])
    {
        $core = function () use ($handler, $params) {
            return $this->invoke($handler, $params);
        };

        foreach (array_reverse($middleware) as $layer) {
            if (!is_callable($layer)) {
                throw new \RuntimeException('Route middleware is not callable.');
            }

            $next = $core;
            $core = static function () use ($layer, $next, $params) {
                return $layer($params, $next);
            };
        }

        return $core();
    }

    /**
     * @param mixed $handler
     * @param array<string, string> $params
     */
    private function invoke($handler, array $params)
    {
        if (is_string($handler) && strpos($handler, '@') !== false) {
            [$class, $method] = explode('@', $handler, 2);
            $class = 'App\\Controllers\\' . $class;

            /** @var Controller $controller */
            $controller = new $class();

            return $controller->{$method}($params);
        }

        if (is_callable($handler)) {
            return $handler($params);
        }

        throw new \RuntimeException('Route handler is not callable.');
    }

    private function compile(string $pattern): string
    {
        $quoted = preg_quote($pattern, '~');

        // Restore {param} placeholders and convert them to named groups.
        $regex = preg_replace_callback(
            '~\\\\\{([a-zA-Z_][a-zA-Z0-9_]*)\\\\\}~',
            static fn (array $match): string => '(?P<' . $match[1] . '>[^/]+)',
            $quoted
        );

        return '~^' . $regex . '$~u';
    }
}
