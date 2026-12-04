<?php

declare(strict_types=1);

/**
 * Novavix Academy — one-time installer (Phase 0).
 *
 * Creates the database, runs migrations, seeds settings, writes
 * config/config.local.php (secrets, git-ignored) and locks itself.
 * Delete this file after installation on production hosting.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
date_default_timezone_set('Africa/Cairo');

$root       = __DIR__;
$configDir  = $root . '/config';
$configFile = $configDir . '/config.local.php';
$lockFile   = $root . '/install.lock';
$installed  = is_file($configFile) && is_file($lockFile);

if (session_status() === PHP_SESSION_NONE) {
    session_name('nv_install');
    session_set_cookie_params([
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443,
    ]);
    session_start();
}

if (empty($_SESSION['install_csrf']) || !is_string($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(32));
}

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * @return array<int, array{label: string, value: string, ok: bool, required: bool}>
 */
function installer_requirements(string $root): array
{
    $rows = [];

    $rows[] = [
        'label'    => 'PHP 8.0+',
        'value'    => PHP_VERSION,
        'ok'       => version_compare(PHP_VERSION, '8.0.0', '>='),
        'required' => true,
    ];

    foreach (['pdo_mysql', 'mbstring', 'openssl', 'json', 'session', 'fileinfo'] as $extension) {
        $rows[] = [
            'label'    => 'Extension: ' . $extension,
            'value'    => extension_loaded($extension) ? 'loaded' : 'missing',
            'ok'       => extension_loaded($extension),
            'required' => true,
        ];
    }

    $rows[] = [
        'label'    => 'Extension: gd (WebP)',
        'value'    => extension_loaded('gd') ? 'loaded' : 'missing',
        'ok'       => extension_loaded('gd'),
        'required' => false,
    ];

    $writable = [
        'config/'          => $root . '/config',
        'storage/'         => $root . '/storage',
        'uploads/'         => $root . '/uploads',
        'project root'     => $root,
    ];

    foreach ($writable as $label => $path) {
        $ok = is_dir($path) ? is_writable($path) : is_writable(dirname($path));
        $rows[] = [
            'label'    => 'Writable: ' . $label,
            'value'    => $ok ? 'yes' : 'no',
            'ok'       => $ok,
            'required' => true,
        ];
    }

    $rows[] = [
        'label'    => 'Migrations folder',
        'value'    => is_dir($root . '/database/migrations') ? 'found' : 'missing',
        'ok'       => is_dir($root . '/database/migrations'),
        'required' => true,
    ];

    return $rows;
}

function installer_ffmpeg(): ?string
{
    if (!function_exists('exec')) {
        return null;
    }

    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (in_array('exec', $disabled, true)) {
        return null;
    }

    $output = [];
    $code   = 1;

    if (DIRECTORY_SEPARATOR === '\\') {
        @exec('where ffmpeg 2>NUL', $output, $code);
    } else {
        @exec('command -v ffmpeg 2>/dev/null', $output, $code);
    }

    foreach ($output as $line) {
        $line = trim($line);
        if ($line !== '' && is_file($line)) {
            return $line;
        }
    }

    $candidates = ['C:/ffmpeg/bin/ffmpeg.exe', '/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg'];
    $roots = array_filter([(string) getenv('LOCALAPPDATA'), 'C:/Users']);
    foreach ($roots as $root) {
        $pattern = $root === 'C:/Users'
            ? $root . '/*/AppData/Local/Microsoft/WinGet/Packages/Gyan.FFmpeg*/ffmpeg-*/bin/ffmpeg.exe'
            : $root . '/Microsoft/WinGet/Packages/Gyan.FFmpeg*/ffmpeg-*/bin/ffmpeg.exe';
        $matches = glob($pattern);
        if (is_array($matches)) {
            $candidates = array_merge($candidates, $matches);
        }
    }

    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

/**
 * @return array<int, string>
 */
function installer_split_sql(string $sql): array
{
    $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;

    $statements = array_map('trim', explode(';', $sql));

    return array_values(array_filter($statements, static fn (string $part): bool => $part !== ''));
}

function installer_detect_base_url(): string
{
    $scheme = 'http';
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        $scheme = 'https';
    }

    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir  = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php'))), '/');

    if ($dir === '/' || $dir === '.') {
        $dir = '';
    }

    if ($dir !== '') {
        $segments = explode('/', ltrim($dir, '/'));
        foreach ($segments as $index => $segment) {
            if ($segment !== '' && !preg_match("/^[A-Za-z0-9\\-._~!$&'()*+,;=:@%]*$/", $segment)) {
                $segments[$index] = rawurlencode($segment);
            }
        }
        $dir = '/' . implode('/', $segments);
    }

    return $scheme . '://' . $host . $dir;
}

