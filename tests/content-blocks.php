<?php

declare(strict_types=1);

/**
 * Phase 10 — lesson content blocks (test database only).
 * Run: php tests/content-blocks.php
 *
 * Uses the isolated *_test database (migration 013). Fixtures use the
 * phase10.blocks.* e-mail prefix and p10blocks- slug prefix.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\AdminCourseContent;
use App\Services\AdminCourses;
use App\Services\CourseBlocks;
use App\Services\CourseMedia;
use App\Services\HtmlSanitizer;

$results = [];
$createdFiles = [];

function cbCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function cbExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $result */
function cbOk(array $result, string $context): array
{
    cbExpect(($result['ok'] ?? null) === true, $context . ': ' . cbJson($result));

    return $result;
}

/** @param array<string, mixed> $result */
function cbReason(array $result, string $reason, string $context): void
{
    cbExpect(
        ($result['ok'] ?? null) === false && ($result['reason'] ?? null) === $reason,
        $context . ' expected "' . $reason . '": ' . cbJson($result)
    );
}

/** @param array<string, mixed> $result */
function cbJson(array $result): string
{
    return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: 'unprintable';
}

/** @param array<string, mixed> $result */
function cbField(array $result, string $key): string
{
    $errors = $result['errors'] ?? $result['fields'] ?? [];

    return is_array($errors) ? (string) ($errors[$key] ?? '') : '';
}

function cbUser(int $roleId): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase10', 'Blocks', 'phase10.blocks.' . bin2hex(random_bytes(4)) . '@novavix.test',
            '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'active']
    );

    return (int) DB::lastInsertId();
}

function cbSession(int $userId): void
{
    $row = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$userId]);
    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

/** @param array<string, mixed> $overrides */
function cbCourse(string $slug, array $overrides = []): array
{
    return array_merge([
        'title_ar'       => 'كورس بلوكات ' . $slug,
        'slug'           => $slug,
        'summary_ar'     => 'ملخص',
        'description_ar' => 'وصف',
        'level'          => 'beginner',
        'duration'       => '1 hour',
        'price'          => '49',
        'discount_price' => '',
        'status'         => 'draft',
    ], $overrides);
}

/**
 * Insert a ready image row backed by a real file on disk.
 */
function cbImageFile(int $courseId, int $lessonId, int $actorId, string $name): int
{
    global $createdFiles;

    $relative = 'courses/' . $courseId . '/blocks/' . $name;
    $absolute = CourseMedia::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $dir = dirname($absolute);

    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAEUlEQVR42mNk+M/AwMDAwAAAJgABWwH2GQAAAABJRU5ErkJggg==');
    file_put_contents($absolute, $png);
    $createdFiles[] = $absolute;

    DB::execute(
        'INSERT INTO nv_course_lesson_files
            (course_id, lesson_id, kind, original_name, path, mime, size_bytes, width, height, state, sort_order, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$courseId, $lessonId, 'image', $name, $relative, 'image/png', strlen($png), 2, 1, 'ready', 0, $actorId]
    );

    return (int) DB::lastInsertId();
}

if (!CourseBlocks::supported()) {
    fwrite(STDERR, "Migration 013 is not applied to the test database; cannot run block tests.\n");
    exit(1);
}

$suffix = bin2hex(random_bytes(5));
$slugPrefix = 'p10blocks-' . $suffix . '-';
$adminRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'admin'");
$studentRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");

$adminId = cbUser($adminRoleId);
$studentId = cbUser($studentRoleId);
cbSession($adminId);

$freeCourse = 0;
$paidCourse = 0;
$freeLesson = 0;
$paidLesson = 0;

