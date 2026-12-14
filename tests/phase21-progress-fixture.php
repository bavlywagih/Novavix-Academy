<?php

declare(strict_types=1);

/**
 * Phase 21 SP6 — disposable browser fixture for the measured watch progress UI.
 *
 *   NV_CONFIG_FILE="<project>/config/config.test.php" php tests/phase21-progress-fixture.php create
 *   NV_CONFIG_FILE="<project>/config/config.test.php" php tests/phase21-progress-fixture.php cleanup
 *
 * Test database only. It creates one enrolled student, one admin and a course with:
 *   - a lesson whose media is a real 25-second WebM block (the live playback case),
 *   - a lesson with 45% measured watching (the rendered meter case),
 *   - a lesson nobody opened (the hidden meter case),
 *   - a completed lesson (no meter, even though it is 100% watched).
 * learning.auto_complete_percent is set to 85 so the rendered rule text proves the
 * setting reaches the view instead of being hard-coded.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;
use App\Core\Settings;
use App\Services\CourseMedia;
use App\Services\LearningRules;
use App\Services\StudentLearning;

$stateFile = __DIR__ . '/storage/phase21-progress-fixture.json';
$clip      = __DIR__ . '/storage/p21-progress-clip.webm';
$action    = $argv[1] ?? '';

if ($action === 'cleanup') {
    $state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
    $files   = array_map('intval', (array) ($state['file_ids'] ?? []));
    $courses = array_map('intval', (array) ($state['course_ids'] ?? []));
    $users   = array_map('intval', (array) ($state['user_ids'] ?? []));

    foreach ($files as $fileId) {
        $row = DB::fetch('SELECT path, thumb_path FROM nv_course_lesson_files WHERE id = ?', [$fileId]);

        if (is_array($row)) {
            CourseMedia::deleteStored($row['path'] ?? null, $row['thumb_path'] ?? null);
        }
    }

    /* Courses cascade lessons, sections, blocks, files, watch rows and progress rows. */
    if ($courses !== []) {
        $in = implode(',', array_fill(0, count($courses), '?'));
        DB::execute('DELETE FROM nv_certificates WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_certificate_exceptions WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_assignments WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_learning_path_courses WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_course_orders WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_lesson_watch WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_lesson_progress WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_course_content_blocks WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_course_lesson_files WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_course_lessons WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . $in . ')', $courses);
        DB::execute('DELETE FROM nv_courses WHERE id IN (' . $in . ')', $courses);
    }

    if ($users !== []) {
        $in = implode(',', array_fill(0, count($users), '?'));
        DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . $in . ')', $users);
        DB::execute('DELETE FROM nv_login_attempts WHERE email IN (SELECT email FROM nv_users WHERE id IN (' . $in . '))', $users);
        DB::execute('DELETE FROM nv_users WHERE id IN (' . $in . ')', $users);
    }

    DB::execute('DELETE FROM nv_settings WHERE setting_key = ?', [LearningRules::KEY]);
    @unlink($stateFile);

    $leftovers = 0;

    if ($users !== []) {
        $in = implode(',', array_fill(0, count($users), '?'));
        $leftovers += (int) DB::scalar('SELECT COUNT(*) FROM nv_users WHERE id IN (' . $in . ')', $users);
        $leftovers += (int) DB::scalar('SELECT COUNT(*) FROM nv_lesson_watch WHERE user_id IN (' . $in . ')', $users);
    }

    if ($courses !== []) {
        $in = implode(',', array_fill(0, count($courses), '?'));
        $leftovers += (int) DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE id IN (' . $in . ')', $courses);
        $leftovers += (int) DB::scalar('SELECT COUNT(*) FROM nv_course_lesson_files WHERE course_id IN (' . $in . ')', $courses);
    }

    if ($files !== []) {
        $in = implode(',', array_fill(0, count($files), '?'));
        $leftovers += (int) DB::scalar('SELECT COUNT(*) FROM nv_course_lesson_files WHERE id IN (' . $in . ')', $files);
    }

    $leftovers += (int) DB::scalar('SELECT COUNT(*) FROM nv_settings WHERE setting_key = ?', [LearningRules::KEY]);

    echo json_encode(['ok' => true, 'leftover_rows' => $leftovers]), PHP_EOL;
    exit($leftovers === 0 ? 0 : 1);
}

if ($action !== 'create') {
    exit("usage: php tests/phase21-progress-fixture.php create|cleanup\n");
}

if (!is_file($clip)) {
    exit("missing clip: ffmpeg -f lavfi -i \"testsrc=size=192x144:rate=15:duration=25\" -c:v libvpx -b:v 160k -pix_fmt yuv420p -an -y tests/storage/p21-progress-clip.webm\n");
}

$password  = 'Phase21Progress12345!';
$prefix    = 'p21pg-' . bin2hex(random_bytes(4));
$emailBase = 'phase21.progress.' . substr($prefix, 5) . '.';

$userIds   = [];
$courseIds = [];
$lessonIds = [];
$fileIds   = [];

$roleId = static function (string $name): int {
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);

    if ($id <= 0) {
        throw new RuntimeException('missing role ' . $name);
    }

    return $id;
};

$makeUser = static function (string $role, string $email) use ($roleId, $password, &$userIds): int {
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId($role), 'اختبار', 'التقدّم', $email, password_hash($password, PASSWORD_DEFAULT)]
    );
    $userIds[] = (int) DB::lastInsertId();

    return (int) DB::lastInsertId();
};

