<?php

declare(strict_types=1);

/**
 * Phase 27 — service-level tests (assignments tasks/Code Lab snapshots/ZIP,
 * correction feedback, attendance, learning path stages, theme manager,
 * PHP runner availability honesty).
 *
 * Run: C:\xampp\php\php.exe tests\phase27.php
 * Isolated *_test database only. All fixtures are removed in finally.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Core\Settings;
use App\Services\AdminLearningPaths;
use App\Services\AdminPolicy;
use App\Services\AssignmentPhase27;
use App\Services\Assignments;
use App\Services\Attendance;
use App\Services\CodeLabPhp;
use App\Services\PathStages;
use App\Services\SubmissionMedia;
use App\Services\ThemeManager;

$results = [];
$tempFiles = [];

function p27Check(string $name, callable $test): void
{
    global $results;
    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p27Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $result */
function p27Ok(array $result, string $context): array
{
    if (($result['ok'] ?? null) !== true) {
        throw new RuntimeException($context . ' expected ok, got ' . (json_encode($result, JSON_UNESCAPED_UNICODE) ?: '?'));
    }
    return $result;
}

/** @param array<string, mixed> $result */
function p27Err(array $result, string $reason, string $context): void
{
    if (($result['ok'] ?? null) !== false) {
        throw new RuntimeException($context . ' expected failure, got ok');
    }
    if ((string) ($result['reason'] ?? '') !== $reason) {
        throw new RuntimeException($context . ' expected reason ' . $reason . ', got ' . (string) ($result['reason'] ?? '?'));
    }
}

function p27User(int $roleId, string $label, string $suffix): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase27', $label, 'phase27.' . $label . '.' . $suffix . '@novavix.test',
            '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'active']
    );
    return DB::lastInsertId();
}

/** @return array<string, mixed> */
function p27Actor(int $userId): array
{
    $row = DB::fetch(
        'SELECT u.*, r.name AS role_name FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id WHERE u.id = ?',
        [$userId]
    );
    if ($row === null) {
        throw new RuntimeException('actor missing ' . $userId);
    }
    return $row;
}

function p27Course(string $slug, int $instructorId, int $adminId, string $status = 'published'): int
{
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        ['كورس ف27 ' . $slug, 'p27-' . $slug, 'ملخص', 'وصف', 'beginner', '1 hour', '0.00', 1,
            $status, $instructorId, $adminId, $adminId]
    );
    return DB::lastInsertId();
}

function p27Lesson(int $courseId, int $adminId, string $title, string $mode = 'manual', string $status = 'published'): int
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?)',
        [$courseId, 'قسم ' . $title, 1, $adminId, $adminId]
    );
    $sectionId = DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, content_type, duration_seconds,
                                        sort_order, is_free, is_visible, attendance_mode, created_by, updated_by)
         VALUES (?, ?, ?, "text", 600, 1, 1, 1, ?, ?, ?)',
        [$courseId, $sectionId, $title, $mode, $adminId, $adminId]
    );
    return DB::lastInsertId();
}

function p27Enroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$userId, $courseId]
    );
}

function p27Temp(string $extension, string $contents): string
{
    global $tempFiles;
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p27-' . bin2hex(random_bytes(8)) . '.' . $extension;
    file_put_contents($path, $contents);
    $tempFiles[] = $path;
    return $path;
}

/** @return array<string, mixed> */
function p27Upload(string $path, string $name, string $mime): array
{
    return [
        'name' => $name,
        'type' => $mime,
        'tmp_name' => $path,
        'error' => UPLOAD_ERR_OK,
        'size' => (int) filesize($path),
    ];
}

/** @return string */
function p27Zip(array $entries): string
{
    $path = p27Temp('zip', '');
    @unlink($path);
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('cannot create test zip');
    }
    foreach ($entries as $name => $content) {
        $zip->addFromString((string) $name, (string) $content);
    }
    $zip->close();
    return $path;
}

$suffix = bin2hex(random_bytes(5));
$adminRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'admin'");
$instructorRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'instructor'");
$studentRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
p27Expect($adminRoleId > 0 && $instructorRoleId > 0 && $studentRoleId > 0, 'roles missing');

$adminId = p27User($adminRoleId, 'admin', $suffix);
$instA = p27User($instructorRoleId, 'insta', $suffix);
$instB = p27User($instructorRoleId, 'instb', $suffix);
$student1 = p27User($studentRoleId, 'student1', $suffix);
$student2 = p27User($studentRoleId, 'student2', $suffix);
$outsider = p27User($studentRoleId, 'outsider', $suffix);
$userIds = [$adminId, $instA, $instB, $student1, $student2, $outsider];

$courseIds = [];
$assignmentIds = [];
$pathIds = [];
$origThemes = [];
$origActiveKey = null;
$origDefaultKey = null;

