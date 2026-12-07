<?php

declare(strict_types=1);

/**
 * Phase 4 — Step 3: course content builder, private media and public access.
 * Run: php tests/admin-course-content.php
 *
 * Only the isolated *_test database is used. Fixtures use the
 * phase4.content.* e-mail prefix and p4content- slug prefix. Temporary images
 * and videos are generated in the system temp folder and removed afterwards.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Lang;
use App\Services\AdminAudit;
use App\Services\AdminCourseContent;
use App\Services\AdminCourses;
use App\Services\CourseMedia;
use App\Services\MediaTool;

$results = [];
$tempFiles = [];

function p4cCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p4cExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $result */
function p4cOk(array $result, string $context): array
{
    p4cExpect(($result['ok'] ?? null) === true, $context . ' expected ok, got ' . p4cJson($result));

    return $result;
}

/** @param array<string, mixed> $result */
function p4cReason(array $result, string $reason, string $context): void
{
    p4cExpect(
        ($result['ok'] ?? null) === false && ($result['reason'] ?? null) === $reason,
        $context . ' expected "' . $reason . '", got ' . p4cJson($result)
    );
}

/** @param array<string, mixed> $result */
function p4cJson(array $result): string
{
    return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: 'unprintable';
}

function p4cUser(int $roleId, string $label): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase4', $label, 'phase4.content.' . $label . '@novavix.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'active']
    );

    return DB::lastInsertId();
}

