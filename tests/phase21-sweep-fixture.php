<?php

declare(strict_types=1);

/**
 * Phase 21 SP4 — disposable content for the site-wide responsive sweep.
 *
 *   php tests/phase21-sweep-fixture.php create
 *   php tests/phase21-sweep-fixture.php inspect
 *   php tests/phase21-sweep-fixture.php cleanup
 *
 * Test database only. Everything is prefixed with p21sw- / phase21.sweep. and is
 * removed by cleanup. Unlike the player fixture this one creates no media, so it
 * stays fast; it exists so every screen has at least one real row to lay out.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$action    = $argv[1] ?? '';
$stateFile = __DIR__ . '/storage/phase21-sweep-fixture.json';
$password  = 'Phase21Sweep12345!';

function p21sOut(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
}

function p21sState(string $file): array
{
    return is_file($file) ? (array) (json_decode((string) file_get_contents($file), true) ?: []) : [];
}

function p21sHex(int $bytes = 4): string
{
    return bin2hex(random_bytes($bytes));
}

function p21sIn(array $ids): string
{
    return implode(',', array_fill(0, max(count($ids), 1), '?'));
}

function p21sDelete(string $table, string $column, array $ids): void
{
    if ($ids === []) {
        return;
    }

    try {
        DB::execute('DELETE FROM ' . $table . ' WHERE ' . $column . ' IN (' . p21sIn($ids) . ')', $ids);
    } catch (Throwable $exception) {
        // Best-effort cleanup.
    }
}

if ($action === 'cleanup') {
    $state = p21sState($stateFile);
    @unlink($stateFile);

    $userIds    = array_map('intval', (array) ($state['user_ids'] ?? []));
    $courseIds  = array_map('intval', (array) ($state['course_ids'] ?? []));
    $lessonIds  = array_map('intval', (array) ($state['lesson_ids'] ?? []));
    $blockIds   = array_map('intval', (array) ($state['block_ids'] ?? []));
    $sectionIds = array_map('intval', (array) ($state['section_ids'] ?? []));
    $pathIds    = array_map('intval', (array) ($state['path_ids'] ?? []));
    $assignIds  = array_map('intval', (array) ($state['assignment_ids'] ?? []));
    $couponIds  = array_map('intval', (array) ($state['coupon_ids'] ?? []));
    $orderIds   = array_map('intval', (array) ($state['order_ids'] ?? []));
    $certIds    = array_map('intval', (array) ($state['certificate_ids'] ?? []));
    $requestIds = array_map('intval', (array) ($state['request_ids'] ?? []));
    $categoryIds = array_map('intval', (array) ($state['category_ids'] ?? []));

    p21sDelete('nv_course_content_blocks', 'id', $blockIds);
    p21sDelete('nv_course_lessons', 'id', $lessonIds);
    p21sDelete('nv_course_sections', 'id', $sectionIds);
    p21sDelete('nv_course_questions', 'course_id', $courseIds);
    p21sDelete('nv_assignments', 'id', $assignIds);
    p21sDelete('nv_course_reviews', 'course_id', $courseIds);
    p21sDelete('nv_instructor_ratings', 'instructor_id', $userIds);
    p21sDelete('nv_purchase_requests', 'id', $requestIds);
    p21sDelete('nv_course_orders', 'id', $orderIds);
    p21sDelete('nv_certificates', 'id', $certIds);
    p21sDelete('nv_certificate_exceptions', 'course_id', $courseIds);
    p21sDelete('nv_course_enrollments', 'course_id', $courseIds);
    p21sDelete('nv_learning_path_courses', 'path_id', $pathIds);
    p21sDelete('nv_learning_paths', 'id', $pathIds);
    p21sDelete('nv_coupons', 'id', $couponIds);
    p21sDelete('nv_course_category', 'course_id', $courseIds);
    p21sDelete('nv_courses', 'id', $courseIds);
    p21sDelete('nv_course_categories', 'id', $categoryIds);

    if ($userIds !== []) {
        p21sDelete('nv_notifications', 'user_id', $userIds);
        p21sDelete('nv_activity_log', 'actor_user_id', $userIds);
        p21sDelete('nv_rate_limits', 'identifier', array_map(static fn (int $id): string => 'u' . $id, $userIds));
        p21sDelete('nv_instructor_ratings', 'user_id', $userIds);
        p21sDelete('nv_course_reviews', 'user_id', $userIds);
        p21sDelete('nv_assignments', 'created_by', $userIds);
        p21sDelete('nv_learning_paths', 'created_by', $userIds);
        p21sDelete('nv_courses', 'instructor_id', $userIds);
        p21sDelete('nv_users', 'id', $userIds);
    }

    p21sOut([
        'cleaned'      => true,
        'courses'      => (int) DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE slug LIKE "p21sw-%"'),
        'users'        => (int) DB::scalar('SELECT COUNT(*) FROM nv_users WHERE email LIKE "phase21.sweep.%"'),
        'requests'     => (int) DB::scalar('SELECT COUNT(*) FROM nv_purchase_requests WHERE course_id NOT IN (SELECT id FROM nv_courses)'),
        'paths'        => (int) DB::scalar('SELECT COUNT(*) FROM nv_learning_paths WHERE slug LIKE "p21sw-%"'),
        'notifications' => (int) DB::scalar('SELECT COUNT(*) FROM nv_notifications WHERE title_ar LIKE "%p21sw%"'),
    ]);
    exit(0);
}

if ($action === 'inspect') {
    $state = p21sState($stateFile);
    if ($state === []) {
        p21sOut(['error' => 'no sweep fixture state']);
        exit(1);
    }

    p21sOut([
        'users'    => (int) DB::scalar('SELECT COUNT(*) FROM nv_users WHERE email LIKE "phase21.sweep.%"'),
        'courses'  => (int) DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE slug LIKE "p21sw-%"'),
        'emails'   => $state['emails'] ?? [],
        'ids'      => array_intersect_key($state, array_flip(['course_ids', 'lesson_ids', 'path_ids', 'order_ids', 'certificate_ids', 'request_ids'])),
    ]);
    exit(0);
}

if ($action !== 'create') {
    fwrite(STDERR, "usage: php tests/phase21-sweep-fixture.php create|inspect|cleanup\n");
    exit(1);
}

$suffix  = p21sHex(4);
$prefix  = 'phase21.sweep.' . $suffix;
$slugPad = 'p21sw-' . $suffix;

$roleIds = [];
foreach (['super_admin', 'admin', 'instructor', 'student'] as $role) {
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$role]);
    if ($id <= 0) {
        fwrite(STDERR, "missing role {$role}\n");
        exit(1);
    }
    $roleIds[$role] = $id;
}

function p21sUser(int $roleId, string $first, string $last, string $email, string $password, string $status = 'active'): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, phone, status)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash($password, PASSWORD_DEFAULT), '01099887766', $status]
    );

    return (int) DB::lastInsertId();
}

$superId     = p21sUser($roleIds['super_admin'], 'مشرف', 'عام', $prefix . '.super@novavix.test', $password);
$adminId     = p21sUser($roleIds['admin'], 'مدير', 'سحب', $prefix . '.admin@novavix.test', $password);
$instructorId = p21sUser($roleIds['instructor'], 'منى', 'فهمي', $prefix . '.inst@novavix.test', $password);
$studentId   = p21sUser($roleIds['student'], 'سارة', 'محمود', $prefix . '.student@novavix.test', $password);
$studentTwoId = p21sUser($roleIds['student'], 'يوسف', 'علي', $prefix . '.student2@novavix.test', $password);
$userIds     = [$superId, $adminId, $instructorId, $studentId, $studentTwoId];

// A category with a long Arabic label: these labels wrap the filter chips.
DB::execute(
    'INSERT INTO nv_course_categories (slug, title_ar, title_en, description_ar, icon, sort_order, is_active, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)',
    [$slugPad . '-cat', 'تصميم واجهات وتجربة مستخدم احترافية', 'Interfaces', 'وصف طويل عمدًا لاختبار التفاف النص داخل البطاقة.', 'layers', 55, $adminId, $adminId]
);
$categoryId = (int) DB::lastInsertId();
$longToken  = str_repeat('internal-resource-identifier-without-any-spaces-', 4);

/**
 * @return array{id: int, slug: string}
 */
