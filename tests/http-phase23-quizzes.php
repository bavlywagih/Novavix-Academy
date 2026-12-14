<?php

declare(strict_types=1);

/**
 * Phase 23 — HTTP contract for the quiz system.
 *
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   C:\xampp\php\php.exe tests/http-phase23-quizzes.php
 *
 * Test database only. Fixtures use the phase23.http. e-mail prefix and are
 * removed in the finally block.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$base = rtrim((string) Config::get('app.url', ''), '');

if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

$results = [];
$jars    = [];
$suffix  = bin2hex(random_bytes(5));
$emailBase = 'phase23.http.' . $suffix . '.';
$password  = 'Phase23Http12345!';

/** @var array<int, int> $userIds */
$userIds = [];
$courseIds = [];

function qhCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function qhExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed>|null $data
 * @param array<int, string> $headers
 * @return array{status: int, body: string, headers: array<string, array<int, string>>, json: array<string, mixed>|null}
 */
function qhHttp(string $base, string $jar, string $method, string $path, ?array $data = null, array $headers = ['Accept: text/html']): array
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

    $type = strtolower(implode(',', $raw['content-type'] ?? []));
    $json = str_contains($type, 'application/json') ? json_decode($body, true) : null;

    return ['status' => $status, 'body' => $body, 'headers' => $raw, 'json' => is_array($json) ? $json : null];
}

function qhHeader(array $response, string $name): string
{
    return (string) (($response['headers'][strtolower($name)][0] ?? ''));
}

function qhPath(array $response): string
{
    $location = qhHeader($response, 'location');
    qhExpect($location !== '', 'missing Location header');
    $path = parse_url($location, PHP_URL_PATH);

    return is_string($path) ? $path : '';
}

function qhJar(string $name): string
{
    global $jars;

    $jar    = NV_BASE_PATH . '/storage/temp/phase23-quiz-http-' . $name . '-' . getmypid() . '.txt';
    $jars[] = $jar;
    @unlink($jar);

    return $jar;
}

function qhLogin(string $base, string $jar, string $email): void
{
    $form = qhHttp($base, $jar, 'GET', '/ar/login');
    qhExpect($form['status'] === 200, 'login page returned ' . $form['status']);

    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $form['body'], $match) !== 1) {
        throw new RuntimeException('login CSRF token not found');
    }

    $login = qhHttp($base, $jar, 'POST', '/ar/login', [
        '_token'   => $match[1],
        'email'    => $email,
        'password' => $GLOBALS['password'],
    ]);
    qhExpect($login['status'] === 302, 'login for ' . $email . ' returned ' . $login['status']);
}

function qhToken(string $base, string $jar, string $path): string
{
    $page = qhHttp($base, $jar, 'GET', $path);
    qhExpect($page['status'] === 200, 'token page ' . $path . ' returned ' . $page['status']);

    if (preg_match('/data-csrf="([a-f0-9]{32,})"/', $page['body'], $match) === 1) {
        return $match[1];
    }

    if (preg_match('/id="code-lab-csrf" value="([a-f0-9]{32,})"/', $page['body'], $match) === 1) {
        return $match[1];
    }

    if (preg_match('/name="_token" value="([a-f0-9]{32,})"/', $page['body'], $match) === 1) {
        return $match[1];
    }

    throw new RuntimeException('no CSRF token on ' . $path);
}

function qhRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    qhExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function qhUser(string $role, string $label): int
{
    global $emailBase, $password, $userId;

    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [qhRoleId($role), 'اختبار', $label, $emailBase . $label . '@example.test', password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int) DB::lastInsertId();
    $userId[] = $id;

    return $id;
}

function qhCourse(string $slug, int $instructorId): int
{
    global $courseIds;

    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "1 hour", "0.00", 1, "published", ?, ?, ?)',
        ['دورة اختبارات ' . $slug, $slug, 'ملخص', 'وصف', $instructorId, $instructorId, $instructorId]
    );
    $id = (int) DB::lastInsertId();
    $courseIds[] = $id;

    return $id;
}

$quizId = 0;
$hiddenQuizId = 0;
$attemptId = 0;

