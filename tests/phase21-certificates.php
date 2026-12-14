<?php

declare(strict_types=1);

/**
 * Phase 21 — tokenized certificate links, eligibility policy and revocation.
 *
 * Run: NV_CONFIG_FILE="<project>/config/config.test.php" C:\xampp\php\php.exe tests/phase21-certificates.php
 *
 * The isolated *_test database is the only database this file may touch, and the
 * admin bypass used for the policy/revoke checks is defined by
 * tests/support/admin-test-bypass.php, which refuses to run outside testing.
 *
 * Scope: Phase 8 already proved issuance, idempotency and concurrency. These
 * checks cover what Phase 21 changed — random-code share links, the public
 * verify payload, the configurable thresholds and revocation semantics.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Core\Settings;
use App\Services\CertificateService;
use App\Services\StudentLearning;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

/** Created ids, drained in the finally block. */
$created = ['users' => [], 'courses' => [], 'certificates' => [], 'assignments' => [], 'exceptions' => []];

function p21cCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p21cExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p21cRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p21cExpect($id > 0, 'missing role ' . $name);

    return $id;
}

/** @return int */
function p21cUser(int $roleId, string $email, string $first, string $last): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId, $first, $last, $email, password_hash('Phase21Cert12345!', PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $GLOBALS['created']['users'][] = $id;

    return $id;
}

/**
 * Published course with $lessonCount visible lessons.
 *
 * @return array{id: int, lessons: array<int, int>}
 */
function p21cCourse(string $slug, int $lessonCount, int $instructorId, int $adminId): array
{
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, "published", ?, ?, ?)',
        ['شهادة ' . $slug, $slug, 'ملخص ' . $slug, 'وصف ' . $slug, 'beginner', '3 hours', '0.00', 1,
            $instructorId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();
    $GLOBALS['created']['courses'][] = $courseId;

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order) VALUES (?, ?, 0)',
        [$courseId, 'قسم الشهادة']
    );
    $sectionId = (int) DB::lastInsertId();

    $lessons = [];

    for ($i = 1; $i <= $lessonCount; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, content_type, duration_seconds,
                                            is_visible, is_free)
             VALUES (?, ?, ?, "text", 600, 1, 1)',
            [$courseId, $sectionId, 'درس ' . $i]
        );
        $lessons[] = (int) DB::lastInsertId();
    }

    return ['id' => $courseId, 'lessons' => $lessons];
}

function p21cEnroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, "self", NOW())
         ON DUPLICATE KEY UPDATE status = VALUES(status)',
        [$userId, $courseId, StudentLearning::ENROLLMENT_ACTIVE]
    );
}

/** @param array<int, int> $lessonIds */
function p21cComplete(int $userId, int $courseId, array $lessonIds): void
{
    foreach ($lessonIds as $lessonId) {
        DB::execute(
            'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
             VALUES (?, ?, ?, 600, NOW())
             ON DUPLICATE KEY UPDATE completed_at = NOW()',
            [$userId, $courseId, $lessonId]
        );
    }
}

function p21cSetPolicy(int $progress, int $assignments): void
{
    Settings::set('certificates.progress_threshold', (string) $progress, 'int', 'certificates', 'Phase 21 test');
    Settings::set('certificates.assignment_threshold', (string) $assignments, 'int', 'certificates', 'Phase 21 test');
    Settings::flush();
}

/**
 * The last path segment before the query string, used to prove links carry the
 * random code rather than the sequential certificate id.
 */
function p21cLinkSegment(string $url): string
{
    $path = (string) parse_url($url, PHP_URL_PATH);

    return trim($path, '/') === '' ? '' : basename($path);
}

// --------------------------------------------------------------------- setup

$adminId = 0;
$instructorId = 0;
$studentA = 0;
$studentB = 0;
$certA = 0;
$certB = 0;
$codeA = '';
$codeB = '';
$policyKeys = ['certificates.progress_threshold', 'certificates.assignment_threshold'];
$policyBackup = [];

