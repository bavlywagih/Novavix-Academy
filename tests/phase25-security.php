<?php

declare(strict_types=1);

/**
 * Phase 25.10 — security guard audit.
 *
 *  - PHP tokenizer scan of app/: no eval(), no shell_exec/proc_open/passthru/
 *    system/popen, no global exec() outside the existing media conversion
 *    helpers, and no dangerous execution in Code Lab.
 *  - Write routes: every POST/PUT/PATCH/DELETE route carries either $csrf or
 *    AdminApiWriteGate; only the signed payment callback is public by design.
 *  - Code Lab: PHP execution adapter is disabled by default and no student
 *    code is written inside the public web root.
 *  - Secrets: config.local.php is ignored and untracked; no backups/local
 *    files are tracked.
 *
 * Run: php tests/phase25-security.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Services\CodeLabPhp;

$results = [];

function s25Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function s25Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function s25Tokens(string $file): array
{
    $tokens = token_get_all((string) file_get_contents($file));
    $clean = [];

    foreach ($tokens as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $clean[] = $token;
        } else {
            $clean[] = [$token, $token, 0];
        }
    }

    return $clean;
}

function s25Files(string $dir): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $out[] = $file->getPathname();
        }
    }
    sort($out);

    return $out;
}

$root = dirname(__DIR__);

s25Check('no eval in application code', static function () use ($root) {
    $hits = [];
    foreach (s25Files($root . '/app') as $file) {
        foreach (s25Tokens($file) as $token) {
            if ($token[0] === T_EVAL) {
                $hits[] = str_replace($root . '/', '', $file) . ':' . $token[2];
            }
        }
    }
    s25Expect($hits === [], 'eval found: ' . implode(', ', $hits));

    return count(s25Files($root . '/app')) . ' files scanned';
});

s25Check('no shell/socket execution primitives in application code', static function () use ($root) {
    $banned = ['shell_exec', 'proc_open', 'passthru', 'system', 'popen', 'pcntl_exec'];
    $hits = [];
    foreach (s25Files($root . '/app') as $file) {
        $tokens = s25Tokens($file);
        foreach ($tokens as $i => $token) {
            if ($token[0] !== T_STRING) {
                continue;
            }
            $name = strtolower((string) $token[1]);
            if (!in_array($name, $banned, true)) {
                continue;
            }
            $prev = $tokens[$i - 1] ?? null;
            if ($prev !== null && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if ($next !== null && $next[0] === '(') {
                $hits[] = str_replace('\\', '/', str_replace($root . '/', '', $file)) . ':' . $token[2] . ' ' . $name;
            }
        }
    }
    s25Expect($hits === [], 'banned call: ' . implode(', ', $hits));

    return '0 banned calls';
});

s25Check('global exec() only used by existing media conversion helpers', static function () use ($root) {
    $hits = [];
    foreach (s25Files($root . '/app') as $file) {
        $relative = str_replace('\\', '/', str_replace($root . '/', '', $file));
        $tokens = s25Tokens($file);
        foreach ($tokens as $i => $token) {
            if ($token[0] !== T_STRING || strtolower((string) $token[1]) !== 'exec') {
                continue;
            }
            $prev = $tokens[$i - 1] ?? null;
            if ($prev !== null && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if ($next !== null && $next[0] === '(') {
                $hits[] = $relative;
            }
        }
    }
    $allowed = ['app/Services/CourseMedia.php', 'app/Services/MediaTool.php'];
    $extra = array_values(array_diff(array_unique($hits), $allowed));
    s25Expect($extra === [], 'unexpected exec in ' . implode(', ', $extra));

    return count($hits) . ' calls in media services only';
});

s25Check('Code Lab never executes student PHP on this host', static function () use ($root) {
    $banned = ['exec', 'shell_exec', 'proc_open', 'passthru', 'system', 'popen', 'pcntl_exec', 'eval'];
    foreach (['app/Services/CodeLabPhp.php', 'app/Services/CodeLab.php', 'app/Services/CodeLabSql.php', 'app/Controllers/CodeLabController.php'] as $file) {
        $tokens = s25Tokens($root . '/' . $file);
        foreach ($tokens as $i => $token) {
            if ($token[0] === T_EVAL) {
                throw new RuntimeException('eval token in ' . $file);
            }
            if ($token[0] === T_STRING && in_array(strtolower((string) $token[1]), $banned, true)) {
                $prev = $tokens[$i - 1] ?? null;
                $next = $tokens[$i + 1] ?? null;
                if ($prev !== null && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                    continue;
                }
                if ($next !== null && $next[0] === '(') {
                    throw new RuntimeException('global execution call in ' . $file . ': ' . $token[1]);
                }
            }
        }
    }

    return 'adapter uses HTTP only';
});

s25Check('PHP runner defaults to disabled', static function () {
    $base = require dirname(__DIR__) . '/config/config.php';
    $runner = $base['code_lab'] ?? [];
    s25Expect(array_key_exists('php_runner_url', (array) $runner), 'config key missing');
    s25Expect(($runner['php_runner_url'] ?? null) === null, 'runner URL must default to null');
    s25Expect(($runner['php_runner_token'] ?? null) === null, 'runner token must default to null');
    s25Expect(CodeLabPhp::isAvailable() === false, 'runner must be unavailable without explicit configuration');

    return 'disabled (editing + save only)';
});

s25Check('Code Lab stores projects in DB, not in the web root', static function () use ($root) {
    $source = (string) file_get_contents($root . '/app/Services/CodeLab.php');
    s25Expect(strpos($source, 'nv_lab_files') !== false && strpos($source, 'nv_lab_projects') !== false, 'DB tables missing');
    s25Expect(stripos($source, 'file_put_contents') === false && stripos($source, 'move_uploaded_file') === false, 'CodeLab writes files to disk');
    s25Expect(strpos($source, 'eval(') === false, 'CodeLab source contains eval');

    return 'nv_lab_projects + nv_lab_files';
});

s25Check('every write route requires CSRF or the Admin API write gate', static function () use ($root) {
    $source = (string) file_get_contents($root . '/app/routes.php');
    preg_match_all('/\$router->(post|put|patch|delete)\((?:[^;])*?\);/s', $source, $matches);
    s25Expect(count($matches[0]) >= 140, 'unexpectedly few write routes: ' . count($matches[0]));
    $exceptions = [];

    foreach ($matches[0] as $block) {
        $hasCsrf = strpos($block, '$csrf') !== false;
        $hasGate = strpos($block, 'AdminApiWriteGate') !== false;
        if ($hasCsrf || $hasGate) {
            continue;
        }
        if (preg_match("/'([^']+)'/", $block, $path) === 1 && $path[1] === '/payments/{provider}/callback') {
            $exceptions[] = $path[1];
            continue;
        }
        $label = preg_match("/'([^']+)'/", $block, $path) === 1 ? $path[1] : substr($block, 0, 60);
        throw new RuntimeException('write route without CSRF: ' . $label);
    }

    s25Expect($exceptions === ['/payments/{provider}/callback'], 'unexpected public writes: ' . implode(',', $exceptions));

    return count($matches[0]) . ' write routes guarded (1 signed provider callback)';
});

s25Check('local config and backups are not tracked by git', static function () use ($root) {
    $ignore = (string) file_get_contents($root . '/.gitignore');
    s25Expect(strpos($ignore, '/config/config.local.php') !== false, 'config.local.php not ignored');

    $tracked = [];
    exec('git -C ' . escapeshellarg($root) . ' ls-files', $tracked);
    s25Expect(is_array($tracked) && count($tracked) > 100, 'git ls-files failed');
    foreach ($tracked as $path) {
        s25Expect(strpos($path, 'config.local.php') === false, 'config.local.php tracked');
        s25Expect(strpos($path, '.sql') === false || strpos($path, 'database/migrations/') === 0 || strpos($path, 'database/rollback/') === 0, 'unexpected SQL tracked: ' . $path);
        s25Expect(in_array(basename($path), ['.gitkeep', '.htaccess'], true) || !preg_match('#(^|/)(backup|backups|uploads|storage/private)/#i', $path), 'private path tracked: ' . $path);
    }

    return count($tracked) . ' tracked files clean';
});

$passed = 0;
$failed = 0;
echo 'Novavix Academy — Phase 25 security guard audit' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    echo ($result['ok'] ? '[PASS] ' : '[FAIL] ') . $result['name']
        . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    $result['ok'] ? $passed++ : $failed++;
}

echo str_repeat('-', 64) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;
exit($failed === 0 ? 0 : 1);
