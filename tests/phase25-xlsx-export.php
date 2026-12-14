<?php

declare(strict_types=1);

/**
 * Phase 25.5 — real XLSX export for course students.
 *
 * Proves the export endpoint returns genuine OOXML (not CSV renamed to .xlsx),
 * validates every part with SimpleXML, checks the design features (title,
 * metadata, filters, RTL, frozen header, AutoFilter, status styles, print
 * setup), required columns, course scoping, filters, CSV fallback and
 * permission boundaries.
 *
 * Run (test server on 127.0.0.1:8099):
 *   C:\xampp\php\php.exe tests/phase25-xlsx-export.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Lang;

$base = rtrim((string) Config::get('app.url', ''), '');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured.\n");
    exit(1);
}

$results = [];
$jars = [];
$userIds = [];
$courseIds = [];
$suffix = bin2hex(random_bytes(5));
$emailBase = 'phase25.xlsx.' . $suffix . '.';
$password = 'Phase25Xlsx12345!';
$tmpFiles = [];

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

/** @return array{status:int, body:string, headers:array<string,array<int,string>>} */
function p25xHttp(string $base, string $jar, string $method, string $path, ?array $data = null): array
{
    $ch = curl_init($base . $path);
    $raw = [];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_HTTPHEADER => ['Accept: text/html, application/json'],
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$raw): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $raw[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }
            return strlen($line);
        },
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
    }
    curl_setopt_array($ch, $options);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function p25xHeader(array $response, string $name): string
{
    return (string) ($response['headers'][strtolower($name)][0] ?? '');
}

function p25xJar(string $name): string
{
    global $jars;
    $jar = NV_BASE_PATH . '/storage/temp/phase25-xlsx-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);
    return $jar;
}

function p25xLogin(string $base, string $jar, string $email): void
{
    global $password;
    $form = p25xHttp($base, $jar, 'GET', '/ar/login');
    p25xExpect($form['status'] === 200, 'login page ' . $form['status']);
    p25xExpect(preg_match('/name="_token" value="([a-f0-9]{32,})"/', $form['body'], $m) === 1, 'login token missing');
    $login = p25xHttp($base, $jar, 'POST', '/ar/login', [
        '_token' => $m[1],
        'email' => $email,
        'password' => $password,
    ]);
    p25xExpect($login['status'] === 302, 'login ' . $email . ' status ' . $login['status']);
}

function p25xRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p25xExpect($id > 0, 'role missing ' . $name);
    return $id;
}

function p25xUser(string $role, string $label, string $name): int
{
    global $emailBase, $password, $userIds;
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p25xRoleId($role), $name, 'اختبار', $emailBase . $label . '@example.test', password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $userIds[] = $id;
    return $id;
}

function p25xCourse(string $slug, string $title, int $instructorId, int $adminId): int
{
    global $courseIds;
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "1 hour", "0.00", 1, "published", ?, ?, ?)',
        [$title, $slug, 'ملخص ' . $slug, 'وصف ' . $slug, $instructorId, $adminId, $adminId]
    );
    $id = (int) DB::lastInsertId();
    $courseIds[] = $id;
    return $id;
}

function p25xOpenXlsx(string $body): ZipArchive
{
    global $tmpFiles;
    $tmp = tempnam(sys_get_temp_dir(), 'nvxlsxtest');
    p25xExpect($tmp !== false, 'tempnam failed');
    $tmpFiles[] = $tmp;
    file_put_contents($tmp, $body);
    $zip = new ZipArchive();
    p25xExpect($zip->open($tmp) === true, 'zip open failed');
    return $zip;
}

function p25xAllowedHeaderValues(): array
{
    return [
        __('course_students.export.name'),
        __('course_students.export.email'),
        __('course_students.export.enrolled_at'),
        __('course_students.export.access'),
        __('course_students.export.progress'),
        __('course_students.export.completed_lessons'),
        __('course_students.export.total_lessons'),
        __('course_students.export.quiz_scores'),
        __('course_students.export.assignment_status'),
        __('course_students.export.final_result'),
    ];
}