try {
    p27Check('migration 030 schema is available on the test database only', function () {
        p27Expect(AssignmentPhase27::supports(), 'assignments phase27 unsupported');
        p27Expect(Assignments::supportsPhase27(), 'Assignments::supportsPhase27 false');
        p27Expect(Attendance::supports(), 'attendance unsupported');
        p27Expect(PathStages::supports(), 'path stages unsupported');
        p27Expect(ThemeManager::supports(), 'theme manager unsupported');
        p27Expect(str_ends_with((string) DB::databaseName(), '_test'), 'not on a *_test database');
        return 'assignments + attendance + stages + themes';
    });

    $courseA = p27Course($suffix . '-a', $instA, $adminId);
    $courseB = p27Course($suffix . '-b', $instB, $adminId);
    $courseC = p27Course($suffix . '-c', $instA, $adminId, 'draft');
    $courseIds = [$courseA, $courseB, $courseC];
    $lessonA = p27Lesson($courseA, $adminId, 'درس حضور أ ' . $suffix, 'manual');
    $lessonB = p27Lesson($courseB, $adminId, 'درس حضور ب ' . $suffix, 'manual');
    $lessonNone = p27Lesson($courseA, $adminId, 'درس بدون حضور ' . $suffix, 'none');
    p27Enroll($student1, $courseA);
    p27Enroll($student1, $courseB);
    p27Enroll($student2, $courseA);
    p27Enroll($student2, $courseB);

    // ---------------------------------------------------------------
    // Assignment tasks + sanitisation + publish scheduling
    // ---------------------------------------------------------------
    p27Check('task normalization validates titles, score limits, sum and rich HTML', function () {
        $errors = [];
        $tasks = AssignmentPhase27::normalizeTasks(['tasks_json' => json_encode([
            ['title_ar' => 'المهمة الأولى', 'description_ar' => '<p>نص<script>alert(1)</script><b>عريض</b></p>', 'required_files' => 'index.html, style.css', 'max_score' => '60'],
            ['title_ar' => 'المهمة الثانية', 'description_ar' => 'وصف', 'required_files' => "assets\\app.js\n../secret.txt", 'max_score' => '40', 'notes_ar' => '<a href="javascript:alert(1)">x</a>ملاحظة'],
            ['title_ar' => 'محذوفة', 'deleted' => true],
        ], JSON_UNESCAPED_UNICODE)], 100.0, $errors);
        p27Expect($errors === [], 'valid tasks produced errors: ' . json_encode($errors, JSON_UNESCAPED_UNICODE));
        p27Expect(count($tasks) === 2, 'deleted placeholder not ignored');
        p27Expect(!str_contains((string) $tasks[0]['description_ar'], '<script'), 'script not stripped');
        p27Expect(!str_contains((string) $tasks[1]['notes_ar'], 'javascript:'), 'javascript url not stripped');
        p27Expect(!str_contains((string) $tasks[1]['required_files'], '..'), 'traversal cleaned: ' . $tasks[1]['required_files']);

        $errors = [];
        $bad = AssignmentPhase27::normalizeTasks(['tasks' => [['title_ar' => 'بلا عنوان', 'max_score' => '10']]], 100.0, $errors);
        p27Expect(count($bad) === 1 && $errors === [], 'plain tasks + score ok');

        $errors = [];
        AssignmentPhase27::normalizeTasks(['tasks' => [['title_ar' => '']]], 100.0, $errors);
        p27Expect(($errors['tasks'] ?? '') === 'task_title_required', 'empty title not rejected');

        $errors = [];
        AssignmentPhase27::normalizeTasks(['tasks' => [
            ['title_ar' => 'أ', 'max_score' => '60'],
            ['title_ar' => 'ب', 'max_score' => '50'],
        ]], 100.0, $errors);
        p27Expect(($errors['tasks'] ?? '') === 'task_score_sum_exceeds_max', 'score sum > max accepted');

        $errors = [];
        AssignmentPhase27::normalizeTasks(['tasks' => [['title_ar' => 'ج', 'max_score' => '300']]], 100.0, $errors);
        p27Expect(($errors['tasks'] ?? '') === 'task_score_exceeds_max', 'task score > assignment max accepted');

        $errors = [];
        AssignmentPhase27::normalizeTasks(['tasks_json' => '{bad json'], 100.0, $errors);
        p27Expect(($errors['tasks'] ?? '') === 'invalid_tasks', 'invalid json accepted');

        $rich = AssignmentPhase27::renderRich("سطر1\nسطر2 <b>x</b>");
        p27Expect(str_contains($rich, '<b>x</b>') && !str_contains($rich, '<script'), 'renderRich mismatch: ' . $rich);
        return 'XSS stripped + score rules + deleted rows + rich text';
    });

    $mainId = 0;
    $futureId = 0;
    $zipId = 0;
    $noZipId = 0;
    $taskIds = [];
    $zipPath = '';
    $noZipPath = '';

    p27Check('assignment create stores tasks, sanitized instructions, publish_at and methods', function () use (
        $instA, $courseA, $suffix, &$mainId, &$futureId, &$assignmentIds, &$taskIds
    ) {
        $tasksJson = json_encode([
            ['title_ar' => 'مهمة الصفحة', 'description_ar' => '<p>أنشئ صفحة</p>', 'required_files' => 'index.html', 'max_score' => '60'],
            ['title_ar' => 'مهمة التنسيق', 'description_ar' => '<p>أضف تنسيقًا</p><img src=x onerror=alert(1)>', 'required_files' => 'style.css', 'max_score' => '40'],
        ], JSON_UNESCAPED_UNICODE);

        $created = p27Ok(Assignments::create($instA, [
            'course_id' => (string) $courseA,
            'title_ar' => 'واجب ف27 الرئيسي ' . $suffix,
            'description_ar' => 'وصف مختصر',
            'instructions_ar' => '<h3>خطوات</h3><p>افتح Code Lab<script>alert(2)</script></p><a href="javascript:alert(1)">x</a>',
            'max_score' => '100',
            'deadline_preset' => 'none',
            'publish_at' => (new DateTimeImmutable('now', new DateTimeZone(ThemeManager::TIMEZONE)))->modify('-1 hour')->format('Y-m-d\TH:i'),
            'allow_text' => '1',
            'allow_files' => '1',
            'allow_links' => '0',
            'allow_zip' => '1',
            'allow_code_lab' => '1',
            'allow_resubmission' => '1',
            'max_attempts' => '2',
            'late_policy' => 'allow',
            'allowed_types' => ['zip', 'pdf'],
            'max_file_mb' => '2',
            'is_published' => '1',
            'tasks_json' => $tasksJson,
        ]), 'create main assignment');
        $mainId = (int) $created['id'];
        $assignmentIds[] = $mainId;

        $row = DB::fetch('SELECT * FROM nv_assignments WHERE id = ?', [$mainId]);
        p27Expect($row !== null, 'assignment row missing');
        p27Expect((int) $row['allow_zip'] === 1 && (int) $row['allow_code_lab'] === 1, 'method flags not stored');
        p27Expect(!empty($row['publish_at']), 'publish_at not stored');
        p27Expect(!str_contains((string) $row['instructions_ar'], '<script') && !str_contains((string) $row['instructions_ar'], 'javascript:'), 'instructions not sanitized');

        $tasks = AssignmentPhase27::tasksForAssignment($mainId);
        p27Expect(count($tasks) === 2, 'expected 2 stored tasks, got ' . count($tasks));
        $taskIds = [(int) $tasks[0]['id'], (int) $tasks[1]['id']];
        p27Expect($tasks[0]['required_files'] === 'index.html' && $tasks[1]['required_files'] === 'style.css', 'required files mismatch');
        p27Expect((float) $tasks[0]['max_score'] === 60.0 && (float) $tasks[1]['max_score'] === 40.0, 'task scores mismatch');
        p27Expect(!str_contains((string) $tasks[1]['description_html'], 'onerror'), 'task description img onerror not stripped: ' . $tasks[1]['description_html']);

        // Update reorders tasks and removes one, verify delete/upsert semantics.
        $keepId = $taskIds[0];
        $updated = p27Ok(Assignments::update($instA, $mainId, [
            'course_id' => (string) $courseA,
            'title_ar' => 'واجب ف27 الرئيسي ' . $suffix,
            'description_ar' => 'وصف مختصر',
            'instructions_ar' => '<p>محدث</p>',
            'max_score' => '100',
            'deadline_preset' => 'none',
            'publish_at' => (new DateTimeImmutable('now', new DateTimeZone(ThemeManager::TIMEZONE)))->modify('-1 hour')->format('Y-m-d\TH:i'),
            'allow_text' => '1',
            'allow_files' => '1',
            'allow_links' => '0',
            'allow_zip' => '1',
            'allow_code_lab' => '1',
            'allow_resubmission' => '1',
            'max_attempts' => '2',
            'late_policy' => 'allow',
            'allowed_types' => ['zip', 'pdf'],
            'max_file_mb' => '2',
            'is_published' => '1',
            'tasks_json' => json_encode([
                ['id' => $keepId, 'title_ar' => 'مهمة الصفحة محدثة', 'required_files' => 'index.html', 'max_score' => '60'],
                ['title_ar' => 'مهمة التنسيق', 'required_files' => 'style.css', 'max_score' => '40'],
            ], JSON_UNESCAPED_UNICODE),
        ]), 'update tasks');
        $tasks2 = AssignmentPhase27::tasksForAssignment($mainId);
        p27Expect(count($tasks2) === 2, 'task count after update wrong');
        p27Expect((int) $tasks2[0]['id'] === $keepId && $tasks2[0]['title_ar'] === 'مهمة الصفحة محدثة', 'existing task not updated in place');
        $taskIds = [(int) $tasks2[0]['id'], (int) $tasks2[1]['id']];

        $future = p27Ok(Assignments::create($instA, [
            'course_id' => (string) $courseA,
            'title_ar' => 'واجب مجدول ' . $suffix,
            'instructions_ar' => 'لاحقًا',
            'max_score' => '10',
            'deadline_preset' => 'none',
            'publish_at' => (new DateTimeImmutable('now', new DateTimeZone(ThemeManager::TIMEZONE)))->modify('+2 days')->format('Y-m-d\TH:i'),
            'allow_text' => '1', 'allow_files' => '1', 'allow_links' => '0',
            'allow_zip' => '1', 'allow_code_lab' => '1',
            'allowed_types' => ['pdf'], 'max_file_mb' => '1',
            'is_published' => '1',
        ]), 'create future assignment');
        $futureId = (int) $future['id'];
        $assignmentIds[] = $futureId;

        $badPublish = Assignments::create($instA, [
            'course_id' => (string) $courseA, 'title_ar' => 'وقت نشر خاطئ ' . $suffix,
            'max_score' => '10', 'publish_at' => 'not-a-date', 'is_published' => '1',
        ]);
        p27Expect(($badPublish['ok'] ?? null) === false && isset($badPublish['errors']['publish_at']), 'invalid publish date accepted');
        return '2 tasks, sanitized HTML, update-in-place, future publish stored';
    });

    p27Check('student list hides future-published assignment and respects enrollment', function () use ($student1, $outsider, $mainId, $futureId) {
        $list = p27Ok(Assignments::studentList($student1), 'student list');
        $items = (array) ($list['items'] ?? $list);
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item) && isset($item['id'])) {
                $ids[] = (int) $item['id'];
            }
        }
        p27Expect(in_array($mainId, $ids, true), 'published assignment missing for enrolled student');
        p27Expect(!in_array($futureId, $ids, true), 'future publish leaked into student list');

        $ctxFuture = AssignmentPhase27::assignmentForStudent($student1, $futureId, true);
        p27Expect(($ctxFuture['ok'] ?? null) === false && ($ctxFuture['reason'] ?? '') === 'not_found', 'future assignment accessible');

        $ctxOutsider = AssignmentPhase27::assignmentForStudent($outsider, $mainId, true);
        p27Expect(($ctxOutsider['ok'] ?? null) === false && ($ctxOutsider['reason'] ?? '') === 'forbidden', 'outsider got assignment context');
        $ctxStudent = p27Ok(AssignmentPhase27::assignmentForStudent($student1, $mainId, true), 'enrolled assignment context');
        p27Expect(count($ctxStudent['tasks']) === 2, 'context tasks wrong');
        return 'future hidden + enrollment enforced';
    });

    $project1 = 0;
    $project2 = 0;
    $submission1 = 0;
    $snapshot1 = 0;

    p27Check('Code Lab assignment project is created once per user/assignment with task starter files', function () use (
        $student1, $student2, $outsider, $mainId, $futureId, &$project1, &$project2, &$taskIds
    ) {
        p27Expect(count($taskIds) === 2, 'task ids missing');
        $created = p27Ok(AssignmentPhase27::ensureAssignmentProject($student1, $mainId), 'ensure project student1');
        $project1 = (int) $created['project_id'];
        p27Expect($project1 > 0, 'project id missing');
        $again = p27Ok(AssignmentPhase27::ensureAssignmentProject($student1, $mainId), 'ensure project again');
        p27Expect((int) $again['project_id'] === $project1, 'project duplicated on second call');
        p27Expect((int) DB::scalar('SELECT COUNT(*) FROM nv_lab_projects WHERE user_id = ? AND assignment_id = ?', [$student1, $mainId]) === 1, 'duplicate project rows');

        $paths = array_map(
            static fn (array $r): string => (string) $r['path'],
            DB::fetchAll('SELECT path FROM nv_lab_files WHERE project_id = ? ORDER BY path', [$project1])
        );
        p27Expect(in_array('task-' . $taskIds[0] . '/index.html', $paths, true), 'task1 starter missing: ' . implode(',', $paths));
        p27Expect(in_array('task-' . $taskIds[1] . '/index.html', $paths, true), 'task2 starter missing');

        $created2 = p27Ok(AssignmentPhase27::ensureAssignmentProject($student2, $mainId), 'ensure project student2');
        $project2 = (int) $created2['project_id'];
        p27Expect($project2 > 0 && $project2 !== $project1, 'student2 reused student1 project');

        $out = AssignmentPhase27::ensureAssignmentProject($outsider, $mainId);
        p27Err($out, 'forbidden', 'outsider ensure project');

        $futureCtx = AssignmentPhase27::ensureAssignmentProject($student1, $futureId);
        p27Err($futureCtx, 'not_found', 'future assignment project');

        $foreign = AssignmentPhase27::assignmentForStudent($outsider, $mainId, true);
        p27Err($foreign, 'forbidden', 'outsider assignment context');
        return 'projects ' . $project1 . ' / ' . $project2 . ' with task folders';
    });

    p27Check('snapshot submit validates required files, preserves unsaved edits and stays immutable', function () use (
        $student1, $student2, $mainId, &$project1, &$taskIds, &$submission1, &$snapshot1
    ) {
        // Missing style.css on task 2 must be rejected.
        $missing = AssignmentPhase27::submitFromCodeLab($student1, $mainId, $project1);
        p27Err($missing, 'validation', 'missing required file');
        p27Expect(str_starts_with((string) ($missing['errors']['files'] ?? ''), 'missing_required:'), 'unexpected missing error: ' . json_encode($missing, JSON_UNESCAPED_UNICODE));

        // Ownership: student2 cannot submit student1's project.
        $foreign = AssignmentPhase27::submitFromCodeLab($student2, $mainId, $project1);
        p27Err($foreign, 'forbidden', 'foreign project submit');

        // Fill required files.
        DB::execute(
            'UPDATE nv_lab_files SET content = ? WHERE project_id = ? AND path = ?',
            ["<!doctype html><h1>النسخة الأولى</h1>", $project1, 'task-' . $taskIds[0] . '/index.html']
        );
        DB::execute(
            'INSERT INTO nv_lab_files (project_id, path, language, content, size_bytes) VALUES (?, ?, ?, ?, ?)',
            [$project1, 'task-' . $taskIds[1] . '/style.css', 'css', 'body{color:gold}', 16]
        );

        $sub = p27Ok(AssignmentPhase27::submitFromCodeLab($student1, $mainId, $project1), 'submit snapshot');
        $submission1 = (int) $sub['id'];
        $snapshot1 = (int) $sub['snapshot_id'];
        p27Expect((int) $sub['attempt_no'] === 1 && $sub['status'] === 'submitted', 'attempt/status wrong');
        p27Expect((int) $sub['files_count'] === 3 && (int) $sub['tasks_count'] === 2, 'files/tasks count wrong');
        p27Expect((int) DB::scalar('SELECT snapshot_id FROM nv_assignment_submissions WHERE id = ?', [$submission1]) === $snapshot1, 'submission snapshot_id not linked');

        $files = Assignments::snapshotFilesFor($snapshot1, true);
        p27Expect(count($files) === 3, 'snapshot file count wrong');
        $first = null;
        foreach ($files as $f) {
            if ((string) $f['path'] === 'task-' . $taskIds[0] . '/index.html') {
                $first = (string) $f['content'];
            }
        }
        p27Expect($first !== null && str_contains($first, 'النسخة الأولى'), 'snapshot content missing');

        // Later edits must not modify the snapshot.
        DB::execute(
            'UPDATE nv_lab_files SET content = ? WHERE project_id = ? AND path = ?',
            ['<h1>النسخة الثانية</h1>', $project1, 'task-' . $taskIds[0] . '/index.html']
        );
        $after = Assignments::snapshotFilesFor($snapshot1, true);
        $still = '';
        foreach ($after as $f) {
            if ((string) $f['path'] === 'task-' . $taskIds[0] . '/index.html') {
                $still = (string) $f['content'];
            }
        }
        p27Expect(str_contains($still, 'النسخة الأولى') && !str_contains($still, 'النسخة الثانية'), 'snapshot was mutated by later edit');

        $rows = Assignments::submissionTasksFor($submission1);
        p27Expect(count($rows) === 2, 'submission task rows wrong');
        p27Expect($rows[0]['task_title'] === 'مهمة الصفحة محدثة' && $rows[0]['status'] === 'pending', 'submission task snapshot title/status wrong');
        p27Expect(($rows[0]['files'][0]['path'] ?? '') !== '', 'submission task files missing');

        // Second attempt allowed (max 2).
        $second = p27Ok(AssignmentPhase27::submitFromCodeLab($student1, $mainId, $project1), 'submit attempt 2');
        p27Expect((int) $second['attempt_no'] === 2, 'attempt_no wrong');
        $third = AssignmentPhase27::submitFromCodeLab($student1, $mainId, $project1);
        p27Err($third, 'validation', 'attempt 3');
        p27Expect(($third['errors']['files'] ?? '') === 'too_many_attempts', 'third attempt error wrong');
        return 'immutable snapshot ' . $snapshot1 . ', 2 attempts max';
    });

    p27Check('ZIP validation rejects traversal, absolute paths, dangerous files and fake archives', function () use ($student2, $courseA, $instA, $suffix, &$zipId, &$assignmentIds) {
        $valid = p27Zip(['index.html' => '<h1>ok</h1>', 'assets/app.js' => 'console.log(1);']);
        $res = p27Ok(AssignmentPhase27::validateZipFile(p27Upload($valid, 'project.zip', 'application/zip')), 'valid zip');
        p27Expect(count($res['entries']) === 2, 'valid zip entries wrong');

        $cases = [
            'traversal' => ['../evil.html' => 'x'],
            'absolute' => ['/etc/passwd' => 'x'],
            'backslash' => ['a\\b.html' => 'x'],
            'macos' => ['__MACOSX/._x' => 'x'],
            'exe' => ['app.exe' => 'MZ'],
            'phtml' => ['shell.phtml' => '<?php'],
            'htaccess' => ['.htaccess' => 'deny'],
        ];
        foreach ($cases as $label => $entries) {
            $zipFile = p27Zip($entries);
            $out = AssignmentPhase27::validateZipFile(p27Upload($zipFile, 'bad.zip', 'application/zip'));
            p27Expect(($out['ok'] ?? null) === false, $label . ' zip accepted');
            $expected = in_array($label, ['exe', 'phtml'], true) ? 'zip_dangerous_file' : 'zip_unsafe_path';
            p27Expect(($out['error'] ?? '') === $expected, $label . ' wrong error: ' . ($out['error'] ?? '?'));
        }

        $notZip = p27Temp('zip', 'this is not a zip file');
        $out = AssignmentPhase27::validateZipFile(p27Upload($notZip, 'fake.zip', 'application/zip'));
        p27Expect(($out['ok'] ?? null) === false && ($out['error'] ?? '') === 'invalid_zip', 'fake zip accepted');

        $empty = AssignmentPhase27::validateZipFile(['name' => 'x.zip', 'tmp_name' => '/does/not/exist', 'error' => 0, 'size' => 0]);
        p27Expect(($empty['ok'] ?? null) === false && ($empty['error'] ?? '') === 'upload_failed', 'missing upload accepted');

        // Real upload flow on a ZIP-enabled assignment.
        $created = p27Ok(Assignments::create($instA, [
            'course_id' => (string) $courseA, 'title_ar' => 'واجب ZIP ' . $suffix,
            'instructions_ar' => 'ارفع ZIP', 'max_score' => '50', 'deadline_preset' => 'none',
            'allow_text' => '1', 'allow_files' => '1', 'allow_links' => '0',
            'allow_zip' => '1', 'allow_code_lab' => '1', 'allowed_types' => ['zip'], 'max_file_mb' => '2',
            'max_attempts' => '2', 'late_policy' => 'allow', 'is_published' => '1',
        ]), 'create zip assignment');
        $zipId = (int) $created['id'];
        $assignmentIds[] = $zipId;

        $badZip = p27Zip(['../evil.html' => 'x']);
        $rej = Assignments::submit($student2, $zipId, [p27Upload($badZip, 'bad.zip', 'application/zip')], []);
        p27Err($rej, 'validation', 'traversal zip submit');
        p27Expect(($rej['errors']['files'] ?? '') === 'zip_unsafe_path', 'traversal zip error wrong');

        $ok = p27Ok(Assignments::submit($student2, $zipId, [p27Upload($valid, 'project.zip', 'application/zip')], []), 'valid zip submit');
        $subId = (int) $ok['id'];
        $row = DB::fetch('SELECT source, zip_entries_json FROM nv_assignment_submissions WHERE id = ?', [$subId]);
        p27Expect((string) $row['source'] === 'upload', 'upload source wrong');
        $entries = json_decode((string) $row['zip_entries_json'], true);
        p27Expect(is_array($entries) && count($entries) === 2, 'zip_entries_json missing');
        $storedPath = (string) DB::scalar('SELECT path FROM nv_assignment_files WHERE submission_id = ?', [$subId]);
        $abs = SubmissionMedia::absolutePath($storedPath);
        p27Expect($abs !== null && is_file($abs) && pathinfo($abs, PATHINFO_EXTENSION) === 'zip', 'zip not stored privately as archive');
        p27Expect(count(Assignments::submissionTasksFor($subId)) === 1, 'implicit submission task row missing');
        return 'valid + ' . count($cases) . ' negative cases + stored archive';
    });

    p27Check('assignment-level zip toggle blocks ZIP uploads', function () use ($student2, $instA, $courseA, $suffix, &$assignmentIds) {
        $created = p27Ok(Assignments::create($instA, [
            'course_id' => (string) $courseA, 'title_ar' => 'واجب بلا ZIP ' . $suffix,
            'instructions_ar' => 'بدون zip', 'max_score' => '50', 'deadline_preset' => 'none',
            'allow_text' => '1', 'allow_files' => '1', 'allow_links' => '0',
            'allow_zip' => '0', 'allow_code_lab' => '1', 'allowed_types' => ['zip', 'pdf'], 'max_file_mb' => '2',
            'is_published' => '1',
        ]), 'create no-zip assignment');
        $noZipId = (int) $created['id'];
        $assignmentIds[] = $noZipId;
        $validZip = p27Zip(['index.html' => 'ok']);
        $res = Assignments::submit($student2, $noZipId, [p27Upload($validZip, 'project.zip', 'application/zip')], []);
        p27Err($res, 'validation', 'zip when disabled');
        p27Expect(($res['errors']['files'] ?? '') === 'zip_not_allowed', 'disable zip error wrong');

        // Code Lab method disabled rejects snapshot submit.
        $noLab = p27Ok(Assignments::create($instA, [
            'course_id' => (string) $courseA, 'title_ar' => 'واجب بلا Code Lab ' . $suffix,
            'instructions_ar' => 'بدون lab', 'max_score' => '50', 'deadline_preset' => 'none',
            'allow_text' => '1', 'allow_files' => '1', 'allow_links' => '0',
            'allow_zip' => '1', 'allow_code_lab' => '0', 'allowed_types' => ['pdf'], 'max_file_mb' => '1',
            'is_published' => '1',
        ]), 'create no-lab assignment');
        $assignmentIds[] = (int) $noLab['id'];
        $ctx = AssignmentPhase27::assignmentForStudent($student2, (int) $noLab['id'], true);
        p27Err($ctx, 'code_lab_disabled', 'no-lab assignment context');
        return 'zip_not_allowed + code_lab_disabled';
    });

    p27Check('correction review validates scores, stores task feedback/notes/history and notifies only after send', function () use (
        $adminId, $instA, $instB, $student1, $mainId, $submission1, $taskIds
    ) {
        $base = [
            'score' => '90',
            'feedback' => 'عمل جيد جدًا',
            'deductions' => "خصم 5 بسبب التنسيق\nخصم 5 بسبب التسمية",
            'mistakes' => 'نسيت alt للصورة',
            'solutions' => 'استخدم flexbox',
            'tips' => 'اقرأ عن semantic HTML',
            'task_scores' => [],
            'task_feedback' => [],
            'notes' => [
                ['body' => 'ملاحظة عامة أولى', 'task_id' => ''],
                ['body' => 'ملاحظة مرتبطة بالمهمة الأولى', 'task_id' => (string) $taskIds[0]],
            ],
        ];

        $rows = Assignments::submissionTasksFor($submission1);
        $rowIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        p27Expect(count($rowIds) === 2, 'submission task rows missing before review');

        $invalid = $base;
        $invalid['score'] = '';
        $res = Assignments::saveCorrection($instA, $submission1, $invalid);
        p27Expect(($res['ok'] ?? null) === false && ($res['reason'] ?? '') === 'validation', 'missing score accepted');

        $tooHigh = $base;
        $tooHigh['score'] = '150';
        $res = Assignments::saveCorrection($instA, $submission1, $tooHigh);
        p27Err($res, 'validation', 'score above max');

        $badTask = $base;
        $badTask['task_scores'] = [$rowIds[0] => '90'];
        $res = Assignments::saveCorrection($instA, $submission1, $badTask);
        p27Err($res, 'validation', 'task score above task max');
        p27Expect(isset($res['errors']['task_score_' . $rowIds[0]]), 'task score error key missing');

        $foreign = Assignments::saveCorrection($instB, $submission1, $base);
        p27Err($foreign, 'forbidden', 'foreign instructor correction');
        $studentTry = Assignments::saveCorrection($student1, $submission1, $base);
        p27Err($studentTry, 'forbidden', 'student correction');

        $okInput = $base;
        $okInput['task_scores'] = [$rowIds[0] => '55', $rowIds[1] => '35'];
        $okInput['task_feedback'] = [$rowIds[0] => 'صفحة ممتازة', $rowIds[1] => 'تنسيق جيد'];
        $saved = p27Ok(Assignments::saveCorrection($instA, $submission1, $okInput), 'save correction');
        p27Expect((float) ($saved['score'] ?? 0) === 90.0, 'saved score wrong');

        $sub = DB::fetch('SELECT status, score, feedback, graded_by, graded_at FROM nv_assignment_submissions WHERE id = ?', [$submission1]);
        p27Expect((string) $sub['status'] === 'graded' && (float) $sub['score'] === 90.0 && (int) $sub['graded_by'] === $instA, 'submission not graded');

        $feedback = Assignments::feedbackForSubmission($submission1, true);
        $kinds = ['deduction' => 0, 'mistake' => 0, 'alternative' => 0, 'tip' => 0, 'note' => 0];
        $linkedNoteTask = null;
        foreach ($feedback as $fb) {
            $kinds[(string) $fb['kind']] = ($kinds[(string) $fb['kind']] ?? 0) + 1;
            p27Expect((int) $fb['is_visible'] === 1 && $fb['sent_at'] !== null, 'feedback not visible/sent');
            if ((string) $fb['kind'] === 'note' && (int) ($fb['task_id'] ?? 0) === $taskIds[0]) {
                $linkedNoteTask = $fb['task_title'];
            }
        }
        p27Expect($kinds['deduction'] === 2 && $kinds['mistake'] === 1 && $kinds['alternative'] === 1 && $kinds['tip'] === 1 && $kinds['note'] === 2, 'feedback kinds wrong: ' . json_encode($kinds));
        p27Expect($linkedNoteTask === 'مهمة الصفحة محدثة', 'note task link wrong: ' . (string) $linkedNoteTask);

        $tasks = Assignments::submissionTasksFor($submission1);
        p27Expect($tasks[0]['status'] === 'reviewed' && (float) $tasks[0]['score'] === 55.0 && $tasks[0]['feedback'] === 'صفحة ممتازة', 'task review not stored');
        p27Expect((float) $tasks[1]['score'] === 35.0, 'task 2 score wrong');

        $history = Assignments::historyForSubmission($submission1);
        p27Expect(count($history) === 1 && $history[0]['action'] === 'feedback_sent' && (float) $history[0]['score'] === 90.0, 'grade history missing');
        p27Expect(count($history[0]['tasks']) === 2, 'history task scores missing');

        $notif = (int) DB::scalar("SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND type = 'grade'", [$student1]);
        p27Expect($notif >= 1, 'student not notified after send');
        return 'kinds ' . json_encode($kinds) . ', task scores + history + notification';
    });

    p27Check('second correction keeps history and requestResubmission reopens attempts', function () use (
        $instA, $student1, $student2, $courseA, $suffix, $mainId, $submission1, &$assignmentIds
    ) {
        $rows = Assignments::submissionTasksFor($submission1);
        $rowIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $saved = p27Ok(Assignments::saveCorrection($instA, $submission1, [
            'score' => '85', 'feedback' => 'تعديل بسيط',
            'task_scores' => [$rowIds[0] => '50', $rowIds[1] => '35'],
            'task_feedback' => [$rowIds[0] => 'راجع التسمية', $rowIds[1] => 'جيد'],
            'deductions' => 'خصم 5', 'mistakes' => '', 'solutions' => '', 'tips' => '', 'notes' => [],
        ]), 'second correction');
        $history = Assignments::historyForSubmission($submission1);
        p27Expect(count($history) === 2 && (float) $history[0]['score'] === 85.0, 'history not appended');
        $rows2 = Assignments::submissionTasksFor($submission1);
        p27Expect((float) $rows2[0]['score'] === 50.0 && $rows2[0]['feedback'] === 'راجع التسمية', 'second review task update failed');

        // A graded submission cannot be flipped to resubmission_requested.
        $gradedReopen = Assignments::requestResubmission($instA, $submission1, 'x');
        p27Err($gradedReopen, 'validation', 'reopen graded');

        $created = p27Ok(Assignments::create($instA, [
            'course_id' => (string) $courseA, 'title_ar' => 'واجب إعادة التسليم ' . $suffix,
            'instructions_ar' => 'سلّم ثم أعد التسليم', 'max_score' => '50', 'deadline_preset' => 'none',
            'allow_text' => '1', 'allow_files' => '1', 'allow_links' => '0',
            'allow_zip' => '1', 'allow_code_lab' => '1', 'allow_resubmission' => '0',
            'allowed_types' => ['pdf'], 'max_file_mb' => '1', 'max_attempts' => '1',
            'late_policy' => 'allow', 'is_published' => '1',
        ]), 'create resub assignment');
        $resubId = (int) $created['id'];
        $assignmentIds[] = $resubId;
        $proj = p27Ok(AssignmentPhase27::ensureAssignmentProject($student2, $resubId), 'resub project');
        $pid = (int) $proj['project_id'];
        DB::execute('UPDATE nv_lab_files SET content = ? WHERE project_id = ? AND path = ?', ['<h1>محاولة 1</h1>', $pid, 'index.html']);
        $first = p27Ok(AssignmentPhase27::submitFromCodeLab($student2, $resubId, $pid), 'first submit');
        p27Expect((int) $first['attempt_no'] === 1, 'first attempt no wrong');
        $blocked = AssignmentPhase27::submitFromCodeLab($student2, $resubId, $pid);
        p27Err($blocked, 'validation', 'resubmit while not requested');
        p27Expect(($blocked['errors']['files'] ?? '') === 'too_many_attempts', 'expected too_many_attempts');

        $reopen = Assignments::requestResubmission($instA, (int) $first['id'], 'أعد تسليم المهمة الأولى');
        p27Ok($reopen, 'request resubmission');
        $status = (string) DB::scalar('SELECT status FROM nv_assignment_submissions WHERE id = ?', [(int) $first['id']]);
        p27Expect($status === 'resubmission_requested', 'status not resubmission_requested: ' . $status);

        DB::execute('UPDATE nv_lab_files SET content = ? WHERE project_id = ? AND path = ?', ['<h1>محاولة 2</h1>', $pid, 'index.html']);
        $second = p27Ok(AssignmentPhase27::submitFromCodeLab($student2, $resubId, $pid), 'resubmit after request');
        p27Expect((int) $second['attempt_no'] === 2, 'resubmit attempt_no wrong: ' . (int) $second['attempt_no']);
        return '2 history entries + resubmission request unlocks attempt 2';
    });

    // ---------------------------------------------------------------
    // Attendance
    // ---------------------------------------------------------------
    p27Check('attendance roster and explicit save enforce ownership, enrolment, statuses and dates', function () use (
        $instA, $instB, $adminId, $student1, $student2, $courseA, $lessonA, $lessonB, $lessonNone
    ) {
        $actorA = p27Actor($instA);
        $actorB = p27Actor($instB);
        $actorAdmin = p27Actor($adminId);

        $coursesA = Attendance::manageableCourses($actorA);
        $idsA = array_map(static fn (array $c): int => (int) $c['id'], $coursesA);
        p27Expect(in_array($courseA, $idsA, true) && !in_array($courseB = (int) DB::scalar('SELECT course_id FROM nv_course_lessons WHERE id = ?', [$lessonB]), $idsA, true), 'manageable courses leaked foreign course');
        $noneLesson = Attendance::lessonForActor($actorA, $lessonNone);
        p27Expect($noneLesson === null, 'lesson without manual attendance returned');

        $roster = Attendance::roster($actorA, $lessonA, '2026-12-10');
        p27Expect($roster !== null && count($roster['students']) === 2, 'roster student count wrong');
        p27Expect((int) $roster['stats']['unrecorded'] === 2, 'unrecorded stat wrong');
        $ids = array_map(static fn (array $s): int => (int) $s['id'], $roster['students']);
        sort($ids);
        $expectedIds = [$student1, $student2];
        sort($expectedIds);
        p27Expect($ids === $expectedIds, 'roster members wrong');

        p27Expect(Attendance::roster($actorB, $lessonA, '2026-12-10') === null, 'foreign instructor read roster');
        p27Expect(Attendance::roster($actorAdmin, $lessonA, '2026-12-10') !== null, 'admin cannot read roster');

        $saved = Attendance::save($actorA, $lessonA, '2026-12-10', [
            $student1 => 'present',
            $student2 => 'late',
            999999 => 'present',
        ], [
            $student1 => 'وصل مبكرًا',
            $student2 => 'تأخر 10 دقائق',
        ]);
        p27Ok($saved, 'save attendance');
        p27Expect((int) $saved['saved'] === 2, 'saved count wrong (foreign student included?)');
        p27Expect((int) DB::scalar('SELECT COUNT(*) FROM nv_attendance_records WHERE lesson_id = ? AND attendance_date = ?', [$lessonA, '2026-12-10']) === 2, 'record count wrong');

        // Re-save same day must update, never duplicate.
        $again = Attendance::save($actorA, $lessonA, '2026-12-10', [$student1 => 'excused', $student2 => 'absent'], [$student1 => 'عذر طبي']);
        p27Ok($again, 're-save attendance');
        p27Expect((int) DB::scalar('SELECT COUNT(*) FROM nv_attendance_records WHERE lesson_id = ? AND attendance_date = ?', [$lessonA, '2026-12-10']) === 2, 'duplicate attendance rows created');
        $row = DB::fetch('SELECT status, notes, instructor_id FROM nv_attendance_records WHERE student_id = ? AND lesson_id = ? AND attendance_date = ?', [$student1, $lessonA, '2026-12-10']);
        p27Expect($row !== null && $row['status'] === 'excused' && $row['notes'] === 'عذر طبي' && (int) $row['instructor_id'] === $instA, 'upsert values wrong');

        $badStatus = Attendance::save($actorA, $lessonA, '2026-12-10', [$student1 => 'sleeping']);
        p27Err($badStatus, 'validation', 'invalid status');
        $badDate = Attendance::save($actorA, $lessonA, '2026-13-99', [$student1 => 'present']);
        p27Err($badDate, 'validation', 'invalid date');
        $future = Attendance::save($actorA, $lessonA, '2999-01-01', [$student1 => 'present']);
        p27Err($future, 'validation', 'future date');
        $forbidden = Attendance::save($actorB, $lessonA, '2026-12-10', [$student1 => 'present']);
        p27Err($forbidden, 'forbidden', 'foreign instructor save');
        $studentActor = p27Actor($student1);
        p27Err(Attendance::save($studentActor, $lessonA, '2026-12-10', [$student1 => 'present']), 'forbidden', 'student self attendance');

        $rosterAfter = Attendance::roster($actorA, $lessonA, '2026-12-10');
        p27Expect((int) $rosterAfter['stats']['excused'] === 1 && (int) $rosterAfter['stats']['absent'] === 1 && (int) $rosterAfter['stats']['unrecorded'] === 0, 'roster stats wrong');
        return 'roster 2 + upsert + negative guards';
    });

    p27Check('attendance student history, staff report, percentage and CSV-ready rows are scoped', function () use (
        $instA, $instB, $adminId, $student1, $student2, $courseA, $lessonA
    ) {
        $history = Attendance::studentHistory($student1);
        p27Expect(count($history['records']) === 1 && $history['records'][0]['status'] === 'excused', 'student history missing');
        $summary = $history['summary'];
        p27Expect((int) $summary['total'] === 1 && (float) $summary['percentage'] === 0.0, 'student summary wrong');
        $other = Attendance::studentHistory($student2);
        p27Expect(count($other['records']) === 1 && $other['records'][0]['status'] === 'absent', 'student2 history leaked or wrong');

        $actorA = p27Actor($instA);
        $actorB = p27Actor($instB);
        $rows = Attendance::reportRows($actorA, ['course_id' => $courseA, 'search' => 'Phase27']);
        p27Expect(count($rows) === 2, 'report rows expected 2, got ' . count($rows));
        $sum = Attendance::summarizeRows($rows);
        p27Expect((int) $sum['total'] === 2 && (int) $sum['excused'] === 1 && (int) $sum['absent'] === 1, 'report summary wrong');

        $rowsB = Attendance::reportRows($actorB, ['course_id' => $courseA, 'search' => 'Phase27']);
        p27Expect($rowsB === [], 'foreign instructor report leaked rows');

        $stats = Attendance::lessonStats($courseA);
        $statRow = null;
        foreach ($stats as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === $lessonA) {
                $statRow = $candidate;
            }
        }
        p27Expect($statRow !== null && (int) $statRow['present'] + (int) $statRow['absent'] + (int) $statRow['late'] + (int) $statRow['excused'] === 2, 'lesson stats wrong: ' . json_encode($stats));

        // Attendance must never change certificate/eligibility state on its own.
        $certs = (int) DB::scalar('SELECT COUNT(*) FROM nv_certificates WHERE user_id = ? AND course_id = ?', [$student1, $courseA]);
        p27Expect($certs === 0, 'attendance unexpectedly issued a certificate');
        return 'history + report scoped + stats';
    });

    // ---------------------------------------------------------------
    // Learning path stages
    // ---------------------------------------------------------------
    p27Check('learning path stages CRUD, ordering, publication and permissions', function () use (
        $adminId, $instA, $student1, $courseA, $courseB, $courseC, $suffix, &$pathIds
    ) {
        $adminRow = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$adminId]);
        $_SESSION['auth_session_version'] = (int) ($adminRow['session_version'] ?? 1);
        $path = p27Ok(AdminLearningPaths::create($adminId, [
            'title_ar' => 'مسار ف27 ' . $suffix,
            'slug' => 'p27-path-' . $suffix,
            'description_ar' => 'وصف المسار',
            'status' => 'published',
        ]), 'create path');
        $pathId = (int) $path['id'];
        $pathIds[] = $pathId;
        p27Ok(AdminLearningPaths::addCourses($adminId, $pathId, [$courseA, $courseB]), 'link path courses');

        $studentDenied = PathStages::adminData($student1, $pathId);
        p27Err($studentDenied, 'forbidden', 'student adminData');
        $instructorDenied = PathStages::saveStage($instA, $pathId, 0, ['title' => 'x']);
        p27Err($instructorDenied, 'forbidden', 'instructor saveStage');

        $stage1 = p27Ok(PathStages::saveStage($adminId, $pathId, 0, [
            'title' => 'المحطة الأولى',
            'description' => 'أساسيات',
            'target_skills' => "HTML\nCSS، التنسيق",
            'prerequisites' => 'لا يوجد',
            'sort_order' => '10',
            'course_ids' => [(string) $courseA],
            'is_published' => '1',
        ]), 'create stage 1');
        $stage1Id = (int) $stage1['id'];
        $stage2 = p27Ok(PathStages::saveStage($adminId, $pathId, 0, [
            'title' => 'المحطة الثانية',
            'description' => 'تقدم',
            'target_skills' => 'JavaScript',
            'prerequisites' => 'إكمال المحطة الأولى',
            'sort_order' => '20',
            'course_ids' => [(string) $courseB, (string) $courseC],
            'is_published' => '1',
        ]), 'create stage 2');
        $stage2Id = (int) $stage2['id'];
        $hidden = p27Ok(PathStages::saveStage($adminId, $pathId, 0, [
            'title' => 'محطة مخفية',
            'sort_order' => '30',
            'course_ids' => [(string) $courseB],
            'is_published' => '0',
        ]), 'create hidden stage');

        $public = PathStages::publicStages($pathId);
        p27Expect(count($public) === 2, 'hidden stage leaked publicly: ' . count($public));
        p27Expect($public[0]['title'] === 'المحطة الأولى' && count($public[0]['courses']) === 1, 'stage 1 public wrong');
        $s2Courses = array_map(static fn (array $c): int => (int) $c['id'], $public[1]['courses']);
        p27Expect($s2Courses === [$courseB], 'draft course leaked into public stage 2: ' . json_encode($s2Courses));

        // Move stage 2 up swaps ordering.
        p27Ok(PathStages::moveStage($adminId, $pathId, $stage2Id, 'up'), 'move up');
        $public2 = PathStages::publicStages($pathId);
        p27Expect((int) $public2[0]['id'] === $stage2Id && (int) $public2[1]['id'] === $stage1Id, 'stage reorder failed');

        $data = p27Ok(PathStages::adminData($adminId, $pathId), 'adminData');
        p27Expect(count($data['stages']) === 3 && $data['can_manage'] === true, 'adminData stages wrong');

        $invalid = PathStages::saveStage($adminId, $pathId, 0, ['title' => '', 'sort_order' => '5']);
        p27Err($invalid, 'validation', 'empty stage title');

        $crossPath = PathStages::deleteStage($adminId, $pathId, 999999);
        p27Err($crossPath, 'not_found', 'delete unknown stage');
        p27Ok(PathStages::deleteStage($adminId, $pathId, $hidden['id']), 'delete hidden stage');
        p27Expect((int) DB::scalar('SELECT COUNT(*) FROM nv_learning_path_stages WHERE id = ?', [$hidden['id']]) === 0, 'stage not deleted');

        $splits = PathStages::splitList("a\nb، c, d");
        p27Expect($splits === ['a', 'b', 'c', 'd'], 'splitList mismatch: ' . json_encode($splits, JSON_UNESCAPED_UNICODE));
        return '3 stages created, 2 public, reorder + delete + permission guards';
    });

    // ---------------------------------------------------------------
    // Theme manager + scheduler (Africa/Cairo)
    // ---------------------------------------------------------------
    p27Check('theme manager defaults to base outside the 2027 window and evaluates schedule in Cairo time', function () use ($adminId, &$origThemes, &$origActiveKey, &$origDefaultKey) {
        $rows = DB::fetchAll('SELECT * FROM nv_themes ORDER BY id');
        foreach ($rows as $row) {
            $origThemes[(int) $row['id']] = $row;
        }
        $origActiveKey = setting('theme.active_key', '');
        $origDefaultKey = setting('theme.default_key', 'base');

        $catalog = ThemeManager::catalog();
        $keys = array_map(static fn (array $t): string => (string) $t['key'], $catalog);
        p27Expect(in_array('base', $keys, true) && in_array('newyear2027', $keys, true), 'seeded themes missing');
        $baseRow = DB::fetch("SELECT * FROM nv_themes WHERE theme_key = 'base'");
        $nyRow = DB::fetch("SELECT * FROM nv_themes WHERE theme_key = 'newyear2027'");
        p27Expect($baseRow !== null && $nyRow !== null, 'theme rows missing');

        // Force manual empty and future schedule to simulate before 20 Dec 2026.
        Settings::set('theme.active_key', '', 'string', 'theme', 'x');
        DB::execute("UPDATE nv_themes SET is_enabled = 1, starts_at = '2099-01-01 00:00:00', ends_at = '2099-01-10 23:59:59' WHERE theme_key = 'newyear2027'");
        $cur = ThemeManager::current();
        p27Expect($cur['key'] === 'base' && $cur['source'] === 'default' && !$cur['preview'], 'future schedule active early: ' . json_encode($cur, JSON_UNESCAPED_UNICODE));
        p27Expect($cur['timezone'] === 'Africa/Cairo', 'timezone note wrong');

        // Active window => scheduled.
        DB::execute("UPDATE nv_themes SET starts_at = '2026-01-01 00:00:00', ends_at = '2099-01-01 00:00:00' WHERE theme_key = 'newyear2027'");
        $cur = ThemeManager::current();
        p27Expect($cur['key'] === 'newyear2027' && $cur['source'] === 'scheduled', 'schedule window not active: ' . json_encode($cur, JSON_UNESCAPED_UNICODE));
        p27Expect($cur['css_url'] !== '' && $cur['js_url'] !== '', 'theme assets missing');

        // Expired window => base.
        DB::execute("UPDATE nv_themes SET starts_at = '2020-01-01 00:00:00', ends_at = '2020-01-10 23:59:59' WHERE theme_key = 'newyear2027'");
        $cur = ThemeManager::current();
        p27Expect($cur['key'] === 'base' && $cur['source'] === 'default', 'expired window still active');

        // Disabled theme never activates even inside window.
        DB::execute("UPDATE nv_themes SET is_enabled = 0, starts_at = '2026-01-01 00:00:00', ends_at = '2099-01-01 00:00:00' WHERE theme_key = 'newyear2027'");
        $cur = ThemeManager::current();
        p27Expect($cur['key'] === 'base', 'disabled theme activated by schedule');

        // Manual activation requires enabled theme.
        DB::execute("UPDATE nv_themes SET is_enabled = 1 WHERE theme_key = 'newyear2027'");
        $saved = Settings::set('theme.active_key', 'newyear2027', 'string', 'theme', 'x');
        $cur = ThemeManager::current();
        p27Expect($cur['key'] === 'newyear2027' && $cur['source'] === 'manual', 'manual activation failed: ' . json_encode($cur, JSON_UNESCAPED_UNICODE));
        $curPreview = ThemeManager::current();
        p27Expect(!$curPreview['preview'], 'preview unexpectedly true without admin session');

        // Admin catalog states reflect manual / future / expired.
        DB::execute("UPDATE nv_themes SET starts_at = '2099-01-01 00:00:00', ends_at = '2099-01-10 23:59:59' WHERE theme_key = 'newyear2027'");
        $states = [];
        foreach (ThemeManager::adminCatalog() as $t) {
            $states[$t['key']] = $t['state'];
        }
        p27Expect(($states['base'] ?? '') === 'base' && ($states['newyear2027'] ?? '') === 'active_manual', 'admin states wrong: ' . json_encode($states));
        return 'base default + scheduled + expired + disabled + manual';
    });

    p27Check('theme base cannot be disabled or scheduled by admin service rules and Cairo parse helper works', function () {
        $base = DB::fetch("SELECT * FROM nv_themes WHERE theme_key = 'base'");
        p27Expect($base !== null && (int) $base['is_base'] === 1, 'base row missing');
        $ref = new ReflectionMethod('App\Controllers\AdminThemeController', 'parseLocal');
        $ref->setAccessible(true);
        $ok = $ref->invoke(null, '2026-12-20T00:00');
        p27Expect($ok === '2026-12-20 00:00:00', 'parseLocal datetime-local wrong: ' . var_export($ok, true));
        $empty = $ref->invoke(null, '');
        p27Expect($empty === null, 'parseLocal empty wrong');
        $bad = $ref->invoke(null, '2026-13-40T99:99');
        p27Expect($bad === false, 'parseLocal invalid accepted');
        return 'parseLocal ok + empty + invalid rejected';
    });
    // Note: AdminThemeController class is autoloaded only when referenced; ensure autoload works.

    // ---------------------------------------------------------------
    // PHP runner honesty
    // ---------------------------------------------------------------
    p27Check('PHP runner stays disabled/unavailable without an external tested runner and never exposes a token', function () {
        $cfg = CodeLabPhp::config();
        p27Expect(($cfg['enabled'] ?? true) === false, 'php runner unexpectedly enabled in test config');
        p27Expect(!is_string($cfg['endpoint'] ?? null) || $cfg['endpoint'] === null || $cfg['endpoint'] === '', 'endpoint configured in test config?');
        $status = CodeLabPhp::status();
        p27Expect($status['available'] === false, 'runner reported available');
        p27Expect(in_array($status['reason'], ['disabled', 'not_configured'], true), 'unexpected reason: ' . $status['reason']);
        p27Expect(!array_key_exists('token', $cfg), 'token must never be part of config()');

        $threw = false;
        try {
            CodeLabPhp::execute('<?php echo 1;');
        } catch (RuntimeException $e) {
            $threw = $e->getMessage() === 'unavailable';
        }
        p27Expect($threw, 'execute() must refuse when unavailable, never fake output');

        $forbiddenTokens = ['exec', 'shell_exec', 'proc_open', 'passthru', 'popen', 'system', 'pcntl_exec'];
        foreach (['app/Services/CodeLabPhp.php', 'app/Services/CodeLab.php', 'app/Controllers/CodeLabController.php', 'app/Services/AssignmentPhase27.php'] as $file) {
            $tokens = token_get_all((string) file_get_contents(NV_BASE_PATH . '/' . $file));
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                $tok = $tokens[$i];
                if (is_array($tok) && $tok[0] === T_EVAL) {
                    throw new RuntimeException($file . ' contains forbidden eval');
                }
                if (is_array($tok) && $tok[0] === T_STRING && in_array(strtolower($tok[1]), $forbiddenTokens, true)) {
                    $j = $i + 1;
                    while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $j++;
                    }
                    if ($j < $count && $tokens[$j] === '(') {
                        throw new RuntimeException($file . ' contains forbidden ' . $tok[1] . '(');
                    }
                }
            }
        }
        return 'disabled + unavailable refused + no secrets + no local exec primitives';
    });

} finally {
    try {
        foreach ($assignmentIds as $assignmentId) {
            foreach (DB::fetchAll('SELECT path FROM nv_assignment_resources WHERE assignment_id = ?', [$assignmentId]) as $row) {
                SubmissionMedia::deleteStored((string) $row['path']);
            }
            foreach (DB::fetchAll(
                'SELECT f.path FROM nv_assignment_files f INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id WHERE s.assignment_id = ?',
                [$assignmentId]
            ) as $row) {
                SubmissionMedia::deleteStored((string) $row['path']);
            }
        }
    } catch (Throwable $e) {
    }
    try {
        if ($origThemes !== []) {
            foreach ($origThemes as $id => $row) {
                DB::execute(
                    'UPDATE nv_themes SET title_ar = ?, description_ar = ?, is_base = ?, is_enabled = ?, starts_at = ?, ends_at = ?, sort_order = ? WHERE id = ?',
                    [$row['title_ar'], $row['description_ar'], $row['is_base'], $row['is_enabled'], $row['starts_at'], $row['ends_at'], $row['sort_order'], $id]
                );
            }
        }
        if ($origActiveKey !== null) {
            Settings::set('theme.active_key', (string) $origActiveKey, 'string', 'theme', 'المظهر المفعّل');
        }
        if ($origDefaultKey !== null) {
            Settings::set('theme.default_key', (string) $origDefaultKey, 'string', 'theme', 'المظهر الافتراضي');
        }
    } catch (Throwable $e) {
    }
    try {
        if ($userIds !== []) {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            DB::execute("DELETE FROM nv_activity_log WHERE actor_user_id IN ($ph)", $userIds);
            DB::execute("DELETE FROM nv_notifications WHERE user_id IN ($ph)", $userIds);
        }
    } catch (Throwable $e) {
    }
    foreach ($assignmentIds as $assignmentId) {
        try {
            DB::execute('DELETE FROM nv_assignments WHERE id = ?', [$assignmentId]);
        } catch (Throwable $e) {
        }
    }
    foreach ($pathIds as $pathId) {
        try {
            DB::execute('DELETE FROM nv_learning_paths WHERE id = ?', [$pathId]);
        } catch (Throwable $e) {
        }
    }
    foreach ($courseIds as $courseId) {
        try {
            DB::execute('DELETE FROM nv_attendance_records WHERE course_id = ?', [$courseId]);
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$courseId]);
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
        } catch (Throwable $e) {
        }
    }
    if ($userIds !== []) {
        try {
            DB::execute('DELETE FROM nv_users WHERE id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')', $userIds);
        } catch (Throwable $e) {
        }
    }
    foreach ($tempFiles as $file) {
        @unlink($file);
    }
}

$passed = 0;
foreach ($results as $row) {
    echo ($row['ok'] ? 'PASS' : 'FAIL') . '  ' . $row['name'] . ($row['detail'] !== '' ? '  [' . $row['detail'] . ']' : '') . "\n";
    if ($row['ok']) {
        $passed++;
    }
}
echo str_repeat('-', 72) . "\n";
echo 'Phase 27 services: ' . $passed . ' passed, ' . (count($results) - $passed) . ' failed, ' . count($results) . " total\n";
exit($passed === count($results) ? 0 : 1);