function p4cSession(int $userId): void
{
    $row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    p4cExpect($row !== null, 'fixture user missing');

    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

/** @param array<string, mixed> $overrides */
function p4cCourseInput(string $slug, array $overrides = []): array
{
    return array_merge([
        'title_ar'       => 'كورس محتوى ' . $slug,
        'title_en'       => 'Content course ' . $slug,
        'slug'           => $slug,
        'summary_ar'     => 'ملخص',
        'summary_en'     => 'Summary',
        'description_ar' => 'وصف',
        'description_en' => 'Description',
        'level'          => 'beginner',
        'duration'       => '2 hours',
        'price'          => '99',
        'discount_price' => '',
        'status'         => 'draft',
    ], $overrides);
}

/** @param array<string, mixed> $overrides */
function p4cSection(string $title, array $overrides = []): array
{
    return array_merge([
        'title_ar'   => $title,
        'title_en'   => 'Section ' . $title,
        'summary_ar' => 'ملخص ' . $title,
        'summary_en' => 'Summary ' . $title,
    ], $overrides);
}

/** @param array<string, mixed> $overrides */
function p4cLesson(string $title, array $overrides = []): array
{
    return array_merge([
        'title_ar'         => $title,
        'title_en'         => 'Lesson ' . $title,
        'description_ar'   => 'وصف ' . $title,
        'description_en'   => 'Description ' . $title,
        'content'          => 'محتوى ' . $title,
        'content_type'     => 'text',
        'duration_seconds' => '90',
        'is_free'          => '1',
        'is_visible'       => '1',
    ], $overrides);
}

/**
 * Build a $_FILES entry for a real local file.
 *
 * @return array<string, mixed>
 */
function p4cUpload(string $path, string $name, string $mime): array
{
    return [
        'name'     => $name,
        'type'     => $mime,
        'tmp_name' => $path,
        'error'    => UPLOAD_ERR_OK,
        'size'     => (int) filesize($path),
    ];
}

function p4cTemp(string $extension): string
{
    global $tempFiles;

    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p4content-' . bin2hex(random_bytes(8)) . '.' . $extension;
    $tempFiles[] = $path;

    return $path;
}

function p4cImageFile(): string
{
    $path = p4cTemp('jpg');
    $image = imagecreatetruecolor(800, 500);
    p4cExpect($image !== false, 'GD image creation failed');
    $background = imagecolorallocate($image, 40, 80, 160);
    imagefilledrectangle($image, 0, 0, 800, 500, $background);
    imagejpeg($image, $path, 88);
    imagedestroy($image);

    return $path;
}

function p4cVideoFile(): ?string
{
    $ffmpeg = MediaTool::ffmpeg();

    if ($ffmpeg === null || !MediaTool::canExec()) {
        return null;
    }

    $path = p4cTemp('mp4');
    $command = escapeshellarg($ffmpeg)
        . ' -y -f lavfi -i color=c=black:s=64x64:d=1'
        . ' -f lavfi -i sine=frequency=440:duration=1'
        . ' -shortest -c:v libx264 -preset ultrafast -pix_fmt yuv420p -c:a aac '
        . escapeshellarg($path) . ' 2>&1';
    $output = [];
    $code   = 1;
    @exec($command, $output, $code);

    if ($code !== 0 || !is_file($path) || filesize($path) <= 0) {
        return null;
    }

    return $path;
}

function p4cFakeMp4(): string
{
    $path = p4cTemp('mp4');
    file_put_contents($path, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . 'not a real video');

    return $path;
}

function p4cTreeSection(array $sections, string $title): ?array
{
    foreach ($sections as $section) {
        if ((string) $section['title_ar'] === $title) {
            return $section;
        }
    }

    return null;
}

function p4cSectionLesson(array $section, string $title): ?array
{
    foreach ($section['lessons'] ?? [] as $lesson) {
        if ((string) $lesson['title_ar'] === $title) {
            return $lesson;
        }
    }

    return null;
}

// ------------------------------------------------------------------ fixtures

$suffix       = bin2hex(random_bytes(5));
$slugPrefix   = 'p4content-' . $suffix . '-';
$adminRoleId  = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'admin'");
$studentRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
$instructorRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'instructor'");

p4cExpect($adminRoleId > 0 && $studentRoleId > 0 && $instructorRoleId > 0, 'roles missing');

$adminId      = p4cUser($adminRoleId, 'admin');
$studentId    = p4cUser($studentRoleId, 'student');
$instructorId = p4cUser($instructorRoleId, 'instructor');

$courseId = 0;
$coverPath = '';
$storedPaths = [];
$activityIds = [];

try {
    p4cSession($adminId);

    p4cCheck(':to no longer consumes the :total placeholder', function () {
        Lang::load('ar');
        $summary = (string) __('admin.courses.summary', ['from' => 1, 'to' => 10, 'total' => 37]);
        p4cExpect($summary === 'عرض 1–10 من 37 كورس', 'summary was ' . $summary);
        p4cExpect(strpos($summary, '1tal') === false, 'summary still contains the 1tal artifact');

        return $summary;
    });

    p4cCheck('a published course exposes its instructor name', function () use ($adminId, $instructorId, $slugPrefix) {
        $created = p4cOk(AdminCourses::create($adminId, p4cCourseInput($slugPrefix . 'course', [
            'instructor_id' => (string) $instructorId,
            'status'        => 'published',
        ])), 'create course');
        $id = (int) $created['id'];

        $detail = p4cOk(AdminCourses::find($adminId, $id), 'find course');
        p4cExpect(($detail['course']['instructor_id'] ?? null) === $instructorId, 'instructor_id mismatch');
        p4cExpect(($detail['course']['instructor_name'] ?? '') !== '', 'instructor name is empty');

        $public = p4cOk(AdminCourses::publicBySlug($slugPrefix . 'course'), 'public course');
        p4cExpect(($public['course']['instructor_name'] ?? '') !== '', 'public instructor name is empty');
        p4cExpect(($public['course']['cover_url'] ?? '') === '', 'course has no cover yet');

        return 'instructor #' . $instructorId;
    });

    // Keep the course id for the rest of the suite.
    $courseId = (int) DB::scalar('SELECT id FROM nv_courses WHERE slug = ?', [$slugPrefix . 'course']);
    p4cExpect($courseId > 0, 'course fixture missing');

    p4cCheck('invalid instructor and free-course price handling', function () use ($adminId, $slugPrefix) {
        $invalid = AdminCourses::create($adminId, p4cCourseInput($slugPrefix . 'bad-instructor', [
            'instructor_id' => '999999',
        ]));
        p4cReason($invalid, 'validation', 'invalid instructor');

        $free = p4cOk(AdminCourses::create($adminId, p4cCourseInput($slugPrefix . 'free', [
            'is_free'        => '1',
            'price'          => '500',
            'discount_price' => '400',
            'status'         => 'published',
        ])), 'free course');

        $row = DB::fetch('SELECT is_free, price, discount_price FROM nv_courses WHERE id = ?', [(int) $free['id']]);
        p4cExpect((int) $row['is_free'] === 1, 'is_free not stored');
        p4cExpect($row['price'] === null && $row['discount_price'] === null, 'free course kept a price');

        return 'ok';
    });

    p4cCheck('the instructor selector lists active instructor-role users only', function () use ($adminId, $instructorId) {
        $result = p4cOk(AdminCourses::instructors($adminId), 'instructors');
        p4cExpect(is_array($result['items'] ?? null), 'instructor items missing');

        $ids = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $result['items']);
        p4cExpect(in_array($instructorId, $ids, true), 'fixture instructor is not listed');

        return count($ids) . ' instructors';
    });

    // --------------------------------------------------------------- sections

    $sectionA = $sectionB = 0;

    p4cCheck('sections can be created, updated and validated', function () use ($adminId, $courseId, &$sectionA, &$sectionB) {
        $first = p4cOk(AdminCourseContent::createSection($adminId, $courseId, p4cSection('القسم أ')), 'create A');
        $second = p4cOk(AdminCourseContent::createSection($adminId, $courseId, p4cSection('القسم ب')), 'create B');
        $sectionA = (int) $first['id'];
        $sectionB = (int) $second['id'];

        $missing = AdminCourseContent::createSection($adminId, $courseId, p4cSection('', ['title_ar' => '']));
        p4cReason($missing, 'validation', 'missing section title');

        $updated = p4cOk(AdminCourseContent::updateSection($adminId, $courseId, $sectionA, p4cSection('القسم أ', [
            'title_en' => 'Section A updated',
        ])), 'update A');
        p4cExpect(($updated['changed'] ?? false) === true, 'section update did not change');

        $tree = p4cOk(AdminCourseContent::tree($adminId, $courseId), 'tree');
        $section = p4cTreeSection($tree['sections'], 'القسم أ');
        p4cExpect($section !== null && $section['title_en'] === 'Section A updated', 'section update not reflected');

        return 'sections #' . $sectionA . ', #' . $sectionB;
    });

    p4cCheck('section reorder swaps positions and persists', function () use ($adminId, $courseId, &$sectionA, &$sectionB) {
        p4cOk(AdminCourseContent::moveSection($adminId, $courseId, $sectionB, 'up'), 'move B up');

        $tree = p4cOk(AdminCourseContent::tree($adminId, $courseId), 'tree after move');
        $firstId = (int) ($tree['sections'][0]['id'] ?? 0);
        p4cExpect($firstId === $sectionB, 'section B is not first after moving up');

        $noop = p4cOk(AdminCourseContent::moveSection($adminId, $courseId, $sectionB, 'up'), 'move first up');
        p4cExpect(($noop['changed'] ?? true) === false, 'moving the first section changed order');

        return 'B first';
    });

    // ---------------------------------------------------------------- lessons

    $freeLesson = $paidLesson = $hiddenLesson = 0;

    p4cCheck('lessons can be created with all fields and validated', function () use (
        $adminId,
        $courseId,
        $sectionA,
        &$freeLesson,
        &$paidLesson,
        &$hiddenLesson
    ) {
        $free = p4cOk(AdminCourseContent::createLesson($adminId, $courseId, $sectionA, p4cLesson('درس مجاني')), 'create free');
        $paid = p4cOk(AdminCourseContent::createLesson($adminId, $courseId, $sectionA, p4cLesson('درس مدفوع', [
            'is_free'          => '0',
            'content_type'     => 'video',
            'duration_seconds' => '120',
        ])), 'create paid');
        $hidden = p4cOk(AdminCourseContent::createLesson($adminId, $courseId, $sectionA, p4cLesson('درس مخفي', [
            'is_visible' => '0',
        ])), 'create hidden');

        $freeLesson = (int) $free['id'];
        $paidLesson = (int) $paid['id'];
        $hiddenLesson = (int) $hidden['id'];

        $badType = AdminCourseContent::createLesson($adminId, $courseId, $sectionA, p4cLesson('نوع خطأ', [
            'content_type' => 'pdf',
        ]));
        p4cReason($badType, 'validation', 'invalid content type');

        $badDuration = AdminCourseContent::createLesson($adminId, $courseId, $sectionA, p4cLesson('مدة خطأ', [
            'duration_seconds' => '-5',
        ]));
        p4cReason($badDuration, 'validation', 'invalid duration');

        $noSection = AdminCourseContent::createLesson($adminId, $courseId, 999999, p4cLesson('قسم خطأ'));
        p4cReason($noSection, 'not_found', 'missing section');

        $row = DB::fetch('SELECT content_type, duration_seconds, is_free FROM nv_course_lessons WHERE id = ?', [$paidLesson]);
        p4cExpect($row['content_type'] === 'video' && (int) $row['duration_seconds'] === 120 && (int) $row['is_free'] === 0, 'lesson fields not stored');

        return '3 lessons';
    });

    p4cCheck('lesson update can toggle free/visible and reports changes', function () use (
        $adminId,
        $courseId,
        &$paidLesson
    ) {
        $updated = p4cOk(AdminCourseContent::updateLesson($adminId, $courseId, $paidLesson, p4cLesson('درس مدفوع', [
            'is_free'          => '1',
            'is_visible'       => '0',
            'content_type'     => 'text',
            'duration_seconds' => '',
            'content'          => 'نص محدث',
        ])), 'update paid');

        p4cExpect(($updated['changed'] ?? false) === true, 'lesson update did not change');

        $row = DB::fetch('SELECT is_free, is_visible, content_type, content, duration_seconds FROM nv_course_lessons WHERE id = ?', [$paidLesson]);
        p4cExpect((int) $row['is_free'] === 1 && (int) $row['is_visible'] === 0, 'visibility flags not updated');
        p4cExpect($row['content_type'] === 'text' && $row['content'] === 'نص محدث', 'content not updated');
        p4cExpect($row['duration_seconds'] === null, 'duration was not cleared');

        // Restore the paid lesson for the public/privacy tests.
        p4cOk(AdminCourseContent::updateLesson($adminId, $courseId, $paidLesson, p4cLesson('درس مدفوع', [
            'is_free'      => '0',
            'is_visible'   => '1',
            'content_type' => 'video',
        ])), 'restore paid');

        return 'ok';
    });

    p4cCheck('lesson reorder swaps positions inside a section', function () use (
        $adminId,
        $courseId,
        $sectionA,
        &$freeLesson
    ) {
        p4cOk(AdminCourseContent::moveLesson($adminId, $courseId, $freeLesson, 'down'), 'move free down');

        $tree = p4cOk(AdminCourseContent::tree($adminId, $courseId), 'tree');
        $section = p4cTreeSection($tree['sections'], 'القسم أ');
        p4cExpect($section !== null, 'section A missing');
        $firstId = (int) ($section['lessons'][0]['id'] ?? 0);
        p4cExpect($firstId !== $freeLesson, 'free lesson did not move down');

        p4cOk(AdminCourseContent::moveLesson($adminId, $courseId, $freeLesson, 'up'), 'move free up');

        return 'ok';
    });

    // ------------------------------------------------------------------ cover

    p4cCheck('a course cover is stored as a private WebP and exposed as a media URL', function () use (
        $adminId,
        $courseId,
        $slugPrefix,
        &$coverPath
    ) {
        $image = p4cImageFile();
        $stored = CourseMedia::storeCourseCover(p4cUpload($image, 'cover.jpg', 'image/jpeg'));
        p4cOk($stored, 'store cover');

        $coverPath = (string) $stored['file']['path'];
        p4cExpect(CourseMedia::isCoverPath($coverPath), 'cover path has the wrong shape: ' . $coverPath);
        p4cExpect(is_file((string) CourseMedia::absolutePath($coverPath)), 'cover file was not written');
        p4cExpect($stored['file']['mime'] === 'image/webp', 'cover is not WebP');
        p4cExpect($stored['file']['thumb_path'] === null, 'cover kept an orphan thumbnail');
        p4cExpect(!is_file(NV_BASE_PATH . '/storage/private/uploads/' . $coverPath . '.thumb'), 'no thumb expected');

        $input = p4cCourseInput($slugPrefix . 'course', [
            'status'     => 'published',
            'cover_path' => $coverPath,
        ]);
        p4cOk(AdminCourses::update($adminId, $courseId, $input), 'attach cover');

        $detail = p4cOk(AdminCourses::find($adminId, $courseId), 'find covered course');
        $coverUrl = (string) ($detail['course']['cover_url'] ?? '');
        p4cExpect($coverUrl !== '' && strpos($coverUrl, '/media/course/' . $courseId . '/cover') !== false, 'cover_url not exposed: ' . $coverUrl);
        p4cExpect(!isset($detail['course']['image_path']), 'detail still exposes image_path');

        $public = p4cOk(AdminCourses::publicBySlug($slugPrefix . 'course'), 'public covered course');
        p4cExpect(($public['course']['cover_url'] ?? '') !== '', 'public cover_url is empty');

        return $coverPath;
    });

    p4cCheck('the cover is served to guests only for a published course', function () use ($adminId, $courseId, $coverPath) {
        $guest = AdminCourseContent::coverForServing($courseId, 0);
        p4cExpect(is_array($guest) && ($guest['mime'] ?? '') === 'image/webp', 'published cover not served to a guest');

        DB::execute('UPDATE nv_courses SET status = ? WHERE id = ?', ['draft', $courseId]);
        p4cExpect(AdminCourseContent::coverForServing($courseId, 0) === null, 'draft cover served to a guest');
        p4cExpect(is_array(AdminCourseContent::coverForServing($courseId, $adminId)), 'draft cover hidden from an admin');
        DB::execute('UPDATE nv_courses SET status = ? WHERE id = ?', ['published', $courseId]);

        return $coverPath;
    });

    // ------------------------------------------------------------------ images

    $freeFileId = $paidFileId = 0;

    p4cCheck('lesson images are converted to WebP with a 400px thumbnail and random names', function () use (
        $adminId,
        $courseId,
        $freeLesson,
        &$freeFileId
    ) {
        $image = p4cImageFile();
        $result = p4cOk(AdminCourseContent::uploadFiles($adminId, $courseId, $freeLesson, [
            p4cUpload($image, 'lesson photo.jpg', 'image/jpeg'),
        ]), 'upload image');

        $file = DB::fetch('SELECT * FROM nv_course_lesson_files WHERE id = ?', [(int) $result['ids'][0]]);
        p4cExpect($file !== null, 'image row missing');
        $freeFileId = (int) $file['id'];

        p4cExpect($file['kind'] === 'image', 'wrong kind');
        p4cExpect($file['mime'] === 'image/webp', 'stored mime is not WebP');
        p4cExpect($file['original_name'] === 'lesson photo.jpg', 'original name lost');
        p4cExpect(CourseMedia::isLessonPath((string) $file['path']), 'lesson path shape: ' . $file['path']);
        p4cExpect(strpos((string) $file['path'], '/' . $courseId . '/lessons/' . $freeLesson . '/images/') !== false, 'path not grouped by course/lesson');
        p4cExpect(preg_match('/\/[a-f0-9]{32}\.webp$/', (string) $file['path']) === 1, 'file name is not random');
        p4cExpect(is_file((string) CourseMedia::absolutePath((string) $file['path'])), 'image file missing');
        p4cExpect(is_file((string) CourseMedia::absolutePath((string) $file['thumb_path'])), 'thumbnail file missing');
        p4cExpect((int) $file['width'] === 400, 'thumbnail width is ' . $file['width']);

        return $file['original_name'] . ' -> ' . $file['path'];
    });

    p4cCheck('an invalid lesson file is rejected without leaving a row', function () use ($adminId, $courseId, $freeLesson) {
        $path = p4cTemp('txt');
        file_put_contents($path, 'not allowed');

        $before = (int) DB::scalar('SELECT COUNT(*) FROM nv_course_lesson_files WHERE lesson_id = ?', [$freeLesson]);
        $result = AdminCourseContent::uploadFiles($adminId, $courseId, $freeLesson, [
            p4cUpload($path, 'notes.txt', 'text/plain'),
        ]);
        p4cReason($result, 'validation', 'invalid file');
        $after = (int) DB::scalar('SELECT COUNT(*) FROM nv_course_lesson_files WHERE lesson_id = ?', [$freeLesson]);
        p4cExpect($before === $after, 'invalid upload inserted a row');

        return 'rejected';
    });

    p4cCheck('free lesson media is public, paid lesson media is not', function () use (
        $adminId,
        $studentId,
        $courseId,
        $paidLesson,
        $freeFileId,
        &$paidFileId
    ) {
        $image = p4cImageFile();
        $upload = p4cOk(AdminCourseContent::uploadFiles($adminId, $courseId, $paidLesson, [
            p4cUpload($image, 'paid photo.jpg', 'image/jpeg'),
        ]), 'upload paid image');
        $paidFileId = (int) $upload['ids'][0];

        p4cExpect(is_array(AdminCourseContent::lessonFileForServing($freeFileId, 0)), 'guest cannot read a free lesson file');
        p4cExpect(AdminCourseContent::lessonFileForServing($paidFileId, 0) === null, 'guest read a paid lesson file');
        p4cExpect(AdminCourseContent::lessonFileForServing($paidFileId, $studentId) === null, 'student read a paid lesson file');
        p4cExpect(is_array(AdminCourseContent::lessonFileForServing($paidFileId, $adminId)), 'admin cannot read a paid lesson file');
        p4cExpect(AdminCourseContent::lessonThumbForServing($freeFileId, 0) !== null, 'guest cannot read a free thumbnail');

        return 'free/paid access enforced';
    });

    // ------------------------------------------------------------------ videos

    $convertedId = $failedId = 0;

    p4cCheck('a video is converted to WebM and the original is released', function () use (
        $adminId,
        $courseId,
        $freeLesson,
        &$convertedId
    ) {
        $video = p4cVideoFile();

        if ($video === null) {
            throw new RuntimeException('ffmpeg is not available to generate the fixture; conversion was not verified');
        }

        $upload = p4cOk(AdminCourseContent::uploadFiles($adminId, $courseId, $freeLesson, [
            p4cUpload($video, 'clip.mp4', 'video/mp4'),
        ]), 'upload video');
        $convertedId = (int) $upload['ids'][0];

        $row = DB::fetch('SELECT * FROM nv_course_lesson_files WHERE id = ?', [$convertedId]);
        p4cExpect($row !== null && $row['kind'] === 'video', 'video row missing');
        p4cExpect($row['state'] === 'ready', 'video state is ' . $row['state'] . ' (' . $row['error_message'] . ')');
        p4cExpect($row['mime'] === 'video/webm', 'video mime is ' . $row['mime']);
        p4cExpect(preg_match('/\.webm$/', (string) $row['path']) === 1, 'converted path is not WebM');
        p4cExpect(is_file((string) CourseMedia::absolutePath((string) $row['path'])), 'converted WebM missing');
        p4cExpect((int) ($row['duration_seconds'] ?? 0) >= 1, 'duration was not probed');

        return basename((string) $row['path']);
    });

    p4cCheck('a failed conversion keeps the original file and reports the failure', function () use (
        $adminId,
        $courseId,
        $freeLesson,
        &$failedId
    ) {
        $fake = p4cFakeMp4();
        $upload = p4cOk(AdminCourseContent::uploadFiles($adminId, $courseId, $freeLesson, [
            p4cUpload($fake, 'broken.mp4', 'video/mp4'),
        ]), 'upload broken video');
        $failedId = (int) $upload['ids'][0];

        $row = DB::fetch('SELECT * FROM nv_course_lesson_files WHERE id = ?', [$failedId]);
        p4cExpect($row !== null, 'failed video row missing');
        p4cExpect($row['state'] === 'failed', 'broken video is not marked failed');
        p4cExpect($row['error_message'] === 'conversion_failed', 'unexpected error: ' . $row['error_message']);
        p4cExpect(preg_match('/\.mp4$/', (string) $row['path']) === 1, 'original MP4 path was not retained');
        p4cExpect(is_file((string) CourseMedia::absolutePath((string) $row['path'])), 'original MP4 was deleted after a failed conversion');

        return 'original retained';
    });

    // ---------------------------------------------------------- public content

    p4cCheck('paid lesson bodies and files never reach the public tree', function () use (
        $adminId,
        $courseId,
        $slugPrefix,
        $freeLesson,
        $paidLesson,
        $hiddenLesson
    ) {
        $paid = p4cOk(AdminCourseContent::publicTree($slugPrefix . 'course', $paidLesson), 'public paid');
        p4cExpect(($paid['selected']['locked'] ?? null) === true, 'paid lesson is not locked');
        p4cExpect(array_key_exists('content', $paid['selected']) && $paid['selected']['content'] === null, 'paid lesson content leaked');
        p4cExpect(($paid['selected']['files'] ?? ['x']) === [], 'paid lesson files leaked');

        $free = p4cOk(AdminCourseContent::publicTree($slugPrefix . 'course', $freeLesson), 'public free');
        p4cExpect(($free['selected']['locked'] ?? null) === false, 'free lesson is locked');
        p4cExpect(($free['selected']['content'] ?? '') !== '', 'free lesson content missing');

        $allLessons = [];
        foreach ($free['sections'] as $section) {
            foreach ($section['lessons'] as $lesson) {
                $allLessons[(int) $lesson['id']] = $lesson;
            }
        }

        p4cExpect(!isset($allLessons[$hiddenLesson]), 'hidden lesson appears publicly');
        p4cExpect(isset($allLessons[$paidLesson]), 'paid lesson missing from the outline');

        return 'privacy ok';
    });

    p4cCheck('a free course unlocks its paid lessons', function () use ($adminId, $slugPrefix, $paidLesson) {
        $freeCourseId = (int) DB::scalar('SELECT id FROM nv_courses WHERE slug = ?', [$slugPrefix . 'free']);
        p4cExpect($freeCourseId > 0, 'free course missing');

        $section = p4cOk(AdminCourseContent::createSection($adminId, $freeCourseId, p4cSection('قسم مجاني')), 'section');
        $lesson = p4cOk(AdminCourseContent::createLesson($adminId, $freeCourseId, (int) $section['id'], p4cLesson('درس مدفوع داخل كورس مجاني', [
            'is_free' => '0',
        ])), 'lesson');

        $public = p4cOk(AdminCourseContent::publicTree($slugPrefix . 'free', (int) $lesson['id']), 'public free course');
        p4cExpect(($public['selected']['locked'] ?? null) === false, 'course-level free did not unlock the lesson');
        p4cExpect(($public['selected']['content'] ?? '') !== '', 'course-level free content missing');

        return 'unlocked';
    });

    // ---------------------------------------------------------------- deletion

    p4cCheck('deleting a file removes its row, original and thumbnail from disk', function () use ($adminId, $courseId, $freeFileId) {
        $row = DB::fetch('SELECT path, thumb_path FROM nv_course_lesson_files WHERE id = ?', [$freeFileId]);
        p4cExpect($row !== null, 'file row missing before delete');
        $path = (string) CourseMedia::absolutePath((string) $row['path']);
        $thumb = (string) CourseMedia::absolutePath((string) $row['thumb_path']);

        p4cOk(AdminCourseContent::deleteFile($adminId, $courseId, $freeFileId), 'delete file');

        p4cExpect(DB::fetch('SELECT id FROM nv_course_lesson_files WHERE id = ?', [$freeFileId]) === null, 'file row survived');
        p4cExpect(!is_file($path), 'original file survived');
        p4cExpect(!is_file($thumb), 'thumbnail survived');

        return 'removed';
    });

    p4cCheck('deleting a lesson removes its files, and a section cascade removes lessons', function () use (
        $adminId,
        $courseId,
        $sectionA,
        $sectionB,
        $paidLesson,
        $failedId
    ) {
        $failedRow = DB::fetch('SELECT path FROM nv_course_lesson_files WHERE id = ?', [$failedId]);
        $failedPath = $failedRow !== null ? (string) CourseMedia::absolutePath((string) $failedRow['path']) : '';

        p4cOk(AdminCourseContent::deleteLesson($adminId, $courseId, $paidLesson), 'delete paid lesson');
        p4cExpect(DB::fetch('SELECT id FROM nv_course_lessons WHERE id = ?', [$paidLesson]) === null, 'lesson row survived');
        p4cExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_lesson_files WHERE lesson_id = ?', [$paidLesson]) === 0, 'lesson files survived');

        $before = (int) DB::scalar('SELECT COUNT(*) FROM nv_course_lessons WHERE section_id = ?', [$sectionA]);
        p4cOk(AdminCourseContent::deleteSection($adminId, $courseId, $sectionA), 'delete section A');
        p4cExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_lessons WHERE section_id = ?', [$sectionA]) === 0, 'section lessons survived');
        p4cExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_sections WHERE id = ?', [$sectionA]) === 0, 'section row survived');
        p4cExpect($before > 0, 'section had no lessons to cascade');
        p4cExpect($failedPath === '' || !is_file($failedPath), 'cascaded lesson file survived on disk');

        p4cOk(AdminCourseContent::deleteSection($adminId, $courseId, $sectionB), 'delete section B');

        return 'cascade ok';
    });

    // -------------------------------------------------------------- permission

    p4cCheck('a student cannot read or write course content', function () use ($studentId, $adminId, $courseId) {
        p4cSession($studentId);
        p4cExpect((AdminCourseContent::tree($studentId, $courseId)['ok'] ?? false) === false, 'student read the tree');
        p4cExpect((AdminCourseContent::createSection($studentId, $courseId, p4cSection('طالب'))['ok'] ?? false) === false, 'student created a section');
        p4cSession($adminId);

        return 'denied';
    });

    p4cCheck('a stale session version cannot write', function () use ($adminId, $courseId, $sectionB) {
        p4cSession($adminId);
        $_SESSION['auth_session_version'] = 999999;
        $result = AdminCourseContent::createSection($adminId, $courseId, p4cSection('جلسة قديمة'));
        p4cReason($result, 'stale_session', 'stale write');
        p4cSession($adminId);

        return 'stale blocked';
    });
} finally {
    // Remove any files that still belong to the fixtures.
    $ids = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll('SELECT id FROM nv_courses WHERE slug LIKE ?', [$slugPrefix . '%'])
    );

    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::fetchAll(
            'SELECT path, thumb_path FROM nv_course_lesson_files WHERE course_id IN (' . $placeholders . ')',
            $ids
        );

        foreach ($rows as $row) {
            CourseMedia::deleteStored((string) $row['path'], $row['thumb_path'] === null ? null : (string) $row['thumb_path']);
        }

        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'course' AND target_id IN (" . $placeholders . ')',
            $ids
        );
    }

    DB::execute('DELETE FROM nv_courses WHERE slug LIKE ?', [$slugPrefix . '%']);
    DB::execute('DELETE FROM nv_users WHERE email LIKE ?', ['phase4.content.%@novavix.test']);

    CourseMedia::deleteStored($coverPath);

    foreach ($tempFiles as $temp) {
        @unlink($temp);
    }

    $_SESSION = [];
}

// -------------------------------------------------------------------- report

$passed  = 0;
$failed  = 0;

echo PHP_EOL . 'Novavix Academy — Phase 4 course content suite' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'];
        if ($result['detail'] !== '') {
            echo ' — ' . $result['detail'];
        }
        echo PHP_EOL;
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