try {
    $created = cbOk(AdminCourses::create($adminId, cbCourse($slugPrefix . 'free', [
        'is_free' => '1',
        'status'  => 'published',
    ])), 'free course');
    $freeCourse = (int) $created['id'];

    $created = cbOk(AdminCourses::create($adminId, cbCourse($slugPrefix . 'paid', [
        'status' => 'published',
    ])), 'paid course');
    $paidCourse = (int) $created['id'];

    $section = cbOk(AdminCourseContent::createSection($adminId, $freeCourse, [
        'title_ar' => 'قسم',
        'summary_ar' => '',
    ]), 'free section');

    $lesson = cbOk(AdminCourseContent::createLesson($adminId, $freeCourse, (int) $section['id'], [
        'title_ar' => 'درس',
        'description_ar' => '',
        'content' => 'legacy',
        'content_type' => 'text',
        'duration_seconds' => '60',
        'is_free' => '1',
        'is_visible' => '1',
    ]), 'free lesson');
    $freeLesson = (int) $lesson['id'];

    $section = cbOk(AdminCourseContent::createSection($adminId, $paidCourse, [
        'title_ar' => 'قسم مدفوع',
        'summary_ar' => '',
    ]), 'paid section');

    $lesson = cbOk(AdminCourseContent::createLesson($adminId, $paidCourse, (int) $section['id'], [
        'title_ar' => 'درس مدفوع',
        'description_ar' => '',
        'content' => 'legacy',
        'content_type' => 'text',
        'duration_seconds' => '60',
        'is_free' => '0',
        'is_visible' => '1',
    ]), 'paid lesson');
    $paidLesson = (int) $lesson['id'];

    $imageA = cbImageFile($freeCourse, $freeLesson, $adminId, 'a-' . $suffix . '.png');
    $imageB = cbImageFile($freeCourse, $freeLesson, $adminId, 'b-' . $suffix . '.png');
    $foreign = cbImageFile($paidCourse, $paidLesson, $adminId, 'foreign-' . $suffix . '.png');

    cbCheck('rich text is sanitized on write and keeps allowed markup', function () use ($adminId, $freeCourse, $freeLesson) {
        $result = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'text',
            'title_ar' => 'عنوان',
            'body_ar' => '<h2>عنوان</h2><p onclick="alert(1)">نص <strong>مهم</strong><script>alert(2)</script>'
                . '<a href="javascript:alert(3)">رابط</a></p><table><tr><td>1</td></tr></table>'
                . '<?php echo "x"; ?>',
            'is_visible' => '1',
        ]), 'create text block');

        $row = DB::fetch('SELECT body_ar FROM nv_course_content_blocks WHERE id = ?', [(int) $result['id']]);
        cbExpect(strpos((string) $row['body_ar'], '<script') === false, 'script survived');
        cbExpect(stripos((string) $row['body_ar'], 'onclick') === false, 'onclick survived');
        cbExpect(stripos((string) $row['body_ar'], 'javascript:') === false, 'javascript href survived');
        cbExpect(strpos((string) $row['body_ar'], '<strong>') !== false, 'strong was removed');
        cbExpect(strpos((string) $row['body_ar'], '<table>') !== false, 'table was removed');
        cbExpect(strpos((string) $row['body_ar'], '<?') === false, 'processing instruction survived');
        cbExpect(stripos((string) $row['body_ar'], '<svg') === false, 'svg survived');
        cbExpect(stripos((string) $row['body_ar'], '<iframe') === false, 'iframe survived');
        cbExpect(stripos((string) $row['body_ar'], 'javascript:') === false, 'javascript survived');

        return 'sanitized';
    });

    cbCheck('an empty text block is rejected', function () use ($adminId, $freeCourse, $freeLesson) {
        $result = CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'text',
            'body_ar' => '',
        ]);
        cbExpect(($result['ok'] ?? null) === false && ($result['reason'] ?? null) === 'validation', 'empty not rejected');
        cbExpect(cbField($result, 'body_ar') === 'required', 'missing required field');

        return 'required';
    });

    cbCheck('YouTube accepts watch, short, embed and bare ids; rejects others', function () use ($adminId, $freeCourse, $freeLesson) {
        $accepted = [
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://youtu.be/dQw4w9WgXcQ',
            'https://www.youtube.com/embed/dQw4w9WgXcQ',
            'dQw4w9WgXcQ',
        ];

        foreach ($accepted as $url) {
            cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
                'type' => 'youtube',
                'youtube_url' => $url,
                'is_visible' => '1',
            ]), 'accepted ' . $url);
        }

        foreach (['https://vimeo.com/12345', 'https://youtube.com.evil.test/watch?v=dQw4w9WgXcQ', '<iframe src="x"></iframe>'] as $bad) {
            $result = CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
                'type' => 'youtube',
                'youtube_url' => $bad,
                'is_visible' => '1',
            ]);
            cbExpect(($result['ok'] ?? null) === false && ($result['reason'] ?? null) === 'validation', 'accepted ' . $bad);
            cbExpect(cbField($result, 'youtube_url') === 'invalid_video', 'wrong field for ' . $bad);
        }

        return '4 accepted, 3 rejected';
    });

    cbCheck('meeting blocks accept Zoom/Meet links and reject unsafe URLs', function () use ($adminId, $freeCourse, $freeLesson) {
        $zoom = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'meeting',
            'title_ar' => 'جلسة مباشرة',
            'meeting_provider' => 'zoom',
            'meeting_url' => 'https://us02web.zoom.us/j/12345678901?pwd=AbCdEf',
            'is_visible' => '1',
        ]), 'zoom meeting');

        $meet = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'meeting',
            'meeting_provider' => 'meet',
            'meeting_url' => 'https://meet.google.com/abc-defg-hij',
            'is_visible' => '1',
        ]), 'meet meeting');

        $public = CourseBlocks::publicForCourse($freeCourse)[$freeLesson] ?? [];
        $found = [];

        foreach ($public as $block) {
            if ((string) ($block['type'] ?? '') === 'meeting') {
                $found[(int) $block['id']] = $block;
            }
        }

        cbExpect(isset($found[(int) $zoom['id']]), 'zoom meeting missing publicly');
        cbExpect(isset($found[(int) $meet['id']]), 'meet meeting missing publicly');
        cbExpect(($found[(int) $zoom['id']]['meeting_provider'] ?? '') === 'zoom', 'zoom provider lost');
        cbExpect(($found[(int) $zoom['id']]['meeting_url'] ?? '') === 'https://us02web.zoom.us/j/12345678901?pwd=AbCdEf', 'zoom url changed');
        cbExpect(($found[(int) $meet['id']]['meeting_label'] ?? '') === 'Google Meet', 'meet label missing');

        $bad = [
            ['zoom', 'http://zoom.us/j/123456789', 'http'],
            ['zoom', 'https://meet.google.com/abc-defg-hij', 'provider mismatch'],
            ['meet', 'https://zoom.us/j/123456789', 'provider mismatch reversed'],
            ['meet', 'https://meet.google.com.evil.test/abc-defg-hij', 'foreign host'],
            ['zoom', 'https://user:pass@zoom.us/j/123456789', 'credentials'],
            ['zoom', 'javascript:alert(1)', 'scheme'],
            ['meet', 'https://meet.google.com/abc-defg-hij#x', 'fragment'],
        ];

        foreach ($bad as [$provider, $url, $why]) {
            $result = CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
                'type' => 'meeting',
                'meeting_provider' => $provider,
                'meeting_url' => $url,
            ]);

            cbExpect(($result['ok'] ?? null) === false && ($result['reason'] ?? null) === 'validation',
                'accepted ' . $why);
            cbExpect(cbField($result, 'meeting_url') === 'invalid_meeting_url',
                'wrong field for ' . $why . ': ' . cbJson($result));
        }

        $noProvider = CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'meeting',
            'meeting_provider' => '',
            'meeting_url' => 'https://zoom.us/j/123456789',
        ]);
        cbExpect(cbField($noProvider, 'meeting_provider') === 'invalid_option', 'empty provider accepted');

        /* A tampered row must disappear from public output, not render. */
        DB::execute('UPDATE nv_course_content_blocks SET body_ar = ? WHERE id = ?', [
            'javascript:alert(1)', (int) $zoom['id'],
        ]);
        $afterTamper = CourseBlocks::publicForCourse($freeCourse)[$freeLesson] ?? [];

        foreach ($afterTamper as $block) {
            cbExpect((int) $block['id'] !== (int) $zoom['id'], 'tampered meeting still public');
        }

        DB::execute('UPDATE nv_course_content_blocks SET body_ar = ? WHERE id = ?', [
            'https://us02web.zoom.us/j/12345678901?pwd=AbCdEf', (int) $zoom['id'],
        ]);

        return '2 accepted, 8 rejected, tamper hidden';
    });

    cbCheck('images reject foreign lessons, duplicates and empty sets', function () use ($adminId, $freeCourse, $freeLesson, $imageA, $imageB, $foreign) {
        $cross = CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'image',
            'images' => [['file_id' => (string) $foreign]],
        ]);
        cbExpect(cbField($cross, 'images') === 'invalid_file', 'foreign lesson image accepted: ' . cbJson($cross));

        $duplicate = CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'gallery',
            'images' => [
                ['file_id' => (string) $imageA],
                ['file_id' => (string) $imageA],
            ],
        ]);
        cbExpect(cbField($duplicate, 'images') === 'duplicate_image', 'duplicate accepted');

        $empty = CourseBlocks::create($adminId, $freeCourse, $freeLesson, ['type' => 'gallery', 'images' => []]);
        cbExpect(cbField($empty, 'images') === 'required', 'empty gallery accepted');

        $single = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'image',
            'title_ar' => 'صورة',
            'images' => [['file_id' => (string) $imageA, 'caption_ar' => 'تعليق']],
        ]), 'single image');

        $gallery = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'gallery',
            'images' => [
                ['file_id' => (string) $imageA, 'caption_ar' => 'أ'],
                ['file_id' => (string) $imageB, 'caption_ar' => 'ب'],
            ],
        ]), 'gallery');

        $tree = cbOk(AdminCourseContent::tree($adminId, $freeCourse), 'editor tree');
        $blocks = [];
        foreach ((array) $tree['sections'] as $sectionRow) {
            foreach ((array) $sectionRow['lessons'] as $lessonRow) {
                if ((int) $lessonRow['id'] === $freeLesson) {
                    $blocks = (array) $lessonRow['blocks'];
                }
            }
        }

        $found = 0;
        foreach ($blocks as $block) {
            if ((int) $block['id'] === (int) $single['id'] && count((array) $block['images']) === 1) {
                $found++;
            }
            if ((int) $block['id'] === (int) $gallery['id'] && count((array) $block['images']) === 2) {
                $found++;
            }
        }

        cbExpect($found === 2, 'editor tree image counts missing');

        return 'validated';
    });

    cbCheck('invisible blocks are hidden publicly but editable', function () use ($adminId, $freeCourse, $freeLesson) {
        $hidden = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'text',
            'body_ar' => 'نص مخفي',
            'is_visible' => '0',
        ]), 'hidden text');

        $public = CourseBlocks::publicForCourse($freeCourse);
        $publicIds = array_map(static fn (array $row): int => (int) $row['id'], $public[$freeLesson] ?? []);
        cbExpect(!in_array((int) $hidden['id'], $publicIds, true), 'hidden block exposed publicly');

        $editor = CourseBlocks::editorForCourse($freeCourse);
        $editorIds = array_map(static fn (array $row): int => (int) $row['id'], $editor[$freeLesson] ?? []);
        cbExpect(in_array((int) $hidden['id'], $editorIds, true), 'hidden block missing from editor');

        return 'hidden';
    });

    cbCheck('blocks reorder and the public order follows', function () use ($adminId, $freeCourse, $freeLesson) {
        $first = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'text', 'body_ar' => 'أول',
        ]), 'order first');
        $second = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'text', 'body_ar' => 'ثاني',
        ]), 'order second');

        cbOk(CourseBlocks::move($adminId, $freeCourse, (int) $second['id'], 'up'), 'move up');

        $public = CourseBlocks::publicForCourse($freeCourse);
        $titles = array_map(
            static fn (array $row): string => (string) ($row['body_ar'] ?? ''),
            $public[$freeLesson] ?? []
        );
        $secondPos = array_search('ثاني', $titles, true);
        $firstPos = array_search('أول', $titles, true);
        cbExpect($secondPos !== false && $firstPos !== false && $secondPos < $firstPos, 'move up had no effect');

        cbOk(CourseBlocks::move($adminId, $freeCourse, (int) $second['id'], 'down'), 'move down');

        return 'moved';
    });

    cbCheck('update sanitizes and delete removes the block', function () use ($adminId, $freeCourse, $freeLesson) {
        $created = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'text', 'body_ar' => 'قبل',
        ]), 'update create');

        cbOk(CourseBlocks::update($adminId, $freeCourse, (int) $created['id'], [
            'type' => 'text',
            'body_ar' => '<p>بعد<iframe src="https://evil.test"></iframe></p>',
        ]), 'update block');

        $row = DB::fetch('SELECT body_ar FROM nv_course_content_blocks WHERE id = ?', [(int) $created['id']]);
        cbExpect(strpos((string) $row['body_ar'], '<iframe') === false, 'iframe survived update');
        cbExpect(strpos((string) $row['body_ar'], 'بعد') !== false, 'body lost on update');

        cbOk(CourseBlocks::delete($adminId, $freeCourse, (int) $created['id']), 'delete block');
        cbExpect(DB::fetch('SELECT id FROM nv_course_content_blocks WHERE id = ?', [(int) $created['id']]) === null, 'block row survived delete');

        return 'updated + deleted';
    });

    cbCheck('a block cannot be edited through another course', function () use ($adminId, $freeCourse, $freeLesson, $paidCourse) {
        $created = cbOk(CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'text', 'body_ar' => 'محدد',
        ]), 'scope create');

        $result = CourseBlocks::update($adminId, $paidCourse, (int) $created['id'], ['type' => 'text', 'body_ar' => 'اختطاف']);
        cbReason($result, 'not_found', 'cross-course update');

        return 'scoped';
    });

    cbCheck('students cannot write blocks', function () use ($studentId, $adminId, $freeCourse, $freeLesson) {
        cbSession($studentId);

        $result = CourseBlocks::create($studentId, $freeCourse, $freeLesson, [
            'type' => 'text', 'body_ar' => 'لا',
        ]);
        cbReason($result, 'forbidden', 'student create');

        cbSession($adminId);

        return 'forbidden';
    });

    cbCheck('inline images must belong to the same lesson', function () use ($adminId, $freeCourse, $freeLesson, $foreign) {
        $result = CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'text',
            'body_ar' => '<p><img src="/media/lesson/' . $foreign . '" alt="x"></p>',
        ]);
        cbExpect(cbField($result, 'body_ar') === 'invalid_image', 'foreign inline image accepted: ' . cbJson($result));

        $unquoted = CourseBlocks::create($adminId, $freeCourse, $freeLesson, [
            'type' => 'text',
            'body_ar' => '<p><img src=/media/lesson/' . $foreign . ' alt=x></p>',
        ]);
        cbExpect(
            ($unquoted['ok'] ?? null) === false && cbField($unquoted, 'body_ar') === 'invalid_image',
            'unquoted foreign inline image accepted: ' . cbJson($unquoted)
        );

        return 'inline guarded (quoted + unquoted)';
    });

    cbCheck('publicTree exposes blocks only for unlocked lessons', function () use ($adminId, $freeCourse, $freeLesson, $paidCourse, $paidLesson, $slugPrefix) {
        cbOk(CourseBlocks::create($adminId, $paidCourse, $paidLesson, [
            'type' => 'text', 'body_ar' => 'نص مدفوع',
        ]), 'paid block');

        $public = cbOk(AdminCourseContent::publicTree($slugPrefix . 'free', $freeLesson, 0), 'public free tree');
        cbExpect((array) ($public['selected']['blocks'] ?? []) !== [], 'free lesson blocks missing');

        $paidPublic = cbOk(AdminCourseContent::publicTree($slugPrefix . 'paid', $paidLesson, 0), 'public paid tree');
        cbExpect((bool) ($paidPublic['selected']['locked'] ?? false), 'paid lesson not locked');
        cbExpect((array) ($paidPublic['selected']['blocks'] ?? []) === [], 'paid blocks leaked to guests');

        return 'gated';
    });

    cbCheck('deleting lessons and sections leaves no block, image or file orphans', function () use ($adminId, $freeCourse, $suffix) {
        $section = cbOk(AdminCourseContent::createSection($adminId, $freeCourse, [
            'title_ar' => 'قسم للحذف', 'summary_ar' => '',
        ]), 'delete-target section');

        $lessonOne = cbOk(AdminCourseContent::createLesson($adminId, $freeCourse, (int) $section['id'], [
            'title_ar' => 'درس للحذف',
            'description_ar' => '', 'content' => '',
            'content_type' => 'text', 'duration_seconds' => '60', 'is_free' => '1', 'is_visible' => '1',
        ]), 'delete-target lesson');

        $imageId = cbImageFile($freeCourse, (int) $lessonOne['id'], $adminId, 'delete-' . $suffix . '.png');
        $relative = (string) DB::scalar('SELECT path FROM nv_course_lesson_files WHERE id = ?', [$imageId]);
        $absolute = CourseMedia::storageRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        cbExpect(is_file($absolute), 'fixture image missing');

        cbOk(CourseBlocks::create($adminId, $freeCourse, (int) $lessonOne['id'], [
            'type' => 'gallery',
            'images' => [['file_id' => (string) $imageId, 'caption_ar' => 'صورة']],
        ]), 'gallery on delete-target lesson');

        cbOk(AdminCourseContent::deleteLesson($adminId, $freeCourse, (int) $lessonOne['id']), 'delete lesson');
        cbExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_content_blocks WHERE lesson_id = ?', [(int) $lessonOne['id']]) === 0, 'lesson blocks remained');
        cbExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_block_images WHERE file_id = ?', [$imageId]) === 0, 'block image links remained');
        cbExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_lesson_files WHERE id = ?', [$imageId]) === 0, 'file row remained');
        cbExpect(!is_file($absolute), 'file on disk remained');

        $lessonTwo = cbOk(AdminCourseContent::createLesson($adminId, $freeCourse, (int) $section['id'], [
            'title_ar' => 'درس ثانٍ',
            'description_ar' => '', 'content' => '',
            'content_type' => 'text', 'duration_seconds' => '60', 'is_free' => '1', 'is_visible' => '1',
        ]), 'second delete-target lesson');
        cbOk(CourseBlocks::create($adminId, $freeCourse, (int) $lessonTwo['id'], [
            'type' => 'text', 'body_ar' => 'نص',
        ]), 'block on second lesson');

        cbOk(AdminCourseContent::deleteSection($adminId, $freeCourse, (int) $section['id']), 'delete section');
        cbExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_lessons WHERE section_id = ?', [(int) $section['id']]) === 0, 'section lessons remained');
        cbExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_content_blocks WHERE lesson_id = ?', [(int) $lessonTwo['id']]) === 0, 'section blocks remained');

        return 'lesson + section cascade clean';
    });
} finally {
    if ($freeCourse > 0) {
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$freeCourse]);
    }

    if ($paidCourse > 0) {
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$paidCourse]);
    }

    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase10.blocks.%@novavix.test'");

    foreach ($createdFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }

    foreach ([$freeCourse, $paidCourse] as $courseId) {
        if ($courseId <= 0) {
            continue;
        }

        $dir = CourseMedia::storageRoot() . DIRECTORY_SEPARATOR . 'courses' . DIRECTORY_SEPARATOR . $courseId;

        if (is_dir($dir) && count((array) scandir($dir)) === 2) {
            @rmdir($dir);
        }
    }
}

$passed = 0;
$failed = 0;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name']
            . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo 'Result: ' . $passed . ' passed, ' . $failed . ' failed, ' . count($results) . ' total' . PHP_EOL;

exit($failed > 0 ? 1 : 0);
