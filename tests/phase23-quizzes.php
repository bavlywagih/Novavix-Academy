<?php

declare(strict_types=1);

/**
 * Phase 23 — quizzes service suite.
 * Run: php tests/phase23-quizzes.php
 *
 * Isolated *_test database only. Removes every fixture course, quiz, attempt,
 * enrollment and user in the finally block. No runtime database is touched.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\AdminCourses;
use App\Services\Quizzes;

$results = [];

function qzCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function qzExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $result @return array<string, mixed> */
function qzOk(array $result, string $context): array
{
    qzExpect(($result['ok'] ?? null) === true, $context . ' expected ok, got ' . (json_encode($result, JSON_UNESCAPED_UNICODE) ?: '?'));
    return $result;
}

/** @param array<string, mixed> $result */
function qzFail(array $result, string $reason, string $context): void
{
    qzExpect(($result['ok'] ?? null) === false, $context . ' expected failure');
    qzExpect((string) ($result['reason'] ?? '') === $reason, $context . ' expected reason ' . $reason . ', got ' . (string) ($result['reason'] ?? ''));
}

function qzUser(int $roleId, string $label): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase23', $label, 'phase23q.' . $label . '@novavix.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'active']
    );
    return DB::lastInsertId();
}

function qzSession(int $userId): void
{
    $row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    qzExpect($row !== null, 'fixture user missing');
    $_SESSION['auth_user_id'] = $userId;
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at'] = time();
    $_SESSION['auth_last_seen'] = time();
}

function qzOptionIds(int $questionId): array
{
    $rows = DB::fetchAll('SELECT id, is_correct FROM nv_quiz_options WHERE question_id = ? ORDER BY sort_order ASC, id ASC', [$questionId]);
    $correct = [];
    $all = [];
    foreach ($rows as $row) {
        $all[] = (int) $row['id'];
        if ((int) $row['is_correct'] === 1) {
            $correct[] = (int) $row['id'];
        }
    }
    return ['all' => $all, 'correct' => $correct];
}

$suffix = bin2hex(random_bytes(5));
$roleIds = [];
foreach (['admin', 'instructor', 'student'] as $roleName) {
    $roleIds[$roleName] = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$roleName]);
}
qzExpect($roleIds['admin'] > 0 && $roleIds['instructor'] > 0 && $roleIds['student'] > 0, 'roles missing');

$adminId = qzUser($roleIds['admin'], 'admin');
$instructorId = qzUser($roleIds['instructor'], 'instructor');
$otherInstructorId = qzUser($roleIds['instructor'], 'otherinstructor');
$studentId = qzUser($roleIds['student'], 'student');
$foreignId = qzUser($roleIds['student'], 'foreign');

$courseId = 0;
$course2Id = 0;
$quizId = 0;
$quizHiddenId = 0;
$extraQuizId = 0;

