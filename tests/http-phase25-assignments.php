<?php

declare(strict_types=1);

/**
 * Phase 25.6 / 25.7 — HTTP contract for the assignment workspace and the
 * course-player Assignment Block.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   C:\xampp\php\php.exe tests/http-phase25-assignments.php
 *
 * Test database only. Fixtures use the phase25.http. e-mail prefix and are
 * removed in the finally block. No runtime database is touched.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Lang;
use App\Services\SubmissionMedia;

$base = rtrim((string) Config::get('app.url', ''), '');

if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results      = [];
$jars         = [];
$tempFiles    = [];
$userIds      = [];
$courseIds    = [];
$suffix       = bin2hex(random_bytes(5));
$emailBase    = 'phase25.http.' . $suffix . '.';
$password     = 'Phase25Http12345!';
$titleTok     = 'p25title' . $suffix;
$secretTok    = 'p25secret' . $suffix;
$draftTok     = 'p25draft' . $suffix;
$assignmentId = 0;
$resourceId   = 0;

function p25hCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p25hExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed>|null $data
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function p25hHttp(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    bool $multipart = false
): array {
    $ch  = curl_init($base . $path);
    $raw = [];

    $headers = ['Accept: text/html'];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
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

        if ($multipart) {
            $headers[]  = 'Expect:';
            $options[CURLOPT_POSTFIELDS] = (array) $data;
        } else {
            $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
        }
    }

    $options[CURLOPT_HTTPHEADER] = $headers;

    curl_setopt_array($ch, $options);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function p25hHeader(array $response, string $name): string
{
    return (string) (($response['headers'][strtolower($name)][0] ?? ''));
}

function p25hJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase25-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function p25hTemp(string $extension, string $contents): string
{
    global $tempFiles;

    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p25h-' . bin2hex(random_bytes(8)) . '.' . $extension;
    file_put_contents($path, $contents);
    $tempFiles[] = $path;

    return $path;
}

function p25hLogin(string $base, string $jar, string $email): void
{
    global $password;

    $form = p25hHttp($base, $jar, 'GET', '/ar/login');
    p25hExpect($form['status'] === 200, 'login page returned ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = p25hHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $password,
    ]);
    p25hExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function p25hToken(string $base, string $jar, string $path): string
{
    $page = p25hHttp($base, $jar, 'GET', $path);
    p25hExpect($page['status'] === 200, 'token page ' . $path . ' returned ' . $page['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $page['body'], $match) === 1) {
        return $match[1];
    }

    if (preg_match('/data-csrf="([a-f0-9]{32,})"/', $page['body'], $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException('no CSRF token on ' . $path);
}

function p25hFlash(string $base, string $jar, array $response, string $key): string
{
    $location = p25hHeader($response, 'location');
    $path     = (string) (parse_url($location, PHP_URL_PATH) ?: '/');
    $page     = p25hHttp($base, $jar, 'GET', $path);
    p25hExpect($page['status'] === 200, 'flash page ' . $path . ' returned ' . $page['status']);

    $label = (string) Lang::line($key);
    p25hExpect($label !== '' && $label !== $key, 'unresolved lang key ' . $key);
    p25hExpect(str_contains($page['body'], e($label)), 'flash missing ' . $key . ' (' . $label . ')');

    return $page['body'];
}

function p25hFollow(string $base, string $jar, array $response): array
{
    $location = p25hHeader($response, 'location');
    $path     = (string) (parse_url($location, PHP_URL_PATH) ?: '/');

    return p25hHttp($base, $jar, 'GET', $path);
}

function p25hRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p25hExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p25hUser(string $role, string $label): int
{
    global $emailBase, $password, $userIds;

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p25hRoleId($role), 'اختبار', $label, $emailBase . $label . '@example.test', password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $userIds[] = $id;

    return $id;
}

function p25hCourse(string $slug, string $title, int $instructorId, int $adminId): int
{
    global $courseIds;

    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "1 hour", "100.00", 0, "published", ?, ?, ?)',
        [$title, $slug, 'ملخص ' . $slug, 'وصف ' . $slug, $instructorId, $adminId, $adminId]
    );
    $id = (int) DB::lastInsertId();
    $courseIds[] = $id;

    return $id;
}

function p25hLesson(int $courseId, string $title, int $sort, int $free, int $adminId): int
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?)',
        [$courseId, 'قسم ' . $title, $sort, $adminId, $adminId]
    );
    $sectionId = (int) DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, description_ar, content, content_type,
             sort_order, is_free, is_visible, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, "text", ?, ?, 1, ?, ?)',
        [$courseId, $sectionId, $title, 'وصف ' . $title, 'محتوى الدرس ' . $title, $sort, $free, $adminId, $adminId]
    );

    return (int) DB::lastInsertId();
}

$pdfContent = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n";

try {
    Lang::load('ar');

    $adminId      = p25hUser('admin', 'admin');
    $instructorId = p25hUser('instructor', 'inst');
    $otherInstId  = p25hUser('instructor', 'inst2');
    $studentId    = p25hUser('student', 'student');
    $outsiderId   = p25hUser('student', 'outsider');

    $courseATitle = 'دورة المرحلة 25 ' . $suffix . ' ' . $titleTok;
    $courseBTitle = 'دورة أخرى ' . $suffix;
    $courseASlug  = 'p25-http-a-' . $suffix;
    $courseBSlug  = 'p25-http-b-' . $suffix;
    $courseAId    = p25hCourse($courseASlug, $courseATitle, $instructorId, $adminId);
    $courseBId    = p25hCourse($courseBSlug, $courseBTitle, $otherInstId, $adminId);

    $lessonA1Title = 'درس أول ' . $suffix;
    $lessonA2Title = 'درس ثان ' . $suffix;
    $lessonB1Title = 'درس الكورس الآخر ' . $suffix;
    $lessonA1      = p25hLesson($courseAId, $lessonA1Title, 10, 1, $adminId);
    $lessonA2      = p25hLesson($courseAId, $lessonA2Title, 20, 0, $adminId);
    $lessonB1      = p25hLesson($courseBId, $lessonB1Title, 10, 1, $adminId);

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$studentId, $courseAId]
    );

    $secretTitle = 'واجب سري في كورس آخر ' . $secretTok;
    DB::execute(
        'INSERT INTO nv_assignments (course_id, title_ar, instructions_ar, max_score, due_at, is_published, created_by)
         VALUES (?, ?, ?, 100, NULL, 1, ?)',
        [$courseBId, $secretTitle, 'خاص بكورس آخر', $otherInstId]
    );

    $draftTitle = 'واجب مسودة ' . $draftTok;
    DB::execute(
        'INSERT INTO nv_assignments (course_id, title_ar, instructions_ar, max_score, due_at, is_published, created_by)
         VALUES (?, ?, ?, 100, NULL, 0, ?)',
        [$courseAId, $draftTitle, 'غير منشور', $instructorId]
    );

    $guestJar     = p25hJar('guest');
    $adminJar     = p25hJar('admin');
    $instJar      = p25hJar('inst');
    $otherInstJar = p25hJar('inst2');
    $studentJar   = p25hJar('student');
    $outsiderJar  = p25hJar('outsider');

    p25hLogin($base, $adminJar, $emailBase . 'admin@example.test');
    p25hLogin($base, $instJar, $emailBase . 'inst@example.test');
    p25hLogin($base, $otherInstJar, $emailBase . 'inst2@example.test');
    p25hLogin($base, $studentJar, $emailBase . 'student@example.test');
    p25hLogin($base, $outsiderJar, $emailBase . 'outsider@example.test');

    $cairo      = new DateTimeZone('Africa/Cairo');
    $nowCairo   = new DateTimeImmutable('now', $cairo);
    $futureDate = $nowCairo->modify('+7 days')->format('d/m/Y');
    $pastDate   = $nowCairo->modify('-2 days')->format('d/m/Y');
    $expectedDue = DateTimeImmutable::createFromFormat('d/m/Y H:i', $futureDate . ' 14:30', $cairo)
        ->format('Y-m-d H:i:s');

    $createdTitle = 'واجب المرحلة 25 ' . $suffix . ' <script>alert("p25")</script>';
    $updatedTitle = 'واجب محدث ' . $suffix . ' <script>alert("u")</script>';
    $updatedDesc  = 'وصف محدث ' . $suffix . ' <b>p25</b>';
    $updatedInstr = 'تعليمات محدثة ' . $suffix;

    p25hCheck('route gates, role scoping and workspace form fields', function () use (
        $base, $guestJar, $adminJar, $instJar, $studentJar, $courseAId, $courseATitle,
        $courseBTitle, $lessonA1Title, $lessonA2Title, $lessonB1Title
    ): string {
        $guestAdmin = p25hHttp($base, $guestJar, 'GET', '/ar/admin/assignments');
        p25hExpect($guestAdmin['status'] === 302 && str_contains(p25hHeader($guestAdmin, 'location'), '/login'), 'guest admin assignments ' . $guestAdmin['status']);

        $guestStudent = p25hHttp($base, $guestJar, 'GET', '/ar/student/assignments');
        p25hExpect($guestStudent['status'] === 302, 'guest student assignments ' . $guestStudent['status']);

        p25hExpect(p25hHttp($base, $studentJar, 'GET', '/ar/instructor/assignments')['status'] === 403, 'student reached instructor assignments');
        p25hExpect(p25hHttp($base, $studentJar, 'GET', '/ar/admin/assignments')['status'] === 403, 'student reached admin assignments');
        p25hExpect(p25hHttp($base, $instJar, 'GET', '/ar/admin/assignments')['status'] === 403, 'instructor reached admin assignments');

        $instIndex = p25hHttp($base, $instJar, 'GET', '/ar/instructor/assignments');
        p25hExpect($instIndex['status'] === 200, 'instructor index ' . $instIndex['status']);
        p25hExpect(str_contains(p25hHeader($instIndex, 'x-robots-tag'), 'noindex'), 'instructor index missing noindex header');

        foreach ([
            'data-assign-form',
            'name="deadline_preset"',
            'value="24h"',
            'value="2weeks"',
            'data-deadline-preview',
            'name="lesson_id"',
            'name="resources[]"',
            'name="max_attempts"',
            'name="late_policy"',
            'name="allow_links"',
            'name="description_ar"',
        ] as $needle) {
            p25hExpect(str_contains($instIndex['body'], $needle), 'instructor form missing ' . $needle);
        }

        p25hExpect(str_contains($instIndex['body'], e($courseATitle)), 'own course missing from options');
        p25hExpect(!str_contains($instIndex['body'], e($courseBTitle)), 'foreign course leaked into instructor options');
        p25hExpect(str_contains($instIndex['body'], e($lessonA1Title)) && str_contains($instIndex['body'], e($lessonA2Title)), 'own lessons missing');
        p25hExpect(!str_contains($instIndex['body'], e($lessonB1Title)), 'foreign lesson leaked into instructor options');

        $adminIndex = p25hHttp($base, $adminJar, 'GET', '/ar/admin/assignments');
        p25hExpect($adminIndex['status'] === 200, 'admin index ' . $adminIndex['status']);
        p25hExpect(str_contains($adminIndex['body'], e($courseBTitle)), 'admin index missing other course');

        return 'guest 302, role gates 403, instructor form scoped to own courses';
    });

    p25hCheck('CSRF and server validation reject past deadlines, foreign courses and foreign lessons', function () use (
        $base, $instJar, $courseAId, $courseBId, $lessonB1, $pastDate
    ): string {
        $noToken = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments', [
            'course_id' => (string) $courseAId,
            'title_ar'  => 'بدون رمز',
        ]);
        p25hExpect($noToken['status'] === 419, 'missing CSRF create returned ' . $noToken['status']);

        $token = p25hToken($base, $instJar, '/ar/instructor/assignments');
        $beforeA = (int) DB::scalar('SELECT COUNT(*) FROM nv_assignments WHERE course_id = ?', [$courseAId]);
        $beforeB = (int) DB::scalar('SELECT COUNT(*) FROM nv_assignments WHERE course_id = ?', [$courseBId]);

        $baseFields = [
            '_token'             => $token,
            'course_id'          => (string) $courseAId,
            'title_ar'           => 'واجب تاريخ ماضٍ',
            'instructions_ar'    => 'تعليمات',
            'allowed_types'      => ['pdf'],
            'max_file_mb'        => '1',
            'allow_resubmission' => '1',
            'max_score'          => '100',
            'is_published'       => '1',
            'lesson_id'          => '',
            'deadline_preset'    => 'custom',
            'due_date'           => $pastDate,
            'due_time'           => '10:00',
            'max_attempts'       => '2',
            'late_policy'        => 'allow',
            'allow_text'         => '1',
            'allow_files'        => '1',
            'allow_links'        => '1',
        ];

        $past = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments', $baseFields);
        p25hExpect($past['status'] === 200, 'past deadline status ' . $past['status']);
        p25hExpect(str_contains($past['body'], 'field-error'), 'past deadline field error missing');
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignments WHERE course_id = ?', [$courseAId]) === $beforeA, 'past deadline inserted a row');

        $foreignLesson = $baseFields;
        $foreignLesson['title_ar'] = 'واجب درس أجنبي';
        $foreignLesson['deadline_preset'] = 'none';
        $foreignLesson['lesson_id'] = (string) $lessonB1;
        $badLesson = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments', $foreignLesson);
        p25hExpect($badLesson['status'] === 200, 'foreign lesson status ' . $badLesson['status']);
        p25hExpect(str_contains($badLesson['body'], 'field-error'), 'foreign lesson field error missing');
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignments WHERE course_id = ?', [$courseAId]) === $beforeA, 'foreign lesson inserted a row');

        $foreignCourse = $baseFields;
        $foreignCourse['course_id'] = (string) $courseBId;
        $foreignCourse['deadline_preset'] = 'none';
        $foreignCourse['title_ar'] = 'واجب تعدي كورس';
        $forbidden = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments', $foreignCourse);
        p25hExpect($forbidden['status'] === 403, 'foreign course status ' . $forbidden['status']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignments WHERE course_id = ?', [$courseBId]) === $beforeB, 'foreign course inserted a row');

        return 'CSRF 419, past/foreign lesson 200 inline errors, foreign course 403';
    });

    p25hCheck('multipart create stores workspace fields, custom Cairo deadline and private resource', function () use (
        $base, $instJar, $instructorId, $courseAId, $lessonA1, $futureDate, $expectedDue,
        $createdTitle, $pdfContent, &$assignmentId, &$resourceId
    ): string {
        $token = p25hToken($base, $instJar, '/ar/instructor/assignments');
        $resourceFile = p25hTemp('pdf', $pdfContent);

        $payload = [
            '_token'             => $token,
            'course_id'          => (string) $courseAId,
            'title_ar'           => $createdTitle,
            'description_ar'     => 'وصف الواجب <b>p25</b>',
            'instructions_ar'    => 'التعليمات الخاصة بالواجب ' . $GLOBALS['suffix'],
            'allowed_types[0]'   => 'pdf',
            'max_file_mb'        => '1',
            'allow_resubmission' => '1',
            'max_score'          => '120',
            'is_published'       => '1',
            'lesson_id'          => (string) $lessonA1,
            'deadline_preset'    => 'custom',
            'due_date'           => $futureDate,
            'due_time'           => '14:30',
            'max_attempts'       => '2',
            'late_policy'        => 'allow',
            'allow_text'         => '1',
            'allow_files'        => '1',
            'allow_links'        => '1',
            'resources[0]'       => new CURLFile($resourceFile, 'application/pdf', 'دليل-الواجب.pdf'),
        ];

        $created = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments', $payload, true);
        p25hExpect($created['status'] === 302, 'create status ' . $created['status'] . ' body=' . substr(strip_tags($created['body']), 0, 200));
        p25hExpect((string) parse_url(p25hHeader($created, 'location'), PHP_URL_PATH) === '/ar/instructor/assignments', 'create redirect ' . p25hHeader($created, 'location'));

        $assignmentId = (int) DB::scalar(
            'SELECT MAX(id) FROM nv_assignments WHERE course_id = ? AND title_ar = ?',
            [$courseAId, $createdTitle]
        );
        p25hExpect($assignmentId > 0, 'created assignment row missing');

        $row = DB::fetch('SELECT * FROM nv_assignments WHERE id = ?', [$assignmentId]);
        p25hExpect($row !== null, 'assignment row not found');
        p25hExpect((int) $row['lesson_id'] === $lessonA1, 'lesson_id not stored: ' . (string) $row['lesson_id']);
        p25hExpect((int) $row['max_attempts'] === 2, 'max_attempts not stored');
        p25hExpect((string) $row['late_policy'] === 'allow', 'late_policy not stored');
        p25hExpect((int) $row['allow_text'] === 1 && (int) $row['allow_files'] === 1 && (int) $row['allow_links'] === 1, 'submission type flags not stored');
        p25hExpect((string) $row['due_at'] === $expectedDue, 'custom due_at mismatch: ' . (string) $row['due_at'] . ' expected ' . $expectedDue);
        p25hExpect((string) $row['created_by'] === (string) $instructorId, 'creator mismatch');
        p25hExpect((float) $row['max_score'] === 120.0, 'max_score not stored');

        $resource = DB::fetch('SELECT * FROM nv_assignment_resources WHERE assignment_id = ? ORDER BY id DESC LIMIT 1', [$assignmentId]);
        p25hExpect($resource !== null, 'resource row missing');
        $resourceId = (int) $resource['id'];
        p25hExpect((string) $resource['original_name'] === 'دليل-الواجب.pdf', 'resource original name mismatch: ' . (string) $resource['original_name']);

        $absolute = SubmissionMedia::absolutePath((string) $resource['path']);
        p25hExpect($absolute !== null && is_file($absolute), 'stored resource file missing on disk');
        p25hExpect(!str_starts_with(str_replace('\\', '/', $absolute), rtrim(str_replace('\\', '/', NV_BASE_PATH), '/') . '/public/'), 'resource stored under public web root');

        return 'assignment #' . $assignmentId . ' due ' . $expectedDue . ' + private resource #' . $resourceId;
    });

    p25hCheck('detail page, XSS escaping, ownership and update validation', function () use (
        $base, $adminJar, $instJar, $otherInstJar, $courseAId, $lessonA1, $lessonA1Title,
        $futureDate, $createdTitle, $updatedTitle, $updatedDesc, $updatedInstr,
        &$assignmentId, &$resourceId
    ): string {
        $detail = p25hHttp($base, $instJar, 'GET', '/ar/instructor/assignments/' . $assignmentId);
        p25hExpect($detail['status'] === 200, 'owner detail ' . $detail['status']);
        p25hExpect(str_contains(p25hHeader($detail, 'x-robots-tag'), 'noindex'), 'detail missing noindex header');
        p25hExpect(!str_contains($detail['body'], '<script>alert("p25")</script>'), 'raw create title script rendered');
        p25hExpect(str_contains($detail['body'], e($createdTitle)), 'escaped create title missing');
        p25hExpect(str_contains($detail['body'], e($lessonA1Title)), 'linked lesson title missing');
        p25hExpect(str_contains($detail['body'], e('دليل-الواجب.pdf')), 'resource name missing');
        p25hExpect(str_contains($detail['body'], '/instructor/assignments/' . $assignmentId . '/resources/' . $resourceId . '/delete'), 'resource delete form missing');
        p25hExpect(str_contains($detail['body'], 'admin-assignment-edit-form'), 'edit form missing');
        p25hExpect(str_contains($detail['body'], e(Lang::line('admin.assignments.form.late_allow'))), 'late allow policy summary missing');

        p25hExpect(p25hHttp($base, $otherInstJar, 'GET', '/ar/instructor/assignments/' . $assignmentId)['status'] === 403, 'foreign instructor detail not 403');

        $otherToken = p25hToken($base, $otherInstJar, '/ar/instructor/assignments');
        $foreignUpdate = p25hHttp($base, $otherInstJar, 'POST', '/ar/instructor/assignments/' . $assignmentId, [
            '_token'    => $otherToken,
            'course_id' => (string) $courseAId,
            'title_ar'  => 'تعديل أجنبي',
            'max_score' => '100',
        ]);
        p25hExpect($foreignUpdate['status'] === 403, 'foreign update status ' . $foreignUpdate['status']);
        p25hExpect((string) DB::scalar('SELECT title_ar FROM nv_assignments WHERE id = ?', [$assignmentId]) === $createdTitle, 'foreign update changed row');

        $noToken = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $assignmentId, [
            'course_id' => (string) $courseAId,
            'title_ar'  => 'بدون رمز',
        ]);
        p25hExpect($noToken['status'] === 419, 'missing CSRF update returned ' . $noToken['status']);

        $token = p25hToken($base, $instJar, '/ar/instructor/assignments/' . $assignmentId);
        $updateBase = [
            '_token'             => $token,
            'course_id'          => (string) $courseAId,
            'title_ar'           => $updatedTitle,
            'description_ar'     => $updatedDesc,
            'instructions_ar'    => $updatedInstr,
            'allowed_types'      => ['pdf'],
            'max_file_mb'        => '1',
            'allow_resubmission' => '1',
            'max_score'          => '150',
            'is_published'       => '1',
            'lesson_id'          => (string) $lessonA1,
            'deadline_preset'    => 'custom',
            'due_date'           => $futureDate,
            'due_time'           => '16:45',
            'max_attempts'       => '2',
            'late_policy'        => 'allow',
            'allow_text'         => '1',
            'allow_files'        => '1',
            'allow_links'        => '1',
        ];

        $invalid = $updateBase;
        $invalid['max_attempts'] = '0';
        $badUpdate = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $assignmentId, $invalid);
        p25hExpect($badUpdate['status'] === 200, 'invalid update status ' . $badUpdate['status']);
        p25hExpect(str_contains($badUpdate['body'], 'field-error'), 'invalid update field error missing');
        p25hExpect((string) DB::scalar('SELECT title_ar FROM nv_assignments WHERE id = ?', [$assignmentId]) === $createdTitle, 'invalid update changed title');
        p25hExpect((int) DB::scalar('SELECT max_attempts FROM nv_assignments WHERE id = ?', [$assignmentId]) === 2, 'invalid update changed attempts');

        $updated = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $assignmentId, $updateBase);
        p25hExpect($updated['status'] === 302, 'update status ' . $updated['status']);
        p25hExpect((string) parse_url(p25hHeader($updated, 'location'), PHP_URL_PATH) === '/ar/instructor/assignments/' . $assignmentId, 'update redirect ' . p25hHeader($updated, 'location'));

        $row = DB::fetch('SELECT * FROM nv_assignments WHERE id = ?', [$assignmentId]);
        p25hExpect($row !== null, 'updated row missing');
        p25hExpect((string) $row['title_ar'] === $updatedTitle, 'updated title not stored');
        p25hExpect((string) $row['description_ar'] === $updatedDesc, 'updated description not stored');
        p25hExpect((float) $row['max_score'] === 150.0, 'updated max_score not stored');
        p25hExpect(str_ends_with((string) $row['due_at'], '16:45:00'), 'updated due time not stored: ' . (string) $row['due_at']);

        $adminDetail = p25hHttp($base, $adminJar, 'GET', '/ar/admin/assignments/' . $assignmentId);
        p25hExpect($adminDetail['status'] === 200, 'admin detail ' . $adminDetail['status']);
        p25hExpect(str_contains($adminDetail['body'], e($updatedTitle)), 'admin detail missing updated title');
        p25hExpect(!str_contains($adminDetail['body'], '<script>alert("u")</script>'), 'raw updated script rendered on admin detail');

        return 'ownership 403, validation inline, update persisted with escaped output';
    });

    p25hCheck('course player assignment block isolates courses, highlights linked lesson and gates non-enrolled', function () use (
        $base, $instJar, $adminJar, $studentJar, $outsiderJar, $guestJar, $courseASlug, $courseAId, $lessonA1,
        $lessonA2, $updatedTitle, $secretTitle, $draftTitle, &$assignmentId
    ): string {
        $linkedUrl = '/ar/courses/' . $courseASlug . '/lesson/' . $lessonA1;
        $studentPlayer = p25hHttp($base, $studentJar, 'GET', $linkedUrl);
        p25hExpect($studentPlayer['status'] === 200, 'student player ' . $studentPlayer['status']);
        p25hExpect(str_contains($studentPlayer['body'], 'id="course-assignments"'), 'assignment block missing on player');
        p25hExpect(str_contains($studentPlayer['body'], 'data-course-assignments'), 'assignment list missing for enrolled student');
        p25hExpect(str_contains($studentPlayer['body'], 'data-assignment-id="' . $assignmentId . '"'), 'course assignment missing on player');
        p25hExpect(str_contains($studentPlayer['body'], e($updatedTitle)), 'assignment title missing on player');
        p25hExpect(str_contains($studentPlayer['body'], 'course-assignment-card is-linked'), 'linked lesson highlight missing');
        p25hExpect(str_contains($studentPlayer['body'], e(Lang::line('student.player.assignments_linked'))), 'linked badge text missing');
        $incomplete = str_replace(':count', '1', (string) Lang::line('student.player.assignments_incomplete'));
        p25hExpect(str_contains($studentPlayer['body'], e($incomplete)), 'incomplete count missing');
        p25hExpect(str_contains($studentPlayer['body'], '/student/assignments#assignment-' . $assignmentId), 'assignment action link missing');
        p25hExpect(!str_contains($studentPlayer['body'], e($secretTitle)), 'other course assignment leaked into player');
        p25hExpect(!str_contains($studentPlayer['body'], e($draftTitle)), 'draft assignment leaked into player');
        p25hExpect(!str_contains($studentPlayer['body'], 'assignments?course_id=' . $courseAId), 'student sees manage link');

        $secondPlayer = p25hHttp($base, $studentJar, 'GET', '/ar/courses/' . $courseASlug . '/lesson/' . $lessonA2);
        p25hExpect($secondPlayer['status'] === 200, 'student second lesson player ' . $secondPlayer['status']);
        p25hExpect(str_contains($secondPlayer['body'], 'data-assignment-id="' . $assignmentId . '"'), 'assignment missing on second lesson');
        p25hExpect(!str_contains($secondPlayer['body'], 'course-assignment-card is-linked'), 'linked highlight repeated on unrelated lesson');

        $instPlayer = p25hHttp($base, $instJar, 'GET', $linkedUrl);
        p25hExpect($instPlayer['status'] === 200, 'instructor player ' . $instPlayer['status']);
        p25hExpect(str_contains($instPlayer['body'], '/instructor/assignments?course_id=' . $courseAId), 'instructor manage link missing');
        p25hExpect(!str_contains($instPlayer['body'], 'data-course-assignments'), 'non-enrolled instructor sees student assignment list');

        $adminPlayer = p25hHttp($base, $adminJar, 'GET', $linkedUrl);
        p25hExpect($adminPlayer['status'] === 200, 'admin player ' . $adminPlayer['status']);
        p25hExpect(str_contains($adminPlayer['body'], '/admin/assignments?course_id=' . $courseAId), 'admin manage link missing');

        $outsiderPlayer = p25hHttp($base, $outsiderJar, 'GET', $linkedUrl);
        p25hExpect($outsiderPlayer['status'] === 200, 'outsider preview ' . $outsiderPlayer['status']);
        p25hExpect(!str_contains($outsiderPlayer['body'], 'data-course-assignments'), 'outsider sees assignment list');
        p25hExpect(!str_contains($outsiderPlayer['body'], e($updatedTitle)), 'outsider sees assignment title');
        p25hExpect(str_contains($outsiderPlayer['body'], e(Lang::line('student.player.assignments_enroll_lead'))), 'outsider enroll CTA missing');

        $guestPlayer = p25hHttp($base, $guestJar, 'GET', $linkedUrl);
        p25hExpect($guestPlayer['status'] === 200, 'guest preview ' . $guestPlayer['status']);
        p25hExpect(!str_contains($guestPlayer['body'], 'data-course-assignments'), 'guest sees assignment list');
        p25hExpect(!str_contains($guestPlayer['body'], e($updatedTitle)), 'guest sees assignment title');
        p25hExpect(str_contains($guestPlayer['body'], e(Lang::line('student.player.assignments_guest_lead'))), 'guest sign-in lead missing');

        return 'enrolled list + linked badge + count, other-course/draft excluded, manager links gated';
    });

    p25hCheck('student workspace, ownership and submission validation via HTTP', function () use (
        $base, $studentJar, $outsiderJar, $updatedTitle, $updatedDesc, $updatedInstr, $secretTitle,
        &$assignmentId, &$resourceId
    ): string {
        $page = p25hHttp($base, $studentJar, 'GET', '/ar/student/assignments');
        p25hExpect($page['status'] === 200, 'student workspace ' . $page['status']);
        p25hExpect(str_contains(p25hHeader($page, 'x-robots-tag'), 'noindex'), 'student workspace missing noindex header');
        foreach ([
            e($updatedTitle),
            e($updatedDesc),
            e($updatedInstr),
            'data-assign-student-form',
            'name="text_answer"',
            'name="link_url"',
            'name="files[]"',
            e('دليل-الواجب.pdf'),
            '/assignments/' . $assignmentId . '/resources/' . $resourceId,
            e(Lang::line('student.assignments.submit_confirm')),
        ] as $needle) {
            p25hExpect(str_contains($page['body'], $needle), 'student workspace missing ' . substr($needle, 0, 60));
        }
        p25hExpect(!str_contains($page['body'], e($secretTitle)), 'other course assignment leaked to student');
        p25hExpect(!str_contains($page['body'], e($GLOBALS['draftTitle'])), 'draft assignment leaked to student');

        $outsiderPage = p25hHttp($base, $outsiderJar, 'GET', '/ar/student/assignments');
        p25hExpect($outsiderPage['status'] === 200, 'outsider workspace ' . $outsiderPage['status']);
        p25hExpect(!str_contains($outsiderPage['body'], e($updatedTitle)), 'assignment shown to outsider');
        p25hExpect(str_contains($outsiderPage['body'], e(Lang::line('student.assignments.empty'))), 'outsider empty state missing');

        $outsiderToken = p25hToken($base, $outsiderJar, '/ar/account');
        $foreign = p25hHttp($base, $outsiderJar, 'POST', '/ar/student/assignments/' . $assignmentId . '/submit', [
            '_token'      => $outsiderToken,
            'text_answer' => 'محاولة أجنبية',
        ]);
        p25hExpect($foreign['status'] === 302, 'outsider submit status ' . $foreign['status']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ?', [$assignmentId]) === 0, 'outsider submission inserted');
        p25hFlash($base, $outsiderJar, $foreign, 'student.assignments.flash.not_found');

        $noToken = p25hHttp($base, $studentJar, 'POST', '/ar/student/assignments/' . $assignmentId . '/submit', [
            'text_answer' => 'بدون رمز',
        ]);
        p25hExpect($noToken['status'] === 419, 'student submit missing CSRF returned ' . $noToken['status']);

        $token = p25hToken($base, $studentJar, '/ar/student/assignments');
        $badLink = p25hHttp($base, $studentJar, 'POST', '/ar/student/assignments/' . $assignmentId . '/submit', [
            '_token'      => $token,
            'text_answer' => 'رابط خاطئ',
            'link_url'    => 'ftp://bad.example/file',
        ]);
        p25hExpect($badLink['status'] === 302, 'bad link status ' . $badLink['status']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ?', [$assignmentId]) === 0, 'bad link inserted submission');
        p25hFlash($base, $studentJar, $badLink, 'student.assignments.flash.invalid_link');

        return 'workspace fields/confirm present, isolation enforced, CSRF 419, invalid link flash';
    });

    p25hCheck('student submits text+link+files, hits attempt limit, downloads and deletes latest', function () use (
        $base, $studentJar, $outsiderJar, $guestJar, $studentId, $pdfContent,
        &$assignmentId, &$resourceId
    ): string {
        $token = p25hToken($base, $studentJar, '/ar/student/assignments');
        $pdf1 = p25hTemp('pdf', $pdfContent . "% p25h attempt 1\n");
        $pdf2 = p25hTemp('pdf', $pdfContent . "% p25h attempt 2\n");
        $pdf3 = p25hTemp('pdf', $pdfContent . "% p25h attempt 3\n");

        $first = p25hHttp($base, $studentJar, 'POST', '/ar/student/assignments/' . $assignmentId . '/submit', [
            '_token'      => $token,
            'text_answer' => 'نص الإجابة الأولى ' . $GLOBALS['suffix'],
            'link_url'    => 'https://example.test/work/' . $GLOBALS['suffix'],
            'files[0]'    => new CURLFile($pdf1, 'application/pdf', 'إجابة-الأولى.pdf'),
        ], true);
        p25hExpect($first['status'] === 302, 'submit attempt 1 status ' . $first['status']);
        p25hExpect(str_contains(p25hHeader($first, 'location'), '/student/assignments#assignment-' . $assignmentId), 'submit redirect ' . p25hHeader($first, 'location'));
        p25hFlash($base, $studentJar, $first, 'student.assignments.flash.submitted');

        $sub1 = DB::fetch(
            'SELECT * FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ? ORDER BY attempt_no ASC LIMIT 1',
            [$assignmentId, $studentId]
        );
        p25hExpect($sub1 !== null, 'attempt 1 row missing');
        $sub1Id = (int) $sub1['id'];
        p25hExpect((int) $sub1['attempt_no'] === 1, 'attempt 1 number mismatch');
        p25hExpect((string) $sub1['status'] === 'submitted', 'attempt 1 status ' . (string) $sub1['status']);
        p25hExpect((string) $sub1['text_answer'] === 'نص الإجابة الأولى ' . $GLOBALS['suffix'], 'attempt 1 text mismatch');
        p25hExpect(str_starts_with((string) $sub1['link_url'], 'https://example.test/work/'), 'attempt 1 link mismatch');
        p25hExpect((int) ($sub1['is_late'] ?? 0) === 0, 'attempt 1 unexpectedly late');

        $file1 = DB::fetch('SELECT * FROM nv_assignment_files WHERE submission_id = ? ORDER BY id DESC LIMIT 1', [$sub1Id]);
        p25hExpect($file1 !== null, 'attempt 1 file row missing');
        $file1Id = (int) $file1['id'];
        p25hExpect((string) $file1['original_name'] === 'إجابة-الأولى.pdf', 'file name mismatch: ' . (string) $file1['original_name']);
        $file1Abs = SubmissionMedia::absolutePath((string) $file1['path']);
        p25hExpect($file1Abs !== null && is_file($file1Abs), 'attempt 1 stored file missing');
        p25hExpect(!str_starts_with(str_replace('\\', '/', $file1Abs), rtrim(str_replace('\\', '/', NV_BASE_PATH), '/') . '/public/'), 'submission stored under web root');

        $second = p25hHttp($base, $studentJar, 'POST', '/ar/student/assignments/' . $assignmentId . '/submit', [
            '_token'      => $token,
            'text_answer' => 'نص المحاولة الثانية',
            'files[0]'    => new CURLFile($pdf2, 'application/pdf', 'إجابة-الثانية.pdf'),
        ], true);
        p25hExpect($second['status'] === 302, 'submit attempt 2 status ' . $second['status']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?', [$assignmentId, $studentId]) === 2, 'attempt 2 not stored');

        $sub2 = DB::fetch(
            'SELECT * FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ? AND attempt_no = 2',
            [$assignmentId, $studentId]
        );
        p25hExpect($sub2 !== null, 'attempt 2 row missing');
        $sub2Id = (int) $sub2['id'];
        $file2 = DB::fetch('SELECT * FROM nv_assignment_files WHERE submission_id = ? ORDER BY id DESC LIMIT 1', [$sub2Id]);
        p25hExpect($file2 !== null, 'attempt 2 file row missing');
        $file2Abs = (string) SubmissionMedia::absolutePath((string) $file2['path']);
        p25hExpect(is_file($file2Abs), 'attempt 2 file missing on disk');

        $third = p25hHttp($base, $studentJar, 'POST', '/ar/student/assignments/' . $assignmentId . '/submit', [
            '_token'      => $token,
            'text_answer' => 'محاولة ثالثة',
        ]);
        p25hExpect($third['status'] === 302, 'attempt 3 status ' . $third['status']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ?', [$assignmentId]) === 2, 'third attempt was stored');
        p25hFlash($base, $studentJar, $third, 'student.assignments.flash.too_many_attempts');

        $page = p25hHttp($base, $studentJar, 'GET', '/ar/student/assignments');
        p25hExpect($page['status'] === 200, 'student page after submit ' . $page['status']);
        p25hExpect(str_contains($page['body'], '/student/submissions/' . $file1Id), 'student page missing submission download link');
        p25hExpect(str_contains($page['body'], '/student/assignments/submissions/' . $sub2Id . '/delete'), 'student page missing latest delete action');
        p25hExpect(str_contains($page['body'], e('نص الإجابة الأولى ' . $GLOBALS['suffix'])), 'student page missing attempt text');

        $ownFile = p25hHttp($base, $studentJar, 'GET', '/ar/student/submissions/' . $file1Id);
        p25hExpect($ownFile['status'] === 200, 'owner file download ' . $ownFile['status']);
        p25hExpect(str_contains($ownFile['body'], '%PDF-1.4'), 'downloaded file content missing');
        p25hExpect(str_contains(strtolower(p25hHeader($ownFile, 'content-type')), 'application/pdf'), 'downloaded file content type');
        p25hExpect(str_contains(p25hHeader($ownFile, 'cache-control'), 'no-store'), 'file response cache header missing');
        p25hExpect(str_contains(p25hHeader($ownFile, 'x-robots-tag'), 'noindex'), 'file response robots header missing');

        p25hExpect(p25hHttp($base, $outsiderJar, 'GET', '/ar/student/submissions/' . $file1Id)['status'] === 404, 'outsider downloaded submission file');
        p25hExpect(p25hHttp($base, $outsiderJar, 'GET', '/ar/assignments/' . $assignmentId . '/resources/' . $resourceId)['status'] === 404, 'outsider downloaded resource');
        $guestRes = p25hHttp($base, $guestJar, 'GET', '/ar/assignments/' . $assignmentId . '/resources/' . $resourceId);
        p25hExpect($guestRes['status'] === 302 && str_contains(p25hHeader($guestRes, 'location'), '/login'), 'guest resource status ' . $guestRes['status']);
        $studentRes = p25hHttp($base, $studentJar, 'GET', '/ar/assignments/' . $assignmentId . '/resources/' . $resourceId);
        p25hExpect($studentRes['status'] === 200 && str_contains($studentRes['body'], '%PDF-1.4'), 'enrolled student resource download failed');

        $delete = p25hHttp($base, $studentJar, 'POST', '/ar/student/assignments/submissions/' . $sub2Id . '/delete', [
            '_token' => $token,
        ]);
        p25hExpect($delete['status'] === 302, 'delete latest status ' . $delete['status']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE id = ?', [$sub2Id]) === 0, 'deleted submission row remains');
        clearstatcache(true, $file2Abs);
        p25hExpect(!is_file($file2Abs), 'deleted submission file remains on disk');
        p25hExpect(p25hHttp($base, $studentJar, 'GET', '/ar/student/submissions/' . (int) $file2['id'])['status'] === 404, 'deleted submission file still served');

        $retry = p25hHttp($base, $studentJar, 'POST', '/ar/student/assignments/' . $assignmentId . '/submit', [
            '_token'      => $token,
            'text_answer' => 'المحاولة الثانية المعدلة ' . $GLOBALS['suffix'],
            'files[0]'    => new CURLFile($pdf3, 'application/pdf', 'إجابة-معدلة.pdf'),
        ], true);
        p25hExpect($retry['status'] === 302, 'resubmit after delete status ' . $retry['status']);
        $newSub2 = DB::fetch(
            'SELECT * FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ? ORDER BY attempt_no DESC LIMIT 1',
            [$assignmentId, $studentId]
        );
        p25hExpect($newSub2 !== null, 'resubmitted attempt row missing');
        p25hExpect((int) $newSub2['attempt_no'] === 2, 'resubmission attempt number ' . (string) $newSub2['attempt_no']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?', [$assignmentId, $studentId]) === 2, 'resubmission total attempts mismatch');

        $GLOBALS['sub1Id']  = $sub1Id;
        $GLOBALS['sub2Id']  = (int) $newSub2['id'];

        return 'attempt 1+2 stored privately, third blocked, owner download, delete latest removes row+file, resubmit ok';
    });

    p25hCheck('grading, review, resubmission, invalid grade and admin view via HTTP', function () use (
        $base, $adminJar, $instJar, $studentJar, $studentId, &$assignmentId
    ): string {
        $sub1Id = (int) ($GLOBALS['sub1Id'] ?? 0);
        $sub2Id = (int) ($GLOBALS['sub2Id'] ?? 0);
        p25hExpect($sub1Id > 0 && $sub2Id > 0, 'submission ids missing');

        $token = p25hToken($base, $instJar, '/ar/instructor/assignments/' . $assignmentId);
        $grade = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $assignmentId . '/submissions/' . $sub1Id . '/grade', [
            '_token'   => $token,
            'score'    => '90',
            'feedback' => 'عمل جيد ' . $GLOBALS['suffix'],
        ]);
        p25hExpect($grade['status'] === 302, 'grade status ' . $grade['status']);
        $graded = DB::fetch('SELECT * FROM nv_assignment_submissions WHERE id = ?', [$sub1Id]);
        p25hExpect($graded !== null && (string) $graded['status'] === 'graded', 'attempt 1 not graded');
        p25hExpect((float) $graded['score'] === 90.0, 'attempt 1 score mismatch: ' . (string) $graded['score']);

        $invalidGrade = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $assignmentId . '/submissions/' . $sub1Id . '/grade', [
            '_token' => $token,
            'score'  => '999',
        ]);
        p25hExpect($invalidGrade['status'] === 302, 'invalid grade status ' . $invalidGrade['status']);
        p25hExpect((float) DB::scalar('SELECT score FROM nv_assignment_submissions WHERE id = ?', [$sub1Id]) === 90.0, 'invalid grade changed score');

        $studentPage = p25hHttp($base, $studentJar, 'GET', '/ar/student/assignments');
        p25hExpect($studentPage['status'] === 200, 'student page after grade ' . $studentPage['status']);
        p25hExpect(str_contains($studentPage['body'], e('عمل جيد ' . $GLOBALS['suffix'])), 'grading feedback missing for student');
        p25hExpect(str_contains($studentPage['body'], '90'), 'best grade missing for student');

        $studentToken = p25hToken($base, $studentJar, '/ar/student/assignments');
        $deleteGradedLatest = p25hHttp($base, $studentJar, 'POST', '/ar/student/assignments/submissions/' . $sub1Id . '/delete', [
            '_token' => $studentToken,
        ]);
        p25hExpect($deleteGradedLatest['status'] === 302, 'delete graded status ' . $deleteGradedLatest['status']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE id = ?', [$sub1Id]) === 1, 'graded submission was deleted');
        $afterDelete = p25hFollow($base, $studentJar, $deleteGradedLatest);
        $flashLocked = e((string) Lang::line('student.assignments.flash.graded_locked'));
        $flashLatest = e((string) Lang::line('student.assignments.flash.not_latest'));
        p25hExpect(
            str_contains($afterDelete['body'], $flashLocked) || str_contains($afterDelete['body'], $flashLatest),
            'delete graded did not flash lock message'
        );

        $review = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $assignmentId . '/submissions/' . $sub2Id . '/review', [
            '_token' => $token,
        ]);
        p25hExpect($review['status'] === 302, 'review status ' . $review['status']);
        p25hExpect((string) DB::scalar('SELECT status FROM nv_assignment_submissions WHERE id = ?', [$sub2Id]) === 'under_review', 'review status not stored');
        p25hFlash($base, $instJar, $review, 'admin.assignments.flash.under_review');

        $resubmit = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $assignmentId . '/submissions/' . $sub2Id . '/resubmission', [
            '_token'   => $token,
            'feedback' => 'أعد التسليم ' . $GLOBALS['suffix'],
        ]);
        p25hExpect($resubmit['status'] === 302, 'resubmission status ' . $resubmit['status']);
        p25hExpect((string) DB::scalar('SELECT status FROM nv_assignment_submissions WHERE id = ?', [$sub2Id]) === 'resubmission_requested', 'resubmission status not stored');
        p25hFlash($base, $instJar, $resubmit, 'admin.assignments.flash.resubmission_requested');

        $detail = p25hHttp($base, $instJar, 'GET', '/ar/instructor/assignments/' . $assignmentId);
        p25hExpect($detail['status'] === 200, 'instructor detail after actions ' . $detail['status']);
        p25hExpect(str_contains($detail['body'], e('عمل جيد ' . $GLOBALS['suffix'])), 'detail missing feedback');
        p25hExpect(str_contains($detail['body'], e(Lang::line('admin.assignments.workflow.resubmission_requested'))), 'detail missing resubmission status label');

        $adminDetail = p25hHttp($base, $adminJar, 'GET', '/ar/admin/assignments/' . $assignmentId);
        p25hExpect($adminDetail['status'] === 200, 'admin detail ' . $adminDetail['status']);
        p25hExpect(str_contains($adminDetail['body'], e('عمل جيد ' . $GLOBALS['suffix'])), 'admin detail missing submission feedback');

        $list = p25hHttp($base, $instJar, 'GET', '/ar/instructor/assignments?course_id=' . $GLOBALS['courseAId'] . '&q=' . rawurlencode('محدث'));
        p25hExpect($list['status'] === 200, 'filtered instructor list ' . $list['status']);
        p25hExpect(str_contains($list['body'], e('واجب محدث ' . $GLOBALS['suffix'])), 'filtered list missing assignment');

        $studentAfter = p25hHttp($base, $studentJar, 'GET', '/ar/student/assignments');
        p25hExpect(str_contains($studentAfter['body'], e(Lang::line('student.assignments.workflow.resubmission_requested'))), 'student page missing resubmission-requested status');
        p25hExpect(str_contains($studentAfter['body'], e('أعد التسليم ' . $GLOBALS['suffix'])), 'student page missing resubmission feedback');

        return 'grade 90 persisted, invalid grade rejected, review -> under_review, resubmission -> requested, feed visible';
    });

    p25hCheck('resource delete route enforces ownership and removes private file', function () use (
        $base, $instJar, $otherInstJar, $studentJar, &$assignmentId, &$resourceId
    ): string {
        $row = DB::fetch('SELECT * FROM nv_assignment_resources WHERE id = ?', [$resourceId]);
        p25hExpect($row !== null, 'resource row missing before delete');
        $resourceAbs = (string) SubmissionMedia::absolutePath((string) $row['path']);
        p25hExpect(is_file($resourceAbs), 'resource file missing before delete');

        $otherToken = p25hToken($base, $otherInstJar, '/ar/instructor/assignments');
        $foreignDelete = p25hHttp($base, $otherInstJar, 'POST', '/ar/instructor/assignments/' . $assignmentId . '/resources/' . $resourceId . '/delete', [
            '_token' => $otherToken,
        ]);
        p25hExpect($foreignDelete['status'] === 302, 'foreign resource delete status ' . $foreignDelete['status']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_resources WHERE id = ?', [$resourceId]) === 1, 'foreign delete removed resource');

        $noToken = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $assignmentId . '/resources/' . $resourceId . '/delete', []);
        p25hExpect($noToken['status'] === 419, 'resource delete missing CSRF returned ' . $noToken['status']);

        $token = p25hToken($base, $instJar, '/ar/instructor/assignments/' . $assignmentId);
        $delete = p25hHttp($base, $instJar, 'POST', '/ar/instructor/assignments/' . $assignmentId . '/resources/' . $resourceId . '/delete', [
            '_token' => $token,
        ]);
        p25hExpect($delete['status'] === 302, 'owner resource delete status ' . $delete['status']);
        p25hExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_resources WHERE id = ?', [$resourceId]) === 0, 'resource row remains');
        clearstatcache(true, $resourceAbs);
        p25hExpect(!is_file($resourceAbs), 'resource file remains on disk');
        p25hExpect(p25hHttp($base, $studentJar, 'GET', '/ar/assignments/' . $assignmentId . '/resources/' . $resourceId)['status'] === 404, 'deleted resource still served');

        return 'foreign delete denied, CSRF 419, owner delete removes row + private file';
    });
} finally {
    $courseIds = array_values(array_filter(array_map('intval', $courseIds)));

    if ($courseIds !== []) {
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
        $relativeFiles = [];

        try {
            $relativeFiles = array_merge(
                $relativeFiles,
                array_column(DB::fetchAll(
                    'SELECT r.path FROM nv_assignment_resources r
                     INNER JOIN nv_assignments a ON a.id = r.assignment_id
                     WHERE a.course_id IN (' . $placeholders . ')',
                    $courseIds
                ), 'path'),
                array_column(DB::fetchAll(
                    'SELECT f.path FROM nv_assignment_files f
                     INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id
                     INNER JOIN nv_assignments a ON a.id = s.assignment_id
                     WHERE a.course_id IN (' . $placeholders . ')',
                    $courseIds
                ), 'path')
            );
        } catch (Throwable $ignored) {
        }

        foreach ($relativeFiles as $relative) {
            try {
                $absolute = SubmissionMedia::absolutePath((string) $relative);
                if ($absolute !== null && is_file($absolute)) {
                    @unlink($absolute);
                }
            } catch (Throwable $ignored) {
            }
        }

        foreach ($courseIds as $courseIdToClean) {
            try { DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseIdToClean]); } catch (Throwable $ignored) {}
        }
    }

    if ($userIds !== []) {
        try {
            DB::execute(
                'DELETE FROM nv_notifications WHERE user_id IN ('
                . implode(',', array_fill(0, count($userIds), '?')) . ')',
                $userIds
            );
        } catch (Throwable $ignored) {}

        try {
            DB::execute(
                'DELETE FROM nv_activity_log WHERE actor_user_id IN ('
                . implode(',', array_fill(0, count($userIds), '?')) . ')',
                $userIds
            );
        } catch (Throwable $ignored) {}
    }

    try { DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase25.http.%@example.test'"); } catch (Throwable $ignored) {}
    try { DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase25.http.%'"); } catch (Throwable $ignored) {}

    foreach ($jars as $jar) {
        @unlink($jar);
    }

    foreach ($tempFiles as $tempFile) {
        @unlink($tempFile);
    }
}

$passed = 0;
$failed = 0;
echo "Novavix Academy — Phase 25 Assignments HTTP suite\n";
echo str_repeat('-', 72) . "\n";
foreach ($results as $row) {
    if ($row['ok']) {
        $passed++;
        echo "[PASS] {$row['name']}" . ($row['detail'] !== '' ? " — {$row['detail']}" : '') . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$row['name']} — {$row['detail']}\n";
    }
}
echo str_repeat('-', 72) . "\n";
echo "Phase 25 Assignments HTTP: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
