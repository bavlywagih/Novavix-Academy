<?php

declare(strict_types=1);

/**
 * Test configuration guards.
 * Run: php tests/config.php
 *
 * Verifies that config/config.test.php accepts only a *_test database and a
 * loopback test URL, and that NV_CONFIG_FILE can select only that file.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

$results = [];

function configCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function configExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function configExpectThrows(callable $callback, string $class, string $message): void
{
    try {
        $callback();
    } catch (Throwable $exception) {
        if ($exception instanceof $class) {
            return;
        }

        throw new RuntimeException(
            $message . ' (received ' . get_class($exception) . ': ' . $exception->getMessage() . ')'
        );
    }

    throw new RuntimeException($message);
}

/**
 * Load config.test.php with the supplied environment values, then restore the
 * previous environment even when the file rejects the values.
 *
 * @param array<string, string> $environment
 * @return array<string, mixed>
 */
function loadTestConfig(array $environment): array
{
    $keys     = ['NV_TEST_DB_NAME', 'NV_TEST_URL'];
    $previous = [];

    foreach ($keys as $key) {
        $previous[$key] = getenv($key);
    }

    try {
        foreach ($keys as $key) {
            if (array_key_exists($key, $environment)) {
                putenv($key . '=' . $environment[$key]);
            } else {
                putenv($key);
            }
        }

        $config = require NV_BASE_PATH . '/config/config.test.php';

        if (!is_array($config)) {
            throw new RuntimeException('config.test.php did not return an array.');
        }

        return $config;
    } finally {
        foreach ($previous as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
    }
}

/**
 * @return array{0: int, 1: string, 2: string}
 */
function runBootstrapWithConfig(string $configPath): array
{
    $previous = getenv('NV_CONFIG_FILE');
    putenv('NV_CONFIG_FILE=' . $configPath);

    $code = 'require ' . var_export(NV_BASE_PATH . '/app/bootstrap.php', true) . '; echo "BOOTSTRAPPED";';

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-r', $code], $descriptors, $pipes);

    if (!is_resource($process)) {
        if ($previous === false) {
            putenv('NV_CONFIG_FILE');
        } else {
            putenv('NV_CONFIG_FILE=' . $previous);
        }

        throw new RuntimeException('Unable to start the config bootstrap subprocess.');
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    if ($previous === false) {
        putenv('NV_CONFIG_FILE');
    } else {
        putenv('NV_CONFIG_FILE=' . $previous);
    }

    return [$exit, $stdout, $stderr];
}

configCheck('Test configuration defaults are safe', static function () {
    $config = loadTestConfig([]);

    configExpect(($config['app']['env'] ?? '') === 'testing', 'app.env is not testing');
    configExpect(($config['db']['name'] ?? '') === 'novavix_academy_test', 'unexpected default test database');
    configExpect(($config['app']['url'] ?? '') === 'http://127.0.0.1:8099', 'unexpected default test URL');

    return $config['db']['name'] . ' @ ' . $config['app']['url'];
});

configCheck('Safe test database names are accepted', static function () {
    foreach (['custom_db_test', 'novavix_academy_test'] as $name) {
        $config = loadTestConfig(['NV_TEST_DB_NAME' => $name]);
        configExpect(($config['db']['name'] ?? '') === $name, 'safe database name was changed');
    }

    return '2 names';
});

configCheck('Unsafe test database names are rejected', static function () {
    $names = [
        'novavix_academy',
        'Novavix_academy_test',
        'test',
        'novavix-test',
        'novavix_academy_test2',
        '0_test',
    ];

    foreach ($names as $name) {
        configExpectThrows(
            static fn () => loadTestConfig(['NV_TEST_DB_NAME' => $name]),
            RuntimeException::class,
            'unsafe database name was accepted: ' . $name
        );
    }

    return count($names) . ' rejected names';
});

configCheck('Safe test URLs are accepted', static function () {
    $urls = [
        'http://127.0.0.1:8099',
        'http://localhost:8099',
        'http://127.0.0.1:8099/',
    ];

    foreach ($urls as $url) {
        $config = loadTestConfig(['NV_TEST_URL' => $url]);
        configExpect(
            ($config['app']['url'] ?? '') === 'http://127.0.0.1:8099'
            || ($config['app']['url'] ?? '') === 'http://localhost:8099',
            'safe test URL was not accepted: ' . $url
        );
    }

    return count($urls) . ' accepted URLs';
});

configCheck('Unsafe test URLs are rejected', static function () {
    $urls = [
        'https://127.0.0.1:8099',
        'http://127.0.0.1:80',
        'http://example.com:8099',
        'http://127.0.0.1',
        'http://127.0.0.1:8099/path',
        'http://user:pass@127.0.0.1:8099',
        'http://127.0.0.1:8099?probe=1',
        'ftp://127.0.0.1:8099',
    ];

    foreach ($urls as $url) {
        configExpectThrows(
            static fn () => loadTestConfig(['NV_TEST_URL' => $url]),
            RuntimeException::class,
            'unsafe test URL was accepted: ' . $url
        );
    }

    return count($urls) . ' rejected URLs';
});

configCheck('NV_CONFIG_FILE selects only config/config.test.php', static function () {
    $allowed = runBootstrapWithConfig(NV_BASE_PATH . '/config/config.test.php');
    configExpect($allowed[0] === 0, 'test config was rejected: ' . $allowed[2]);
    configExpect(str_contains($allowed[1], 'BOOTSTRAPPED'), 'test config did not bootstrap');

    foreach ([
        NV_BASE_PATH . '/config/config.php',
        NV_BASE_PATH . '/config/config.local.php',
    ] as $path) {
        $rejected = runBootstrapWithConfig($path);
        configExpect($rejected[0] !== 0, 'config override was accepted: ' . $path);
        configExpect(
            str_contains($rejected[2], 'NV_CONFIG_FILE may only select config/config.test.php'),
            'wrong rejection message for: ' . $path
        );
    }

    return '1 allowed, 2 rejected';
});

$passed = 0;
foreach ($results as $row) {
    echo ($row['ok'] ? '  [ok]   ' : '  [FAIL] ') . $row['name'];
    echo $row['detail'] !== '' ? ' — ' . $row['detail'] : '';
    echo PHP_EOL;
    $passed += $row['ok'] ? 1 : 0;
}

echo PHP_EOL . $passed . '/' . count($results) . " checks passed.\n";
exit($passed === count($results) ? 0 : 1);
