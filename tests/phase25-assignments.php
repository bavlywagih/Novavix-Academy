<?php

declare(strict_types=1);

/**
 * Phase 25.6 / 25.7 — assignments workspace service + course player data.
 * Run: C:\xampp\php\php.exe tests/phase25-assignments.php
 *
 * Isolated *_test database only. All fixtures are removed in finally.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\Assignments;
use App\Services\SubmissionMedia;

$results = [];
$tempFiles = [];

function p25aCheck(string $name, callable $test): void
{
    global $results;
    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p25aExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param array<string, mixed> $result */
function p25aOk(array $result, string $context): array
{
    p25aExpect(
        ($result['ok'] ?? null) === true,
        $context . ' expected ok, got ' . (json_encode($result, JSON_UNESCAPED_UNICODE) ?: '?')
    );
    return $result;
}

/** @param array<string, mixed> $result */
function p25aErr(array $result, string $reason, string $context): void
{
    p25aExpect(($result['ok'] ?? null) === false, $context . ' expected failure, got ok');
    p25aExpect((string) ($result['reason'] ?? '') === $reason, $context . ' expected reason ' . $reason . ', got ' . (string) ($result['reason'] ?? '?'));
}

function p25aUser(int $roleId, string $label): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, 'Phase25A', $label, 'phase25a.' . $label . '@novavix.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'active']
    );
    return DB::lastInsertId();
}

function p25aCourse(string $suffix, int $instructorId, int $adminId): int
{
    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                                 status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, "published", ?, ?, ?)',
        ['كورس واجبات ' . $suffix, 'p25a-' . $suffix, 'ملخص', 'وصف', 'beginner', '1 hour', '0.00', 1,
            $instructorId, $adminId, $adminId]
    );
    return DB::lastInsertId();
}

function p25aLesson(int $courseId, int $adminId, string $title, int $sort): int
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?)',
        [$courseId, 'قسم ' . $title, $sort, $adminId, $adminId]
    );
    $sectionId = DB::lastInsertId();
    DB::execute(
        'INSERT INTO nv_course_lessons (course_id, section_id, title_ar, content_type, duration_seconds,
                                        sort_order, is_free, is_visible, created_by, updated_by)
         VALUES (?, ?, ?, "text", 600, ?, 1, 1, ?, ?)',
        [$courseId, $sectionId, $title, $sort, $adminId, $adminId]
    );
    return DB::lastInsertId();
}

function p25aEnroll(int $userId, int $courseId): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, last_activity_at)
         VALUES (?, ?, "active", "self", NOW())',
        [$userId, $courseId]
    );
}

function p25aTemp(string $extension, string $contents): string
{
    global $tempFiles;
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p25a-' . bin2hex(random_bytes(8)) . '.' . $extension;
    file_put_contents($path, $contents);
    $tempFiles[] = $path;
    return $path;
}

/** @return array<string, mixed> */
function p25aUpload(string $path, string $name, string $mime): array
{
    return [
        'name' => $name,
        'type' => $mime,
        'tmp_name' => $path,
        'error' => UPLOAD_ERR_OK,
        'size' => (int) filesize($path),
    ];
}

function p25aAssign(int $actorId, int $courseId, string $title, array $extra = []): array
{
    return Assignments::create($actorId, array_merge([
        'course_id' => (string) $courseId,
        'title_ar' => $title,
        'instructions_ar' => 'تعليمات الواجب',
        'max_score' => '100',
        'due_at' => '',
        'deadline_preset' => 'none',
        'is_published' => '1',
        'allow_text' => '1',
        'allow_files' => '1',
        'allow_links' => '1',
        'allow_resubmission' => '1',
        'allowed_types' => ['pdf', 'jpg'],
        'max_file_mb' => '1',
    ], $extra));
}

$suffix = bin2hex(random_bytes(5));
$adminRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'admin'");
$instructorRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'instructor'");
$studentRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");
p25aExpect($adminRoleId > 0 && $instructorRoleId > 0 && $studentRoleId > 0, 'roles missing');

$adminId = p25aUser($adminRoleId, 'admin');
$instA = p25aUser($instructorRoleId, 'insta');
$instB = p25aUser($instructorRoleId, 'instb');
$student1 = p25aUser($studentRoleId, 'student1');
$student2 = p25aUser($studentRoleId, 'student2');
$outsider = p25aUser($studentRoleId, 'outsider');
$userIds = [$adminId, $instA, $instB, $student1, $student2, $outsider];
$courseIds = [];
$assignmentIds = [];
$courseA = 0;
$courseB = 0;
$lessonA1 = 0;
$lessonA2 = 0;
$lessonB1 = 0;
$mainId = 0;
$singleId = 0;
$textOnlyId = 0;
$lateAllowId = 0;
$lateBlockId = 0;
$draftId = 0;
$courseBAssignmentId = 0;

