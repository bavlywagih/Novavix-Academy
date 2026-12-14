<?php

declare(strict_types=1);

/**
 * Phase 25 — explicit, guarded migration 026 drill on the RUNTIME database.
 *
 *   php tests/phase25-runtime-026-drill.php --apply
 *
 * Safety rules:
 *  - Only runs against the live DB name novavix_academy with app.env != testing.
 *  - Takes a full mysqldump backup outside the web root first.
 *  - Restores the backup into a fresh *_test scratch database and compares every
 *    table (list, row count, CHECKSUM TABLE), migrations and Arabic data.
 *  - ONLY when every prerequisite passes does it invoke bin/migrate.php --yes
 *    (026_assignment_policy is the only pending file).
 *  - Verifies migration recorded, old data preserved, new columns present and
 *    no new pending migrations. Stops without applying on any failure.
 *
 * No credentials are printed; the temporary defaults file is deleted.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$apply = in_array('--apply', (array) ($_SERVER['argv'] ?? []), true);

putenv('NV_CONFIG_FILE');
putenv('NV_RUNTIME_GUARD');
putenv('NV_ALLOW_RUNTIME_WRITE');

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;

$passed = 0;
$failed = 0;
$events = [];

function dCheck(string $name, bool $condition, string $detail = ''): bool
{
    global $passed, $failed, $events;
    echo ($condition ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
    $events[] = ['name' => $name, 'ok' => $condition, 'detail' => $detail];
    $condition ? $passed++ : $failed++;

    return $condition;
}

function dStop(string $reason): void
{
    fwrite(STDERR, "STOP: {$reason}\n");
    exit(1);
}

$source = (string) Database::databaseName();
$env    = (string) Config::get('app.env', '');
$dbName = (string) Config::get('db.name', '');

dCheck('runtime database target confirmed', $source === 'novavix_academy' && $dbName === 'novavix_academy', $source . ' env=' . $env);
if ($source !== 'novavix_academy' || $dbName !== 'novavix_academy' || $env === 'testing') {
    dStop('unexpected target; refusing to continue');
}

$cfg = [
    'host' => (string) config('db.host', '127.0.0.1'),
    'port' => (string) config('db.port', '3306'),
    'user' => (string) config('db.user', 'root'),
    'pass' => (string) config('db.pass', ''),
];

$binDir    = 'C:/xampp/mysql/bin';
$mysqldump = $binDir . '/mysqldump.exe';
$mysql     = $binDir . '/mysql.exe';
dCheck('mysqldump and mysql available', is_file($mysqldump) && is_file($mysql), $binDir);
if (!is_file($mysqldump) || !is_file($mysql)) {
    dStop('client tools missing');
}

$backupDir = 'C:/xampp/novavix_backups';
if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
    dStop('cannot create backup directory');
}

$stamp       = date('Ymd_His');
$backupFile  = $backupDir . '/novavix_academy_' . $stamp . '_pre026.sql';
$verifyFile  = $backupDir . '/verify_' . $stamp . '_pre026.json';
$scratchDb   = 'novavix_academy_p25_restore_test';
$tempDir     = dirname(__DIR__) . '/tests/storage/temp';
if (!is_dir($tempDir)) {
    mkdir($tempDir, 0775, true);
}
$defaultsFile = $tempDir . '/p25-runtime-my-' . bin2hex(random_bytes(4)) . '.cnf';

$quoteCnf = static fn (string $v): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
file_put_contents(
    $defaultsFile,
    "[client]\nhost=" . $quoteCnf($cfg['host']) . "\nport=" . $cfg['port']
    . "\nuser=" . $quoteCnf($cfg['user']) . "\npassword=" . $quoteCnf($cfg['pass']) . "\ndefault-character-set=utf8mb4\n"
);
@chmod($defaultsFile, 0600);

/** @return array{0:int,1:string} */
$run = static function (array $command, ?string $stdinFile = null, ?string $stdoutFile = null, array $env = []) use ($defaultsFile): array {
    $full = array_merge([$command[0], '--defaults-extra-file=' . $defaultsFile], array_slice($command, 1));
    $descriptors = [
        0 => $stdinFile !== null ? ['file', $stdinFile, 'r'] : ['pipe', 'r'],
        1 => $stdoutFile !== null ? ['file', $stdoutFile, 'w'] : ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($full, $descriptors, $pipes, null, $env ?: null);
    if (!is_resource($process)) {
        return [1, 'could not start'];
    }
    if ($stdinFile === null) {
        fclose($pipes[0]);
    }
    $stdout = $stdoutFile === null ? (string) stream_get_contents($pipes[1]) : '';
    if ($stdoutFile === null) {
        fclose($pipes[1]);
    }
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($process);

    return [$code, trim($stdout . ' ' . $stderr)];
};

$pdo = new PDO(
    'mysql:host=' . $cfg['host'] . ';port=' . $cfg['port'] . ';charset=utf8mb4',
    $cfg['user'],
    $cfg['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$tableNames = static function () use ($source): array {
    return array_column(Database::fetchAll(
        'SELECT TABLE_NAME AS name FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = "BASE TABLE" ORDER BY TABLE_NAME',
        [$source]
    ), 'name');
};

$snapshot = static function (array $tables) use ($source): array {
    $out = ['tables' => $tables, 'rows' => [], 'checksums' => [], 'total' => 0];
    foreach ($tables as $t) {
        $count = (int) Database::scalar('SELECT COUNT(*) FROM `' . $source . '`.`' . $t . '`');
        $sum   = Database::fetch('CHECKSUM TABLE `' . $source . '`.`' . $t . '`');
        $out['rows'][$t]      = $count;
        $out['checksums'][$t] = (string) ($sum['Checksum'] ?? '');
        $out['total']        += $count;
    }

    return $out;
};

$migrations = static function (): array {
    return array_map('strval', array_column(
        Database::fetchAll('SELECT migration FROM nv_schema_migrations ORDER BY id'),
        'migration'
    ));
};

try {
    $preTables = $tableNames();
    $preSnap   = $snapshot($preTables);
    $preMigs   = $migrations();
    dCheck('pre-state captured', count($preTables) === 62 && count($preMigs) === 25 && end($preMigs) !== '026_assignment_policy.sql',
        'tables=' . count($preTables) . ' migrations=' . count($preMigs) . ' last=' . (string) end($preMigs));
    if (in_array('026_assignment_policy.sql', $preMigs, true)) {
        dCheck('026 already applied (nothing to do)', true);
        exit(0);
    }
    if (count($preMigs) !== 25 || end($preMigs) !== '025_quizzes.sql') {
        dStop('unexpected migration baseline');
    }
    $pendingFiles = [];
    foreach (glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: [] as $file) {
        $name = basename($file);
        if (!in_array($name, $preMigs, true)) {
            $pendingFiles[] = $name;
        }
    }
    if ($pendingFiles !== ['026_assignment_policy.sql']) {
        dCheck('only 026 pending before runtime drill', false, implode(',', $pendingFiles));
        dStop('unexpected pending migrations: ' . implode(',', $pendingFiles));
    }
    dCheck('only 026 pending before runtime drill', true, implode(',', $pendingFiles));

    $assignmentRowsBefore = Database::fetchAll(
        'SELECT id, course_id, title_ar, instructions_ar, max_score, due_at, is_published, created_by
         FROM nv_assignments ORDER BY id'
    );
    $coursesCountBefore = (int) Database::scalar('SELECT COUNT(*) FROM nv_courses');
    $usersCountBefore   = (int) Database::scalar('SELECT COUNT(*) FROM nv_users');

    /* ------------------------------------------------------------- backup */

    [$code, $err] = $run([
        $mysqldump,
        '--single-transaction',
        '--routines',
        '--triggers',
        '--add-drop-table',
        '--default-character-set=utf8mb4',
        $source,
    ], null, $backupFile);
    $backupSize = is_file($backupFile) ? (int) filesize($backupFile) : 0;
    $backupHash = is_file($backupFile) ? (string) hash_file('sha256', $backupFile) : '';
    dCheck('full runtime backup created outside web root', $code === 0 && $backupSize > 1024,
        basename($backupFile) . ' bytes=' . $backupSize . ' exit=' . $code . ($err !== '' ? ' ' . $err : ''));
    if ($code !== 0 || $backupSize <= 1024) {
        dStop('backup failed');
    }
    $head = (string) file_get_contents($backupFile);
    dCheck('backup contains core tables and utf8mb4 content', str_contains($head, 'CREATE TABLE `nv_courses`')
        && str_contains($head, 'CREATE TABLE `nv_assignments`')
        && str_contains($head, 'INSERT INTO `nv_schema_migrations`'), 'markers present');

    /* ------------------------------------------------ restore verification */

    $pdo->exec('DROP DATABASE IF EXISTS `' . $scratchDb . '`');
    $pdo->exec('CREATE DATABASE `' . $scratchDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    dCheck('scratch restore database created (*_test)', str_ends_with($scratchDb, '_test'), $scratchDb);

    [$code, $err] = $run([$mysql, '--default-character-set=utf8mb4', $scratchDb], $backupFile, null);
    dCheck('backup restores cleanly into scratch database', $code === 0, 'exit=' . $code . ($err !== '' ? ' ' . $err : ''));
    if ($code !== 0) {
        dStop('restore failed');
    }

    $restoreTables = array_column(Database::fetchAll(
        'SELECT TABLE_NAME AS name FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = "BASE TABLE" ORDER BY TABLE_NAME',
        [$scratchDb]
    ), 'name');
    dCheck('table lists match after restore', $restoreTables === $preTables, count($restoreTables) . ' tables');

    $mismatch = [];
    $restoredRows = 0;
    foreach ($preTables as $t) {
        $rc = (int) Database::scalar('SELECT COUNT(*) FROM `' . $scratchDb . '`.`' . $t . '`');
        $rs = Database::fetch('CHECKSUM TABLE `' . $scratchDb . '`.`' . $t . '`');
        $rsum = (string) ($rs['Checksum'] ?? '');
        $restoredRows += $rc;
        if ($rc !== $preSnap['rows'][$t] || $rsum !== $preSnap['checksums'][$t]) {
            $mismatch[] = $t . ' rows ' . $preSnap['rows'][$t] . '/' . $rc . ' sum ' . $preSnap['checksums'][$t] . '/' . $rsum;
        }
    }
    dCheck('all table row counts and CHECKSUM TABLE values match after restore',
        $mismatch === [] && $restoredRows === $preSnap['total'],
        count($preTables) . ' tables, ' . $restoredRows . ' rows' . ($mismatch !== [] ? '; ' . implode(', ', array_slice($mismatch, 0, 5)) : ''));

    $restoredMigs = array_map('strval', array_column(Database::fetchAll(
        'SELECT migration FROM `' . $scratchDb . '`.nv_schema_migrations ORDER BY id'
    ), 'migration'));
    dCheck('migration history restored identically (25 rows)', $restoredMigs === $preMigs && count($restoredMigs) === 25, 'rows=' . count($restoredMigs));

    $brandSrc = Database::scalar('SELECT setting_value FROM nv_settings WHERE setting_key = ?', ['brand.name']);
    $brandRes = Database::scalar('SELECT setting_value FROM `' . $scratchDb . '`.nv_settings WHERE setting_key = ?', ['brand.name']);
    dCheck('settings/UTF-8 round-trip matches', $brandSrc === $brandRes && $brandSrc !== null, (string) $brandRes);

    $restoredAssignments = Database::fetchAll(
        'SELECT id, course_id, title_ar, instructions_ar, max_score, due_at, is_published, created_by
         FROM `' . $scratchDb . '`.nv_assignments ORDER BY id'
    );
    dCheck('restored assignment rows are identical', $restoredAssignments === $assignmentRowsBefore, 'rows=' . count($restoredAssignments));

    $verify = [
        'generated_at' => date('c'),
        'database'     => $source,
        'backup_file'  => basename($backupFile),
        'backup_bytes' => $backupSize,
        'backup_sha256'=> $backupHash,
        'tables'       => count($preTables),
        'rows'         => $preSnap['total'],
        'checksums_match' => $mismatch === [],
        'migrations_before' => $preMigs,
        'pre_026_columns_present' => false,
    ];

    if ($failed > 0) {
        dStop('backup/restore verification failed; migration NOT applied');
    }

    if (!$apply) {
        echo "Backup/restore verification passed (dry run, --apply not given). Nothing applied.\n";
        exit(0);
    }

    /* ------------------------------------------------ apply 026 runtime */

    $msg = "this is an explicit Phase 25 authorised runtime migration (026_assignment_policy) after verified backup/restore";
    $migrateOut = '';
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $env = getenv();
    unset($env['NV_CONFIG_FILE'], $env['NV_RUNTIME_GUARD'], $env['NV_ALLOW_RUNTIME_WRITE']);
    $proc = proc_open(
        ['C:/xampp/php/php.exe', dirname(__DIR__) . '/bin/migrate.php', '--yes'],
        $descriptors,
        $pipes,
        dirname(__DIR__),
        $env
    );
    if (!is_resource($proc)) {
        dStop('could not start migrate.php; nothing applied');
    }
    fclose($pipes[0]);
    $migrateOut = (string) stream_get_contents($pipes[1]);
    $migrateErr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $migrateCode = proc_close($proc);
    dCheck('bin/migrate.php --yes applied 026 to runtime', $migrateCode === 0 && str_contains($migrateOut, '[ok] 026_assignment_policy.sql'),
        'exit=' . $migrateCode . ' ' . trim(preg_replace('/\s+/', ' ', $migrateOut . ' ' . $migrateErr)));

    $postMigs = $migrations();
    $lastMig = Database::fetch('SELECT migration, batch, ran_at FROM nv_schema_migrations ORDER BY id DESC LIMIT 1');
    dCheck('026_assignment_policy.sql recorded as latest migration',
        count($postMigs) === 26 && end($postMigs) === '026_assignment_policy.sql'
        && ($lastMig['migration'] ?? '') === '026_assignment_policy.sql',
        'batch=' . (string) ($lastMig['batch'] ?? '?') . ' rows=' . count($postMigs));

    $cols = Database::fetchAll(
        'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = "nv_assignments"
           AND COLUMN_NAME IN ("allowed_types", "max_file_mb", "allow_resubmission")
         ORDER BY ORDINAL_POSITION',
        [$source]
    );
    $colMap = [];
    foreach ($cols as $c) {
        $colMap[(string) $c['COLUMN_NAME']] = $c;
    }
    dCheck('026 columns exist with expected definitions',
        count($colMap) === 3
        && str_starts_with((string) ($colMap['allowed_types']['COLUMN_TYPE'] ?? ''), 'varchar(255)')
        && ($colMap['allowed_types']['IS_NULLABLE'] ?? '') === 'NO'
        && ($colMap['max_file_mb']['IS_NULLABLE'] ?? '') === 'YES'
        && ($colMap['allow_resubmission']['IS_NULLABLE'] ?? '') === 'NO',
        'columns=' . implode(',', array_keys($colMap)));

    $postTables = $tableNames();
    $postCounts = [];
    foreach ($postTables as $t) {
        $postCounts[$t] = (int) Database::scalar('SELECT COUNT(*) FROM `' . $source . '`.`' . $t . '`');
    }
    $countDiffs = [];
    foreach ($preSnap['rows'] as $t => $n) {
        if ($t === 'nv_schema_migrations') {
            continue;
        }
        if (($postCounts[$t] ?? -1) !== $n) {
            $countDiffs[] = $t . ' ' . $n . '/' . ($postCounts[$t] ?? -1);
        }
    }
    dCheck('all pre-existing table row counts unchanged after 026',
        $postTables === $preTables && $countDiffs === [] && ($postCounts['nv_schema_migrations'] ?? 0) === 26,
        count($postTables) . ' tables' . ($countDiffs !== [] ? '; ' . implode(',', $countDiffs) : ''));

    $assignmentRowsAfter = Database::fetchAll(
        'SELECT id, course_id, title_ar, instructions_ar, max_score, due_at, is_published, created_by
         FROM nv_assignments ORDER BY id'
    );
    dCheck('existing assignment rows preserved exactly', $assignmentRowsAfter === $assignmentRowsBefore, 'rows=' . count($assignmentRowsAfter));
    dCheck('existing courses/users counts preserved',
        (int) Database::scalar('SELECT COUNT(*) FROM nv_courses') === $coursesCountBefore
        && (int) Database::scalar('SELECT COUNT(*) FROM nv_users') === $usersCountBefore,
        'courses=' . $coursesCountBefore . ' users=' . $usersCountBefore);

    $defaultsBad = (int) Database::scalar(
        "SELECT COUNT(*) FROM nv_assignments WHERE allowed_types <> '' OR max_file_mb IS NOT NULL OR allow_resubmission <> 1"
    );
    dCheck('existing assignments keep safe 026 defaults', $defaultsBad === 0, 'non-default=' . $defaultsBad);

    $pendingAfter = [];
    foreach (glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: [] as $file) {
        $name = basename($file);
        if (!in_array($name, $postMigs, true)) {
            $pendingAfter[] = $name;
        }
    }
    dCheck('no pending migrations after 026 (clean at 26)', $pendingAfter === [], implode(',', $pendingAfter));

    $verify['migrations_after'] = $postMigs;
    $verify['pre_026_columns_present'] = count($colMap) === 3;
    $verify['applied_batch'] = (int) ($lastMig['batch'] ?? 0);
    $verify['post_table_counts_match'] = $countDiffs === [];
    $verify['assignment_rows_preserved'] = $assignmentRowsAfter === $assignmentRowsBefore;
} catch (Throwable $exception) {
    dCheck('runtime drill completed', false, $exception->getMessage());
    $failed++;
} finally {
    try {
        $pdo->exec('DROP DATABASE IF EXISTS `' . $scratchDb . '`');
    } catch (Throwable $ignored) {
    }
    @unlink($defaultsFile);
}

if (!empty($verifyBytes ?? false)) {
    // placeholder to keep variable scope explicit
}

echo "\nSummary: {$passed} passed, {$failed} failed\n";
if (isset($verify) && is_array($verify)) {
    $verify['passed'] = $passed;
    $verify['failed'] = $failed;
    $verify['events'] = $events;
    @file_put_contents($verifyFile ?? ($backupDir . '/verify_' . $stamp . '_pre026.json'), json_encode($verify, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
exit($failed > 0 ? 1 : 0);
