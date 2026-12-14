<?php

declare(strict_types=1);

/**
 * Phase 13 — HTTP tests for the Novavix Code Lab.
 *
 * Covers authentication, CSRF, project/file ownership (IDOR), validation,
 * the sandboxed preview shell, real SQL execution in the lab database,
 * rate limiting and session expiry.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-code-lab.php
 *
 * Only the isolated *_test databases are served. Fixtures use the
 * phase13.http.* e-mail prefix and are removed afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$base = rtrim((string) Config::get('app.url', ''), '');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];
/** @var array<int, string> $jars */
$jars = [];

$suffix    = bin2hex(random_bytes(6));
$emailBase = 'phase13.http.' . $suffix . '.';
$password  = 'Phase13Http12345';

function clCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function clExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed>|null $data
 * @param array<int, string> $headers
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function clHttp(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    array $headers = ['Accept: text/html']
): array {
    $ch  = curl_init($base . $path);
    $raw = [];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$raw): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $raw[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }

            return strlen($line);
        },
    ];

    if ($method === 'POST') {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
    }

    curl_setopt_array($ch, $options);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function clHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function clJson(array $response, string $label): array
{
    $type = clHeader($response, 'content-type');
    clExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    clExpect(is_array($data), $label . ' is not valid JSON');

    return $data;
}

function clPrivate(array $response, string $label): void
{
    $cache = strtolower(clHeader($response, 'cache-control'));
    clExpect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' cache: ' . $cache);

    $robots = strtolower(clHeader($response, 'x-robots-tag'));
    clExpect(str_contains($robots, 'noindex'), $label . ' robots: ' . $robots);
}

function clToken(string $body, string $label = 'page'): string
{
    if (preg_match('/id="code-lab-csrf" value="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException($label . ' CSRF token not found');
}

function clLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);

    $form = clHttp($base, $jar, 'GET', '/ar/login');
    clExpect($form['status'] === 200, 'login page ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = clHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $password,
    ]);

    clExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function clJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase13-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function clAjax(): array
{
    return ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];
}

function clPost(string $base, string $jar, string $path, string $token, array $data = []): array
{
    return clHttp($base, $jar, 'POST', $path, array_merge(['_token' => $token], $data), clAjax());
}

function clRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    clExpect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function clUser(int $roleId, string $first, string $last, string $email, string $password): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash($password, PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

function clLabPdo(): PDO
{
    return new PDO(
        'mysql:host=' . Config::get('db.host') . ';port=' . Config::get('db.port')
            . ';dbname=' . Config::get('db.lab_name') . ';charset=utf8mb4',
        (string) Config::get('db.user'),
        (string) Config::get('db.pass'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

function clDropTables(PDO $pdo, string $prefix): void
{
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $table = (string) $table;

        if (strpos($table, $prefix) === 0) {
            $pdo->exec('DROP TABLE `' . $table . '`');
        }
    }
}

// ----------------------------------------------------------------- fixtures

$studentRole = clRoleId('student');
$userA = clUser($studentRole, 'Salma', 'Nabil', $emailBase . 'a@novavix.test', $password);
$userB = clUser($studentRole, 'Tarek', 'Fathi', $emailBase . 'b@novavix.test', $password);

$labPdo  = clLabPdo();
$prefixA = 'u' . $userA . '_';
$prefixB = 'u' . $userB . '_';
clDropTables($labPdo, $prefixA);
clDropTables($labPdo, $prefixB);

$jarA = clJar('student-a');
$jarB = clJar('student-b');

try {
    // ------------------------------------------------------------- guests

    clCheck('Guest is redirected from /code-lab and gets 401 JSON from the API', function () use ($base) {
        $jar   = clJar('guest');
        $page  = clHttp($base, $jar, 'GET', '/ar/code-lab');
        clExpect($page['status'] === 302, 'page status ' . $page['status']);
        clExpect(stripos(clHeader($page, 'location'), '/ar/login') !== false, 'redirect target ' . clHeader($page, 'location'));

        $data = clHttp($base, $jar, 'GET', '/ar/code-lab/data', null, clAjax());
        clExpect($data['status'] === 401, 'data status ' . $data['status']);
        $json = clJson($data, 'guest data');
        clExpect(($json['error']['code'] ?? '') === 'guest', 'guest data code');

        $preview = clHttp($base, $jar, 'GET', '/ar/code-lab/preview');
        clExpect($preview['status'] === 302, 'preview status ' . $preview['status']);

        return '302 + 401 JSON';
    });

    // --------------------------------------------------------------- page

    clLogin($base, $jarA, $emailBase . 'a@novavix.test', $password);
    clLogin($base, $jarB, $emailBase . 'b@novavix.test', $password);

    $pageToken = '';

    clCheck('Workspace page renders the editor, preview and dialogs', function () use ($base, $jarA, &$pageToken) {
        $page = clHttp($base, $jarA, 'GET', '/ar/code-lab');
        clExpect($page['status'] === 200, 'page status ' . $page['status']);
        clPrivate($page, 'workspace page');

        $html = $page['body'];
        clExpect(strpos($html, 'data-code-lab') !== false, 'workspace root missing');
        clExpect(strpos($html, 'sandbox="allow-scripts"') !== false, 'sandboxed iframe missing');
        clExpect(substr_count($html, 'data-dialog="') === 4, 'expected 4 dialogs');
        clExpect(strpos($html, 'page-code-lab') !== false, 'body class missing');
        clExpect(strpos($html, 'code-lab-tabs') !== false, 'mobile tabs missing');
        clExpect(strpos($html, 'data-run-label') !== false, 'run control missing');

        if (preg_match('/data-languages="([^"]+)"/', $html, $match) !== 1) {
            throw new RuntimeException('languages attribute missing');
        }

        $languages = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true);
        clExpect(is_array($languages), 'languages attribute is not JSON');
        clExpect(($languages['php']['support'] ?? '') === 'edit', 'php support label');
        clExpect(($languages['php']['run'] ?? '') === 'none', 'php run mode');
        clExpect(($languages['html']['run'] ?? '') === 'preview', 'html run mode');

        $pageToken = clToken($html);

        return strlen($html) . ' bytes';
    });

    clCheck('Data endpoint returns languages, projects and real SQL availability', function () use ($base, $jarA) {
        $response = clHttp($base, $jarA, 'GET', '/ar/code-lab/data', null, clAjax());
        clExpect($response['status'] === 200, 'status ' . $response['status']);
        clPrivate($response, 'data');

        $json = clJson($response, 'data');
        clExpect(($json['ok'] ?? null) === true, 'ok flag');

        $languages = (array) ($json['data']['languages'] ?? []);
        clExpect(($languages['php']['support'] ?? '') === 'edit', 'php support');
        clExpect(($languages['php']['run'] ?? '') === 'none', 'php run');
        clExpect(($languages['html']['run'] ?? '') === 'preview', 'html run');
        clExpect(($languages['sql']['run'] ?? '') === 'sql', 'sql run');
        clExpect((bool) ($json['data']['sql']['available'] ?? false) === true, 'sql availability');
        clExpect(is_array($json['data']['projects'] ?? null), 'projects array');

        return count($languages) . ' languages';
    });

    clCheck('Preview shell carries its own restrictive CSP and no student code', function () use ($base, $jarA) {
        $response = clHttp($base, $jarA, 'GET', '/ar/code-lab/preview');
        clExpect($response['status'] === 200, 'status ' . $response['status']);

        $csp = clHeader($response, 'content-security-policy');
        clExpect(strpos($csp, "default-src 'none'") !== false, 'default-src');
        clExpect(strpos($csp, "script-src 'unsafe-inline'") !== false, 'inline script');
        clExpect(strpos($csp, 'nonce-') === false, 'nonce would block student scripts');
        clExpect(strpos($csp, "connect-src 'none'") !== false, 'connect-src');
        clExpect(strpos($csp, "form-action 'none'") !== false, 'form-action');
        clExpect(strpos($csp, "frame-ancestors 'self'") !== false, 'frame-ancestors');
        clExpect(strpos((string) clHeader($response, 'cache-control'), 'no-store') !== false, 'cache');
        clExpect(strpos((string) clHeader($response, 'x-robots-tag'), 'noindex') !== false, 'robots');

        clExpect(strpos($response['body'], 'document.write') !== false, 'shell script missing');
        clExpect(strpos($response['body'], 'Hello Novavix') === false, 'shell echoed student code');
        clExpect(stripos($response['body'], '<?php') === false, 'shell contains PHP code');

        return 'self-contained shell';
    });

    // ---------------------------------------------------------------- CSRF

    clCheck('Writes require a CSRF token', function () use ($base, $jarA) {
        $response = clHttp($base, $jarA, 'POST', '/ar/code-lab/projects', ['name' => 'No token'], clAjax());
        clExpect($response['status'] === 419, 'status ' . $response['status']);
        $json = clJson($response, 'csrf');
        clExpect(($json['error']['code'] ?? '') === 'csrf', 'csrf code');

        return '419 JSON';
    });

    // ------------------------------------------------------- project CRUD

    $projectId = 0;
    $fileId    = 0;
    $filePath  = '';

    clCheck('Create a project from a template and read it back', function () use ($base, $jarA, &$pageToken, &$projectId, &$fileId, &$filePath) {
        $created = clPost($base, $jarA, '/ar/code-lab/projects', $pageToken, [
            'name'     => 'HTTP CSS project',
            'template' => 'css',
        ]);

        clExpect($created['status'] === 201, 'create status ' . $created['status']);
        clPrivate($created, 'create');
        $json = clJson($created, 'create');
        clExpect(($json['ok'] ?? null) === true, 'create ok');

        $projectId = (int) ($json['data']['project']['id'] ?? 0);
        clExpect($projectId > 0, 'project id');

        $detail = clHttp($base, $jarA, 'GET', '/ar/code-lab/projects/' . $projectId, null, clAjax());
        clExpect($detail['status'] === 200, 'detail status ' . $detail['status']);
        $data = clJson($detail, 'detail');
        $files = (array) ($data['data']['project']['files'] ?? []);
        clExpect(count($files) === 2, 'template files ' . count($files));

        foreach ($files as $file) {
            if ($file['path'] === 'style.css') {
                $fileId   = (int) $file['id'];
                $filePath = (string) $file['path'];
                clExpect(strpos((string) $file['content'], 'h1') !== false, 'css content');
            }
        }

        clExpect($fileId > 0, 'style.css id');

        $duplicate = clPost($base, $jarA, '/ar/code-lab/projects', $pageToken, [
            'name'     => 'HTTP CSS project',
            'template' => 'blank',
        ]);
        clExpect($duplicate['status'] === 422, 'duplicate status ' . $duplicate['status']);

        return 'project ' . $projectId;
    });

    clCheck('Save writes content, renames the path and reports size', function () use ($base, $jarA, &$pageToken, &$fileId) {
        $saved = clPost($base, $jarA, '/ar/code-lab/files/' . $fileId, $pageToken, [
            'content' => "h1 { color: #e11d48; text-align: center; }",
            'path'    => 'theme.css',
        ]);

        clExpect($saved['status'] === 200, 'save status ' . $saved['status']);
        $json = clJson($saved, 'save');
        clExpect(($json['data']['file']['path'] ?? '') === 'theme.css', 'saved path');
        clExpect((int) ($json['data']['file']['size'] ?? 0) > 0, 'saved size');

        $bad = clPost($base, $jarA, '/ar/code-lab/files/' . $fileId, $pageToken, [
            'content' => 'x',
            'path'    => '../escape.css',
        ]);
        clExpect($bad['status'] === 422, 'traversal status ' . $bad['status']);

        $badExt = clPost($base, $jarA, '/ar/code-lab/files/' . $fileId, $pageToken, [
            'content' => 'x',
            'path'    => 'tool.exe',
        ]);
        clExpect($badExt['status'] === 422, 'extension status ' . $badExt['status']);

        return 'autosave contract';
    });

    clCheck('Oversized files are rejected with 413', function () use ($base, $jarA, &$pageToken, &$fileId) {
        $response = clPost($base, $jarA, '/ar/code-lab/files/' . $fileId, $pageToken, [
            'content' => str_repeat('a', 262145),
        ]);

        clExpect($response['status'] === 413, 'status ' . $response['status']);
        $json = clJson($response, 'too large');
        clExpect(($json['error']['code'] ?? '') === 'file_too_large', 'error code');

        return '413';
    });

    clCheck('Duplicate project copies files, is CSRF-protected and ownership-scoped', function () use ($base, $jarA, $jarB, &$projectId, &$pageToken) {
        $noToken = clHttp($base, $jarA, 'POST', '/ar/code-lab/projects/' . $projectId . '/duplicate', [], clAjax());
        clExpect($noToken['status'] === 419, 'duplicate without CSRF ' . $noToken['status']);

        $copy = clHttp($base, $jarA, 'POST', '/ar/code-lab/projects/' . $projectId . '/duplicate', [], array_merge(clAjax(), ['X-CSRF-Token: ' . $pageToken]));
        clExpect($copy['status'] === 201, 'duplicate status ' . $copy['status']);
        clPrivate($copy, 'duplicate');
        $copyJson = clJson($copy, 'duplicate');
        $copyId = (int) ($copyJson['data']['project']['id'] ?? 0);
        clExpect($copyId > 0 && $copyId !== $projectId, 'copy id');
        clExpect(($copyJson['data']['project']['name'] ?? '') === 'HTTP CSS project - نسخة', 'copy name ' . ($copyJson['data']['project']['name'] ?? ''));

        $detail = clJson(clHttp($base, $jarA, 'GET', '/ar/code-lab/projects/' . $copyId, null, clAjax()), 'copy detail');
        $paths = array_column((array) ($detail['data']['project']['files'] ?? []), 'path');
        sort($paths);
        clExpect($paths === ['index.html', 'theme.css'], 'copy paths ' . json_encode($paths));

        $second = clPost($base, $jarA, '/ar/code-lab/projects/' . $projectId . '/duplicate', $pageToken, []);
        $secondJson = clJson($second, 'second duplicate');
        clExpect($second['status'] === 201 && ($secondJson['data']['project']['name'] ?? '') === 'HTTP CSS project - نسخة 2', 'second copy name');

        $page = clHttp($base, $jarB, 'GET', '/ar/code-lab');
        $tokenB = clToken($page['body'], 'B token');
        $foreign = clPost($base, $jarB, '/ar/code-lab/projects/' . $projectId . '/duplicate', $tokenB, []);
        clExpect($foreign['status'] === 404, 'foreign duplicate ' . $foreign['status']);

        return 'copy #' . $copyId . ' + unique name + foreign 404';
    });

    // ---------------------------------------------------------------- IDOR

    clCheck('Another student cannot open, save, rename or delete my project', function () use ($base, $jarB, &$projectId, &$fileId, &$pageToken) {
        $page = clHttp($base, $jarB, 'GET', '/ar/code-lab');
        clExpect($page['status'] === 200, 'B page');
        $tokenB = clToken($page['body'], 'B page');

        $detail = clHttp($base, $jarB, 'GET', '/ar/code-lab/projects/' . $projectId, null, clAjax());
        clExpect($detail['status'] === 404, 'detail ' . $detail['status']);

        $save = clPost($base, $jarB, '/ar/code-lab/files/' . $fileId, $tokenB, ['content' => 'hacked']);
        clExpect($save['status'] === 404, 'save ' . $save['status']);

        $rename = clPost($base, $jarB, '/ar/code-lab/projects/' . $projectId . '/rename', $tokenB, ['name' => 'Hijack']);
        clExpect($rename['status'] === 404, 'rename ' . $rename['status']);

        $delete = clPost($base, $jarB, '/ar/code-lab/projects/' . $projectId . '/delete', $tokenB, []);
        clExpect($delete['status'] === 404, 'delete ' . $delete['status']);

        return '4 endpoints rejected';
    });

    clCheck('Projects are listed per student', function () use ($base, $jarA, $jarB, &$projectId) {
        $dataA = clJson(clHttp($base, $jarA, 'GET', '/ar/code-lab/data', null, clAjax()), 'A data');
        $dataB = clJson(clHttp($base, $jarB, 'GET', '/ar/code-lab/data', null, clAjax()), 'B data');

        $idsA = array_map(static fn ($p) => (int) $p['id'], (array) $dataA['data']['projects']);
        $idsB = array_map(static fn ($p) => (int) $p['id'], (array) $dataB['data']['projects']);

        clExpect(in_array($projectId, $idsA, true), 'A does not see its project');
        clExpect(!in_array($projectId, $idsB, true), 'B sees A project');

        return 'A:' . count($idsA) . ' B:' . count($idsB);
    });

    // ----------------------------------------------------------------- SQL

    clCheck('SQL executes real statements in the training database', function () use ($base, $jarA, &$pageToken) {
        $create = clPost($base, $jarA, '/ar/code-lab/sql/execute', $pageToken, [
            'sql' => 'CREATE TABLE students (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(60) NOT NULL)',
        ]);
        clExpect($create['status'] === 200, 'create status ' . $create['status']);
        $created = clJson($create, 'create');
        clExpect(($created['data']['result']['statement'] ?? '') === 'CREATE', 'create statement');

        $insert = clPost($base, $jarA, '/ar/code-lab/sql/execute', $pageToken, [
            'sql' => "INSERT INTO students (name) VALUES ('Mona'), ('Ali')",
        ]);
        $inserted = clJson($insert, 'insert');
        clExpect((int) ($inserted['data']['result']['affected'] ?? 0) === 2, 'insert affected');

        $select = clPost($base, $jarA, '/ar/code-lab/sql/execute', $pageToken, [
            'sql' => 'SELECT * FROM students ORDER BY name',
        ]);
        $selected = clJson($select, 'select');
        $rows = (array) ($selected['data']['result']['rows'] ?? []);
        clExpect(count($rows) === 2, 'select rows ' . count($rows));
        clExpect(($rows[0]['name'] ?? '') === 'Ali', 'first row');
        clExpect(($rows[1]['name'] ?? '') === 'Mona', 'second row');
        clExpect(is_array($selected['data']['tables'] ?? null), 'table list');

        return 'CREATE + INSERT + SELECT';
    });

    clCheck('SQL blocks academy data and destructive statements', function () use ($base, $jarA, &$pageToken) {
        $academy = clPost($base, $jarA, '/ar/code-lab/sql/execute', $pageToken, [
            'sql' => 'SELECT * FROM nv_users',
        ]);
        clExpect($academy['status'] === 422, 'academy status ' . $academy['status']);
        $academyJson = clJson($academy, 'academy');
        clExpect(($academyJson['error']['code'] ?? '') === 'db_error', 'academy code');

        $drop = clPost($base, $jarA, '/ar/code-lab/sql/execute', $pageToken, ['sql' => 'DROP TABLE students']);
        clExpect($drop['status'] === 422, 'drop status ' . $drop['status']);
        clExpect((clJson($drop, 'drop')['error']['code'] ?? '') === 'not_allowed', 'drop code');

        $multi = clPost($base, $jarA, '/ar/code-lab/sql/execute', $pageToken, [
            'sql' => 'SELECT * FROM students; DROP TABLE students',
        ]);
        clExpect($multi['status'] === 422, 'multi status ' . $multi['status']);
        clExpect((clJson($multi, 'multi')['error']['code'] ?? '') === 'multiple_statements', 'multi code');

        $tables = clHttp($base, $jarA, 'GET', '/ar/code-lab/sql/tables', null, clAjax());
        clExpect($tables['status'] === 200, 'tables status ' . $tables['status']);
        $tableJson = clJson($tables, 'tables');
        clExpect(array_column((array) $tableJson['data']['tables'], 'name') === ['students'], 'table list');

        $detail = clHttp($base, $jarA, 'GET', '/ar/code-lab/sql/table/students', null, clAjax());
        clExpect($detail['status'] === 200, 'detail status ' . $detail['status']);
        clExpect(count((array) (clJson($detail, 'table detail')['data']['table']['rows'] ?? [])) === 2, 'table rows');

        return '4 blocks + table browser';
    });

    clCheck('SQL rate limit answers 429 after the burst', function () use ($base, $jarA, &$pageToken) {
        $status = 0;
        $code   = '';
        $hits   = 0;

        for ($i = 0; $i < 35; $i++) {
            $hits++;
            $response = clPost($base, $jarA, '/ar/code-lab/sql/execute', $pageToken, ['sql' => 'SELECT * FROM students']);
            $status = $response['status'];

            if ($status === 429) {
                $code = (string) (clJson($response, 'limit')['error']['code'] ?? '');
                break;
            }

            clExpect($status === 200, 'unexpected status ' . $status . ' at hit ' . $hits);
        }

        clExpect($status === 429, 'rate limit never triggered');
        clExpect($code === 'rate_limited', 'limit code ' . $code);

        return $hits . ' requests';
    });

    clCheck('SQL reset drops only the caller tables over HTTP', function () use ($base, $jarA, $jarB, &$pageToken, $labPdo, $prefixA, $prefixB) {
        $noToken = clHttp($base, $jarA, 'POST', '/ar/code-lab/sql/reset', [], clAjax());
        clExpect($noToken['status'] === 419, 'reset without CSRF ' . $noToken['status']);

        $page = clHttp($base, $jarB, 'GET', '/ar/code-lab');
        $tokenB = clToken($page['body'], 'B reset token');
        $createB = clPost($base, $jarB, '/ar/code-lab/sql/execute', $tokenB, [
            'sql' => 'CREATE TABLE b_keep (id INT NOT NULL PRIMARY KEY)',
        ]);
        clExpect($createB['status'] === 200, 'B create ' . $createB['status']);

        $reset = clHttp($base, $jarA, 'POST', '/ar/code-lab/sql/reset', [], array_merge(clAjax(), ['X-CSRF-Token: ' . $pageToken]));
        clExpect($reset['status'] === 200, 'reset status ' . $reset['status']);
        $json = clJson($reset, 'reset');
        $dropped = (int) ($json['data']['dropped'] ?? 0);
        clExpect($dropped >= 1, 'dropped count ' . $dropped);
        clExpect((array) ($json['data']['tables'] ?? []) === [], 'caller tables remain');

        $tables = $labPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            clExpect(strpos((string) $table, $prefixA) !== 0, 'caller table survived: ' . $table);
        }
        clExpect(in_array($prefixB . 'b_keep', $tables, true), 'other user table was dropped');

        return $dropped . ' dropped, other user kept';
    });

    // ------------------------------------------------------ session expiry

    clCheck('After logout the API returns 401 and writes are refused', function () use ($base, $jarA, &$pageToken, &$fileId) {
        $page = clHttp($base, $jarA, 'GET', '/ar/code-lab');
        clExpect($page['status'] === 200, 'page before logout');
        $token = clToken($page['body']);

        $logout = clHttp($base, $jarA, 'POST', '/ar/logout', ['_token' => $token], clAjax());
        clExpect(in_array($logout['status'], [302, 200], true), 'logout status ' . $logout['status']);

        $data = clHttp($base, $jarA, 'GET', '/ar/code-lab/data', null, clAjax());
        clExpect($data['status'] === 401, 'data after logout ' . $data['status']);

        $save = clHttp($base, $jarA, 'POST', '/ar/code-lab/files/' . $fileId, [
            '_token'   => $pageToken,
            'content'  => 'after logout',
        ], clAjax());
        clExpect($save['status'] === 401, 'write after logout ' . $save['status']);

        return '401 after logout';
    });
} finally {
    clDropTables($labPdo, $prefixA);
    clDropTables($labPdo, $prefixB);

    DB::execute('DELETE FROM nv_rate_limits WHERE identifier IN (?, ?)', [(string) $userA, (string) $userB]);
    DB::execute('DELETE FROM nv_users WHERE id IN (?, ?)', [$userA, $userB]);

    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

// ---------------------------------------------------------------- report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 13 Code Lab HTTP suite' . PHP_EOL;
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
