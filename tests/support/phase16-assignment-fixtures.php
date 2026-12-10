<?php

declare(strict_types=1);

/**
 * Test-only fixtures for the Phase 16C assignment browser checks.
 *
 * Usage:
 *   php tests/support/phase16-assignment-fixtures.php seed <state.json>
 *   php tests/support/phase16-assignment-fixtures.php cleanup <state.json>
 *
 * Only the isolated *_test database is touched. Cleanup removes the temporary
 * course, assignment, submissions, stored documents and local sample files.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\AdminCourses;
use App\Services\SubmissionMedia;

if (!str_ends_with((string) DB::databaseName(), '_test')) {
    fwrite(STDERR, "Refusing to run fixtures outside a *_test database.\n");
    exit(1);
}

$command = $argv[1] ?? '';
$stateFile = $argv[2] ?? '';

if (!in_array($command, ['seed', 'cleanup'], true) || $stateFile === '') {
    fwrite(STDERR, "usage: seed|cleanup <state.json>\n");
    exit(2);
}

function p16AssignFail(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

if ($command === 'cleanup') {
    $state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;

    if (is_array($state)) {
        $courseId = (int) ($state['course_id'] ?? 0);
        $userIds = array_values(array_map('intval', (array) ($state['user_ids'] ?? [])));

        if ($courseId > 0) {
            $assignmentIds = array_map(
                static fn (array $row): int => (int) $row['id'],
                DB::fetchAll('SELECT id FROM nv_assignments WHERE course_id = ?', [$courseId])
            );

            if ($assignmentIds !== []) {
                $placeholders = implode(',', array_fill(0, count($assignmentIds), '?'));
                $files = DB::fetchAll(
                    'SELECT f.path FROM nv_assignment_files f
                     INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id
                     WHERE s.assignment_id IN (' . $placeholders . ')',
                    $assignmentIds
                );

                foreach ($files as $file) {
                    SubmissionMedia::deleteStored((string) $file['path']);
                }

                DB::execute(
                    'DELETE FROM nv_assignments WHERE id IN (' . $placeholders . ')',
                    $assignmentIds
                );

                foreach ($assignmentIds as $assignmentId) {
                    foreach ($userIds as $userId) {
                        @rmdir(NV_BASE_PATH . '/storage/private/uploads/submissions/' . $assignmentId . '/' . $userId);
                    }
                    @rmdir(NV_BASE_PATH . '/storage/private/uploads/submissions/' . $assignmentId);
                }
            }

            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$courseId]);
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
        }

        if ($userIds !== []) {
            $placeholders = implode(',', array_fill(0, count($userIds), '?'));
            DB::execute(
                "DELETE FROM nv_activity_log WHERE target_type = 'assignment' AND actor_user_id IN (" . $placeholders . ')',
                $userIds
            );
        }

        DB::execute('DELETE FROM nv_users WHERE email LIKE ?', ['phase16c.ui.%@novavix.test']);

        foreach (['text_path', 'pdf_path', 'second_path', 'bad_path'] as $key) {
            $path = (string) ($state[$key] ?? '');

            if ($path !== '' && is_file($path)) {
                @unlink($path);
            }
        }
    }

    @unlink($stateFile);
    echo "cleanup-ok\n";
    exit(0);
}

$adminRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'super_admin'");
$studentRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");

if ($adminRoleId <= 0 || $studentRoleId <= 0) {
    p16AssignFail('roles are missing');
}

$suffix = bin2hex(random_bytes(5));
$password = password_hash('Phase16CPass!', PASSWORD_DEFAULT);

$makeUser = static function (int $roleId, string $label, string $first, string $last) use ($password): int {
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, 'phase16c.ui.' . $label . '@novavix.test', $password, 'active']
    );

    return DB::lastInsertId();
};

$adminId = $makeUser($adminRoleId, 'admin', 'Phase16C', 'Admin');
$studentId = $makeUser($studentRoleId, 'student', 'Phase16C', 'Student');
$outsiderId = $makeUser($studentRoleId, 'outsider', 'Phase16C', 'Outsider');

$adminRow = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$adminId]);
$_SESSION['auth_user_id'] = $adminId;
$_SESSION['auth_session_version'] = (int) ($adminRow['session_version'] ?? 0);
$_SESSION['auth_started_at'] = time();
$_SESSION['auth_last_seen'] = time();

$title = 'Phase 16C course ' . $suffix;
$course = AdminCourses::create($adminId, [
    'title_ar' => $title,
    'title_en' => $title,
    'slug' => 'p16c-ui-' . $suffix,
    'summary_ar' => 'fixture',
    'summary_en' => 'fixture',
    'description_ar' => 'fixture',
    'description_en' => 'fixture',
    'level' => 'beginner',
    'duration' => '1 hour',
    'price' => '',
    'discount_price' => '',
    'is_free' => '1',
    'status' => 'published',
]);

if (($course['ok'] ?? false) !== true) {
    p16AssignFail('course create failed: ' . json_encode($course));
}

$courseId = (int) $course['id'];

DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
     VALUES (?, ?, ?, ?, NOW())',
    [$studentId, $courseId, 'active', 'self']
);

$tempDir = NV_BASE_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'temp';

if (!is_dir($tempDir)) {
    @mkdir($tempDir, 0775, true);
}

$textPath = $tempDir . DIRECTORY_SEPARATOR . 'p16c-' . $suffix . '-answer.txt';
$pdfPath = $tempDir . DIRECTORY_SEPARATOR . 'p16c-' . $suffix . '-answer.pdf';
$secondPath = $tempDir . DIRECTORY_SEPARATOR . 'p16c-' . $suffix . '-second.txt';
$badPath = $tempDir . DIRECTORY_SEPARATOR . 'p16c-' . $suffix . '-bad.php';

file_put_contents($textPath, "Phase 16C first answer\n");
file_put_contents($pdfPath, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");
file_put_contents($secondPath, "Phase 16C second answer\n");
file_put_contents($badPath, "<?php echo 'no';");

$state = [
    'course_id' => $courseId,
    'course_title' => $title,
    'admin_id' => $adminId,
    'student_id' => $studentId,
    'outsider_id' => $outsiderId,
    'user_ids' => [$adminId, $studentId, $outsiderId],
    'admin_email' => 'phase16c.ui.admin@novavix.test',
    'student_email' => 'phase16c.ui.student@novavix.test',
    'outsider_email' => 'phase16c.ui.outsider@novavix.test',
    'password' => 'Phase16CPass!',
    'text_path' => $textPath,
    'pdf_path' => $pdfPath,
    'second_path' => $secondPath,
    'bad_path' => $badPath,
];

file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo json_encode($state, JSON_UNESCAPED_SLASHES) . PHP_EOL;
