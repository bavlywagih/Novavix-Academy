<?php

declare(strict_types=1);

/**
 * Phase 10.1 — visual-review fixtures (test database only).
 *
 * Usage: php tests/support/seed-visual-fixtures.php
 *
 * Creates a published free course, a published paid course with rich-text,
 * YouTube, uploaded-video, single-image and gallery blocks, an enrolled
 * student with progress and a certificate, and one submitted manual order
 * with a receipt. Everything is prefixed `visual.` so it can be removed.
 *
 * Never runs unless the connection is an isolated *_test database.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/../bootstrap.php';

use App\Core\Database as DB;

if (!str_ends_with((string) DB::databaseName(), '_test')) {
    fwrite(STDERR, "Refusing to seed a non-test database.\n");
    exit(1);
}

$root = NV_BASE_PATH . '/storage/private/uploads';

function vfHex(): string
{
    return bin2hex(random_bytes(16));
}

function vfEnsure(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('cannot create ' . $dir);
    }
}

function vfImage(string $absolute, int $width, int $height, array $from, array $to): void
{
    vfEnsure(dirname($absolute));

    $image = imagecreatetruecolor($width, $height);

    for ($x = 0; $x < $width; $x++) {
        $ratio = $x / max(1, $width - 1);
        $color = imagecolorallocate(
            $image,
            (int) round($from[0] + ($to[0] - $from[0]) * $ratio),
            (int) round($from[1] + ($to[1] - $from[1]) * $ratio),
            (int) round($from[2] + ($to[2] - $from[2]) * $ratio)
        );
        imagefilledrectangle($image, $x, 0, $x + 1, $height, $color);
    }

    $accent = imagecolorallocate($image, 255, 255, 255);
    imagefilledellipse($image, (int) ($width * 0.78), (int) ($height * 0.3), (int) ($width * 0.3), (int) ($height * 0.5), imagecolorallocatealpha($image, 255, 255, 255, 90));
    imagefilledrectangle($image, (int) ($width * 0.1), (int) ($height * 0.62), (int) ($width * 0.55), (int) ($height * 0.63), $accent);

    if (!imagewebp($image, $absolute, 85)) {
        throw new RuntimeException('webp encode failed for ' . $absolute);
    }

    imagedestroy($image);
}

function vfThumb(string $absolute, int $width, int $height, array $from, array $to): void
{
    vfEnsure(dirname($absolute));
    $image = imagecreatetruecolor($width, $height);

    for ($x = 0; $x < $width; $x++) {
        $ratio = $x / max(1, $width - 1);
        $color = imagecolorallocate(
            $image,
            (int) round($from[0] + ($to[0] - $from[0]) * $ratio),
            (int) round($from[1] + ($to[1] - $from[1]) * $ratio),
            (int) round($from[2] + ($to[2] - $from[2]) * $ratio)
        );
        imagefilledrectangle($image, $x, 0, $x + 1, $height, $color);
    }

    imagewebp($image, $absolute, 82);
    imagedestroy($image);
}

// ---------------------------------------------------------------------------
// Remove previous fixtures (test DB only; cascade removes child rows).
// ---------------------------------------------------------------------------
$oldFiles = [];

foreach (DB::fetchAll("SELECT image_path AS p FROM nv_courses WHERE slug LIKE 'visual-%'") as $row) {
    $oldFiles[] = (string) $row['p'];
}

foreach (DB::fetchAll(
    "SELECT f.path, f.thumb_path
       FROM nv_course_lesson_files f
       INNER JOIN nv_courses c ON c.id = f.course_id
      WHERE c.slug LIKE 'visual-%'"
) as $row) {
    $oldFiles[] = (string) $row['path'];
    $oldFiles[] = (string) $row['thumb_path'];
}

foreach (DB::fetchAll("SELECT file_path FROM nv_payment_proofs") as $row) {
    $oldFiles[] = (string) $row['file_path'];
}

DB::execute("DELETE FROM nv_course_orders WHERE order_number LIKE 'NV-VIS-%'");
DB::execute("DELETE FROM nv_payment_methods WHERE slug = 'visual-manual'");
DB::execute("DELETE FROM nv_courses WHERE slug LIKE 'visual-%'");
DB::execute("DELETE FROM nv_users WHERE email LIKE 'visual.%@novavix.test'");

foreach (array_unique($oldFiles) as $relative) {
    $relative = trim($relative);

    if ($relative !== '' && !str_contains($relative, '..')) {
        @unlink($root . '/' . $relative);
    }
}

// ---------------------------------------------------------------------------
// Accounts
// ---------------------------------------------------------------------------
$adminRole = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'super_admin'");
$studentRole = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
$password = password_hash('VisualPass123!', PASSWORD_DEFAULT);

DB::execute(
    'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
     VALUES (?, ?, ?, ?, ?, ?)',
    [$adminRole, 'Visual', 'Admin', 'visual.admin@novavix.test', $password, 'active']
);
$adminId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
     VALUES (?, ?, ?, ?, ?, ?)',
    [$studentRole, 'سلمى', 'إبراهيم', 'visual.student@novavix.test', $password, 'active']
);
$studentId = (int) DB::lastInsertId();

// ---------------------------------------------------------------------------
// Courses
// ---------------------------------------------------------------------------
$now = date('Y-m-d H:i:s');

DB::execute(
    "INSERT INTO nv_courses
        (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
         level, duration, price, discount_price, discount_starts_at, discount_ends_at,
         is_free, status, instructor_id, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'published', ?, ?, ?)",
    [
        'أساسيات تطوير الويب',
        'Web Development Foundations',
        'visual-web-foundations',
        'ابدأ رحلتك في بناء مواقع الويب من الصفر.',
        'Start building for the web from scratch.',
        'كورس عملي يغطي HTML وCSS وجافاسكريبت مع مشاريع حقيقية.',
        'A hands-on course covering HTML, CSS and JavaScript with real projects.',
        'beginner',
        '8 ساعات',
        800.00,
        600.00,
        date('Y-m-d H:i:s', time() - 86400 * 5),
        date('Y-m-d H:i:s', time() + 86400 * 20),
        0,
        $adminId,
        $adminId,
        $adminId,
    ]
);
$courseId = (int) DB::lastInsertId();

DB::execute(
    "INSERT INTO nv_courses
        (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
         level, duration, price, is_free, status, instructor_id, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'published', ?, ?, ?)",
    [
        'تصميم واجهات المستخدم',
        'UI Design Masterclass',
        'visual-ui-design',
        'تعلم مبادئ التصميم البصري وتجربة المستخدم.',
        'Learn visual design and user-experience principles.',
        'من الفكرة إلى النموذج التفاعلي: ألوان، خطوط، تخطيط، ونماذج.',
        'From idea to interactive prototype: color, type, layout and prototypes.',
        'intermediate',
        '6 ساعات',
        1200.00,
        0,
        $adminId,
        $adminId,
        $adminId,
    ]
);
$course2Id = (int) DB::lastInsertId();

// Cover image for course 1 (course 2 stays on the placeholder path).
$coverName = vfHex();
$coverPath = 'courses/covers/' . $coverName . '.webp';
vfImage($root . '/' . $coverPath, 1200, 675, [14, 116, 144], [16, 185, 129]);
DB::execute('UPDATE nv_courses SET image_path = ? WHERE id = ?', [$coverPath, $courseId]);

// ---------------------------------------------------------------------------
// Sections and lessons
// ---------------------------------------------------------------------------
DB::execute(
    'INSERT INTO nv_course_sections (course_id, title_ar, title_en, summary_ar, summary_en, sort_order, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
    [$courseId, 'البداية', 'Getting started', 'تجهيز بيئة العمل وأول صفحة.', 'Set up your tools and first page.', $adminId, $adminId]
);
$sectionId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_sections (course_id, title_ar, title_en, summary_ar, summary_en, sort_order, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, 2, ?, ?)',
    [$courseId, 'المشروع العملي', 'Hands-on project', 'ابنِ صفحة هبوط كاملة خطوة بخطوة.', 'Build a complete landing page step by step.', $adminId, $adminId]
);
$section2Id = (int) DB::lastInsertId();

$legacy = '<p>مرحبًا بك في الكورس. في هذا الدرس نجهّز أدوات العمل ونتعرف على بنية الصفحة.</p>'
    . '<ul><li>محرر أكواد حديث</li><li>متصفح مع أدوات المطور</li><li>مجلد مشروع منظم</li></ul>';

DB::execute(
    'INSERT INTO nv_course_lessons
        (course_id, section_id, title_ar, title_en, description_ar, description_en, content, content_type,
         duration_seconds, sort_order, is_free, is_visible, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, 1, ?, ?)',
    [
        $courseId,
        $sectionId,
        'مقدمة والبيئة',
        'Introduction and setup',
        'نظرة عامة على الكورس وتجهيز الأدوات.',
        'Course overview and tooling setup.',
        $legacy,
        'text',
        420,
        $adminId,
        $adminId,
    ]
);
$lesson1Id = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_lessons
        (course_id, section_id, title_ar, title_en, description_ar, description_en, content, content_type,
         duration_seconds, sort_order, is_free, is_visible, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, 1, ?, ?)',
    [
        $courseId,
        $section2Id,
        'بناء الصفحة الأولى',
        'Build your first page',
        'نكتب أول صفحة HTML ونربطها بالتنسيقات.',
        'Write your first HTML page and connect styles.',
        '<p>في هذا الدرس نبني أول صفحة كاملة.</p>',
        'text',
        630,
        $adminId,
        $adminId,
    ]
);
$lesson2Id = (int) DB::lastInsertId();

// ---------------------------------------------------------------------------
// Lesson media files
// ---------------------------------------------------------------------------
function vfLessonImage(string $root, int $courseId, int $lessonId, array $from, array $to): array
{
    $name = vfHex();
    $path = 'courses/' . $courseId . '/lessons/' . $lessonId . '/images/' . $name . '.webp';
    $thumb = 'courses/' . $courseId . '/lessons/' . $lessonId . '/thumbs/' . $name . '.webp';
    vfImage($root . '/' . $path, 1200, 800, $from, $to);
    vfThumb($root . '/' . $thumb, 400, 267, $from, $to);

    DB::execute(
        "INSERT INTO nv_course_lesson_files
            (course_id, lesson_id, kind, original_name, path, thumb_path, mime, size_bytes, width, height, state)
         VALUES (?, ?, 'image', ?, ?, ?, 'image/webp', ?, 400, 267, 'ready')",
        [$courseId, $lessonId, 'visual-' . $name . '.webp', $path, $thumb, filesize($root . '/' . $path)]
    );

    return ['id' => (int) DB::lastInsertId(), 'path' => $path, 'thumb' => $thumb];
}

$image1 = vfLessonImage($root, $courseId, $lesson1Id, [37, 99, 235], [6, 182, 212]);
$image2 = vfLessonImage($root, $courseId, $lesson1Id, [217, 70, 239], [244, 63, 94]);

// Short WebM clip for the uploaded-video block.
$videoName = vfHex();
$videoPath = 'courses/' . $courseId . '/lessons/' . $lesson2Id . '/videos/' . $videoName . '.webm';
vfEnsure(dirname($root . '/' . $videoPath));
$ffmpeg = trim((string) shell_exec('where ffmpeg 2>NUL'));
$ffmpeg = $ffmpeg === '' ? 'ffmpeg' : strtok($ffmpeg, "\r\n");
$command = escapeshellarg($ffmpeg)
    . ' -y -f lavfi -i "testsrc2=size=960x540:rate=25:duration=6"'
    . ' -f lavfi -i "sine=frequency=440:duration=6"'
    . ' -c:v libvpx-vp9 -b:v 0 -crf 40 -deadline realtime -cpu-used 8'
    . ' -c:a libopus -b:a 64k '
    . escapeshellarg($root . '/' . $videoPath) . ' 2>&1';
exec($command, $output, $code);

if ($code !== 0 || !is_file($root . '/' . $videoPath)) {
    fwrite(STDERR, "ffmpeg failed; video block will be skipped.\n");
    $videoPath = '';
} else {
    DB::execute(
        "INSERT INTO nv_course_lesson_files
            (course_id, lesson_id, kind, original_name, path, thumb_path, mime, size_bytes, duration_seconds, state)
         VALUES (?, ?, 'video', 'visual-demo.webm', ?, NULL, 'video/webm', ?, 6, 'ready')",
        [$courseId, $lesson2Id, $videoPath, filesize($root . '/' . $videoPath)]
    );
    $videoFileId = (int) DB::lastInsertId();
}

// ---------------------------------------------------------------------------
// Content blocks
// ---------------------------------------------------------------------------
function vfBlock(int $courseId, int $lessonId, string $type, int $sort, string $titleAr, string $titleEn, array $extra): int
{
    $columns = ['course_id', 'lesson_id', 'type', 'sort_order', 'is_visible', 'title_ar', 'title_en'];
    $values = [$courseId, $lessonId, $type, $sort, 1, $titleAr, $titleEn];

    foreach ($extra as $column => $value) {
        $columns[] = $column;
        $values[] = $value;
    }

    DB::execute(
        'INSERT INTO nv_course_content_blocks (' . implode(', ', $columns) . ')
         VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')',
        $values
    );

    return (int) DB::lastInsertId();
}

$textAr = '<h2>ماذا ستتعلم؟</h2>'
    . '<p>في نهاية هذا الدرس ستكون قادرًا على بناء صفحة كاملة، مع <strong>عناوين واضحة</strong> و<em>تنسيقات منظمة</em>.</p>'
    . '<ul><li>تجهيز محرر الأكواد</li><li>فهم بنية HTML</li><li>إضافة التنسيقات الأساسية</li></ul>'
    . '<blockquote>نصيحة: اكتب الكود بيدك بدل نسخه، ستفهمه أسرع.</blockquote>'
    . '<p>للمزيد راجع <a href="https://developer.mozilla.org/" target="_blank">توثيق MDN</a>.</p>'
    . '<p><img src="/media/lesson/' . $image1['id'] . '" alt="لقطة من المشروع"></p>';

$textEn = '<h2>What you will build</h2>'
    . '<p>By the end of this lesson you will have a complete page with <strong>clear headings</strong> and <em>tidy styles</em>.</p>'
    . '<ol><li>Set up the editor</li><li>Understand the HTML structure</li><li>Add the first styles</li></ol>'
    . '<table><thead><tr><th>Tool</th><th>Purpose</th></tr></thead><tbody>'
    . '<tr><td>VS Code</td><td>Editing</td></tr><tr><td>Chrome</td><td>Preview and debugging</td></tr></tbody></table>'
    . '<pre><code>&lt;h1&gt;Hello&lt;/h1&gt;</code></pre>';

vfBlock($courseId, $lesson1Id, 'text', 1, 'ماذا ستتعلم', 'What you will build', [
    'body_ar' => $textAr,
    'body_en' => $textEn,
]);

vfBlock($courseId, $lesson1Id, 'youtube', 2, 'فيديو الشرح', 'Explainer video', [
    'youtube_id' => 'M7lc1UVf-VE',
]);

$imageBlockId = vfBlock($courseId, $lesson1Id, 'image', 3, 'لقطة من المشروع', 'Project screenshot', [
    'file_id' => $image1['id'],
]);

DB::execute(
    'INSERT INTO nv_course_block_images (block_id, file_id, caption_ar, caption_en, sort_order)
     VALUES (?, ?, ?, ?, 1)',
    [$imageBlockId, $image1['id'], '', '']
);

$galleryId = vfBlock($courseId, $lesson1Id, 'gallery', 4, 'معرض الأعمال', 'Project gallery', []);

foreach ([$image1, $image2] as $index => $image) {
    DB::execute(
        'INSERT INTO nv_course_block_images (block_id, file_id, caption_ar, caption_en, sort_order)
         VALUES (?, ?, ?, ?, ?)',
        [
            $galleryId,
            $image['id'],
            $index === 0 ? 'الصفحة الرئيسية' : 'قسم المشاريع',
            $index === 0 ? 'Home page' : 'Projects section',
            $index + 1,
        ]
    );
}

vfBlock($courseId, $lesson2Id, 'text', 1, 'خطوات الدرس', 'Lesson steps', [
    'body_ar' => '<p>نبدأ بكتابة البنية ثم نضيف التنسيقات ثم نختبر على الهاتف.</p>',
    'body_en' => '<p>We start with structure, add styles, then test on mobile.</p>',
]);

if ($videoPath !== '') {
    vfBlock($courseId, $lesson2Id, 'video', 2, 'شرح بالفيديو', 'Video walkthrough', [
        'file_id' => $videoFileId,
    ]);
}

// ---------------------------------------------------------------------------
// Enrollment, progress, certificate
// ---------------------------------------------------------------------------
DB::execute(
    "INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_lesson_id, last_activity_at)
     VALUES (?, ?, 'active', 'order', ?, ?)",
    [$studentId, $courseId, $lesson2Id, $now]
);

DB::execute(
    'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
     VALUES (?, ?, ?, 420, ?)',
    [$studentId, $courseId, $lesson1Id, $now]
);

DB::execute(
    'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
     VALUES (?, ?, ?, 42, NULL)',
    [$studentId, $courseId, $lesson2Id]
);

DB::execute(
    "INSERT INTO nv_certificates (user_id, course_id, certificate_number, verification_code, status, issued_at)
     VALUES (?, ?, ?, ?, 'valid', ?)",
    [
        $studentId,
        $courseId,
        'NV-VIS-CERT-0001',
        strtoupper(bin2hex(random_bytes(12))),
        date('Y-m-d H:i:s', time() - 86400 * 2),
    ]
);

// ---------------------------------------------------------------------------
// Manual payment method and one submitted order
// ---------------------------------------------------------------------------
DB::execute(
    "INSERT INTO nv_payment_methods
        (slug, name_ar, name_en, instructions_ar, instructions_en, details_ar, details_en, provider, is_active, sort_order, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, 'manual', 1, 1, ?, ?)",
    [
        'visual-manual',
        'تحويل بنكي',
        'Bank transfer',
        'حوّل المبلغ ثم ارفع صورة الإيصال.',
        'Transfer the amount then upload the receipt.',
        'بنك مصر - حساب 1234567890',
        'Banque Misr - account 1234567890',
        $adminId,
        $adminId,
    ]
);
$methodId = (int) DB::lastInsertId();

DB::execute(
    "INSERT INTO nv_course_orders
        (order_number, user_id, course_id, payment_method_id, price, amount, currency, status, paid_at, reviewed_at, reviewed_by)
     VALUES (?, ?, ?, ?, 1200.00, 1200.00, 'EGP', 'payment_submitted', NULL, NULL, NULL)",
    ['NV-VIS-0001', $studentId, $course2Id, $methodId]
);
$orderId = (int) DB::lastInsertId();

DB::execute(
    "INSERT INTO nv_order_payments
        (order_id, payment_method_id, provider, method_name_ar, method_name_en, instructions_ar, instructions_en,
         details_ar, details_en, amount, currency, status, submitted_at)
     VALUES (?, ?, 'manual', ?, ?, ?, ?, ?, ?, 1200.00, 'EGP', 'submitted', ?)",
    [
        $orderId,
        $methodId,
        'تحويل بنكي',
        'Bank transfer',
        'حوّل المبلغ ثم ارفع صورة الإيصال.',
        'Transfer the amount then upload the receipt.',
        'بنك مصر - حساب 1234567890',
        'Banque Misr - account 1234567890',
        $now,
    ]
);
$paymentId = (int) DB::lastInsertId();

$proofRelative = 'orders/' . $orderId . '/proofs/' . vfHex() . '.webp';
vfImage($root . '/' . $proofRelative, 800, 1000, [30, 41, 59], [71, 85, 105]);
DB::execute(
    "INSERT INTO nv_payment_proofs
        (order_id, payment_id, file_path, original_name, mime, size_bytes, uploaded_by, review_status, created_at)
     VALUES (?, ?, ?, 'receipt.webp', 'image/webp', ?, ?, 'pending', ?)",
    [$orderId, $paymentId, $proofRelative, filesize($root . '/' . $proofRelative), $studentId, $now]
);

DB::execute(
    "INSERT INTO nv_order_events (order_id, actor_user_id, event, from_status, to_status, note, created_at)
     VALUES (?, ?, 'created', NULL, 'pending_payment', '', ?)",
    [$orderId, $studentId, $now]
);
DB::execute(
    "INSERT INTO nv_order_events (order_id, actor_user_id, event, from_status, to_status, note, created_at)
     VALUES (?, ?, 'proof_submitted', 'pending_payment', 'payment_submitted', '', ?)",
    [$orderId, $studentId, $now]
);

echo "Seeded visual fixtures on " . DB::databaseName() . PHP_EOL;
echo 'course1=' . $courseId . ' course2=' . $course2Id . PHP_EOL;
echo 'lesson1=' . $lesson1Id . ' lesson2=' . $lesson2Id . PHP_EOL;
echo 'student=' . $studentId . ' admin=' . $adminId . ' order=' . $orderId . PHP_EOL;
echo 'student_email=visual.student@novavix.test' . PHP_EOL;
echo 'admin_email=visual.admin@novavix.test' . PHP_EOL;
