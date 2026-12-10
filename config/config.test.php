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

$testUrl = getenv('NV_TEST_URL');

if (!is_string($testUrl) || $testUrl === '') {
    $testUrl = 'http://127.0.0.1:8099';
}

$urlParts = parse_url($testUrl);

if (!is_array($urlParts)
    || strtolower((string) ($urlParts['scheme'] ?? '')) !== 'http'
    || !in_array(strtolower((string) ($urlParts['host'] ?? '')), ['127.0.0.1', 'localhost'], true)
    || (int) ($urlParts['port'] ?? 0) !== 8099
    || !in_array((string) ($urlParts['path'] ?? ''), ['', '/'], true)
    || isset($urlParts['user'])
    || isset($urlParts['pass'])
    || isset($urlParts['query'])
    || isset($urlParts['fragment'])
) {
    throw new RuntimeException('Unsafe NV_TEST_URL; use http://127.0.0.1:8099 or http://localhost:8099.');
}

$local['app']['url'] = rtrim($testUrl, '/');

$testName = getenv('NV_TEST_DB_NAME');

if (!is_string($testName) || $testName === '') {
    $testName = 'novavix_academy_test';
}

if (preg_match('/^[a-z][a-z0-9_]*_test$/', $testName) !== 1) {
    throw new RuntimeException('Unsafe NV_TEST_DB_NAME; it must match ^[a-z][a-z0-9_]*_test$.');
}

$local['db']['name'] = $testName;

$labName = getenv('NV_TEST_LAB_DB_NAME');

if (!is_string($labName) || $labName === '') {
    $labName = 'novavix_academy_lab_test';
}

if (preg_match('/^[a-z][a-z0-9_]*_test$/', $labName) !== 1) {
    throw new RuntimeException('Unsafe NV_TEST_LAB_DB_NAME; it must match ^[a-z][a-z0-9_]*_test$.');
}

if ($labName === $testName) {
    throw new RuntimeException('The Code Lab database must differ from the test database.');
}

$local['db']['lab_name'] = $labName;

return $local;