function p21sCourse(int $instructorId, int $authorId, int $categoryId, string $title, string $slug, string $summary, string $description, string $price, int $free = 1): array
{
    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, slug, summary_ar, description_ar, level, duration, price, price_visible, sales_enabled,
             enrollment_open, is_free, status, instructor_id, created_by, updated_by, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1, 1, ?, ?, ?, ?, ?, 12)',
        [
            $title, $slug, $summary, $description, 'beginner', '6 ساعات', $price,
            $free, 'published', $instructorId, $authorId, $authorId,
        ]
    );
    $courseId = (int) DB::lastInsertId();
    DB::execute('INSERT INTO nv_course_category (course_id, category_id) VALUES (?, ?)', [$courseId, $categoryId]);

    return ['id' => $courseId, 'slug' => $slug];
}

$desc = "في هذه الدورة نتعلم خطوة بخطوة كيف تُبنى الدروس، ونبدأ من الأساسيات ثم ننتقل إلى التطبيق العملي "
    . 'داخل المحرر، ونختم بنشر المشروع على استضافة حقيقية. النص طويل عمدًا حتى نختبر أن الوصف لا يخرج من '
    . 'الإطار ولا يُقص في الشاشات الصغيرة، مع سطر طويل جدًا بلا مسافات: ' . $longToken;

