<?php

declare(strict_types=1);

/**
 * Phase 8 — HTTP tests for student certificates, the printable sheet,
 * public verification and admin certificate management.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase8.php
 *
 * Only the isolated *_test database is served. Fixtures use the
 * phase8.http. e-mail prefix and p8http- slug prefix and are removed
 * afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Services\CertificateService;
use App\Services\StudentLearning;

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
$slugBase  = 'p8http-' . $suffix . '-';
$emailBase = 'phase8.http.' . $suffix . '.';
$password  = 'Phase8Http12345';

function h8Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function h8Expect(bool $condition, string $message): void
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
function h8Http(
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

function h8Header(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function h8Json(array $response, string $label): array
{
    $type = h8Header($response, 'content-type');
    h8Expect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    h8Expect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function h8Private(array $response, string $label): void
{
    $cache = strtolower(h8Header($response, 'cache-control'));
    h8Expect(str_contains($cache, 'no-store') && str_contains($cache, 'private'), $label . ' cache: ' . $cache);

    $robots = strtolower(h8Header($response, 'x-robots-tag'));
    h8Expect(str_contains($robots, 'noindex'), $label . ' robots: ' . $robots);
}

function h8PublicNoStore(array $response, string $label): void
{
    $cache = strtolower(h8Header($response, 'cache-control'));
    h8Expect(str_contains($cache, 'no-store'), $label . ' cache: ' . $cache);

    $robots = strtolower(h8Header($response, 'x-robots-tag'));
    h8Expect(str_contains($robots, 'noindex'), $label . ' robots: ' . $robots);
}

function h8VisibleText(string $body): string
{
    $text = preg_replace('/<!--.*?-->/s', ' ', $body) ?? $body;
    $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $text) ?? $text;
    $text = preg_replace('/<[^>]+>/', ' ', $text) ?? $text;

    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

function h8NoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'password_hash', 'session_version', 'verification_code'] as $needle) {
        h8Expect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function h8Token(string $body, string $label = 'page'): string
{
    if (preg_match('/name="_token" value="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    if (preg_match('/data-csrf="([a-f0-9]{64})"/', $body, $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException($label . ' CSRF token not found');
}

function h8Login(string $base, string $jar, string $email, string $password, string $expected): void
{
    @unlink($jar);

    $form = h8Http($base, $jar, 'GET', '/ar/login');
    h8Expect($form['status'] === 200, 'login page ' . $form['status']);

    $login = h8Http($base, $jar, 'POST', '/ar/login', [
        '_token'   => h8Token($form['body'], 'login'),
        'email'    => $email,
        'password' => $password,
    ]);

    h8Expect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
    h8Expect(
        str_contains(h8Header($login, 'location'), $expected),
        'login did not land on ' . $expected . ': ' . h8Header($login, 'location')
    );
}

function h8Jar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase8-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function h8User(string $role, string $first, string $last, string $email, string $password): int
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    h8Expect($roleId > 0, 'missing role ' . $role);

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash($password, PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

/**
 * @return array{id: int, lesson: int}
 */
function h8Course(string $slug): array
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
            'beginner', '2 hours', null, 1, 'published',
        ]
    );
    $courseId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by) VALUES (?, ?, ?, NULL, NULL)',
        [$courseId, 'القسم', 0]
    );
    $sectionId = DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, content_type, duration_seconds, is_visible, is_free, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NULL)',
        [$courseId, $sectionId, 'الدرس', 'text', 600, 1, 1]
    );

    return ['id' => $courseId, 'lesson' => DB::lastInsertId()];
}

function h8Enroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, ?, NOW())',
        [$userId, $courseId, StudentLearning::ENROLLMENT_ACTIVE, 'self']
    );
}

function h8Complete(int $userId, int $courseId, int $lessonId): void
{
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE completed_at = VALUES(completed_at)',
        [$userId, $courseId, $lessonId, 600]
    );
}

// ------------------------------------------------------------------ fixtures

$courseIds      = [];
$certificateIds = [];
$accountIds     = [];

$studentId = $otherId = $adminId = 0;

