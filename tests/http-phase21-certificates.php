<?php

declare(strict_types=1);

/**
 * Phase 21 — HTTP behaviour of tokenized certificate links.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   NV_PAYMENTS_MOCK=1 php -S 127.0.0.1:8099 -t . tests/server.php
 *   NV_CONFIG_FILE="<project>/config/config.test.php" C:\xampp\php\php.exe tests/http-phase21-certificates.php
 *
 * The fixtures live in the *_test database only and are deleted afterwards.
 * The checks cover what a browser actually receives: revoked and unknown codes
 * are indistinguishable, print links never expose sequential ids, and the QR
 * sheet carries no visible URL text.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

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
$track  = ['users' => [], 'courses' => [], 'certificates' => []];

$suffix   = substr(bin2hex(random_bytes(3)), 0, 6);
$emailBase = 'phase21.http.' . $suffix . '.';
$password  = 'Phase21Http12345!';

function hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function hExpect(bool $condition, string $message): void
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
function hHttp(string $base, string $jar, string $method, string $path, ?array $data = null, array $headers = ['Accept: text/html']): array
{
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

function hHdr(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function hPrivate(array $response, string $label): void
{
    $cache = strtolower(hHdr($response, 'cache-control'));
    hExpect(str_contains($cache, 'no-store'), $label . ' cache-control: ' . $cache);

    $robots = strtolower(hHdr($response, 'x-robots-tag'));
    hExpect(str_contains($robots, 'noindex'), $label . ' x-robots-tag: ' . $robots);
}

function hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase21-cert-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function hLogin(string $base, string $jar, string $email, string $password): void
{
    $form = hHttp($base, $jar, 'GET', '/ar/login');
    hExpect($form['status'] === 200, 'login page returned ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = hHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $password,
    ]);

    if ($login['status'] !== 302) {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($login['body'])) ?? '');
        preg_match('/(رسالة|تحقق|غير صحيحة|محاولات|كلمة المرور|generic)[^ ]*(?: \S+){0,8}/u', $text, $hint);

        throw new RuntimeException(
            'login for ' . $email . ' returned ' . $login['status'] . (isset($hint[0]) ? ' — ' . $hint[0] : '')
        );
    }
}

function hRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    hExpect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function hUser(int $roleId, string $email, string $first, string $last): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId, $first, $last, $email, password_hash($GLOBALS['password'], PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $GLOBALS['track']['users'][] = $id;

    return $id;
}

/** @return array{id: int, lessons: array<int, int>} */
function hCourse(string $slug, int $lessonCount, int $adminId): array
{
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "2 hours", "0.00", 1, "published", ?, ?, ?)',
        ['دورة شهادة ' . $slug, $slug, 'ملخص', 'وصف', $adminId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();
    $GLOBALS['track']['courses'][] = $courseId;

    DB::execute('INSERT INTO nv_course_sections (course_id, title_ar, sort_order) VALUES (?, ?, 0)', [$courseId, 'قسم']);
    $sectionId = (int) DB::lastInsertId();

    $lessons = [];

    for ($i = 1; $i <= $lessonCount; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, content_type, duration_seconds, is_visible, is_free)
             VALUES (?, ?, ?, "text", 600, 1, 1)',
            [$courseId, $sectionId, 'درس ' . $i]
        );
        $lessons[] = (int) DB::lastInsertId();
    }

    return ['id' => $courseId, 'lessons' => $lessons];
}

function hFinish(int $userId, array $course): int
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, "self", NOW())
         ON DUPLICATE KEY UPDATE status = VALUES(status)',
        [$userId, $course['id'], StudentLearning::ENROLLMENT_ACTIVE]
    );

    foreach ($course['lessons'] as $lessonId) {
        DB::execute(
            'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
             VALUES (?, ?, ?, 600, NOW())
             ON DUPLICATE KEY UPDATE completed_at = NOW()',
            [$userId, $course['id'], $lessonId]
        );
    }

    $issued = CertificateService::issueIfEligible($userId, $course['id']);
    hExpect(($issued['ok'] ?? false) === true, json_encode($issued, JSON_UNESCAPED_UNICODE));
    $GLOBALS['track']['certificates'][] = (int) $issued['id'];

    return (int) $issued['id'];
}

