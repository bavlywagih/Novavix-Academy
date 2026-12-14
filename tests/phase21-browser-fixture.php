<?php

declare(strict_types=1);

/**
 * Disposable Phase 21 browser fixture (test database + private uploads only).
 *
 *   php tests/phase21-browser-fixture.php create
 *   php tests/phase21-browser-fixture.php payments-off
 *   php tests/phase21-browser-fixture.php payments-on
 *   php tests/phase21-browser-fixture.php progress
 *   php tests/phase21-browser-fixture.php cleanup
 *
 * The browser suite needs a lesson whose blocks hold two different videos so it
 * can prove that a stored resume point belongs to one media position only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$action    = $argv[1] ?? '';
$stateFile = __DIR__ . '/storage/phase21-browser-fixture.json';
$uploads   = NV_BASE_PATH . '/storage/private/uploads';

function p21bIn(array $ids): string
{
    return implode(',', array_fill(0, max(count($ids), 1), '?'));
}

function p21bState(string $file): array
{
    return is_file($file) ? (array) (json_decode((string) file_get_contents($file), true) ?: []) : [];
}

function p21bHex(int $bytes = 8): string
{
    return bin2hex(random_bytes($bytes));
}

function p21bEnsure(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('cannot create ' . $dir);
    }
}

function p21bImage(string $absolute, int $width, int $height, array $from, array $to): void
{
    p21bEnsure(dirname($absolute));
    $image = imagecreatetruecolor($width, $height);

    for ($x = 0; $x < $width; $x++) {
        $ratio = $x / max(1, $width - 1);
        $color = imagecolorallocate(
            $image,
            (int) round($from[0] + ($to[0] - $from[0]) * $ratio),
            (int) round($from[1] + ($to[1] - $from[1]) * $ratio),
            (int) round($from[2] + ($to[2] - $from[2]) * $ratio)
        );
        imageline($image, $x, 0, $x, $height, $color);
    }

    imagewebp($image, $absolute, 82);
    imagedestroy($image);
}

function p21bVideo(string $absolute, int $seconds): bool
{
    p21bEnsure(dirname($absolute));
    $ffmpeg = trim((string) shell_exec('where ffmpeg 2>NUL'));
    $ffmpeg = $ffmpeg === '' ? 'ffmpeg' : strtok($ffmpeg, "\r\n");
    $command = escapeshellarg($ffmpeg)
        . ' -y -f lavfi -i "testsrc2=size=640x360:rate=25:duration=' . $seconds . '"'
        . ' -f lavfi -i "sine=frequency=440:duration=' . $seconds . '"'
        . ' -c:v libvpx-vp9 -b:v 0 -crf 42 -deadline realtime -cpu-used 8'
        . ' -c:a libopus -b:a 48k '
        . escapeshellarg($absolute) . ' 2>&1';

    exec($command, $output, $code);

    return $code === 0 && is_file($absolute);
}

// ---------------------------------------------------------------------------
// cleanup
// ---------------------------------------------------------------------------
if ($action === 'cleanup') {
    $state = p21bState($stateFile);
    @unlink($stateFile);

    $userIds   = array_map('intval', (array) ($state['user_ids'] ?? []));
    $courseIds = array_map('intval', (array) ($state['course_ids'] ?? []));
    $lessonIds = array_map('intval', (array) ($state['lesson_ids'] ?? []));
    $blockIds  = array_map('intval', (array) ($state['block_ids'] ?? []));
    $fileIds   = array_map('intval', (array) ($state['file_ids'] ?? []));
    $paths     = array_values(array_filter((array) ($state['upload_paths'] ?? []), 'is_string'));

    // Restore any payment-method toggle the suite left behind.
    $wasActive = array_map('intval', (array) ($state['payments_were_active'] ?? []));
    if ($wasActive !== []) {
        DB::execute('UPDATE nv_payment_methods SET is_active = 1 WHERE id IN (' . p21bIn($wasActive) . ')', $wasActive);
    }

    if ($lessonIds !== []) {
        DB::execute('DELETE FROM nv_lesson_progress WHERE lesson_id IN (' . p21bIn($lessonIds) . ')', $lessonIds);
        DB::execute('DELETE FROM nv_lesson_watch WHERE lesson_id IN (' . p21bIn($lessonIds) . ')', $lessonIds);
        DB::execute('DELETE FROM nv_lesson_notes WHERE lesson_id IN (' . p21bIn($lessonIds) . ')', $lessonIds);
        DB::execute('DELETE FROM nv_lesson_bookmarks WHERE lesson_id IN (' . p21bIn($lessonIds) . ')', $lessonIds);
    }

    if ($blockIds !== []) {
        DB::execute('DELETE FROM nv_course_block_images WHERE block_id IN (' . p21bIn($blockIds) . ')', $blockIds);
        DB::execute('DELETE FROM nv_course_content_blocks WHERE id IN (' . p21bIn($blockIds) . ')', $blockIds);
    }

    if ($courseIds !== []) {
        $questionIds = array_map('intval', array_column(
            DB::fetchAll('SELECT id FROM nv_course_questions WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds),
            'id'
        ));

        if ($questionIds !== []) {
            DB::execute('DELETE FROM nv_course_answers WHERE question_id IN (' . p21bIn($questionIds) . ')', $questionIds);
        }

        DB::execute('DELETE FROM nv_course_questions WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_course_announcements WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_assignments WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_certificates WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_certificate_exceptions WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_course_reviews WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_purchase_requests WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_course_orders WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_course_category WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
    }

    if ($lessonIds !== []) {
        DB::execute('DELETE FROM nv_course_lesson_files WHERE lesson_id IN (' . p21bIn($lessonIds) . ')', $lessonIds);
        DB::execute('DELETE FROM nv_course_content_blocks WHERE lesson_id IN (' . p21bIn($lessonIds) . ')', $lessonIds);
        DB::execute('DELETE FROM nv_course_lessons WHERE id IN (' . p21bIn($lessonIds) . ')', $lessonIds);
    }

    if ($courseIds !== []) {
        DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . p21bIn($courseIds) . ')', $courseIds);
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . p21bIn($courseIds) . ')', $courseIds);
    }

    $categoryIds = array_map('intval', (array) ($state['category_ids'] ?? []));
    if ($categoryIds !== []) {
        DB::execute('DELETE FROM nv_course_category WHERE category_id IN (' . p21bIn($categoryIds) . ')', $categoryIds);
        DB::execute('DELETE FROM nv_course_categories WHERE id IN (' . p21bIn($categoryIds) . ')', $categoryIds);
    }

    if ($fileIds !== []) {
        DB::execute('DELETE FROM nv_media_library WHERE id IN (' . p21bIn($fileIds) . ')', $fileIds);
    }

    if ($userIds !== []) {
        DB::execute('DELETE FROM nv_instructor_ratings WHERE user_id IN (' . p21bIn($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_course_reviews WHERE user_id IN (' . p21bIn($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_purchase_requests WHERE user_id IN (' . p21bIn($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . p21bIn($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_course_enrollments WHERE user_id IN (' . p21bIn($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_lesson_progress WHERE user_id IN (' . p21bIn($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_lesson_watch WHERE user_id IN (' . p21bIn($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id IN (' . p21bIn($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_instructor_profiles WHERE user_id IN (' . p21bIn($userIds) . ')', $userIds);
        DB::execute('DELETE FROM nv_users WHERE id IN (' . p21bIn($userIds) . ')', $userIds);
    }

    foreach ($paths as $path) {
        $absolute = NV_BASE_PATH . '/storage/private/uploads/' . ltrim($path, '/');
        if (is_file($absolute)) {
            @unlink($absolute);
        }
    }

    if (is_dir($uploads)) {
        foreach ((array) ($state['upload_dirs'] ?? []) as $dir) {
            foreach ((array) $dir as $relative) {
                $absolute = $uploads . '/' . ltrim((string) $relative, '/');
                if (is_dir($absolute)) {
                    @rmdir($absolute);
                }
            }
        }
    }

    echo "cleaned\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// payments-off / payments-on
// ---------------------------------------------------------------------------
if ($action === 'payments-off' || $action === 'payments-on') {
    $state = p21bState($stateFile);

    if ($action === 'payments-off') {
        $active = array_map('intval', array_column(
            DB::fetchAll('SELECT id FROM nv_payment_methods WHERE is_active = 1'),
            'id'
        ));
        DB::execute('UPDATE nv_payment_methods SET is_active = 0 WHERE is_active = 1');
        $state['payments_were_active'] = $active;
        file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
        echo json_encode(['deactivated' => count($active)]);
        exit(0);
    }

    $restore = array_map('intval', (array) ($state['payments_were_active'] ?? []));
    if ($restore !== []) {
        DB::execute('UPDATE nv_payment_methods SET is_active = 1 WHERE id IN (' . p21bIn($restore) . ')', $restore);
    }
    $state['payments_were_active'] = [];
    file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
    echo json_encode(['reactivated' => count($restore)]);
    exit(0);
}

// ---------------------------------------------------------------------------
// progress — server-side watch rows for the resumed lesson
// ---------------------------------------------------------------------------
if ($action === 'progress') {
    $state = p21bState($stateFile);
    $userId   = (int) ($state['student_id'] ?? 0);
    $lessonId = (int) ($state['lesson_blocks'] ?? 0);

    if ($userId <= 0 || $lessonId <= 0) {
        echo json_encode(['error' => 'fixture state is missing']);
        exit(1);
    }

    echo json_encode([
        'progress' => DB::fetchAll(
            'SELECT lesson_id, position_seconds, media_key, completed_at
             FROM nv_lesson_progress WHERE user_id = ? AND lesson_id = ?',
            [$userId, $lessonId]
        ),
        'watch' => DB::fetchAll(
            'SELECT lesson_id, watched_seconds, duration_seconds, last_position, last_heartbeat_at
             FROM nv_lesson_watch WHERE user_id = ? AND lesson_id = ?',
            [$userId, $lessonId]
        ),
        'requests' => array_map('intval', array_column(
            DB::fetchAll('SELECT id FROM nv_purchase_requests WHERE user_id = ?', [$userId]),
            'id'
        )),
        'reviews' => DB::fetchAll('SELECT course_id, rating FROM nv_course_reviews WHERE user_id = ?', [$userId]),
        'ratings' => DB::fetchAll('SELECT instructor_id, rating FROM nv_instructor_ratings WHERE user_id = ?', [$userId]),
    ], JSON_PRETTY_PRINT);
    exit(0);
}

if ($action !== 'create') {
    fwrite(STDERR, "usage: php tests/phase21-browser-fixture.php create|cleanup|payments-off|payments-on|progress\n");
    exit(1);
}

$suffix   = p21bHex(4);
$prefix   = 'phase21.browser.' . $suffix;
$password = 'Phase21Browser12345!';
$hash     = password_hash($password, PASSWORD_DEFAULT);

function p21bUser(string $role, string $email, string $label, string $hash): int
{
    $roleId = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'بيئت', $label, $email, $hash, 'active']
    );

    return (int) DB::lastInsertId();
}

$adminId   = p21bUser('admin', $prefix . '.admin@novavix.test', 'مدير', $hash);
$studentId = p21bUser('student', $prefix . '.student@novavix.test', 'طالب', $hash);

$categoryId = 0;
DB::execute(
    'INSERT INTO nv_course_categories (slug, title_ar, title_en, description_ar, icon, sort_order, is_active, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)',
    ['p21b-cat-' . $suffix, 'تصميم واجهات', 'Interfaces', 'مسار متكامل من الصفر حتى النشر.', 'layers', 40, $adminId, $adminId]
);
$categoryId = (int) DB::lastInsertId();

$tokenWord = 'a-very-long-unbreakable-internal-resource-identifier-' . $suffix;
$tokenWord = str_repeat($tokenWord, 3);

/**
 * @return array{id: int, slug: string}
 */
