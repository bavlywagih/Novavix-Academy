<?php

declare(strict_types=1);

/**
 * CLI test bootstrap.
 *
 * Every test runner includes this file instead of app/bootstrap.php directly.
 * It selects config/config.test.php (a dedicated *_test database) and refuses
 * to continue if the connection is not isolated.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$root = dirname(__DIR__);
$testConfig = $root . '/config/config.test.php';

if (!is_file($testConfig)) {
    fwrite(STDERR, "Missing config/config.test.php.\n");
    exit(1);
}

putenv('NV_CONFIG_FILE=' . $testConfig);

require $root . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;

if ((string) Config::get('app.env') !== 'testing') {
    throw new RuntimeException('Tests must run with app.env=testing.');
}

$database = (string) Database::databaseName();

if (!str_ends_with($database, '_test')) {
    throw new RuntimeException('Refusing to run tests against a non-test database.');
}

if ($database !== (string) Config::get('db.name')) {
    throw new RuntimeException('Test database mismatch.');
}
