<?php

declare(strict_types=1);

/**
 * RuntimeGuard regression suite — app/Core/RuntimeGuard.php, the Database write
 * funnel and the CLI tools that depend on them.
 *
 * Run: php tests/runtime-guard.php
 *
 * Also proves the prevention itself: a non-interactive `php bin/migrate.php` run
 * aimed at the live database must stop before writing. That last check opens a
 * read-only connection to the live database, so it only runs when explicitly
 * enabled:
 *   NV_GUARD_PROBE_LIVE=1 php tests/runtime-guard.php
 *
 * The suite never writes to a non-test database. Every write it performs lands in
 * the *_test database that tests/bootstrap.php forced.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\RuntimeGuard;

$passed = 0;
$failed = 0;
$skipped = 0;

function check(string $name, callable $test): void
{
    global $passed, $failed;

    try {
        $detail = $test();
        $passed++;
        echo '[PASS] ' . $name . (is_string($detail) && $detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
    } catch (Throwable $exception) {
        $failed++;
        echo '[FAIL] ' . $name . ' — ' . $exception->getMessage() . PHP_EOL;
    }
}

function skip(string $name, string $why): void
{
    global $skipped;

    $skipped++;
    echo '[SKIP] ' . $name . ' — ' . $why . PHP_EOL;
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Runs a PHP script in a child process with stdin closed, so no prompt can hang
 * the suite. Returns [exitCode, mergedOutput].
 *
 * @param array<string, string> $env
 * @param array<int, string>    $args
 * @return array{0: int, 1: string}
 */
function runChild(string $script, array $env = [], array $args = []): array
{
    $previous = [];

    foreach ($env as $key => $value) {
        $previous[$key] = getenv($key);
        putenv($key . '=' . $value);
    }

    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);

    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg($arg);
    }

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process     = proc_open($command, $descriptors, $pipes, NV_BASE_PATH);

    if (!is_resource($process)) {
        throw new RuntimeException('could not start: ' . $script);
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    foreach ($previous as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }

    return [$code, $stdout . $stderr];
}

echo 'Novavix Academy — RuntimeGuard regression' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

$runtimeName = 'novavix_academy';
$testName    = (string) Database::databaseName();
$envAllow    = ['NV_ALLOW_RUNTIME_WRITE' => '1'];
$noEnv       = ['NV_ALLOW_RUNTIME_WRITE' => '', 'NV_RUNTIME_GUARD' => ''];

// ---------------------------------------------------------------- decision table

check('a *_test database is never protected', function () use ($testName, $noEnv): string {
    $decision = RuntimeGuard::evaluate($testName, ['bin/migrate.php'], $noEnv, 'cli');

    expect($decision['protected'] === false, 'test database was treated as protected');
    expect($decision['authorized'] === true, 'writes to the test database were blocked');
    expect($decision['reason'] === 'test_database', 'unexpected reason: ' . $decision['reason']);

    return $testName;
});

check('the live database is protected in the CLI', function () use ($runtimeName, $noEnv): void {
    $decision = RuntimeGuard::evaluate($runtimeName, ['bin/migrate.php'], $noEnv, 'cli');

    expect($decision['protected'] === true, 'live database was not protected');
    expect($decision['authorized'] === false, 'a silent live write was allowed');
    expect($decision['reason'] === 'blocked', 'unexpected reason: ' . $decision['reason']);
    expect(str_contains($decision['target'], $runtimeName), 'target line lost the database name');
});

foreach (RuntimeGuard::ALLOW_FLAGS as $flag) {
    check('flag ' . $flag . ' authorises a live write', function () use ($runtimeName, $noEnv, $flag): void {
        $decision = RuntimeGuard::evaluate($runtimeName, ['bin/migrate.php', $flag], $noEnv, 'cli');

        expect($decision['authorized'] === true, $flag . ' did not authorise the write');
        expect($decision['reason'] === 'cli_flag', 'unexpected reason: ' . $decision['reason']);
    });
}