try {
    $adminRole      = p21cRoleId('admin');
    $instructorRole = p21cRoleId('instructor');
    $studentRole    = p21cRoleId('student');

    $suffix = substr(bin2hex(random_bytes(3)), 0, 6);

    foreach ($policyKeys as $key) {
        $policyBackup[$key] = DB::scalar('SELECT setting_value FROM nv_settings WHERE setting_key = ?', [$key]);
    }

    $adminId      = p21cUser($adminRole, 'p21cert.' . $suffix . '.admin@novavix.test', 'مدير', 'شهادة');
    $instructorId = p21cUser($instructorRole, 'p21cert.' . $suffix . '.inst@novavix.test', 'مدرب', 'شهادة');
    $studentA     = p21cUser($studentRole, 'p21cert.' . $suffix . '.a@novavix.test', 'طالب', 'شهادة أ');
    $studentB     = p21cUser($studentRole, 'p21cert.' . $suffix . '.b@novavix.test', 'طالب', 'شهادة ب');

    // Admin session so the write paths pass their stale-session guard.
    $adminRow = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$adminId]);
    $_SESSION['auth_user_id']         = (int) $adminRow['id'];
    $_SESSION['auth_session_version'] = (int) $adminRow['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();

    // C1: 4 lessons, student A finishes 3 (75%), student B finishes 4 (100%).
    $c1 = p21cCourse('p21cert-' . $suffix . '-c1', 4, $instructorId, $adminId);
    p21cEnroll($studentA, $c1['id']);
    p21cEnroll($studentB, $c1['id']);
    p21cComplete($studentA, $c1['id'], array_slice($c1['lessons'], 0, 3));
    p21cComplete($studentB, $c1['id'], $c1['lessons']);

    // C2: 2 lessons, student A finishes 1 (50%) — under the default threshold.
    $c2 = p21cCourse('p21cert-' . $suffix . '-c2', 2, $instructorId, $adminId);
    p21cEnroll($studentA, $c2['id']);
    p21cComplete($studentA, $c2['id'], [$c2['lessons'][0]]);

    // C3: 2 lessons, student A finishes both, plus a graded assignment scoring 30%.
    $c3 = p21cCourse('p21cert-' . $suffix . '-c3', 2, $instructorId, $adminId);
    p21cEnroll($studentA, $c3['id']);
    p21cComplete($studentA, $c3['id'], $c3['lessons']);
    DB::execute(
        'INSERT INTO nv_assignments (course_id, title_ar, instructions_ar, max_score, is_published, created_by)
         VALUES (?, ?, ?, 10.00, 1, ?)',
        [$c3['id'], 'واجب الشهادة', 'تعليمات', $adminId]
    );
    $assignmentId = (int) DB::lastInsertId();
    $GLOBALS['created']['assignments'][] = $assignmentId;
    DB::execute(
        'INSERT INTO nv_assignment_submissions (assignment_id, user_id, attempt_no, status, score, submitted_at,
                                                graded_at)
         VALUES (?, ?, 1, "graded", 3.00, NOW(), NOW())',
        [$assignmentId, $studentA]
    );

    // C4: 4 lessons, student A finishes 1 (25%) — only a manual exception issues.
    $c4 = p21cCourse('p21cert-' . $suffix . '-c4', 4, $instructorId, $adminId);
    p21cEnroll($studentA, $c4['id']);
    p21cComplete($studentA, $c4['id'], [$c4['lessons'][0]]);

    // C5: 3 lessons, student A finishes 2 (66%) — used for the threshold gate.
    $c5 = p21cCourse('p21cert-' . $suffix . '-c5', 3, $instructorId, $adminId);
    p21cEnroll($studentA, $c5['id']);
    p21cComplete($studentA, $c5['id'], array_slice($c5['lessons'], 0, 2));

    p21cSetPolicy(CertificateService::DEFAULT_PROGRESS_THRESHOLD, CertificateService::DEFAULT_ASSIGNMENT_THRESHOLD);
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
}

