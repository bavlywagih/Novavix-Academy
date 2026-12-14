<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use Throwable;

/**
 * Thin PDO wrapper. Every query goes through prepared statements.
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $config = Config::get('db', []);

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            (string) ($config['host'] ?? '127.0.0.1'),
            (int) ($config['port'] ?? 3306),
            (string) ($config['name'] ?? ''),
            (string) ($config['charset'] ?? 'utf8mb4')
        );

        self::$pdo = new PDO(
            $dsn,
            (string) ($config['user'] ?? ''),
            (string) ($config['pass'] ?? ''),
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );

        return self::$pdo;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public static function fetch(string $sql, array $params = []): ?array
    {
        $statement = self::connection()->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public static function fetchAll(string $sql, array $params = []): array
    {
        $statement = self::connection()->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    /**
     * @param array<int|string, mixed> $params
     * @return mixed
     */
    public static function scalar(string $sql, array $params = [])
    {
        $statement = self::connection()->prepare($sql);
        $statement->execute($params);
        $value = $statement->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public static function execute(string $sql, array $params = []): int
    {
        RuntimeGuard::assertWriteAllowed('Database::execute');

        $statement = self::connection()->prepare($sql);
        $statement->execute($params);

        return $statement->rowCount();
    }

    public static function lastInsertId(): int
    {
        return (int) self::connection()->lastInsertId();
    }

    /**
     * Run the callback inside a transaction; rolls back on any exception.
     *
     * @return mixed
     */
    public static function transaction(callable $callback)
    {
        RuntimeGuard::assertWriteAllowed('Database::transaction');

        $pdo = self::connection();
        $pdo->beginTransaction();

        try {
            $result = $callback($pdo);
            $pdo->commit();

            return $result;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function ping(): bool
    {
        try {
            self::connection()->query('SELECT 1');

            return true;
        } catch (PDOException $exception) {
            return false;
        }
    }

    public static function serverVersion(): ?string
    {
        try {
            return (string) self::connection()->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (PDOException $exception) {
            return null;
        }
    }

    public static function databaseName(): ?string
    {
        try {
            return (string) self::scalar('SELECT DATABASE()');
        } catch (PDOException $exception) {
            return null;
        }
    }
}