/** Bodies are compared with per-request noise (CSP nonces, CSRF tokens, ids) removed. */
function hNormalize(string $body): string
{
    $body = preg_replace('/nonce="[^"]*"/', 'nonce="N"', $body) ?? $body;
    $body = preg_replace('#/verify/[A-Za-z0-9_\-]+#', '/verify/CODE', $body) ?? $body;
    $body = preg_replace('/[a-f0-9]{32,}/', 'TOKEN', $body) ?? $body;
    $body = preg_replace('/\d{3,}/', 'N', $body) ?? $body;

    return trim(preg_replace('/\s+/', ' ', $body) ?? $body);
}

/** Visible text only: tags, scripts and attribute values are removed. */
function hVisibleText(string $body): string
{
    $body = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $body) ?? $body;
    $body = preg_replace('/<[^>]+>/', ' ', $body) ?? $body;

    return trim(preg_replace('/\s+/', ' ', html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? $body);
}

// --------------------------------------------------------------------- fixture

$ready = false;

try {
    $probe = hHttp($base, hJar('probe'), 'GET', '/ar/login');
    hExpect($probe['status'] === 200, 'test server on ' . $base . ' is not answering (status ' . $probe['status'] . ')');

    $adminRole      = hRoleId('admin');
    $instructorRole = hRoleId('instructor');
    $studentRole    = hRoleId('student');

    $adminId      = hUser($adminRole, $emailBase . 'admin@novavix.test', 'مدير', 'الشهادة');
    $instructorId = hUser($instructorRole, $emailBase . 'inst@novavix.test', 'مدرب', 'الشهادة');
    $ownerId      = hUser($studentRole, $emailBase . 'owner@novavix.test', 'صاحب', 'الشهادة');
    $otherId      = hUser($studentRole, $emailBase . 'other@novavix.test', 'طالب', 'آخر');

    $courseA = hCourse('p21ch-' . $suffix . '-a', 3, $instructorId);
    $courseB = hCourse('p21ch-' . $suffix . '-b', 2, $instructorId);

    $certValid   = hFinish($ownerId, $courseA);
    $certRevoked = hFinish($ownerId, $courseB);

    $adminRow = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$adminId]);
    $_SESSION['auth_user_id']         = (int) $adminRow['id'];
    $_SESSION['auth_session_version'] = (int) $adminRow['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();

    $revoked = CertificateService::adminRevoke($adminId, $certRevoked, 'سحب لاختبار روابط التحقق');
    hExpect(($revoked['ok'] ?? false) === true, json_encode($revoked, JSON_UNESCAPED_UNICODE));

    $codeValid   = (string) DB::scalar('SELECT verification_code FROM nv_certificates WHERE id = ?', [$certValid]);
    $codeRevoked = (string) DB::scalar('SELECT verification_code FROM nv_certificates WHERE id = ?', [$certRevoked]);
    $numberValid = (string) DB::scalar('SELECT certificate_number FROM nv_certificates WHERE id = ?', [$certValid]);
    $numberRevoked = (string) DB::scalar('SELECT certificate_number FROM nv_certificates WHERE id = ?', [$certRevoked]);
    $codeUnknown = bin2hex(random_bytes(24));
    $ownerName   = (string) DB::scalar('SELECT first_name FROM nv_users WHERE id = ?', [$ownerId]);
    $ownerEmail  = $emailBase . 'owner@novavix.test';

    $ready = true;
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
}

foreach ($results as $boot) {
    if ($boot['name'] === 'fixture setup') {
        echo 'SETUP FAIL  ' . $boot['detail'] . "\n";
        exit(1);
    }
}

