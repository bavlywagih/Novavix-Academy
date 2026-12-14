<?php

declare(strict_types=1);

/**
 * Phase 22 — HTTP tests for course student management.
 *
 * Run (test server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/http-phase22-students.php
 *
 * Uses the disposable Phase 22 fixture (isolated *_test database only) and
 * removes it afterwards. The admin role's courses.view permission is removed
 * for two requests inside a try/finally block and restored immediately.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$base = rtrim((string) Config::get('app.url', ''), '/');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];
$jars = [];

$suffix = bin2hex(random_bytes(6));
$jarDir = __DIR__ . '/storage';
$fixture = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/phase22-students-fixture.php');
$stateFile = __DIR__ . '/storage/phase22-students-fixture.json';

function p22hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p22hExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function p22hHttp(string $base, string $jar, string $method, string $path): array
{
    $ch = curl_init($base . $path);
    $raw = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$raw): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $raw[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }

            return strlen($line);
        },
    ]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function p22hLogin(string $base, string $jar, string $email, string $password): void
{
    @unlink($jar);
    $form = p22hHttp($base, $jar, 'GET', '/ar/login');
    preg_match('/name="_token"\s+value="([a-f0-9]{32,})"/', $form['body'], $match);

    $ch = curl_init($base . '/ar/login');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            '_token' => $match[1] ?? '',
            'email' => $email,
            'password' => $password,
        ]),
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    p22hExpect($status === 302, 'login failed for ' . $email . ' (' . $status . ')');
}

function p22hFixture(string $command): void
{
    $output = [];
    $code = 0;
    exec($command . ' 2>&1', $output, $code);
    if ($code !== 0) {
        throw new RuntimeException('fixture failed: ' . implode(' | ', $output));
    }
}

try {
    p22hFixture($fixture . ' create');
    $state = (array) json_decode((string) file_get_contents($stateFile), true);
    $password = (string) $state['password'];
    $courseId = (int) $state['course_ids'][0];
    $otherCourseId = (int) $state['other_course_ids'][0];
    $students = (array) $state['student_ids'];
    $activeId = (int) $students['active'];

    $users = DB::fetchAll(
        'SELECT id, email FROM nv_users WHERE id IN (' . implode(',', array_map('intval', $state['user_ids'])) . ')'
    );
    $byId = [];
    foreach ($users as $user) {
        $byId[(int) $user['id']] = (string) $user['email'];
    }

    $instructorJar = $jarDir . '/phase22-instructor-' . $suffix . '.txt';
    $adminJar = $jarDir . '/phase22-admin-' . $suffix . '.txt';
    $superJar = $jarDir . '/phase22-super-' . $suffix . '.txt';
    $studentJar = $jarDir . '/phase22-student-' . $suffix . '.txt';
    $jars = [$instructorJar, $adminJar, $superJar, $studentJar];

    p22hLogin($base, $instructorJar, $byId[(int) $state['instructor_id']], $password);

    p22hCheck('instructor list page renders only course students', static function () use ($base, $instructorJar, $courseId) {
        $page = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students');
        p22hExpect($page['status'] === 200, 'status ' . $page['status']);
        p22hExpect(str_contains($page['body'], 'طالب'), 'student names missing');
        p22hExpect(str_contains($page['body'], 'course-students-table'), 'table missing');
        p22hExpect(!str_contains($page['body'], 'طالب آخر'), 'other course marker present');
        p22hExpect(str_contains($page['headers']['cache-control'][0] ?? '', 'no-store'), 'cache-control not private');
        p22hExpect(str_contains($page['headers']['x-robots-tag'][0] ?? '', 'noindex'), 'robots header missing');

        return '200 private';
    });

    p22hCheck('instructor JSON list and dashboard counts', static function () use ($base, $instructorJar, $courseId, $students) {
        $response = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students/data');
        $json = json_decode($response['body'], true);
        p22hExpect($response['status'] === 200 && ($json['ok'] ?? false) === true, 'bad response');
        $m = $json['dashboard']['metrics'] ?? [];
        p22hExpect((int) ($m['students'] ?? -1) === 6, 'students ' . ($m['students'] ?? 'null'));
        p22hExpect((int) ($m['completed'] ?? -1) === 1, 'completed');
        p22hExpect((int) ($m['active'] ?? -1) === 2, 'active');
        p22hExpect((int) ($m['low_activity'] ?? -1) === 1, 'low');
        p22hExpect((int) ($m['inactive'] ?? -1) === 1, 'inactive');
        p22hExpect((int) ($m['not_started'] ?? -1) === 1, 'not started');
        p22hExpect((int) ($m['unknown'] ?? -1) === 0, 'unknown');
        p22hExpect((float) ($m['avg_progress'] ?? -1) === 33.3, 'avg ' . ($m['avg_progress'] ?? 'null'));
        $ids = array_map(static fn (array $row): int => (int) $row['user_id'], $json['list']['items'] ?? []);
        p22hExpect(!in_array((int) $students['other'], $ids, true), 'other course student leaked');

        $completed = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students/data?class=completed');
        $cjson = json_decode($completed['body'], true);
        p22hExpect(($cjson['list']['filtered'] ?? -1) === 1, 'completed filter');

        return '6 students';
    });

    p22hCheck('instructor cannot open another course or student detail across courses', static function () use ($base, $instructorJar, $courseId, $otherCourseId, $students) {
        $page = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $otherCourseId . '/students');
        p22hExpect(in_array($page['status'], [403, 404], true), 'other course page ' . $page['status']);
        $data = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $otherCourseId . '/students/data');
        p22hExpect($data['status'] === 403, 'other course data ' . $data['status']);
        $detail = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students/' . (int) $students['other']);
        p22hExpect($detail['status'] === 404, 'foreign student detail ' . $detail['status']);

        return '403/404';
    });

    p22hCheck('detail page and JSON show real progress, participation and ordered timeline', static function () use ($base, $instructorJar, $courseId, $activeId) {
        $page = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students/' . $activeId);
        p22hExpect($page['status'] === 200, 'detail page ' . $page['status']);
        p22hExpect(str_contains($page['body'], 'الجدول الزمني'), 'timeline missing');
        p22hExpect(str_contains($page['body'], 'كورس ممتاز'), 'review missing');
        p22hExpect(str_contains($page['body'], 'كيف أحل هذه المشكلة؟'), 'question missing');

        $response = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students/' . $activeId . '/data');
        $json = json_decode($response['body'], true);
        p22hExpect($response['status'] === 200 && ($json['ok'] ?? false) === true, 'detail json ' . $response['status']);
        p22hExpect((int) ($json['detail']['student']['percent'] ?? -1) === 25, 'percent');
        p22hExpect((int) ($json['detail']['student']['watched_seconds'] ?? -1) === 250, 'watch');

        $timeline = $json['detail']['timeline'] ?? [];
        p22hExpect($timeline !== [], 'empty timeline');
        $times = array_map(static fn (array $event): int => (int) strtotime((string) $event['at']), $timeline);
        for ($i = 1; $i < count($times); $i++) {
            p22hExpect($times[$i] <= $times[$i - 1], 'timeline out of order');
        }
        $types = array_column($timeline, 'type');
        p22hExpect(in_array('enrolled', $types, true) && in_array('lesson_completed', $types, true), 'real event types missing');

        return count($timeline) . ' events';
    });

    p22hCheck('CSV export is UTF-8, filtered and course-scoped', static function () use ($base, $instructorJar, $courseId) {
        $export = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students/export?format=csv&class=all');
        p22hExpect($export['status'] === 200, 'export ' . $export['status']);
        p22hExpect(str_contains($export['headers']['content-type'][0] ?? '', 'text/csv'), 'content type');
        p22hExpect(str_contains($export['headers']['cache-control'][0] ?? '', 'no-store'), 'cache');
        p22hExpect(str_starts_with($export['body'], "\xEF\xBB\xBF"), 'BOM missing');
        p22hExpect(str_contains($export['body'], 'طالب'), 'rows missing');

        $completed = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students/export?format=csv&class=completed');
        $lines = substr_count($completed['body'], "\r\n");
        p22hExpect($lines === 2, 'completed export lines ' . $lines);
        p22hExpect(str_contains($completed['body'], 'مكتمل') && !str_contains($completed['body'], 'غير نشط'), 'completed export content');

        return 'all + completed';
    });

    p22hCheck('instructor pages link to student management', static function () use ($base, $instructorJar, $courseId) {
        $dashboard = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor');
        p22hExpect($dashboard['status'] === 200, 'dashboard ' . $dashboard['status']);
        p22hExpect(str_contains($dashboard['body'], 'instructor/courses/' . $courseId . '/students'), 'dashboard link missing');

        return 'dashboard link';
    });

    p22hCheck('admin and super admin access with permission rules', static function () use ($base, $byId, $password, $state, $courseId, $otherCourseId, $adminJar, $superJar, $activeId) {
        p22hLogin($base, $adminJar, $byId[(int) $state['admin_id']], $password);
        $page = p22hHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $courseId . '/students');
        p22hExpect($page['status'] === 200, 'admin page ' . $page['status']);
        $data = p22hHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $courseId . '/students/data');
        p22hExpect($data['status'] === 200, 'admin data ' . $data['status']);
        $detail = p22hHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $courseId . '/students/' . $activeId . '/data');
        p22hExpect($detail['status'] === 200, 'admin detail ' . $detail['status']);

        $content = p22hHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $courseId . '/content');
        p22hExpect($content['status'] === 200 && str_contains($content['body'], 'admin/courses/' . $courseId . '/students'), 'content page student link missing');

        $permRow = DB::fetch(
            'SELECT rp.permission_id FROM nv_role_permissions rp
             JOIN nv_permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = 2 AND p.name = ?',
            ['courses.view']
        );
        p22hExpect($permRow !== null, 'courses.view role permission missing in test DB');

        DB::execute('DELETE FROM nv_role_permissions WHERE role_id = 2 AND permission_id = ?', [(int) $permRow['permission_id']]);
        try {
            $blockedPage = p22hHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $courseId . '/students');
            p22hExpect($blockedPage['status'] === 403, 'admin without permission page ' . $blockedPage['status']);
            $blockedJson = p22hHttp($base, $adminJar, 'GET', '/ar/admin/courses/' . $courseId . '/students/data');
            p22hExpect($blockedJson['status'] === 403, 'admin without permission json ' . $blockedJson['status']);
        } finally {
            DB::execute('INSERT INTO nv_role_permissions (role_id, permission_id) VALUES (2, ?)', [(int) $permRow['permission_id']]);
        }

        p22hLogin($base, $superJar, $byId[(int) $state['super_id']], $password);
        $super = p22hHttp($base, $superJar, 'GET', '/ar/admin/courses/' . $otherCourseId . '/students');
        p22hExpect($super['status'] === 200, 'super admin other course ' . $super['status']);

        return 'admin/super/permission gate';
    });

    p22hCheck('student is denied every management endpoint', static function () use ($base, $byId, $password, $students, $courseId, $studentJar) {
        p22hLogin($base, $studentJar, $byId[(int) $students['active']], $password);
        $page = p22hHttp($base, $studentJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students');
        p22hExpect($page['status'] === 403, 'student page ' . $page['status']);
        $data = p22hHttp($base, $studentJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students/data');
        p22hExpect($data['status'] === 403, 'student data ' . $data['status']);
        $detail = p22hHttp($base, $studentJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students/' . (int) $students['active']);
        p22hExpect($detail['status'] === 403, 'student detail ' . $detail['status']);
        $admin = p22hHttp($base, $studentJar, 'GET', '/ar/admin/courses/' . $courseId . '/students');
        p22hExpect($admin['status'] === 403, 'student admin page ' . $admin['status']);

        return '403 on all';
    });

    p22hCheck('search, filters and pagination with bulk data', static function () use ($base, $instructorJar, $courseId, $fixture) {
        p22hFixture($fixture . ' bulk 45');

        $search = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students?q=' . urlencode('مكتمل'));
        p22hExpect(str_contains($search['body'], 'طالب مكتمل') && !str_contains($search['body'], 'طالب نشط'), 'search result mismatch');

        $page1 = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students?per_page=20&page=1');
        p22hExpect($page1['status'] === 200 && str_contains($page1['body'], 'صفحة 1 من 3'), 'page 1 of 3 missing');

        $t = microtime(true);
        $page2 = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students?per_page=20&page=2');
        $ms = (microtime(true) - $t) * 1000;
        p22hExpect($page2['status'] === 200 && str_contains($page2['body'], 'صفحة 2 من 3'), 'page 2 of 3 missing');
        p22hExpect($ms < 3000, 'page 2 too slow: ' . round($ms) . 'ms');

        $filtered = p22hHttp($base, $instructorJar, 'GET', '/ar/instructor/courses/' . $courseId . '/students?class=not_started');
        p22hExpect($filtered['status'] === 200 && str_contains($filtered['body'], 'طالب لم يبدأ'), 'not_started filter missing');

        return 'search/filter/pages (' . round($ms) . 'ms)';
    });
} finally {
    p22hFixture($fixture . ' cleanup');
    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 22 student management (HTTP)' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'] . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