// ------------------------------------------------------------------ assertions

$setupFailed = false;

foreach ($results as $boot) {
    if ($boot['name'] === 'fixture setup') {
        $setupFailed = true;
        echo 'SETUP FAIL  ' . $boot['detail'] . "\n";
    }
}

if ($setupFailed) {
    echo "\n0/" . count($results) . " checks passed (fixture could not be built)\n";
    exit(1);
}

p21cCheck('eligibility policy defaults to 60% progress and 60% assignments', function () {
    $policy = CertificateService::policy();

    p21cExpect($policy['progress_threshold'] === 60, 'progress default is ' . $policy['progress_threshold']);
    p21cExpect($policy['assignment_threshold'] === 60, 'assignment default is ' . $policy['assignment_threshold']);

    return 'thresholds 60/60';
});

p21cCheck('50% progress is refused while 75% is issued', function () use ($studentA, $c2, $c1, &$certA) {
    $blocked = CertificateService::issueIfEligible($studentA, $c2['id']);

    p21cExpect($blocked['ok'] === false && $blocked['reason'] === 'incomplete', json_encode($blocked, JSON_UNESCAPED_UNICODE));

    $issued = CertificateService::issueIfEligible($studentA, $c1['id']);

    p21cExpect($issued['ok'] === true && $issued['already'] === false, json_encode($issued, JSON_UNESCAPED_UNICODE));
    $certA = (int) $issued['id'];
    $GLOBALS['created']['certificates'][] = $certA;

    return '50% blocked, 75% issued';
});

p21cCheck('the second student gets an independent certificate at 100%', function () use ($studentB, $c1, &$certB, &$codeB) {
    $issued = CertificateService::issueIfEligible($studentB, $c1['id']);

    p21cExpect(($issued['ok'] ?? false) === true && ($issued['already'] ?? false) === false, json_encode($issued, JSON_UNESCAPED_UNICODE));
    $certB = (int) $issued['id'];
    $GLOBALS['created']['certificates'][] = $certB;
    $codeB = (string) DB::scalar('SELECT verification_code FROM nv_certificates WHERE id = ?', [$certB]);

    p21cExpect($certB > 0 && $codeB !== '', 'certificate row is incomplete');

    return 'certificate ' . $certB;
});

p21cCheck('66% progress is blocked at a 100% threshold and issued at 50%', function () use ($studentA, $c5) {
    p21cSetPolicy(100, 60);
    $blocked = CertificateService::issueIfEligible($studentA, $c5['id']);

    p21cExpect($blocked['ok'] === false && $blocked['reason'] === 'incomplete', json_encode($blocked, JSON_UNESCAPED_UNICODE));

    p21cSetPolicy(50, 60);
    $issued = CertificateService::issueIfEligible($studentA, $c5['id']);

    p21cExpect($issued['ok'] === true && $issued['already'] === false, json_encode($issued, JSON_UNESCAPED_UNICODE));
    $GLOBALS['created']['certificates'][] = (int) $issued['id'];

    return 'blocked at 100, issued at 50';
});

p21cCheck('the assignment threshold blocks a 30% best score until it is disabled', function () use ($studentA, $c3) {
    p21cSetPolicy(60, 60);
    $blocked = CertificateService::issueIfEligible($studentA, $c3['id']);

    p21cExpect($blocked['ok'] === false && $blocked['reason'] === 'assignments', json_encode($blocked, JSON_UNESCAPED_UNICODE));

    p21cSetPolicy(60, 0);
    $issued = CertificateService::issueIfEligible($studentA, $c3['id']);

    p21cExpect($issued['ok'] === true, json_encode($issued, JSON_UNESCAPED_UNICODE));
    $GLOBALS['created']['certificates'][] = (int) $issued['id'];

    return '0 disables the requirement, 60 requires it';
});

