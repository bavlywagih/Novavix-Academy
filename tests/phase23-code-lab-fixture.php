<?php

declare(strict_types=1);

/**
 * Phase 23 — disposable browser fixture for Code Lab UI tests.
 *
 *   php tests/phase23-code-lab-fixture.php create
 *   php tests/phase23-code-lab-fixture.php cleanup
 *
 * Only the isolated *_test database and *_lab_test database are touched.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$action    = $argv[1] ?? 'create';
$stateFile = __DIR__ . '/storage/phase23-code-lab-fixture.json';

function p23clState(string $file): array
{
    return is_file($file) ? (array) (json_decode((string) file_get_contents($file), true) ?: []) : [];
}

function p23clDropLabTables(array $userIds): void
{
    $labName = (string) Config::get('db.lab_name', '');
    if ($labName === '') {
        return;
    }

    try {
        $pdo = new PDO(
            'mysql:host=' . Config::get('db.host') . ';port=' . Config::get('db.port')
                . ';dbname=' . $labName . ';charset=utf8mb4',
            (string) Config::get('db.user'),
            (string) Config::get('db.pass'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $name = (string) $table;
            foreach ($userIds as $userId) {
                $prefix = 'u' . (int) $userId . '_';
                if (strpos($name, $prefix) === 0 && preg_match('/^[a-z0-9_]{1,64}$/', $name) === 1) {
                    $pdo->exec('DROP TABLE IF EXISTS `' . $name . '`');
                }
            }
        }
    } catch (Throwable $exception) {
        echo 'lab cleanup warning: ' . $exception->getMessage() . "\n";
    }
}

if ($action === 'cleanup') {
    $state = p23clState($stateFile);
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($state['user_ids'] ?? [])))));
    $password = (string) ($state['password'] ?? '');

    p23clDropLabTables($ids);

    if ($ids !== []) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        DB::execute('DELETE FROM nv_lab_files WHERE project_id IN (SELECT id FROM nv_lab_projects WHERE user_id IN (' . $in . '))', $ids);
        DB::execute('DELETE FROM nv_lab_projects WHERE user_id IN (' . $in . ')', $ids);
        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $in . ')', $ids);
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $in . ')', $ids);
    }

    $suffix = (string) ($state['suffix'] ?? '');
    if ($suffix !== '') {
        DB::execute("DELETE FROM nv_users WHERE email LIKE ?", ['p23.lab.' . $suffix . '.%']);
    }

    @unlink($stateFile);
    echo "clean users=" . count($ids) . "\n";
    exit(0);
}

if ($action !== 'create') {
    exit("usage: create|cleanup\n");
}

$password = 'Phase23LabUi12345!';
$suffix   = bin2hex(random_bytes(4));
$roleId   = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
$hash     = password_hash($password, PASSWORD_DEFAULT);
$users    = [];
$emails   = [];

foreach (['a', 'b'] as $label) {
    $email = 'p23.lab.' . $suffix . '.' . $label . '@example.test';
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status, last_login_at)
         VALUES (?, ?, ?, ?, ?, "active", NOW())',
        [$roleId, 'طالب', 'المختبر ' . $label, $email, $hash]
    );
    $users[] = (int) DB::lastInsertId();
    $emails[$label] = $email;
}

file_put_contents($stateFile, json_encode([
    'suffix'   => $suffix,
    'password' => $password,
    'emails'   => $emails,
    'user_ids' => $users,
    'a_id'     => $users[0],
    'b_id'     => $users[1],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "created suffix={$suffix} a={$users[0]} b={$users[1]}\n";
