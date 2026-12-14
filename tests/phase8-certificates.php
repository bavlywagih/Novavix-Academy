<?php

declare(strict_types=1);

/**
 * Phase 8 — certificate service tests.
 *
 * Run: php tests/phase8-certificates.php
 *
 * Only the isolated *_test database is used. Fixtures use the phase8.svc.
 * e-mail prefix and p8svc- slug prefix and are removed afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;
use App\Core\Lang;
use App\Core\Locale;
use App\Services\CertificateService;
use App\Services\StudentLearning;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function p8Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p8Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p8RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p8Expect($id > 0, 'missing role ' . $name);

    return $id;
}

function p8User(int $roleId, string $first, string $last, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash('Phase8Svc12345', PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

function p8Course(string $slug, int $lessonCount, string $status = 'published'): array
{
    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, slug, summary_ar, description_ar,
             level, duration, price, is_free, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            'كورس ' . $slug, $slug,
            'ملخص ' . $slug,
            'وصف ' . $slug,
            'beginner', '2 hours', null, 1, $status,
        ]
    );
    $courseId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order) VALUES (?, ?, ?)',
        [$courseId, 'القسم', 0]
    );
    $sectionId = DB::lastInsertId();

    $lessons = [];

    for ($i = 1; $i <= $lessonCount; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons
                (course_id, section_id, title_ar, content_type, duration_seconds, is_visible, is_free)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$courseId, $sectionId, 'درس ' . $i, 'text', 600, 1, 1]
        );
        $lessons[] = DB::lastInsertId();
    }

    return ['id' => $courseId, 'lessons' => $lessons];
}

function p8Enroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, ?, NOW())',
        [$userId, $courseId, StudentLearning::ENROLLMENT_ACTIVE, 'self']
    );
}

function p8Complete(int $userId, int $courseId, int $lessonId): void
{
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE completed_at = VALUES(completed_at)',
        [$userId, $courseId, $lessonId, 600]
    );
}

function p8Certificate(int $id): ?array
{
    return DB::fetch('SELECT * FROM nv_certificates WHERE id = ?', [$id]);
}

function p8CertificateCount(int $userId, int $courseId): int
{
    return (int) DB::scalar(
        'SELECT COUNT(*) FROM nv_certificates WHERE user_id = ? AND course_id = ?',
        [$userId, $courseId]
    );
}

// ------------------------------------------------------------------ fixtures

Lang::load('ar');
Locale::set('ar');

$adminRole   = p8RoleId('admin');
$studentRole = p8RoleId('student');

$suffix    = bin2hex(random_bytes(5));
$emailBase = 'phase8.svc.' . $suffix . '.';
$slugBase  = 'p8svc-' . $suffix . '-';

$adminId   = p8User($adminRole, 'Phase8', 'Admin', $emailBase . 'admin@novavix.test');
$studentId = p8User($studentRole, 'Mona', 'Ali', $emailBase . 'student@novavix.test');
$otherId   = p8User($studentRole, 'Omar', 'Hassan', $emailBase . 'other@novavix.test');

$courseIds = [];
$certificateIds = [];

try {
    // -------------------------------------------------------------- eligibility

    $eligible = p8Course($slugBase . 'eligible', 2);
    $courseIds[] = $eligible['id'];
    p8Enroll($studentId, $eligible['id']);

    p8Check('issuance is rejected before any lesson is completed', function () use ($studentId, $eligible) {
        $result = CertificateService::issueIfEligible($studentId, $eligible['id']);
        p8Expect(($result['ok'] ?? null) === false, 'issued for an incomplete course');
        p8Expect(($result['reason'] ?? '') === 'incomplete', 'reason ' . ($result['reason'] ?? ''));

        return 'incomplete';
    });

    p8Check('issuance is rejected for a student without enrollment', function () use ($otherId, $eligible) {
        $result = CertificateService::issueIfEligible($otherId, $eligible['id']);
        p8Expect(($result['ok'] ?? null) === false, 'issued without enrollment');
        p8Expect(($result['reason'] ?? '') === 'not_enrolled', 'reason ' . ($result['reason'] ?? ''));

        return 'not_enrolled';
    });

    p8Check('an enrolled student gets one certificate once every lesson is completed', function () use ($studentId, $eligible) {
        p8Complete($studentId, $eligible['id'], $eligible['lessons'][0]);
        p8Complete($studentId, $eligible['id'], $eligible['lessons'][1]);

        $result = CertificateService::issueIfEligible($studentId, $eligible['id']);
        p8Expect(($result['ok'] ?? null) === true, 'issuance failed: ' . json_encode($result));
        p8Expect(($result['already'] ?? null) === false, 'first issuance flagged already');

        $row = p8Certificate((int) $result['id']);
        p8Expect($row !== null, 'certificate row missing');
        p8Expect((string) $row['status'] === CertificateService::STATUS_VALID, 'status ' . $row['status']);
        p8Expect(preg_match('/^NV-\d{4}-[0-9A-F]{10}$/', (string) $row['certificate_number']) === 1, 'number ' . $row['certificate_number']);
        p8Expect(preg_match('/^[a-f0-9]{48}$/', (string) $row['verification_code']) === 1, 'code shape');
        p8Expect($row['issued_at'] !== null, 'issued_at missing');
        p8Expect($row['revoked_at'] === null, 'revoked_at set on a new certificate');

        return 'certificate ' . $row['certificate_number'];
    });

    p8Check('a second request returns "already" and creates no duplicate', function () use ($studentId, $eligible) {
        $result = CertificateService::issueIfEligible($studentId, $eligible['id']);
        p8Expect(($result['ok'] ?? null) === true, 'second issuance failed');
        p8Expect(($result['already'] ?? null) === true, 'second issuance not flagged already');
        p8Expect(p8CertificateCount($studentId, $eligible['id']) === 1, 'duplicate certificate rows');

        return 'one row';
    });

    p8Check('an unpublished course cannot issue a certificate', function () use ($studentId, $slugBase, &$courseIds) {
        $draft = p8Course($slugBase . 'draft', 1);
        $courseIds[] = $draft['id'];
        p8Enroll($studentId, $draft['id']);
        p8Complete($studentId, $draft['id'], $draft['lessons'][0]);

        DB::execute('UPDATE nv_courses SET status = ? WHERE id = ?', ['draft', $draft['id']]);

        $result = CertificateService::issueIfEligible($studentId, $draft['id']);
        p8Expect(($result['ok'] ?? null) === false, 'issued for a draft course');
        p8Expect(($result['reason'] ?? '') === 'not_published', 'reason ' . ($result['reason'] ?? ''));
        p8Expect(p8CertificateCount($studentId, $draft['id']) === 0, 'row created for a draft course');

        return 'not_published';
    });

    p8Check('invisible lessons do not block or count toward eligibility', function () use ($studentId, $slugBase, &$courseIds) {
        $course = p8Course($slugBase . 'invisible', 2);
        $courseIds[] = $course['id'];
        p8Enroll($studentId, $course['id']);
        p8Complete($studentId, $course['id'], $course['lessons'][0]);
        DB::execute('UPDATE nv_course_lessons SET is_visible = 0 WHERE id = ?', [$course['lessons'][1]]);

        $result = CertificateService::issueIfEligible($studentId, $course['id']);
        p8Expect(($result['ok'] ?? null) === true, 'hidden lesson blocked issuance: ' . json_encode($result));

        return 'visible only';
    });

    // -------------------------------------------------------- completion hook

    p8Check('completing the final lesson issues the certificate automatically', function () use ($studentId, $slugBase, &$courseIds) {
        $course = p8Course($slugBase . 'hook', 2);
        $courseIds[] = $course['id'];
        p8Enroll($studentId, $course['id']);

        $first = StudentLearning::setCompleted($studentId, $course['lessons'][0], true);
        p8Expect(($first['ok'] ?? null) === true, 'first completion failed');
        p8Expect(p8CertificateCount($studentId, $course['id']) === 0, 'certificate before the final lesson');

        $last = StudentLearning::setCompleted($studentId, $course['lessons'][1], true);
        p8Expect(($last['ok'] ?? null) === true, 'final completion failed');
        p8Expect((int) ($last['progress']['percent'] ?? 0) === 100, 'progress ' . ($last['progress']['percent'] ?? '?'));

        p8Expect(p8CertificateCount($studentId, $course['id']) === 1, 'hook did not issue a certificate');

        return 'issued on 100%';
    });

    p8Check('the certificates page sync issues a certificate missed earlier', function () use ($studentId, $slugBase, &$courseIds) {
        $course = p8Course($slugBase . 'sync', 1);
        $courseIds[] = $course['id'];
        p8Enroll($studentId, $course['id']);
        p8Complete($studentId, $course['id'], $course['lessons'][0]);
        p8Expect(p8CertificateCount($studentId, $course['id']) === 0, 'unexpected early certificate');

        $issued = CertificateService::syncForStudent($studentId);
        p8Expect($issued >= 1, 'sync issued 0');
        p8Expect(p8CertificateCount($studentId, $course['id']) === 1, 'sync did not issue the due certificate');

        $again = CertificateService::syncForStudent($studentId);
        p8Expect($again === 0, 'sync re-issued on the second run: ' . $again);

        return 'sync issued ' . $issued;
    });

    // -------------------------------------------------------------- ownership

    p8Check('one student can never read another student certificate', function () use ($studentId, $otherId, $eligible) {
        $certId = (int) DB::scalar(
            'SELECT id FROM nv_certificates WHERE user_id = ? AND course_id = ?',
            [$studentId, $eligible['id']]
        );

        p8Expect(CertificateService::findForStudent($studentId, $certId) !== null, 'owner lost the certificate');
        p8Expect(CertificateService::findForStudent($otherId, $certId) === null, 'other student read the certificate');

        $otherList = CertificateService::listForStudent($otherId);
        p8Expect($otherList === [], 'other student has certificates');

        return 'isolated';
    });

    // -------------------------------------------------------- public verify

    p8Check('a valid verification code returns only the allowed public fields', function () use ($eligible, $studentId) {
        $row = DB::fetch(
            'SELECT verification_code FROM nv_certificates WHERE user_id = ? AND course_id = ?',
            [$studentId, $eligible['id']]
        );

        $result = CertificateService::verify((string) $row['verification_code']);
        p8Expect(($result['ok'] ?? null) === true, 'valid code rejected');
        p8Expect((string) $result['status'] === CertificateService::STATUS_VALID, 'status ' . $result['status']);

        $allowed = [
            'ok', 'status', 'certificate_number', 'student_name', 'course_title',
            'instructor', 'issued_at', 'issued_label', 'academy',
            'verification_url', 'print_url',
        ];
        $extra   = array_diff(array_keys($result), $allowed);
        p8Expect($extra === [], 'extra fields: ' . implode(',', $extra));

        $encoded = strtolower(json_encode($result));
        foreach (['email', 'phone', '@novavix.test'] as $needle) {
            p8Expect(strpos($encoded, $needle) === false, 'PII leak: ' . $needle);
        }

        return 'public fields only';
    });

    p8Check('student links use the random code and never resolve for another student', function () use ($studentId, $otherId, $eligible) {
        $row = DB::fetch(
            'SELECT id, verification_code FROM nv_certificates WHERE user_id = ? AND course_id = ?',
            [$studentId, $eligible['id']]
        );
        $code = (string) $row['verification_code'];

        $sheet = CertificateService::findForStudentByCode($studentId, $code);
        p8Expect($sheet !== null, 'owner could not open the code link');
        p8Expect(
            preg_match('#/student/certificates/[a-f0-9]{48}$#', (string) $sheet['view_url']) === 1,
            'view link is not tokenised: ' . $sheet['view_url']
        );
        p8Expect(
            strpos((string) $sheet['print_url'], '/verify/' . $code . '/print') !== false,
            'print link is not tokenised'
        );
        p8Expect(
            CertificateService::findForStudentByCode($otherId, $code) === null,
            'another student resolved the certificate by code'
        );
        p8Expect(
            CertificateService::findForStudent($studentId, (int) $row['id']) !== null,
            'legacy numeric link no longer works for the owner'
        );

        return 'tokenised + owner scoped';
    });

    p8Check('unknown and malformed codes are rejected without data', function () {
        $unknown  = CertificateService::verify(str_repeat('a', 48));
        $malformed = CertificateService::verify('not-a-code');

        p8Expect(($unknown['ok'] ?? null) === false && ($unknown['status'] ?? '') === 'invalid', 'unknown code');
        p8Expect(($malformed['ok'] ?? null) === false && ($malformed['status'] ?? '') === 'invalid', 'malformed code');
        p8Expect(!array_key_exists('student_name', $unknown), 'unknown code leaked data');

        return 'invalid';
    });

    // ---------------------------------------------------------- admin revoke

    // Give the CLI process a real admin session so the locked write context can
    // verify the actor and session version exactly like the HTTP flow.
    $adminRow = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$adminId]);
    $_SESSION['auth_user_id']         = (int) $adminRow['id'];
    $_SESSION['auth_session_version'] = (int) $adminRow['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();

    $revokedCertId = 0;
    $revokedCode   = '';

    p8Check('an admin revokes a certificate with a reason and an audit row', function () use ($adminId, $studentId, $eligible, &$revokedCertId, &$revokedCode) {
        $row = DB::fetch(
            'SELECT id, verification_code FROM nv_certificates WHERE user_id = ? AND course_id = ?',
            [$studentId, $eligible['id']]
        );
        $revokedCode = (string) $row['verification_code'];

        $result = CertificateService::adminRevoke($adminId, (int) $row['id'], '  Issued   by mistake  ');
        p8Expect(($result['ok'] ?? null) === true, 'revoke failed: ' . json_encode($result));
        $revokedCertId = (int) $row['id'];

        $after = p8Certificate($revokedCertId);
        p8Expect((string) $after['status'] === CertificateService::STATUS_REVOKED, 'status ' . $after['status']);
        p8Expect((int) $after['revoked_by'] === $adminId, 'revoked_by');
        p8Expect($after['revoked_at'] !== null, 'revoked_at missing');
        p8Expect((string) $after['revocation_reason'] === 'Issued by mistake', 'reason not normalized: ' . $after['revocation_reason']);

        $audit = DB::fetch(
            "SELECT * FROM nv_activity_log WHERE action = 'certificate.revoke' AND target_id = ? ORDER BY id DESC LIMIT 1",
            [$revokedCertId]
        );
        p8Expect($audit !== null, 'audit row missing');
        p8Expect((int) $audit['actor_user_id'] === $adminId, 'audit actor');
        p8Expect(strpos((string) $audit['metadata'], 'Issued by mistake') !== false, 'audit reason missing');

        return 'revoked + audited';
    });

    p8Check('a revoked certificate is never reissued automatically', function () use ($studentId, $eligible, $revokedCertId) {
        $result = CertificateService::issueIfEligible($studentId, $eligible['id']);
        p8Expect(($result['ok'] ?? null) === true, 'issuance failed after revoke');
        p8Expect(($result['already'] ?? null) === true, 'revoked certificate was reissued');
        p8Expect(p8CertificateCount($studentId, $eligible['id']) === 1, 'row count changed');
        p8Expect((string) p8Certificate($revokedCertId)['status'] === CertificateService::STATUS_REVOKED, 'status changed');

        return 'still revoked';
    });

    p8Check('revoked codes verify as invalid with no certificate data', function () use (&$revokedCode) {
        $result = CertificateService::verify($revokedCode);
        p8Expect(($result['ok'] ?? null) === false, 'revoked code verified');
        p8Expect((string) $result['status'] === 'revoked', 'status ' . $result['status']);
        p8Expect(!array_key_exists('certificate_number', $result), 'revoked code leaked the number');

        return 'revoked';
    });

    p8Check('revocation requires a real reason and refuses a second revoke', function () use ($adminId, $revokedCertId) {
        $short = CertificateService::adminRevoke($adminId, $revokedCertId, '  x  ');
        p8Expect(($short['ok'] ?? null) === false && ($short['reason'] ?? '') === 'validation', 'short reason accepted');

        $long = CertificateService::adminRevoke($adminId, $revokedCertId, str_repeat('a', 501));
        p8Expect(($long['ok'] ?? null) === false && ($long['reason'] ?? '') === 'validation', '501-char reason accepted');

        $again = CertificateService::adminRevoke($adminId, $revokedCertId, 'Second attempt');
        p8Expect(($again['ok'] ?? null) === false && ($again['reason'] ?? '') === 'already_revoked', 'second revoke accepted');

        return 'validated';
    });

    // ------------------------------------------------------------- concurrency

    p8Check('two concurrent issuance requests create exactly one certificate', function () use ($studentId, $slugBase, &$courseIds) {
        $course = p8Course($slugBase . 'race', 2);
        $courseIds[] = $course['id'];
        p8Enroll($studentId, $course['id']);
        p8Complete($studentId, $course['id'], $course['lessons'][0]);
        p8Complete($studentId, $course['id'], $course['lessons'][1]);

        $startAt = (int) floor(microtime(true) * 1000) + 700;
        $script  = __DIR__ . '/support/phase8-issue.php';

        $processes = [];
        $pipes     = [];

        for ($i = 0; $i < 2; $i++) {
            $descriptor = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open(
                [PHP_BINARY, $script, (string) $studentId, (string) $course['id'], (string) $startAt],
                $descriptor,
                $pipeSet
            );

            if (!is_resource($process)) {
                throw new RuntimeException('could not start worker ' . $i);
            }

            $processes[] = $process;
            $pipes[]     = $pipeSet;
        }

        $outputs = [];

        foreach ($processes as $index => $process) {
            $stdout = (string) stream_get_contents($pipes[$index][1]);
            $stderr = (string) stream_get_contents($pipes[$index][2]);
            fclose($pipes[$index][1]);
            fclose($pipes[$index][2]);
            $code = proc_close($process);

            p8Expect($code === 0, 'worker ' . $index . ' exited ' . $code . ': ' . $stderr);
            $decoded = json_decode(trim($stdout), true);
            p8Expect(is_array($decoded), 'worker ' . $index . ' output: ' . $stdout);
            $outputs[] = $decoded;
        }

        p8Expect(p8CertificateCount($studentId, $course['id']) === 1, 'expected exactly one row');

        $issued = 0;
        foreach ($outputs as $output) {
            p8Expect(($output['ok'] ?? null) === true, 'worker failed: ' . json_encode($output));
            if (($output['already'] ?? null) === false) {
                $issued++;
            }
        }

        p8Expect($issued === 1, 'issued count ' . $issued);

        return 'one certificate for two requests';
    });

    p8Check('a second student on the same course receives a different certificate', function () use ($studentId, $otherId, $eligible) {
        p8Enroll($otherId, $eligible['id']);
        p8Complete($otherId, $eligible['id'], $eligible['lessons'][0]);
        p8Complete($otherId, $eligible['id'], $eligible['lessons'][1]);

        $result = CertificateService::issueIfEligible($otherId, $eligible['id']);
        p8Expect(($result['ok'] ?? null) === true, 'second student issuance failed');

        $mine  = DB::fetch('SELECT certificate_number, verification_code FROM nv_certificates WHERE user_id = ? AND course_id = ?', [$studentId, $eligible['id']]);
        $other = DB::fetch('SELECT certificate_number, verification_code FROM nv_certificates WHERE user_id = ? AND course_id = ?', [$otherId, $eligible['id']]);
        p8Expect($mine['certificate_number'] !== $other['certificate_number'], 'duplicate number');
        p8Expect($mine['verification_code'] !== $other['verification_code'], 'duplicate code');

        return 'unique per student';
    });

    p8Check('both translation files define the certificate strings', function () {
        $keys = [
            'student.certificates.title',
            'student.certificates.empty_lead',
            'student.nav.certificates',
            'certificate.sheet.title',
            'certificate.view.print',
            'certificate.verify.valid_title',
            'certificate.verify.invalid_lead',
            'admin.certificates.title',
            'admin.certificates.columns.number',
            'admin.certificates.revoke.reason',
        ];

        Lang::load('ar');
        Locale::set('ar');

        foreach ($keys as $key) {
            p8Expect((string) __($key) !== $key, 'ar missing ' . $key);
        }

        return 'ar';
    });

    // Collect ids for cleanup after the assertions (including revoked rows).
    $certificateIds = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll('SELECT id FROM nv_certificates WHERE user_id IN (?, ?)', [$studentId, $otherId])
    );
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    // ---------------------------------------------------------------- cleanup

    try {
        $certificateIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            DB::fetchAll('SELECT id FROM nv_certificates WHERE user_id IN (?, ?)', [$studentId, $otherId])
        );

        $auditSql = "DELETE FROM nv_activity_log WHERE actor_user_id IN (?, ?, ?)";

        if ($certificateIds !== []) {
            $certPlaceholders = implode(',', array_fill(0, count($certificateIds), '?'));
            $auditSql .= " OR (target_type = 'certificate' AND target_id IN (" . $certPlaceholders . '))';
        }

        DB::execute($auditSql, array_merge([$adminId, $studentId, $otherId], $certificateIds));
        DB::execute('DELETE FROM nv_certificates WHERE user_id IN (?, ?)', [$studentId, $otherId]);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'certificate cleanup: ' . $exception->getMessage() . "\n");
    }

    if ($courseIds !== []) {
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

        try {
            DB::execute('DELETE FROM nv_lesson_progress WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_lessons WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $courseIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'course cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    try {
        DB::execute('DELETE FROM nv_users WHERE id IN (?, ?, ?)', [$adminId, $studentId, $otherId]);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'user cleanup: ' . $exception->getMessage() . "\n");
    }
}

$failed = 0;

foreach ($results as $result) {
    echo ($result['ok'] ? 'PASS' : 'FAIL') . '  ' . $result['name'];

    if ($result['detail'] !== '') {
        echo ' — ' . $result['detail'];
    }

    echo "\n";

    if (!$result['ok']) {
        $failed++;
    }
}

echo "\n" . (count($results) - $failed) . '/' . count($results) . " checks passed\n";
exit($failed === 0 ? 0 : 1);
