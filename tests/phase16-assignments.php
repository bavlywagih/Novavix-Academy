<?php

declare(strict_types=1);

/**
 * Phase 16C — course assignments with multiple attempts and best grade.
 * Run: php tests/phase16-assignments.php
 *
 * Isolated *_test database only. Every fixture course, enrollment, user,
 * submission file and audit row is removed in the finally block. No runtime
 * migration is applied here.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\AdminCourses;
use App\Services\Assignments;
use App\Services\SubmissionMedia;

$results = [];
$tempFiles = [];

function p16cCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p16cExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $result */
function p16cOk(array $result, string $context): array
{
    p16cExpect(
        ($result['ok'] ?? null) === true,
        $context . ' expected ok, got ' . (json_encode($result, JSON_UNESCAPED_UNICODE) ?: '?')
    );

    return $result;
}

function p16cUser(int $roleId, string $label): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase16C', $label, 'phase16c.' . $label . '@novavix.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'active']
    );

    return DB::lastInsertId();
}

function p16cSession(int $userId): void
{
    $row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    p16cExpect($row !== null, 'fixture user missing');

    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

function p16cTemp(string $extension, string $contents): string
{
    global $tempFiles;

    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p16c-' . bin2hex(random_bytes(8)) . '.' . $extension;
    file_put_contents($path, $contents);
    $tempFiles[] = $path;

    return $path;
}

/** @return array<string, mixed> */
function p16cUpload(string $path, string $name, string $mime): array
{
    return [
        'name'     => $name,
        'type'     => $mime,
        'tmp_name' => $path,
        'error'    => UPLOAD_ERR_OK,
        'size'     => (int) filesize($path),
    ];
}

$suffix       = bin2hex(random_bytes(5));
$adminRoleId  = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'admin'");
$studentRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
p16cExpect($adminRoleId > 0 && $studentRoleId > 0, 'roles missing');

$adminId    = p16cUser($adminRoleId, 'admin');
$studentId  = p16cUser($studentRoleId, 'student');
$outsiderId = p16cUser($studentRoleId, 'foreign');
$courseId   = 0;
$assignmentId = 0;
$closedAssignmentId = 0;
$storedPaths = [];

try {
    p16cSession($adminId);

    $course = p16cOk(AdminCourses::create($adminId, [
        'title_ar'       => 'كورس واجبات ' . $suffix,
        'title_en'       => 'Assignments course ' . $suffix,
        'slug'           => 'p16c-' . $suffix,
        'summary_ar'     => 'ملخص',
        'summary_en'     => 'Summary',
        'description_ar' => 'وصف',
        'description_en' => 'Description',
        'level'          => 'beginner',
        'duration'       => '1 hour',
        'price'          => '0',
        'discount_price' => '',
        'status'         => 'published',
    ]), 'create course');
    $courseId = (int) $course['id'];

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, ?, ?, NOW())',
        [$studentId, $courseId, 'active', 'self']
    );

    p16cCheck('migration 017 is present in the isolated test database', function () use ($assignmentId) {
        p16cExpect(Assignments::available(), 'assignment tables are missing');
        p16cExpect(
            DB::scalar("SELECT migration FROM nv_schema_migrations WHERE migration = '017_assignments.sql'") !== null,
            'migration row missing'
        );

        return '3 tables + migration row';
    });

    p16cCheck('an admin creates a published assignment that the enrolled student can see', function () use (
        $adminId,
        $studentId,
        $courseId,
        &$assignmentId
    ) {
        $created = p16cOk(Assignments::create($adminId, [
            'course_id'       => (string) $courseId,
            'title_ar'        => 'واجب تجريبي',
            'title_en'        => 'Sample assignment',
            'instructions_ar' => 'سلّم ملفين.',
            'instructions_en' => 'Submit two files.',
            'max_score'       => '100',
            'due_at'          => '',
            'is_published'    => '1',
        ]), 'create assignment');
        $assignmentId = (int) ($created['id'] ?? 0);
        p16cExpect($assignmentId > 0, 'assignment id missing');

        $list = p16cOk(Assignments::studentList($studentId), 'student list');
        p16cExpect(count((array) $list['items']) === 1, 'expected one visible assignment');
        $item = $list['items'][0];
        p16cExpect((int) $item['id'] === $assignmentId, 'wrong assignment');
        p16cExpect((bool) $item['can_submit'] === true, 'student cannot submit');
        p16cExpect((int) $item['attempt_count'] === 0, 'unexpected attempts');

        $foreign = p16cOk(Assignments::studentList((int) DB::scalar(
            "SELECT id FROM nv_users WHERE email = 'phase16c.foreign@novavix.test'"
        )), 'outsider list');
        p16cExpect((array) $foreign['items'] === [], 'outsider sees the assignment');

        return 'visible only to the enrolled student';
    });

    p16cCheck('a student submits multiple private document files', function () use (
        $studentId,
        $assignmentId,
        &$storedPaths
    ) {
        $text = p16cTemp('txt', 'phase 16c submission');
        $pdf = p16cTemp('pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");

        $result = p16cOk(Assignments::submit($studentId, $assignmentId, [
            p16cUpload($text, 'answer.txt', 'text/plain'),
            p16cUpload($pdf, 'answer.pdf', 'application/pdf'),
        ]), 'submit attempt');

        p16cExpect((int) ($result['id'] ?? 0) > 0, 'submission id missing');

        $files = DB::fetchAll(
            'SELECT * FROM nv_assignment_files WHERE submission_id = ? ORDER BY id ASC',
            [(int) $result['id']]
        );
        p16cExpect(count($files) === 2, 'expected two stored files');

        foreach ($files as $file) {
            $path = (string) $file['path'];
            $storedPaths[] = $path;
            p16cExpect(SubmissionMedia::isPath($path), 'path outside submission root: ' . $path);
            p16cExpect(str_starts_with($path, 'submissions/' . $assignmentId . '/' . $studentId . '/'), 'wrong path prefix');
            p16cExpect(SubmissionMedia::absolutePath($path) !== null, 'stored file missing');
        }

        $attempt = DB::fetch('SELECT * FROM nv_assignment_submissions WHERE id = ?', [(int) $result['id']]);
        p16cExpect($attempt !== null, 'attempt row missing');
        p16cExpect((int) $attempt['attempt_no'] === 1, 'wrong attempt number');
        p16cExpect((string) $attempt['status'] === 'submitted', 'wrong attempt status');

        return '2 files under submissions/{assignment}/{user}';
    });

    p16cCheck('an unsupported file type is rejected without creating an attempt', function () use (
        $studentId,
        $assignmentId
    ) {
        $before = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?',
            [$assignmentId, $studentId]
        );
        $bad = p16cTemp('php', "<?php echo 'no';");

        $result = Assignments::submit($studentId, $assignmentId, [
            p16cUpload($bad, 'shell.php', 'application/x-php'),
        ]);

        p16cExpect(($result['ok'] ?? null) === false, 'invalid file accepted');
        p16cExpect((string) ($result['reason'] ?? '') === 'validation', 'expected validation');
        $after = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?',
            [$assignmentId, $studentId]
        );
        p16cExpect($before === $after, 'invalid upload created an attempt');

        return 'validation, no attempt';
    });

    p16cCheck('a second attempt is kept and grading derives the best score with MAX(score)', function () use (
        $adminId,
        $studentId,
        $assignmentId
    ) {
        $second = p16cTemp('txt', 'second attempt');
        $submit = p16cOk(Assignments::submit($studentId, $assignmentId, [
            p16cUpload($second, 'second.txt', 'text/plain'),
        ]), 'second attempt');

        $firstAttempt = DB::fetch(
            'SELECT id FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ? AND attempt_no = 1',
            [$assignmentId, $studentId]
        );
        p16cExpect($firstAttempt !== null, 'first attempt missing');

        p16cOk(Assignments::grade($adminId, (int) $firstAttempt['id'], '70', 'Good start.'), 'grade first');
        p16cOk(Assignments::grade($adminId, (int) $submit['id'], '90.5', 'Best work.'), 'grade second');

        $rows = DB::fetchAll(
            'SELECT attempt_no, score, status, feedback FROM nv_assignment_submissions
             WHERE assignment_id = ? AND user_id = ? ORDER BY attempt_no ASC',
            [$assignmentId, $studentId]
        );
        p16cExpect(count($rows) === 2, 'attempts were overwritten');
        p16cExpect((float) $rows[0]['score'] === 70.0, 'first score changed');
        p16cExpect((float) $rows[1]['score'] === 90.5, 'second score wrong');
        p16cExpect((string) $rows[0]['status'] === 'graded', 'first attempt not graded');

        $list = p16cOk(Assignments::studentList($studentId), 'student list after grading');
        $item = $list['items'][0];
        p16cExpect((int) $item['attempt_count'] === 2, 'attempt count wrong');
        p16cExpect((float) $item['best_score'] === 90.5, 'best score is not MAX');
        p16cExpect((string) $item['best_feedback'] === 'Best work.', 'best feedback missing from the best attempt');

        $max = (float) DB::scalar(
            'SELECT MAX(score) FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?',
            [$assignmentId, $studentId]
        );
        p16cExpect($max === 90.5, 'database MAX does not match');

        return 'attempts 70 + 90.5, best 90.5';
    });

    p16cCheck('a score above the maximum is rejected', function () use ($adminId, $assignmentId, $studentId) {
        $submissionId = (int) DB::scalar(
            'SELECT id FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ? AND attempt_no = 1',
            [$assignmentId, $studentId]
        );
        $result = Assignments::grade($adminId, $submissionId, '101', '');

        p16cExpect(($result['ok'] ?? null) === false, 'score above max accepted');
        p16cExpect((string) ($result['reason'] ?? '') === 'validation', 'expected validation');
        p16cExpect((string) ($result['errors']['score'] ?? '') === 'invalid_score', 'wrong score error');

        return 'invalid_score';
    });

    p16cCheck('a file downloads only for its owner or an admin, never another student', function () use (
        $adminId,
        $studentId,
        $outsiderId
    ) {
        $fileId = (int) DB::scalar(
            'SELECT f.id FROM nv_assignment_files f
             INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id
             WHERE s.user_id = ? ORDER BY f.id ASC LIMIT 1',
            [$studentId]
        );
        p16cExpect($fileId > 0, 'file id missing');

        $owner = Assignments::fileForServing($studentId, $fileId);
        p16cExpect($owner !== null, 'owner cannot download');
        p16cExpect(is_file($owner['path']), 'owner path missing');

        p16cExpect(Assignments::fileForServing($outsiderId, $fileId) === null, 'another student downloaded the file');

        $admin = Assignments::fileForServing($adminId, $fileId);
        p16cExpect($admin !== null, 'admin with courses.view cannot download');

        return 'owner + admin only';
    });

    p16cCheck('an expired deadline blocks new attempts', function () use (
        $adminId,
        $studentId,
        $courseId,
        &$closedAssignmentId
    ) {
        $created = p16cOk(Assignments::create($adminId, [
            'course_id'       => (string) $courseId,
            'title_ar'        => 'واجب منتهي',
            'title_en'        => 'Closed assignment',
            'instructions_ar' => '',
            'instructions_en' => '',
            'max_score'       => '50',
            'due_at'          => '01/01/2020',
            'is_published'    => '1',
        ]), 'create closed assignment');
        $closedAssignmentId = (int) $created['id'];

        $text = p16cTemp('txt', 'late work');
        $result = Assignments::submit($studentId, $closedAssignmentId, [
            p16cUpload($text, 'late.txt', 'text/plain'),
        ]);

        p16cExpect(($result['ok'] ?? null) === false, 'late submission accepted');
        p16cExpect((string) ($result['errors']['files'] ?? '') === 'closed', 'wrong closed error');

        return 'closed before storing files';
    });

    p16cCheck('deleting an assignment removes attempts, rows and stored files', function () use (
        $adminId,
        $assignmentId,
        $storedPaths
    ) {
        foreach ($storedPaths as $path) {
            p16cExpect(SubmissionMedia::absolutePath($path) !== null, 'stored file already missing: ' . $path);
        }

        p16cOk(Assignments::delete($adminId, $assignmentId), 'delete assignment');

        p16cExpect(DB::fetch('SELECT id FROM nv_assignments WHERE id = ?', [$assignmentId]) === null, 'assignment row remains');
        p16cExpect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ?', [$assignmentId]) === 0,
            'submission rows remain'
        );

        foreach ($storedPaths as $path) {
            p16cExpect(SubmissionMedia::absolutePath($path) === null, 'file was not removed: ' . $path);
        }

        return 'rows + files removed';
    });
} finally {
    if ($closedAssignmentId > 0) {
        $rows = DB::fetchAll(
            'SELECT f.path FROM nv_assignment_files f
             INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id
             WHERE s.assignment_id = ?',
            [$closedAssignmentId]
        );
        foreach ($rows as $row) {
            SubmissionMedia::deleteStored((string) $row['path']);
        }
        DB::execute('DELETE FROM nv_assignments WHERE id = ?', [$closedAssignmentId]);
    }

    if ($assignmentId > 0) {
        $rows = DB::fetchAll(
            'SELECT f.path FROM nv_assignment_files f
             INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id
             WHERE s.assignment_id = ?',
            [$assignmentId]
        );
        foreach ($rows as $row) {
            SubmissionMedia::deleteStored((string) $row['path']);
        }
        DB::execute('DELETE FROM nv_assignments WHERE id = ?', [$assignmentId]);
    }

    foreach ([$assignmentId, $closedAssignmentId] as $cleanupId) {
        if ($cleanupId > 0) {
            foreach ([$studentId, $adminId, $outsiderId] as $cleanupUser) {
                @rmdir(NV_BASE_PATH . '/storage/private/uploads/submissions/' . $cleanupId . '/' . $cleanupUser);
            }
            @rmdir(NV_BASE_PATH . '/storage/private/uploads/submissions/' . $cleanupId);
        }
    }

    if ($courseId > 0) {
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    DB::execute("DELETE FROM nv_activity_log WHERE target_type = 'assignment' AND actor_user_id = ?", [$adminId]);
    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', ['phase16c.%@novavix.test']);

    foreach ($tempFiles as $temp) {
        @unlink($temp);
    }
}

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 16C assignments suite' . PHP_EOL;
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
echo 'Phase 16C: ' . $passed . ' passed, ' . $failed . ' failed.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
