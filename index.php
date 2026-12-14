<?php

declare(strict_types=1);

/**
 * Novavix Academy — single entry point.
 *
 * Responsibilities: bootstrapping, installation guard, locale resolution and
 * canonical redirects. Application logic lives in controllers and services.
 */

require __DIR__ . '/app/bootstrap.php';

use App\Core\Lang;
use App\Core\Locale;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;

if (!is_installed()) {
    header('Location: ' . base_url() . '/install.php', true, 302);
    exit;
}

$uri = Request::path();

// Direct hits to index.php are canonicalised.
if ($uri === '/index.php') {
    header('Location: ' . base_url() . '/', true, 302);
    exit;
}

// The site is Arabic-only. Old English URLs stay reachable: a browser
// navigation is permanently redirected to the equivalent Arabic page, and
// non-GET requests keep their method with a 308 so form posts are not lost.
if (preg_match('#^/en(?:/|$)#', $uri) === 1) {
    $rest  = substr($uri, 3);
    $rest  = $rest === '/' ? '' : $rest;
    $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
    $target = base_url() . '/ar' . $rest . ($query !== '' ? '?' . $query : '');
    $status = in_array(Request::method(), ['GET', 'HEAD'], true) ? 301 : 308;

    header('Location: ' . $target, true, $status);
    exit;
}

// Crawler endpoints stay at the site root (no locale prefix). Dispatch them
// before locale resolution so /robots.txt and /sitemap.xml are never redirected
// to a localized 404.
if ($uri === '/robots.txt' || $uri === '/sitemap.xml') {
    $router = new Router();
    require __DIR__ . '/app/routes.php';

    /** @var Response $response */
    $response = $router->dispatch(Request::method(), $uri);
    $response->send();
    exit;
}

[$locale, $rest] = Locale::split($uri);

if ($locale === null) {
    $target = '/ar' . ($uri === '/' ? '' : $uri);

    header('Location: ' . base_url() . $target, true, 302);
    exit;
}

// One canonical URL per page: no trailing slashes (except "/" itself).
$hadTrailingSlash = $uri !== '/' && substr($uri, -1) === '/';

if ($hadTrailingSlash) {
    $canonical = base_url() . '/' . $locale . ($rest === '/' ? '' : rtrim($rest, '/'));
    header('Location: ' . $canonical, true, 301);
    exit;
}

Locale::set($locale);
Lang::load();

$router = new Router();
require __DIR__ . '/app/routes.php';

/** @var Response $response */
$response = $router->dispatch(Request::method(), $rest);
$response->send();
