<?php

declare(strict_types=1);

/**
 * Explicit, test-only actor bypass.
 *
 * Requiring this file is the only way to define NV_ADMIN_TEST_ACTOR_BYPASS.
 * It is intentionally outside the application autoloader and refuses to run
 * unless every isolation condition holds:
 *
 *   - CLI process
 *   - app.env=testing
 *   - the current database name matches ^[a-z][a-z0-9_]*_test$
 *   - NV_CONFIG_FILE resolves exactly to config/config.test.php
 *
 * If any check fails the file throws before defining the constant. Production
 * requests (web SAPIs) cannot reach this file successfully, and a production
 * CLI process using config.local.php or the live database is rejected.
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('The administrative test bypass is CLI-only.');
}

require_once __DIR__ . '/../bootstrap.php';

use App\Core\Config;
use App\Core\Database;

if ((string) Config::get('app.env') !== 'testing') {
    throw new RuntimeException('The administrative test bypass requires app.env=testing.');
}

$databaseName = Database::databaseName();

if (!is_string($databaseName)
    || preg_match('/^[a-z][a-z0-9_]*_test$/', $databaseName) !== 1
) {
    throw new RuntimeException('The administrative test bypass requires a *_test database.');
}

$selectedConfig = getenv('NV_CONFIG_FILE');
$selectedPath   = is_string($selectedConfig) ? realpath($selectedConfig) : false;
$testPath       = realpath(NV_BASE_PATH . '/config/config.test.php');

if ($selectedPath === false
    || $testPath === false
    || $selectedPath !== $testPath
) {
    throw new RuntimeException(
        'The administrative test bypass requires config/config.test.php.'
    );
}

if (defined('NV_ADMIN_TEST_ACTOR_BYPASS')) {
    if (constant('NV_ADMIN_TEST_ACTOR_BYPASS') !== true) {
        throw new RuntimeException('NV_ADMIN_TEST_ACTOR_BYPASS is defined with an invalid value.');
    }

    return;
}

define('NV_ADMIN_TEST_ACTOR_BYPASS', true);
