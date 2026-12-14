<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use PDO;
use PDOException;
use Throwable;

/**
 * Code Lab SQL playground.
 *
 * Safety model (shared hosting has one MySQL user with access to every database
 * on the account, so database privileges cannot isolate students):
 *
 *   1. The playground opens its own PDO connection to db.lab_name. The academy
 *      database is never used and the name is refused if it equals db.name.
 *   2. Only SELECT / INSERT / UPDATE / DELETE / CREATE TABLE are parsed.
 *      Everything else is rejected before any SQL reaches MySQL.
 *   3. Students never supply a table identifier to MySQL. Every table name is
 *      validated, lower-cased and rewritten to u{userId}_name. A name that looks
 *      like another student's table is therefore treated as an ordinary local
 *      name, not a cross-student reference. Joins, subqueries, views and
 *      information_schema are not part of the grammar.
 *   4. Values are bound parameters. LIMIT/OFFSET are integers. CREATE TABLE
 *      defaults are quoted by PDO. There is no string concatenation of student
 *      input beyond validated identifiers and quoted defaults.
 *   5. One statement per request, 4,000 bytes, 100 returned rows, 20 tables per
 *      student and a 2 second statement time limit where the server supports it.
 */
final class CodeLabSql
{
    public const MAX_QUERY_BYTES = 4000;

    public const MAX_ROWS = 100;

    public const MAX_TABLES = 20;

    public const MAX_COLUMNS = 20;

    public const MAX_PARAMS = 100;

    private const KEYWORDS = [
        'SELECT' => true, 'FROM' => true, 'WHERE' => true,
        'INSERT' => true, 'INTO' => true, 'VALUES' => true,
        'UPDATE' => true, 'SET' => true, 'DELETE' => true,
        'CREATE' => true, 'TABLE' => true, 'IF' => true, 'NOT' => true, 'EXISTS' => true,
        'AND' => true, 'OR' => true, 'IS' => true, 'LIKE' => true, 'IN' => true,
        'ORDER' => true, 'BY' => true, 'ASC' => true, 'DESC' => true,
        'LIMIT' => true, 'OFFSET' => true,
        'NULL' => true, 'TRUE' => true, 'FALSE' => true,
        'PRIMARY' => true, 'KEY' => true, 'UNIQUE' => true, 'DEFAULT' => true,
        'AUTO_INCREMENT' => true, 'AS' => true,
    ];

    private static ?PDO $pdo = null;

    private static bool $unavailable = false;

    /** @var array<int, array{t: string, v: string, u: string, p: int}> */
    private array $tokens = [];

    private int $pos = 0;

    private int $userId = 0;

    private string $prefix = '';

    private int $depth = 0;

    /** @var array<int, string|int|float> */
    private array $params = [];

    private bool $limitClamped = false;

    private string $tableVisible = '';

    /**
     * @return array<string, mixed>
     */
    public static function execute(int $userId, string $sql): array
    {
        $parser = new self();
        $parser->userId = $userId;
        $parser->prefix = 'u' . $userId . '_';

        return $parser->run($sql);
    }

    public static function isAvailable(): bool
    {
        try {
            self::connection();

            return true;
        } catch (Throwable $exception) {
            return false;
        }
    }

    /**
     * Read-only browser for the student's own tables.
     *
     * @return array<int, array{name: string, rows: int, columns: int}>
     */
    public static function tables(int $userId): array
    {
        $pdo    = self::connection();
        $prefix = 'u' . $userId . '_';
        $rows   = [];

        try {
            // List every table and filter by prefix in PHP. SHOW ... LIKE has
            // inconsistent backslash-wildcard handling across MariaDB versions,
            // and the LIKE escaping is not worth the ambiguity.
            $names = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $exception) {
            throw new CodeLabSqlException('db_error', self::cleanError($exception->getMessage(), $prefix));
        }

        sort($names);

        foreach (array_slice($names, 0, 100) as $name) {
            $name = (string) $name;

            if (strpos($name, $prefix) !== 0) {
                continue;
            }

            $visible = substr($name, strlen($prefix));

            if (preg_match('/^[a-z0-9_]{1,48}$/', $visible) !== 1) {
                continue;
            }

            $count = 0;
            $columns = 0;

            try {
                $count = (int) $pdo->query('SELECT COUNT(*) FROM `' . $name . '`')->fetchColumn();
                $columns = count($pdo->query('SHOW COLUMNS FROM `' . $name . '`')->fetchAll());
            } catch (Throwable $exception) {
                // A damaged table should not hide the rest of the list.
            }

            $rows[] = ['name' => $visible, 'rows' => $count, 'columns' => $columns];
        }

        return $rows;
    }