// ---------------------------------------------------------------- HTTP checks

hCheck('the public verification page shows the certificate and opts out of caches', function () use ($base, $codeValid, $ownerName, $numberValid) {
    $response = hHttp($base, hJar('verify-valid'), 'GET', '/ar/verify/' . $codeValid);

    hExpect($response['status'] === 200, 'status ' . $response['status']);
    hPrivate($response, 'verify page');
    hExpect(str_contains($response['body'], $ownerName), 'student name missing');
    hExpect(str_contains($response['body'], $numberValid), 'certificate number missing');
    hExpect(str_contains($response['body'], 'is-valid'), 'the valid state is not marked for styling');
    hExpect(str_contains($response['body'], '/ar/verify/' . $codeValid . '/print'), 'no link to the printable sheet');

    return '200, no-store, noindex, valid card';
});

hCheck('the sheet prints a QR instead of a visible URL', function () use ($base, $codeValid) {
    $response = hHttp($base, hJar('print-qr'), 'GET', '/ar/verify/' . $codeValid . '/print');
    $visible  = hVisibleText($response['body']);

    hExpect(preg_match('/data-certificate-qr="([^"]*)"/', $response['body'], $match) === 1, 'QR holder missing');
    hExpect(
        str_contains(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), '/ar/verify/' . $codeValid),
        'QR payload is not the verification link'
    );
    hExpect(stripos($visible, 'http://') === false && stripos($visible, 'https://') === false, 'a raw URL is printed as text');
    hExpect(stripos($visible, $codeValid) === false, 'the verification code appears as visible text');

    return 'QR carries the link, sheet text has no URL';
});

hCheck('the printable sheet is addressed by code and auto-prints', function () use ($base, $codeValid, $ownerName, $certValid) {
    $response = hHttp($base, hJar('print'), 'GET', '/ar/verify/' . $codeValid . '/print?auto=1');

    hExpect($response['status'] === 200, 'status ' . $response['status']);
    hPrivate($response, 'print sheet');
    hExpect(str_contains($response['body'], 'data-auto-print="1"'), 'auto-print marker missing');
    hExpect(str_contains($response['body'], $ownerName), 'sheet has no student name');
    hExpect(strpos($response['body'], '/student/certificates/' . $certValid) === false, 'print sheet links the sequential id ' . $certValid);
    hExpect(!preg_match('#/certificates/\d+#', $response['body']), 'a numeric certificate path leaked into the print HTML');

    return '200, auto-print, no numeric id';
});

hCheck('revoked and unknown codes produce the same page', function () use ($base, $codeRevoked, $codeUnknown, $numberRevoked, $ownerName) {
    $revoked = hHttp($base, hJar('verify-revoked'), 'GET', '/ar/verify/' . $codeRevoked);
    $unknown = hHttp($base, hJar('verify-unknown'), 'GET', '/ar/verify/' . $codeUnknown);

    hExpect($revoked['status'] === $unknown['status'], 'status differs: ' . $revoked['status'] . ' vs ' . $unknown['status']);
    hExpect(hNormalize($revoked['body']) === hNormalize($unknown['body']), 'bodies differ, a caller can tell revoked from unknown');
    hExpect(!str_contains($revoked['body'], $numberRevoked), 'the revoked certificate number is disclosed');
    hExpect(!str_contains($revoked['body'], $ownerName), 'the certificate holder is named on a failed check');
    hPrivate($revoked, 'revoked verify page');

    return 'identical body, no leaked certificate data';
});