$adminId      = $makeUser('admin', $emailBase . 'admin@example.test');
$instructorId = $makeUser('instructor', $emailBase . 'inst@example.test');
$studentId    = $makeUser('student', $emailBase . 'student@example.test');

DB::execute(
    'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                             status, instructor_id, created_by, updated_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, "published", ?, ?, ?)',
    ['دروس المشاهدة', $prefix, 'ملخص', 'وصف', 'beginner', '2 hours', '0.00', 1, $instructorId, $adminId, $adminId]
);
$courseId  = (int) DB::lastInsertId();
$courseIds[] = $courseId;

DB::execute('INSERT INTO nv_course_sections (course_id, title_ar, sort_order) VALUES (?, ?, 0)', [$courseId, 'قسم']);
$sectionId = (int) DB::lastInsertId();

$makeLesson = static function (string $title, ?int $duration) use ($courseId, $sectionId, &$lessonIds): int {
    DB::execute(
        'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, content_type, duration_seconds,
                                        is_visible, is_free, sort_order)
         VALUES (?, ?, ?, "video", ?, 1, 1, ?)',
        [$courseId, $sectionId, $title, $duration, count($lessonIds) + 1]
    );
    $lessonIds[] = (int) DB::lastInsertId();

    return (int) DB::lastInsertId();
};

$liveLesson    = $makeLesson('درس الفيديو المباشر', 25);
$partialLesson = $makeLesson('درس مُشاهد جزئيًا', 1000);
$freshLesson   = $makeLesson('درس لم يُفتح', 1000);
$doneLesson    = $makeLesson('درس مكتمل', 1000);

/* Real media through the application pipeline, then registered as a video block. */
$stored = CourseMedia::storeLessonFile([
    'name'     => 'p21-progress-clip.webm',
    'tmp_name' => $clip,
    'error'    => UPLOAD_ERR_OK,
    'size'     => (int) filesize($clip),
], $courseId, $liveLesson, true);

if (($stored['ok'] ?? false) !== true) {
    exit('media store failed: ' . json_encode($stored) . "\n");
}

$file = $stored['file'];

DB::execute(
    'INSERT INTO nv_course_lesson_files (course_id, lesson_id, kind, original_name, path, thumb_path, mime,
                                         size_bytes, duration_seconds, state, sort_order, created_by)
     VALUES (?, ?, "video", ?, ?, NULL, ?, ?, ?, "ready", 0, ?)',
    [$courseId, $liveLesson, 'clip.webm', $file['path'], $file['mime'], (int) $file['size_bytes'], 25, $adminId]
);
$fileId    = (int) DB::lastInsertId();
$fileIds[] = $fileId;

DB::execute(
    'INSERT INTO nv_course_content_blocks (course_id, lesson_id, type, sort_order, is_visible, title_ar,
                                           file_id, created_by, updated_by)
     VALUES (?, ?, "video", 0, 1, ?, ?, ?, ?)',
    [$courseId, $liveLesson, 'الدرس المصوّر', $fileId, $adminId, $adminId]
);

DB::execute(
    'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
     VALUES (?, ?, ?, "self", NOW())',
    [$studentId, $courseId, StudentLearning::ENROLLMENT_ACTIVE]
);

/* Measured watching, exactly as a run of heartbeats would leave it: 45% of 1000s. */
DB::execute(
    'INSERT INTO nv_lesson_watch (user_id, course_id, lesson_id, watched_seconds, duration_seconds,
                                  last_position, last_heartbeat_at, updated_at)
     VALUES (?, ?, ?, 450, 1000, 450, NOW(), NOW())',
    [$studentId, $courseId, $partialLesson]
);

/* Completed lesson: fully watched, so the meter must stay hidden because it is done. */
DB::execute(
    'INSERT INTO nv_lesson_watch (user_id, course_id, lesson_id, watched_seconds, duration_seconds,
                                  last_position, last_heartbeat_at, updated_at)
     VALUES (?, ?, ?, 1000, 1000, 1000, NOW(), NOW())',
    [$studentId, $courseId, $doneLesson]
);
DB::execute(
    'INSERT INTO nv_lesson_progress (user_id, course_id, lesson_id, position_seconds, completed_at)
     VALUES (?, ?, ?, 1000, NOW())',
    [$studentId, $courseId, $doneLesson]
);

Settings::set(LearningRules::KEY, '85', 'int', 'learning', 'SP6 browser fixture threshold');
Settings::flush();

$state = [
    'prefix'     => $prefix,
    'password'   => $password,
    'emails'     => [
        'admin'   => $emailBase . 'admin@example.test',
        'inst'    => $emailBase . 'inst@example.test',
        'student' => $emailBase . 'student@example.test',
    ],
    'user_ids'   => $userIds,
    'course_ids' => $courseIds,
    'lesson_ids' => $lessonIds,
    'file_ids'   => $fileIds,
    'course'     => ['id' => $courseId, 'slug' => $prefix],
    'lessons'    => [
        'live'    => $liveLesson,
        'partial' => $partialLesson,
        'fresh'   => $freshLesson,
        'done'    => $doneLesson,
    ],
    'auto_complete_at' => LearningRules::autoCompletePercent(),
    'clip'             => ['path' => $file['path'], 'duration' => 25],
];

if (!is_dir(dirname($stateFile))) {
    @mkdir(dirname($stateFile), 0775, true);
}

file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

echo json_encode([
    'ok'        => true,
    'course'    => $courseId,
    'lessons'   => $lessonIds,
    'threshold' => $state['auto_complete_at'],
]), PHP_EOL;
