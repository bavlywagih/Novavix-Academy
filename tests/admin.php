<?php

declare(strict_types=1);

/**
 * Phase 3 — audit trail and isolated test database.
 * Run: php tests/admin.php
 */

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\AdminAudit;

$results = [];

function adminCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function adminExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function adminExpectThrows(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (Throwable $exception) {
        return;
    }

    throw new RuntimeException($message);
}

function adminExpectThrowsType(callable $callback, string $class, string $message): void
{
    try {
        $callback();
    } catch (Throwable $exception) {
        if ($exception instanceof $class) {
            return;
        }

        throw new RuntimeException(
            $message . ' (received ' . get_class($exception) . ': ' . $exception->getMessage() . ')'
        );
    }

    throw new RuntimeException($message);
}

$suffix     = substr((string) time(), -7) . bin2hex(random_bytes(2));
$email      = 'phase3.cli.audit.' . $suffix . '@novavix.test';
$password   = 'AuditPass12345';
$actorId    = 0;
$settingKey = 'phase3.cli.rollback.' . $suffix;
$committedKey = 'phase3.cli.commit.' . $suffix;

function adminCleanup(int $actorId, string $settingKey, string $committedKey): void
{
    if ($actorId > 0) {
        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id = ? OR target_id = ?', [$actorId, $actorId]);
        DB::execute('DELETE FROM nv_login_attempts WHERE email LIKE ?', ['phase3.cli.audit.%']);
        DB::execute('DELETE FROM nv_rate_limits WHERE identifier LIKE ?', ['phase3.cli.audit.%']);
        DB::execute('DELETE FROM nv_users WHERE id = ?', [$actorId]);
    }

    DB::execute('DELETE FROM nv_settings WHERE setting_key IN (?, ?)', [$settingKey, $committedKey]);
}

adminCleanup(0, $settingKey, $committedKey);