hCheck('malformed codes are treated exactly like unknown ones', function () use ($base, $codeUnknown) {
    $garbage = hHttp($base, hJar('verify-garbage'), 'GET', '/ar/verify/not-a-real-code');
    $short   = hHttp($base, hJar('verify-short'), 'GET', '/ar/verify/' . substr($codeUnknown, 0, 24));
    $upper   = hHttp($base, hJar('verify-upper'), 'GET', '/ar/verify/' . strtoupper($codeUnknown));
    $unknown = hHttp($base, hJar('verify-unknown2'), 'GET', '/ar/verify/' . $codeUnknown);

    hExpect($garbage['status'] === $unknown['status'], 'garbage status ' . $garbage['status']);
    hExpect($short['status'] === $unknown['status'], 'short status ' . $short['status']);
    hExpect(hNormalize($garbage['body']) === hNormalize($unknown['body']), 'a garbage code renders a different result');
    hExpect(hNormalize($short['body']) === hNormalize($unknown['body']), 'a short code renders a different result');

    // Uppercase input is either rejected by the route or lower-cased by the
    // service; neither may reveal certificate data.
    hExpect(in_array($upper['status'], [200, 404], true), 'uppercase status ' . $upper['status']);
    hExpect(!str_contains($upper['body'], 'is-valid'), 'an uppercase code produced a valid verification');

    return 'garbage/short/uppercase all render the generic result';
});

hCheck('print links for revoked and unknown codes both 404 identically', function () use ($base, $codeRevoked, $codeUnknown, $numberRevoked) {
    $revoked = hHttp($base, hJar('print-revoked'), 'GET', '/ar/verify/' . $codeRevoked . '/print');
    $unknown = hHttp($base, hJar('print-unknown'), 'GET', '/ar/verify/' . $codeUnknown . '/print');
    $bad     = hHttp($base, hJar('print-bad'), 'GET', '/ar/verify/zzzz/print');

    hExpect($revoked['status'] === 404, 'revoked print status ' . $revoked['status']);
    hExpect($unknown['status'] === 404, 'unknown print status ' . $unknown['status']);
    hExpect($bad['status'] === 404, 'malformed print status ' . $bad['status']);
    hExpect(hNormalize($revoked['body']) === hNormalize($unknown['body']), 'print 404 pages differ');
    hExpect(!str_contains($revoked['body'], $numberRevoked), 'print 404 leaks the certificate number');
    hPrivate($revoked, 'print 404');

    return 'three 404s, byte-identical bodies';
});

hCheck('a signed-in student sees their own sheet by code and by legacy id', function () use ($base, $ownerId, $password, $codeValid, $certValid, $ownerName) {
    $jar = hJar('owner');
    hLogin($base, $jar, $GLOBALS['emailBase'] . 'owner@novavix.test', $password);

    $byCode = hHttp($base, $jar, 'GET', '/ar/student/certificates/' . $codeValid);
    hExpect($byCode['status'] === 200, 'code path status ' . $byCode['status']);
    hPrivate($byCode, 'student sheet by code');
    hExpect(str_contains($byCode['body'], $ownerName), 'owner sheet has no name');

    $byId = hHttp($base, $jar, 'GET', '/ar/student/certificates/' . $certValid);
    hExpect($byId['status'] === 200, 'legacy numeric path status ' . $byId['status']);

    return 'both student link styles work for the owner';
});

hCheck('another signed-in student cannot open the sheet by code or id', function () use ($base, $password, $codeValid, $certValid) {
    $jar = hJar('other');
    hLogin($base, $jar, $GLOBALS['emailBase'] . 'other@novavix.test', $password);

    $byCode = hHttp($base, $jar, 'GET', '/ar/student/certificates/' . $codeValid);
    $byId   = hHttp($base, $jar, 'GET', '/ar/student/certificates/' . $certValid);

    hExpect($byCode['status'] === 404, 'foreign code returned ' . $byCode['status']);
    hExpect($byId['status'] === 404, 'foreign numeric id returned ' . $byId['status']);
    hExpect(!str_contains($byCode['body'], 'صاحب'), 'a foreign sheet rendered its holder');
    hPrivate($byCode, 'foreign sheet');

    return '404 for both lookup styles';
});