p21cCheck('verification codes are 48 hex characters and unique per certificate', function () use ($certA, $certB) {
    $rows = DB::fetchAll(
        'SELECT id, verification_code FROM nv_certificates WHERE id IN (?, ?)',
        [$certA, $certB]
    );

    p21cExpect(count($rows) === 2, 'expected two certificates');

    $codes = [];

    foreach ($rows as $row) {
        $code = (string) $row['verification_code'];
        p21cExpect(preg_match('/^[a-f0-9]{48}$/', $code) === 1, 'code shape broke for certificate ' . $row['id']);
        p21cExpect(!isset($codes[$code]), 'two certificates share one code');
        $codes[$code] = true;
    }

    return '2 codes, 48 hex, ' . count($codes) . ' distinct';
});

p21cCheck('certificate numbers follow NV-YYYY-hex and never repeat', function () use ($certA, $certB) {
    $numbers = DB::fetchAll('SELECT certificate_number FROM nv_certificates WHERE id IN (?, ?)', [$certA, $certB]);
    $seen = [];

    foreach ($numbers as $row) {
        $number = (string) $row['certificate_number'];
        p21cExpect(
            preg_match('/^NV-\d{4}-[A-F0-9]{10}$/', $number) === 1,
            'number shape broke: ' . $number
        );
        p21cExpect(!isset($seen[$number]), 'duplicate number ' . $number);
        $seen[$number] = true;
    }

    return implode(', ', array_keys($seen));
});

p21cCheck('share links address the certificate by code, never by numeric id', function () use ($studentA, $certA, $codeA) {
    $items = CertificateService::listForStudent($studentA);
    $mine  = null;

    foreach ($items as $item) {
        if ((int) $item['id'] === $certA) {
            $mine = $item;
        }
    }

    p21cExpect($mine !== null, 'certificate missing from the student list');
    $codeA = (string) $mine['verification_code'];

    foreach (['view_url', 'print_url', 'verification_url'] as $field) {
        $url = (string) $mine[$field];
        p21cExpect($url !== '', $field . ' is empty');
        p21cExpect(strpos($url, $codeA) !== false, $field . ' does not carry the code: ' . $url);

        foreach ([$url] as $candidate) {
            $path = (string) parse_url($candidate, PHP_URL_PATH);

            foreach (array_filter(explode('/', $path)) as $segment) {
                p21cExpect(
                    $segment !== (string) $certA,
                    $field . ' exposes the sequential id ' . $certA . ' in ' . $path
                );
            }
        }
    }

    p21cExpect(
        p21cLinkSegment((string) $mine['view_url']) === $codeA,
        'view path is not /student/certificates/{code}'
    );
    p21cExpect(
        strpos((string) $mine['print_url'], '/verify/' . $codeA . '/print') !== false,
        'print link is not the public print route'
    );

    return $mine['view_url'];
});

p21cCheck('verify() returns only the public allowlist for a valid code', function () use ($certA) {
    $codeA  = (string) DB::scalar('SELECT verification_code FROM nv_certificates WHERE id = ?', [$certA]);
    $result = CertificateService::verify($codeA);

    p21cExpect($result['ok'] === true, 'valid code did not verify');

    $expected = [
        'ok', 'status', 'certificate_number', 'student_name', 'course_title', 'instructor',
        'issued_at', 'issued_label', 'academy', 'verification_url', 'print_url',
    ];
    $actual = array_keys($result);
    sort($expected);
    sort($actual);

    p21cExpect($actual === $expected, 'payload keys are ' . implode('|', $actual));

    foreach (['id', 'user_id', 'course_id', 'email', 'verification_code'] as $forbidden) {
        p21cExpect(!array_key_exists($forbidden, $result), 'payload leaks ' . $forbidden);
    }

    p21cExpect(strpos($result['verification_url'], $codeA) !== false, 'verify url is not tokenized');
    p21cExpect(strpos($result['print_url'], 'auto=1') !== false, 'print url does not auto-print');

    return $result['student_name'] . ' / ' . $result['certificate_number'];
});