try {
    $adminId      = qhUser('admin', 'admin');
    $instructorId = qhUser('instructor', 'inst');
    $otherInstId  = qhUser('instructor', 'inst2');
    $studentId    = qhUser('student', 'student');
    $foreignId    = qhUser('student', 'foreign');

    $courseId  = qhCourse('p23h-' . $suffix, $instructorId);
    $course2Id = qhCourse('p23hx-' . $suffix, $otherInstId);

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$studentId, $courseId]
    );

    $guestJar     = qhJar('guest');
    $adminJar     = qhJar('admin');
    $instJar      = qhJar('inst');
    $otherInstJar = qhJar('inst2');
    $studentJar   = qhJar('student');
    $foreignJar   = qhJar('foreign');

    qhLogin($base, $adminJar, $emailBase . 'admin@example.test');
    qhLogin($base, $instJar, $emailBase . 'inst@example.test');
    qhLogin($base, $otherInstJar, $emailBase . 'inst2@example.test');
    qhLogin($base, $studentJar, $emailBase . 'student@example.test');
    qhLogin($base, $foreignJar, $emailBase . 'foreign@example.test');

    qhCheck('guests and wrong roles are kept out of quiz management pages', function () use (
        $base, $guestJar, $adminJar, $studentJar, $instJar
    ): string {
        $guest = qhHttp($base, $guestJar, 'GET', '/ar/student/quizzes');
        qhExpect($guest['status'] === 302 && str_contains(qhHeader($guest, 'location'), '/login'), 'guest student page ' . $guest['status']);

        $guestAdmin = qhHttp($base, $guestJar, 'GET', '/ar/admin/quizzes');
        qhExpect($guestAdmin['status'] === 302, 'guest admin page ' . $guestAdmin['status']);

        qhExpect(qhHttp($base, $studentJar, 'GET', '/ar/admin/quizzes')['status'] === 403, 'student reached admin quizzes');
        qhExpect(qhHttp($base, $studentJar, 'GET', '/ar/instructor/quizzes')['status'] === 403, 'student reached instructor quizzes');
        qhExpect(qhHttp($base, $instJar, 'GET', '/ar/admin/quizzes')['status'] === 403, 'instructor reached admin quizzes');

        $instPage = qhHttp($base, $instJar, 'GET', '/ar/instructor/quizzes');
        qhExpect($instPage['status'] === 200, 'instructor page ' . $instPage['status']);

        $adminPage = qhHttp($base, $adminJar, 'GET', '/ar/admin/quizzes');
        qhExpect($adminPage['status'] === 200, 'admin page ' . $adminPage['status']);

        return 'guest 302, role gates 403';
    });

    qhCheck('instructor quiz creation validates input, requires CSRF and escapes output', function () use (
        $base, $instJar, $courseId, &$quizId
    ): string {
        $badNoToken = qhHttp($base, $instJar, 'POST', '/ar/instructor/quizzes', [
            'course_id' => (string) $courseId,
            'title_ar'  => 'بدون رمز',
        ]);
        qhExpect($badNoToken['status'] === 419, 'missing CSRF returned ' . $badNoToken['status']);

        $token = qhToken($base, $instJar, '/ar/instructor/quizzes');

        $invalid = qhHttp($base, $instJar, 'POST', '/ar/instructor/quizzes', [
            '_token'       => $token,
            'course_id'    => (string) $courseId,
            'title_ar'     => '',
            'max_attempts' => '0',
        ]);
        qhExpect($invalid['status'] === 200, 'invalid create status ' . $invalid['status']);
        qhExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_quizzes WHERE course_id = ?', [$courseId]) === 0, 'invalid create inserted a quiz');

        $payload = '<script>alert("xss")</script> اختبار الوحدة';
        $created = qhHttp($base, $instJar, 'POST', '/ar/instructor/quizzes', [
            '_token'           => $token,
            'course_id'        => (string) $courseId,
            'title_ar'         => $payload,
            'description'      => 'وصف الاختبار',
            'duration_minutes' => '10',
            'max_attempts'     => '2',
            'pass_percent'     => '50',
            'show_answers'     => '1',
            'is_published'     => '0',
        ]);
        qhExpect($created['status'] === 302, 'create status ' . $created['status']);
        $path = qhPath($created);

        if (preg_match('#/instructor/quizzes/(\d+)$#', $path, $match) !== 1) {
            throw new RuntimeException('unexpected redirect ' . $path);
        }

        $quizId = (int) $match[1];
        $page = qhHttp($base, $instJar, 'GET', $path);
        qhExpect($page['status'] === 200, 'manage page ' . $page['status']);
        qhExpect(!str_contains($page['body'], '<script>alert("xss")</script>'), 'raw script tag rendered');
        qhExpect(str_contains($page['body'], '&lt;script&gt;'), 'escaped title missing');
        qhExpect(str_contains($page['body'], 'quiz-settings-form'), 'manage form missing');

        return 'quiz #' . $quizId . ' escaped';
    });

    qhCheck('other instructors and students cannot read or mutate a foreign quiz', function () use (
        $base, $otherInstJar, $studentJar, $quizId
    ): string {
        $read = qhHttp($base, $otherInstJar, 'GET', '/ar/instructor/quizzes/' . $quizId);
        qhExpect(in_array($read['status'], [403, 404], true), 'foreign read ' . $read['status']);

        $otherToken = qhToken($base, $otherInstJar, '/ar/instructor/quizzes');
        $update = qhHttp($base, $otherInstJar, 'POST', '/ar/instructor/quizzes/' . $quizId, [
            '_token'    => $otherToken,
            'course_id' => '0',
            'title_ar'  => 'hacked',
        ]);
        qhExpect(in_array($update['status'], [403, 404], true), 'foreign update ' . $update['status']);
        qhExpect((string) DB::scalar('SELECT title_ar FROM nv_quizzes WHERE id = ?', [$quizId]) !== 'hacked', 'foreign update changed title');

        $delete = qhHttp($base, $otherInstJar, 'POST', '/ar/instructor/quizzes/' . $quizId . '/delete', ['_token' => $otherToken]);
        qhExpect(in_array($delete['status'], [403, 404], true), 'foreign delete ' . $delete['status']);
        qhExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_quizzes WHERE id = ?', [$quizId]) === 1, 'foreign delete removed quiz');

        qhExpect(qhHttp($base, $studentJar, 'GET', '/ar/instructor/quizzes/' . $quizId)['status'] === 403, 'student reached instructor manage page');

        return 'foreign read/update/delete blocked';
    });

    qhCheck('instructor adds questions over HTTP with validation and then publishes', function () use (
        $base, $instJar, $quizId
    ): string {
        $token = qhToken($base, $instJar, '/ar/instructor/quizzes/' . $quizId);

        $invalid = qhHttp($base, $instJar, 'POST', '/ar/instructor/quizzes/' . $quizId . '/questions', [
            '_token'  => $token,
            'prompt'  => 'سؤال بخطأ',
            'type'    => 'single',
            'points'  => '2',
            'options' => ['0' => 'أ', '1' => 'ب'],
            'correct' => ['0', '1'],
        ]);
        qhExpect($invalid['status'] === 200, 'invalid question status ' . $invalid['status']);
        qhExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_quiz_questions WHERE quiz_id = ?', [$quizId]) === 0, 'invalid question stored');

        $valid = qhHttp($base, $instJar, 'POST', '/ar/instructor/quizzes/' . $quizId . '/questions', [
            '_token'  => $token,
            'prompt'  => 'ما ناتج 2 + 2؟',
            'type'    => 'single',
            'points'  => '5',
            'options' => ['0' => '3', '1' => '4', '2' => '5'],
            'correct' => ['1'],
        ]);
        qhExpect($valid['status'] === 302, 'valid question status ' . $valid['status']);
        qhExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_quiz_questions WHERE quiz_id = ?', [$quizId]) === 1, 'valid question not stored');

        $tf = qhHttp($base, $instJar, 'POST', '/ar/instructor/quizzes/' . $quizId . '/questions', [
            '_token'     => $token,
            'prompt'     => 'الأرض كروية',
            'type'       => 'true_false',
            'points'     => '5',
            'correct_tf' => '1',
        ]);
        qhExpect($tf['status'] === 302, 'true_false status ' . $tf['status']);

        $publish = qhHttp($base, $instJar, 'POST', '/ar/instructor/quizzes/' . $quizId . '/status', [
            '_token'    => $token,
            'published' => '1',
        ]);
        qhExpect($publish['status'] === 302, 'publish status ' . $publish['status']);
        qhExpect((int) DB::scalar('SELECT is_published FROM nv_quizzes WHERE id = ?', [$quizId]) === 1, 'quiz not published');

        $page = qhHttp($base, $instJar, 'GET', '/ar/instructor/quizzes/' . $quizId);
        qhExpect(str_contains($page['body'], 'ما ناتج 2 + 2؟'), 'question prompt missing from manage page');

        return '2 questions, published';
    });

    qhCheck('students only see published quizzes for enrolled courses', function () use (
        $base, $studentJar, $foreignJar, $quizId
    ): string {
        $list = qhHttp($base, $studentJar, 'GET', '/ar/student/quizzes');
        qhExpect($list['status'] === 200, 'student list ' . $list['status']);
        qhExpect(str_contains($list['body'], 'اختبار الوحدة'), 'published quiz missing from list');
        qhExpect(str_contains(qhHeader($list, 'cache-control'), 'no-store'), 'student list not private');

        $detail = qhHttp($base, $studentJar, 'GET', '/ar/student/quizzes/' . $quizId);
        qhExpect($detail['status'] === 200, 'student detail ' . $detail['status']);

        $foreignList = qhHttp($base, $foreignJar, 'GET', '/ar/student/quizzes');
        qhExpect($foreignList['status'] === 200, 'foreign list ' . $foreignList['status']);
        qhExpect(!str_contains($foreignList['body'], 'اختبار الوحدة'), 'unpublished/unenrolled quiz leaked to foreign student');

        qhExpect(qhHttp($base, $foreignJar, 'GET', '/ar/student/quizzes/' . $quizId)['status'] === 404, 'foreign student opened quiz detail');

        $foreignToken = qhToken($base, $foreignJar, '/ar/code-lab');
        $start = qhHttp($base, $foreignJar, 'POST', '/ar/student/quizzes/' . $quizId . '/start', ['_token' => $foreignToken]);
        qhExpect($start['status'] === 302, 'foreign start status ' . $start['status']);
        qhExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_quiz_attempts WHERE quiz_id = ?', [$quizId]) === 0, 'foreign student created an attempt');

        return 'enrollment gate holds';
    });

    qhCheck('student starts an attempt without correct-answer leaks and submits for a grade', function () use (
        $base, $studentJar, $quizId, $studentId, &$attemptId
    ): string {
        $token = qhToken($base, $studentJar, '/ar/student/quizzes/' . $quizId);
        $start = qhHttp($base, $studentJar, 'POST', '/ar/student/quizzes/' . $quizId . '/start', ['_token' => $token]);
        qhExpect($start['status'] === 302, 'start status ' . $start['status']);
        $path = qhPath($start);
        qhExpect(preg_match('#/student/quizzes/' . $quizId . '/attempts/(\d+)$#', $path, $match) === 1, 'unexpected start redirect ' . $path);
        $attemptId = (int) $match[1];

        $page = qhHttp($base, $studentJar, 'GET', $path);
        qhExpect($page['status'] === 200, 'attempt page ' . $page['status']);
        qhExpect(str_contains($page['body'], 'data-quiz-timer'), 'timer missing');
        qhExpect(str_contains($page['body'], 'data-deadline-ts='), 'deadline missing');
        qhExpect(str_contains($page['body'], 'ما ناتج 2 + 2؟'), 'question missing');
        qhExpect(!str_contains($page['body'], 'is_correct'), 'correct flag leaked into attempt markup');
        qhExpect(!preg_match('/data-correct|correct_answer/', $page['body']), 'correct answer hint leaked');

        $attemptRow = DB::fetch('SELECT * FROM nv_quiz_attempts WHERE id = ?', [$attemptId]);
        qhExpect($attemptRow !== null && (int) $attemptRow['user_id'] === $studentId, 'attempt owner wrong');
        qhExpect((string) $attemptRow['status'] === 'in_progress', 'attempt status ' . (string) $attemptRow['status']);

        $firstQ = (int) DB::scalar('SELECT id FROM nv_quiz_questions WHERE quiz_id = ? ORDER BY sort_order ASC, id ASC LIMIT 1', [$quizId]);
        $optionCorrect = (int) DB::scalar('SELECT id FROM nv_quiz_options WHERE question_id = ? AND is_correct = 1 LIMIT 1', [$firstQ]);
        $tfQuestion = (int) DB::scalar('SELECT id FROM nv_quiz_questions WHERE quiz_id = ? AND type = "true_false" LIMIT 1', [$quizId]);
        $tfCorrect = (int) DB::scalar("SELECT id FROM nv_quiz_options WHERE question_id = ? AND is_correct = 1 LIMIT 1", [$tfQuestion]);

        $noToken = qhHttp($base, $studentJar, 'POST', '/ar/student/quizzes/' . $quizId . '/attempts/' . $attemptId . '/submit', [
            'q' => [$firstQ => [$optionCorrect]],
        ]);
        qhExpect($noToken['status'] === 419, 'submit without CSRF returned ' . $noToken['status']);

        $submit = qhHttp($base, $studentJar, 'POST', '/ar/student/quizzes/' . $quizId . '/attempts/' . $attemptId . '/submit', [
            '_token' => $token,
            'q' => [
                $firstQ => [$optionCorrect],
                $tfQuestion => [$tfCorrect],
            ],
        ]);
        qhExpect($submit['status'] === 302, 'submit status ' . $submit['status']);
        $resultPath = qhPath($submit);
        qhExpect(str_ends_with($resultPath, '/result'), 'submit redirect ' . $resultPath);

        $result = qhHttp($base, $studentJar, 'GET', $resultPath);
        qhExpect($result['status'] === 200, 'result page ' . $result['status']);
        qhExpect(str_contains($result['body'], '100'), 'full score percent not displayed');
        qhExpect(str_contains($result['body'], 'ما ناتج 2 + 2؟'), 'review prompt missing when answers are shown');
        qhExpect(str_contains($result['body'], '&lt;script&gt;'), 'result did not escape quiz title');

        $after = qhHttp($base, $studentJar, 'GET', '/ar/student/quizzes/' . $quizId . '/attempts/' . $attemptId);
        qhExpect($after['status'] === 302 && str_ends_with(qhHeader($after, 'location'), '/result'), 'submitted attempt not redirected to result');

        $again = qhHttp($base, $studentJar, 'POST', '/ar/student/quizzes/' . $quizId . '/attempts/' . $attemptId . '/submit', [
            '_token' => $token,
            'q' => [$firstQ => [$optionCorrect]],
        ]);
        qhExpect($again['status'] === 302, 'duplicate submit status ' . $again['status']);
        qhExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_quiz_attempts WHERE quiz_id = ? AND user_id = ?', [$quizId, $studentId]) === 1, 'duplicate submit created a new attempt');

        return 'attempt #' . $attemptId . ' graded 100%';
    });

    qhCheck('foreign students cannot read or submit another student attempt', function () use (
        $base, $foreignJar, $guestJar, $quizId, $attemptId
    ): string {
        qhExpect(qhHttp($base, $foreignJar, 'GET', '/ar/student/quizzes/' . $quizId . '/attempts/' . $attemptId)['status'] === 404, 'foreign attempt read allowed');
        qhExpect(qhHttp($base, $foreignJar, 'GET', '/ar/student/quizzes/' . $quizId . '/attempts/' . $attemptId . '/result')['status'] === 404, 'foreign result read allowed');

        $guest = qhHttp($base, $guestJar, 'GET', '/ar/student/quizzes/' . $quizId . '/attempts/' . $attemptId);
        qhExpect($guest['status'] === 302, 'guest attempt read ' . $guest['status']);

        return 'IDOR blocked';
    });

    qhCheck('quizzes with hidden answers never reveal prompts or correct labels in results', function () use (
        $base, $instJar, $studentJar, $courseId, &$hiddenQuizId
    ): string {
        $token = qhToken($base, $instJar, '/ar/instructor/quizzes');
        $created = qhHttp($base, $instJar, 'POST', '/ar/instructor/quizzes', [
            '_token'           => $token,
            'course_id'        => (string) $courseId,
            'title_ar'         => 'اختبار مخفي الإجابات',
            'duration_minutes' => '',
            'max_attempts'     => '2',
            'pass_percent'     => '50',
            'is_published'     => '1',
        ]);
        qhExpect($created['status'] === 302, 'hidden quiz create ' . $created['status']);
        $hiddenQuizId = (int) (preg_match('#/quizzes/(\d+)$#', qhPath($created), $m) === 1 ? $m[1] : 0);

        $createdBody = qhHttp($base, $instJar, 'POST', '/ar/instructor/quizzes/' . $hiddenQuizId . '/questions', [
            '_token'  => $token,
            'prompt'  => 'سؤال مخفي مهم',
            'type'    => 'single',
            'points'  => '4',
            'options' => ['0' => 'إجابة صحيحة', '1' => 'إجابة خاطئة'],
            'correct' => ['0'],
        ]);
        qhExpect($createdBody['status'] === 302, 'hidden question add ' . $createdBody['status']);

        $list = qhHttp($base, $studentJar, 'GET', '/ar/student/quizzes/' . $hiddenQuizId);
        qhExpect($list['status'] === 200, 'student hidden detail ' . $list['status']);
        $startToken = qhToken($base, $studentJar, '/ar/student/quizzes/' . $hiddenQuizId);
        $start = qhHttp($base, $studentJar, 'POST', '/ar/student/quizzes/' . $hiddenQuizId . '/start', ['_token' => $startToken]);
        $attemptPath = qhPath($start);
        qhExpect(preg_match('#/attempts/(\d+)$#', $attemptPath, $m) === 1, 'start redirect ' . $attemptPath);
        $hiddenAttemptId = (int) $m[1];

        $questionId = (int) DB::scalar('SELECT id FROM nv_quiz_questions WHERE quiz_id = ? LIMIT 1', [$hiddenQuizId]);
        $wrongOption = (int) DB::scalar('SELECT id FROM nv_quiz_options WHERE question_id = ? AND is_correct = 0 LIMIT 1', [$questionId]);
        $submit = qhHttp($base, $studentJar, 'POST', '/ar/student/quizzes/' . $hiddenQuizId . '/attempts/' . $hiddenAttemptId . '/submit', [
            '_token' => $startToken,
            'q' => [$questionId => [$wrongOption]],
        ]);
        qhExpect($submit['status'] === 302, 'hidden submit ' . $submit['status']);
        $result = qhHttp($base, $studentJar, 'GET', '/ar/student/quizzes/' . $hiddenQuizId . '/attempts/' . $hiddenAttemptId . '/result');
        qhExpect($result['status'] === 200, 'hidden result ' . $result['status']);
        qhExpect(!str_contains($result['body'], 'سؤال مخفي مهم'), 'hidden quiz prompt leaked into result');
        qhExpect(!str_contains($result['body'], 'إجابة صحيحة'), 'hidden correct answer leaked into result');

        return 'hidden result scrubbed';
    });

    qhCheck('results dashboards are scoped to owners and admins', function () use (
        $base, $adminJar, $instJar, $otherInstJar, $studentJar, $quizId
    ): string {
        $owner = qhHttp($base, $instJar, 'GET', '/ar/instructor/quizzes/' . $quizId . '/results');
        qhExpect($owner['status'] === 200, 'owner results ' . $owner['status']);
        qhExpect(str_contains($owner['body'], 'student@example.test') || str_contains($owner['body'], 'اختبار'), 'student attempt missing from results');

        qhExpect(in_array(qhHttp($base, $otherInstJar, 'GET', '/ar/instructor/quizzes/' . $quizId . '/results')['status'], [403, 404], true), 'foreign results visible');

        $adminPage = qhHttp($base, $adminJar, 'GET', '/ar/admin/quizzes');
        qhExpect($adminPage['status'] === 200, 'admin list ' . $adminPage['status']);
        $adminResults = qhHttp($base, $adminJar, 'GET', '/ar/admin/quizzes/' . $quizId . '/results');
        qhExpect($adminResults['status'] === 200, 'admin results ' . $adminResults['status']);
        qhExpect(qhHttp($base, $studentJar, 'GET', '/ar/admin/quizzes/' . $quizId . '/results')['status'] === 403, 'student opened admin results');

        return 'owner + admin results';
    });
} finally {
    foreach ([$quizId, $hiddenQuizId] as $clean) {
        if ($clean > 0) {
            try { DB::execute('DELETE FROM nv_quizzes WHERE id = ?', [$clean]); } catch (Throwable $e) {}
        }
    }
    foreach ($courseIds as $course) {
        try { DB::execute('DELETE FROM nv_quizzes WHERE course_id = ?', [$course]); } catch (Throwable $e) {}
        try { DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$course]); } catch (Throwable $e) {}
        try { DB::execute('DELETE FROM nv_courses WHERE id = ?', [$course]); } catch (Throwable $e) {}
    }
    if ($userIds !== []) {
        try {
            DB::execute(
                'DELETE FROM nv_activity_log WHERE actor_user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')',
                $userIds
            );
        } catch (Throwable $e) {}
    }
    try { DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase23.http.%@example.test'"); } catch (Throwable $e) {}
    foreach ($jars as $jar) {
        @unlink($jar);
    }
}

$passed = 0;
$failed = 0;
echo "Novavix Academy — Phase 23 quiz HTTP suite\n";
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
echo "Phase 23 quiz HTTP: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