try {
    adminCheck('Tests run against the dedicated test database', static function () {
        $name = (string) DB::databaseName();
        adminExpect($name === (string) Config::get('db.name'), 'config/database mismatch');
        adminExpect(str_ends_with($name, '_test'), 'database is not isolated');

        return $name;
    });

    adminCheck('Migration 005 is recorded', static function () {
        $count = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_schema_migrations WHERE migration = ?',
            ['005_admin_management.sql']
        );
        adminExpect($count === 1, '005_admin_management.sql is not recorded');

        return '005 applied';
    });

    adminCheck('Activity table has the expected columns', static function () {
        $columns = DB::fetchAll('SHOW COLUMNS FROM nv_activity_log');
        $names   = array_map(static fn (array $row): string => (string) $row['Field'], $columns);

        adminExpect($names === [
            'id', 'actor_user_id', 'action', 'target_type', 'target_id',
            'metadata', 'ip', 'created_at',
        ], 'unexpected columns: ' . implode(',', $names));

        foreach ($names as $name) {
            adminExpect(
                preg_match('/(email|pass|token|session|csrf|secret)/i', $name) !== 1,
                'sensitive column present: ' . $name
            );
        }

        return implode(', ', $names);
    });

    adminCheck('Activity table indexes exist', static function () {
        $rows = DB::fetchAll('SHOW INDEX FROM nv_activity_log');
        $keys = array_values(array_unique(array_map(
            static fn (array $row): string => (string) $row['Key_name'],
            $rows
        )));

        foreach ([
            'PRIMARY',
            'idx_activity_created',
            'idx_activity_actor',
            'idx_activity_target',
            'idx_activity_action',
        ] as $key) {
            adminExpect(in_array($key, $keys, true), 'missing index ' . $key);
        }

        return count($keys) . ' index names';
    });

    adminCheck('Actor foreign key is nullable and set-null', static function () {
        $fk = DB::fetch(
            "SELECT DELETE_RULE, IS_NULLABLE
             FROM information_schema.REFERENTIAL_CONSTRAINTS rc
             JOIN information_schema.COLUMNS c
               ON c.TABLE_SCHEMA = rc.CONSTRAINT_SCHEMA
              AND c.TABLE_NAME = rc.TABLE_NAME
              AND c.COLUMN_NAME = 'actor_user_id'
             WHERE rc.CONSTRAINT_SCHEMA = DATABASE()
               AND rc.TABLE_NAME = 'nv_activity_log'
               AND rc.CONSTRAINT_NAME = 'fk_activity_actor'"
        );

        adminExpect($fk !== null, 'actor foreign key missing');
        adminExpect(strtoupper((string) $fk['DELETE_RULE']) === 'SET NULL', 'delete rule is not SET NULL');
        adminExpect(strtoupper((string) $fk['IS_NULLABLE']) === 'YES', 'actor column is not nullable');

        return 'SET NULL';
    });

    adminCheck('A fixture actor is created', static function () use ($email, $password, &$actorId) {
        $roleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
        adminExpect($roleId > 0, 'student role missing');

        // Direct insert: no operational log entry is produced by test setup.
        DB::execute(
            'INSERT INTO nv_users
                (role_id, first_name, last_name, email, password_hash, status)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $roleId,
                'Audit',
                'Actor',
                $email,
                password_hash($password, PASSWORD_DEFAULT),
                'active',
            ]
        );

        $actorId = DB::lastInsertId();
        adminExpect($actorId > 0, 'fixture user id missing');

        return 'user #' . $actorId;
    });

    adminCheck('Audit is rejected outside a transaction', static function () use (&$actorId) {
        $before = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_activity_log WHERE actor_user_id = ?',
            [$actorId]
        );

        adminExpectThrowsType(
            static fn () => AdminAudit::record(
                $actorId,
                AdminAudit::USER_PROFILE_UPDATE,
                $actorId,
                ['fields' => ['first_name']]
            ),
            LogicException::class,
            'outside-transaction audit was accepted'
        );

        $after = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_activity_log WHERE actor_user_id = ?',
            [$actorId]
        );

        adminExpect($before === $after, 'outside-transaction audit inserted a row');

        return 'LogicException, no row';
    });

    adminCheck('Audit stores only a truncated network address', static function () {
        $method = new ReflectionMethod(AdminAudit::class, 'truncateIp');
        $method->setAccessible(true);

        $cases = [
            '192.168.1.123'                  => '192.168.1.0',
            '203.0.113.9'                    => '203.0.113.0',
            '127.0.0.1'                      => '127.0.0.0',
            '2001:db8:abcd:1234:5678:90ab:cdef:1234' => '2001:db8:abcd:1234::',
            '2001:db8::1'                    => '2001:db8::',
            'not-an-ip'                      => '',
            ''                               => '',
        ];

        foreach ($cases as $input => $expected) {
            $actual = $method->invoke(null, $input);

            adminExpect(
                $actual === $expected,
                'unexpected network prefix for ' . $input . ': ' . var_export($actual, true)
            );
        }

        return count($cases) . ' addresses';
    });

    adminCheck('Profile audit is recorded with normalized fields', static function () use (&$actorId) {
        $id = DB::transaction(static fn (): int => AdminAudit::record(
            $actorId,
            AdminAudit::USER_PROFILE_UPDATE,
            $actorId,
            ['fields' => ['phone', 'first_name', 'phone']]
        ));

        adminExpect($id > 0, 'audit id missing');

        $row = DB::fetch('SELECT * FROM nv_activity_log WHERE id = ?', [$id]);
        adminExpect($row !== null, 'audit row missing');
        adminExpect((int) $row['actor_user_id'] === $actorId, 'actor mismatch');
        adminExpect((string) $row['action'] === AdminAudit::USER_PROFILE_UPDATE, 'action mismatch');
        adminExpect((string) $row['target_type'] === 'user', 'target type mismatch');
        adminExpect((int) $row['target_id'] === $actorId, 'target id mismatch');
        adminExpect((string) $row['ip'] === '', 'CLI audit should not store an IP');
        adminExpect((string) $row['created_at'] !== '', 'created_at missing');

        $metadata = json_decode((string) $row['metadata'], true);
        adminExpect(is_array($metadata), 'metadata is not JSON');
        adminExpect($metadata['fields'] === ['first_name', 'phone'], 'fields were not normalized');

        return 'row #' . $id;
    });

    adminCheck('Status, role and permission audits use the right target types', static function () use (&$actorId) {
        $statusId = DB::transaction(static fn (): int => AdminAudit::record(
            $actorId,
            AdminAudit::USER_STATUS_SUSPEND,
            $actorId,
            [
                'old_status' => 'active',
                'new_status' => 'suspended',
            ]
        ));

        $roleId = DB::transaction(static fn (): int => AdminAudit::record(
            $actorId,
            AdminAudit::USER_ROLE_UPDATE,
            $actorId,
            [
                'old_role' => 'student',
                'new_role' => 'instructor',
            ]
        ));

        $permissionId = DB::transaction(static fn (): int => AdminAudit::record(
            $actorId,
            AdminAudit::ROLE_PERMISSIONS_UPDATE,
            3,
            [
                'granted' => ['users.view', 'admin.access'],
                'revoked' => ['courses.manage'],
            ]
        ));

        $rows = DB::fetchAll(
            'SELECT id, action, target_type, metadata FROM nv_activity_log WHERE id IN (?, ?, ?) ORDER BY id',
            [$statusId, $roleId, $permissionId]
        );

        adminExpect(count($rows) === 3, 'expected three audit rows');

        $byAction = [];
        foreach ($rows as $row) {
            $byAction[(string) $row['action']] = $row;
        }

        adminExpect($byAction[AdminAudit::USER_STATUS_SUSPEND]['target_type'] === 'user', 'status target type');
        adminExpect($byAction[AdminAudit::USER_ROLE_UPDATE]['target_type'] === 'user', 'role target type');
        adminExpect($byAction[AdminAudit::ROLE_PERMISSIONS_UPDATE]['target_type'] === 'role', 'permissions target type');

        $metadata = json_decode((string) $byAction[AdminAudit::ROLE_PERMISSIONS_UPDATE]['metadata'], true);
        adminExpect(is_array($metadata), 'permission metadata is not JSON');
        adminExpect($metadata['granted'] === ['admin.access', 'users.view'], 'granted permissions not sorted');
        adminExpect($metadata['revoked'] === ['courses.manage'], 'revoked permissions mismatch');

        return '3 rows';
    });

    adminCheck('Unknown actions and bad ids are rejected', static function () use (&$actorId) {
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, 'user.delete', $actorId, []),
            'unknown action was accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record(0, AdminAudit::USER_PROFILE_UPDATE, $actorId, ['fields' => ['first_name']]),
            'zero actor was accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::USER_PROFILE_UPDATE, 0, ['fields' => ['first_name']]),
            'zero target was accepted'
        );

        return 'action + ids';
    });

    adminCheck('Sensitive metadata keys are rejected', static function () use (&$actorId, $email, $password) {
        $bad = [
            ['email' => $email],
            ['password' => $password],
            ['password_hash' => '$2y$10$not-a-real-hash'],
            ['token' => 'token-value'],
            ['session_id' => 'session-value'],
            ['csrf' => 'csrf-value'],
            ['ip' => '203.0.113.9'],
        ];

        foreach ($bad as $metadata) {
            adminExpectThrows(
                static fn () => AdminAudit::record($actorId, AdminAudit::USER_PROFILE_UPDATE, $actorId, $metadata),
                'sensitive metadata key was accepted: ' . implode(',', array_keys($metadata))
            );
        }

        return count($bad) . ' rejected keys';
    });

    adminCheck('Metadata shapes are validated', static function () use (&$actorId) {
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::USER_PROFILE_UPDATE, $actorId, ['fields' => ['email']]),
            'email profile field was accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::USER_PROFILE_UPDATE, $actorId, ['fields' => []]),
            'empty profile fields were accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::USER_STATUS_SUSPEND, $actorId, [
                'old_status' => 'active',
                'new_status' => 'active',
            ]),
            'unchanged status was accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::USER_STATUS_SUSPEND, $actorId, [
                'old_status' => 'active',
                'new_status' => 'deleted',
            ]),
            'unknown status was accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::USER_ROLE_UPDATE, $actorId, [
                'old_role' => 'student',
                'new_role' => 'student',
            ]),
            'unchanged role was accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::USER_ROLE_UPDATE, $actorId, [
                'old_role' => 'student',
                'new_role' => 'ROOT',
            ]),
            'invalid role was accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::ROLE_PERMISSIONS_UPDATE, 3, [
                'granted' => ['.bad permission'],
                'revoked' => [],
            ]),
            'invalid permission was accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::ROLE_PERMISSIONS_UPDATE, 3, [
                'granted' => ['users.view'],
                'revoked' => ['users.view'],
            ]),
            'overlapping permission was accepted'
        );
        adminExpectThrows(
            static fn () => AdminAudit::record($actorId, AdminAudit::ROLE_PERMISSIONS_UPDATE, 3, [
                'granted' => [],
                'revoked' => [],
            ]),
            'empty permission change was accepted'
        );

        return '9 shape rules';
    });

    adminCheck('Audit and business write commit together', static function () use (&$actorId, $committedKey) {
        DB::transaction(static function () use (&$actorId, $committedKey): void {
            DB::execute(
                'INSERT INTO nv_settings (setting_key, setting_value, setting_type, setting_group, label)
                 VALUES (?, ?, ?, ?, ?)',
                [$committedKey, '1', 'bool', 'phase3-test', 'Phase 3 commit probe']
            );

            AdminAudit::record($actorId, AdminAudit::USER_PROFILE_UPDATE, $actorId, [
                'fields' => ['first_name'],
            ]);
        });

        $setting = DB::scalar('SELECT setting_value FROM nv_settings WHERE setting_key = ?', [$committedKey]);
        $audit   = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_activity_log WHERE actor_user_id = ? AND action = ?',
            [$actorId, AdminAudit::USER_PROFILE_UPDATE]
        );

        adminExpect($setting === '1', 'business write did not commit');
        adminExpect($audit >= 1, 'audit row did not commit');

        return 'both committed';
    });

    adminCheck('A failed audit insert rolls the business write back', static function () use (&$actorId, $settingKey) {
        $failed = false;

        try {
            DB::transaction(static function () use ($settingKey): void {
                DB::execute(
                    'INSERT INTO nv_settings (setting_key, setting_value, setting_type, setting_group, label)
                     VALUES (?, ?, ?, ?, ?)',
                    [$settingKey, '1', 'bool', 'phase3-test', 'Phase 3 rollback probe']
                );

                // No such actor: the FK fails, so the setting insert must roll back.
                AdminAudit::record(999999999, AdminAudit::USER_PROFILE_UPDATE, 1, [
                    'fields' => ['first_name'],
                ]);
            });
        } catch (Throwable $exception) {
            $failed = true;
        }

        adminExpect($failed, 'audit failure did not propagate');
        $setting = DB::scalar('SELECT setting_value FROM nv_settings WHERE setting_key = ?', [$settingKey]);
        adminExpect($setting === null, 'business write survived a failed audit insert');

        return 'rolled back';
    });

    adminCheck('Audit rows contain no fixture secret or e-mail', static function () use (&$actorId, $email, $password) {
        $rows = DB::fetchAll('SELECT action, metadata, ip FROM nv_activity_log WHERE actor_user_id = ?', [$actorId]);
        adminExpect($rows !== [], 'no audit rows found');

        $haystack = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        adminExpect(is_string($haystack), 'could not encode audit rows');

        foreach ([$email, $password, 'token-value', 'session-value', 'csrf-value'] as $value) {
            adminExpect(!str_contains($haystack, $value), 'secret leaked into audit metadata');
        }

        return count($rows) . ' rows clean';
    });
} finally {
    adminCleanup($actorId, $settingKey, $committedKey);
}

$passed = 0;
foreach ($results as $row) {
    echo ($row['ok'] ? '  [ok]   ' : '  [FAIL] ') . $row['name'];
    echo $row['detail'] !== '' ? ' — ' . $row['detail'] : '';
    echo PHP_EOL;
    $passed += $row['ok'] ? 1 : 0;
}

echo PHP_EOL . $passed . '/' . count($results) . " checks passed.\n";
exit($passed === count($results) ? 0 : 1);
