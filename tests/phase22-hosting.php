<?php

declare(strict_types=1);

/**
 * Phase 22 — paid shared hosting readiness audit (B.12).
 *
 * Run:
 *   php tests/phase22-hosting.php
 *
 * Static/code verification only: checks requirements in code, environment
 * separation, web-server hardening, and that docs/HOSTING_DEPLOYMENT.md matches
 * the code. Never writes to any database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;

$root = NV_BASE_PATH;
$docPath = $root . '/docs/HOSTING_DEPLOYMENT.md';
$doc = is_file($docPath) ? (string) file_get_contents($docPath) : '';

$results = [];

function p22hostCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p22hostExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p22hostFiles(string $dir, array $extensions = ['php', 'sql', 'htaccess', 'js', 'json']): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && in_array($file->getExtension(), $extensions, true)) {
            $out[] = $file->getPathname();
        }
    }
    return $out;
}

// ---------------------------------------------------------------- Requirements

p22hostCheck('PHP 8.0 floor is enforced in installer and diagnostics', static function () use ($root) {
    $install = (string) file_get_contents($root . '/install.php');
    $diag = (string) file_get_contents($root . '/app/Services/Diagnostics.php');
    p22hostExpect(strpos($install, "version_compare(PHP_VERSION, '8.0.0', '>=')") !== false, 'install.php floor missing');
    p22hostExpect(strpos($diag, "version_compare(PHP_VERSION, '8.0.0', '>=')") !== false, 'Diagnostics.php floor missing');

    return 'PHP >= 8.0.0 in both gates';
});

p22hostCheck('required PHP extensions are checked in installer and diagnostics', static function () use ($root) {
    $install = (string) file_get_contents($root . '/install.php');
    $required = ['pdo_mysql', 'mbstring', 'openssl', 'json', 'session', 'fileinfo'];
    foreach ($required as $ext) {
        p22hostExpect(strpos($install, "'" . $ext . "'") !== false, 'install.php missing ' . $ext);
    }
    p22hostExpect(strpos($install, "'gd'") !== false, 'install.php missing gd check');
    $diag = (string) file_get_contents($root . '/app/Services/Diagnostics.php');
    foreach ($required as $ext) {
        p22hostExpect(strpos($diag, "'" . $ext . "'") !== false, 'Diagnostics.php missing ' . $ext);
    }
    p22hostExpect(strpos($diag, 'WebP Support') !== false, 'Diagnostics does not report GD WebP');

    return implode(', ', $required) . ' + gd/WebP';
});

p22hostCheck('image pipeline requires WebP and docs state it as a practical requirement', static function () use ($root, $doc) {
    $media = (string) file_get_contents($root . '/app/Services/CourseMedia.php');
    p22hostExpect(strpos($media, 'imagewebp') !== false && strpos($media, 'IMG_WEBP') !== false, 'CourseMedia WebP gate missing');
    p22hostExpect(stripos($doc, 'WebP') !== false && stripos($doc, 'gd') !== false, 'doc missing GD WebP requirement');

    return 'CourseMedia imagewebp + IMG_WEBP';
});

p22hostCheck('WebP upload conversion cannot run without GD WebP locally', static function () {
    $hasGd = extension_loaded('gd');
    $hasWebp = $hasGd && function_exists('imagewebp');
    p22hostExpect($hasGd && $hasWebp, 'local PHP lacks GD/WebP; local verification is incomplete');

    return 'gd=' . ($hasGd ? 'yes' : 'no') . ', imagewebp=' . ($hasWebp ? 'yes' : 'no');
});

p22hostCheck('database requirements: InnoDB, utf8mb4, MariaDB-only DDL is documented', static function () use ($root, $doc) {
    $migrations = glob($root . '/database/migrations/*.sql') ?: [];
    p22hostExpect(count($migrations) >= 24, 'expected migration files, found ' . count($migrations));
    $engines = 0;
    $nonInno = 0;
    foreach ($migrations as $file) {
        $sql = (string) file_get_contents($file);
        $engines += preg_match_all('/ENGINE=InnoDB/i', $sql);
        $nonInno += preg_match_all('/ENGINE=(?!InnoDB)\w+/i', $sql);
    }
    p22hostExpect($engines >= 50 && $nonInno === 0, "engines InnoDB=$engines other=$nonInno");

    $m12 = (string) file_get_contents($root . '/database/migrations/012_orders_payments.sql');
    $m18 = (string) file_get_contents($root . '/database/migrations/018_commerce_subscriptions.sql');
    $m23 = (string) file_get_contents($root . '/database/migrations/023_lesson_media_key.sql');
    p22hostExpect(strpos($m12, 'ADD COLUMN IF NOT EXISTS') !== false, '012 expected MariaDB-only ADD COLUMN IF NOT EXISTS');
    p22hostExpect(strpos($m18, 'ADD KEY IF NOT EXISTS') !== false, '018 expected MariaDB-only ADD KEY IF NOT EXISTS');
    p22hostExpect(strpos($m23, 'IF NOT EXISTS') === false, '023 should not use MariaDB-only IF NOT EXISTS');
    p22hostExpect(stripos($doc, 'MariaDB') !== false && stripos($doc, 'MySQL 8') !== false, 'doc missing engine conclusion');
    p22hostExpect(strpos($doc, '023_lesson_media_key.sql') === false || strpos($doc, 'plain `ADD COLUMN`') !== false, 'doc mislabels 023 as MariaDB-only');

    return "$engines InnoDB tables, MariaDB-only DDL 012/018";
});

p22hostCheck('no hardcoded XAMPP/local absolute paths in runtime code', static function () use ($root) {
    $files = array_merge(
        p22hostFiles($root . '/app', ['php']),
        p22hostFiles($root . '/bin', ['php']),
        [$root . '/config/config.php', $root . '/config/config.test.php', $root . '/index.php', $root . '/install.php']
    );
    $hits = [];
    foreach ($files as $file) {
        $content = (string) file_get_contents($file);
        if (preg_match('/[A-Za-z]:[\\\\\/]xampp|[A-Za-z]:[\\\\\/]Users[\\\\\/]/i', $content) === 1) {
            $hits[] = basename($file);
        }
    }
    p22hostExpect($hits === [], 'hardcoded paths in: ' . implode(', ', array_slice($hits, 0, 5)));

    return count($files) . ' runtime files scanned';
});

// ---------------------------------------------------------------- Config & secrets

p22hostCheck('environment configuration is separated and secrets are git-ignored', static function () use ($root) {
    $ignore = (string) file_get_contents($root . '/.gitignore');
    p22hostExpect(strpos($ignore, '/config/config.local.php') !== false, '.gitignore missing config.local.php');
    p22hostExpect(strpos($ignore, '/config/config.dev.php') !== false, '.gitignore missing config.dev.php');
    p22hostExpect(strpos($ignore, '/install.lock') !== false, '.gitignore missing install.lock');
    p22hostExpect(strpos($ignore, '/storage/private/*') !== false && strpos($ignore, '/uploads/*') === false, 'runtime folders ignore mismatch');

    p22hostExpect(is_file($root . '/config/config.php'), 'config.php missing');
    p22hostExpect(is_file($root . '/config/config.test.php'), 'config.test.php missing');
    $test = (string) file_get_contents($root . '/config/config.test.php');
    p22hostExpect(strpos($test, "_test") !== false, 'test config has no *_test guard');
    $bootstrap = (string) file_get_contents($root . '/app/bootstrap.php');
    p22hostExpect(strpos($bootstrap, 'NV_CONFIG_FILE') !== false, 'bootstrap has no config override env');
    p22hostExpect(strpos($bootstrap, 'config/config.test.php') !== false, 'bootstrap does not restrict override to test config');

    return 'config.php + config.test.php + git-ignored config.local.php';
});

p22hostCheck('hosting document contains no runtime secrets', static function () use ($doc) {
    p22hostExpect($doc !== '', 'docs/HOSTING_DEPLOYMENT.md missing');
    $secrets = [];
    $appKey = (string) Config::get('app.key', '');
    if (strlen($appKey) >= 8) {
        $secrets['app.key'] = $appKey;
    }
    $dbPassword = (string) Config::get('db.password', '');
    if (strlen($dbPassword) >= 4) {
        $secrets['db.password'] = $dbPassword;
    }
    foreach ($secrets as $label => $secret) {
        p22hostExpect(strpos($doc, $secret) === false, 'doc leaks ' . $label);
    }

    return 'checked app.key + db.password (' . count($secrets) . ' present locally)';
});

p22hostCheck('runtime database guard protects CLI tools and test bootstrap', static function () use ($root) {
    $guard = (string) file_get_contents($root . '/app/Core/RuntimeGuard.php');
    p22hostExpect(strpos($guard, 'authorizeInteractive') !== false || strpos($guard, 'describeTarget') !== false, 'RuntimeGuard missing');
    $migrate = (string) file_get_contents($root . '/bin/migrate.php');
    p22hostExpect(strpos($migrate, 'RuntimeGuard::authorizeInteractive') !== false, 'migrate.php has no guard');
    $testBootstrap = (string) file_get_contents($root . '/tests/bootstrap.php');
    p22hostExpect(strpos($testBootstrap, "_test") !== false, 'test bootstrap has no *_test guard');
    p22hostExpect(strpos($testBootstrap, 'Refusing to run tests against a non-test database') !== false, 'test bootstrap guard text missing');

    return 'RuntimeGuard + tests/bootstrap.php';
});

// ---------------------------------------------------------------- Web server & files

p22hostCheck('root .htaccess blocks internals, docs and hidden files with front controller', static function () use ($root) {
    $ht = (string) file_get_contents($root . '/.htaccess');
    p22hostExpect(strpos($ht, 'Options -Indexes') !== false, 'Options -Indexes missing');
    p22hostExpect(preg_match('/RewriteRule\s+\^\(app\|bin\|config\|database\|lang\|storage\|tests\|node_modules\)/', $ht) === 1, 'internal folders rewrite rule missing');
    p22hostExpect(strpos($ht, 'RewriteRule ^ index.php [QSA,L]') !== false, 'front controller rule missing');
    p22hostExpect(strpos($ht, '\.(sql|md|log|lock|ini|') !== false && strpos($ht, 'Require all denied') !== false, 'docs/sql/log deny rule missing');
    p22hostExpect(strpos($ht, 'config\.local\.php') !== false, 'config.local.php deny missing');

    foreach (['uploads/.htaccess', 'storage/.htaccess', 'config/.htaccess'] as $file) {
        p22hostExpect(is_file($root . '/' . $file), $file . ' missing');
    }
    $uploads = (string) file_get_contents($root . '/uploads/.htaccess');
    p22hostExpect(strpos($uploads, 'php_flag engine off') !== false && strpos($uploads, 'Require all denied') !== false, 'uploads/.htaccess script protection missing');

    return '.htaccess + uploads/storage/config rules';
});

p22hostCheck('installer checks writable directories and installer lock exists', static function () use ($root) {
    $install = (string) file_get_contents($root . '/install.php');
    foreach (["'storage/'", "'uploads/'", "'config/'", 'is_writable'] as $needle) {
        p22hostExpect(strpos($install, $needle) !== false, 'install.php missing writable check ' . $needle);
    }
    p22hostExpect(strpos($install, 'config.local.php') !== false, 'installer does not write config.local.php');
    foreach (['storage/logs', 'storage/private', 'uploads/images'] as $dir) {
        p22hostExpect(is_dir($root . '/' . $dir), $dir . ' folder missing in repo layout');
    }

    return 'writable checks + expected folders';
});

p22hostCheck('no PHP mail() and no cron requirement in code; SMTP driver is opt-in', static function () use ($root, $doc) {
    $mailer = (string) file_get_contents($root . '/app/Services/Mailer.php');
    p22hostExpect(preg_match('/\bmail\s*\(/i', $mailer) !== 1, 'PHP mail() must not be used');
    p22hostExpect(strpos($mailer, "driver === 'log'") !== false, 'Mailer log driver missing');
    p22hostExpect(strpos($mailer, "driver === 'smtp'") !== false, 'Mailer SMTP driver missing');
    p22hostExpect(strpos($mailer, 'stream_socket_client') !== false, 'Mailer SMTP socket transport missing');
    p22hostExpect(strpos($mailer, "'testing'") !== false, 'Mailer mock testing guard missing');
    p22hostExpect(stripos($doc, 'SMTP driver') !== false, 'doc missing SMTP driver note');
    p22hostExpect(stripos($doc, 'config.local.php') !== false, 'doc missing local credentials note');
    p22hostExpect(stripos($doc, 'No cron job is required') !== false, 'doc missing cron statement');
    $appNoCron = true;
    foreach (p22hostFiles($root . '/app', ['php']) as $file) {
        if (preg_match('/\bcrontab\b/i', (string) file_get_contents($file)) === 1) {
            $appNoCron = false;
            break;
        }
    }
    p22hostExpect($appNoCron, 'unexpected crontab usage in app/');

    return 'log default, opt-in SMTP, mock test-only, cron optional';
});

// ---------------------------------------------------------------- Document

p22hostCheck('hosting document covers every required topic', static function () use ($doc) {
    $required = [
        'PHP' => 'PHP versions/extensions',
        'upload_max_filesize' => 'upload limits',
        'memory_limit' => 'memory limit',
        'session.gc_maxlifetime' => 'session settings',
        'MariaDB' => 'database engine',
        'utf8mb4' => 'charset',
        'permissions' => 'filesystem permissions',
        'HTTPS' => 'HTTPS/domain',
        'RewriteRule' => '.htaccess/mod_rewrite',
        'cron' => 'cron',
        'Mail' => 'mail',
        'ffmpeg' => 'FFmpeg optional',
        'Backup the old host' => 'backup/restore runbook',
        'Post-move test checklist' => 'post-move checklist',
        'Performance review' => 'performance review',
        'Known limitations and risks' => 'limitations',
        'Not verified' => 'unverified items',
        'InfinityFree' => 'InfinityFree context',
        'config.local.php' => 'env config separation',
        'mysqldump' => 'DB backup command',
    ];
    $missing = [];
    foreach ($required as $needle => $label) {
        if (stripos($doc, $needle) === false) {
            $missing[] = $label;
        }
    }
    p22hostExpect($missing === [], 'doc missing topics: ' . implode(', ', $missing));

    return count($required) . ' topics present';
});

p22hostCheck('hosting document does not claim unverified InfinityFree compatibility', static function () use ($doc) {
    p22hostExpect(preg_match('/InfinityFree[^\n]*(verified working|confirmed working)/i', $doc) !== 1, 'doc claims unverified InfinityFree compatibility');
    p22hostExpect(stripos($doc, 'Cannot be verified from the repository') !== false, 'doc should state InfinityFree cannot be verified from repo');
    p22hostExpect(stripos($doc, 'No runtime database') !== false, 'doc should state no runtime DB was touched');

    return 'unverified claims labelled';
});

p22hostCheck('CSV export limitation in doc matches code', static function () use ($root, $doc) {
    $controller = (string) file_get_contents($root . '/app/Controllers/CourseStudentsController.php');
    p22hostExpect(strpos($controller, 'text/csv; charset=UTF-8') !== false, 'controller CSV header missing');
    p22hostExpect(stripos($doc, 'CSV export exists only for the Phase 22 course student') !== false, 'doc CSV note missing');
    p22hostExpect(stripos($doc, 'no `fputcsv`/`text/csv` anywhere in') === false, 'doc still claims no CSV export exists');

    return 'doc aligned with CourseStudentsController';
});

// ---------------------------------------------------------------- Report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 22 hosting readiness (static/code)' . PHP_EOL;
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