p21cCheck('revoked, unknown and malformed codes fail without exposing data', function () use ($certA, $adminId) {
    $codeA = (string) DB::scalar('SELECT verification_code FROM nv_certificates WHERE id = ?', [$certA]);
    $revoked = CertificateService::adminRevoke($adminId, $certA, 'سحب تجريبي للتحقق من الروابط');

    p21cExpect(($revoked['ok'] ?? false) === true, json_encode($revoked, JSON_UNESCAPED_UNICODE));

    $afterRevoke = CertificateService::verify($codeA);
    $unknown     = CertificateService::verify(str_repeat('a1', 24));
    $malformed   = CertificateService::verify('short-code');
    $upper       = CertificateService::verify(strtoupper($codeA));

    p21cExpect($afterRevoke['ok'] === false && $afterRevoke['status'] === 'revoked', json_encode($afterRevoke));
    p21cExpect($unknown['ok'] === false && $unknown['status'] === 'invalid', json_encode($unknown));
    p21cExpect($malformed['ok'] === false && $malformed['status'] === 'invalid', json_encode($malformed));
    p21cExpect($upper['ok'] === false, 'an uppercase code was accepted');

    foreach ([$afterRevoke, $unknown, $malformed] as $failure) {
        foreach (['student_name', 'course_title', 'certificate_number', 'issued_at', 'print_url'] as $field) {
            p21cExpect(!array_key_exists($field, $failure), 'failed verification leaks ' . $field);
        }
    }

    return 'revoked/unknown/malformed all carry ok=false and no certificate fields';
});

p21cCheck('another student cannot resolve a certificate by code or by id', function () use ($studentA, $studentB, $certB, $codeB) {
    p21cExpect(CertificateService::findForStudentByCode($studentA, $codeB) === null, 'IDOR through the code path');
    p21cExpect(CertificateService::findForStudent($studentA, $certB) === null, 'IDOR through the numeric path');
    p21cExpect(CertificateService::findForStudentByCode($studentB, $codeB) !== null, 'the owner was refused their own sheet');
    p21cExpect(CertificateService::findForStudentByCode($studentB, str_repeat('0', 48)) === null, 'a zero code resolved');

    return 'both lookup paths are owner-scoped';
});

p21cCheck('revocation is single-use and needs a real reason', function () use ($adminId, $certA, $studentA) {
    $second = CertificateService::adminRevoke($adminId, $certA, 'محاولة سحب ثانية');

    p21cExpect(($second['ok'] ?? false) === false && ($second['reason'] ?? '') === 'already_revoked', json_encode($second));

    $short = CertificateService::adminRevoke($adminId, $certA, 'لا');

    p21cExpect(($short['ok'] ?? false) === false && ($short['reason'] ?? '') === 'validation', json_encode($short));
    p21cExpect(($short['errors']['reason'] ?? '') === 'required', 'no field error for a short reason');

    $foreign = CertificateService::adminRevoke($studentA, $certA, 'سبب كافٍ بطوله');

    p21cExpect(($foreign['ok'] ?? false) === false && ($foreign['reason'] ?? '') === 'forbidden', json_encode($foreign));

    return 'already_revoked / validation / forbidden';
});

p21cCheck('savePolicy rejects out-of-range values and non-managers', function () use ($adminId, $studentA, $instructorId) {
    $high  = CertificateService::savePolicy($adminId, ['progress_threshold' => 101, 'assignment_threshold' => 60]);
    $low   = CertificateService::savePolicy($adminId, ['progress_threshold' => -5, 'assignment_threshold' => 60]);
    $junk  = CertificateService::savePolicy($adminId, ['progress_threshold' => 'abc', 'assignment_threshold' => 60]);
    $blank = CertificateService::savePolicy($adminId, []);

    foreach (['high' => $high, 'low' => $low, 'junk' => $junk, 'blank' => $blank] as $label => $result) {
        p21cExpect(($result['ok'] ?? false) === false && ($result['error'] ?? '') === 'threshold', $label . ' => ' . json_encode($result));
    }

    p21cExpect($high['ok'] === false && $low['ok'] === false, 'rejected values still saved');
    p21cExpect(CertificateService::policy()['progress_threshold'] !== 101, 'an out-of-range threshold persisted');

    $studentWrite = CertificateService::savePolicy($studentA, ['progress_threshold' => 10, 'assignment_threshold' => 10]);
    $instructorWrite = CertificateService::savePolicy($instructorId, ['progress_threshold' => 10, 'assignment_threshold' => 10]);

    p21cExpect(($studentWrite['error'] ?? '') === 'forbidden', json_encode($studentWrite));
    p21cExpect(($instructorWrite['error'] ?? '') === 'forbidden', json_encode($instructorWrite));
    p21cExpect(CertificateService::policy()['progress_threshold'] === 60, 'a non-manager changed the policy');

    return 'threshold + forbidden, policy untouched';
});

