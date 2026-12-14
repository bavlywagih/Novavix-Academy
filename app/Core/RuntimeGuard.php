<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Refuses silent writes to the live database from command-line tools.
 *
 * Why this exists: tests/bootstrap.php already forces every test runner onto a
 * *_test database, but the shared CLI tools (bin/migrate.php, bin/create-admin.php)
 * and every ad-hoc development script load whatever config/config.php points at —
 * the live site database. Forgetting NV_CONFIG_FILE therefore used to write
 * straight into production data with no warning. It happened: Phase 18 batch 15
 * and Phase 21 batches 16–17 applied migrations to the live schema by accident.
 *
 * The rule is narrow on purpose. Inside the CLI SAPI only, a write target that is
 * not a *_test database must be authorised explicitly (a tool flag, an env var, or
 * a typed "yes"). Web requests are never touched, because the running site writes
 * to its own database on every click, and blocking those would break the product.
 */
final class RuntimeGuard
{
    /** A database whose name ends with this suffix is safe to write from the CLI. */
    public const TEST_SUFFIX = '_test';

    /** CLI flags that authorise writes to a non-test database. */
    public const ALLOW_FLAGS = ['--yes', '--force', '--allow-runtime-write'];

    /** Set when an operator answers "yes" to authorizeInteractive(). */
    private static bool $approvedByOperator = false;

    /** @var array<string, mixed>|null Cached decision for this process. */
    private static ?array $decision = null;

    /** Test seam: judge another database name than the configured one. */
    private static ?string $nameOverride = null;

    /**
     * Decide whether a write is allowed, without side effects.
     *
     * Every input is overridable so the decision table is testable without
     * opening a second database connection.
     *
     * @param array<int, string>|null $argv
     * @param array<string, string>|null $env
     * @return array{db: string, sapi: string, is_cli: bool, is_test_database: bool,
     *               protected: bool, authorized: bool, reason: string, target: string}
     */
    public static function evaluate(?string $dbName = null, ?array $argv = null, ?array $env = null, ?string $sapi = null): array
    {
        $dbName = $dbName ?? self::configuredName();
        $sapi   = $sapi ?? PHP_SAPI;
        $argv   = $argv ?? (array) ($_SERVER['argv'] ?? []);
        $env    = $env ?? self::environment();

        $isCli      = $sapi === 'cli';
        $isTestDb   = $dbName !== '' && str_ends_with($dbName, self::TEST_SUFFIX);
        $protected  = $isCli && !$isTestDb;
        $authorized = !$protected;
        $reason     = $isCli ? ($isTestDb ? 'test_database' : 'protected') : 'web_request';

        if ($protected) {
            if (($env['NV_RUNTIME_GUARD'] ?? '') === '0') {
                $authorized = true;
                $reason     = 'guard_disabled_by_env';
            } elseif (($env['NV_ALLOW_RUNTIME_WRITE'] ?? '') === '1') {
                $authorized = true;
                $reason     = 'env_allow_flag';
            } else {
                foreach (self::ALLOW_FLAGS as $flag) {
                    if (in_array($flag, $argv, true)) {
                        $authorized = true;
                        $reason     = 'cli_flag';
                        break;
                    }
                }
            }

            if ($reason === 'protected' && self::$approvedByOperator) {
                $authorized = true;
                $reason     = 'operator_prompt';
            }
        }

        return [
            'db'               => $dbName,
            'sapi'             => $sapi,
            'is_cli'           => $isCli,
            'is_test_database' => $isTestDb,
            'protected'        => $protected,
            'authorized'       => $authorized,
            'reason'           => $authorized ? $reason : 'blocked',
            'target'           => self::renderTarget($dbName),
        ];
    }

    /**
     * The name the guard judges. The DSN is built from the same configuration, so
     * the configured name is authoritative; the connected name is only consulted
     * when nothing is configured (a script that selected the database later).
     */
    public static function configuredName(): string
    {
        if (self::$nameOverride !== null) {
            return self::$nameOverride;
        }

        $configured = trim((string) Config::get('db.name', ''));

        if ($configured !== '') {
            return $configured;
        }

        try {
            return trim((string) Database::databaseName());
        } catch (\Throwable $exception) {
            return '';
        }
    }