function p21bCourse(int $adminId, int $categoryId, string $title, string $slug, string $description, string $price, int $sales): array
{
    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, slug, summary_ar, description_ar, level, duration, price, price_visible, sales_enabled,
             enrollment_open, is_free, status, instructor_id, created_by, updated_by, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, 1, ?, ?, ?, ?, ?, ?)',
        [
            $title, $slug, 'ملخص قصير يوضح ما سيتعلمه الطالب خلال هذا المسار.', $description,
            'beginner', '3 ساعات', $price, $sales, $sales === 0 ? 1 : 0, 'published',
            $adminId, $adminId, $adminId, 12,
        ]
    );
    $courseId = (int) DB::lastInsertId();
    DB::execute('INSERT INTO nv_course_category (course_id, category_id) VALUES (?, ?)', [$courseId, $categoryId]);

    return ['id' => $courseId, 'slug' => $slug];
}

$play = p21bCourse(
    $adminId,
    $categoryId,
    'دورة الدروس التفاعلية',
    'p21b-play-' . $suffix,
    "في هذه الدورة نتعلم خطوة بخطوة كيف تُبنى الدروس.\n\n" . $tokenWord . "\n\n"
        . 'نبدأ من الأساسيات ثم ننتقل إلى التطبيق العملي داخل المحرر، ونختم بنشر المشروع على استضافة حقيقية.'
        . ' النص طويل عمدًا حتى نختبر أن الوصف لا يخرج من الإطار ولا يُقص في الشاشات الصغيرة.',
    '0.00',
    0
);