check('NV_ALLOW_RUNTIME_WRITE=1 authorises a live write', function () use ($runtimeName): void {
    $decision = RuntimeGuard::evaluate($runtimeName, ['bin/migrate.php'], ['NV_ALLOW_RUNTIME_WRITE' => '1', 'NV_RUNTIME_GUARD' => ''], 'cli');

    expect($decision['authorized'] === true, 'env authorisation was ignored');
    expect($decision['reason'] === 'env_allow_flag', 'unexpected reason: ' . $decision['reason']);
});

check('NV_RUNTIME_GUARD=0 disables the guard deliberately', function () use ($runtimeName): void {
    $decision = RuntimeGuard::evaluate($runtimeName, ['bin/migrate.php'], ['NV_RUNTIME_GUARD' => '0', 'NV_ALLOW_RUNTIME_WRITE' => ''], 'cli');

    expect($decision['authorized'] === true, 'the documented escape hatch did not work');
    expect($decision['reason'] === 'guard_disabled_by_env', 'unexpected reason: ' . $decision['reason']);
});

check('a flag never weakens the test-database path', function () use ($testName, $noEnv): void {
    $decision = RuntimeGuard::evaluate($testName, ['bin/migrate.php', '--yes'], $noEnv, 'cli');

    expect($decision['protected'] === false, 'test database became protected');
    expect($decision['authorized'] === true, 'test write was blocked');
});

check('web requests are never protected', function () use ($runtimeName, $noEnv): string {
    $seen = [];

    foreach (['cli-server', 'fpm-fcgi', 'apache2handler'] as $sapi) {
        $decision = RuntimeGuard::evaluate($runtimeName, ['public/index.php'], $noEnv, $sapi);

        expect($decision['protected'] === false, 'protected: ' . $sapi);
        expect($decision['authorized'] === true, 'a live request would have been blocked: ' . $sapi);
        expect($decision['reason'] === 'web_request', 'unexpected reason for ' . $sapi);
        $seen[] = $sapi;
    }

    return implode(', ', $seen);
});

check('only a real *_test suffix counts as a test database', function () use ($noEnv): void {
    foreach (['novavix_test_backup', 'novavix_academy_tests', 'novavix_academy', ''] as $name) {
        $decision = RuntimeGuard::evaluate($name, ['bin/migrate.php'], $noEnv, 'cli');

        expect($decision['protected'] === true, 'treated as safe but should not be: "' . $name . '"');
        expect($decision['authorized'] === false, 'allowed a write to "' . $name . '"');
    }
});

check('the target line names database, host and env', function () use ($runtimeName, $noEnv): void {
    $decision = RuntimeGuard::evaluate($runtimeName, ['bin/migrate.php'], $noEnv, 'cli');
    $host     = (string) Config::get('db.host', '127.0.0.1');

    expect(str_contains($decision['target'], $runtimeName . ' @ ' . $host), 'missing name/host: ' . $decision['target']);
});

// ------------------------------------------------------- the write funnel itself

check('Database::execute refuses a non-test target', function () use ($runtimeName): string {
    RuntimeGuard::reset();
    RuntimeGuard::overrideDatabaseName($runtimeName);

    try {
        Database::execute('CREATE TABLE nv_guard_should_not_exist (id INT)');
        throw new RuntimeException('the write was allowed through Database::execute');
    } catch (RuntimeException $exception) {
        expect(str_contains($exception->getMessage(), 'RuntimeGuard: refusing to write'), 'wrong message: ' . $exception->getMessage());
        expect(str_contains($exception->getMessage(), $runtimeName), 'message lost the database name');
        expect(str_contains($exception->getMessage(), '--yes'), 'message lost the way to authorise the run');
    } finally {
        RuntimeGuard::overrideDatabaseName(null);
    }

    expect(Database::scalar('SHOW TABLES LIKE "nv_guard_should_not_exist"') === null, 'the blocked statement still reached the server');

    return 'blocked before connecting; no side effect';
});

