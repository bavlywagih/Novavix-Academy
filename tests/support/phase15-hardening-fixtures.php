<?php

declare(strict_types=1);

/**
 * Test-only fixtures for the Phase 15 hardening/browser verification.
 *
 * Usage:
 *   php tests/support/phase15-hardening-fixtures.php seed <state.json>
 *   php tests/support/phase15-hardening-fixtures.php cleanup <state.json>
 *
 * Only the isolated *_test database is touched. The fixtures are removed by
 * cleanup; no runtime database, user file or migration is modified.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\AdminCourseContent;
use App\Services\AdminCourses;
use App\Services\CourseBlocks;
use App\Services\CourseMedia;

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

function hfFail(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

if ($command === 'cleanup') {
    $state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
    if (is_array($state)) {
        $courseId = (int) ($state['course_id'] ?? 0);
        $projectId = (int) ($state['lab_project_id'] ?? 0);
        if ($courseId > 0) {
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
        }
        if ($projectId > 0) {
            DB::execute('DELETE FROM nv_lab_projects WHERE id = ?', [$projectId]);
        }
    }
    @unlink($stateFile);
    echo "cleanup-ok\n";
    exit(0);
}

$admin = DB::fetch("SELECT u.id FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id WHERE u.email = 'visual.admin@novavix.test' AND r.name = 'super_admin' LIMIT 1");
$student = DB::fetch("SELECT u.id FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id WHERE u.email = 'visual.student@novavix.test' AND r.name = 'student' LIMIT 1");

if ($admin === null || $student === null) {
    hfFail('visual fixtures are missing');
}

$videoFile = DB::fetch("SELECT id, path, mime FROM nv_course_lesson_files WHERE mime = 'video/webm' ORDER BY id ASC LIMIT 1");
if ($videoFile === null || CourseMedia::absolutePath((string) $videoFile['path']) === null) {
    hfFail('a local WebM fixture is required');
}

$suffix = bin2hex(random_bytes(5));
$slug = 'p15h-' . $suffix;
$title = 'Phase 15 hardening ' . $suffix;
$adminId = (int) $admin['id'];
$adminRow = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$adminId]);
$_SESSION['auth_user_id'] = $adminId;
$_SESSION['auth_session_version'] = (int) ($adminRow['session_version'] ?? 0);
$_SESSION['auth_started_at'] = time();
$_SESSION['auth_last_seen'] = time();

$course = AdminCourses::create($adminId, [
    'title_ar' => $title,
    'title_en' => $title,
    'slug' => $slug,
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
    hfFail('course create failed: ' . json_encode($course));
}
$courseId = (int) $course['id'];

$section = AdminCourseContent::createSection($adminId, $courseId, [
    'title_ar' => 'Section', 'title_en' => 'Section', 'summary_ar' => '', 'summary_en' => '',
]);
if (($section['ok'] ?? false) !== true) {
    hfFail('section create failed: ' . json_encode($section));
}
$sectionId = (int) $section['id'];

$lessons = [];
foreach ([1, 2] as $index) {
    $lessonTitle = 'Resume lesson ' . $index;
    $lesson = AdminCourseContent::createLesson($adminId, $courseId, $sectionId, [
        'title_ar' => $lessonTitle,
        'title_en' => $lessonTitle,
        'description_ar' => 'fixture',
        'description_en' => 'fixture',
        'content' => '',
        'content_type' => 'text',
        'duration_seconds' => '300',
        'is_free' => '1',
        'is_visible' => '1',
    ]);
    if (($lesson['ok'] ?? false) !== true) {
        hfFail('lesson create failed: ' . json_encode($lesson));
    }
    $lessonId = (int) $lesson['id'];

    $videoCount = $index === 1 ? 2 : 1;
    $blockIds = [];
    for ($n = 1; $n <= $videoCount; $n++) {
        DB::execute(
            "INSERT INTO nv_course_lesson_files
                (course_id, lesson_id, kind, original_name, path, mime, size_bytes, duration_seconds, state, sort_order, created_by)
             VALUES (?, ?, 'video', ?, ?, 'video/webm', ?, 6, 'ready', ?, ?)",
            [
                $courseId,
                $lessonId,
                'fixture-' . $n . '.webm',
                (string) $videoFile['path'],
                (int) filesize((string) CourseMedia::absolutePath((string) $videoFile['path'])),
                $n,
                $adminId,
            ]
        );
        $fixtureFileId = (int) DB::lastInsertId();

        $block = CourseBlocks::create($adminId, $courseId, $lessonId, [
            'type' => 'video',
            'title_ar' => 'Video ' . $n,
            'title_en' => 'Video ' . $n,
            'file_id' => $fixtureFileId,
        ]);
        if (($block['ok'] ?? false) !== true) {
            hfFail('block create failed: ' . json_encode($block));
        }
        $blockIds[] = (int) $block['id'];
    }

    $lessons[] = [
        'id' => $lessonId,
        'title' => $lessonTitle,
        'blocks' => $blockIds,
        'media_keys' => array_map(static fn (int $id): string => 'block-' . $id, $blockIds),
    ];
}

DB::execute(
    "INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at, created_at, updated_at)
     VALUES (?, ?, 'active', 'test', NOW(), NOW(), NOW())",
    [(int) $student['id'], $courseId]
);

$labProjectId = 0;
$labFileId = 0;
$hasLab = DB::fetch("SHOW TABLES LIKE 'nv_lab_projects'") !== null;

if ($hasLab) {
    DB::execute(
        "INSERT INTO nv_lab_projects (user_id, name, language, created_at, updated_at)
         VALUES (?, ?, 'html', NOW(), NOW())",
        [(int) $student['id'], 'p15h-' . $suffix]
    );
    $labProjectId = (int) DB::lastInsertId();

    DB::execute(
        "INSERT INTO nv_lab_files (project_id, path, language, content, size_bytes, created_at, updated_at)
         VALUES (?, 'index.html', 'html', ?, ?, NOW(), NOW())",
        [$labProjectId, "<!doctype html>\n<h1>Phase15</h1>\n", 30]
    );
    $labFileId = (int) DB::lastInsertId();
}

$state = [
    'course_id' => $courseId,
    'slug' => $slug,
    'lesson1' => $lessons[0],
    'lesson2' => $lessons[1],
    'student_id' => (int) $student['id'],
    'video_file_id' => (int) $videoFile['id'],
    'lab_project_id' => $labProjectId,
    'lab_file_id' => $labFileId,
    'has_lab_tables' => $hasLab,
];

file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo json_encode($state, JSON_UNESCAPED_SLASHES) . PHP_EOL;