$buy = p21bCourse(
    $adminId,
    $categoryId,
    'دورة الاشتراك المدفوع',
    'p21b-buy-' . $suffix,
    'دورة مدفوعة تُستخدم للتحقق من مسار طلب الشراء حين لا تتوفر وسائل دفع.',
    '1450.00',
    1
);

$done = p21bCourse(
    $adminId,
    $categoryId,
    'دورة مكتملة',
    'p21b-done-' . $suffix,
    'دورة أكملها الطالب حتى تظهر شهادة التخرج ونوافذ التقييم.',
    '0.00',
    0
);

$courseIds   = [$play['id'], $buy['id'], $done['id']];
$lessonIds   = [];
$blockIds    = [];
$fileIds     = [];
$uploadPaths = [];
$uploadDirs  = [];

function p21bSection(int $courseId, int $adminId, string $title): int
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, 1, ?, ?)',
        [$courseId, $title, 'Section', $adminId, $adminId]
    );

    return (int) DB::lastInsertId();
}

function p21bLesson(int $courseId, int $sectionId, int $adminId, string $title, string $content, string $type, int $sort): int
{
    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, title_en, description_ar, content, content_type,
             duration_seconds, is_free, is_visible, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 1, ?, ?, ?)',
        [$courseId, $sectionId, $title, 'Lesson', 'وصف مختصر للدرس.', $content, $type, 300, $sort, $adminId, $adminId]
    );

    return (int) DB::lastInsertId();
}