$teach = p21sCourse($instructorId, $instructorId, $categoryId, 'دورة المسح الاستجابي', $slugPad . '-teach', 'ملخص يوضح ما سيتعلمه الطالب في هذا المسار.', $desc, '0.00');
$buy   = p21sCourse($instructorId, $adminId, $categoryId, 'دورة الاشتراك المدفوع', $slugPad . '-buy', 'كورس مدفوع لاختبار صفحة الخروج وطلب الشراء.', $desc, '1450.00', 0);
$done  = p21sCourse($instructorId, $adminId, $categoryId, 'دورة مكتملة بشهادة', $slugPad . '-done', 'كورس أكمله الطالب لتظهر الشهادة والتقييمات.', $desc, '0.00');

$courseIds  = [$teach['id'], $buy['id'], $done['id']];
$lessonIds  = [];
$blockIds   = [];
$sectionIds = [];

function p21sSection(int $courseId, int $authorId, string $title): int
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, 1, ?, ?)',
        [$courseId, $title, 'Section', $authorId, $authorId]
    );

    return (int) DB::lastInsertId();
}

function p21sLesson(int $courseId, int $sectionId, int $authorId, string $title, string $content, int $sort): int
{
    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, title_en, description_ar, content, content_type,
             duration_seconds, is_free, is_visible, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, 420, 1, 1, ?, ?, ?)',
        [$courseId, $sectionId, $title, 'Lesson', 'وصف مختصر للدرس.', $content, 'html', $sort, $authorId, $authorId]
    );

    return (int) DB::lastInsertId();
}

function p21sBlock(int $courseId, int $lessonId, int $authorId, string $type, int $sort, string $title, array $extra = []): int
{
    $columns = ['course_id', 'lesson_id', 'type', 'sort_order', 'is_visible', 'title_ar', 'created_by', 'updated_by'];
    $values  = [$courseId, $lessonId, $type, $sort, 1, $title, $authorId, $authorId];
    foreach ($extra as $column => $value) {
        $columns[] = $column;
        $values[]  = $value;
    }
    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    DB::execute('INSERT INTO nv_course_content_blocks (' . implode(', ', $columns) . ") VALUES ($placeholders)", $values);

    return (int) DB::lastInsertId();
}

$sectionTeach = p21sSection($teach['id'], $instructorId, 'الوحدة الأولى');
$sectionIds[] = $sectionTeach;

$lessonText = p21sLesson($teach['id'], $sectionTeach, $instructorId, 'درس بالنص الطويل', '<p>' . $desc . '</p>', 1);
$lessonIds[] = $lessonText;

$blockText = p21sBlock($teach['id'], $lessonText, $instructorId, 'text', 1, 'بلوك نص طويل', [
    'body_ar' => '<p>' . $desc . '</p><ul><li>عنصر قائمة قصير</li><li>' . $longToken . '</li></ul>',
]);
$blockIds[] = $blockText;
// A code sample with an unbreakable line: <pre> must scroll, never widen.
$blockCode  = p21sBlock($teach['id'], $lessonText, $instructorId, 'text', 2, 'بلوك كود', [
    'body_ar' => '<pre><code>&lt;div class="very-long-class-name-that-should-not-escape-its-container-' . $suffix . '"&gt;'
        . "&lt;/div&gt;\n&lt;span&gt;مرحبًا&lt;/span&gt;</code></pre>",
]);
$blockIds[] = $blockCode;

$lessonBlocks = p21sLesson($teach['id'], $sectionTeach, $instructorId, 'درس بالبلاكات', '<p>درس يعتمد على البلاكات فقط.</p>', 2);
$lessonIds[]  = $lessonBlocks;

$sectionDone = p21sSection($done['id'], $adminId, 'وحدة الشهادة');
$sectionIds[] = $sectionDone;
$lessonDone   = p21sLesson($done['id'], $sectionDone, $adminId, 'درس مكتمل', '<p>تم إنهاؤه.</p>', 1);
$lessonIds[]  = $lessonDone;

