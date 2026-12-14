<?php

declare(strict_types=1);

/**
 * Phase 13 — service tests for the Novavix Code Lab.
 *
 * Covers project/file ownership, validation and limits (CodeLab) and the
 * isolated SQL playground (CodeLabSql): allow-list, denials, namespacing,
 * row/table limits and the "unavailable" path when db.lab_name is missing.
 *
 * Run: php tests/code-lab.php
 *
 * Only the isolated *_test database and the *_lab_test training database are
 * used. Fixtures are removed afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Lang;
use App\Services\CodeLab;
use App\Services\CodeLabSql;
use App\Services\CodeLabSqlException;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function labCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function labExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param callable(): mixed $callback
 */
function labThrows(callable $callback, string $code, string $label): void
{
    try {
        $callback();
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() !== $code) {
            throw new RuntimeException($label . ': expected ' . $code . ', got ' . $exception->getMessage());
        }

        return;
    }

    throw new RuntimeException($label . ': expected ' . $code . ', nothing was thrown');
}

function labSqlThrows(int $userId, string $sql, string $code, string $label): void
{
    try {
        CodeLabSql::execute((int) $userId, $sql);
    } catch (CodeLabSqlException $exception) {
        if ($exception->errorCode !== $code) {
            throw new RuntimeException(
                $label . ': expected ' . $code . ', got ' . $exception->errorCode . ' (' . $exception->getMessage() . ')'
            );
        }

        return;
    }

    throw new RuntimeException($label . ': expected ' . $code . ', nothing was thrown');
}

function labRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    labExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function labUser(int $roleId, string $first, string $last, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash('CodeLabSvc12345', PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

function labLabPdo(): PDO
{
    return new PDO(
        'mysql:host=' . Config::get('db.host') . ';port=' . Config::get('db.port')
            . ';dbname=' . Config::get('db.lab_name') . ';charset=utf8mb4',
        (string) Config::get('db.user'),
        (string) Config::get('db.pass'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

function labDropTables(PDO $pdo, string $prefix): void
{
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $table = (string) $table;

        if (strpos($table, $prefix) === 0) {
            $pdo->exec('DROP TABLE `' . $table . '`');
        }
    }
}

Lang::load('ar');

$suffix    = bin2hex(random_bytes(6));
$emailBase = 'phase13.svc.' . $suffix . '.';
$studentRole = labRoleId('student');

$userA = labUser($studentRole, 'Nour', 'Hassan', $emailBase . 'a@novavix.test');
$userB = labUser($studentRole, 'Omar', 'Samir', $emailBase . 'b@novavix.test');

$labPdo   = labLabPdo();
$prefixA  = 'u' . $userA . '_';
$prefixB  = 'u' . $userB . '_';
labDropTables($labPdo, $prefixA);
labDropTables($labPdo, $prefixB);

try {
    // ----------------------------------------------------------- languages

    labCheck('Language table maps run support correctly', static function () {
        $languages = CodeLab::languages();
        labExpect(count($languages) === 14, 'expected 14 languages, got ' . count($languages));

        foreach (['html', 'css', 'js'] as $code) {
            labExpect(($languages[$code]['run'] ?? '') === 'preview', $code . ' must run in the preview');
            labExpect(($languages[$code]['support'] ?? '') === 'run', $code . ' support must be run');
        }

        labExpect(($languages['sql']['run'] ?? '') === 'sql', 'sql run mode');
        labExpect(($languages['php']['run'] ?? '') === 'none', 'php must never run');
        labExpect(($languages['php']['support'] ?? '') === 'edit', 'php must be editing only');

        foreach (['py', 'cs', 'java', 'cpp', 'c', 'json', 'xml', 'md', 'txt'] as $code) {
            labExpect(($languages[$code]['run'] ?? '') === 'none', $code . ' must not run');
        }

        return '3 preview, 1 sql, 10 edit';
    });

    labCheck('Templates use known languages', static function () {
        $templates = CodeLab::templates();

        foreach ($templates as $name => $files) {
            labExpect($files !== [], 'template ' . $name . ' has no files');

            foreach ($files as $file) {
                labExpect(isset(CodeLab::languages()[$file['language']]), 'unknown language in ' . $name);
                labExpect(CodeLab::languageForPath($file['path']) === $file['language'], 'extension mismatch in ' . $name);
            }
        }

        return count($templates) . ' templates';
    });

    // ------------------------------------------------- projects and files

    labCheck('Project names are validated', function () use ($userA) {
        labThrows(fn () => CodeLab::createProject($userA, '   ', 'blank'), 'invalid_name', 'blank name');
        labThrows(fn () => CodeLab::createProject($userA, str_repeat('a', 81), 'blank'), 'invalid_name', 'long name');
        labThrows(fn () => CodeLab::createProject($userA, "bad\0name", 'blank'), 'invalid_name', 'control char');

        return '3 rejected';
    });

    labCheck('Template project creates its files', function () use ($userA) {
        $project = CodeLab::createProject($userA, 'CSS practice', 'css');
        $loaded  = CodeLab::projectFor($userA, (int) $project['id'], true);

        labExpect($loaded !== null, 'project not found');
        labExpect(count($loaded['files']) === 2, 'expected 2 files');

        $paths = array_column($loaded['files'], 'path');
        sort($paths);
        labExpect($paths === ['index.html', 'style.css'], 'paths: ' . json_encode($paths));

        foreach ($loaded['files'] as $file) {
            labExpect(isset($file['content']) && $file['content'] !== '', 'content missing for ' . $file['path']);
        }

        labThrows(fn () => CodeLab::createProject($userA, 'CSS practice', 'blank'), 'duplicate_name', 'duplicate project');

        return 'index.html + style.css';
    });

    labCheck('Unknown template falls back to blank', function () use ($userA) {
        $project = CodeLab::createProject($userA, 'Fallback', 'does-not-exist');
        $loaded  = CodeLab::projectFor($userA, (int) $project['id'], true);

        labExpect(count($loaded['files']) === 1, 'expected one file');
        labExpect($loaded['files'][0]['path'] === 'index.html', 'blank template path');

        return 'index.html';
    });

    labCheck('File paths are validated', function () use ($userA) {
        $project = CodeLab::createProject($userA, 'Paths', 'blank');
        $id      = (int) $project['id'];

        foreach (['../evil.html', 'a/../b.html', 'a//b.html', 'a/b/c/d.html', '.hidden.html', '-start.html', 'bad name.html'] as $bad) {
            labThrows(fn () => CodeLab::createFile($userA, $id, $bad), 'invalid_path', 'path ' . $bad);
        }

        labThrows(fn () => CodeLab::createFile($userA, $id, 'tool.exe'), 'invalid_extension', 'unknown extension');
        labThrows(fn () => CodeLab::createFile($userA, $id, 'index.html'), 'duplicate_path', 'duplicate path');

        $file = CodeLab::createFile($userA, $id, 'scripts/app.js', 'console.log(1);');
        labExpect($file['path'] === 'scripts/app.js', 'nested path');
        labExpect($file['language'] === 'js', 'nested language');

        return '7 rejected, 1 accepted';
    });

    labCheck('Paths accept only safe segments', static function () {
        labExpect(CodeLab::cleanPath('index.html') === 'index.html', 'simple path');
        labExpect(CodeLab::cleanPath('assets/css/app.css') === 'assets/css/app.css', 'three segments');
        labExpect(CodeLab::cleanPath('/index.html') === 'index.html', 'leading slash stripped');
        labExpect(CodeLab::cleanPath('src\\main.cpp') === 'src/main.cpp', 'backslash normalised');

        foreach (['', 'a/b/c/d.html', 'a//b.html', './a.html', 'a/..', str_repeat('a', 61) . '.html'] as $bad) {
            labExpect(CodeLab::cleanPath($bad) === null, 'should reject: ' . $bad);
        }

        return '4 accepted, 6 rejected';
    });

    labCheck('Extensions map to languages', static function () {
        $map = [
            'x.htm' => 'html', 'X.HTML' => 'html', 'a.mjs' => 'js', 'a.cc' => 'cpp',
            'a.hpp' => 'cpp', 'a.markdown' => 'md', 'a.txt' => 'txt',
        ];

        foreach ($map as $path => $language) {
            labExpect(CodeLab::languageForPath($path) === $language, $path . ' -> ' . $language);
        }

        labExpect(CodeLab::languageForPath('a.exe') === null, 'exe must be rejected');
        labExpect(CodeLab::languageForPath('noext') === null, 'extensionless must be rejected');

        return '7 mapped, 2 rejected';
    });

    labCheck('File content respects the byte limits', function () use ($userA) {
        $project = CodeLab::createProject($userA, 'Sizes', 'blank');
        $id      = (int) $project['id'];

        labThrows(
            fn () => CodeLab::createFile($userA, $id, 'big.txt', str_repeat('a', CodeLab::MAX_FILE_BYTES + 1)),
            'file_too_large',
            'create oversized file'
        );

        // NUL content is rejected by cleanContent; createFile must fail, not store it.
        labThrows(
            fn () => CodeLab::createFile($userA, $id, 'nul.txt', "abc\x00def"),
            'file_too_large',
            'nul content'
        );

        return 'limits enforced';
    });

    labCheck('Project total size is enforced', function () use ($userA) {
        $project = CodeLab::createProject($userA, 'Big project', 'blank');
        $id      = (int) $project['id'];

        for ($i = 1; $i <= 4; $i++) {
            CodeLab::createFile($userA, $id, 'part' . $i . '.txt', str_repeat('a', 250000));
        }

        labThrows(
            fn () => CodeLab::createFile($userA, $id, 'part5.txt', str_repeat('b', 100000)),
            'project_too_large',
            'project total'
        );

        return '1 MB ceiling';
    });

    // ------------------------------------------------------------ ownership

    labCheck('Another student cannot read or write my project', function () use ($userA, $userB) {
        $project  = CodeLab::createProject($userA, 'Private A', 'html');
        $projectId = (int) $project['id'];
        $loaded   = CodeLab::projectFor($userA, $projectId, true);
        $fileId   = (int) $loaded['files'][0]['id'];

        labExpect(CodeLab::projectFor($userB, $projectId) === null, 'B read A project');

        labThrows(fn () => CodeLab::createFile($userB, $projectId, 'steal.txt'), 'not_found', 'B create file');
        labThrows(fn () => CodeLab::saveFile($userB, $fileId, 'hacked'), 'not_found', 'B save file');
        labThrows(fn () => CodeLab::deleteFile($userB, $fileId), 'not_found', 'B delete file');
        labThrows(fn () => CodeLab::renameProject($userB, $projectId, 'Hijacked'), 'not_found', 'B rename project');
        labThrows(fn () => CodeLab::deleteProject($userB, $projectId), 'not_found', 'B delete project');

        return '5 writes + 1 read rejected';
    });

    labCheck('Save, rename and delete behave for the owner', function () use ($userA) {
        $project  = CodeLab::createProject($userA, 'Owner', 'blank');
        $projectId = (int) $project['id'];
        $loaded   = CodeLab::projectFor($userA, $projectId, true);
        $fileId   = (int) $loaded['files'][0]['id'];

        $saved = CodeLab::saveFile($userA, $fileId, '<h1>Hi</h1>', 'main.html');
        labExpect($saved['path'] === 'main.html', 'renamed path');
        labExpect($saved['language'] === 'html', 'renamed language');
        labExpect($saved['size'] === 11, 'saved size');

        labThrows(fn () => CodeLab::saveFile($userA, $fileId, 'x', 'tool.exe'), 'invalid_extension', 'rename extension');
        labThrows(fn () => CodeLab::saveFile($userA, $fileId, 'x', '../x.html'), 'invalid_path', 'rename traversal');

        CodeLab::renameProject($userA, $projectId, 'Owner renamed');
        $renamed = CodeLab::projectFor($userA, $projectId);
        labExpect($renamed['name'] === 'Owner renamed', 'project rename');

        CodeLab::deleteFile($userA, $fileId);
        $afterFile = CodeLab::projectFor($userA, $projectId, true);
        labExpect($afterFile['files'] === [], 'file not deleted');

        CodeLab::deleteProject($userA, $projectId);
        labExpect(CodeLab::projectFor($userA, $projectId) === null, 'project not deleted');

        return 'save + rename + delete';
    });

    labCheck('Duplicating a project copies files with unique names and ownership', function () use ($userA, $userB) {
        $source = CodeLab::createProject($userA, 'Copy source', 'css');
        $sourceId = (int) $source['id'];
        $first = CodeLab::duplicateProject($userA, $sourceId);
        labExpect($first['name'] === 'Copy source - نسخة', 'first copy name: ' . $first['name']);

        $copy = CodeLab::projectFor($userA, (int) $first['id'], true);
        $origin = CodeLab::projectFor($userA, $sourceId, true);
        labExpect($copy !== null && count($copy['files']) === count($origin['files']), 'copy file count');
        $originPaths = array_column($origin['files'], 'path');
        $copyPaths = array_column($copy['files'], 'path');
        sort($originPaths);
        sort($copyPaths);
        labExpect($originPaths === $copyPaths, 'copy paths');
        foreach ($copy['files'] as $file) {
            labExpect((string) $file['content'] !== '', 'copy content empty');
        }

        $second = CodeLab::duplicateProject($userA, $sourceId);
        labExpect($second['name'] === 'Copy source - نسخة 2', 'second copy name: ' . $second['name']);
        labThrows(fn () => CodeLab::duplicateProject($userB, $sourceId), 'not_found', 'foreign duplicate');

        return '2 copies, foreign blocked';
    });

    labCheck('Summary counts projects and files', function () use ($userB) {
        CodeLab::createProject($userB, 'Summary B', 'blank');

        $summary = CodeLab::summary($userB);

        labExpect($summary['projects'] >= 1, 'projects count');
        labExpect($summary['files'] >= 1, 'files count');
        labExpect($summary['last_project'] !== null, 'last project');
        labExpect($summary['last_file'] !== null, 'last file');

        return $summary['projects'] . ' projects, ' . $summary['files'] . ' files';
    });

    // ------------------------------------------------------------------ SQL

    labCheck('SQL playground is available in testing', static function () {
        labExpect(CodeLabSql::isAvailable(), 'lab database is not reachable');

        return (string) Config::get('db.lab_name');
    });

    labCheck('SQL create, insert, select, update and delete work', function () use ($userA) {
        $created = CodeLabSql::execute($userA, "CREATE TABLE students (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(60) NOT NULL,
            grade INT DEFAULT 0
        )");
        labExpect($created['statement'] === 'CREATE', 'create statement');
        labExpect($created['table'] === 'students', 'create table name');

        $inserted = CodeLabSql::execute($userA, "INSERT INTO students (name, grade) VALUES ('Mona', 90), ('Ali', 75)");
        labExpect($inserted['affected'] === 2, 'insert affected ' . $inserted['affected']);
        labExpect($inserted['insert_id'] > 0, 'insert id');

        $selected = CodeLabSql::execute($userA, 'SELECT * FROM students ORDER BY grade DESC');
        labExpect($selected['statement'] === 'SELECT', 'select statement');
        labExpect(array_column($selected['rows'], 'name') === ['Mona', 'Ali'], 'row order');
        labExpect(in_array('id', $selected['columns'], true), 'id column');

        $count = CodeLabSql::execute($userA, 'SELECT COUNT(*) AS total FROM students WHERE grade >= 80');
        labExpect((int) $count['rows'][0]['total'] === 1, 'count');

        $updated = CodeLabSql::execute($userA, "UPDATE students SET grade = 95 WHERE name = 'Mona'");
        labExpect($updated['affected'] === 1, 'update affected');

        $like = CodeLabSql::execute($userA, "SELECT name, grade FROM students WHERE name LIKE 'M%'");
        labExpect(count($like['rows']) === 1, 'like rows');

        $deleted = CodeLabSql::execute($userA, 'DELETE FROM students WHERE grade < 80');
        labExpect($deleted['affected'] === 1, 'delete affected');

        $trailing = CodeLabSql::execute($userA, 'SELECT * FROM students;');
        labExpect(count($trailing['rows']) === 1, 'trailing semicolon');

        $quoted = CodeLabSql::execute($userA, 'SELECT * FROM `students` LIMIT 1 OFFSET 0');
        labExpect(count($quoted['rows']) === 1, 'quoted identifier');

        return 'CRUD + LIKE + LIMIT';
    });

    labCheck('Two students share a table name without sharing rows', function () use ($userA, $userB) {
        CodeLabSql::execute($userB, 'CREATE TABLE students (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, note TEXT)');
        CodeLabSql::execute($userB, "INSERT INTO students (note) VALUES ('private to B')");

        $a = CodeLabSql::execute($userA, 'SELECT * FROM students');
        labExpect(count($a['rows']) === 1, 'A sees ' . count($a['rows']) . ' rows');
        labExpect(isset($a['rows'][0]['name']), 'A sees its own columns');

        $b = CodeLabSql::execute($userB, 'SELECT * FROM students');
        labExpect(count($b['rows']) === 1, 'B sees ' . count($b['rows']) . ' rows');
        labExpect(($b['rows'][0]['note'] ?? '') === 'private to B', 'B note');

        $tablesA = CodeLabSql::tables($userA);
        $tablesB = CodeLabSql::tables($userB);
        labExpect(array_column($tablesA, 'name') === ['students'], 'A table list ' . json_encode($tablesA));
        labExpect(array_column($tablesB, 'name') === ['students'], 'B table list ' . json_encode($tablesB));

        $details = CodeLabSql::tableDetails($userA, 'students');
        labExpect(count($details['rows']) === 1, 'table details rows');
        labExpect($details['columns'] !== [], 'table details columns');

        return 'namespaced by user';
    });

    labCheck('Namespaced table names cannot reach another student', function () use ($userA, $userB) {
        labSqlThrows($userA, 'SELECT * FROM u' . $userB . '_students', 'db_error', 'cross prefix');

        // An academy table name is treated as a local name, never the academy DB.
        labSqlThrows($userA, 'SELECT * FROM nv_users', 'db_error', 'academy table');
        labSqlThrows($userA, "INSERT INTO nv_users (email) VALUES ('x@y.z')", 'db_error', 'academy insert');

        return '3 blocked';
    });

    labCheck('Unsafe statements are rejected before reaching MySQL', function () use ($userA) {
        labSqlThrows($userA, 'SELECT * FROM students; DROP TABLE students', 'multiple_statements', 'multi statement');
        labSqlThrows($userA, 'DROP TABLE students', 'not_allowed', 'drop');
        labSqlThrows($userA, 'DROP DATABASE ' . Config::get('db.lab_name'), 'not_allowed', 'drop database');
        labSqlThrows($userA, 'TRUNCATE TABLE students', 'not_allowed', 'truncate');
        labSqlThrows($userA, 'GRANT ALL ON *.* TO x', 'not_allowed', 'grant');
        labSqlThrows($userA, 'CREATE USER x', 'syntax', 'create user');
        labSqlThrows($userA, "LOAD DATA INFILE '/etc/passwd' INTO TABLE students", 'not_allowed', 'load data');
        labSqlThrows($userA, "SELECT * INTO OUTFILE '/tmp/x' FROM students", 'syntax', 'outfile');
        labSqlThrows($userA, 'ALTER TABLE students ADD x INT', 'not_allowed', 'alter');
        labSqlThrows($userA, 'RENAME TABLE students TO stolen', 'not_allowed', 'rename');
        labSqlThrows($userA, 'UPDATE students SET grade = 1', 'where_required', 'update without where');
        labSqlThrows($userA, 'DELETE FROM students', 'where_required', 'delete without where');
        labSqlThrows($userA, 'SELECT * FROM students, nv_users', 'multiple_statements', 'join');
        labSqlThrows($userA, 'SELECT * FROM students WHERE id IN (SELECT id FROM nv_users)', 'syntax', 'subquery');
        labSqlThrows($userA, 'SELECT * FROM information_schema.tables', 'multiple_statements', 'information schema');
        labSqlThrows($userA, 'SELECT * FROM students UNION SELECT * FROM nv_users', 'multiple_statements', 'union');

        return '16 blocked';
    });

    labCheck('Query guards enforce size and characters', function () use ($userA) {
        labSqlThrows($userA, '   ', 'empty', 'empty query');
        labSqlThrows(
            $userA,
            'SELECT * FROM students WHERE name = ' . str_repeat("'x' OR ", 700) . "'x'",
            'too_long',
            'too long'
        );
        labSqlThrows($userA, "SELECT * FROM students WHERE name = 'a' \x01", 'unsupported_char', 'control char');

        return '3 guards';
    });

    labCheck('Errors never expose the lab database name', function () use ($userA) {
        try {
            CodeLabSql::execute($userA, 'SELECT missing_column FROM students');
        } catch (CodeLabSqlException $exception) {
            labExpect($exception->errorCode === 'db_error', 'unexpected code');
            labExpect(stripos($exception->getMessage(), (string) Config::get('db.lab_name')) === false, 'lab db leaked');
            labExpect(stripos($exception->getMessage(), 'u' . $userA . '_') === false, 'prefix leaked');

            return 'sanitised message';
        }

        throw new RuntimeException('unknown column did not fail');
    });

    labCheck('Missing tables report a clean message without driver jargon', function () use ($userA) {
        try {
            CodeLabSql::tableDetails($userA, 'definitely_missing');
        } catch (CodeLabSqlException $exception) {
            labExpect($exception->errorCode === 'db_error', 'unexpected code');
            labExpect(stripos($exception->getMessage(), 'SQLSTATE') === false, 'SQLSTATE leaked');
            labExpect(stripos($exception->getMessage(), 'PDOException') === false, 'PDOException leaked');
            labExpect(stripos($exception->getMessage(), (string) Config::get('db.lab_name')) === false, 'lab db leaked');
            labExpect(stripos($exception->getMessage(), 'u' . $userA . '_') === false, 'prefix leaked');

            return 'clean: ' . $exception->getMessage();
        }

        throw new RuntimeException('missing table did not fail');
    });

    labCheck('SELECT is capped at 100 rows and 20 tables', function () use ($userA) {
        CodeLabSql::execute($userA, 'CREATE TABLE many (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, v INT DEFAULT 0)');

        for ($batch = 0; $batch < 3; $batch++) {
            $values = [];
            for ($i = 0; $i < 40; $i++) {
                $values[] = '(' . ($batch * 40 + $i + 1) . ')';
            }
            CodeLabSql::execute($userA, 'INSERT INTO many (v) VALUES ' . implode(', ', $values));
        }

        $result = CodeLabSql::execute($userA, 'SELECT * FROM many');
        labExpect($result['row_count'] === CodeLabSql::MAX_ROWS, 'row cap ' . $result['row_count']);
        labExpect($result['truncated'] === true, 'truncated flag');

        $tables = count(CodeLabSql::tables($userA));

        for ($i = $tables; $i < CodeLabSql::MAX_TABLES; $i++) {
            CodeLabSql::execute($userA, "CREATE TABLE cap{$i} (id INT NOT NULL PRIMARY KEY)");
        }

        labSqlThrows(
            $userA,
            'CREATE TABLE capOverflow (id INT NOT NULL PRIMARY KEY)',
            'table_limit',
            'table budget'
        );

        labSqlThrows($userA, 'SELECT * FROM `bad;name`', 'syntax', 'bad table identifier');
        try {
            CodeLabSql::tableDetails($userA, '../x');
        } catch (CodeLabSqlException $exception) {
            labExpect($exception->errorCode === 'invalid_table', 'details invalid table');
        }

        return '100 rows, 20 tables';
    });

    labCheck('SQL reset drops only the caller tables', function () use ($userA, $userB) {
        $tablesA = CodeLabSql::tables($userA);
        labExpect(count($tablesA) > 0, 'no tables to reset');
        CodeLabSql::execute($userB, 'CREATE TABLE b_keep (id INT NOT NULL PRIMARY KEY)');

        $dropped = CodeLabSql::reset($userA);
        labExpect($dropped === count($tablesA), 'dropped ' . $dropped . ' of ' . count($tablesA));
        labExpect(CodeLabSql::tables($userA) === [], 'caller tables remain');

        $tablesB = array_column(CodeLabSql::tables($userB), 'name');
        sort($tablesB);
        labExpect(in_array('students', $tablesB, true) && in_array('b_keep', $tablesB, true), 'other user tables touched: ' . json_encode($tablesB));

        try {
            CodeLabSql::reset(0);
            throw new RuntimeException('invalid user accepted');
        } catch (CodeLabSqlException $exception) {
            labExpect($exception->errorCode === 'not_allowed', 'invalid user code ' . $exception->errorCode);
        }

        return $dropped . ' dropped, B kept ' . count($tablesB);
    });

    labCheck('Missing lab database reports unavailable, never the academy DB', static function () {
        $code = 'require ' . var_export(NV_BASE_PATH . '/tests/bootstrap.php', true) . ';'
            . '$items = App\Core\Config::all();'
            . '$items["db"]["lab_name"] = "";'
            . 'App\Core\Config::load($items);'
            . 'echo App\Services\CodeLabSql::isAvailable() ? "yes" : "no";'
            . 'try { App\Services\CodeLabSql::execute(1, "SELECT * FROM t"); }'
            . 'catch (App\Services\CodeLabSqlException $e) { echo ":", $e->errorCode; }';

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, '-r', $code], $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('unable to start probe process');
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        labExpect($exit === 0, 'probe exited ' . $exit . ': ' . trim($stderr));
        labExpect(trim($stdout) === 'no:unavailable', 'probe output ' . trim($stdout));

        return '503 path';
    });

    // Limits run last: user A is filled to the project ceiling here.
    labCheck('Project and file limits are enforced', function () use ($userA, $userB) {
        $existing = (int) DB::scalar('SELECT COUNT(*) FROM nv_lab_projects WHERE user_id = ?', [$userA]);

        for ($i = $existing; $i < CodeLab::MAX_PROJECTS; $i++) {
            CodeLab::createProject($userA, 'Limit ' . $i, 'blank');
        }

        labThrows(
            fn () => CodeLab::createProject($userA, 'One more', 'blank'),
            'project_limit',
            'project limit'
        );

        $project   = CodeLab::createProject($userB, 'File limit', 'blank');
        $projectId = (int) $project['id'];

        for ($i = 1; $i < CodeLab::MAX_FILES; $i++) {
            CodeLab::createFile($userB, $projectId, 'f' . $i . '.txt', 'x');
        }

        labThrows(
            fn () => CodeLab::createFile($userB, $projectId, 'f-extra.txt', 'x'),
            'file_limit',
            'file limit'
        );

        return CodeLab::MAX_PROJECTS . ' projects, ' . CodeLab::MAX_FILES . ' files';
    });
} finally {
    labDropTables($labPdo, $prefixA);
    labDropTables($labPdo, $prefixB);

    DB::execute('DELETE FROM nv_users WHERE id IN (?, ?)', [$userA, $userB]);
}

// ---------------------------------------------------------------- report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 13 Code Lab service suite' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'];
        if ($result['detail'] !== '') {
            echo ' — ' . $result['detail'];
        }
        echo PHP_EOL;
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