function p21bBlock(int $courseId, int $lessonId, int $adminId, string $type, int $sort, string $title, array $extra = []): int
{
    $columns = ['course_id', 'lesson_id', 'type', 'sort_order', 'is_visible', 'title_ar', 'created_by', 'updated_by'];
    $values  = [$courseId, $lessonId, $type, $sort, 1, $title, $adminId, $adminId];
    foreach ($extra as $column => $value) {
        $columns[] = $column;
        $values[]  = $value;
    }
    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    DB::execute('INSERT INTO nv_course_content_blocks (' . implode(', ', $columns) . ") VALUES ($placeholders)", $values);

    return (int) DB::lastInsertId();
}

function p21bFile(array $row): int
{
    DB::execute(
        'INSERT INTO nv_course_lesson_files
            (course_id, lesson_id, kind, original_name, path, thumb_path, mime, size_bytes, width, height,
             duration_seconds, state, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $row['course_id'], $row['lesson_id'], $row['kind'], $row['original_name'], $row['path'],
            $row['thumb_path'] ?? null, $row['mime'], $row['size_bytes'], $row['width'] ?? null,
            $row['height'] ?? null, $row['duration'] ?? null, 'ready', $row['created_by'],
        ]
    );

    return (int) DB::lastInsertId();
}

// ---------------------------------------------------------------------------
// Lesson 1 — blocks with two uploaded videos, an image and a text overflow
// ---------------------------------------------------------------------------
$sectionPlay = p21bSection($play['id'], $adminId, 'الوحدة الأولى');
$lessonBlocks = p21bLesson(
    $play['id'],
    $sectionPlay,
    $adminId,
    'درس بالبلاكات',
    '',
    'blocks',
    1
);
$lessonIds[] = $lessonBlocks;

$longToken = 'super-califragilistic-unbreakable-token-' . $suffix . str_repeat('-x', 40);