check('Database::transaction refuses a non-test target', function () use ($runtimeName): void {
    RuntimeGuard::reset();
    RuntimeGuard::overrideDatabaseName($runtimeName);

    try {
        Database::transaction(static function (): void {
            throw new RuntimeException('the transaction was allowed through');
        });

        throw new RuntimeException('the transaction guard did not fire');
    } catch (RuntimeException $exception) {
        expect(str_contains($exception->getMessage(), 'RuntimeGuard: refusing to write'), 'wrong message: ' . $exception->getMessage());
    } finally {
        RuntimeGuard::overrideDatabaseName(null);
        RuntimeGuard::reset();
    }
});

check('reads stay available from the CLI', function () use ($runtimeName): string {
    RuntimeGuard::reset();
    RuntimeGuard::overrideDatabaseName($runtimeName);

    try {
        $one = Database::scalar('SELECT 1');
        expect((int) $one === 1, 'a plain read was blocked');
    } finally {
        RuntimeGuard::overrideDatabaseName(null);
        RuntimeGuard::reset();
    }

    return 'bin/host-audit.php and the inspection scripts keep working';
});

check('an authorised run actually writes', function () use ($runtimeName): void {
    $argvBackup = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['bin/migrate.php', '--yes'];
    RuntimeGuard::reset();
    RuntimeGuard::overrideDatabaseName($runtimeName);

    try {
        Database::execute('DROP TABLE IF EXISTS nv_guard_probe');
        Database::execute('CREATE TABLE nv_guard_probe (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        $rows = Database::execute('INSERT INTO nv_guard_probe (id) VALUES (1)');
        expect($rows === 1, 'the authorised insert reported no affected row');
        expect((int) Database::scalar('SELECT COUNT(*) FROM nv_guard_probe') === 1, 'the authorised write is not visible');
    } finally {
        Database::execute('DROP TABLE IF EXISTS nv_guard_probe');
        $_SERVER['argv'] = $argvBackup;
        RuntimeGuard::overrideDatabaseName(null);
        RuntimeGuard::reset();
    }
});

check('the decision is cached and reset() re-evaluates', function () use ($runtimeName): void {
    $argvBackup = $_SERVER['argv'] ?? [];

    try {
        $_SERVER['argv'] = ['bin/migrate.php'];
        RuntimeGuard::reset();
        RuntimeGuard::overrideDatabaseName($runtimeName);

        expect(RuntimeGuard::decision()['authorized'] === false, 'first decision allowed the write');

        $_SERVER['argv'] = ['bin/migrate.php', '--yes'];
        expect(RuntimeGuard::decision()['authorized'] === false, 'the cached decision was bypassed by argv mutation');

        RuntimeGuard::reset();
        expect(RuntimeGuard::decision()['authorized'] === true, 'reset() did not re-evaluate');
    } finally {
        $_SERVER['argv'] = $argvBackup;
        RuntimeGuard::overrideDatabaseName(null);
        RuntimeGuard::reset();
    }
});

// ------------------------------------------------------------- the CLI tools

check('bin/migrate.php --status reports without asking to write', function () use ($testName): string {
    [$code, $out] = runChild(NV_BASE_PATH . '/bin/migrate.php', [], ['--status']);

    expect($code === 0, 'exit code ' . $code . ' — ' . substr($out, 0, 300));
    expect(str_contains($out, 'report only (--status)'), 'mode line missing: ' . substr($out, 0, 200));
    expect(str_contains($out, $testName), 'target database line missing: ' . substr($out, 0, 300));
    expect(!str_contains($out, 'Type yes'), '--status tried to confirm a write');
    expect(!str_contains($out, '[ok] '), '--status applied something');

    return 'exit 0, no prompt, no write';
});

check('bin/migrate.php apply mode needs no prompt on a *_test target', function (): string {
    [$code, $out] = runChild(NV_BASE_PATH . '/bin/migrate.php');

    expect($code === 0, 'exit code ' . $code . ' — ' . substr($out, 0, 300));
    expect(!str_contains($out, 'Type yes'), 'the test database was treated as production');

    return trim(explode("\n", trim($out))[count(explode("\n", trim($out))) - 1]);
});

check('migrate authorises before its first statement', function (): void {
    $source = (string) file_get_contents(NV_BASE_PATH . '/bin/migrate.php');
    $guard  = strpos($source, 'authorizeInteractive');
    $create = strpos($source, 'CREATE TABLE IF NOT EXISTS nv_schema_migrations');

    expect($guard !== false, 'bin/migrate.php no longer calls the guard');
    expect($create !== false && $guard < $create, 'the guard runs after the first write statement');
});

check('every CLI write funnel is guarded', function (): void {
    $source = (string) file_get_contents(NV_BASE_PATH . '/app/Core/Database.php');

    foreach (['execute', 'transaction'] as $method) {
        $at = strpos($source, "public static function " . $method . "(");
        expect($at !== false, 'missing method: ' . $method);
        expect(strpos($source, 'RuntimeGuard::assertWriteAllowed', $at) < strpos($source, 'self::connection()', $at), $method . ' connects before the guard');
    }
});

// --------------------------------------------- the prevention against the live db

if (getenv('NV_GUARD_PROBE_LIVE') !== '1') {
    skip('a forgotten NV_CONFIG_FILE cannot migrate the live database', 'set NV_GUARD_PROBE_LIVE=1 to open a read-only live connection for this check');
} else {
    check('a forgotten NV_CONFIG_FILE cannot migrate the live database', function (): string {
        $localPath = NV_BASE_PATH . '/config/config.local.php';

        if (!is_file($localPath)) {
            throw new RuntimeException('config/config.local.php is missing, so the live target cannot be probed');
        }

        $local = require $localPath;
        $live  = (string) (($local['db']['name'] ?? ''));

        expect($live !== '', 'config.local.php declares no database name');
        expect(!str_ends_with($live, '_test'), 'config.local.php points at a test database — nothing to prove here');

        $dsn = sprintf(
            'mysql:host=%s;port=%d;charset=utf8mb4',
            (string) ($local['db']['host'] ?? '127.0.0.1'),
            (int) ($local['db']['port'] ?? 3306)
        );

        // Read-only connection, used only to compare the schema before and after.
        $probe = new PDO($dsn, (string) ($local['db']['user'] ?? ''), (string) ($local['db']['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $snapshot = static function (PDO $pdo) use ($live): string {
            $tables = $pdo->query('SHOW TABLES FROM `' . $live . '`')->fetchAll(PDO::FETCH_COLUMN);
            $log    = $pdo->query('SELECT COUNT(*) FROM `' . $live . '`.nv_schema_migrations')->fetchColumn();

            return implode(',', array_map('strval', $tables)) . '|' . (string) $log;
        };

        $before = $snapshot($probe);

        // Exactly the accident: default configuration, no flag, no terminal to answer.
        [$code, $out] = runChild(NV_BASE_PATH . '/bin/migrate.php', [
            'NV_CONFIG_FILE'         => '',
            'NV_ALLOW_RUNTIME_WRITE' => '0',
            'NV_RUNTIME_GUARD'       => '1',
        ]);

        $after = $snapshot($probe);

        expect($code !== 0, 'the unattended live run exited 0 — it was not blocked. Output: ' . substr($out, 0, 400));
        expect(str_contains($out, 'Blocked: this terminal is not interactive'), 'no block message: ' . substr($out, 0, 400));
        expect(str_contains($out, $live . ' @'), 'the live target was not named: ' . substr($out, 0, 400));
        expect(!str_contains($out, '[ok] '), 'a migration was applied to the live database');
        expect($before === $after, 'the live schema changed anyway');

        return 'blocked with exit ' . $code . ', schema unchanged';
    });
}

echo PHP_EOL . $passed . ' passed, ' . $failed . ' failed, ' . $skipped . ' skipped.' . PHP_EOL;

exit($failed === 0 ? 0 : 1);