// ---------------------------------------------------------------------------
// Learning path, assignment, coupon
// ---------------------------------------------------------------------------
DB::execute(
    'INSERT INTO nv_learning_paths
        (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en, level,
         estimated_duration, category_id, status, sort_order, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)',
    [
        'مسار تطوير الويب الكامل', 'Web Path', $slugPad . '-path',
        'من الصفر إلى نشر أول مشروع حقيقي مع مشاريع تطبيقية.', 'From zero to a published project.',
        'وصف طويل عمدًا: ' . $desc, 'Long description.', 'beginner', '6 أسابيع', $categoryId, 'published', $adminId, $adminId,
    ]
);
$pathId = (int) DB::lastInsertId();
DB::execute('INSERT INTO nv_learning_path_courses (path_id, course_id, sort_order) VALUES (?, ?, 1)', [$pathId, $teach['id']]);

DB::execute(
    'INSERT INTO nv_assignments (course_id, title_ar, title_en, instructions_ar, instructions_en, max_score, due_at, is_published, created_by)
     VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 7 DAY), 1, ?)',
    [$teach['id'], 'واجب بناء صفحة هبوط', 'Landing page', 'سلّم رابطًا مباشرًا للمشروع. ' . $desc, 'Submit a live URL.', 20, $instructorId]
);
$assignmentId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_coupons
        (code, name_ar, name_en, description_ar, description_en, discount_type, discount_value, starts_at, ends_at,
         max_uses, max_uses_per_student, min_order_amount, scope, is_active, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, "percent", ?, DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 14 DAY), 50, 1, 100, "all", 1, ?, ?)',
    ['P21SW' . strtoupper($suffix), 'خصم المسح', 'Sweep coupon', 'خصم اختياري لاختبار جدول الكوبونات.', 'Test coupon.', 15, $adminId, $adminId]
);
$couponId = (int) DB::lastInsertId();

// ---------------------------------------------------------------------------
// Enrolments, order, certificates
// ---------------------------------------------------------------------------
DB::execute('INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at) VALUES (?, ?, "active", "self", NOW())', [$studentId, $teach['id']]);
DB::execute('INSERT INTO nv_course_enrollments (user_id, course_id, status, source, completed_at, last_activity_at) VALUES (?, ?, "completed", "self", NOW(), NOW())', [$studentId, $done['id']]);
DB::execute('INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at) VALUES (?, ?, "active", "self", NOW())', [$studentTwoId, $teach['id']]);