$requirements    = installer_requirements($root);
$requirementsOk  = true;
foreach ($requirements as $row) {
    if ($row['required'] && !$row['ok']) {
        $requirementsOk = false;
    }
}

$autoUrl = installer_detect_base_url();
$errors  = [];
$success = false;
$result  = [];
$old     = [
    'db_host'  => '127.0.0.1',
    'db_port'  => '3306',
    'db_name'  => 'novavix_academy',
    'db_user'  => 'root',
    'site_url' => $autoUrl,
];

if (!$installed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $old['db_host']  = trim((string) ($_POST['db_host'] ?? ''));
    $old['db_port']  = trim((string) ($_POST['db_port'] ?? '3306'));
    $old['db_name']  = trim((string) ($_POST['db_name'] ?? ''));
    $old['db_user']  = trim((string) ($_POST['db_user'] ?? ''));
    $old['site_url'] = trim((string) ($_POST['site_url'] ?? ''));

    $dbPass  = (string) ($_POST['db_pass'] ?? '');
    $token   = (string) ($_POST['_token'] ?? '');
    $port    = (int) $old['db_port'];
    $siteUrl = rtrim($old['site_url'], '/');

    if (!hash_equals((string) $_SESSION['install_csrf'], $token)) {
        $errors[] = 'رمز الأمان غير صالح. أعد تحميل الصفحة وحاول مرة أخرى.';
    }

    if (!preg_match('/^[A-Za-z0-9._-]{1,255}$/', $old['db_host'])) {
        $errors[] = 'اسم خادم قاعدة البيانات غير صالح.';
    }

    if ($port < 1 || $port > 65535) {
        $errors[] = 'منفذ قاعدة البيانات يجب أن يكون بين 1 و65535.';
    }

    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $old['db_name'])) {
        $errors[] = 'اسم قاعدة البيانات يجب أن يحتوي حروفًا إنجليزية وأرقامًا وشرطة سفلية فقط.';
    }

    if ($old['db_user'] === '') {
        $errors[] = 'اسم مستخدم قاعدة البيانات مطلوب.';
    }

    if ($siteUrl === '' || filter_var($siteUrl, FILTER_VALIDATE_URL) === false) {
        $errors[] = 'رابط الموقع غير صالح.';
    }

    if (!$requirementsOk) {
        $errors[] = 'البيئة لا تستوفي المتطلبات الأساسية أعلاه.';
    }

    if ($errors === []) {
        $startedAt = microtime(true);

        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $old['db_host'], $port),
                $old['db_user'],
                $dbPass,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]
            );

            // Use the database if it exists; otherwise create it.
            try {
                $pdo->exec('USE `' . $old['db_name'] . '`');
            } catch (PDOException $useException) {
                $pdo->exec(
                    'CREATE DATABASE IF NOT EXISTS `' . $old['db_name']
                    . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
                );
                $pdo->exec('USE `' . $old['db_name'] . '`');
            }

            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS nv_schema_migrations (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    migration VARCHAR(191) NOT NULL,
                    batch INT UNSIGNED NOT NULL DEFAULT 1,
                    ran_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_migration (migration)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            $applied = $pdo->query('SELECT migration FROM nv_schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
            $applied = array_map('strval', $applied);
            $batch   = (int) $pdo->query('SELECT COALESCE(MAX(batch), 0) FROM nv_schema_migrations')->fetchColumn() + 1;

            $files = glob($root . '/database/migrations/*.sql') ?: [];
            sort($files);

            $ranNow = 0;
            foreach ($files as $file) {
                $name = basename($file);
                if (in_array($name, $applied, true)) {
                    continue;
                }

                $sql = (string) file_get_contents($file);
                foreach (installer_split_sql($sql) as $statement) {
                    if ($statement !== '') {
                        $pdo->exec($statement);
                    }
                }

                $insert = $pdo->prepare('INSERT INTO nv_schema_migrations (migration, batch, ran_at) VALUES (?, ?, NOW())');
                $insert->execute([$name, $batch]);
                $ranNow++;
            }

            $seedFile = $root . '/database/seeds/settings.php';
            if (is_file($seedFile)) {
                /** @var array<int, array<int, string>> $seedRows */
                $seedRows = require $seedFile;
                $insertSeed = $pdo->prepare(
                    'INSERT INTO nv_settings (setting_key, setting_value, setting_type, setting_group, label)
                     VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE setting_key = setting_key'
                );
                foreach ($seedRows as $row) {
                    $insertSeed->execute([$row[0], $row[1], $row[2], $row[3], $row[4]]);
                }
            }

            $ffmpeg = installer_ffmpeg();

            $localConfig = [
                'app' => [
                    'env'   => 'local',
                    'debug' => true,
                    'url'   => $siteUrl,
                    'key'   => bin2hex(random_bytes(32)),
                ],
                'db' => [
                    'host'    => $old['db_host'],
                    'port'    => $port,
                    'name'    => $old['db_name'],
                    'user'    => $old['db_user'],
                    'pass'    => $dbPass,
                    'charset' => 'utf8mb4',
                ],
            ];

            if ($ffmpeg !== null) {
                $localConfig['media'] = ['ffmpeg' => $ffmpeg];
            }

            $configContent = "<?php\n\ndeclare(strict_types=1);\n\n"
                . "// Generated by install.php on " . date('Y-m-d H:i:s') . ".\n"
                . "// Contains server secrets. Never commit this file.\n\n"
                . 'return ' . var_export($localConfig, true) . ";\n";

            if (@file_put_contents($configFile, $configContent, LOCK_EX) === false) {
                throw new RuntimeException('تعذّر كتابة config/config.local.php. تحقق من صلاحيات الكتابة.');
            }
            @chmod($configFile, 0640);

            if (@file_put_contents($lockFile, json_encode([
                'installed_at' => date('c'),
                'version'      => '0.1.0',
                'database'     => $old['db_name'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
                throw new RuntimeException('تعذّر إنشاء install.lock في جذر المشروع.');
            }

            $tableCount = (int) $pdo->query(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
            )->fetchColumn();
            $settingsCount = (int) $pdo->query('SELECT COUNT(*) FROM nv_settings')->fetchColumn();

            $success = true;
            $result  = [
                'database'  => $old['db_name'],
                'tables'    => $tableCount,
                'settings'  => $settingsCount,
                'migrations' => $ranNow,
                'ffmpeg'    => $ffmpeg,
                'url'       => rtrim($siteUrl, '/'),
                'seconds'   => round(microtime(true) - $startedAt, 2),
            ];
        } catch (Throwable $exception) {
            $errors[] = 'تعذّر إكمال التثبيت: ' . $exception->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="ar" dir="rtl" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>تثبيت Novavix Academy</title>
    <link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
    <link rel="stylesheet" href="assets/css/fonts.css">
    <link rel="stylesheet" href="assets/vendor/bootstrap/bootstrap.rtl.min.css">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
<div class="install-page">
    <div class="nv-container">
        <div class="install-card">
            <div class="install-top">
                <svg width="38" height="38" viewBox="0 0 40 40" fill="none" aria-hidden="true">
                    <defs>
                        <linearGradient id="installGrad" x1="5" y1="5" x2="35" y2="35" gradientUnits="userSpaceOnUse">
                            <stop offset="0" stop-color="#8B5CF6"/>
                            <stop offset="1" stop-color="#22D3EE"/>
                        </linearGradient>
                    </defs>
                    <rect x="1.25" y="1.25" width="37.5" height="37.5" rx="11" fill="#7C5CFF" fill-opacity="0.12"
                          stroke="url(#installGrad)" stroke-opacity="0.55" stroke-width="1.5"/>
                    <path d="M12.5 28.5V11.5l15 17v-17" stroke="url(#installGrad)" stroke-width="3.1"
                          stroke-linecap="round" stroke-linejoin="round"/>
                    <circle cx="27.5" cy="11.5" r="2.5" fill="#22D3EE"/>
                </svg>
                <div>
                    <div class="brand-word" lang="en" dir="ltr">NOVAVIX</div>
                    <div class="brand-sub" lang="en" dir="ltr">ACADEMY</div>
                </div>
                <span class="badge-nv ok" style="margin-inline-start:auto;">Phase 0 installer</span>
            </div>

            <div class="install-body">
                <h1 class="install-title">تثبيت المنصة</h1>
                <p class="install-lead">إعداد قاعدة البيانات والجداول والإعدادات الافتراضية. يتم إنشاء ملف الأسرار تلقائيًا ثم يُقفل المثبّت.</p>

                <?php if ($installed): ?>
                    <div class="install-alert success">
                        المنصة مثبّتة بالفعل. لحماية الموقع، لن يُعاد تشغيل المثبّت.
                    </div>
                    <dl class="install-summary">
                        <div><dt>الحالة</dt><dd>installed</dd></div>
                        <div><dt>الإصدار</dt><dd>0.1.0</dd></div>
                        <div><dt>ملف القفل</dt><dd>install.lock</dd></div>
                    </dl>
                    <div class="install-actions">
                        <a class="btn btn-nv" href="<?= h(installer_detect_base_url()) ?>/ar/">فتح الموقع</a>
                    </div>
                    <p class="install-footnote">لإعادة التثبيت من الصفر: احذف <code>install.lock</code> و<code>config/config.local.php</code> ثم أعد تحميل الصفحة (ستحتاج لإعادة إنشاء قاعدة البيانات).</p>

                <?php elseif ($success): ?>
                    <div class="install-alert success">
                        تم التثبيت بنجاح في <?= h((string) $result['seconds']) ?> ثانية. المنصة جاهزة للمرحلة التالية.
                    </div>

                    <dl class="install-summary">
                        <div><dt>قاعدة البيانات</dt><dd><?= h((string) $result['database']) ?></dd></div>
                        <div><dt>الجداول</dt><dd><?= h((string) $result['tables']) ?></dd></div>
                        <div><dt>الإعدادات</dt><dd><?= h((string) $result['settings']) ?></dd></div>
                        <div><dt>Migra&zwnj;tions</dt><dd><?= h((string) $result['migrations']) ?></dd></div>
                        <div><dt>ffmpeg</dt><dd><?= $result['ffmpeg'] !== null ? 'detected' : 'not found' ?></dd></div>
                        <div><dt>رابط الموقع</dt><dd><?= h((string) $result['url']) ?></dd></div>
                    </dl>

                    <div class="install-actions">
                        <a class="btn btn-nv" href="<?= h((string) $result['url']) ?>/ar/">فتح الموقع</a>
                        <a class="btn btn-ghost" href="<?= h((string) $result['url']) ?>/ar/skeleton">فحص البنية التحتية</a>
                    </div>

                    <p class="install-footnote"><strong>خطوة أمان مهمة:</strong> احذف <code>install.php</code> بعد التثبيت، خاصة عند النشر على استضافة عامة. يحتوي <code>config/config.local.php</code> على بيانات قاعدة البيانات ولا يجب رفعه إلى Git.</p>

                <?php else: ?>
                    <h2 class="install-section-title">متطلبات البيئة</h2>
                    <ul class="req-list">
                        <?php foreach ($requirements as $row): ?>
                            <li class="req-row">
                                <span><?= h($row['label']) ?> <?php if (!$row['required']): ?><small class="muted">(اختياري)</small><?php endif; ?></span>
                                <span class="badge-nv <?= $row['ok'] ? 'ok' : ($row['required'] ? 'fail' : 'warn') ?>">
                                    <?= h($row['value']) ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>

                    <?php if ($errors !== []): ?>
                        <div class="install-alert error">
                            <strong>لم يكتمل التثبيت:</strong>
                            <ul>
                                <?php foreach ($errors as $error): ?>
                                    <li><?= h($error) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form method="post" action="" autocomplete="off">
                        <input type="hidden" name="_token" value="<?= h((string) $_SESSION['install_csrf']) ?>">

                        <h2 class="install-section-title">بيانات قاعدة البيانات</h2>
                        <div class="install-grid">
                            <div class="field-nv">
                                <label for="db_host">الخادم (Host)</label>
                                <input id="db_host" name="db_host" value="<?= h($old['db_host']) ?>" required>
                            </div>
                            <div class="field-nv">
                                <label for="db_port">المنفذ (Port)</label>
                                <input id="db_port" name="db_port" value="<?= h($old['db_port']) ?>" inputmode="numeric" required>
                            </div>
                            <div class="field-nv">
                                <label for="db_name">اسم قاعدة البيانات</label>
                                <input id="db_name" name="db_name" value="<?= h($old['db_name']) ?>" required>
                                <small>تُنشأ تلقائيًا إن لم تكن موجودة.</small>
                            </div>
                            <div class="field-nv">
                                <label for="db_user">اسم المستخدم</label>
                                <input id="db_user" name="db_user" value="<?= h($old['db_user']) ?>" required>
                            </div>
                            <div class="field-nv">
                                <label for="db_pass">كلمة المرور</label>
                                <input id="db_pass" name="db_pass" type="password" value="">
                                <small>تُحفظ فقط داخل config/config.local.php المستثنى من Git.</small>
                            </div>
                            <div class="field-nv">
                                <label for="site_url">رابط الموقع</label>
                                <input id="site_url" name="site_url" value="<?= h($old['site_url']) ?>" required>
                                <small>يُستخدم في الروابط المطلقة وSEO. يمكن تعديله لاحقًا.</small>
                            </div>
                        </div>

                        <div class="install-actions">
                            <button class="btn btn-nv" type="submit">تثبيت Novavix Academy</button>
                            <span class="install-footnote" style="margin:0;">لا يتم إنشاء حساب مدير في هذه المرحلة — سيأتي مع المرحلة 1.</span>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
</body>
</html>
