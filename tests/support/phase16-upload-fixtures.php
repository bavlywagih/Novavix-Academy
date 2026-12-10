<?php

declare(strict_types=1);

/**
 * Test-only fixtures for the Phase 16A upload queue browser checks.
 *
 * Usage:
 *   php tests/support/phase16-upload-fixtures.php seed <state.json>
 *   php tests/support/phase16-upload-fixtures.php cleanup <state.json>
 *
 * Only the isolated *_test database is touched. Cleanup removes the temporary
 * course, its stored uploads and the generated local sample files.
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

function p16Fail(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function p16CleanupCourse(int $courseId): void
{
    if ($courseId <= 0) {
        return;
    }

    $files = DB::fetchAll('SELECT path, thumb_path FROM nv_course_lesson_files WHERE course_id = ?', [$courseId]);

    foreach ($files as $file) {
        CourseMedia::deleteStored($file['path'] ?? null, $file['thumb_path'] ?? null);
    }

    DB::execute('DELETE FROM nv_course_lesson_files WHERE course_id = ?', [$courseId]);
    DB::execute('DELETE FROM nv_course_content_blocks WHERE course_id = ?', [$courseId]);
    DB::execute('DELETE FROM nv_course_lessons WHERE course_id = ?', [$courseId]);
    DB::execute('DELETE FROM nv_course_sections WHERE course_id = ?', [$courseId]);
    DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
}

if ($command === 'cleanup') {
    $state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;

    if (is_array($state)) {
        p16CleanupCourse((int) ($state['course_id'] ?? 0));

        $library = DB::fetchAll("SELECT path, thumb_path FROM nv_media_library WHERE original_name LIKE 'p16u-%'");

        foreach ($library as $row) {
            CourseMedia::deleteStored($row['path'] ?? null, $row['thumb_path'] ?? null);
        }

        DB::execute("DELETE FROM nv_media_library WHERE original_name LIKE 'p16u-%'");

        foreach (['image_path', 'invalid_path'] as $key) {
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

$admin = DB::fetch("SELECT u.id FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id WHERE u.email = 'visual.admin@novavix.test' AND r.name = 'super_admin' LIMIT 1");

if ($admin === null) {
    p16Fail('visual admin fixture is missing');
}

$videoFile = DB::fetch("SELECT path FROM nv_course_lesson_files WHERE mime = 'video/webm' ORDER BY id ASC LIMIT 1");

if ($videoFile === null || CourseMedia::absolutePath((string) $videoFile['path']) === null) {
    p16Fail('a local WebM fixture is required');
}

$suffix = bin2hex(random_bytes(5));
$slug = 'p16u-' . $suffix;
$title = 'Phase 16 upload ' . $suffix;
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
    p16Fail('course create failed: ' . json_encode($course));
}

$courseId = (int) $course['id'];

$section = AdminCourseContent::createSection($adminId, $courseId, [
    'title_ar' => 'Section', 'title_en' => 'Section', 'summary_ar' => '', 'summary_en' => '',
]);

if (($section['ok'] ?? false) !== true) {
    p16Fail('section create failed: ' . json_encode($section));
}

$lesson = AdminCourseContent::createLesson($adminId, $courseId, (int) $section['id'], [
    'title_ar' => 'Upload lesson',
    'title_en' => 'Upload lesson',
    'description_ar' => 'fixture',
    'description_en' => 'fixture',
    'content' => '',
    'content_type' => 'text',
    'duration_seconds' => '300',
    'is_free' => '1',
    'is_visible' => '1',
]);

if (($lesson['ok'] ?? false) !== true) {
    p16Fail('lesson create failed: ' . json_encode($lesson));
}

$lesson2 = AdminCourseContent::createLesson($adminId, $courseId, (int) $section['id'], [
    'title_ar' => 'Second lesson',
    'title_en' => 'Second lesson',
    'description_ar' => 'fixture',
    'description_en' => 'fixture',
    'content' => '',
    'content_type' => 'text',
    'duration_seconds' => '300',
    'is_free' => '1',
    'is_visible' => '1',
]);

if (($lesson2['ok'] ?? false) !== true) {
    p16Fail('second lesson create failed: ' . json_encode($lesson2));
}

$tempDir = NV_BASE_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'temp';
if (!is_dir($tempDir)) {
    @mkdir($tempDir, 0775, true);
}

$imagePath = $tempDir . DIRECTORY_SEPARATOR . 'p16u-' . $suffix . '.png';
$invalidPath = $tempDir . DIRECTORY_SEPARATOR . 'p16u-' . $suffix . '.txt';

$image = imagecreatetruecolor(900, 600);
imagefilledrectangle($image, 0, 0, 900, 600, imagecolorallocate($image, 30, 90, 180));
imagefilledrectangle($image, 90, 90, 810, 510, imagecolorallocate($image, 240, 240, 240));
imagepng($image, $imagePath);
imagedestroy($image);

if (!is_file($imagePath)) {
    p16Fail('could not write the sample image');
}

file_put_contents($invalidPath, "not an image or a video\n");

$state = [
    'course_id' => $courseId,
    'slug' => $slug,
    'lesson_id' => (int) $lesson['id'],
    'lesson_title' => 'Upload lesson',
    'lesson2_id' => (int) $lesson2['id'],
    'image_path' => $imagePath,
    'invalid_path' => $invalidPath,
    'video_path' => (string) CourseMedia::absolutePath((string) $videoFile['path']),
];

file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo json_encode($state, JSON_UNESCAPED_SLASHES) . PHP_EOL;