try {
    Lang::load('ar');

    $adminId = p25xUser('admin', 'admin', 'مدير');
    $instructorId = p25xUser('instructor', 'inst', 'مدرّب');
    $otherInstId = p25xUser('instructor', 'inst2', 'مدرّب');
    $studentId = p25xUser('student', 'student', 'طالب');
    p25xUser('student', 'otherstudent', 'طالب');

    $courseTitle = 'كورس تصدير Excel ' . $suffix;
    $course = p25xCourse('p25-xlsx-' . $suffix, $courseTitle, $instructorId, $adminId);

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
         VALUES (?, ?, 10, ?, ?)',
        [$course, 'قسم ' . $suffix, $adminId, $adminId]
    );
    $sectionId = (int) DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, description_ar, content, content_type,
             sort_order, is_free, is_visible, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, "text", 10, 1, 1, ?, ?)',
        [$course, $sectionId, 'درس 1 ' . $suffix, 'وصف', 'محتوى', $adminId, $adminId]
    );
    $lessonId = (int) DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, description_ar, content, content_type,
             sort_order, is_free, is_visible, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, "text", 20, 1, 1, ?, ?)',
        [$course, $sectionId, 'درس 2 ' . $suffix, 'وصف', 'محتوى', $adminId, $adminId]
    );
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$studentId, $course]
    );
    DB::execute(
        'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
         VALUES (?, ?, ?, 600, NOW())',
        [$studentId, $course, $lessonId]
    );
    DB::execute(
        'INSERT INTO nv_assignments
            (course_id, title_ar, instructions_ar, max_score, due_at, is_published, created_by,
             allowed_types, max_file_mb, allow_resubmission, allow_text, allow_files, allow_links, is_optional)
         VALUES (?, ?, ?, 100, NULL, 1, ?, "pdf", 1, 1, 1, 1, 0, 0)',
        [$course, 'واجب ' . $suffix, 'تعليمات', $instructorId]
    );

    $instJar = p25xJar('inst');
    $otherJar = p25xJar('inst2');
    $studentJar = p25xJar('student');
    $guestJar = p25xJar('guest');

    p25xLogin($base, $instJar, $emailBase . 'inst@example.test');
    p25xLogin($base, $otherJar, $emailBase . 'inst2@example.test');
    p25xLogin($base, $studentJar, $emailBase . 'student@example.test');

    $studentName = 'طالب اختبار';
    $studentEmail = $emailBase . 'student@example.test';

    $export = p25xHttp($base, $instJar, 'GET', '/ar/instructor/courses/' . $course . '/students/export?class=all');

    p25xCheck('export endpoint returns a real .xlsx OOXML package', static function () use ($export): string {
        p25xExpect($export['status'] === 200, 'status ' . $export['status']);
        p25xExpect(
            str_contains(p25xHeader($export, 'content-type'), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            'content-type ' . p25xHeader($export, 'content-type')
        );
        $disposition = p25xHeader($export, 'content-disposition');
        p25xExpect(str_contains($disposition, '.xlsx"'), 'filename not .xlsx: ' . $disposition);
        p25xExpect(str_contains(p25xHeader($export, 'cache-control'), 'no-store'), 'cache header missing');
        p25xExpect(str_contains(p25xHeader($export, 'x-robots-tag'), 'noindex'), 'noindex header missing');
        p25xExpect(str_starts_with($export['body'], 'PK'), 'not a zip container');
        $zip = p25xOpenXlsx($export['body']);
        try {
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = $zip->getNameIndex($i);
            }
            foreach ([
                '[Content_Types].xml', '_rels/.rels', 'docProps/core.xml', 'docProps/app.xml',
                'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml',
            ] as $part) {
                p25xExpect(in_array($part, $names, true), 'missing part ' . $part);
            }
            foreach ($names as $name) {
                $xml = $zip->getFromName($name);
                libxml_use_internal_errors(true);
                $parsed = simplexml_load_string((string) $xml);
                libxml_clear_errors();
                p25xExpect($parsed !== false, 'invalid XML part ' . $name);
            }
            p25xExpect($zip->getFromName('xl/sharedStrings.xml') === false, 'unexpected CSV-like shared strings part present only as placeholder');
            $workbook = (string) $zip->getFromName('xl/workbook.xml');
            p25xExpect(str_contains($workbook, '<sheet name="' . __('course_students.export_meta.sheet') . '"'), 'sheet name missing');
            p25xExpect(str_contains($workbook, '_xlnm.Print_Titles'), 'print titles missing');
            $core = (string) $zip->getFromName('docProps/core.xml');
            p25xExpect(str_contains($core, 'Novavix Academy'), 'creator missing');
        } finally {
            $zip->close();
        }
        return strlen($export['body']) . ' bytes, ' . count($names) . ' valid parts';
    });

    p25xCheck('workbook carries the unified RTL design and required columns', static function () use ($export, $courseTitle): string {
        $zip = p25xOpenXlsx($export['body']);
        try {
            $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $styles = (string) $zip->getFromName('xl/styles.xml');
            p25xExpect(str_contains($sheet, 'rightToLeft="1"'), 'sheet is not RTL');
            p25xExpect(str_contains($sheet, 'state="frozen"'), 'header not frozen');
            p25xExpect(preg_match('/<autoFilter ref="A\d+:[A-Z]+\d+"\/>/', $sheet) === 1, 'autoFilter missing');
            p25xExpect(str_contains($sheet, '<mergeCells'), 'title merge missing');
            p25xExpect(str_contains($sheet, '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'), 'print setup missing');
            p25xExpect(str_contains($sheet, 'Novavix Academy'), 'header/footer brand missing');
            p25xExpect(str_contains($sheet, '&amp;P / &amp;N') || str_contains($sheet, '&amp;R'), 'footer page numbers missing');
            p25xExpect(str_contains($styles, 'formatCode="0.0&quot;%&quot;"'), 'percent number format missing');
            p25xExpect(str_contains($styles, 'wrapText="1"'), 'wrap text missing');
            p25xExpect(str_contains($styles, 'readingOrder="2"'), 'RTL alignment missing');
            p25xExpect(str_contains($styles, 'FF1F3A5F'), 'header fill missing');
            p25xExpect(str_contains($styles, 'FFDCFCE7') && str_contains($styles, 'FFFEE2E2'), 'status colours missing');

            $text = html_entity_decode(strip_tags($sheet), ENT_QUOTES | ENT_XML1, 'UTF-8');
            p25xExpect(str_contains($text, __('course_students.export_title', ['course' => $courseTitle])), 'report title missing');
            foreach (p25xAllowedHeaderValues() as $header) {
                p25xExpect(str_contains($text, $header), 'header missing: ' . $header);
            }
            p25xExpect(str_contains($text, 'الكورس: ' . $courseTitle), 'course meta missing');
            p25xExpect(str_contains($text, __('course_students.export_meta.footer')), 'footer text missing');
            p25xExpect(str_contains($text, 'الفئة: all') === false, 'default all filter should not be listed as active filter');
            p25xExpect(str_contains($text, 'الفترة: 30 يومًا'), 'days filter missing');
            p25xExpect(preg_match('/password|password_hash|api[_-]?key|remember_token/i', $text) !== 1, 'sensitive data leaked into export');

            // Numeric progress cell should be a real number, not text.
            p25xExpect(preg_match('/<c r="E\d+" s="\d+"><v>50<\/v><\/c>/', $sheet) === 1, 'progress is not a numeric percent cell');
        } finally {
            $zip->close();
        }
        return 'RTL, freeze, filter, print setup, styles and 10 required headers';
    });

    p25xCheck('export rows are course-scoped and contain the student data', static function () use ($export, $studentName, $studentEmail, $courseTitle): string {
        $zip = p25xOpenXlsx($export['body']);
        try {
            $text = html_entity_decode(strip_tags((string) $zip->getFromName('xl/worksheets/sheet1.xml')), ENT_QUOTES | ENT_XML1, 'UTF-8');
            p25xExpect(str_contains($text, $studentName), 'student name missing');
            p25xExpect(str_contains($text, $studentEmail), 'student email missing');
            p25xExpect(str_contains($text, 'وصول نشط') || str_contains($text, 'تسجيل ذاتي'), 'access status missing');
            $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $rows = [];
            if (preg_match_all('/<row [^>]*>(.*?)<\/row>/s', $sheet, $matches) > 0) {
                foreach ($matches[1] as $rowXml) {
                    if (str_contains(html_entity_decode($rowXml, ENT_QUOTES | ENT_XML1, 'UTF-8'), $studentEmail)) {
                        $rows[] = $rowXml;
                    }
                }
            }
            p25xExpect(count($rows) === 1, 'student row not found exactly once');
            p25xExpect(preg_match('/<c r="F\d+"[^>]*><v>1<\/v><\/c>/', $rows[0]) === 1, 'completed lessons cell is not 1');
            p25xExpect(preg_match('/<c r="G\d+"[^>]*><v>2<\/v><\/c>/', $rows[0]) === 1, 'total lessons cell is not 2');
            p25xExpect(str_contains($text, 'قيد الانتظار'), 'assignment pending status missing');
            p25xExpect(str_contains($text, 'مستحق') || str_contains($text, 'غير مستحق'), 'final result missing');
            p25xExpect(str_contains($text, 'طالب آخر') === false, 'unrelated student leaked');
            p25xExpect(str_contains($text, '50%'), 'final grade percent missing');
        } finally {
            $zip->close();
        }
        return 'row data present, no unrelated users';
    });

    p25xCheck('class filter changes exported rows and metadata', static function () use ($base, $instJar, $course, $studentName, $studentEmail): string {
        $filtered = p25xHttp($base, $instJar, 'GET', '/ar/instructor/courses/' . $course . '/students/export?class=completed');
        p25xExpect($filtered['status'] === 200, 'filtered status ' . $filtered['status']);
        $zip = p25xOpenXlsx($filtered['body']);
        try {
            $text = html_entity_decode(strip_tags((string) $zip->getFromName('xl/worksheets/sheet1.xml')), ENT_QUOTES | ENT_XML1, 'UTF-8');
            p25xExpect(str_contains($text, $studentName) === false, 'completed filter should exclude active student');
            p25xExpect(str_contains($text, $studentEmail) === false, 'completed filter leaked email');
            p25xExpect(str_contains($text, 'الفئة: completed'), 'active filter was not written to metadata');
            p25xExpect(str_contains($text, 'عدد الطلاب: 0'), 'filtered row count wrong');
        } finally {
            $zip->close();
        }
        return 'filtered to 0 students';
    });

    p25xCheck('CSV fallback stays real CSV with .csv filename', static function () use ($base, $instJar, $course, $studentName, $studentEmail): string {
        $csv = p25xHttp($base, $instJar, 'GET', '/ar/instructor/courses/' . $course . '/students/export?format=csv&class=all');
        p25xExpect($csv['status'] === 200, 'csv status ' . $csv['status']);
        p25xExpect(str_contains(p25xHeader($csv, 'content-type'), 'text/csv'), 'csv content type ' . p25xHeader($csv, 'content-type'));
        $disposition = p25xHeader($csv, 'content-disposition');
        p25xExpect(str_contains($disposition, '.csv"'), 'csv filename wrong: ' . $disposition);
        p25xExpect(str_starts_with($csv['body'], "\xEF\xBB\xBF"), 'csv BOM missing');
        p25xExpect(!str_starts_with($csv['body'], 'PK'), 'csv body is actually a zip/xlsx');
        p25xExpect(str_contains($csv['body'], $studentName) && str_contains($csv['body'], $studentEmail), 'csv row missing');
        p25xExpect(str_contains($csv['body'], '100%') || str_contains($csv['body'], '50%'), 'csv percent missing');
        return 'text/csv + .csv extension';
    });

    p25xCheck('export permissions isolate students and foreign instructors', static function () use ($base, $otherJar, $studentJar, $guestJar, $course): string {
        $other = p25xHttp($base, $otherJar, 'GET', '/ar/instructor/courses/' . $course . '/students/export');
        p25xExpect($other['status'] === 403, 'foreign instructor status ' . $other['status']);
        $student = p25xHttp($base, $studentJar, 'GET', '/ar/instructor/courses/' . $course . '/students/export');
        p25xExpect($student['status'] === 403, 'student status ' . $student['status']);
        $guest = p25xHttp($base, $guestJar, 'GET', '/ar/instructor/courses/' . $course . '/students/export');
        p25xExpect(in_array($guest['status'], [302, 401, 403], true), 'guest status ' . $guest['status']);
        p25xExpect(!str_starts_with($guest['body'], 'PK'), 'guest received xlsx');
        return 'other 403, student 403, guest ' . $guest['status'];
    });

    p25xCheck('admin export works with the same design', static function () use ($base, $course, $emailBase): string {
        $jar = p25xJar('admin');
        p25xLogin($base, $jar, $emailBase . 'admin@example.test');
        $admin = p25xHttp($base, $jar, 'GET', '/ar/admin/courses/' . $course . '/students/export');
        p25xExpect($admin['status'] === 200, 'admin export ' . $admin['status']);
        p25xExpect(str_contains(p25xHeader($admin, 'content-type'), 'spreadsheetml.sheet'), 'admin content-type');
        $zip = p25xOpenXlsx($admin['body']);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        p25xExpect(str_contains($sheet, 'rightToLeft="1"'), 'admin sheet RTL missing');
        return 'admin 200';
    });
} finally {
    foreach ($jars as $jar) {
        @unlink($jar);
    }
    foreach ($tmpFiles as $file) {
        @unlink($file);
    }
    try {
        if ($userIds !== []) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $ph . ')', $userIds);
            DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $ph . ')', $userIds);
        }
        if ($courseIds !== []) {
            $ph = implode(',', array_fill(0, count($courseIds), '?'));
            DB::execute('DELETE FROM nv_course_assessment_policies WHERE course_id IN (' . $ph . ')', $courseIds);
            DB::execute('DELETE FROM nv_certificates WHERE course_id IN (' . $ph . ')', $courseIds);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $ph . ')', $courseIds);
        }
        if ($userIds !== []) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . $ph . ') OR target_type = "user" AND target_id IN (' . $ph . ')', array_merge($userIds, $userIds));
            DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $ph . ')', $userIds);
            DB::execute('DELETE FROM nv_users WHERE id IN (' . $ph . ')', $userIds);
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, 'cleanup failed: ' . $exception->getMessage() . "\n");
    }
}

$passed = 0;
foreach ($results as $row) {
    echo ($row['ok'] ? 'PASS' : 'FAIL') . '  ' . $row['name'] . ($row['detail'] !== '' ? '  [' . $row['detail'] . ']' : '') . "\n";
    if ($row['ok']) {
        $passed++;
    }
}

echo "\n" . $passed . '/' . count($results) . " export checks passed\n";
exit($passed === count($results) ? 0 : 1);