    /** Human-readable target line: database @ host:port (app.env=…). */
    public static function describeTarget(): string
    {
        return self::renderTarget(self::configuredName());
    }

    private static function renderTarget(string $dbName): string
    {
        $host = (string) Config::get('db.host', '127.0.0.1');
        $port = (string) Config::get('db.port', '3306');
        $env  = (string) Config::get('app.env', '');

        return ($dbName !== '' ? $dbName : '(no database name)')
            . ' @ ' . $host . ':' . $port
            . ($env !== '' ? ' (app.env=' . $env . ')' : '');
    }

    /**
     * @return array<string, string>
     */
    private static function environment(): array
    {
        $values = [];

        foreach (['NV_RUNTIME_GUARD', 'NV_ALLOW_RUNTIME_WRITE'] as $key) {
            $raw = getenv($key);
            $values[$key] = $raw === false ? '' : (string) $raw;
        }

        return $values;
    }

    /** Clear the cached decision and any operator approval (used by tools and tests). */
    public static function reset(): void
    {
        self::$decision           = null;
        self::$approvedByOperator = false;
    }

    /**
     * Test seam only: evaluate a database name other than the configured one so
     * the decision table can be exercised without connecting to a second server.
     */
    public static function overrideDatabaseName(?string $name): void
    {
        self::$nameOverride = $name;
        self::$decision     = null;
    }

    /** @return array<string, mixed> */
    public static function decision(): array
    {
        if (self::$decision === null) {
            self::$decision = self::evaluate();
        }

        return self::$decision;
    }

    /**
     * Hard block used by the write funnel (Database::execute/transaction).
     *
     * Throws instead of prompting: a mid-request question on stdout would
     * corrupt tool output. Interactive approval belongs to the CLI entry
     * scripts, which call authorizeInteractive() first.
     */
    public static function assertWriteAllowed(string $origin = 'write'): void
    {
        $decision = self::decision();

        if ($decision['authorized'] === true) {
            return;
        }

        throw new \RuntimeException(sprintf(
            "RuntimeGuard: refusing to write to the live database '%s' from the CLI (%s). "
            . "Use config/config.test.php (a *_test database) for development, or re-run the CLI tool "
            . "with --yes, or set NV_ALLOW_RUNTIME_WRITE=1 if you really mean to modify this database.",
            $decision['db'],
            $origin
        ));
    }

    /**
     * Print the exact target and require an explicit go-ahead before a CLI tool
     * writes to a non-test database. Returns true when the write may proceed.
     */
    public static function authorizeInteractive(string $action): bool
    {
        self::$decision = null;
        $decision       = self::evaluate();

        if ($decision['protected'] === false) {
            return true;
        }

        fwrite(STDOUT, "\n");
        fwrite(STDOUT, "!! About to WRITE to: " . $decision['target'] . "\n");
        fwrite(STDOUT, "!! Action: " . $action . "\n");
        fwrite(STDOUT, "!! This is NOT a *_test database. It is the database the running site uses.\n");

        if ($decision['authorized'] === true) {
            fwrite(STDOUT, "Authorised by " . ($decision['reason'] === 'cli_flag' ? 'a command-line flag' : 'the environment') . ".\n\n");

            return true;
        }

        if (!self::stdinIsTty()) {
            fwrite(STDERR, "Blocked: this terminal is not interactive, so the write was not confirmed.\n");
            fwrite(STDERR, "Re-run with --yes (or set NV_ALLOW_RUNTIME_WRITE=1) to proceed deliberately.\n");

            return false;
        }

        fwrite(STDOUT, "Type yes to continue, anything else aborts: ");
        $answer = fgets(STDIN);

        if ($answer === false || trim((string) $answer) !== 'yes') {
            fwrite(STDERR, "Aborted. Nothing was written.\n");

            return false;
        }

        self::$approvedByOperator = true;
        self::$decision           = self::evaluate();

        fwrite(STDOUT, "Authorised by the operator prompt.\n\n");

        return true;
    }

    private static function stdinIsTty(): bool
    {
        if (function_exists('stream_isatty')) {
            return @stream_isatty(STDIN);
        }

        if (function_exists('posix_isatty')) {
            return @posix_isatty(STDIN);
        }

        return false;
    }
}