try {
    qzSession($adminId);
    $course = qzOk(AdminCourses::create($adminId, [
        'title_ar' => 'كورس اختبارات ' . $suffix,
        'slug' => 'p23q-' . $suffix,
        'summary_ar' => 'ملخص',
        'description_ar' => 'وصف',
        'level' => 'beginner',
        'duration' => '1 hour',
        'price' => '0',
        'discount_price' => '',
        'status' => 'published',
    ]), 'create course');
    $courseId = (int) $course['id'];
    $course2 = qzOk(AdminCourses::create($adminId, [
        'title_ar' => 'كورس آخر ' . $suffix,
        'slug' => 'p23q2-' . $suffix,
        'summary_ar' => 'ملخص',
        'description_ar' => 'وصف',
        'level' => 'beginner',
        'duration' => '1 hour',
        'price' => '0',
        'discount_price' => '',
        'status' => 'published',
    ]), 'create second course');
    $course2Id = (int) $course2['id'];

    DB::execute('UPDATE nv_courses SET instructor_id = ? WHERE id = ?', [$instructorId, $courseId]);
    DB::execute('UPDATE nv_courses SET instructor_id = ? WHERE id = ?', [$otherInstructorId, $course2Id]);
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at) VALUES (?, ?, ?, ?, NOW())',
        [$studentId, $courseId, 'active', 'self']
    );

    qzCheck('migration 025 is applied in the test database', function () {
        qzExpect(Quizzes::available(), 'quiz tables are missing');
        qzExpect(DB::scalar("SELECT migration FROM nv_schema_migrations WHERE migration = '025_quizzes.sql'") !== null, 'migration row missing');
        return '5 tables + migration row';
    });

    qzCheck('every quiz translation key resolves in Arabic', function () {
        $keys = [
            'quizzes.admin.nav', 'quizzes.admin.title', 'quizzes.admin.lead', 'quizzes.admin.form.create_title',
            'quizzes.admin.form.options', 'quizzes.admin.form.correct', 'quizzes.admin.columns.student',
            'quizzes.admin.stats.avg', 'quizzes.admin.results_for', 'quizzes.flash.created',
            'quizzes.errors.required', 'quizzes.errors.invalid_options', 'quizzes.errors.single_correct',
            'quizzes.errors.no_questions', 'quizzes.student.nav', 'quizzes.student.title',
            'quizzes.student.meta.questions', 'quizzes.student.meta.attempts', 'quizzes.student.flash.time_expired',
            'quizzes.instructor.nav',
        ];
        foreach ($keys as $key) {
            $line = __($key, ['number' => 1, 'count' => 1, 'score' => 1, 'percent' => 50, 'minutes' => 1, 'used' => 0, 'max' => 3, 'title' => 'x']);
            qzExpect($line !== $key && $line !== '', 'missing translation ' . $key);
        }
        return count($keys) . ' keys';
    });

    qzCheck('an instructor creates a quiz only for an owned course', function () use (
        $instructorId, $otherInstructorId, $courseId, $course2Id, &$quizId
    ) {
        qzSession($instructorId);
        qzFail(Quizzes::create($instructorId, ['course_id' => (string) $course2Id, 'title_ar' => 'x']), 'forbidden', 'foreign course');
        $created = qzOk(Quizzes::create($instructorId, [
            'course_id' => (string) $courseId,
            'title_ar' => 'اختبار الوحدة',
            'description' => 'أجب عن الأسئلة',
            'duration_minutes' => '',
            'max_attempts' => '3',
            'pass_percent' => '50',
            'show_answers' => '1',
            'is_published' => '0',
        ]), 'create quiz');
        $quizId = (int) $created['id'];
        qzExpect($quizId > 0, 'missing id');
        $list = qzOk(Quizzes::manageList($instructorId), 'instructor list');
        qzExpect(count((array) $list['courses']) === 1 && (int) $list['courses'][0]['id'] === $courseId, 'instructor sees foreign courses');
        qzExpect(count((array) $list['items']) === 1, 'expected one quiz in list');
        $otherList = qzOk(Quizzes::manageList($otherInstructorId), 'other instructor list');
        qzExpect((array) $otherList['items'] === [], 'other instructor sees foreign quiz');
        qzExpect(count((array) $otherList['courses']) === 1 && (int) $otherList['courses'][0]['id'] === $course2Id, 'other instructor course scope wrong');
        qzFail(Quizzes::manageQuiz($otherInstructorId, $quizId), 'forbidden', 'other instructor read');
        qzFail(Quizzes::update($otherInstructorId, $quizId, ['title_ar' => 'hack']), 'forbidden', 'other instructor write');
        return 'owned course only';
    });

    qzCheck('quiz input validation rejects bad values and accepts updates', function () use ($adminId, $courseId, $quizId) {
        qzSession($adminId);
        $bad = Quizzes::create($adminId, ['course_id' => (string) $courseId, 'title_ar' => '', 'max_attempts' => '99', 'pass_percent' => '120', 'duration_minutes' => '-2']);
        qzExpect(($bad['ok'] ?? true) === false && ($bad['reason'] ?? '') === 'validation', 'expected validation failure');
        qzExpect(isset($bad['errors']['title_ar'], $bad['errors']['max_attempts'], $bad['errors']['pass_percent'], $bad['errors']['duration_minutes']), 'missing field errors');
        qzFail(Quizzes::create($adminId, ['course_id' => '0', 'title_ar' => 'x']), 'validation', 'missing course id');
        $missing = Quizzes::create($adminId, ['course_id' => '999999999', 'title_ar' => 'x']);
        qzExpect(($missing['reason'] ?? '') === 'validation' && isset($missing['errors']['course_id']), 'missing course row accepted');
        $listed = qzOk(Quizzes::manageList($adminId), 'admin list');
        qzExpect(count((array) $listed['items']) === 1, 'admin should see quiz');
        return 'validation mapped';
    });

    $qSingle = 0;
    $qMultiple = 0;
    $qTrueFalse = 0;
    $optionSets = [];

    qzCheck('questions and options are created with correct validation', function () use (
        $adminId, $quizId, &$qSingle, &$qMultiple, &$qTrueFalse
    ) {
        qzSession($adminId);
        qzFail(Quizzes::setPublished($adminId, $quizId, true), 'validation', 'publish without questions');

        $single = qzOk(Quizzes::addQuestion($adminId, $quizId, [
            'prompt' => 'ما ناتج 2 + 2؟',
            'type' => 'single',
            'points' => '4',
            'options' => ['3', '4', '5', '6'],
            'correct' => ['1'],
        ]), 'add single');
        $qSingle = (int) $single['id'];

        $multi = qzOk(Quizzes::addQuestion($adminId, $quizId, [
            'prompt' => 'اختر الأرقام الزوجية',
            'type' => 'multiple',
            'points' => '3',
            'options' => ['2', '', '4', '5'],
            'correct' => ['0', '2'],
        ]), 'add multiple (blank slot ignored)');
        $qMultiple = (int) $multi['id'];

        $tf = qzOk(Quizzes::addQuestion($adminId, $quizId, [
            'prompt' => 'الشمس تشرق من الشرق',
            'type' => 'true_false',
            'points' => '3',
            'correct_tf' => '1',
        ]), 'add true_false');
        $qTrueFalse = (int) $tf['id'];

        $badSingle = Quizzes::addQuestion($adminId, $quizId, ['prompt' => 'ب', 'type' => 'single', 'points' => '1', 'options' => ['a', 'b'], 'correct' => ['0', '1']]);
        qzExpect(($badSingle['errors']['options'] ?? '') === 'single_correct', 'two correct on single accepted');
        $badMulti = Quizzes::addQuestion($adminId, $quizId, ['prompt' => 'ب', 'type' => 'multiple', 'points' => '1', 'options' => ['a', 'b'], 'correct' => []]);
        qzExpect(($badMulti['errors']['options'] ?? '') === 'at_least_one_correct', 'no correct on multiple accepted');
        $badOptions = Quizzes::addQuestion($adminId, $quizId, ['prompt' => 'ب', 'type' => 'single', 'points' => '1', 'options' => ['a'], 'correct' => ['0']]);
        qzExpect(($badOptions['errors']['options'] ?? '') === 'invalid_options', 'single option accepted');
        $badPoints = Quizzes::addQuestion($adminId, $quizId, ['prompt' => 'ب', 'type' => 'true_false', 'points' => '101', 'correct_tf' => '1']);
        qzExpect(isset($badPoints['errors']['points']), 'points > 100 accepted');

        $multiOpts = DB::fetchAll('SELECT label, is_correct FROM nv_quiz_options WHERE question_id = ? ORDER BY sort_order ASC', [$qMultiple]);
        qzExpect(count($multiOpts) === 3, 'blank option was stored');
        qzExpect($multiOpts[0]['label'] === '2' && (int) $multiOpts[0]['is_correct'] === 1
            && $multiOpts[1]['label'] === '4' && (int) $multiOpts[1]['is_correct'] === 1
            && $multiOpts[2]['label'] === '5' && (int) $multiOpts[2]['is_correct'] === 0, 'blank slot broke correct mapping');

        qzOk(Quizzes::setPublished($adminId, $quizId, true), 'publish quiz');
        $detail = qzOk(Quizzes::manageQuiz($adminId, $quizId), 'manage detail');
        qzExpect((int) $detail['quiz']['question_count'] === 3 && (int) $detail['quiz']['max_score'] === 10, 'wrong totals');
        return '3 questions, 10 points';
    });

    qzCheck('question edit and delete are restricted to managers', function () use (
        $adminId, $instructorId, $otherInstructorId, $courseId, &$extraQuizId
    ) {
        qzSession($adminId);
        $created = qzOk(Quizzes::create($adminId, [
            'course_id' => (string) $courseId,
            'title_ar' => 'اختبار مسودة',
            'max_attempts' => '2',
            'pass_percent' => '50',
            'show_answers' => '1',
            'is_published' => '0',
        ]), 'create extra quiz');
        $extraQuizId = (int) $created['id'];
        $q = qzOk(Quizzes::addQuestion($adminId, $extraQuizId, [
            'prompt' => 'سؤال للحذف',
            'type' => 'single',
            'points' => '2',
            'options' => ['أ', 'ب'],
            'correct' => ['0'],
        ]), 'add extra question');
        $qid = (int) $q['id'];
        qzFail(Quizzes::updateQuestion($otherInstructorId, $extraQuizId, $qid, ['prompt' => 'x']), 'forbidden', 'foreign update question');
        qzFail(Quizzes::deleteQuestion($otherInstructorId, $extraQuizId, $qid), 'forbidden', 'foreign delete question');
        qzOk(Quizzes::updateQuestion($instructorId, $extraQuizId, $qid, [
            'prompt' => 'سؤال معدل',
            'type' => 'single',
            'points' => '5',
            'options' => ['أ', 'ب'],
            'correct' => ['1'],
        ]), 'owner instructor update question');
        $detail = qzOk(Quizzes::manageQuiz($instructorId, $extraQuizId), 'manage extra');
        qzExpect($detail['quiz']['questions'][0]['prompt'] === 'سؤال معدل' && (int) $detail['quiz']['questions'][0]['points'] === 5, 'update not persisted');
        qzOk(Quizzes::deleteQuestion($adminId, $extraQuizId, $qid), 'delete question');
        qzFail(Quizzes::deleteQuestion($adminId, $extraQuizId, $qid), 'not_found', 'delete missing question');
        qzOk(Quizzes::delete($adminId, $extraQuizId), 'delete extra quiz');
        qzFail(Quizzes::manageQuiz($adminId, $extraQuizId), 'not_found', 'deleted quiz still present');
        $extraQuizId = 0;
        return 'update + cascade delete verified';
    });

    qzCheck('students only see published quizzes in enrolled courses', function () use ($studentId, $foreignId, $quizId) {
        $list = qzOk(Quizzes::studentList($studentId), 'student list');
        qzExpect(count((array) $list['items']) === 1 && (int) $list['items'][0]['id'] === $quizId, 'enrolled student missing quiz');
        qzExpect((int) $list['items'][0]['max_score'] === 10, 'wrong max score');
        $foreign = qzOk(Quizzes::studentList($foreignId), 'foreign list');
        qzExpect((array) $foreign['items'] === [], 'foreign student sees quiz');
        qzFail(Quizzes::studentQuiz($foreignId, $quizId), 'not_found', 'foreign detail');
        qzFail(Quizzes::startAttempt($foreignId, $quizId), 'not_found', 'foreign start');
        qzFail(Quizzes::manageList($studentId), 'forbidden', 'student management access');
        return 'enrollment gate holds';
    });

    $attempt1 = 0;
    $attempt2 = 0;

    qzCheck('student attempts never leak correct flags before submission', function () use (
        $studentId, $quizId, &$attempt1, &$attempt2
    ) {
        $start = qzOk(Quizzes::startAttempt($studentId, $quizId), 'start 1');
        $attempt1 = (int) $start['attempt_id'];
        qzExpect($attempt1 > 0 && ($start['resumed'] ?? false) === false, 'bad attempt 1');
        $resume = qzOk(Quizzes::startAttempt($studentId, $quizId), 'resume');
        qzExpect((int) $resume['attempt_id'] === $attempt1 && ($resume['resumed'] ?? false) === true, 'did not resume in-progress attempt');

        $data = qzOk(Quizzes::attempt($studentId, $quizId, $attempt1), 'attempt data');
        qzExpect(($data['submitted'] ?? true) === false, 'attempt already submitted');
        qzExpect(count((array) $data['questions']) === 3, 'wrong question count');
        $json = json_encode($data, JSON_UNESCAPED_UNICODE) ?: '';
        qzExpect(strpos($json, 'is_correct') === false && strpos($json, '"correct"') === false, 'correct flag leaked before submit');
        foreach ($data['questions'] as $question) {
            foreach ($question['options'] as $option) {
                qzExpect(array_keys($option) === ['id', 'label'], 'unexpected option keys leaked');
            }
        }
        qzFail(Quizzes::attempt((int) DB::scalar("SELECT id FROM nv_users WHERE email = 'phase23q.foreign@novavix.test'"), $quizId, $attempt1), 'not_found', 'foreign attempt read');
        $pending = qzOk(Quizzes::result($studentId, $quizId, $attempt1), 'result before submit');
        qzExpect(($pending['in_progress'] ?? false) === true, 'in-progress result should redirect back to attempt');
        return '3 questions stripped';
    });

    qzCheck('server grading awards full score and stores review', function () use (
        $studentId, $quizId, $attempt1, $qSingle, $qMultiple, $qTrueFalse
    ) {
        $opt1 = qzOptionIds($qSingle);
        $opt2 = qzOptionIds($qMultiple);
        $opt3 = qzOptionIds($qTrueFalse);
        $answers = [
            'q' . $qSingle => [$opt1['correct'][0]],
            'q' . $qMultiple => $opt2['correct'],
            'q' . $qTrueFalse => [$opt3['correct'][0]],
        ];
        $submit = qzOk(Quizzes::submitAttempt($studentId, $quizId, $attempt1, $answers), 'submit 1');
        qzExpect((int) $submit['score'] === 10 && (int) $submit['max_score'] === 10, 'score wrong');
        qzExpect((float) $submit['percent'] === 100.0 && $submit['passed'] === true, 'pass wrong');
        $again = Quizzes::submitAttempt($studentId, $quizId, $attempt1, $answers);
        qzExpect(($again['ok'] ?? true) === false && ($again['reason'] ?? '') === 'already_submitted', 'double submit accepted');

        $result = qzOk(Quizzes::result($studentId, $quizId, $attempt1), 'result');
        qzExpect(($result['in_progress'] ?? true) === false, 'result still in progress');
        qzExpect(count((array) $result['review']) === 3, 'review missing');
        qzExpect($result['review'][0]['is_correct'] === true && $result['review'][0]['correct_labels'] === ['4'], 'single review wrong');
        return '10/10 passed';
    });

    qzCheck('wrong and partially selected answers score zero', function () use (
        $studentId, $quizId, &$attempt2, $qSingle, $qMultiple, $qTrueFalse
    ) {
        $start = qzOk(Quizzes::startAttempt($studentId, $quizId), 'start 2');
        $attempt2 = (int) $start['attempt_id'];
        qzExpect($attempt2 !== 0, 'attempt 2 missing');
        $opt1 = qzOptionIds($qSingle);
        $opt2 = qzOptionIds($qMultiple);
        $opt3 = qzOptionIds($qTrueFalse);
        $wrongSingle = array_values(array_diff($opt1['all'], $opt1['correct']))[0];
        $wrongTf = array_values(array_diff($opt3['all'], $opt3['correct']))[0];
        $partialMulti = [$opt2['correct'][0]];
        $submit = qzOk(Quizzes::submitAttempt($studentId, $quizId, $attempt2, [
            'q' . $qSingle => [$wrongSingle],
            'q' . $qMultiple => $partialMulti,
            'q' . $qTrueFalse => [$wrongTf],
        ]), 'submit wrong');
        qzExpect((int) $submit['score'] === 0 && (float) $submit['percent'] === 0.0 && $submit['passed'] === false, 'wrong answers scored');
        return 'partial multiple = 0';
    });

    qzCheck('attempt limit and hidden-answer results are enforced', function () use (
        $adminId, $studentId, $courseId, $quizId, &$quizHiddenId
    ) {
        qzSession($adminId);
        $created = qzOk(Quizzes::create($adminId, [
            'course_id' => (string) $courseId,
            'title_ar' => 'اختبار بدون إظهار الإجابات',
            'duration_minutes' => '1',
            'max_attempts' => '1',
            'pass_percent' => '50',
            'show_answers' => '0',
            'is_published' => '0',
        ]), 'create hidden quiz');
        $quizHiddenId = (int) $created['id'];
        $q = qzOk(Quizzes::addQuestion($adminId, $quizHiddenId, [
            'prompt' => 'اختر أ',
            'type' => 'single',
            'points' => '6',
            'options' => ['أ', 'ب'],
            'correct' => ['0'],
        ]), 'add hidden question');
        qzOk(Quizzes::setPublished($adminId, $quizHiddenId, true), 'publish hidden quiz');

        // Attempt 1 on main quiz is allowed (3rd), attempt 4 is blocked.
        $third = qzOk(Quizzes::startAttempt($studentId, $quizId), 'third start');
        $opts = qzOptionIds((int) $q['id']);
        $submitThird = qzOk(Quizzes::submitAttempt($studentId, $quizId, (int) $third['attempt_id'], ['q' . $q['id'] => $opts['correct']]), 'third submit');
        qzExpect((int) $submitThird['score'] === 0, 'wrong quiz question scored'); // deliberately partial across quiz? actually answers other q as blank
        qzFail(Quizzes::startAttempt($studentId, $quizId), 'attempt_limit', 'fourth attempt allowed');

        // Hidden answers quiz: correct submission, but review must stay empty.
        $hidden = qzOk(Quizzes::startAttempt($studentId, $quizHiddenId), 'hidden start');
        $submitted = qzOk(Quizzes::submitAttempt($studentId, $quizHiddenId, (int) $hidden['attempt_id'], ['q' . $q['id'] => $opts['correct']]), 'hidden submit');
        qzExpect((int) $submitted['score'] === 6, 'hidden quiz score wrong');
        $result = qzOk(Quizzes::result($studentId, $quizHiddenId, (int) $hidden['attempt_id']), 'hidden result');
        qzExpect((array) $result['review'] === [], 'hidden review leaked answers');
        $json = json_encode($result, JSON_UNESCAPED_UNICODE) ?: '';
        qzExpect(strpos($json, 'correct_labels') === false && strpos($json, 'اختر أ') === false, 'hidden result leaked question data');
        return 'limit 3 + hidden review';
    });

    qzCheck('expired timed attempts are finalized with zero score', function () use (
        $adminId, $studentId, $courseId, &$extraQuizId
    ) {
        qzSession($adminId);
        $created = qzOk(Quizzes::create($adminId, [
            'course_id' => (string) $courseId,
            'title_ar' => 'اختبار مؤقت',
            'duration_minutes' => '2',
            'max_attempts' => '2',
            'pass_percent' => '50',
            'show_answers' => '1',
            'is_published' => '0',
        ]), 'create timed quiz');
        $extraQuizId = (int) $created['id'];
        $q = qzOk(Quizzes::addQuestion($adminId, $extraQuizId, [
            'prompt' => 'سؤال مؤقت',
            'type' => 'single',
            'points' => '5',
            'options' => ['صح', 'خطأ'],
            'correct' => ['0'],
        ]), 'add timed question');
        qzOk(Quizzes::setPublished($adminId, $extraQuizId, true), 'publish timed');

        $start = qzOk(Quizzes::startAttempt($studentId, $extraQuizId), 'timed start');
        $attemptId = (int) $start['attempt_id'];
        DB::execute('UPDATE nv_quiz_attempts SET started_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE id = ?', [$attemptId]);
        $opts = qzOptionIds((int) $q['id']);
        $submit = qzOk(Quizzes::submitAttempt($studentId, $extraQuizId, $attemptId, ['q' . $q['id'] => $opts['correct']]), 'timed submit');
        qzExpect(($submit['expired'] ?? false) === true && (int) $submit['score'] === 0, 'expired attempt was graded');
        $result = qzOk(Quizzes::result($studentId, $extraQuizId, $attemptId), 'timed result');
        qzExpect((int) $result['attempt']['score'] === 0 && $result['attempt']['passed'] === false, 'expired result wrong');

        $start2 = qzOk(Quizzes::startAttempt($studentId, $extraQuizId), 'timed start 2');
        DB::execute('UPDATE nv_quiz_attempts SET started_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE id = ?', [(int) $start2['attempt_id']]);
        $load = qzOk(Quizzes::attempt($studentId, $extraQuizId, (int) $start2['attempt_id']), 'expired attempt load');
        qzExpect(($load['expired'] ?? false) === true, 'expired attempt page did not finalize');
        return 'auto-finalize zero';
    });

    qzCheck('results dashboard and access isolation are enforced', function () use (
        $adminId, $instructorId, $otherInstructorId, $studentId, $quizId
    ) {
        qzSession($adminId);
        $res = qzOk(Quizzes::results($adminId, $quizId), 'admin results');
        qzExpect((int) $res['summary']['submitted'] === 3, 'expected 3 submitted attempts, got ' . (int) $res['summary']['submitted']);
        qzExpect((int) $res['summary']['passed'] === 1, 'expected 1 passed');
        qzExpect(count((array) $res['attempts']) === 3, 'attempt rows missing');
        qzFail(Quizzes::results($otherInstructorId, $quizId), 'forbidden', 'foreign instructor results');
        $ins = qzOk(Quizzes::results($instructorId, $quizId), 'owner instructor results');
        qzExpect((int) $ins['summary']['total'] === 3, 'instructor results wrong');
        $list = qzOk(Quizzes::studentList($studentId), 'student list after attempts');
        $mainItem = null;
        foreach ((array) $list['items'] as $item) {
            if ((int) $item['id'] === $quizId) {
                $mainItem = $item;
            }
        }
        qzExpect($mainItem !== null, 'main quiz missing from student list');
        qzExpect((int) $mainItem['attempt_count'] === 3 && (float) $mainItem['best_percent'] === 100.0, 'history summary wrong');
        return '3 attempts / 1 passed';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'suite setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    foreach ([$quizId, $quizHiddenId, $extraQuizId] as $cleanupQuiz) {
        if ($cleanupQuiz > 0) {
            try {
                DB::execute('DELETE FROM nv_quizzes WHERE id = ?', [$cleanupQuiz]);
            } catch (Throwable $ignored) {
            }
        }
    }
    foreach ([$courseId, $course2Id] as $cleanupCourse) {
        if ($cleanupCourse > 0) {
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$cleanupCourse]);
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$cleanupCourse]);
        }
    }
    $fixtureIds = [$adminId, $instructorId, $otherInstructorId, $studentId, $foreignId];
    DB::execute(
        'DELETE FROM nv_activity_log WHERE actor_user_id IN (' . implode(',', array_fill(0, count($fixtureIds), '?')) . ')',
        $fixtureIds
    );
    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase23q.%@novavix.test'");
}

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 23 quizzes suite' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;
foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'];
        if ($result['detail'] !== '') {
            echo ' — ' . $result['detail'];
        }
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'];
    }
    echo PHP_EOL;
}
echo str_repeat('-', 64) . PHP_EOL;
echo 'Phase 23 quizzes: ' . $passed . ' passed, ' . $failed . ' failed.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