p21cCheck('a manual exception waives the thresholds and issues a working link', function () use ($adminId, $studentA, $c4) {
    $before = CertificateService::issueIfEligible($studentA, $c4['id']);

    p21cExpect(($before['ok'] ?? false) === false && ($before['reason'] ?? '') === 'incomplete', json_encode($before));

    $granted = CertificateService::grantManualException($adminId, $studentA, $c4['id'], 'اعتراض إداري لاختبار الشهادة');

    p21cExpect(($granted['ok'] ?? false) === true, json_encode($granted, JSON_UNESCAPED_UNICODE));
    $certificateId = (int) ($granted['id'] ?? 0);
    p21cExpect($certificateId > 0, 'exception returned no certificate id');
    $GLOBALS['created']['certificates'][] = $certificateId;

    $code = (string) DB::scalar('SELECT verification_code FROM nv_certificates WHERE id = ?', [$certificateId]);
    p21cExpect(preg_match('/^[a-f0-9]{48}$/', $code) === 1, 'exception certificate has no random code');

    $verified = CertificateService::verify($code);

    p21cExpect($verified['ok'] === true && $verified['student_name'] === 'طالب شهادة أ', json_encode($verified, JSON_UNESCAPED_UNICODE));

    $audit = DB::scalar(
        'SELECT COUNT(*) FROM nv_activity_log WHERE target_type = ? AND target_id = ?',
        ['certificate', $certificateId]
    );

    p21cExpect((int) $audit > 0, 'the exception was not audited');

    return 'exception issued certificate ' . $certificateId;
});

p21cCheck('a revoked certificate is never reissued and its sheet stays closed', function () use ($studentA, $certA) {
    $courseId = (int) DB::scalar('SELECT course_id FROM nv_certificates WHERE id = ?', [$certA]);
    $codeA    = (string) DB::scalar('SELECT verification_code FROM nv_certificates WHERE id = ?', [$certA]);
    $again    = CertificateService::issueIfEligible($studentA, $courseId);

    p21cExpect(($again['ok'] ?? false) === true && ($again['already'] ?? false) === true, json_encode($again));
    p21cExpect((int) $again['id'] === $certA, 'a replacement row was created for a revoked certificate');

    $row = CertificateService::findForStudent($studentA, $certA);

    p21cExpect($row !== null && $row['status'] === CertificateService::STATUS_REVOKED, json_encode($row, JSON_UNESCAPED_UNICODE));
    p21cExpect(CertificateService::verify($codeA)['ok'] === false, 'a revoked code verifies');

    return 'already + status revoked';
});

p21cCheck('the database keeps codes and numbers unique', function () {
    $indexes = DB::fetchAll(
        'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "nv_certificates"'
    );

    $unique = [];

    foreach ($indexes as $index) {
        if ((int) $index['NON_UNIQUE'] === 0) {
            $unique[$index['INDEX_NAME']][] = $index['COLUMN_NAME'];
        }
    }

    $hasCode = false;
    $hasNumber = false;

    foreach ($unique as $columns) {
        $hasCode   = $hasCode || in_array('verification_code', $columns, true);
        $hasNumber = $hasNumber || in_array('certificate_number', $columns, true);
    }

    p21cExpect($hasCode, 'verification_code has no unique index');
    p21cExpect($hasNumber, 'certificate_number has no unique index');

    return 'unique: verification_code, certificate_number';
});