$textBlock = p21bBlock(
    $play['id'],
    $lessonBlocks,
    $adminId,
    'text',
    1,
    'مقدمة نصية',
    [
        'body_ar' => '<p>نص طويل جدًا بلا مسافات لاختبار تجاوز الإطار: ' . $longToken . '</p>'
            . '<p>' . str_repeat('كلمة عربية أخرى تتكرر داخل الفقرة نفسها لاختبار الالتفاف التلقائي. ', 12) . '</p>',
    ]
);
$blockIds[] = $textBlock;

$videoDirs = [];
$videos    = [];
foreach (['a', 'b'] as $slot) {
    $name = p21bHex(8);
    $relative = 'courses/' . $play['id'] . '/lessons/' . $lessonBlocks . '/videos/p21b-' . $slot . '-' . $name . '.webm';
    $absolute = $uploads . '/' . $relative;
    if (!p21bVideo($absolute, 5)) {
        fwrite(STDERR, "ffmpeg could not produce the fixture video at $relative\n");
        exit(2);
    }
    $fileId = p21bFile([
        'course_id' => $play['id'], 'lesson_id' => $lessonBlocks, 'kind' => 'video',
        'original_name' => 'p21b-' . $slot . '.webm', 'path' => $relative, 'mime' => 'video/webm',
        'size_bytes' => (int) filesize($absolute), 'duration' => 5, 'created_by' => $adminId,
    ]);
    $fileIds[]  = $fileId;
    $uploadPaths[] = $relative;
    $videos[$slot] = $fileId;
    $videoDirs[] = 'courses/' . $play['id'] . '/lessons/' . $lessonBlocks . '/videos';
}

$videoBlockA = p21bBlock($play['id'], $lessonBlocks, $adminId, 'video', 2, 'الفيديو الأول', ['file_id' => $videos['a']]);
$blockIds[] = $videoBlockA;

$imageName = p21bHex(8);
$imageRelative = 'courses/' . $play['id'] . '/lessons/' . $lessonBlocks . '/images/p21b-' . $imageName . '.webp';
$thumbRelative = 'courses/' . $play['id'] . '/lessons/' . $lessonBlocks . '/thumbs/p21b-' . $imageName . '.webp';
p21bImage($uploads . '/' . $imageRelative, 1200, 800, [37, 99, 235], [6, 182, 212]);
p21bImage($uploads . '/' . $thumbRelative, 400, 267, [37, 99, 235], [6, 182, 212]);
$imageFileId = p21bFile([
    'course_id' => $play['id'], 'lesson_id' => $lessonBlocks, 'kind' => 'image',
    'original_name' => 'p21b-image.webp', 'path' => $imageRelative, 'thumb_path' => $thumbRelative,
    'mime' => 'image/webp', 'size_bytes' => (int) filesize($uploads . '/' . $imageRelative),
    'width' => 1200, 'height' => 800, 'created_by' => $adminId,
]);
$fileIds[]     = $imageFileId;
$uploadPaths[] = $imageRelative;
$uploadPaths[] = $thumbRelative;

$imageBlock = p21bBlock($play['id'], $lessonBlocks, $adminId, 'image', 3, 'صورة داخل البلوك', ['file_id' => $imageFileId]);
$blockIds[] = $imageBlock;
DB::execute(
    'INSERT INTO nv_course_block_images (block_id, file_id, caption_ar, sort_order) VALUES (?, ?, ?, 1)',
    [$imageBlock, $imageFileId, 'صورة توضيحية مرفوعة داخل البلوك']
);

$videoBlockB = p21bBlock($play['id'], $lessonBlocks, $adminId, 'video', 4, 'الفيديو الثاني', ['file_id' => $videos['b']]);
$blockIds[] = $videoBlockB;

// ---------------------------------------------------------------------------
// Lesson 2 — legacy lesson (content + lesson files, no blocks)
// ---------------------------------------------------------------------------
$lessonLegacy = p21bLesson(
    $play['id'],
    $sectionPlay,
    $adminId,
    'درس قديم بملفات',
    '<p>درس بأسلوب المحتوى القديم مع ملفات مرفقة لاختيار دمجها داخل البلاكات.</p>',
    'html',
    2
);
$lessonIds[] = $lessonLegacy;

