<?php

declare(strict_types=1);

/**
 * Phase 27 disposable browser fixture (isolated *_test database only).
 *
 *   C:\xampp\php\php.exe tests\phase27-e2e-fixture.php create
 *   C:\xampp\php\php.exe tests\phase27-e2e-fixture.php cleanup
 *
 * Seeds: admin, instructor, outsider instructor/student, main student, a
 * published free course with a manual-attendance lesson, a task-based
 * assignment (Code Lab + ZIP), a published learning path with stages and a
 * paid order for the invoice PNG test. Temporarily schedules the newyear2027
 * theme inside its window (restored on cleanup) so real pages show it.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;

$action = $argv[1] ?? '';
$stateFile = __DIR__ . '/storage/phase27-e2e-fixture.json';
$password = 'Phase27E2e12345!';

function p27fRole(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    if ($id <= 0) {
        throw new RuntimeException('missing role ' . $name);
    }
    return $id;
}

function p27fIn(array $ids): string
{
    return implode(',', array_fill(0, count($ids), '?'));
}

if ($action === 'cleanup') {
    $state = is_file($stateFile) ? (array) (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
    @unlink($stateFile);
    try {
        $userIds = array_map('intval', (array) ($state['user_ids'] ?? []));
        $courseIds = array_map('intval', (array) ($state['course_ids'] ?? []));
        $assignmentIds = array_map('intval', (array) ($state['assignment_ids'] ?? []));
        $pathIds = array_map('intval', (array) ($state['path_ids'] ?? []));

        // Sweep any earlier Phase 27 fixture rows too.
        foreach (DB::fetchAll('SELECT id FROM nv_users WHERE email LIKE ?', ['phase27.e2e.%']) as $row) {
            $userIds[] = (int) $row['id'];
        }
        foreach (DB::fetchAll('SELECT id FROM nv_courses WHERE slug LIKE ?', ['p27-e2e-%']) as $row) {
            $courseIds[] = (int) $row['id'];
        }
        foreach (DB::fetchAll('SELECT id FROM nv_assignments WHERE course_id IN (' . ($courseIds === [] ? '0' : p27fIn($courseIds)) . ')', $courseIds) as $row) {
            $assignmentIds[] = (int) $row['id'];
        }
        foreach (DB::fetchAll('SELECT id FROM nv_learning_paths WHERE slug LIKE ?', ['p27-e2e-%']) as $row) {
            $pathIds[] = (int) $row['id'];
        }
        $userIds = array_values(array_unique(array_filter($userIds)));
        $courseIds = array_values(array_unique(array_filter($courseIds)));
        $assignmentIds = array_values(array_unique(array_filter($assignmentIds)));
        $pathIds = array_values(array_unique(array_filter($pathIds)));

        foreach ($pathIds as $pathId) {
            DB::execute('DELETE sc FROM nv_learning_path_stage_courses sc INNER JOIN nv_learning_path_stages st ON st.id = sc.stage_id WHERE st.path_id = ?', [$pathId]);
            DB::execute('DELETE FROM nv_learning_path_stages WHERE path_id = ?', [$pathId]);
            DB::execute('DELETE FROM nv_learning_path_courses WHERE path_id = ?', [$pathId]);
            DB::execute('DELETE FROM nv_learning_paths WHERE id = ?', [$pathId]);
        }

        if ($assignmentIds !== []) {
            $ain = p27fIn($assignmentIds);
            $subIds = [];
            foreach (DB::fetchAll("SELECT id FROM nv_assignment_submissions WHERE assignment_id IN ($ain)", $assignmentIds) as $row) {
                $subIds[] = (int) $row['id'];
            }
            if ($subIds !== []) {
                $sin = p27fIn($subIds);
                DB::execute("DELETE FROM nv_assignment_feedback WHERE submission_id IN ($sin)", $subIds);
                DB::execute("DELETE FROM nv_assignment_grade_history WHERE submission_id IN ($sin)", $subIds);
                DB::execute("DELETE FROM nv_assignment_submission_tasks WHERE submission_id IN ($sin)", $subIds);
                DB::execute("DELETE FROM nv_assignment_files WHERE submission_id IN ($sin)", $subIds);
            }
            DB::execute("DELETE FROM nv_assignment_snapshots WHERE assignment_id IN ($ain)", $assignmentIds);
            DB::execute("DELETE FROM nv_assignment_submissions WHERE assignment_id IN ($ain)", $assignmentIds);
            DB::execute("DELETE FROM nv_assignment_resources WHERE assignment_id IN ($ain)", $assignmentIds);
            DB::execute("DELETE FROM nv_assignment_exemptions WHERE assignment_id IN ($ain)", $assignmentIds);
            DB::execute("DELETE FROM nv_assignment_tasks WHERE assignment_id IN ($ain)", $assignmentIds);
            DB::execute("DELETE FROM nv_lab_files WHERE project_id IN (SELECT id FROM nv_lab_projects WHERE assignment_id IN ($ain))", $assignmentIds);
            DB::execute("DELETE FROM nv_lab_projects WHERE assignment_id IN ($ain)", $assignmentIds);
            DB::execute("DELETE FROM nv_assignments WHERE id IN ($ain)", $assignmentIds);
        }

        if ($courseIds !== []) {
            $cin = p27fIn($courseIds);
            DB::execute("DELETE FROM nv_attendance_records WHERE course_id IN ($cin)", $courseIds);
            DB::execute("DELETE FROM nv_course_orders WHERE course_id IN ($cin)", $courseIds);
            DB::execute("DELETE FROM nv_learning_path_courses WHERE course_id IN ($cin)", $courseIds);
            DB::execute("DELETE FROM nv_course_enrollments WHERE course_id IN ($cin)", $courseIds);
            DB::execute("DELETE FROM nv_lesson_progress WHERE course_id IN ($cin)", $courseIds);
            DB::execute("DELETE FROM nv_lesson_watch WHERE course_id IN ($cin)", $courseIds);
            DB::execute("DELETE FROM nv_courses WHERE id IN ($cin)", $courseIds);
        }

        if ($userIds !== []) {
            $uin = p27fIn($userIds);
            DB::execute("DELETE FROM nv_lab_files WHERE project_id IN (SELECT id FROM nv_lab_projects WHERE user_id IN ($uin))", $userIds);
            DB::execute("DELETE FROM nv_lab_projects WHERE user_id IN ($uin)", $userIds);
            DB::execute("DELETE FROM nv_notifications WHERE user_id IN ($uin)", $userIds);
            DB::execute("DELETE FROM nv_activity_log WHERE actor_user_id IN ($uin) OR (target_type = 'user' AND target_id IN ($uin))", array_merge($userIds, $userIds));
            DB::execute("DELETE FROM nv_login_attempts WHERE email IN (SELECT email FROM nv_users WHERE id IN ($uin))", $userIds);
            DB::execute("DELETE FROM nv_course_orders WHERE user_id IN ($uin)", $userIds);
            DB::execute("DELETE FROM nv_course_enrollments WHERE user_id IN ($uin)", $userIds);
            DB::execute("DELETE FROM nv_attendance_records WHERE student_id IN ($uin)", $userIds);
            DB::execute("DELETE FROM nv_users WHERE id IN ($uin)", $userIds);
        }

        $orig = $state['theme_original'] ?? null;
        if (is_array($orig)) {
            DB::execute(
                'UPDATE nv_themes SET is_enabled = ?, starts_at = ?, ends_at = ? WHERE theme_key = ?',
                [$orig['is_enabled'], $orig['starts_at'], $orig['ends_at'], $orig['theme_key'] ?? 'newyear2027']
            );
        }
        echo "cleaned\n";
    } catch (Throwable $exception) {
        fwrite(STDERR, 'cleanup failed: ' . $exception->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

if ($action !== 'create') {
    fwrite(STDERR, "usage: create|cleanup\n");
    exit(1);
}

$suffix = bin2hex(random_bytes(4));
$base = 'phase27.e2e.' . $suffix . '.';
$emails = [
    'admin' => $base . 'admin@example.test',
    'instructor' => $base . 'instructor@example.test',
    'outsider_instructor' => $base . 'outsider.instructor@example.test',
    'outsider_student' => $base . 'outsider.student@example.test',
    'student' => $base . 'student@example.test',
];
$userIds = [];
$courseIds = [];
$assignmentIds = [];
$pathIds = [];

try {
    $hash = password_hash($password, PASSWORD_DEFAULT);
    foreach ([
        'admin' => ['admin', 'مشرف', 'المرحلة'],
        'instructor' => ['instructor', 'مدرب', 'المرحلة'],
        'outsider_instructor' => ['instructor', 'مدرب', 'آخر'],
        'outsider_student' => ['student', 'طالب', 'آخر'],
        'student' => ['student', 'طالب', 'المرحلة'],
    ] as $label => [$role, $first, $last]) {
        DB::execute(
            'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
             VALUES (?, ?, ?, ?, ?, "active")',
            [p27fRole($role), $first, $last, $emails[$label], $hash]
        );
        $userIds[$label] = (int) DB::lastInsertId();
    }
    $adminId = $userIds['admin'];
    $instructorId = $userIds['instructor'];
    $studentId = $userIds['student'];
    $outsiderId = $userIds['outsider_student'];

    $courseTitle = 'كورس المرحلة 27 ' . $suffix;
    $slug = 'p27-e2e-' . $suffix;
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by, is_featured)
         VALUES (?, ?, ?, ?, "beginner", "ساعتان", "0.00", 1, "published", ?, ?, ?, 1)',
        [$courseTitle, $slug, 'ملخص اختبار المرحلة 27', 'وصف كورس اختبار المرحلة 27', $instructorId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();
    $courseIds[] = $courseId;

    // Second published course so the learning path has two linked courses.
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, "beginner", "ساعة", "0.00", 1, "published", ?, ?, ?)',
        ['كورس المرحلة 27 الثاني ' . $suffix, 'p27-e2e-second-' . $suffix, 'ملخص ثانٍ', 'وصف ثانٍ', $instructorId, $adminId, $adminId]
    );
    $course2Id = (int) DB::lastInsertId();
    $courseIds[] = $course2Id;

    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
         VALUES (?, ?, 1, ?, ?)',
        [$courseId, 'القسم الأول', $adminId, $adminId]
    );
    $sectionId = (int) DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, description_ar, content_type,
                                        duration_seconds, sort_order, is_free, is_visible, attendance_mode,
                                        created_by, updated_by)
         VALUES (?, ?, ?, ?, "text", 600, 1, 1, 1, "manual", ?, ?)',
        [$courseId, $sectionId, 'درس الحضور اليدوي ' . $suffix, 'درس لتسجيل الحضور', $adminId, $adminId]
    );
    $lessonId = (int) DB::lastInsertId();

    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$studentId, $courseId]
    );

    // Assignment with two tasks.
    DB::execute(
        'INSERT INTO nv_assignments (course_id, lesson_id, title_ar, instructions_ar, description_ar,
                                     allowed_types, max_file_mb, max_attempts, allow_resubmission, late_policy,
                                     is_optional, allow_zip, allow_code_lab, allow_text, allow_files, allow_links,
                                     max_score, due_at, is_published, publish_at, created_by)
         VALUES (?, ?, ?, ?, ?, "zip,pdf", 4, 3, 1, "allow", 0, 1, 1, 1, 1, 0, 100.00,
                 DATE_ADD(NOW(), INTERVAL 7 DAY), 1, DATE_SUB(NOW(), INTERVAL 1 HOUR), ?)',
        [
            $courseId, $lessonId, 'واجب المرحلة 27 ' . $suffix,
            '<p>افتح <strong>Code Lab</strong> ونفّذ المهام ثم أرسل التسليم.</p>',
            'واجب تجريبي يحتوي مهمتين ورفع ZIP.',
            $instructorId,
        ]
    );
    $assignmentId = (int) DB::lastInsertId();
    $assignmentIds[] = $assignmentId;

    DB::execute(
        'INSERT INTO nv_assignment_tasks (assignment_id, title_ar, description_ar, required_files, notes_ar, max_score, sort_order)
         VALUES (?, ?, ?, "index.html", ?, 50.00, 10)',
        [$assignmentId, 'المهمة الأولى: الصفحة الرئيسية', '<p>عدّل صفحة <code>index.html</code> وأضف عنوانًا واضحًا.</p>', '<p>استخدم HTML دلاليًا.</p>']
    );
    $task1Id = (int) DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_assignment_tasks (assignment_id, title_ar, description_ar, required_files, notes_ar, max_score, sort_order)
         VALUES (?, ?, ?, "index.html", ?, 50.00, 20)',
        [$assignmentId, 'المهمة الثانية: التنسيق', '<p>أضف تنسيق CSS داخل الصفحة مع الحفاظ على ملف index.html.</p>', '<p>تأكد من وضوح التباين.</p>']
    );
    $task2Id = (int) DB::lastInsertId();

    // Learning path with two published stages linked to both courses.
    DB::execute(
        'INSERT INTO nv_learning_paths (title_ar, title_en, slug, summary_ar, summary_en, description_ar, level,
                                        estimated_duration, status, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, "beginner", "3 أسابيع", "published", 1, ?, ?)',
        ['مسار المرحلة 27 ' . $suffix, 'Phase 27 Path', 'p27-e2e-path-' . $suffix, 'ملخص المسار', 'Path summary', 'وصف مسار التعلم التجريبي', $adminId, $adminId]
    );
    $pathId = (int) DB::lastInsertId();
    $pathIds[] = $pathId;
    DB::execute('INSERT INTO nv_learning_path_courses (path_id, course_id, sort_order) VALUES (?, ?, 1)', [$pathId, $courseId]);
    DB::execute('INSERT INTO nv_learning_path_courses (path_id, course_id, sort_order) VALUES (?, ?, 2)', [$pathId, $course2Id]);

    DB::execute(
        'INSERT INTO nv_learning_path_stages (path_id, title_ar, description_ar, target_skills, prerequisites_ar,
                                              sort_order, is_published, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, 10, 1, ?, ?)',
        [$pathId, 'المحطة الأولى: الأساسيات', 'ابدأ بأساسيات HTML وبناء الصفحة.', "HTML\nبناء الصفحات", 'لا يوجد', $adminId, $adminId]
    );
    $stage1Id = (int) DB::lastInsertId();
    DB::execute('INSERT INTO nv_learning_path_stage_courses (stage_id, course_id, sort_order) VALUES (?, ?, 1)', [$stage1Id, $courseId]);

    DB::execute(
        'INSERT INTO nv_learning_path_stages (path_id, title_ar, description_ar, target_skills, prerequisites_ar,
                                              sort_order, is_published, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, 20, 1, ?, ?)',
        [$pathId, 'المحطة الثانية: التنسيق', 'أضف CSS ونسّق الصفحات.', "CSS\nالتنسيق", 'إكمال المحطة الأولى', $adminId, $adminId]
    );
    $stage2Id = (int) DB::lastInsertId();
    DB::execute('INSERT INTO nv_learning_path_stages (path_id, title_ar, description_ar, target_skills, prerequisites_ar,
                                                       sort_order, is_published, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, 30, 0, ?, ?)',
        [$pathId, 'محطة مخفية للمدرب', 'مسودة غير منشورة.', 'مراجعة', 'لا يوجد', $adminId, $adminId]);

    // Paid order for the invoice PNG export test.
    DB::execute(
        'INSERT INTO nv_course_orders (order_number, user_id, course_id, price, discount_price, coupon_discount,
                                       amount, currency, status, paid_at, reviewed_at, reviewed_by)
         VALUES (?, ?, ?, 150.00, 120.00, 0.00, 120.00, "EGP", "paid", NOW(), NOW(), ?)',
        ['P27-' . strtoupper($suffix), $studentId, $courseId, $adminId]
    );
    $orderId = (int) DB::lastInsertId();

    // Temporarily schedule newyear2027 inside its active window on the test DB.
    $theme = DB::fetch("SELECT * FROM nv_themes WHERE theme_key = 'newyear2027'");
    if ($theme === null) {
        throw new RuntimeException('newyear2027 theme seed missing (migration 030)');
    }
    $themeOriginal = [
        'theme_key' => 'newyear2027',
        'is_enabled' => (int) $theme['is_enabled'],
        'starts_at' => $theme['starts_at'],
        'ends_at' => $theme['ends_at'],
    ];
    DB::execute(
        "UPDATE nv_themes SET is_enabled = 1, starts_at = '2026-12-01 00:00:00', ends_at = '2027-01-31 23:59:59' WHERE theme_key = 'newyear2027'"
    );

    $state = [
        'suffix' => $suffix,
        'password' => $password,
        'emails' => $emails,
        'user_ids' => array_values($userIds),
        'roles' => $userIds,
        'course_id' => $courseId,
        'course2_id' => $course2Id,
        'course_title' => $courseTitle,
        'course_slug' => $slug,
        'course2_slug' => 'p27-e2e-second-' . $suffix,
        'lesson_id' => $lessonId,
        'assignment_id' => $assignmentId,
        'task_ids' => [$task1Id, $task2Id],
        'path_id' => $pathId,
        'path_slug' => 'p27-e2e-path-' . $suffix,
        'path_title' => 'مسار المرحلة 27 ' . $suffix,
        'stage1_id' => $stage1Id,
        'stage2_id' => $stage2Id,
        'order_id' => $orderId,
        'course_ids' => $courseIds,
        'assignment_ids' => $assignmentIds,
        'path_ids' => $pathIds,
        'theme_original' => $themeOriginal,
    ];
    file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "created\n";
    echo json_encode(['course_id' => $courseId, 'assignment_id' => $assignmentId, 'path_slug' => $state['path_slug'], 'order_id' => $orderId, 'emails' => $emails], JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'create failed: ' . $exception->getMessage() . "\n");
    // Best-effort cleanup of partial rows.
    @unlink($stateFile);
    exit(1);
}