try {
    $studentId = h8User('student', 'Mona', 'Ali', $emailBase . 'student@novavix.test', $password);
    $otherId   = h8User('student', 'Omar', 'Hassan', $emailBase . 'other@novavix.test', $password);
    $adminId   = h8User('admin', 'Phase8', 'Admin', $emailBase . 'admin@novavix.test', $password);
    $accountIds = [$studentId, $otherId, $adminId];

    $courseA = h8Course($slugBase . 'alpha');
    $courseB = h8Course($slugBase . 'beta');
    $courseC = h8Course($slugBase . 'gamma');
    $courseIds = [$courseA['id'], $courseB['id'], $courseC['id']];

    h8Enroll($studentId, $courseA['id']);
    h8Complete($studentId, $courseA['id'], $courseA['lesson']);
    $issuedA = CertificateService::issueIfEligible($studentId, $courseA['id']);
    h8Expect(($issuedA['ok'] ?? null) === true, 'fixture certificate A failed: ' . json_encode($issuedA));

    h8Enroll($studentId, $courseB['id']);
    h8Complete($studentId, $courseB['id'], $courseB['lesson']);
    $issuedB = CertificateService::issueIfEligible($studentId, $courseB['id']);
    h8Expect(($issuedB['ok'] ?? null) === true, 'fixture certificate B failed');

    h8Enroll($otherId, $courseC['id']);
    h8Complete($otherId, $courseC['id'], $courseC['lesson']);
    $issuedC = CertificateService::issueIfEligible($otherId, $courseC['id']);
    h8Expect(($issuedC['ok'] ?? null) === true, 'fixture certificate C failed');

    $certA = DB::fetch('SELECT * FROM nv_certificates WHERE id = ?', [(int) $issuedA['id']]);
    $certB = DB::fetch('SELECT * FROM nv_certificates WHERE id = ?', [(int) $issuedB['id']]);
    $certC = DB::fetch('SELECT * FROM nv_certificates WHERE id = ?', [(int) $issuedC['id']]);
    h8Expect($certA !== null && $certB !== null && $certC !== null, 'fixture rows missing');

    $certificateIds = [(int) $certA['id'], (int) $certB['id'], (int) $certC['id']];

    $guestJar   = h8Jar('guest');
    $studentJar = h8Jar('student');
    $otherJar   = h8Jar('other');
    $adminJar   = h8Jar('admin');

    // ------------------------------------------------------ student pages

    h8Login($base, $studentJar, $emailBase . 'student@novavix.test', $password, '/ar/student');

    h8Check('the student certificates page lists only the student own certificates', function () use ($base, $studentJar, $certA, $certB, $certC) {
        $response = h8Http($base, $studentJar, 'GET', '/ar/student/certificates');
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8Private($response, 'student certificates');
        h8NoLeak($response['body'], 'student certificates');

        h8Expect(str_contains($response['body'], (string) $certA['certificate_number']), 'certificate A missing');
        h8Expect(str_contains($response['body'], (string) $certB['certificate_number']), 'certificate B missing');
        h8Expect(!str_contains($response['body'], (string) $certC['certificate_number']), 'other student certificate leaked');
        h8Expect(str_contains($response['body'], 'student/certificates/' . (string) $certA['verification_code']), 'view link missing');
        h8Expect(str_contains($response['body'], '/verify/' . (string) $certA['verification_code'] . '/print?auto=1'), 'print link missing');
        h8Expect(str_contains($response['body'], '/student/certificates'), 'student tab missing');

        return 'own rows only';
    });

    h8Check('the certificates page is localised in Arabic with RTL', function () use ($base, $studentJar) {
        $response = h8Http($base, $studentJar, 'GET', '/ar/student/certificates');
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8Expect(str_contains($response['body'], 'dir="rtl"'), 'rtl missing');
        h8Expect(str_contains($response['body'], 'شهاداتي'), 'Arabic title missing');
        h8NoLeak($response['body'], 'ar student certificates');

        return 'ar + rtl';
    });

    h8Check('a student can open the printable certificate sheet', function () use ($base, $studentJar, $certA, $certB, $slugBase) {
        $response = h8Http($base, $studentJar, 'GET', '/ar/student/certificates/' . (int) $certA['id']);
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8Private($response, 'certificate sheet');
        h8NoLeak($response['body'], 'certificate sheet');

        h8Expect(str_contains($response['body'], 'شهادة إتمام'), 'title missing');
        h8Expect(str_contains($response['body'], 'Mona Ali'), 'student name missing');
        h8Expect(str_contains($response['body'], (string) $certA['certificate_number']), 'number missing');
        h8Expect(str_contains($response['body'], 'كورس ' . $slugBase . 'alpha'), 'course title missing');
        h8Expect(str_contains($response['body'], '/verify/' . (string) $certA['verification_code']), 'verification link missing');
        h8Expect(str_contains($response['body'], 'assets/css/certificate.css'), 'certificate stylesheet missing');
        h8Expect(str_contains($response['body'], 'data-certificate-print'), 'print button missing');
        h8Expect(!str_contains($response['body'], (string) $certB['certificate_number']), 'second certificate leaked');

        return 'sheet ok';
    });

    h8Check('the print URL auto-opens the print dialog', function () use ($base, $studentJar, $certA) {
        $response = h8Http($base, $studentJar, 'GET', '/ar/student/certificates/' . (int) $certA['id'] . '?print=1');
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8Expect(str_contains($response['body'], 'data-auto-print="1"'), 'auto-print flag missing');
        h8Expect(str_contains($response['body'], 'assets/js/certificates.js'), 'print script missing');

        return 'auto-print';
    });

    h8Check('another student cannot open someone else certificate', function () use ($base, $otherJar, $certA, $emailBase, $password) {
        h8Login($base, $otherJar, $emailBase . 'other@novavix.test', $password, '/ar/student');

        $response = h8Http($base, $otherJar, 'GET', '/ar/student/certificates/' . (int) $certA['id']);
        h8Expect($response['status'] === 404, 'status ' . $response['status']);

        $list = h8Http($base, $otherJar, 'GET', '/ar/student/certificates');
        h8Expect(!str_contains($list['body'], (string) $certA['certificate_number']), 'certificate leaked in list');

        return '404';
    });

    // ------------------------------------------------------ public verify

    h8Check('public verification works without a session and exposes no PII', function () use ($base, $guestJar, $certA) {
        $response = h8Http($base, $guestJar, 'GET', '/ar/verify/' . (string) $certA['verification_code']);
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8PublicNoStore($response, 'verify');
        h8NoLeak($response['body'], 'verify');

        h8Expect(str_contains($response['body'], 'شهادة سارية'), 'valid title missing');
        h8Expect(str_contains($response['body'], 'Mona Ali'), 'student name missing');
        h8Expect(str_contains($response['body'], (string) $certA['certificate_number']), 'number missing');
        h8Expect(stripos($response['body'], '@novavix.test') === false, 'email leaked');
        /* The old assertion searched raw HTML, so a stylesheet comment about
           phone ergonomics counted as a leak. Only rendered text matters. */
        $visible = h8VisibleText($response['body']);
        h8Expect(stripos($visible, 'phone') === false, 'visible text mentions a phone field');
        h8Expect(stripos($visible, 'الجوال') === false, 'visible text mentions الجوال');
        h8Expect(!preg_match('/\b01[0-9]{8}\b/', $visible), 'visible text contains an Egyptian phone number');

        return 'valid';
    });

    h8Check('unknown verification codes show the generic invalid result', function () use ($base, $guestJar, $certA) {
        $response = h8Http($base, $guestJar, 'GET', '/ar/verify/' . str_repeat('a', 48));
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8PublicNoStore($response, 'unknown verify');
        h8Expect(str_contains($response['body'], 'شهادة غير صالحة'), 'invalid title missing');
        h8Expect(!str_contains($response['body'], (string) $certA['certificate_number']), 'unknown code leaked data');

        return 'generic invalid';
    });

    // ------------------------------------------------------- admin manage

    h8Login($base, $adminJar, $emailBase . 'admin@novavix.test', $password, '/ar/account');

    h8Check('the admin certificates page lists certificates privately', function () use ($base, $adminJar, $certA, $certB) {
        $response = h8Http($base, $adminJar, 'GET', '/ar/admin/certificates');
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8Private($response, 'admin certificates');
        h8NoLeak($response['body'], 'admin certificates');
        h8Expect(str_contains($response['body'], (string) $certA['certificate_number']), 'certificate A missing');
        h8Expect(str_contains($response['body'], (string) $certB['certificate_number']), 'certificate B missing');
        h8Expect(str_contains($response['body'], 'admin-certificates-data') || str_contains($response['body'], "id=\"admin-certificates\""), 'admin root missing');

        return 'listed';
    });

    h8Check('admin search by certificate number returns JSON with private headers', function () use ($base, $adminJar, $certB) {
        $response = h8Http(
            $base,
            $adminJar,
            'GET',
            '/ar/admin/certificates/data?q=' . urlencode((string) $certB['certificate_number']),
            null,
            ['Accept: application/json']
        );
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8Private($response, 'admin data');

        $payload = h8Json($response, 'admin data');
        h8Expect(($payload['ok'] ?? null) === true, 'ok flag');
        $items = (array) ($payload['data']['items'] ?? []);
        h8Expect(count($items) === 1, 'expected one row, got ' . count($items));
        h8Expect((string) $items[0]['number'] === (string) $certB['certificate_number'], 'wrong row');
        h8Expect(!array_key_exists('verification_code', $items[0]), 'verification code exposed to admin JSON');

        return 'search works';
    });

    h8Check('admin detail returns the certificate and its status', function () use ($base, $adminJar, $certA) {
        $response = h8Http($base, $adminJar, 'GET', '/ar/admin/certificates/' . (int) $certA['id'] . '/data', null, ['Accept: application/json']);
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8Private($response, 'admin detail');

        $payload = h8Json($response, 'admin detail');
        $certificate = (array) ($payload['data']['certificate'] ?? []);
        h8Expect((string) ($certificate['number'] ?? '') === (string) $certA['certificate_number'], 'number mismatch');
        h8Expect((string) ($certificate['status'] ?? '') === 'valid', 'status ' . ($certificate['status'] ?? ''));
        h8Expect((string) ($certificate['student_name'] ?? '') === 'Mona Ali', 'student mismatch');

        return 'detail ok';
    });

    h8Check('a student cannot reach the admin certificate API', function () use ($base, $studentJar) {
        $response = h8Http($base, $studentJar, 'GET', '/ar/admin/certificates/data', null, ['Accept: application/json']);
        h8Expect(in_array($response['status'], [302, 403], true), 'status ' . $response['status']);

        return 'blocked (' . $response['status'] . ')';
    });

    h8Check('revoking without a CSRF token is rejected', function () use ($base, $adminJar, $certB) {
        $response = h8Http($base, $adminJar, 'POST', '/ar/admin/certificates/' . (int) $certB['id'] . '/revoke', [
            'reason' => 'No token',
        ], ['Accept: application/json']);

        h8Expect($response['status'] === 419, 'status ' . $response['status']);

        return '419';
    });

    $adminToken = '';

    h8Check('an admin revokes a certificate with a reason', function () use ($base, $adminJar, $certB, &$adminToken) {
        $page = h8Http($base, $adminJar, 'GET', '/ar/admin/certificates');
        h8Expect($page['status'] === 200, 'page ' . $page['status']);
        $adminToken = h8Token($page['body'], 'admin certificates');

        $response = h8Http($base, $adminJar, 'POST', '/ar/admin/certificates/' . (int) $certB['id'] . '/revoke', [
            '_token' => $adminToken,
            'reason' => 'Issued during an HTTP test',
        ], ['Accept: application/json']);

        h8Expect($response['status'] === 200, 'status ' . $response['status'] . ' ' . $response['body']);
        $payload = h8Json($response, 'revoke');
        h8Expect(($payload['ok'] ?? null) === true, 'revoke not ok');

        $row = DB::fetch('SELECT status, revocation_reason FROM nv_certificates WHERE id = ?', [(int) $certB['id']]);
        h8Expect((string) $row['status'] === 'revoked', 'status ' . $row['status']);
        h8Expect((string) $row['revocation_reason'] === 'Issued during an HTTP test', 'reason');

        $audit = DB::fetch(
            "SELECT COUNT(*) AS c FROM nv_activity_log WHERE action = 'certificate.revoke' AND target_id = ?",
            [(int) $certB['id']]
        );
        h8Expect((int) $audit['c'] === 1, 'audit rows ' . $audit['c']);

        return 'revoked + audited';
    });

    h8Check('a revoked certificate fails public verification', function () use ($base, $guestJar, $certB) {
        $response = h8Http($base, $guestJar, 'GET', '/ar/verify/' . (string) $certB['verification_code']);
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8PublicNoStore($response, 'revoked verify');
        h8Expect(str_contains($response['body'], 'شهادة غير صالحة'), 'invalid title missing');
        h8Expect(!str_contains($response['body'], (string) $certB['certificate_number']), 'revoked certificate leaked data');

        return 'invalid';
    });

    h8Check('revoking twice and an empty reason are rejected', function () use ($base, $adminJar, $certB, &$adminToken) {
        $again = h8Http($base, $adminJar, 'POST', '/ar/admin/certificates/' . (int) $certB['id'] . '/revoke', [
            '_token' => $adminToken,
            'reason' => 'Second attempt',
        ], ['Accept: application/json']);
        h8Expect($again['status'] === 409, 'second revoke status ' . $again['status']);

        $empty = h8Http($base, $adminJar, 'POST', '/ar/admin/certificates/' . (int) $certB['id'] . '/revoke', [
            '_token' => $adminToken,
            'reason' => ' x ',
        ], ['Accept: application/json']);
        h8Expect($empty['status'] === 422, 'short reason status ' . $empty['status']);
        $payload = h8Json($empty, 'short reason');
        h8Expect(($payload['ok'] ?? null) === false, 'short reason accepted');

        return 'guarded';
    });

    h8Check('the admin page is localised in Arabic with RTL', function () use ($base, $adminJar) {
        $response = h8Http($base, $adminJar, 'GET', '/ar/admin/certificates');
        h8Expect($response['status'] === 200, 'status ' . $response['status']);
        h8Expect(str_contains($response['body'], 'dir="rtl"'), 'rtl missing');
        h8Expect(str_contains($response['body'], 'الشهادات'), 'Arabic title missing');
        h8Private($response, 'ar admin certificates');

        return 'ar + rtl';
    });

    h8Check('the student view of a revoked certificate is no longer available', function () use ($base, $studentJar, $certB) {
        $response = h8Http($base, $studentJar, 'GET', '/ar/student/certificates/' . (int) $certB['id']);
        h8Expect($response['status'] === 404, 'status ' . $response['status']);

        $list = h8Http($base, $studentJar, 'GET', '/ar/student/certificates');
        h8Expect(str_contains($list['body'], 'is-revoked'), 'revoked badge missing on the list');

        return '404 + revoked badge';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    try {
        $rows = DB::fetchAll('SELECT id FROM nv_certificates WHERE user_id IN (?, ?, ?)', [$studentId, $otherId, $adminId]);
        $certificateIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);

        $sql = 'DELETE FROM nv_activity_log WHERE actor_user_id IN (?, ?, ?)';
        $params = [$studentId, $otherId, $adminId];

        if ($certificateIds !== []) {
            $sql .= " OR (target_type = 'certificate' AND target_id IN (" . implode(',', array_fill(0, count($certificateIds), '?')) . '))';
            $params = array_merge($params, $certificateIds);
        }

        DB::execute($sql, $params);
        DB::execute('DELETE FROM nv_certificates WHERE user_id IN (?, ?, ?)', [$studentId, $otherId, $adminId]);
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

    if ($accountIds !== []) {
        try {
            DB::execute('DELETE FROM nv_users WHERE id IN (?, ?, ?)', $accountIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'user cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    foreach ($jars as $jar) {
        @unlink($jar);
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
