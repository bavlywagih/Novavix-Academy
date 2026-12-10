<?php

declare(strict_types=1);

/**
 * Phase 16B — reusable private media library.
 * Run: php tests/phase16-media-library.php
 *
 * Isolated *_test database only. Library uploads use the normal WebP/WebM
 * pipeline; attachments are independent copies so deleting either side is
 * safe. All fixtures and files are removed in the finally block.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\AdminCourseContent;
use App\Services\AdminCourses;
use App\Services\CourseMedia;
use App\Services\MediaLibrary;

$results = [];
$tempFiles = [];

function p16bCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p16bExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $result */
function p16bOk(array $result, string $context): array
{
    p16bExpect(
        ($result['ok'] ?? null) === true,
        $context . ' expected ok, got ' . (json_encode($result, JSON_UNESCAPED_UNICODE) ?: '?')
    );

    return $result;
}

function p16bUser(int $roleId, string $label): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase16B', $label, 'phase16b.' . $label . '@novavix.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'active']
    );

    return DB::lastInsertId();
}

function p16bSession(int $userId): void
{
    $row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    p16bExpect($row !== null, 'fixture user missing');

    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

function p16bTemp(string $extension): string
{
    global $tempFiles;

    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p16b-' . bin2hex(random_bytes(8)) . '.' . $extension;
    $tempFiles[] = $path;

    return $path;
}

/** @return array<string, mixed> */
function p16bUpload(string $path, string $name, string $mime): array
{
    return [
        'name'     => $name,
        'type'     => $mime,
        'tmp_name' => $path,
        'error'    => UPLOAD_ERR_OK,
        'size'     => (int) filesize($path),
    ];
}

function p16bImage(): string
{
    $path = p16bTemp('png');
    $image = imagecreatetruecolor(900, 600);
    p16bExpect($image !== false, 'GD image creation failed');
    $color = imagecolorallocate($image, 20, 110, 90);
    imagefilledrectangle($image, 0, 0, 900, 600, $color);
    imagepng($image, $path);
    imagedestroy($image);
    p16bExpect(is_file($path) && filesize($path) > 0, 'image fixture missing');

    return $path;
}

function p16bVideo(): ?string
{
    $source = NV_BASE_PATH . '/storage/temp/restore-uploads/storage/private/uploads/courses/1/lessons/1/videos/1eda38ce2832d8d52107e99987e613e2.webm';

    if (!is_file($source) || filesize($source) <= 0) {
        return null;
    }

    $path = p16bTemp('webm');
    copy($source, $path);

    return is_file($path) && filesize($path) > 0 ? $path : null;
}

$suffix        = bin2hex(random_bytes(5));
$slug          = 'p16b-' . $suffix;
$adminRoleId   = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'admin'");
$studentRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
p16bExpect($adminRoleId > 0 && $studentRoleId > 0, 'roles missing');

$adminId   = p16bUser($adminRoleId, 'admin');
$studentId = p16bUser($studentRoleId, 'student');
$courseId  = 0;
$lessonId  = 0;
$libraryIds = [];
$activityIds = [];

try {
    p16bSession($adminId);

    p16bCheck('migration 016 is present in the isolated test database', function () {
        p16bExpect(MediaLibrary::supported(), 'nv_media_library is missing');
        p16bExpect(
            DB::scalar("SELECT migration FROM nv_schema_migrations WHERE migration = '016_media_library.sql'") !== null,
            'migration row missing'
        );

        return 'table + migration row';
    });

    p16bCheck('an image is re-encoded to WebP and listed from the library', function () use ($adminId, &$libraryIds) {
        $image = p16bImage();
        $upload = p16bOk(MediaLibrary::upload($adminId, [p16bUpload($image, 'library-shot.png', 'image/png')]), 'upload image');
        $ids = (array) ($upload['ids'] ?? []);
        p16bExpect(count($ids) === 1, 'expected one id');
        $libraryIds[] = (int) $ids[0];

        $row = DB::fetch('SELECT * FROM nv_media_library WHERE id = ?', [(int) $ids[0]]);
        p16bExpect($row !== null, 'library row missing');
        p16bExpect((string) $row['kind'] === 'image', 'wrong kind');
        p16bExpect((string) $row['mime'] === 'image/webp', 'not WebP');
        p16bExpect((string) $row['state'] === 'ready', 'not ready');
        p16bExpect(CourseMedia::isLibraryPath((string) $row['path']), 'path outside library');
        p16bExpect(CourseMedia::absolutePath((string) $row['path']) !== null, 'stored image missing');
        p16bExpect(CourseMedia::absolutePath((string) $row['thumb_path']) !== null, 'thumbnail missing');

        $list = p16bOk(MediaLibrary::list($adminId, 'image'), 'list images');
        $found = false;

        foreach ((array) ($list['items'] ?? []) as $item) {
            if ((int) $item['id'] === (int) $ids[0]) {
                $found = true;
                p16bExpect((string) $item['state'] === 'ready', 'listed state is not ready');
            }
        }

        p16bExpect($found, 'new image not listed');

        return 'image/webp + 400px thumb';
    });

    p16bCheck('a video library upload stays playable', function () use ($adminId, &$libraryIds) {
        $video = p16bVideo();

        if ($video === null) {
            throw new RuntimeException('local WebM fixture is missing');
        }

        $upload = p16bOk(MediaLibrary::upload($adminId, [p16bUpload($video, 'library-clip.webm', 'video/webm')]), 'upload video');
        $ids = (array) ($upload['ids'] ?? []);
        p16bExpect(count($ids) === 1, 'expected one video id');
        $libraryIds[] = (int) $ids[0];

        $row = DB::fetch('SELECT * FROM nv_media_library WHERE id = ?', [(int) $ids[0]]);
        p16bExpect($row !== null, 'video row missing');
        p16bExpect((string) $row['kind'] === 'video', 'wrong video kind');
        p16bExpect((string) $row['mime'] === 'video/webm', 'wrong video mime');
        p16bExpect(CourseMedia::absolutePath((string) $row['path']) !== null, 'video file missing');

        return 'video/webm';
    });

    p16bCheck('an invalid file is rejected without leaving a library row', function () use ($adminId) {
        $before = (int) DB::scalar('SELECT COUNT(*) FROM nv_media_library');
        $bad = p16bTemp('txt');
        file_put_contents($bad, 'not media');
        $result = MediaLibrary::upload($adminId, [p16bUpload($bad, 'notes.txt', 'text/plain')]);
        p16bExpect(($result['ok'] ?? null) === false, 'invalid file was accepted');
        p16bExpect((string) ($result['reason'] ?? '') === 'validation', 'expected validation');
        $after = (int) DB::scalar('SELECT COUNT(*) FROM nv_media_library');
        p16bExpect($before === $after, 'invalid upload changed row count');

        return 'rejected as validation';
    });

    p16bCheck('a lesson can be created and a library image attached as an independent copy', function () use (
        $adminId,
        &$courseId,
        &$lessonId,
        $libraryIds
    ) {
        $course = p16bOk(AdminCourses::create($adminId, [
            'title_ar'       => 'كورس مكتبة ' . bin2hex(random_bytes(2)),
            'title_en'       => 'Library course',
            'slug'           => 'p16b-' . bin2hex(random_bytes(4)),
            'summary_ar'     => 'ملخص',
            'summary_en'     => 'Summary',
            'description_ar' => 'وصف',
            'description_en' => 'Description',
            'level'          => 'beginner',
            'duration'       => '1 hour',
            'price'          => '0',
            'discount_price' => '',
            'status'         => 'draft',
        ]), 'create course');
        $courseId = (int) $course['id'];

        $section = p16bOk(AdminCourseContent::createSection($adminId, $courseId, [
            'title_ar'   => 'قسم المكتبة',
            'title_en'   => 'Library section',
            'summary_ar' => '',
            'summary_en' => '',
        ]), 'create section');

        $lesson = p16bOk(AdminCourseContent::createLesson($adminId, $courseId, (int) $section['id'], [
            'title_ar'         => 'درس المكتبة',
            'title_en'         => 'Library lesson',
            'description_ar'   => '',
            'description_en'   => '',
            'content'          => '',
            'content_type'     => 'text',
            'duration_seconds' => '60',
            'is_free'          => '1',
            'is_visible'       => '1',
        ]), 'create lesson');
        $lessonId = (int) $lesson['id'];

        $mediaId = (int) $libraryIds[0];
        $media = DB::fetch('SELECT * FROM nv_media_library WHERE id = ?', [$mediaId]);
        p16bExpect($media !== null, 'library image missing');

        $attached = p16bOk(MediaLibrary::attach($adminId, $courseId, $lessonId, $mediaId), 'attach');
        $fileId = (int) ($attached['id'] ?? 0);
        p16bExpect($fileId > 0, 'attachment id missing');

        $file = DB::fetch('SELECT * FROM nv_course_lesson_files WHERE id = ?', [$fileId]);
        p16bExpect($file !== null, 'lesson file row missing');
        p16bExpect(CourseMedia::isLessonPath((string) $file['path']), 'copy not in lesson directory');
        p16bExpect((string) $file['path'] !== (string) $media['path'], 'copy shares the library path');
        p16bExpect(CourseMedia::absolutePath((string) $file['path']) !== null, 'copied file missing');
        p16bExpect(CourseMedia::absolutePath((string) $file['thumb_path']) !== null, 'copied thumb missing');
        p16bExpect((string) $file['original_name'] === (string) $media['original_name'], 'original name changed');

        $served = AdminCourseContent::lessonFileForServing($fileId, $adminId);
        p16bExpect($served !== null, 'attached copy is not servable');

        return 'independent copy';
    });

    p16bCheck('deleting the library item keeps the attached lesson copy', function () use (
        $adminId,
        $libraryIds
    ) {
        $mediaId = (int) $libraryIds[0];
        $media = DB::fetch('SELECT path, thumb_path FROM nv_media_library WHERE id = ?', [$mediaId]);
        p16bExpect($media !== null, 'library row missing before delete');
        $file = DB::fetch(
            'SELECT path, thumb_path FROM nv_course_lesson_files WHERE original_name = ? ORDER BY id DESC LIMIT 1',
            [(string) DB::scalar('SELECT original_name FROM nv_media_library WHERE id = ?', [$mediaId])]
        );
        p16bExpect($file !== null, 'attached file missing before delete');

        p16bOk(MediaLibrary::delete($adminId, $mediaId), 'delete library item');
        p16bExpect(DB::fetch('SELECT id FROM nv_media_library WHERE id = ?', [$mediaId]) === null, 'row still exists');
        p16bExpect(CourseMedia::absolutePath((string) $media['path']) === null, 'library file still exists');
        p16bExpect(CourseMedia::absolutePath((string) $file['path']) !== null, 'attached copy was deleted');
        p16bExpect(CourseMedia::absolutePath((string) $file['thumb_path']) !== null, 'attached thumb was deleted');

        return 'copy survived';
    });

    p16bCheck('library preview is admin-only', function () use ($adminId, $studentId, $libraryIds) {
        $mediaId = (int) $libraryIds[1];
        p16bExpect(MediaLibrary::forServing($adminId, $mediaId) !== null, 'admin preview failed');
        p16bExpect(MediaLibrary::forServing($studentId, $mediaId) === null, 'student preview allowed');

        return 'admin only';
    });

    p16bCheck('attaching an unknown media id is rejected', function () use ($adminId, $courseId, $lessonId) {
        $result = MediaLibrary::attach($adminId, $courseId, $lessonId, 999999999);
        p16bExpect(($result['ok'] ?? null) === false, 'unknown media accepted');
        p16bExpect((string) ($result['reason'] ?? '') === 'not_found', 'expected not_found');

        return 'not_found';
    });
} finally {
    if ($courseId > 0) {
        $rows = DB::fetchAll('SELECT path, thumb_path FROM nv_course_lesson_files WHERE course_id = ?', [$courseId]);
        foreach ($rows as $row) {
            CourseMedia::deleteStored((string) $row['path'], $row['thumb_path'] === null ? null : (string) $row['thumb_path']);
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], DB::fetchAll(
            'SELECT id FROM nv_media_library WHERE created_by = ?',
            [$adminId]
        ));

        foreach ($ids as $id) {
            $row = DB::fetch('SELECT path, thumb_path FROM nv_media_library WHERE id = ?', [$id]);
            if ($row !== null) {
                CourseMedia::deleteStored((string) $row['path'], $row['thumb_path'] === null ? null : (string) $row['thumb_path']);
            }
        }

        DB::execute('DELETE FROM nv_media_library WHERE created_by = ?', [$adminId]);
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    DB::execute("DELETE FROM nv_activity_log WHERE target_type = 'media_library' AND actor_user_id = ?", [$adminId]);
    DB::execute("DELETE FROM nv_activity_log WHERE target_type = 'course' AND actor_user_id = ?", [$adminId]);
    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', ['phase16b.%@novavix.test']);

    foreach ($tempFiles as $temp) {
        @unlink($temp);
    }

    $_SESSION = [];
}

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 16B media library suite' . PHP_EOL;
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
echo 'Phase 16B: ' . $passed . ' passed, ' . $failed . ' failed.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