hCheck('a revoked certificate has no student sheet, only the list entry', function () use ($base, $password, $codeRevoked, $certRevoked) {
    $jar = hJar('owner2');
    hLogin($base, $jar, $GLOBALS['emailBase'] . 'owner@novavix.test', $password);

    $byCode = hHttp($base, $jar, 'GET', '/ar/student/certificates/' . $codeRevoked);
    $byId   = hHttp($base, $jar, 'GET', '/ar/student/certificates/' . $certRevoked);

    hExpect($byCode['status'] === 404, 'revoked code returned ' . $byCode['status']);
    hExpect($byId['status'] === 404, 'revoked id returned ' . $byId['status']);

    $list = hHttp($base, $jar, 'GET', '/ar/student/certificates');
    hExpect($list['status'] === 200, 'certificates list status ' . $list['status']);

    return 'revoked sheets are closed, list still renders';
});

hCheck('guests are redirected away from private certificate pages', function () use ($base, $codeValid) {
    $list = hHttp($base, hJar('guest'), 'GET', '/ar/student/certificates');
    $sheet = hHttp($base, hJar('guest2'), 'GET', '/ar/student/certificates/' . $codeValid);

    foreach (['list' => $list, 'sheet' => $sheet] as $label => $response) {
        hExpect($response['status'] === 302, $label . ' status ' . $response['status']);
        hExpect(str_contains(hHdr($response, 'location'), '/ar/login'), $label . ' location ' . hHdr($response, 'location'));
    }

    return '302 to login for both';
});

hCheck('public pages never expose the holder email or internal ids', function () use ($base, $codeValid, $ownerEmail, $certValid) {
    $verify = hHttp($base, hJar('leak-verify'), 'GET', '/ar/verify/' . $codeValid);
    $print  = hHttp($base, hJar('leak-print'), 'GET', '/ar/verify/' . $codeValid . '/print');

    foreach (['verify' => $verify, 'print' => $print] as $label => $response) {
        hExpect(stripos($response['body'], $ownerEmail) === false, $label . ' exposes the holder e-mail');
        hExpect(!preg_match('#data-certificate-id="?\d+#', $response['body']), $label . ' exposes a certificate id attribute');
        hExpect(stripos($response['body'], 'user_id') === false, $label . ' exposes a user_id field');
    }

    return 'no e-mail, no internal ids';
});

// -------------------------------------------------------------------- cleanup

try {
    if ($track['certificates'] !== []) {
        $placeholders = implode(',', array_fill(0, count($track['certificates']), '?'));
        DB::execute(
            'DELETE FROM nv_activity_log WHERE target_type = "certificate" AND target_id IN (' . $placeholders . ')',
            $track['certificates']
        );
    }

    if ($track['users'] !== []) {
        $placeholders = implode(',', array_fill(0, count($track['users']), '?'));
        DB::execute('DELETE FROM nv_certificates WHERE user_id IN (' . $placeholders . ') OR revoked_by IN (' . $placeholders . ')', array_merge($track['users'], $track['users']));
        DB::execute('DELETE FROM nv_certificate_exceptions WHERE user_id IN (' . $placeholders . ') OR granted_by IN (' . $placeholders . ')', array_merge($track['users'], $track['users']));
        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $placeholders . ')', $track['users']);
    }

    if ($track['courses'] !== []) {
        $placeholders = implode(',', array_fill(0, count($track['courses']), '?'));
        DB::execute('DELETE FROM nv_lesson_progress WHERE course_id IN (' . $placeholders . ')', $track['courses']);
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $placeholders . ')', $track['courses']);
        DB::execute('DELETE FROM nv_course_lessons WHERE course_id IN (' . $placeholders . ')', $track['courses']);
        DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . $placeholders . ')', $track['courses']);
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $track['courses']);
    }

    if ($track['users'] !== []) {
        $placeholders = implode(',', array_fill(0, count($track['users']), '?'));
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $placeholders . ')', $track['users']);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'certificate http cleanup: ' . $exception->getMessage() . "\n");
}

foreach ($jars as $jar) {
    @unlink($jar);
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