$method = DB::fetch('SELECT id FROM nv_payment_methods WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
DB::execute(
    'INSERT INTO nv_course_orders
        (order_number, user_id, course_id, payment_method_id, coupon_id, coupon_code, price, discount_price,
         coupon_discount, amount, currency, status, open_key, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, "EGP", "pending", ?, NOW())',
    [
        'NV-SW-' . strtoupper($suffix), $studentId, $buy['id'], (int) ($method['id'] ?? 0), $couponId,
        'P21SW' . strtoupper($suffix), '1450.00', '1232.50', '1232.50', $studentId . '-' . $buy['id'],
    ]
);
$orderIds = [(int) DB::lastInsertId()];

// Codes must match CertificateService::CODE_PATTERN (/^[a-f0-9]{48}$/).
$verifyCode   = p21sHex(24);
$revokedCode  = p21sHex(24);
DB::execute(
    'INSERT INTO nv_certificates (user_id, course_id, certificate_number, verification_code, status, issued_at)
     VALUES (?, ?, ?, ?, "valid", NOW())',
    [$studentId, $done['id'], 'NV-P21SW-' . strtoupper($suffix), $verifyCode]
);
$certificateId = (int) DB::lastInsertId();
DB::execute(
    'INSERT INTO nv_certificates (user_id, course_id, certificate_number, verification_code, status, issued_at, revoked_at, revoked_by, revocation_reason)
     VALUES (?, ?, ?, ?, "revoked", DATE_SUB(NOW(), INTERVAL 3 DAY), NOW(), ?, "طلب من الطالب بإلغاء الشهادة")',
    [$studentTwoId, $done['id'], 'NV-P21SW-R' . strtoupper($suffix), $revokedCode, $adminId]
);
$certificateIds = [$certificateId, (int) DB::lastInsertId()];

// ---------------------------------------------------------------------------
// Reviews, ratings, a lead and notifications
// ---------------------------------------------------------------------------
DB::execute(
    'INSERT INTO nv_course_reviews (course_id, user_id, rating, body, status) VALUES (?, ?, ?, ?, "approved")',
    [$teach['id'], $studentId, 5, 'شرح واضح أمثلة عملية، ' . $desc]
);
DB::execute(
    'INSERT INTO nv_instructor_ratings (instructor_id, user_id, rating, body, status) VALUES (?, ?, ?, ?, "published")',
    [$instructorId, $studentId, 4, 'التواصل ممتاز لكن الأمثلة تحتاج تحديثًا.']
);
DB::execute(
    'INSERT INTO nv_instructor_ratings (instructor_id, user_id, rating, body, status) VALUES (?, ?, ?, ?, "hidden")',
    [$instructorId, $studentTwoId, 1, 'تقييم مخفي لاختبار تبويب الإدارة.']
);

DB::execute(
    'INSERT INTO nv_purchase_requests (user_id, course_id, phone, note, status) VALUES (?, ?, ?, ?, "new")',
    [$studentTwoId, $buy['id'], '01012345678', 'أرغب في التسجيل، هل يوجد تقسيط؟ ' . $longToken]
);
$requestIds = [(int) DB::lastInsertId()];

$noticeIds = [];
foreach ([
    ['completion', 'اكتمل الدرس', 'أتممت درسًا جديدًا، تابع الدرس التالي.', ''],
    ['grade', 'تم رصد درجة', 'حصلت على 18 من 20 في واجب بناء صفحة هبوط.', url('student/assignments')],
    ['system', 'تحديث جديد على المنصة', 'أضفنا وسائل دفع جديدة وخصمًا بسيطًا داخل المنصة.', ''],
    ['purchase_request', 'طلب شراء جديد: دورة الاشتراك المدفوع', 'سارة أرسلت طلبًا. الهاتف: 01012345678', url('admin/purchase-requests') . '?status=new'],
    ['certificate', 'شهادتك جاهزة', 'يمكنك الآن عرض شهادة إتمام دورة مكتملة بشهادة.', url('student/certificates')],
] as $notice) {
    DB::execute(
        'INSERT INTO nv_notifications (user_id, type, title_ar, title_en, body_ar, body_en, url, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
        [$studentId, $notice[0], $notice[1], $notice[1], $notice[2], $notice[2], $notice[3]]
    );
    $noticeIds[] = (int) DB::lastInsertId();
}

DB::execute(
    'INSERT INTO nv_notifications (user_id, type, title_ar, title_en, body_ar, body_en, url, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
    [$adminId, 'purchase_request', 'طلب شراء جديد: دورة الاشتراك المدفوع', 'New purchase request',
        'سارة أرسلت طلبًا. الهاتف: 01012345678', 'A student sent an enquiry.',
        url('admin/purchase-requests') . '?status=new#purchase-' . $requestIds[0],]
);
$noticeIds[] = (int) DB::lastInsertId();

$state = [
    'prefix'           => $prefix,
    'password'         => $password,
    'emails'           => [
        'super'    => $prefix . '.super@novavix.test',
        'admin'    => $prefix . '.admin@novavix.test',
        'inst'     => $prefix . '.inst@novavix.test',
        'student'  => $prefix . '.student@novavix.test',
        'student2' => $prefix . '.student2@novavix.test',
    ],
    'ids'              => [
        'super' => $superId, 'admin' => $adminId, 'instructor' => $instructorId,
        'student' => $studentId, 'student2' => $studentTwoId,
    ],
    'course'           => ['teach' => $teach, 'buy' => $buy, 'done' => $done],
    'lessons'          => ['text' => $lessonText, 'blocks' => $lessonBlocks, 'done' => $lessonDone],
    'category'         => ['id' => $categoryId, 'slug' => $slugPad . '-cat'],
    'path'             => ['id' => $pathId, 'slug' => $slugPad . '-path'],
    'assignment_id'    => $assignmentId,
    'coupon_code'      => 'P21SW' . strtoupper($suffix),
    'certificate'      => ['id' => $certificateId, 'code' => $verifyCode],
    'certificate_revoked' => ['id' => $certificateIds[1], 'code' => $revokedCode],
    'request_id'       => $requestIds[0],
    'notifications'    => $noticeIds,
    'user_ids'         => $userIds,
    'course_ids'       => $courseIds,
    'lesson_ids'       => $lessonIds,
    'block_ids'        => $blockIds,
    'section_ids'      => $sectionIds,
    'path_ids'         => [$pathId],
    'assignment_ids'   => [$assignmentId],
    'coupon_ids'       => [$couponId],
    'order_ids'        => $orderIds,
    'certificate_ids'  => $certificateIds,
    'request_ids'      => $requestIds,
    'category_ids'     => [$categoryId],
];

file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));

p21sOut(['base' => rtrim((string) Config::get('app.url'), '/')] + $state);
