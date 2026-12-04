<?php

declare(strict_types=1);

/**
 * Route table. Paths are locale-free; the locale prefix is stripped by
 * index.php before dispatch. Admin routes arrive in Phase 1 and live under
 * a separate, locale-independent /admin prefix.
 */

use App\Core\Router;

/** @var Router $router */

$router->get('/', 'SiteController@home');
$router->get('/skeleton', 'DevController@index');
$router->post('/skeleton/csrf', 'DevController@testCsrf');

$router->fallback('SiteController@notFound');
