<?php

declare(strict_types=1);

/**
 * Isolated test configuration.
 *
 * Loaded only by CLI test runners and the local PHP test server through the
 * NV_CONFIG_FILE environment variable. It reuses the local database
 * credentials but always points at a dedicated *_test database, so tests can
 * never mutate real user data.
 *
 * No credentials are stored in this file.
 */

$local = require __DIR__ . '/config.local.php';

if (!is_array($local)) {
    throw new RuntimeException('config.local.php must return an array.');
}

$local['app']['env']   = 'testing';
$local['app']['debug'] = true;
$local['app']['url']   = getenv('NV_TEST_URL') ?: 'http://127.0.0.1:8099';

$local['db']['name'] = getenv('NV_TEST_DB_NAME') ?: 'novavix_academy_test';

return $local;