try {
    $courseA = p25aCourse($suffix . 'a', $instA, $adminId);
    $courseB = p25aCourse($suffix . 'b', $instB, $adminId);
    $courseIds = [$courseA, $courseB];
    $lessonA1 = p25aLesson($courseA, $adminId, 'درس أ1 ' . $suffix, 1);
    $lessonA2 = p25aLesson($courseA, $adminId, 'درس أ2 ' . $suffix, 2);
    $lessonB1 = p25aLesson($courseB, $adminId, 'درس ب1 ' . $suffix, 1);
    p25aEnroll($student1, $courseA);
    p25aEnroll($student1, $courseB);
    p25aEnroll($student2, $courseA);

    p25aCheck('migration 027 workspace columns and resources table are ready in test DB', function () {
        p25aExpect(Assignments::available(), 'assignments unavailable');
        p25aExpect(Assignments::supportsPolicy(), '026 policy columns missing');
        p25aExpect(Assignments::supportsWorkspace(), '027 workspace missing');
        p25aExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_resources') >= 0, 'resources table missing');
        return 'available + policy + workspace';
    });

    p25aCheck('course options expose course titles, own scope and correct lessons', function () use ($adminId, $instA, $instB, $courseA, $courseB, $lessonA1, $lessonB1) {
        $adminOpts = p25aOk(Assignments::courseOptions($adminId), 'admin options');
        $map = [];
        foreach ($adminOpts['items'] as $item) {
            $map[(int) $item['id']] = $item;
        }
        p25aExpect(isset($map[$courseA]) && isset($map[$courseB]), 'admin missing fixture courses');
        p25aExpect($map[$courseA]['title_ar'] !== '' && $map[$courseA]['course_title_ar'] === $map[$courseA]['title_ar'], 'course title alias broken');
        $lessonIdsA = array_map(static fn ($l) => (int) $l['id'], $map[$courseA]['lessons']);
        $lessonIdsB = array_map(static fn ($l) => (int) $l['id'], $map[$courseB]['lessons']);
        p25aExpect(in_array($lessonA1, $lessonIdsA, true) && !in_array($lessonB1, $lessonIdsA, true), 'course A lessons wrong');
        p25aExpect(in_array($lessonB1, $lessonIdsB, true), 'course B lesson missing');

        $optA = p25aOk(Assignments::courseOptions($instA), 'instructor A options');
        $idsA = array_map(static fn ($i) => (int) $i['id'], $optA['items']);
        p25aExpect(in_array($courseA, $idsA, true) && !in_array($courseB, $idsA, true), 'instructor A leaked course B');
        $optB = p25aOk(Assignments::courseOptions($instB), 'instructor B options');
        $idsB = array_map(static fn ($i) => (int) $i['id'], $optB['items']);
        p25aExpect(in_array($courseB, $idsB, true) && !in_array($courseA, $idsB, true), 'instructor B leaked course A');
        return 'titles + lessons + owner scope';
    });

    p25aCheck('assignment validation rejects foreign lesson, invalid attempts/policy and all-disabled types', function () use ($instA, $instB, $courseA, $lessonB1, $suffix) {
        $foreign = Assignments::create($instB, [
            'course_id' => (string) $courseA, 'title_ar' => 'x', 'max_score' => '100',
        ]);
        p25aErr($foreign, 'forbidden', 'other instructor create');

        $badLesson = p25aAssign($instA, $courseA, 'درس غريب ' . $suffix, ['lesson_id' => (string) $lessonB1]);
        p25aExpect(($badLesson['ok'] ?? null) === false && ($badLesson['errors']['lesson_id'] ?? '') === 'invalid_lesson', 'foreign lesson accepted');

        $badAttempts = p25aAssign($instA, $courseA, 'محاولات خاطئة ' . $suffix, ['max_attempts' => '11']);
        p25aExpect(($badAttempts['ok'] ?? null) === false && ($badAttempts['errors']['max_attempts'] ?? '') === 'invalid_attempts', 'max_attempts 11 accepted');

        $badPolicy = p25aAssign($instA, $courseA, 'سياسة خاطئة ' . $suffix, ['late_policy' => 'whatever']);
        p25aExpect(($badPolicy['ok'] ?? null) === false && ($badPolicy['errors']['late_policy'] ?? '') === 'invalid_policy', 'bad late policy accepted');

        $noTypes = p25aAssign($instA, $courseA, 'بدون أنواع ' . $suffix, ['allow_text' => '0', 'allow_files' => '0', 'allow_links' => '0']);
        p25aExpect(($noTypes['ok'] ?? null) === false && ($noTypes['errors']['allow_files'] ?? '') === 'types_required', 'all-disabled types accepted');
        return 'forbidden + invalid_lesson + invalid_attempts + invalid_policy + types_required';
    });

    p25aCheck('deadline presets compute Cairo-relative future times and none leaves due null', function () use ($instA, $courseA, $suffix, &$assignmentIds) {
        $tz = new DateTimeZone(Assignments::TIMEZONE);
        $presets = [
            '24h' => '+24 hours',
            '48h' => '+48 hours',
            '3d' => '+3 days',
            '5d' => '+5 days',
            'week' => '+7 days',
            '2weeks' => '+14 days',
            'month' => '+1 month',
        ];
        $checked = 0;
        foreach ($presets as $preset => $modifier) {
            $before = (new DateTimeImmutable('now', $tz))->modify($modifier)->getTimestamp();
            $res = p25aOk(p25aAssign($instA, $courseA, 'موعد ' . $preset . ' ' . $suffix, ['deadline_preset' => $preset]), 'create preset ' . $preset);
            $id = (int) $res['id'];
            $assignmentIds[] = $id;
            $after = (new DateTimeImmutable('now', $tz))->modify($modifier)->getTimestamp();
            $dueRaw = (string) DB::scalar('SELECT due_at FROM nv_assignments WHERE id = ?', [$id]);
            $stored = (new DateTimeImmutable($dueRaw, $tz))->getTimestamp();
            p25aExpect($stored >= $before - 2 && $stored <= $after + 2, 'preset ' . $preset . ' drift ' . ($stored - $before) . 's');
            $checked++;
        }
        $none = p25aOk(p25aAssign($instA, $courseA, 'بدون موعد ' . $suffix, ['deadline_preset' => 'none']), 'create none');
        $assignmentIds[] = (int) $none['id'];
        p25aExpect(DB::scalar('SELECT due_at FROM nv_assignments WHERE id = ?', [(int) $none['id']]) === null, 'none preset stored a due date');
        return $checked . ' presets + none';
    });

    p25aCheck('custom dd/mm/yyyy time is stored, past is blocked only with enforce_future, bad date rejected', function () use ($instA, $courseA, $suffix, &$assignmentIds) {
        $tz = new DateTimeZone(Assignments::TIMEZONE);
        $target = (new DateTimeImmutable('now', $tz))->modify('+3 days');
        $dateStr = $target->format('d/m/Y');
        $expected = $target->format('Y-m-d') . ' 14:30:00';
        $custom = p25aOk(p25aAssign($instA, $courseA, 'موعد مخصص ' . $suffix, [
            'deadline_preset' => 'custom',
            'due_date' => $dateStr,
            'due_time' => '14:30',
            'enforce_future' => '1',
        ]), 'create custom');
        $assignmentIds[] = (int) $custom['id'];
        $dueRaw = (string) DB::scalar('SELECT due_at FROM nv_assignments WHERE id = ?', [(int) $custom['id']]);
        p25aExpect($dueRaw === $expected, 'custom due wrong: ' . $dueRaw . ' vs ' . $expected);

        $pastBlocked = p25aAssign($instA, $courseA, 'ماضٍ مرفوض ' . $suffix, [
            'deadline_preset' => 'custom',
            'due_date' => '01/01/2020',
            'due_time' => '10:00',
            'enforce_future' => '1',
        ]);
        p25aExpect(($pastBlocked['ok'] ?? null) === false && ($pastBlocked['errors']['due_at'] ?? '') === 'past', 'past not blocked with enforce_future');

        $pastLegacy = p25aOk(p25aAssign($instA, $courseA, 'ماضٍ مسموح ' . $suffix, [
            'deadline_preset' => 'custom',
            'due_date' => '01/01/2020',
            'due_time' => '10:00',
        ]), 'legacy past create');
        $assignmentIds[] = (int) $pastLegacy['id'];

        $bad = p25aAssign($instA, $courseA, 'تاريخ خاطئ ' . $suffix, [
            'deadline_preset' => 'custom', 'due_at' => '2020-13-99 10:00',
        ]);
        p25aExpect(($bad['ok'] ?? null) === false && ($bad['errors']['due_at'] ?? '') === 'invalid_due', 'invalid date accepted');
        return 'stored ' . $expected . ', past guard active';
    });

    p25aCheck('workspace create stores all fields, resources and audit; detail exposes them', function () use ($instA, $courseA, $lessonA1, $suffix, &$mainId, &$assignmentIds) {
        $res1 = p25aTemp('txt', 'assignment resource one');
        $res2 = p25aTemp('pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        $created = p25aOk(Assignments::create($instA, [
            'course_id' => (string) $courseA,
            'title_ar' => 'واجب رئيسي ' . $suffix,
            'description_ar' => 'وصف مختصر للواجب',
            'instructions_ar' => 'سلّم الإجابة كاملة.',
            'lesson_id' => (string) $lessonA1,
            'allowed_types' => ['pdf', 'jpg'],
            'max_file_mb' => '1',
            'max_attempts' => '2',
            'late_policy' => 'allow',
            'allow_text' => '1',
            'allow_files' => '1',
            'allow_links' => '1',
            'allow_resubmission' => '1',
            'max_score' => '100',
            'deadline_preset' => 'none',
            'is_published' => '1',
        ], [
            p25aUpload($res1, 'مرفق-شرح.txt', 'text/plain'),
            p25aUpload($res2, 'دليل.pdf', 'application/pdf'),
        ]), 'create main with resources');
        $mainId = (int) $created['id'];
        $assignmentIds[] = $mainId;

        $detail = p25aOk(Assignments::adminDetail($instA, $mainId), 'admin detail');
        $a = $detail['assignment'];
        p25aExpect($a['course_title_ar'] !== '', 'course title missing');
        p25aExpect((int) $a['lesson_id'] === $lessonA1, 'lesson_id not stored');
        p25aExpect($a['description_ar'] === 'وصف مختصر للواجب', 'description missing');
        p25aExpect((int) $a['max_attempts'] === 2 && $a['late_policy'] === 'allow', 'attempts/policy not stored');
        p25aExpect((bool) $a['allow_text'] && (bool) $a['allow_files'] && (bool) $a['allow_links'], 'content flags not stored');
        p25aExpect(count($detail['resources']) === 2, 'expected 2 resources, got ' . count($detail['resources']));
        p25aExpect($detail['resources'][0]['original_name'] === 'مرفق-شرح.txt', 'original resource name lost');

        $rows = DB::fetchAll('SELECT path FROM nv_assignment_resources WHERE assignment_id = ? ORDER BY id ASC', [$mainId]);
        p25aExpect(count($rows) === 2, 'resource rows missing');
        foreach ($rows as $row) {
            $path = (string) $row['path'];
            p25aExpect(str_starts_with($path, 'resources/' . $mainId . '/' . $instA . '/'), 'resource path prefix wrong: ' . $path);
            p25aExpect(basename($path) !== 'مرفق-شرح.txt' && basename($path) !== 'دليل.pdf', 'resource kept original filename');
            p25aExpect(SubmissionMedia::absolutePath($path) !== null, 'resource file missing');
        }
        $audit = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_activity_log WHERE target_type = 'assignment' AND target_id = ? AND actor_user_id = ?",
            [$mainId, $instA]
        );
        p25aExpect($audit >= 1, 'create audit row missing');
        return '2 private resources + fields + audit';
    });

    p25aCheck('resources are served to owner/enrolled student/admin only and deletion is owner-only', function () use ($instA, $instB, $adminId, $student1, $outsider, $mainId, $suffix, &$assignmentIds) {
        $resources = DB::fetchAll('SELECT id, path FROM nv_assignment_resources WHERE assignment_id = ? ORDER BY id ASC', [$mainId]);
        p25aExpect(count($resources) === 2, 'resources missing');
        $rid1 = (int) $resources[0]['id'];
        $rid2 = (int) $resources[1]['id'];
        $path1 = (string) $resources[0]['path'];

        p25aExpect(Assignments::resourceForServing($student1, $mainId, $rid1) !== null, 'enrolled student cannot download resource');
        p25aExpect(Assignments::resourceForServing($outsider, $mainId, $rid1) === null, 'outsider downloaded resource');
        p25aExpect(Assignments::resourceForServing($instA, $mainId, $rid1) !== null, 'owner cannot download resource');
        p25aExpect(Assignments::resourceForServing($instB, $mainId, $rid1) === null, 'other instructor downloaded resource');
        p25aExpect(Assignments::resourceForServing($adminId, $mainId, $rid1) !== null, 'admin cannot download resource');
        p25aExpect(Assignments::resourceForServing($student1, $mainId, 999999) === null, 'guessed resource id allowed');

        $denied = Assignments::deleteResource($instB, $mainId, $rid1);
        p25aErr($denied, 'forbidden', 'other instructor delete resource');
        p25aExpect(DB::fetch('SELECT id FROM nv_assignment_resources WHERE id = ?', [$rid1]) !== null, 'denied delete removed row');

        p25aOk(Assignments::deleteResource($instA, $mainId, $rid1), 'owner delete resource');
        p25aExpect(DB::fetch('SELECT id FROM nv_assignment_resources WHERE id = ?', [$rid1]) === null, 'resource row remains');
        p25aExpect(SubmissionMedia::absolutePath($path1) === null, 'resource file not deleted');
        p25aExpect(DB::fetch('SELECT id FROM nv_assignment_resources WHERE id = ?', [$rid2]) !== null, 'second resource removed');
        return 'owner/student/admin allowed, outsider/other instructor denied';
    });

    p25aCheck('update enforces ownership, validates and persists new policy values', function () use ($instA, $instB, $student1, $courseA, $lessonA2, $mainId, $suffix) {
        $base = [
            'course_id' => (string) $courseA,
            'title_ar' => 'واجب محدث ' . $suffix,
            'description_ar' => 'وصف محدث',
            'instructions_ar' => 'تعليمات محدثة',
            'lesson_id' => (string) $lessonA2,
            'allowed_types' => ['pdf', 'jpg'],
            'max_file_mb' => '1',
            'max_attempts' => '2',
            'late_policy' => 'allow',
            'allow_text' => '1',
            'allow_files' => '1',
            'allow_links' => '1',
            'allow_resubmission' => '1',
            'max_score' => '100',
            'deadline_preset' => 'none',
            'is_published' => '1',
        ];
        p25aErr(Assignments::update($instB, $mainId, $base), 'forbidden', 'other instructor update');
        p25aErr(Assignments::update($student1, $mainId, $base), 'forbidden', 'student update');
        p25aOk(Assignments::update($instA, $mainId, $base), 'owner update');
        $row = DB::fetch('SELECT title_ar, description_ar, lesson_id, max_attempts, late_policy FROM nv_assignments WHERE id = ?', [$mainId]);
        p25aExpect($row !== null && $row['title_ar'] === 'واجب محدث ' . $suffix, 'title not updated');
        p25aExpect((int) $row['lesson_id'] === $lessonA2 && (int) $row['max_attempts'] === 2, 'lesson/attempts not updated');
        $bad = $base;
        $bad['max_attempts'] = '0';
        $res = Assignments::update($instA, $mainId, $bad);
        p25aExpect(($res['ok'] ?? null) === false && ($res['errors']['max_attempts'] ?? '') === 'invalid_attempts', 'update accepted invalid attempts');
        return 'updated + denied others';
    });

    p25aCheck('student submission content validation: link URL, required content and allowed types', function () use ($student1, $outsider, $mainId) {
        p25aErr(Assignments::submit($outsider, $mainId, [], ['text_answer' => 'hi']), 'forbidden', 'outsider submit');
        $empty = Assignments::submit($student1, $mainId, [], []);
        p25aExpect(($empty['ok'] ?? null) === false && ($empty['errors']['files'] ?? '') === 'required', 'empty submission accepted');

        $badLink = Assignments::submit($student1, $mainId, [], ['link_url' => 'ftp://example.com/x']);
        p25aExpect(($badLink['ok'] ?? null) === false && ($badLink['errors']['link_url'] ?? '') === 'invalid_link', 'ftp link accepted');

        $longLink = Assignments::submit($student1, $mainId, [], ['link_url' => 'https://example.com/' . str_repeat('a', 600)]);
        p25aExpect(($longLink['ok'] ?? null) === false && ($longLink['errors']['link_url'] ?? '') === 'too_long', 'long link accepted');

        $longText = Assignments::submit($student1, $mainId, [], ['text_answer' => str_repeat('س', 20001)]);
        p25aExpect(($longText['ok'] ?? null) === false && ($longText['errors']['text_answer'] ?? '') === 'too_long', 'long text accepted');

        $badType = p25aTemp('php', "<?php echo 'no';");
        $typeRes = Assignments::submit($student1, $mainId, [p25aUpload($badType, 'shell.php', 'application/x-php')], []);
        p25aExpect(($typeRes['ok'] ?? null) === false && ($typeRes['errors']['files'] ?? '') === 'invalid_type', 'php upload accepted');

        $txtFile = p25aTemp('txt', 'not in allowed types');
        $typeRes2 = Assignments::submit($student1, $mainId, [p25aUpload($txtFile, 'note.txt', 'text/plain')], []);
        p25aExpect(($typeRes2['ok'] ?? null) === false && ($typeRes2['errors']['files'] ?? '') === 'invalid_type', 'txt outside allowed types accepted');

        $big = p25aTemp('pdf', "%PDF-1.4\n" . str_repeat('A', 1300000) . "\n%%EOF\n");
        $bigRes = Assignments::submit($student1, $mainId, [p25aUpload($big, 'big.pdf', 'application/pdf')], []);
        p25aExpect(($bigRes['ok'] ?? null) === false && ($bigRes['errors']['files'] ?? '') === 'too_large', 'oversize upload accepted');
        p25aExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?', [$mainId, $student1]) === 0, 'invalid uploads created attempts');
        return 'all validation errors rejected, zero attempts stored';
    });

    p25aCheck('student submits text + link, then a private PDF; max attempts stops the third', function () use ($student1, $mainId, &$mainSubmission1, &$mainSubmission2) {
        $first = p25aOk(Assignments::submit($student1, $mainId, [], [
            'text_answer' => 'إجابتي النصية',
            'link_url' => 'https://example.com/work',
        ]), 'submit attempt 1');
        $mainSubmission1 = (int) $first['id'];
        $row = DB::fetch('SELECT attempt_no, status, is_late, text_answer, link_url FROM nv_assignment_submissions WHERE id = ?', [$mainSubmission1]);
        p25aExpect($row !== null && (int) $row['attempt_no'] === 1 && $row['status'] === 'submitted', 'attempt 1 row wrong');
        p25aExpect($row['text_answer'] === 'إجابتي النصية' && $row['link_url'] === 'https://example.com/work', 'text/link not stored');
        p25aExpect((int) $row['is_late'] === 0, 'unexpected late flag');

        $pdf = p25aTemp('pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        $second = p25aOk(Assignments::submit($student1, $mainId, [p25aUpload($pdf, 'answer.pdf', 'application/pdf')], []), 'submit attempt 2');
        $mainSubmission2 = (int) $second['id'];
        $files = DB::fetchAll('SELECT path FROM nv_assignment_files WHERE submission_id = ?', [$mainSubmission2]);
        p25aExpect(count($files) === 1, 'attempt 2 file missing');
        $path = (string) $files[0]['path'];
        p25aExpect(str_starts_with($path, 'submissions/' . $mainId . '/' . $student1 . '/'), 'submission path wrong');
        p25aExpect(SubmissionMedia::absolutePath($path) !== null, 'stored submission file missing');

        $third = Assignments::submit($student1, $mainId, [], ['text_answer' => 'third']);
        p25aExpect(($third['ok'] ?? null) === false && ($third['errors']['files'] ?? '') === 'too_many_attempts', 'third attempt allowed');

        $state = p25aOk(Assignments::forCourseStudent($student1, (int) DB::scalar('SELECT course_id FROM nv_assignments WHERE id = ?', [$mainId])), 'forCourseStudent');
        $found = null;
        foreach ($state['items'] as $item) {
            if ((int) $item['id'] === $mainId) $found = $item;
        }
        p25aExpect($found !== null, 'main assignment missing from course block');
        p25aExpect($found['workflow_status'] === 'submitted' && (int) $found['attempt_count'] === 2, 'workflow/attempt count wrong');
        p25aExpect($found['can_submit'] === false, 'can_submit true at max attempts');
        return '2 attempts stored under private path, third blocked';
    });

    p25aCheck('single-attempt text-only assignment enforces types and resubmission policy', function () use ($instA, $courseA, $student1, $suffix, &$textOnlyId, &$assignmentIds, &$textAttempt2) {
        $created = p25aOk(Assignments::create($instA, [
            'course_id' => (string) $courseA,
            'title_ar' => 'واجب نصي ' . $suffix,
            'instructions_ar' => 'نص فقط',
            'allowed_types' => ['pdf'],
            'max_file_mb' => '1',
            'max_attempts' => '5',
            'late_policy' => 'block',
            'allow_text' => '1',
            'allow_files' => '0',
            'allow_links' => '0',
            'allow_resubmission' => '0',
            'max_score' => '20',
            'deadline_preset' => 'none',
            'is_published' => '1',
        ]), 'create text only');
        $textOnlyId = (int) $created['id'];
        $assignmentIds[] = $textOnlyId;

        $fileMsg = Assignments::submit($student1, $textOnlyId, [], ['link_url' => 'https://example.com']);
        p25aExpect(($fileMsg['ok'] ?? null) === false && ($fileMsg['errors']['link_url'] ?? '') === 'not_allowed', 'link allowed on text-only');

        $first = p25aOk(Assignments::submit($student1, $textOnlyId, [], ['text_answer' => 'نص أول']), 'text submit');
        $file = p25aTemp('pdf', "%PDF-1.4\n%%EOF\n");
        $second = Assignments::submit($student1, $textOnlyId, [p25aUpload($file, 'a.pdf', 'application/pdf')], []);
        p25aExpect(($second['ok'] ?? null) === false && ($second['errors']['files'] ?? '') === 'not_allowed', 'file allowed on files-disabled assignment');
        $second2 = Assignments::submit($student1, $textOnlyId, [], ['text_answer' => 'نص ثان']);
        p25aExpect(($second2['ok'] ?? null) === false && ($second2['errors']['files'] ?? '') === 'resubmission_closed', 'second attempt accepted without resubmission');

        p25aOk(Assignments::requestResubmission($instA, (int) $first['id'], 'أعد التسليم'), 'request resubmission');
        $row = DB::fetch('SELECT status, feedback FROM nv_assignment_submissions WHERE id = ?', [(int) $first['id']]);
        p25aExpect($row !== null && $row['status'] === 'resubmission_requested' && $row['feedback'] === 'أعد التسليم', 'resubmission status not stored');
        $notif = (int) DB::scalar(
            "SELECT COUNT(*) FROM nv_notifications WHERE user_id = ? AND dedupe_key LIKE ?",
            [$student1, 'assignment.resubmission.' . (int) $first['id'] . '.%']
        );
        p25aExpect($notif >= 1, 'resubmission notification missing');
        $retry = p25aOk(Assignments::submit($student1, $textOnlyId, [], ['text_answer' => 'نص بعد الطلب']), 'submit after resubmission request');
        $textAttempt2 = (int) $retry['id'];
        p25aExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?', [$textOnlyId, $student1]) === 2, 'retry not stored');
        return 'types + resubmission request + notification + retry';
    });

    p25aCheck('late policy allows with late flag/status, blocks otherwise', function () use ($instA, $courseA, $student2, $suffix, &$lateAllowId, &$lateBlockId, &$assignmentIds) {
        $lateAllow = p25aOk(p25aAssign($instA, $courseA, 'متأخر مسموح ' . $suffix, [
            'deadline_preset' => 'custom', 'due_date' => '01/01/2020', 'due_time' => '10:00',
            'late_policy' => 'allow', 'max_attempts' => '2',
        ]), 'create late allow');
        $lateAllowId = (int) $lateAllow['id'];
        $assignmentIds[] = $lateAllowId;

        $lateBlock = p25aOk(p25aAssign($instA, $courseA, 'متأخر ممنوع ' . $suffix, [
            'deadline_preset' => 'custom', 'due_date' => '01/01/2020', 'due_time' => '10:00',
            'late_policy' => 'block',
        ]), 'create late block');
        $lateBlockId = (int) $lateBlock['id'];
        $assignmentIds[] = $lateBlockId;

        $blocked = Assignments::submit($student2, $lateBlockId, [], ['text_answer' => 'متأخر']);
        p25aExpect(($blocked['ok'] ?? null) === false && ($blocked['errors']['files'] ?? '') === 'closed', 'late blocked accepted');

        $late = p25aOk(Assignments::submit($student2, $lateAllowId, [], ['text_answer' => 'متأخر مسموح']), 'late allow submit');
        $row = DB::fetch('SELECT is_late, status FROM nv_assignment_submissions WHERE id = ?', [(int) $late['id']]);
        p25aExpect($row !== null && (int) $row['is_late'] === 1, 'late flag missing');

        $list = p25aOk(Assignments::forCourseStudent($student2, $courseA), 'late course list');
        $found = null;
        foreach ($list['items'] as $item) {
            if ((int) $item['id'] === $lateAllowId) $found = $item;
        }
        p25aExpect($found !== null && $found['workflow_status'] === 'late', 'late workflow status wrong');
        return 'late accepted with is_late=1/late status, blocked otherwise';
    });

    p25aCheck('grading, status transitions and delete-latest rules are enforced', function () use ($instA, $instB, $student1, $mainId, $textOnlyId, &$textAttempt2, &$mainSubmission1, &$mainSubmission2) {
        p25aErr(Assignments::grade($instB, $mainSubmission1, '70', 'x'), 'forbidden', 'other instructor grade');
        p25aErr(Assignments::grade($student1, $mainSubmission1, '70', 'x'), 'forbidden', 'student grade');

        $review = p25aOk(Assignments::markUnderReview($instA, $mainSubmission2), 'mark under review');
        p25aExpect(($review['changed'] ?? false) === true, 'review did not change');
        p25aExpect((string) DB::scalar('SELECT status FROM nv_assignment_submissions WHERE id = ?', [$mainSubmission2]) === 'under_review', 'status not under_review');
        p25aErr(Assignments::markUnderReview($instB, $mainSubmission2), 'forbidden', 'other instructor review');

        $badGrade = Assignments::grade($instA, $mainSubmission1, '101', '');
        p25aExpect(($badGrade['ok'] ?? null) === false && ($badGrade['errors']['score'] ?? '') === 'invalid_score', 'invalid grade accepted');

        p25aOk(Assignments::grade($instA, $mainSubmission1, '70', 'جيد'), 'grade 70');
        p25aOk(Assignments::grade($instA, $mainSubmission2, '80', 'أفضل'), 'grade 80');
        $item = null;
        $list = p25aOk(Assignments::studentList($student1), 'student list');
        foreach ($list['items'] as $it) {
            if ((int) $it['id'] === $mainId) $item = $it;
        }
        p25aExpect($item !== null && (float) $item['best_score'] === 80.0 && $item['workflow_status'] === 'reviewed', 'best score/workflow wrong');
        p25aExpect((int) $item['attempt_count'] === 2, 'attempt history lost');

        $delGraded = Assignments::deleteSubmission($student1, $mainSubmission2);
        p25aExpect(($delGraded['ok'] ?? null) === false && ($delGraded['errors']['submission'] ?? '') === 'graded_locked', 'graded latest could be deleted');
        $delFirst = Assignments::deleteSubmission($student1, $mainSubmission1);
        p25aExpect(($delFirst['ok'] ?? null) === false && ($delFirst['errors']['submission'] ?? '') === 'not_latest', 'old attempt could be deleted');

        // textOnly has allow_resubmission=0 and latest status submitted -> delete locked
        p25aExpect($textAttempt2 > 0, 'fixture text retry missing');
        $locked = Assignments::deleteSubmission($student1, $textAttempt2);
        p25aExpect(($locked['ok'] ?? null) === false && ($locked['errors']['submission'] ?? '') === 'locked', 'single-attempt ungraded delete allowed');
        return 'grades 70/80 best 80; transitions and delete guards hold';
    });

    p25aCheck('review request deletion removes its files then allows resubmission', function () use ($instA, $student2, $mainId, $suffix, &$assignmentIds) {
        $created = p25aOk(p25aAssign($instA, (int) DB::scalar('SELECT course_id FROM nv_assignments WHERE id = ?', [$mainId]), 'حذف وإعادة ' . $suffix, [
            'max_attempts' => '3', 'allow_resubmission' => '1',
        ]), 'create delete assignment');
        $id = (int) $created['id'];
        $assignmentIds[] = $id;
        $pdf = p25aTemp('pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        $sub = p25aOk(Assignments::submit($student2, $id, [p25aUpload($pdf, 'draft.pdf', 'application/pdf')], []), 'submit for deletion');
        $path = (string) DB::scalar('SELECT path FROM nv_assignment_files WHERE submission_id = ?', [(int) $sub['id']]);
        p25aExpect($path !== '' && SubmissionMedia::absolutePath($path) !== null, 'uploaded file missing before delete');

        p25aOk(Assignments::deleteSubmission($student2, (int) $sub['id']), 'delete ungraded latest');
        p25aExpect(DB::fetch('SELECT id FROM nv_assignment_submissions WHERE id = ?', [(int) $sub['id']]) === null, 'submission row remains');
        p25aExpect(SubmissionMedia::absolutePath($path) === null, 'submission file remains after delete');
        $again = p25aOk(Assignments::submit($student2, $id, [], ['text_answer' => 'بعد الحذف']), 'submit after delete');
        p25aExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions WHERE assignment_id = ? AND user_id = ?', [$id, $student2]) === 1, 'attempt number did not reset');
        return 'row + file removed, resubmission works';
    });

    p25aCheck('instructor/admin list scopes ownership and computes review/late counts + filters', function () use ($adminId, $instA, $instB, $courseA, $courseB, $mainId, $lateAllowId, $suffix, &$courseBAssignmentId, &$draftId, &$assignmentIds) {
        $bCreated = p25aOk(p25aAssign($instB, $courseB, 'واجب كورس ب ' . $suffix, []), 'instructor B create course B');
        $courseBAssignmentId = (int) $bCreated['id'];
        $assignmentIds[] = $courseBAssignmentId;

        $draft = p25aOk(p25aAssign($instA, $courseA, 'واجب مسودة ' . $suffix, ['is_published' => '0']), 'create draft');
        $draftId = (int) $draft['id'];
        $assignmentIds[] = $draftId;

        $listA = p25aOk(Assignments::adminList($instA), 'instructor A list');
        $idsA = array_map(static fn ($i) => (int) $i['id'], $listA['items']);
        p25aExpect(in_array($mainId, $idsA, true), 'owner main missing');
        p25aExpect(!in_array($courseBAssignmentId, $idsA, true), 'course B assignment leaked to instructor A');

        $listB = p25aOk(Assignments::adminList($instB), 'instructor B list');
        $idsB = array_map(static fn ($i) => (int) $i['id'], $listB['items']);
        p25aExpect(in_array($courseBAssignmentId, $idsB, true) && !in_array($mainId, $idsB, true), 'instructor B list scope wrong');

        $adminList = p25aOk(Assignments::adminList($adminId), 'admin list');
        $idsAll = array_map(static fn ($i) => (int) $i['id'], $adminList['items']);
        p25aExpect(in_array($mainId, $idsAll, true) && in_array($courseBAssignmentId, $idsAll, true), 'admin list incomplete');

        $find = static function (array $items, int $id): ?array {
            foreach ($items as $item) {
                if ((int) $item['id'] === $id) return $item;
            }
            return null;
        };
        $mainItem = $find($listA['items'], $mainId);
        p25aExpect($mainItem !== null && (int) $mainItem['pending_count'] === 0, 'graded main pending count wrong');
        $lateItem = $find($listA['items'], $lateAllowId);
        p25aExpect($lateItem !== null && (int) $lateItem['late_count'] >= 1, 'late count missing');
        $filteredLate = p25aOk(Assignments::adminList($instA, ['course_id' => $courseA, 'state' => 'late']), 'late filter');
        $lateIds = array_map(static fn ($i) => (int) $i['id'], $filteredLate['items']);
        p25aExpect(in_array($lateAllowId, $lateIds, true) && !in_array($mainId, $lateIds, true), 'late filter wrong');

        $pending = p25aOk(Assignments::adminList($instA, ['state' => 'unreviewed']), 'unreviewed filter');
        $pendingIds = array_map(static fn ($i) => (int) $i['id'], $pending['items']);
        p25aExpect(in_array($lateAllowId, $pendingIds, true), 'late submission not pending review');

        $search = p25aOk(Assignments::adminList($instA, ['q' => 'واجب كورس ب ' . $suffix]), 'search foreign');
        p25aExpect($search['items'] === [], 'search leaked course B');
        $searchOwn = p25aOk(Assignments::adminList($instA, ['q' => 'واجب محدث ' . $suffix]), 'search own');
        p25aExpect(count($searchOwn['items']) === 1 && (int) $searchOwn['items'][0]['id'] === $mainId, 'search own failed');
        return 'scope + late/unreviewed/search filters verified';
    });

    p25aCheck('course player data isolates courses, excludes drafts and counts incomplete', function () use ($student1, $student2, $outsider, $courseA, $courseB, $mainId, $lessonA2, $lateAllowId) {
        $stateA = p25aOk(Assignments::forCourseStudent($student1, $courseA), 'student1 course A');
        $idsA = array_map(static fn ($i) => (int) $i['id'], $stateA['items']);
        p25aExpect(in_array($mainId, $idsA, true) && in_array($lateAllowId, $idsA, true), 'course A published items missing');
        p25aExpect(!in_array((int) DB::scalar('SELECT id FROM nv_assignments WHERE course_id = ? AND is_published = 0 LIMIT 1', [$courseA]), $idsA, true), 'draft leaked into player block');
        $bItems = p25aOk(Assignments::forCourseStudent($student1, $courseB), 'student1 course B');
        $idsB = array_map(static fn ($i) => (int) $i['id'], $bItems['items']);
        p25aExpect(in_array((int) DB::scalar('SELECT id FROM nv_assignments WHERE course_id = ? AND title_ar LIKE ?', [$courseB, 'واجب كورس ب ' . '%']), $idsB, true), 'course B item missing');
        foreach ($stateA['items'] as $item) {
            p25aExpect((int) $item['course_id'] === $courseA, 'foreign course item in course A block');
        }
        $linked = null;
        foreach ($stateA['items'] as $item) {
            if ((int) $item['id'] === $mainId) $linked = $item;
        }
        p25aExpect($linked !== null && (int) $linked['lesson_id'] === $lessonA2, 'linked lesson missing in player block data');
        p25aExpect((int) $stateA['total_count'] === count($stateA['items']), 'total_count mismatch');
        p25aExpect($stateA['incomplete_count'] >= 1, 'incomplete count does not count resubmission_requested/unstarted');
        p25aExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_submissions s INNER JOIN nv_assignments a ON a.id = s.assignment_id WHERE a.id = ?', [$mainId]) >= 2, 'fixture main attempts missing');

        $stranger = p25aOk(Assignments::forCourseStudent($outsider, $courseA), 'outsider course block');
        p25aExpect($stranger['enrolled'] === false && $stranger['items'] === [] && (int) $stranger['total_count'] === 0, 'outsider received assignments');

        $state2 = p25aOk(Assignments::forCourseStudent($student2, $courseA), 'student2 course block');
        $foundLate = null;
        foreach ($state2['items'] as $item) {
            if ((int) $item['id'] === $lateAllowId) $foundLate = $item;
        }
        p25aExpect($foundLate !== null && $foundLate['workflow_status'] === 'late', 'late item missing from player data');
        return 'course isolation + linked lesson + incomplete count';
    });

    p25aCheck('deleting an assignment cascades resources and stored files', function () use ($instA, $student2, $mainId, &$assignmentIds) {
        // create disposable assignment with resource and submission file
        $courseId = (int) DB::scalar('SELECT course_id FROM nv_assignments WHERE id = ?', [$mainId]);
        $res = p25aTemp('txt', 'resource to delete');
        $created = p25aOk(Assignments::create($instA, [
            'course_id' => (string) $courseId,
            'title_ar' => 'حذف كامل ' . bin2hex(random_bytes(3)),
            'instructions_ar' => '',
            'allowed_types' => ['pdf'],
            'max_file_mb' => '1',
            'max_attempts' => '2',
            'late_policy' => 'block',
            'allow_text' => '1',
            'allow_files' => '1',
            'allow_links' => '0',
            'max_score' => '100',
            'deadline_preset' => 'none',
            'is_published' => '1',
        ], [p25aUpload($res, 'r.txt', 'text/plain')]), 'create delete cascade');
        $id = (int) $created['id'];
        $assignmentIds[] = $id;
        $pdf = p25aTemp('pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        p25aOk(Assignments::submit($student2, $id, [p25aUpload($pdf, 'a.pdf', 'application/pdf')], []), 'submit before assignment delete');
        $resPath = (string) DB::scalar('SELECT path FROM nv_assignment_resources WHERE assignment_id = ?', [$id]);
        $subPath = (string) DB::scalar(
            'SELECT f.path FROM nv_assignment_files f INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id WHERE s.assignment_id = ? LIMIT 1',
            [$id]
        );
        p25aExpect($resPath !== '' && $subPath !== '', 'fixture paths missing');
        p25aOk(Assignments::delete($instA, $id), 'delete assignment');
        p25aExpect(DB::fetch('SELECT id FROM nv_assignments WHERE id = ?', [$id]) === null, 'assignment remains');
        p25aExpect(SubmissionMedia::absolutePath($resPath) === null, 'resource file remains');
        p25aExpect(SubmissionMedia::absolutePath($subPath) === null, 'submission file remains');
        p25aExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_assignment_resources WHERE assignment_id = ?', [$id]) === 0, 'resource rows remain');
        return 'rows + stored files removed';
    });
} finally {
    // stored files for all fixture assignments
    foreach ($assignmentIds as $assignmentId) {
        try {
            foreach (DB::fetchAll('SELECT path FROM nv_assignment_resources WHERE assignment_id = ?', [$assignmentId]) as $row) {
                SubmissionMedia::deleteStored((string) $row['path']);
            }
            foreach (DB::fetchAll(
                'SELECT f.path FROM nv_assignment_files f INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id WHERE s.assignment_id = ?',
                [$assignmentId]
            ) as $row) {
                SubmissionMedia::deleteStored((string) $row['path']);
            }
        } catch (Throwable $e) {
        }
    }
    foreach ($courseIds as $courseId) {
        try {
            $rows = DB::fetchAll(
                'SELECT f.path FROM nv_assignment_files f
                 INNER JOIN nv_assignment_submissions s ON s.id = f.submission_id
                 INNER JOIN nv_assignments a ON a.id = s.assignment_id
                 WHERE a.course_id = ?',
                [$courseId]
            );
            foreach ($rows as $row) SubmissionMedia::deleteStored((string) $row['path']);
            $resourceRows = DB::fetchAll(
                'SELECT r.path FROM nv_assignment_resources r
                 INNER JOIN nv_assignments a ON a.id = r.assignment_id
                 WHERE a.course_id = ?',
                [$courseId]
            );
            foreach ($resourceRows as $row) SubmissionMedia::deleteStored((string) $row['path']);
        } catch (Throwable $e) {
        }
    }
    try {
        DB::execute("DELETE FROM nv_activity_log WHERE target_type = 'assignment' AND actor_user_id IN (" . implode(',', array_fill(0, count($userIds), '?')) . ')', $userIds);
    } catch (Throwable $e) {
    }
    try {
        DB::execute('DELETE FROM nv_notifications WHERE user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')', $userIds);
    } catch (Throwable $e) {
    }
        foreach ($courseIds as $courseId) {
        try {
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$courseId]);
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
        } catch (Throwable $e) {
        }
    }
    foreach ($assignmentIds as $assignmentId) {
        foreach ($userIds as $uid) {
            @rmdir(NV_BASE_PATH . '/storage/private/uploads/submissions/' . $assignmentId . '/' . $uid);
            @rmdir(NV_BASE_PATH . '/storage/private/uploads/resources/' . $assignmentId . '/' . $uid);
        }
        @rmdir(NV_BASE_PATH . '/storage/private/uploads/submissions/' . $assignmentId);
        @rmdir(NV_BASE_PATH . '/storage/private/uploads/resources/' . $assignmentId);
    }
    try {
        DB::execute('DELETE FROM nv_users WHERE id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')', $userIds);
    } catch (Throwable $e) {
    }
    foreach ($tempFiles as $temp) {
        if (is_file($temp)) @unlink($temp);
    }
}

$passed = 0;
$failed = 0;
echo PHP_EOL . 'Novavix Academy — Phase 25.6 assignments workspace suite' . PHP_EOL;
echo str_repeat('-', 72) . PHP_EOL;
foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'] . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '');
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'];
    }
    echo PHP_EOL;
}
echo str_repeat('-', 72) . PHP_EOL;
echo 'Phase 25.6: ' . $passed . ' passed, ' . $failed . ' failed.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
