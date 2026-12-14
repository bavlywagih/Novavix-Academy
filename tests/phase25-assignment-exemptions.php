<?php

declare(strict_types=1);

/**
 * Phase 25.8 — optional assignments and per-student exemptions.
 * Run: NV_CONFIG_FILE="$PWD/config/config.test.php" C:\xampp\php\php.exe tests/phase25-assignment-exemptions.php
 *
 * Isolated *_test database only; all fixtures removed in finally.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\Assignments;

$results = [];
$created = ['users' => [], 'courses' => [], 'assignments' => []];
$suffix = bin2hex(random_bytes(4));

function p25xCheck(string $name, callable $test): void
{
    global $results;
    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p25xExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p25xRole(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ? LIMIT 1', [$name]);
    p25xExpect($id > 0, 'role missing: ' . $name);
    return $id;
}

function p25xUser(string $role, string $label): int
{
    global $suffix, $created;
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p25xRole($role), 'Phase25X', $label, 'phase25x.' . $suffix . '.' . $label . '@novavix.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.']
    );
    $id = DB::lastInsertId();
    $created['users'][] = $id;
    return $id;
}

function p25xCourse(string $suffix, int $instructorId, int $adminId): int
{
    global $created;
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "1 hour", "0.00", 1, "published", ?, ?, ?)',
        ['كورس إعفاء ' . $suffix, 'p25x-' . $suffix, 'ملخص', 'وصف', $instructorId, $adminId, $adminId]
    );
    $id = DB::lastInsertId();
    $created['courses'][] = $id;
    return $id;
}

function p25xEnroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$userId, $courseId]
    );
}

function p25xAssign(int $actorId, int $courseId, string $title, bool $optional): array
{
    global $created;
    $result = Assignments::create($actorId, [
        'course_id' => (string) $courseId,
        'title_ar' => $title,
        'instructions_ar' => 'تعليمات الواجب',
        'max_score' => '100',
        'due_at' => '',
        'deadline_preset' => 'none',
        'is_published' => '1',
        'is_optional' => $optional ? '1' : '0',
        'allow_text' => '1',
        'allow_files' => '1',
        'allow_links' => '0',
        'allow_resubmission' => '1',
        'allowed_types' => ['pdf'],
        'max_file_mb' => '1',
    ]);
    if (($result['ok'] ?? false) === true && isset($result['id'])) {
        $created['assignments'][] = (int) $result['id'];
    }
    return $result;
}

$admin = 0;

try {
    p25xExpect(Assignments::supportsOptional(), 'optional column unavailable');
    p25xExpect(Assignments::supportsExemptions(), 'exemption table unavailable');

    $admin = p25xUser('admin', 'admin');
    $instructorOwn = p25xUser('instructor', 'own');
    $instructorOther = p25xUser('instructor', 'otherinstr');
    $student = p25xUser('student', 'student');
    $studentOther = p25xUser('student', 'otherstudent');

    $courseId = p25xCourse($suffix . 'c1', $instructorOwn, $admin);
    $courseOther = p25xCourse($suffix . 'c2', $instructorOther, $admin);

    p25xEnroll($student, $courseId);
    p25xEnroll($studentOther, $courseOther);

    $studentEmail = 'phase25x.' . $suffix . '.student@novavix.test';
    $otherEmail = 'phase25x.' . $suffix . '.otherstudent@novavix.test';
    $instructorEmail = 'phase25x.' . $suffix . '.own@novavix.test';

    $optionalId = 0;
    $requiredId = 0;

    p25xCheck('create optional assignment stores flag', function () use ($admin, $courseId, &$optionalId, &$requiredId): string {
        global $created;
        $r1 = p25xAssign($admin, $courseId, 'واجب اختياري', true);
        p25xExpect(($r1['ok'] ?? false) === true, 'optional create failed: ' . json_encode($r1, JSON_UNESCAPED_UNICODE));
        $optionalId = (int) $r1['id'];
        $r2 = p25xAssign($admin, $courseId, 'واجب إلزامي', false);
        p25xExpect(($r2['ok'] ?? false) === true, 'required create failed: ' . json_encode($r2, JSON_UNESCAPED_UNICODE));
        $requiredId = (int) $r2['id'];

        $d1 = Assignments::adminDetail($admin, $optionalId);
        $d2 = Assignments::adminDetail($admin, $requiredId);
        p25xExpect((int) ($d1['assignment']['is_optional'] ?? -1) === 1, 'optional flag not stored');
        p25xExpect((int) ($d2['assignment']['is_optional'] ?? -1) === 0, 'required flag not stored');
        p25xExpect(($d1['optionalSupported'] ?? false) === true, 'optionalSupported missing');
        p25xExpect(($d1['exemptionsSupported'] ?? false) === true, 'exemptionsSupported missing');
        return 'optional=1 required=0';
    });

    p25xCheck('update toggles optional flag both ways', function () use ($admin, $courseId, &$optionalId): string {
        $base = [
            'course_id' => (string) $courseId,
            'title_ar' => 'واجب اختياري معدل',
            'instructions_ar' => 'تعليمات محدثة',
            'max_score' => '100',
            'due_at' => '',
            'deadline_preset' => 'none',
            'is_published' => '1',
            'allow_text' => '1',
            'allow_files' => '1',
            'allow_links' => '0',
            'allow_resubmission' => '1',
            'allowed_types' => ['pdf'],
            'max_file_mb' => '1',
        ];
        $r = Assignments::update($admin, $optionalId, array_merge($base, ['is_optional' => '0']));
        p25xExpect(($r['ok'] ?? false) === true, 'update to required failed');
        $d = Assignments::adminDetail($admin, $optionalId);
        p25xExpect((int) ($d['assignment']['is_optional'] ?? -1) === 0, 'toggle to 0 failed');

        $r = Assignments::update($admin, $optionalId, array_merge($base, ['is_optional' => '1']));
        p25xExpect(($r['ok'] ?? false) === true, 'update to optional failed');
        $d = Assignments::adminDetail($admin, $optionalId);
        p25xExpect((int) ($d['assignment']['is_optional'] ?? -1) === 1, 'toggle to 1 failed');
        return '0 -> 1';
    });

    p25xCheck('exemption input validation and enrollment checks', function () use ($admin, $requiredId, $studentEmail, $otherEmail, $instructorEmail): string {
        $r = Assignments::addExemption($admin, $requiredId, 'not-an-email', '');
        p25xExpect(($r['ok'] ?? true) === false && ($r['reason'] ?? '') === 'validation', 'invalid email not rejected');
        p25xExpect((string) ($r['errors']['email'] ?? '') === 'invalid_email', 'invalid_email code missing');

        $r = Assignments::addExemption($admin, $requiredId, $instructorEmail, '');
        p25xExpect((string) ($r['errors']['email'] ?? '') === 'student_not_found', 'non-student not rejected');

        $r = Assignments::addExemption($admin, $requiredId, $otherEmail, '');
        p25xExpect((string) ($r['errors']['email'] ?? '') === 'not_enrolled', 'other-course student not rejected');

        $r = Assignments::addExemption($admin, $requiredId, strtoupper($studentEmail), 'سبب');
        p25xExpect(($r['ok'] ?? false) === true, 'valid exemption failed: ' . json_encode($r, JSON_UNESCAPED_UNICODE));

        $dup = Assignments::addExemption($admin, $requiredId, $studentEmail, '');
        p25xExpect((string) ($dup['errors']['email'] ?? '') === 'already_exempt', 'duplicate not rejected');
        return 'invalid/nonstudent/not-enrolled/duplicate rejected';
    });

    p25xCheck('exemption list scoped and audit recorded', function () use ($admin, $requiredId, $studentEmail): string {
        $list = Assignments::exemptionsForAssignment($admin, $requiredId);
        p25xExpect(($list['ok'] ?? false) === true, 'list failed');
        p25xExpect(count((array) ($list['items'] ?? [])) === 1, 'expected one exemption');
        p25xExpect((string) $list['items'][0]['email'] === $studentEmail, 'wrong exempted student');

        $audit = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_activity_log
             WHERE action = ? AND target_type = ? AND target_id = ?',
            ['assignment.update', 'assignment', $requiredId]
        );
        p25xExpect($audit >= 2, 'expected create+exemption audit rows, got ' . $audit);
        return 'items=1 audit=' . $audit;
    });

    p25xCheck('permission boundaries for exemptions', function () use ($admin, $instructorOwn, $instructorOther, $student, $requiredId, $courseId, $studentEmail): string {
        $deniedStudent = Assignments::addExemption($student, $requiredId, $studentEmail, '');
        p25xExpect(($deniedStudent['ok'] ?? true) === false && ($deniedStudent['reason'] ?? '') === 'forbidden', 'student allowed to exempt');

        $deniedList = Assignments::exemptionsForAssignment($student, $requiredId);
        p25xExpect(($deniedList['reason'] ?? '') === 'forbidden', 'student allowed to list exemptions');

        $foreign = Assignments::addExemption($instructorOther, $requiredId, $studentEmail, '');
        p25xExpect(($foreign['reason'] ?? '') === 'forbidden', 'foreign instructor allowed');

        $ownList = Assignments::exemptionsForAssignment($instructorOwn, $requiredId);
        p25xExpect(($ownList['ok'] ?? false) === true, 'owning instructor cannot read exemptions');

        $foreignCourse = p25xAssign($admin, $courseId, 'واجب للإعفاء', false);
        p25xExpect(($foreignCourse['ok'] ?? false) === true, 'fixture assignment failed');
        $fixtureId = (int) $foreignCourse['id'];

        // Remove the only valid exemption then re-add through the owning instructor.
        $items = (array) (Assignments::exemptionsForAssignment($admin, $requiredId)['items'] ?? []);
        $exemptionId = (int) $items[0]['id'];
        $deniedRemove = Assignments::removeExemption($student, $requiredId, $exemptionId);
        p25xExpect(($deniedRemove['ok'] ?? true) === false && ($deniedRemove['reason'] ?? '') === 'forbidden', 'student removed exemption');
        $foreignRemove = Assignments::removeExemption($instructorOther, $requiredId, $exemptionId);
        p25xExpect(($foreignRemove['reason'] ?? '') === 'forbidden', 'foreign instructor removed exemption');

        $removed = Assignments::removeExemption($admin, $requiredId, $exemptionId);
        p25xExpect(($removed['ok'] ?? false) === true, 'admin remove failed: ' . json_encode($removed, JSON_UNESCAPED_UNICODE));
        $wrongScope = Assignments::removeExemption($admin, $fixtureId, $exemptionId);
        p25xExpect(($wrongScope['ok'] ?? true) === false, 'cross-assignment exemption removal allowed');

        $added = Assignments::addExemption($instructorOwn, $requiredId, $studentEmail, 'إعفاء المدرّب');
        p25xExpect(($added['ok'] ?? false) === true, 'owning instructor add failed: ' . json_encode($added, JSON_UNESCAPED_UNICODE));
        $missing = Assignments::removeExemption($admin, $requiredId, 999999999);
        p25xExpect(($missing['ok'] ?? true) === false && ($missing['reason'] ?? '') === 'not_found', 'missing exemption not rejected');
        return 'student/foreign denied; owner allowed; cross-scope blocked';
    });
} finally {
    try {
        if ($created['users'] !== []) {
            $ph = implode(',', array_fill(0, count($created['users']), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $ph . ')', $created['users']);
            DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $ph . ')', $created['users']);
        }
        if ($created['assignments'] !== []) {
            $ph = implode(',', array_fill(0, count($created['assignments']), '?'));
            DB::execute('DELETE FROM nv_assignment_exemptions WHERE assignment_id IN (' . $ph . ')', $created['assignments']);
        }
        if ($created['courses'] !== []) {
            $ph = implode(',', array_fill(0, count($created['courses']), '?'));
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $ph . ')', $created['courses']);
        }
        if ($created['users'] !== []) {
            $ph = implode(',', array_fill(0, count($created['users']), '?'));
            DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $ph . ')', $created['users']);
            DB::execute('DELETE FROM nv_users WHERE id IN (' . $ph . ')', $created['users']);
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, 'cleanup: ' . $exception->getMessage() . "\n");
    }
}

$passed = 0;
$failed = 0;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo 'PASS  ' . $result['name'] . '  [' . $result['detail'] . "]\n";
    } else {
        $failed++;
        echo 'FAIL  ' . $result['name'] . '  -> ' . $result['detail'] . "\n";
    }
}

echo "\n{$passed}/" . ($passed + $failed) . " checks passed\n";
exit($failed === 0 ? 0 : 1);