    /**
     * Remove every training table owned by this user. Only tables in the
     * isolated lab database whose name starts with "u{userId}_" are touched;
     * academy tables and other students' tables can never match. Returns the
     * number of dropped tables.
     */
    public static function reset(int $userId): int
    {
        if ($userId <= 0) {
            throw new CodeLabSqlException('not_allowed');
        }

        $pdo    = self::connection();
        $prefix = 'u' . $userId . '_';
        $dropped = 0;

        try {
            $names = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $exception) {
            throw new CodeLabSqlException('db_error', self::cleanError($exception->getMessage(), $prefix));
        }

        foreach ($names as $name) {
            $name = (string) $name;

            if (strpos($name, $prefix) !== 0) {
                continue;
            }

            $visible = substr($name, strlen($prefix));

            if (preg_match('/^[a-z0-9_]{1,48}$/', $visible) !== 1) {
                continue;
            }

            try {
                $pdo->exec('DROP TABLE IF EXISTS `' . $name . '`');
                $dropped++;
            } catch (PDOException $exception) {
                throw new CodeLabSqlException('db_error', self::cleanError($exception->getMessage(), $prefix));
            }
        }

        return $dropped;
    }

    /**
     * @return array{name: string, columns: array<int, array<string, mixed>>, rows: array<int, array<string, mixed>>, truncated: bool}
     */
    public static function tableDetails(int $userId, string $table): array
    {
        $table = strtolower(trim($table));

        if (preg_match('/^[a-z][a-z0-9_]{0,47}$/', $table) !== 1) {
            throw new CodeLabSqlException('invalid_table');
        }

        $pdo     = self::connection();
        $prefix  = 'u' . $userId . '_';
        $qualified = '`' . $prefix . $table . '`';

        try {
            $columns = $pdo->query('SHOW COLUMNS FROM ' . $qualified)->fetchAll();
            $rows    = $pdo->query('SELECT * FROM ' . $qualified . ' LIMIT ' . (self::MAX_ROWS + 1))->fetchAll();
        } catch (PDOException $exception) {
            throw new CodeLabSqlException('db_error', self::cleanError($exception->getMessage(), $prefix));
        }

        $truncated = count($rows) > self::MAX_ROWS;
        $rows      = array_slice($rows, 0, self::MAX_ROWS);

        return ['name' => $table, 'columns' => $columns, 'rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * @return array<string, mixed>
     */
    private function run(string $sql): array
    {
        if (trim($sql) === '') {
            throw new CodeLabSqlException('empty');
        }

        if (strlen($sql) > self::MAX_QUERY_BYTES) {
            throw new CodeLabSqlException('too_long');
        }

        $this->tokens = $this->tokenize($sql);
        $this->pos    = 0;

        $first = $this->peek();

        if ($first === null || $first['t'] !== 'ident') {
            throw new CodeLabSqlException('syntax', '', $first['p'] ?? 0);
        }

        $keyword = $first['u'];
        $type    = '';

        switch ($keyword) {
            case 'SELECT':
                $type = 'SELECT';
                $built = $this->parseSelect();
                break;
            case 'INSERT':
                $type = 'INSERT';
                $built = $this->parseInsert();
                break;
            case 'UPDATE':
                $type = 'UPDATE';
                $built = $this->parseUpdate();
                break;
            case 'DELETE':
                $type = 'DELETE';
                $built = $this->parseDelete();
                break;
            case 'CREATE':
                $type = 'CREATE';
                $this->assertTableBudget();
                $built = $this->parseCreate();
                break;
            default:
                throw new CodeLabSqlException('not_allowed', '', $first['p']);
        }

        $this->expectEnd();

        return $this->executeBuilt($type, $built['sql'], $this->params, $built['table']);
    }

    // ------------------------------------------------------------- tokenizer

    /**
     * @return array<int, array{t: string, v: string, u: string, p: int}>
     */
    private function tokenize(string $sql): array
    {
        $tokens = [];
        $length = strlen($sql);
        $i      = 0;

        while ($i < $length) {
            $char = $sql[$i];

            if (ctype_space($char)) {
                $i++;
                continue;
            }

            // -- and # line comments, /* */ block comments
            if (($char === '-' && $i + 1 < $length && $sql[$i + 1] === '-')
                || $char === '#'
            ) {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }

            if ($char === '/' && $i + 1 < $length && $sql[$i + 1] === '*') {
                $end = strpos($sql, '*/', $i + 2);

                if ($end === false) {
                    throw new CodeLabSqlException('syntax', 'Unterminated comment.', $i);
                }

                $i = $end + 2;
                continue;
            }

            if ($char === "'" || $char === '"') {
                [$value, $i] = $this->readString($sql, $i, $char);
                $tokens[] = ['t' => 'string', 'v' => $value, 'u' => '', 'p' => $i];
                continue;
            }

            if ($char === '`') {
                [$value, $i] = $this->readQuotedIdentifier($sql, $i);
                $tokens[] = ['t' => 'ident', 'v' => $value, 'u' => strtoupper($value), 'p' => $i];
                continue;
            }

            if (ctype_digit($char) || ($char === '.' && $i + 1 < $length && ctype_digit($sql[$i + 1]))) {
                $start = $i;

                while ($i < $length && (ctype_digit($sql[$i]) || $sql[$i] === '.')) {
                    $i++;
                }

                $number = substr($sql, $start, $i - $start);

                if (substr_count($number, '.') > 1) {
                    throw new CodeLabSqlException('syntax', 'Invalid number.', $start);
                }

                $tokens[] = ['t' => 'number', 'v' => $number, 'u' => '', 'p' => $start];
                continue;
            }

            if (ctype_alpha($char) || $char === '_') {
                $start = $i;

                while ($i < $length && (ctype_alnum($sql[$i]) || $sql[$i] === '_')) {
                    $i++;
                }

                $word = substr($sql, $start, $i - $start);
                $tokens[] = ['t' => 'ident', 'v' => $word, 'u' => strtoupper($word), 'p' => $start];
                continue;
            }

            $two = substr($sql, $i, 2);

            if (in_array($two, ['<=', '>=', '<>', '!='], true)) {
                $tokens[] = ['t' => 'op', 'v' => $two, 'u' => '', 'p' => $i];
                $i += 2;
                continue;
            }

            if (strpos('=<>+-*/%', $char) !== false) {
                $tokens[] = ['t' => 'op', 'v' => $char, 'u' => '', 'p' => $i];
                $i++;
                continue;
            }

            if (strpos(',();.', $char) !== false) {
                $tokens[] = ['t' => 'punct', 'v' => $char, 'u' => '', 'p' => $i];
                $i++;
                continue;
            }

            throw new CodeLabSqlException('unsupported_char', 'Unsupported character: ' . $char, $i);
        }

        $tokens[] = ['t' => 'eof', 'v' => '', 'u' => '', 'p' => $length];

        return $tokens;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function readString(string $sql, int $start, string $quote): array
    {
        $length = strlen($sql);
        $i      = $start + 1;
        $value  = '';

        while ($i < $length) {
            $char = $sql[$i];

            if ($char === '\\' && $i + 1 < $length) {
                $next = $sql[$i + 1];
                $map  = ['n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", '\\' => '\\', "'" => "'", '"' => '"'];
                $value .= $map[$next] ?? $next;
                $i += 2;
                continue;
            }

            if ($char === $quote) {
                if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                    $value .= $quote;
                    $i += 2;
                    continue;
                }

                return [$value, $i + 1];
            }

            $value .= $char;
            $i++;
        }

        throw new CodeLabSqlException('syntax', 'Unterminated string.', $start);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function readQuotedIdentifier(string $sql, int $start): array
    {
        $length = strlen($sql);
        $i      = $start + 1;
        $value  = '';

        while ($i < $length) {
            $char = $sql[$i];

            if ($char === '`') {
                if ($i + 1 < $length && $sql[$i + 1] === '`') {
                    $value .= '`';
                    $i += 2;
                    continue;
                }

                return [$value, $i + 1];
            }

            $value .= $char;
            $i++;
        }

        throw new CodeLabSqlException('syntax', 'Unterminated identifier.', $start);
    }

    // -------------------------------------------------------------- parsers

    /**
     * @return array{sql: string, table: string}
     */
    private function parseSelect(): array
    {
        $this->expectKeyword('SELECT');

        $columns = [];

        if ($this->matchStar()) {
            $columns[] = '*';
        } else {
            do {
                $columns[] = $this->parseSelectItem();
            } while ($this->matchPunct(','));
        }

        $this->expectKeyword('FROM');
        $table = $this->parseTableName();
        $this->tableVisible = $table;

        $where = '';

        if ($this->matchKeyword('WHERE')) {
            $where = ' WHERE ' . $this->parseExpression();
        }

        $order = '';

        if ($this->matchKeyword('ORDER')) {
            $this->expectKeyword('BY');
            $parts = [];

            do {
                $column = $this->parseColumnRef();
                $direction = '';

                if ($this->matchKeyword('ASC')) {
                    $direction = ' ASC';
                } elseif ($this->matchKeyword('DESC')) {
                    $direction = ' DESC';
                }

                $parts[] = $this->quoteColumn($column) . $direction;
            } while ($this->matchPunct(','));

            $order = ' ORDER BY ' . implode(', ', $parts);
        }

        $limit  = self::MAX_ROWS;
        $offset = 0;
        $explicitLimit = false;

        if ($this->matchKeyword('LIMIT')) {
            $explicitLimit = true;
            $first = $this->parseNonNegativeInt();

            if ($this->matchPunct(',')) {
                $offset = $first;
                $limit  = $this->parseNonNegativeInt();
            } else {
                $limit = $first;

                if ($this->matchKeyword('OFFSET')) {
                    $offset = $this->parseNonNegativeInt();
                }
            }
        }

        if ($limit > self::MAX_ROWS) {
            $limit = self::MAX_ROWS;
            $this->limitClamped = true;
        }

        // Without an explicit LIMIT, fetch one extra row so the response can
        // honestly report that more rows exist instead of silently cutting the
        // result at 100.
        if (!$explicitLimit) {
            $limit = self::MAX_ROWS + 1;
        }

        $sql = 'SELECT ' . implode(', ', $columns)
            . ' FROM ' . $this->quoteTable($table)
            . $where . $order
            . ' LIMIT ' . $limit . ($offset > 0 ? ' OFFSET ' . $offset : '');

        return ['sql' => $sql, 'table' => $table];
    }

    private function parseSelectItem(): string
    {
        $token = $this->peek();

        if ($token !== null && $token['t'] === 'ident' && in_array($token['u'], ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'], true)) {
            $function = $this->next()['u'];
            $this->expectPunct('(');

            $argument = '*';

            if ($function !== 'COUNT' || !$this->matchStar()) {
                $argument = $this->quoteColumn($this->parseColumnRef());
            }

            $this->expectPunct(')');

            return $this->maybeAlias($function . '(' . $argument . ')');
        }

        return $this->maybeAlias($this->quoteColumn($this->parseColumnRef()));
    }

    private function maybeAlias(string $expression): string
    {
        if ($this->matchKeyword('AS')) {
            return $expression . ' AS ' . $this->quoteColumn($this->parseIdentifier());
        }

        $token = $this->peek();

        if ($token !== null && $token['t'] === 'ident' && !isset(self::KEYWORDS[$token['u']])) {
            return $expression . ' AS ' . $this->quoteColumn($this->parseIdentifier());
        }

        return $expression;
    }

    /**
     * @return array{sql: string, table: string}
     */
    private function parseInsert(): array
    {
        $this->expectKeyword('INSERT');
        $this->expectKeyword('INTO');
        $table = $this->parseTableName();
        $this->tableVisible = $table;

        $columns = [];

        if ($this->matchPunct('(')) {
            do {
                $columns[] = $this->quoteColumn($this->parseColumnRef());
            } while ($this->matchPunct(','));

            $this->expectPunct(')');

            if (count($columns) > self::MAX_COLUMNS) {
                throw new CodeLabSqlException('too_many_columns');
            }
        }

        $this->expectKeyword('VALUES');

        $rows = [];

        do {
            $this->expectPunct('(');

            $values = [];

            do {
                $values[] = $this->parseValueSql();
            } while ($this->matchPunct(','));

            $this->expectPunct(')');

            if ($columns !== [] && count($values) !== count($columns)) {
                throw new CodeLabSqlException('syntax', 'Column and value counts do not match.');
            }

            $rows[] = '(' . implode(', ', $values) . ')';
        } while ($this->matchPunct(','));

        if (count($rows) > 50) {
            throw new CodeLabSqlException('too_many_rows');
        }

        $sql = 'INSERT INTO ' . $this->quoteTable($table)
            . ($columns !== [] ? ' (' . implode(', ', $columns) . ')' : '')
            . ' VALUES ' . implode(', ', $rows);

        return ['sql' => $sql, 'table' => $table];
    }

    /**
     * @return array{sql: string, table: string}
     */
    private function parseUpdate(): array
    {
        $this->expectKeyword('UPDATE');
        $table = $this->parseTableName();
        $this->tableVisible = $table;
        $this->expectKeyword('SET');

        $assignments = [];

        do {
            $column = $this->quoteColumn($this->parseColumnRef());
            $this->expectOp('=');
            $assignments[] = $column . ' = ' . $this->parseValueSql();
        } while ($this->matchPunct(','));

        if (count($assignments) > self::MAX_COLUMNS) {
            throw new CodeLabSqlException('too_many_columns');
        }

        if (!$this->matchKeyword('WHERE')) {
            throw new CodeLabSqlException('where_required');
        }

        $where = $this->parseExpression();

        return ['sql' => 'UPDATE ' . $this->quoteTable($table) . ' SET ' . implode(', ', $assignments) . ' WHERE ' . $where, 'table' => $table];
    }

    /**
     * @return array{sql: string, table: string}
     */
    private function parseDelete(): array
    {
        $this->expectKeyword('DELETE');
        $this->expectKeyword('FROM');
        $table = $this->parseTableName();
        $this->tableVisible = $table;

        if (!$this->matchKeyword('WHERE')) {
            throw new CodeLabSqlException('where_required');
        }

        $where = $this->parseExpression();

        return ['sql' => 'DELETE FROM ' . $this->quoteTable($table) . ' WHERE ' . $where, 'table' => $table];
    }

    /**
     * @return array{sql: string, table: string}
     */
    private function parseCreate(): array
    {
        $this->expectKeyword('CREATE');
        $this->expectKeyword('TABLE');

        $ifNotExists = false;

        if ($this->matchKeyword('IF')) {
            $this->expectKeyword('NOT');
            $this->expectKeyword('EXISTS');
            $ifNotExists = true;
        }

        $table = $this->parseTableName();
        $this->tableVisible = $table;
        $this->expectPunct('(');

        $definitions = [];
        $columnCount = 0;

        do {
            $definition = $this->parseTableDefinition();

            if ($definition['column']) {
                $columnCount++;
            }

            $definitions[] = $definition['sql'];
        } while ($this->matchPunct(','));

        $this->expectPunct(')');

        if ($columnCount === 0 || $columnCount > self::MAX_COLUMNS) {
            throw new CodeLabSqlException('too_many_columns');
        }

        $sql = 'CREATE TABLE ' . ($ifNotExists ? 'IF NOT EXISTS ' : '')
            . $this->quoteTable($table)
            . " (\n  " . implode(",\n  ", $definitions) . "\n)"
            . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        return ['sql' => $sql, 'table' => $table];
    }

    /**
     * @return array{sql: string, column: bool}
     */
    private function parseTableDefinition(): array
    {
        $token = $this->peek();

        if ($token !== null && $token['t'] === 'ident' && $token['u'] === 'PRIMARY') {
            $this->next();
            $this->expectKeyword('KEY');
            $this->expectPunct('(');
            $columns = [];

            do {
                $columns[] = $this->quoteColumn($this->parseColumnRef());
            } while ($this->matchPunct(','));

            $this->expectPunct(')');

            return ['sql' => 'PRIMARY KEY (' . implode(', ', $columns) . ')', 'column' => false];
        }

        if ($token !== null && $token['t'] === 'ident' && $token['u'] === 'UNIQUE') {
            $this->next();
            $this->matchKeyword('KEY');
            $this->expectPunct('(');
            $columns = [];

            do {
                $columns[] = $this->quoteColumn($this->parseColumnRef());
            } while ($this->matchPunct(','));

            $this->expectPunct(')');

            return ['sql' => 'UNIQUE KEY (' . implode(', ', $columns) . ')', 'column' => false];
        }

        if ($token !== null && $token['t'] === 'ident' && in_array($token['u'], ['KEY', 'INDEX', 'CONSTRAINT', 'FOREIGN', 'REFERENCES', 'CHECK'], true)) {
            throw new CodeLabSqlException('not_allowed', 'Only columns, PRIMARY KEY and UNIQUE are supported.');
        }

        $column = $this->quoteColumn($this->parseColumnRef());
        $type   = $this->parseColumnType();

        $parts = [$column . ' ' . $type];
        $primary = false;

        while (true) {
            if ($this->matchKeyword('NOT')) {
                $this->expectKeyword('NULL');
                $parts[] = 'NOT NULL';
                continue;
            }

            if ($this->matchKeyword('NULL')) {
                continue;
            }

            if ($this->matchKeyword('AUTO_INCREMENT')) {
                $parts[] = 'AUTO_INCREMENT';
                continue;
            }

            if ($this->matchKeyword('PRIMARY')) {
                $this->expectKeyword('KEY');
                $primary = true;
                $parts[] = 'PRIMARY KEY';
                continue;
            }

            if ($this->matchKeyword('UNIQUE')) {
                $parts[] = 'UNIQUE';
                continue;
            }

            if ($this->matchKeyword('DEFAULT')) {
                $parts[] = 'DEFAULT ' . $this->parseDefaultValue();
                continue;
            }

            break;
        }

        return ['sql' => implode(' ', $parts), 'column' => true];
    }

    private function parseColumnType(): string
    {
        $token = $this->next();

        if ($token === null || $token['t'] !== 'ident') {
            throw new CodeLabSqlException('syntax', 'Expected a column type.');
        }

        $type = $token['u'];

        $simple = ['INT', 'INTEGER', 'BIGINT', 'SMALLINT', 'TINYINT', 'BOOLEAN', 'BOOL', 'FLOAT', 'DOUBLE', 'TEXT', 'DATE', 'DATETIME', 'TIME'];
        $sized  = ['VARCHAR' => 255, 'CHAR' => 255];
        $decimal = ['DECIMAL', 'NUMERIC'];

        if (in_array($type, $simple, true)) {
            if ($this->matchPunct('(')) {
                $this->parseNonNegativeInt();
                $this->expectPunct(')');
            }

            return strtolower($type);
        }

        if (isset($sized[$type])) {
            $this->expectPunct('(');
            $size = $this->parseNonNegativeInt();
            $this->expectPunct(')');

            if ($size < 1 || $size > $sized[$type]) {
                throw new CodeLabSqlException('syntax', 'VARCHAR/CHAR size must be between 1 and 255.');
            }

            return strtolower($type) . '(' . $size . ')';
        }

        if (in_array($type, $decimal, true)) {
            $this->expectPunct('(');
            $precision = $this->parseNonNegativeInt();

            if ($precision < 1 || $precision > 18) {
                throw new CodeLabSqlException('syntax', 'DECIMAL precision must be between 1 and 18.');
            }

            $scale = 0;

            if ($this->matchPunct(',')) {
                $scale = $this->parseNonNegativeInt();

                if ($scale > $precision) {
                    throw new CodeLabSqlException('syntax', 'DECIMAL scale cannot exceed precision.');
                }
            }

            $this->expectPunct(')');

            return 'decimal(' . $precision . ',' . $scale . ')';
        }

        throw new CodeLabSqlException('syntax', 'Unsupported column type.');
    }

    private function parseDefaultValue(): string
    {
        $token = $this->peek();

        if ($token === null) {
            throw new CodeLabSqlException('syntax', 'Expected a default value.');
        }

        if ($token['t'] === 'string') {
            $this->next();

            return self::connection()->quote($token['v']);
        }

        if ($token['t'] === 'number') {
            $this->next();

            return $token['v'];
        }

        if ($token['t'] === 'op' && $token['v'] === '-') {
            $this->next();
            $number = $this->next();

            if ($number === null || $number['t'] !== 'number') {
                throw new CodeLabSqlException('syntax', 'Expected a number after -.');
            }

            return '-' . $number['v'];
        }

        if ($token['t'] === 'ident' && in_array($token['u'], ['NULL', 'TRUE', 'FALSE'], true)) {
            $this->next();

            return $token['u'] === 'NULL' ? 'NULL' : ($token['u'] === 'TRUE' ? '1' : '0');
        }

        throw new CodeLabSqlException('syntax', 'Unsupported default value.');
    }

    // ------------------------------------------------------------ expressions

    private function parseExpression(): string
    {
        $left = $this->parseAnd();

        while ($this->matchKeyword('OR')) {
            $right = $this->parseAnd();
            $left  = '(' . $left . ' OR ' . $right . ')';
        }

        return $left;
    }

    private function parseAnd(): string
    {
        $left = $this->parseUnary();

        while ($this->matchKeyword('AND')) {
            $right = $this->parseUnary();
            $left  = '(' . $left . ' AND ' . $right . ')';
        }

        return $left;
    }

    private function parseUnary(): string
    {
        if ($this->matchKeyword('NOT')) {
            return 'NOT (' . $this->parseUnary() . ')';
        }

        if ($this->matchPunct('(')) {
            $this->depth++;

            if ($this->depth > 10) {
                throw new CodeLabSqlException('syntax', 'Condition is nested too deeply.');
            }

            $inner = $this->parseExpression();
            $this->depth--;
            $this->expectPunct(')');

            return '(' . $inner . ')';
        }

        return $this->parsePredicate();
    }

    private function parsePredicate(): string
    {
        $column = $this->quoteColumn($this->parseColumnRef());

        if ($this->matchKeyword('IS')) {
            $not = $this->matchKeyword('NOT');
            $this->expectKeyword('NULL');

            return $column . ' IS ' . ($not ? 'NOT ' : '') . 'NULL';
        }

        $not = false;

        if ($this->matchKeyword('NOT')) {
            $not = true;
        }

        if ($this->matchKeyword('LIKE')) {
            $value = $this->parseValue();

            if ($value['type'] !== 'string') {
                throw new CodeLabSqlException('syntax', 'LIKE needs a text value.');
            }

            return $column . ($not ? ' NOT' : '') . ' LIKE ' . $value['sql'];
        }

        if ($this->matchKeyword('IN')) {
            $this->expectPunct('(');
            $values = [];

            do {
                $value = $this->parseValue();

                if ($value['type'] === 'null') {
                    throw new CodeLabSqlException('syntax', 'NULL is not allowed inside IN ().');
                }

                $values[] = $value['sql'];

                if (count($values) > 50) {
                    throw new CodeLabSqlException('too_many_values');
                }
            } while ($this->matchPunct(','));

            $this->expectPunct(')');

            return $column . ($not ? ' NOT' : '') . ' IN (' . implode(', ', $values) . ')';
        }

        if ($not) {
            throw new CodeLabSqlException('syntax', 'Expected LIKE or IN after NOT.');
        }

        $operator = $this->next();

        if ($operator === null || $operator['t'] !== 'op' || !in_array($operator['v'], ['=', '<>', '!=', '<', '>', '<=', '>='], true)) {
            throw new CodeLabSqlException('syntax', 'Expected a comparison operator.');
        }

        $value = $this->parseValue();

        if ($value['type'] === 'null') {
            throw new CodeLabSqlException('syntax', 'Use IS NULL instead of comparing with NULL.');
        }

        $symbol = $operator['v'] === '!=' ? '<>' : $operator['v'];

        return $column . ' ' . $symbol . ' ' . $value['sql'];
    }

    /**
     * @return array{sql: string, type: string}
     */
    private function parseValue(): array
    {
        $token = $this->peek();

        if ($token === null) {
            throw new CodeLabSqlException('syntax', 'Expected a value.');
        }

        if ($token['t'] === 'string') {
            $this->next();
            $this->assertParamBudget();

            $this->params[] = $token['v'];

            return ['sql' => '?', 'type' => 'string'];
        }

        if ($token['t'] === 'number') {
            $this->next();
            $this->assertParamBudget();

            $number = $token['v'];
            $this->params[] = strpos($number, '.') !== false ? (float) $number : (int) $number;

            return ['sql' => '?', 'type' => 'number'];
        }

        if ($token['t'] === 'op' && $token['v'] === '-') {
            $this->next();
            $number = $this->next();

            if ($number === null || $number['t'] !== 'number') {
                throw new CodeLabSqlException('syntax', 'Expected a number after -.');
            }

            $this->assertParamBudget();
            $this->params[] = strpos($number['v'], '.') !== false ? -(float) $number['v'] : -(int) $number['v'];

            return ['sql' => '?', 'type' => 'number'];
        }

        if ($token['t'] === 'ident' && in_array($token['u'], ['NULL', 'TRUE', 'FALSE'], true)) {
            $this->next();

            if ($token['u'] === 'NULL') {
                return ['sql' => 'NULL', 'type' => 'null'];
            }

            return ['sql' => $token['u'] === 'TRUE' ? '1' : '0', 'type' => 'number'];
        }

        throw new CodeLabSqlException('syntax', 'Expected a text, number, TRUE, FALSE or NULL value.');
    }

    private function parseValueSql(): string
    {
        return $this->parseValue()['sql'];
    }

    // -------------------------------------------------------------- helpers

    private function parseTableName(): string
    {
        $identifier = $this->parseIdentifier();

        if (strlen($this->prefix . $identifier) > 64) {
            throw new CodeLabSqlException('identifier_too_long');
        }

        return strtolower($identifier);
    }

    private function parseColumnRef(): string
    {
        $column = $this->parseIdentifier();

        if ($this->matchPunct('.')) {
            $qualifier = $this->parseIdentifier();

            if ($this->tableVisible !== '' && strtolower($qualifier) !== $this->tableVisible) {
                throw new CodeLabSqlException('syntax', 'Only the current table can be used in a column reference.');
            }

            $column = $this->parseIdentifier();
        }

        return $column;
    }

    private function parseIdentifier(): string
    {
        $token = $this->next();

        if ($token === null || $token['t'] !== 'ident') {
            throw new CodeLabSqlException('syntax', 'Expected an identifier.', $token['p'] ?? 0);
        }

        $value = $token['v'];

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $value) !== 1) {
            throw new CodeLabSqlException('syntax', 'Unsupported identifier.', $token['p']);
        }

        return $value;
    }

    private function parseNonNegativeInt(): int
    {
        $token = $this->next();

        if ($token === null || $token['t'] !== 'number' || strpos($token['v'], '.') !== false) {
            throw new CodeLabSqlException('syntax', 'Expected a whole number.');
        }

        return (int) $token['v'];
    }

    private function quoteTable(string $table): string
    {
        return '`' . $this->prefix . $table . '`';
    }

    private function quoteColumn(string $column): string
    {
        return '`' . $column . '`';
    }

    private function assertParamBudget(): void
    {
        if (count($this->params) >= self::MAX_PARAMS) {
            throw new CodeLabSqlException('too_many_values');
        }
    }

    private function assertTableBudget(): void
    {
        try {
            if (count(self::tables($this->userId)) >= self::MAX_TABLES) {
                throw new CodeLabSqlException('table_limit');
            }
        } catch (CodeLabSqlException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new CodeLabSqlException('unavailable');
        }
    }

    private function expectEnd(): void
    {
        if ($this->matchPunct(';')) {
            if ($this->peek() !== null && $this->peek()['t'] !== 'eof') {
                throw new CodeLabSqlException('multiple_statements');
            }

            return;
        }

        $token = $this->peek();

        if ($token !== null && $token['t'] !== 'eof') {
            throw new CodeLabSqlException('multiple_statements', '', $token['p']);
        }
    }

    /**
     * @return array{t: string, v: string, u: string, p: int}|null
     */
    private function peek(): ?array
    {
        return $this->tokens[$this->pos] ?? null;
    }

    /**
     * @return array{t: string, v: string, u: string, p: int}
     */
    private function next(): array
    {
        $token = $this->tokens[$this->pos] ?? ['t' => 'eof', 'v' => '', 'u' => '', 'p' => 0];
        $this->pos++;

        return $token;
    }

    private function matchKeyword(string $keyword): bool
    {
        $token = $this->peek();

        if ($token !== null && $token['t'] === 'ident' && $token['u'] === $keyword) {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function expectKeyword(string $keyword): void
    {
        if (!$this->matchKeyword($keyword)) {
            $token = $this->peek();
            throw new CodeLabSqlException('syntax', 'Expected ' . $keyword . '.', $token['p'] ?? 0);
        }
    }

    private function matchPunct(string $punct): bool
    {
        $token = $this->peek();

        if ($token !== null && $token['t'] === 'punct' && $token['v'] === $punct) {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function matchStar(): bool
    {
        $token = $this->peek();

        if ($token !== null && $token['t'] === 'op' && $token['v'] === '*') {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function expectPunct(string $punct): void
    {
        if (!$this->matchPunct($punct)) {
            $token = $this->peek();
            throw new CodeLabSqlException('syntax', 'Expected ' . $punct . '.', $token['p'] ?? 0);
        }
    }

    private function expectOp(string $operator): void
    {
        $token = $this->peek();

        if ($token !== null && $token['t'] === 'op' && $token['v'] === $operator) {
            $this->pos++;

            return;
        }

        throw new CodeLabSqlException('syntax', 'Expected ' . $operator . '.', $token['p'] ?? 0);
    }

    // ------------------------------------------------------------ execution

    /**
     * @param array<int, string|int|float> $params
     * @return array<string, mixed>
     */
    private function executeBuilt(string $type, string $sql, array $params, string $table): array
    {
        $pdo   = self::connection();
        $start = microtime(true);

        try {
            $statement = $pdo->prepare($sql);
            $statement->execute($params);

            $result = [
                'statement'   => $type,
                'table'       => $table,
                'columns'     => [],
                'rows'        => [],
                'row_count'   => 0,
                'affected'    => 0,
                'insert_id'   => 0,
                'message'     => '',
                'truncated'   => $this->limitClamped,
                'elapsed_ms'  => 0.0,
            ];

            if ($type === 'SELECT') {
                $result['columns'] = $this->columnNames($statement);
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
                $truncated = count($rows) > self::MAX_ROWS;
                $rows = array_slice($rows, 0, self::MAX_ROWS);
                $result['rows'] = $rows;
                $result['row_count'] = count($rows);
                $result['truncated'] = $result['truncated'] || $truncated;
                $result['message'] = $result['truncated']
                    ? 'Showing the first ' . self::MAX_ROWS . ' rows.'
                    : '';
            } else {
                $result['affected'] = $statement->rowCount();
                $result['insert_id'] = (int) $pdo->lastInsertId();
                $result['message'] = $type === 'CREATE'
                    ? 'Statement executed.'
                    : ($result['affected'] . ' row(s) affected.');
            }

            $result['elapsed_ms'] = round((microtime(true) - $start) * 1000, 2);

            return $result;
        } catch (PDOException $exception) {
            throw new CodeLabSqlException('db_error', self::cleanError($exception->getMessage(), $this->prefix));
        }
    }

    /**
     * @return array<int, string>
     */
    private function columnNames(\PDOStatement $statement): array
    {
        $columns = [];

        for ($i = 0; $i < $statement->columnCount(); $i++) {
            $meta = $statement->getColumnMeta($i);
            $columns[] = is_array($meta) && isset($meta['name']) ? (string) $meta['name'] : ('column_' . ($i + 1));
        }

        return $columns;
    }

    private static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        if (self::$unavailable) {
            throw new CodeLabSqlException('unavailable');
        }

        $name = (string) Config::get('db.lab_name', '');
        $main = (string) Config::get('db.name', '');

        if ($name === '' || preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) !== 1 || $name === $main) {
            self::$unavailable = true;
            throw new CodeLabSqlException('unavailable');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            (string) Config::get('db.host', '127.0.0.1'),
            (int) Config::get('db.port', 3306),
            $name,
            (string) Config::get('db.charset', 'utf8mb4')
        );

        try {
            self::$pdo = new PDO(
                $dsn,
                (string) Config::get('db.user', ''),
                (string) Config::get('db.pass', ''),
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_TIMEOUT            => 3,
                ]
            );

            // MariaDB and MySQL use different session timeout variables. Both
            // are best-effort; the parser already bounds every statement.
            try {
                self::$pdo->exec('SET SESSION max_statement_time = 2');
            } catch (Throwable $exception) {
                try {
                    self::$pdo->exec('SET SESSION MAX_EXECUTION_TIME = 2000');
                } catch (Throwable $ignored) {
                    // Neither variable exists: keep the parser-level limits.
                }
            }
        } catch (PDOException $exception) {
            self::$unavailable = true;
            throw new CodeLabSqlException('unavailable');
        }

        return self::$pdo;
    }

    private static function cleanError(string $message, string $prefix): string
    {
        $labName = (string) Config::get('db.lab_name', '');

        $message = str_replace([$labName . '.', $labName, $prefix], ['', '', ''], $message);
        // Drop driver jargon so only the human-readable cause reaches the UI.
        $message = preg_replace('/^SQLSTATE\[[A-Z0-9]+\][:]?\s*/i', '', $message) ?? $message;
        $message = preg_replace('/\bPDOException\b[:]?\s*/i', '', $message) ?? $message;
        $message = preg_replace('/\bu\d+_/', '', $message) ?? $message;
        $message = preg_replace('/\s+/', ' ', $message) ?? $message;

        if (strlen($message) > 300) {
            $message = substr($message, 0, 300) . '…';
        }

        return trim($message);
    }
}