// -------------------------------------------------------------------- cleanup

try {
    if ($GLOBALS['created']['certificates'] !== []) {
        $placeholders = implode(',', array_fill(0, count($GLOBALS['created']['certificates']), '?'));
        DB::execute(
            'DELETE FROM nv_activity_log WHERE target_type = "certificate" AND target_id IN (' . $placeholders . ')',
            $GLOBALS['created']['certificates']
        );
    }

    if ($GLOBALS['created']['exceptions'] !== []) {
        $placeholders = implode(',', array_fill(0, count($GLOBALS['created']['exceptions']), '?'));
        DB::execute('DELETE FROM nv_certificate_exceptions WHERE id IN (' . $placeholders . ')');
    }

    if ($GLOBALS['created']['users'] !== []) {
        $placeholders = implode(',', array_fill(0, count($GLOBALS['created']['users']), '?'));
        DB::execute('DELETE FROM nv_certificate_exceptions WHERE user_id IN (' . $placeholders . ') OR granted_by IN (' . $placeholders . ')', array_merge($GLOBALS['created']['users'], $GLOBALS['created']['users']));
        DB::execute('DELETE FROM nv_certificates WHERE user_id IN (' . $placeholders . ') OR revoked_by IN (' . $placeholders . ')', array_merge($GLOBALS['created']['users'], $GLOBALS['created']['users']));
        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $placeholders . ')', $GLOBALS['created']['users']);
    }

    if ($GLOBALS['created']['assignments'] !== []) {
        $placeholders = implode(',', array_fill(0, count($GLOBALS['created']['assignments']), '?'));
        DB::execute('DELETE FROM nv_assignment_submissions WHERE assignment_id IN (' . $placeholders . ')', $GLOBALS['created']['assignments']);
        DB::execute('DELETE FROM nv_assignments WHERE id IN (' . $placeholders . ')', $GLOBALS['created']['assignments']);
    }

    if ($GLOBALS['created']['courses'] !== []) {
        $placeholders = implode(',', array_fill(0, count($GLOBALS['created']['courses']), '?'));
        DB::execute('DELETE FROM nv_lesson_progress WHERE course_id IN (' . $placeholders . ')', $GLOBALS['created']['courses']);
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $placeholders . ')', $GLOBALS['created']['courses']);
        DB::execute('DELETE FROM nv_course_lessons WHERE course_id IN (' . $placeholders . ')', $GLOBALS['created']['courses']);
        DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . $placeholders . ')', $GLOBALS['created']['courses']);
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $GLOBALS['created']['courses']);
    }

    if ($GLOBALS['created']['users'] !== []) {
        $placeholders = implode(',', array_fill(0, count($GLOBALS['created']['users']), '?'));
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $placeholders . ')', $GLOBALS['created']['users']);
    }

    foreach ($policyKeys as $key) {
        $original = $policyBackup[$key] ?? null;

        if ($original === null) {
            DB::execute('DELETE FROM nv_settings WHERE setting_key = ?', [$key]);
            continue;
        }

        DB::execute('UPDATE nv_settings SET setting_value = ? WHERE setting_key = ?', [$original, $key]);
    }

    Settings::flush();
} catch (Throwable $exception) {
    fwrite(STDERR, 'certificate cleanup: ' . $exception->getMessage() . "\n");
}

// --------------------------------------------------------------------- report

$passed = 0;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo 'PASS  ' . $result['name'];
    } else {
        echo 'FAIL  ' . $result['name'];
    }

    if ($result['detail'] !== '') {
        echo '  [' . $result['detail'] . ']';
    }

    echo "\n";
}

echo "\n" . $passed . '/' . count($results) . " checks passed\n";

exit($passed === count($results) ? 0 : 1);