$legacyVideoRelative = 'courses/' . $play['id'] . '/lessons/' . $lessonLegacy . '/videos/p21b-legacy-' . p21bHex(6) . '.webm';
if (!p21bVideo($uploads . '/' . $legacyVideoRelative, 4)) {
    fwrite(STDERR, "ffmpeg could not produce the legacy fixture video\n");
    exit(2);
}
$legacyFileId = p21bFile([
    'course_id' => $play['id'], 'lesson_id' => $lessonLegacy, 'kind' => 'video',
    'original_name' => 'p21b-legacy.webm', 'path' => $legacyVideoRelative, 'mime' => 'video/webm',
    'size_bytes' => (int) filesize($uploads . '/' . $legacyVideoRelative), 'duration' => 4, 'created_by' => $adminId,
]);
$fileIds[]     = $legacyFileId;
$uploadPaths[] = $legacyVideoRelative;
$videoDirs[]   = 'courses/' . $play['id'] . '/lessons/' . $lessonLegacy . '/videos';

// ---------------------------------------------------------------------------
// Enrolment, certificate and notifications
// ---------------------------------------------------------------------------
DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, source) VALUES (?, ?, ?, ?)',
    [$studentId, $play['id'], 'active', 'self']
);
DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, completed_at, last_activity_at)
     VALUES (?, ?, "completed", "self", NOW(), NOW())',
    [$studentId, $done['id']]
);

// Codes must match CertificateService::CODE_PATTERN (/^[a-f0-9]{48}$/).
$verificationCode = p21bHex(24);
DB::execute(
    'INSERT INTO nv_certificates (user_id, course_id, certificate_number, verification_code, status, issued_at)
     VALUES (?, ?, ?, ?, ?, NOW())',
    [$studentId, $done['id'], 'NV-P21B-' . strtoupper($suffix), $verificationCode, 'valid']
);
$certificateId = (int) DB::lastInsertId();

$noticeIds = [];
foreach ([
    ['completion', 'اكتمل الدرس', 'أتممت درس بالبلاكات، تابع الدرس التالي.', ''],
    ['grade', 'تم رصد درجة', 'حصلت على 9 من 10 في واجب الوحدة الأولى.', url('student/assignments')],
    ['system', 'تحديث جديد', 'أضفنا وسائل دفع جديدة داخل المنصة.', ''],
] as $notice) {
    DB::execute(
        'INSERT INTO nv_notifications (user_id, type, title_ar, title_en, body_ar, body_en, url, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
        [$studentId, $notice[0], $notice[1], $notice[0], $notice[2], $notice[2], $notice[3]]
    );
    $noticeIds[] = (int) DB::lastInsertId();
}

$state = [
    'base'             => rtrim((string) Config::get('app.url'), '/'),
    'prefix'           => $prefix,
    'password'         => $password,
    'emails'           => [
        'admin'   => $prefix . '.admin@novavix.test',
        'student' => $prefix . '.student@novavix.test',
    ],
    'student_id'       => $studentId,
    'admin_id'         => $adminId,
    'course_play'      => $play,
    'course_buy'       => $buy,
    'course_done'      => $done,
    'lesson_blocks'    => $lessonBlocks,
    'lesson_legacy'    => $lessonLegacy,
    'lesson_blocks_key_a' => 'block-' . $videoBlockA,
    'lesson_blocks_key_b' => 'block-' . $videoBlockB,
    'certificate'      => ['id' => $certificateId, 'code' => $verificationCode],
    'notifications'    => $noticeIds,
    'category'         => ['id' => $categoryId, 'slug' => 'p21b-cat-' . $suffix],
    'user_ids'         => [$adminId, $studentId],
    'course_ids'       => $courseIds,
    'lesson_ids'       => $lessonIds,
    'block_ids'        => $blockIds,
    'file_ids'         => $fileIds,
    'category_ids'     => [$categoryId],
    'upload_paths'     => $uploadPaths,
    'upload_dirs'      => [$videoDirs],
    'payments_were_active' => [],
];
file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));

echo json_encode([
    'base'             => $state['base'],
    'password'         => $password,
    'emails'           => $state['emails'],
    'course_play'      => $play,
    'course_buy'       => $buy,
    'course_done'      => $done,
    'lesson_blocks'    => $lessonBlocks,
    'lesson_legacy'    => $lessonLegacy,
    'media_keys'       => ['a' => $state['lesson_blocks_key_a'], 'b' => $state['lesson_blocks_key_b']],
    'certificate'      => $state['certificate'],
    'notifications'    => $noticeIds,
    'category'         => $state['category'],
], JSON_PRETTY_PRINT);
