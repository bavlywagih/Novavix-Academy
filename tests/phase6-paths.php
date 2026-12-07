<?php

declare(strict_types=1);

/**
 * Phase 6 — learning-path services: AdminLearningPaths (create/update/status,
 * course linking/reordering) and PathCatalog (public visibility, filters,
 * derived counts/durations, details).
 * Run: php tests/phase6-paths.php
 *
 * Runs only against the isolated *_test database. Fixtures use the
 * phase6.paths.* e-mail prefix and p6path- slug prefix and are removed
 * afterwards, including their learning_path audit rows.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Core\Locale;
use App\Services\AdminCourseCategories;
use App\Services\AdminCourses;
use App\Services\AdminLearningPaths;
use App\Services\CourseMedia;
use App\Services\PathCatalog;

$results = [];

function p6Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p6Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed> $result
 */
function p6ExpectOk(array $result, string $context): void
{
    p6Expect(
        ($result['ok'] ?? null) === true,
        $context . ' expected ok, got ' . json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
    );
}

function p6RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p6Expect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function p6CreateUser(int $roleId, string $first, string $last, string $status, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [
            $roleId,
            $first,
            $last,
            $email,
            '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
            $status,
        ]
    );

    return DB::lastInsertId();
}

function p6Session(int $userId): void
{
    $row = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$userId]);
    p6Expect($row !== null, 'fixture actor #' . $userId . ' missing');

    $_SESSION['auth_user_id']         = (int) $row['id'];
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function p6CourseInput(string $slug, array $overrides = []): array
{
    return array_merge([
        'title_ar'       => 'كورس ' . $slug,
        'title_en'       => 'Course ' . $slug,
        'slug'           => $slug,
        'summary_ar'     => 'ملخص',
        'summary_en'     => 'Summary',
        'description_ar' => 'وصف',
        'description_en' => 'Description',
        'level'          => 'beginner',
        'duration'       => '3 hours',
        'price'          => '0',
        'discount_price' => '',
        'is_free'        => '1',
        'is_featured'    => '',
        'status'         => 'draft',
        'sort_order'     => '0',
        'category_ids'   => [],
    ], $overrides);
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function p6PathInput(string $slug, array $overrides = []): array
{
    return array_merge([
        'title_ar'           => 'مسار ' . $slug,
        'title_en'           => 'Path ' . $slug,
        'slug'               => $slug,
        'summary_ar'         => 'ملخص المسار',
        'summary_en'         => 'Path summary',
        'description_ar'     => 'وصف المسار',
        'description_en'     => 'Path description',
        'level'              => 'beginner',
        'estimated_duration' => '',
        'category_id'        => '',
        'sort_order'         => '0',
        'status'             => 'draft',
    ], $overrides);
}

function p6AddLesson(int $courseId, int $seconds, bool $visible): void
{
    static $cache = [];

    $sectionId = $cache[$courseId] ?? 0;

    if ($sectionId === 0) {
        DB::execute(
            'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order)
             VALUES (?, ?, ?, ?)',
            [$courseId, 'القسم', 'Section', 0]
        );
        $sectionId = DB::lastInsertId();
        $cache[$courseId] = $sectionId;
    }

    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, title_en, content_type, duration_seconds, is_visible)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$courseId, $sectionId, 'الدرس', 'Lesson', 'text', $seconds, $visible ? 1 : 0]
    );
}

/**
 * @return array<int, array<string, mixed>>
 */
function p6Audit(int $pathId): array
{
    return DB::fetchAll(
        "SELECT * FROM nv_activity_log WHERE target_type = 'learning_path' AND target_id = ? ORDER BY id ASC",
        [$pathId]
    );
}

/**
 * @param array<string, mixed> $result
 * @return array<int, int>
 */
function p6Ids(array $result): array
{
    return array_map(static fn (array $item): int => (int) $item['id'], $result['items']);
}

// ------------------------------------------------------------------ fixtures

$suffix    = bin2hex(random_bytes(5));
$token     = 'p6t' . $suffix;
$marker    = 'p6sum' . $suffix;
$descMark  = 'p6desc' . $suffix;
$slugBase  = 'p6path-' . $suffix . '-';
$emailBase = 'phase6.paths.' . $suffix . '.';

$adminRoleId      = p6RoleId('admin');
$instructorRoleId = p6RoleId('instructor');
$studentRoleId    = p6RoleId('student');

$adminId      = p6CreateUser($adminRoleId, 'Phase6', 'Admin', 'active', $emailBase . 'admin@novavix.test');
$instructorId = p6CreateUser($instructorRoleId, 'Sara', 'Hassan', 'active', $emailBase . 'instructor@novavix.test');
$studentId    = p6CreateUser($studentRoleId, 'Phase6', 'Student', 'active', $emailBase . 'student@novavix.test');

p6Session($adminId);
Locale::set('ar');

$catA = $catB = $catOff = 0;
$pathA = $pathB = $pathDraft = $pathArchived = $pathEmpty = $pathOnlyDraft = 0;
$c1 = $c2 = $c3 = $cDraft = $cArchived = 0;

try {
    $createCategory = static function (string $slug, string $titleEn, int $sort, bool $active): int {
        $result = AdminCourseCategories::create($_SESSION['auth_user_id'], [
            'slug'           => $slug,
            'title_ar'       => 'تصنيف ' . $slug,
            'title_en'       => $titleEn,
            'description_ar' => '',
            'description_en' => '',
            'icon'           => 'code',
            'sort_order'     => (string) $sort,
            'is_active'      => $active ? '1' : '',
        ]);
        p6ExpectOk($result, 'category create ' . $slug);

        return (int) ($result['id'] ?? 0);
    };

    $catA   = $createCategory($slugBase . 'cat-a', 'Zephyr ' . $token . ' A', 10, true);
    $catB   = $createCategory($slugBase . 'cat-b', 'Zephyr ' . $token . ' B', 20, true);
    $catOff = $createCategory($slugBase . 'cat-off', 'Hidden ' . $token, 30, false);
    $createCategory($slugBase . 'cat-unused', 'Unused ' . $token, 40, true);

    $createCourse = static function (string $slug, array $overrides): int {
        $result = AdminCourses::create($_SESSION['auth_user_id'], p6CourseInput($slug, $overrides));
        p6ExpectOk($result, 'course create ' . $slug);

        return (int) ($result['id'] ?? 0);
    };

    $c1 = $createCourse($slugBase . 'c1', [
        'title_ar' => 'دورة ألفا ' . $token,
        'title_en' => 'Zephyr Alpha ' . $token,
        'level'    => 'beginner',
        'status'   => 'published',
    ]);
    $c2 = $createCourse($slugBase . 'c2', [
        'title_ar' => 'دورة بيتا ' . $token,
        'title_en' => 'Zephyr Beta ' . $token,
        'level'    => 'advanced',
        'status'   => 'published',
    ]);
    $c3 = $createCourse($slugBase . 'c3', [
        'title_ar' => 'دورة جاما ' . $token,
        'title_en' => 'Zephyr Gamma ' . $token,
        'status'   => 'published',
    ]);
    $cDraft = $createCourse($slugBase . 'cdraft', [
        'title_ar' => 'مسودة ' . $token,
        'title_en' => 'Zephyr Draft ' . $token,
        'status'   => 'draft',
    ]);
    $cArchived = $createCourse($slugBase . 'carch', [
        'title_ar' => 'مؤرشف ' . $token,
        'title_en' => 'Zephyr Archived ' . $token,
        'status'   => 'archived',
    ]);

    // c1: visible 30 min + hidden 2h (hidden never counts); c2: 1h; c3: 10 min.
    p6AddLesson($c1, 1800, true);
    p6AddLesson($c1, 7200, false);
    p6AddLesson($c2, 3600, true);
    p6AddLesson($c3, 600, true);

    // ------------------------------------------------------------ validation

    p6Check('path validation reports every malformed field', function () use ($slugBase) {
        $missing = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'v1', ['title_ar' => '']));
        p6Expect(($missing['ok'] ?? null) === false && ($missing['reason'] ?? '') === 'validation', 'missing title');
        p6Expect(isset($missing['errors']['title_ar']), 'title_ar error missing');

        $badSlug = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput('Bad Slug'));
        p6Expect(isset($badSlug['errors']['slug']) && $badSlug['errors']['slug'] === 'slug_format', 'slug format');

        $badLevel = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'v3', ['level' => 'wizard']));
        p6Expect(isset($badLevel['errors']['level']), 'level error missing');

        $badStatus = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'v4', ['status' => 'weird']));
        p6Expect(isset($badStatus['errors']['status']), 'status error missing');

        $badSort = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'v5', ['sort_order' => '12x']));
        p6Expect(isset($badSort['errors']['sort_order']) && $badSort['errors']['sort_order'] === 'invalid_order', 'sort error');

        $badCat = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'v6', ['category_id' => '999999999']));
        p6Expect(isset($badCat['errors']['category_id']), 'category error missing');

        $longEstimate = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'v7', [
            'estimated_duration' => str_repeat('x', 61),
        ]));
        p6Expect(isset($longEstimate['errors']['estimated_duration']), 'estimate length error');

        p6Expect(
            (int) DB::scalar("SELECT COUNT(*) FROM nv_learning_paths WHERE slug LIKE 'p6path-%'") === 0,
            'invalid creation stored a row'
        );

        return '6 cases';
    });

    // ---------------------------------------------------------------- create

    p6Check('creating paths stores editorial fields, localized labels and audit', function () use ($slugBase, $token, $marker, $descMark, $catA, $catB, $c3, &$pathA, &$pathB) {
        $result = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'a', [
            'title_ar'           => 'أساسيات الويب ' . $token,
            'title_en'           => 'Web Foundations ' . $token,
            'summary_ar'         => 'ملخص المسار',
            'summary_en'         => 'Path summary',
            'description_ar'     => 'وصف ' . $descMark . ' تفصيلي',
            'description_en'     => 'Detailed ' . $token . ' description',
            'level'              => 'intermediate',
            'category_id'        => (string) $catA,
            'sort_order'         => '10',
            'status'             => 'published',
        ]));
        p6ExpectOk($result, 'create path A');
        $pathA = (int) ($result['id'] ?? 0);
        p6Expect($pathA > 0, 'path A id');

        $found = AdminLearningPaths::find($_SESSION['auth_user_id'], $pathA);
        p6ExpectOk($found, 'find path A');
        $path = $found['path'];
        p6Expect($path['title'] === 'أساسيات الويب ' . $token, 'localized ar title');
        p6Expect($path['level'] === 'intermediate', 'level');
        p6Expect($path['status'] === 'published', 'status');
        p6Expect($path['status_tone'] === 'ok', 'status tone');
        p6Expect($path['toggle_action'] === 'draft', 'toggle action');
        p6Expect($path['category_id'] === $catA && $path['category_title'] !== '', 'category');
        p6Expect($path['sort_order'] === 10, 'sort order');
        p6Expect($path['image_url'] === '', 'no image should not have a URL');
        p6Expect($path['courses_count'] === 0 && $path['published_courses_count'] === 0, 'initial counts');

        $audit = p6Audit($pathA);
        p6Expect(count($audit) === 1, 'create audit rows ' . count($audit));
        p6Expect((string) $audit[0]['action'] === 'learning_path.create', 'create action ' . $audit[0]['action']);
        $meta = json_decode((string) $audit[0]['metadata'], true);
        p6Expect(is_array($meta) && in_array('title_ar', $meta['fields'] ?? [], true), 'create audit fields');

        Locale::set('en');
        $foundEn = AdminLearningPaths::find($_SESSION['auth_user_id'], $pathA);
        p6Expect($foundEn['path']['title'] === 'Web Foundations ' . $token, 'localized en title');
        Locale::set('ar');

        $resultB = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'b', [
            'title_ar'           => 'مسارات المبتدئين ' . $token,
            'title_en'           => 'Beginner Tracks ' . $token,
            'summary_en'         => 'Summary ' . $marker . ' entry point',
            'estimated_duration' => '6 أسابيع',
            'category_id'        => (string) $catB,
            'sort_order'         => '5',
            'status'             => 'published',
        ]));
        p6ExpectOk($resultB, 'create path B');
        $pathB = (int) ($resultB['id'] ?? 0);
        p6ExpectOk(AdminLearningPaths::addCourses($_SESSION['auth_user_id'], $pathB, [$c3]), 'link c3 to B');

        return 'ids ' . $pathA . ',' . $pathB;
    });

    p6Check('a duplicate slug is refused on create and update', function () use ($slugBase, $pathB, $pathA) {
        $dupe = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'b'));
        p6Expect(($dupe['ok'] ?? null) === false, 'duplicate create accepted');
        p6Expect(isset($dupe['errors']['slug']) && $dupe['errors']['slug'] === 'slug_taken', 'duplicate create error');

        $found = AdminLearningPaths::find($_SESSION['auth_user_id'], $pathA);
        $input = p6PathInput($slugBase . 'b', [
            'title_ar'    => $found['path']['title_ar'],
            'title_en'    => $found['path']['title_en'],
            'category_id' => (string) $found['path']['category_id'],
            'level'       => $found['path']['level'],
            'status'      => $found['path']['status'],
            'sort_order'  => (string) $found['path']['sort_order'],
        ]);
        $renamed = AdminLearningPaths::update($_SESSION['auth_user_id'], $pathA, $input);
        p6Expect(($renamed['ok'] ?? null) === false && isset($renamed['errors']['slug']), 'duplicate update accepted');

        p6Expect(
            (string) DB::scalar('SELECT slug FROM nv_learning_paths WHERE id = ?', [$pathA]) === $slugBase . 'a',
            'duplicate update changed the slug'
        );
        p6Expect($pathB > 0, 'path B fixture');

        return 'ok';
    });

    // ---------------------------------------------------------------- update

    p6Check('an identical update is a no-op and a real change writes one audit row', function () use ($pathA, $slugBase, $token, $descMark) {
        $before = count(p6Audit($pathA));

        $input = p6PathInput($slugBase . 'a', [
            'title_ar'      => 'أساسيات الويب ' . $token,
            'title_en'      => 'Web Foundations ' . $token,
            'summary_ar'    => 'ملخص المسار',
            'summary_en'    => 'Path summary',
            'description_ar'=> 'وصف ' . $descMark . ' تفصيلي',
            'description_en'=> 'Detailed ' . $token . ' description',
            'level'         => 'intermediate',
            'sort_order'    => '10',
            'status'        => 'published',
        ]);
        $input['category_id'] = (string) (int) DB::scalar('SELECT category_id FROM nv_learning_paths WHERE id = ?', [$pathA]);

        $noop = AdminLearningPaths::update($_SESSION['auth_user_id'], $pathA, $input);
        p6ExpectOk($noop, 'no-op update');
        p6Expect(($noop['changed'] ?? null) === false, 'identical update reported a change');
        p6Expect(count(p6Audit($pathA)) === $before, 'no-op update wrote an audit row');

        $input['summary_en'] = 'Updated summary ' . $token;
        $changed = AdminLearningPaths::update($_SESSION['auth_user_id'], $pathA, $input);
        p6ExpectOk($changed, 'changed update');
        p6Expect(($changed['changed'] ?? null) === true, 'changed update reported no change');
        p6Expect(
            (string) DB::scalar('SELECT summary_en FROM nv_learning_paths WHERE id = ?', [$pathA]) === 'Updated summary ' . $token,
            'summary not stored'
        );

        $rows = p6Audit($pathA);
        p6Expect(count($rows) === $before + 1, 'update audit rows ' . count($rows));
        $meta = json_decode((string) end($rows)['metadata'], true);
        p6Expect(is_array($meta) && in_array('summary_en', $meta['fields'], true), 'update audit fields missing summary_en');

        return 'ok';
    });

    // ---------------------------------------------------------------- status

    p6Check('status transitions are audited and invalid or repeated values are handled', function () use ($pathA) {
        $before = count(p6Audit($pathA));

        $same = AdminLearningPaths::setStatus($_SESSION['auth_user_id'], $pathA, 'published');
        p6ExpectOk($same, 'same status');
        p6Expect(($same['changed'] ?? null) === false, 'same status reported a change');
        p6Expect(count(p6Audit($pathA)) === $before, 'same status wrote an audit row');

        $draft = AdminLearningPaths::setStatus($_SESSION['auth_user_id'], $pathA, 'draft');
        p6ExpectOk($draft, 'archive to draft');
        p6Expect(($draft['changed'] ?? null) === true, 'status change not reported');

        $rows = p6Audit($pathA);
        p6Expect(count($rows) === $before + 1, 'status audit rows');
        $meta = json_decode((string) end($rows)['metadata'], true);
        p6Expect(is_array($meta) && $meta['old_status'] === 'published' && $meta['new_status'] === 'draft', 'status audit metadata');

        $invalid = AdminLearningPaths::setStatus($_SESSION['auth_user_id'], $pathA, 'weird');
        p6Expect(($invalid['ok'] ?? null) === false && isset($invalid['errors']['status']), 'invalid status accepted');

        p6ExpectOk(AdminLearningPaths::setStatus($_SESSION['auth_user_id'], $pathA, 'published'), 'restore published');

        return 'ok';
    });

    // ----------------------------------------------------------- add courses

    p6Check('adding courses appends published links, ignores duplicates and rejects unpublished ids', function () use ($pathA, $c1, $c2, $c3, $cDraft, $cArchived) {
        $first = AdminLearningPaths::addCourses($_SESSION['auth_user_id'], $pathA, [$c1, $c2]);
        p6ExpectOk($first, 'add published courses');
        p6Expect(($first['added'] ?? 0) === 2, 'added count ' . ($first['added'] ?? 0));

        $rows = DB::fetchAll(
            'SELECT course_id, sort_order FROM nv_learning_path_courses WHERE path_id = ? ORDER BY sort_order ASC',
            [$pathA]
        );
        p6Expect(count($rows) === 2, 'pivot rows ' . count($rows));
        p6Expect((int) $rows[0]['sort_order'] === 1 && (int) $rows[1]['sort_order'] === 2, 'pivot order');

        $again = AdminLearningPaths::addCourses($_SESSION['auth_user_id'], $pathA, [$c2, $c1]);
        p6ExpectOk($again, 'duplicate add');
        p6Expect(($again['changed'] ?? null) === false && ($again['added'] ?? -1) === 0, 'duplicates were not ignored');

        $mixed = AdminLearningPaths::addCourses($_SESSION['auth_user_id'], $pathA, [$c3, $cDraft]);
        p6Expect(($mixed['ok'] ?? null) === false && isset($mixed['errors']['courses']), 'draft id accepted');
        p6Expect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_learning_path_courses WHERE path_id = ?', [$pathA]) === 2,
            'rejected batch partially linked'
        );

        $archived = AdminLearningPaths::addCourses($_SESSION['auth_user_id'], $pathA, [$cArchived]);
        p6Expect(($archived['ok'] ?? null) === false, 'archived id accepted');

        $scalar = AdminLearningPaths::addCourses($_SESSION['auth_user_id'], $pathA, $c1);
        p6Expect(($scalar['ok'] ?? null) === false, 'scalar id list accepted');

        $audit = p6Audit($pathA);
        $meta  = json_decode((string) end($audit)['metadata'], true);
        p6Expect(is_array($meta) && ($meta['fields'] ?? []) === ['courses'], 'add audit metadata');

        return 'ok';
    });

    p6Check('the picker lists linked courses and only addable published ones', function () use ($pathA, $c1, $c2, $c3, $cDraft, $cArchived) {
        $manage = AdminLearningPaths::manage($_SESSION['auth_user_id'], $pathA);
        p6ExpectOk($manage, 'manage path');

        $linkedIds = array_map(static fn (array $row): int => (int) $row['id'], $manage['linked']);
        sort($linkedIds);
        $expected = [$c1, $c2];
        sort($expected);
        p6Expect($linkedIds === $expected, 'linked ids ' . implode(',', $linkedIds));
        p6Expect($manage['path']['courses_count'] === 2, 'admin courses_count');

        $availableIds = array_map(static fn (array $row): int => (int) $row['id'], $manage['available']);
        p6Expect(in_array($c3, $availableIds, true), 'published c3 missing from available');
        p6Expect(!in_array($c1, $availableIds, true) && !in_array($c2, $availableIds, true), 'linked courses leaked into available');
        p6Expect(!in_array($cDraft, $availableIds, true) && !in_array($cArchived, $availableIds, true), 'unpublished leaked into available');

        $search = AdminLearningPaths::manage($_SESSION['auth_user_id'], $pathA, 'Gamma');
        $searchIds = array_map(static fn (array $row): int => (int) $row['id'], $search['available']);
        p6Expect($searchIds === [$c3], 'available search ' . implode(',', $searchIds));

        $missing = AdminLearningPaths::manage($_SESSION['auth_user_id'], 999999999);
        p6Expect(($missing['ok'] ?? null) === false && ($missing['reason'] ?? '') === 'not_found', 'manage missing path');

        return 'ok';
    });

    // --------------------------------------------------------------- reorder

    p6Check('reordering requires the exact linked set and persists one audit row', function () use ($pathA, $c1, $c2) {
        $before = count(p6Audit($pathA));

        $partial = AdminLearningPaths::reorderCourses($_SESSION['auth_user_id'], $pathA, [$c2]);
        p6Expect(($partial['ok'] ?? null) === false && isset($partial['errors']['order']), 'partial order accepted');

        $foreign = AdminLearningPaths::reorderCourses($_SESSION['auth_user_id'], $pathA, [$c1, 999999999]);
        p6Expect(($foreign['ok'] ?? null) === false, 'foreign order accepted');

        $ok = AdminLearningPaths::reorderCourses($_SESSION['auth_user_id'], $pathA, [$c2, $c1]);
        p6ExpectOk($ok, 'reorder');
        p6Expect(($ok['changed'] ?? null) === true, 'reorder not reported');

        $rows = DB::fetchAll(
            'SELECT course_id, sort_order FROM nv_learning_path_courses WHERE path_id = ? ORDER BY sort_order ASC',
            [$pathA]
        );
        p6Expect((int) $rows[0]['course_id'] === $c2 && (int) $rows[0]['sort_order'] === 1, 'first reordered row');
        p6Expect((int) $rows[1]['course_id'] === $c1 && (int) $rows[1]['sort_order'] === 2, 'second reordered row');

        $noop = AdminLearningPaths::reorderCourses($_SESSION['auth_user_id'], $pathA, [$c2, $c1]);
        p6ExpectOk($noop, 'reorder no-op');
        p6Expect(($noop['changed'] ?? null) === false, 'same order reported a change');

        $rowsAudit = p6Audit($pathA);
        p6Expect(count($rowsAudit) === $before + 1, 'reorder audit rows');
        $meta = json_decode((string) end($rowsAudit)['metadata'], true);
        p6Expect(is_array($meta) && ($meta['fields'] ?? []) === ['order'], 'reorder audit metadata');

        return 'ok';
    });

    // ------------------------------------------------------- public collection

    p6Check('public visibility hides draft, archived, empty and draft-only paths', function () use ($slugBase, $token, $pathA, $pathB, &$pathDraft, &$pathArchived, &$pathEmpty, &$pathOnlyDraft, $c1, $cDraft) {
        $resultDraft = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'draft', [
            'title_en' => 'Hidden draft ' . $token,
            'status'   => 'draft',
            'sort_order' => '1',
        ]));
        p6ExpectOk($resultDraft, 'create draft path');
        $pathDraft = (int) $resultDraft['id'];
        p6ExpectOk(AdminLearningPaths::addCourses($_SESSION['auth_user_id'], $pathDraft, [$c1]), 'link draft path');

        $resultArchived = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'arch', [
            'title_en' => 'Archived path ' . $token,
            'status'   => 'archived',
        ]));
        p6ExpectOk($resultArchived, 'create archived path');
        $pathArchived = (int) $resultArchived['id'];

        $resultEmpty = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'empty', [
            'title_en' => 'Empty path ' . $token,
            'status'   => 'published',
        ]));
        p6ExpectOk($resultEmpty, 'create empty path');
        $pathEmpty = (int) $resultEmpty['id'];

        $resultOnlyDraft = AdminLearningPaths::create($_SESSION['auth_user_id'], p6PathInput($slugBase . 'only-draft', [
            'title_en' => 'Draft only ' . $token,
            'status'   => 'published',
        ]));
        p6ExpectOk($resultOnlyDraft, 'create draft-only path');
        $pathOnlyDraft = (int) $resultOnlyDraft['id'];

        // Simulate a legacy link to an unpublished course (service refuses it).
        DB::execute(
            'INSERT INTO nv_learning_path_courses (path_id, course_id, sort_order) VALUES (?, ?, ?)',
            [$pathOnlyDraft, $cDraft, 1]
        );

        $page = PathCatalog::publicPaginate([]);
        p6ExpectOk($page, 'public paginate');
        $ids = p6Ids($page);
        sort($ids);
        $expected = [$pathA, $pathB];
        sort($expected);
        p6Expect($ids === $expected, 'visible ids ' . implode(',', $ids));
        p6Expect((int) $page['pagination']['total'] === 2, 'visible total ' . $page['pagination']['total']);

        $bySlug = PathCatalog::publicBySlug($slugBase . 'only-draft');
        p6Expect(($bySlug['ok'] ?? null) === false, 'draft-only path visible by slug');
        $draftBySlug = PathCatalog::publicBySlug($slugBase . 'draft');
        p6Expect(($draftBySlug['ok'] ?? null) === false, 'draft path visible by slug');

        $home = PathCatalog::home(3);
        $homeIds = array_map(static fn (array $row): int => (int) $row['id'], $home);
        p6Expect(count($homeIds) === 2 && !in_array($pathEmpty, $homeIds, true), 'home rail leaked an empty path');
        p6Expect(count(PathCatalog::home(1)) === 1, 'home limit 1');
        p6Expect(count(PathCatalog::home(99)) <= 6, 'home limit clamp');

        return '2 visible';
    });

    p6Check('public counts and durations derive from published courses and visible lessons', function () use ($pathA, $pathB, $slugBase) {
        $page = PathCatalog::publicPaginate([]);
        $map  = [];
        foreach ($page['items'] as $item) {
            $map[(int) $item['id']] = $item;
        }

        $a = $map[$pathA];
        p6Expect($a['courses_count'] === 2, 'path A count ' . $a['courses_count']);
        p6Expect($a['total_seconds'] === 5400, 'path A seconds ' . $a['total_seconds']);
        p6Expect($a['total_time'] === '1:30:00', 'path A total time ' . $a['total_time']);
        p6Expect($a['duration_label'] === '1:30:00', 'path A duration label ' . $a['duration_label']);
        p6Expect($a['level'] === 'intermediate' && $a['level_label'] !== '', 'path A level');
        p6Expect(is_array($a['category']) && $a['category']['slug'] === $slugBase . 'cat-a', 'path A category');
        p6Expect(str_starts_with($a['url'], url('paths/' . $slugBase . 'a')), 'path A url');

        $b = $map[$pathB];
        p6Expect($b['courses_count'] === 1, 'path B count ' . $b['courses_count']);
        p6Expect($b['total_seconds'] === 600, 'path B seconds ' . $b['total_seconds']);
        p6Expect($b['total_time'] === '10:00', 'path B total time ' . $b['total_time']);
        p6Expect($b['duration_label'] === '6 أسابيع', 'estimate fallback label ' . $b['duration_label']);

        return 'ok';
    });

    p6Check('categories only list active categories used by visible paths', function () use ($slugBase) {
        $cats = PathCatalog::categories();
        $map  = [];
        foreach ($cats as $row) {
            $map[$row['slug']] = $row;
        }

        p6Expect(isset($map[$slugBase . 'cat-a']), 'category A missing');
        p6Expect($map[$slugBase . 'cat-a']['paths_count'] === 1, 'category A count');
        p6Expect(isset($map[$slugBase . 'cat-b']) && $map[$slugBase . 'cat-b']['paths_count'] === 1, 'category B count');
        p6Expect(!isset($map[$slugBase . 'cat-unused']), 'unused active category must be absent');
        p6Expect(!isset($map[$slugBase . 'cat-off']), 'inactive category must be absent');

        return 'ok';
    });

    p6Check('search, level, category and sort filters follow the catalogue contract', function () use ($slugBase, $token, $marker, $descMark, $pathA, $pathB) {
        // Deterministic creation dates: A is newer, B has the smaller sort_order.
        DB::execute('UPDATE nv_learning_paths SET created_at = ? WHERE id = ?', ['2026-03-01 00:00:00', $pathA]);
        DB::execute('UPDATE nv_learning_paths SET created_at = ? WHERE id = ?', ['2026-02-01 00:00:00', $pathB]);

        $all = p6Ids(PathCatalog::publicPaginate([]));
        p6Expect($all === [$pathB, $pathA], 'default order ' . implode(',', $all));

        $newest = p6Ids(PathCatalog::publicPaginate(['sort' => 'newest']));
        p6Expect($newest === [$pathA, $pathB], 'newest order ' . implode(',', $newest));

        $title = p6Ids(PathCatalog::publicPaginate(['q' => $token]));
        sort($title);
        $expected = [$pathA, $pathB];
        sort($expected);
        p6Expect($title === $expected, 'title search ' . implode(',', $title));

        $summary = p6Ids(PathCatalog::publicPaginate(['q' => $marker]));
        p6Expect($summary === [$pathB], 'summary search ' . implode(',', $summary));

        $description = p6Ids(PathCatalog::publicPaginate(['q' => $descMark]));
        p6Expect($description === [$pathA], 'description search ' . implode(',', $description));

        $slugHit = p6Ids(PathCatalog::publicPaginate(['q' => $slugBase . 'b']));
        p6Expect($slugHit === [$pathB], 'slug search ' . implode(',', $slugHit));

        $level = p6Ids(PathCatalog::publicPaginate(['level' => 'intermediate']));
        p6Expect($level === [$pathA], 'level filter ' . implode(',', $level));

        $category = p6Ids(PathCatalog::publicPaginate(['category' => $slugBase . 'cat-b']));
        p6Expect($category === [$pathB], 'category filter ' . implode(',', $category));

        $unknownLevel = PathCatalog::publicPaginate(['level' => 'wizard']);
        p6Expect((int) $unknownLevel['pagination']['total'] === 2, 'unknown level must be ignored');

        $invalidCat = PathCatalog::publicPaginate(['category' => 'Not_A_Slug']);
        p6ExpectOk($invalidCat, 'invalid category');
        p6Expect($invalidCat['items'] === [] && (int) $invalidCat['pagination']['total'] === 0, 'invalid category must be empty');

        $page = PathCatalog::publicPaginate(['page' => 99]);
        p6Expect((int) $page['pagination']['page'] === 1, 'page clamp ' . $page['pagination']['page']);

        $long = PathCatalog::publicPaginate(['q' => str_repeat('z', 150)]);
        p6ExpectOk($long, 'long search');
        p6Expect((int) $long['pagination']['total'] === 0, 'long search must not match');

        return 'ok';
    });

    // -------------------------------------------------------------- detail

    p6Check('path details list published courses in roadmap order with duration data', function () use ($slugBase, $pathA, $c1, $c2, $token) {
        $detail = PathCatalog::publicBySlug($slugBase . 'a');
        p6ExpectOk($detail, 'detail A');
        p6Expect($detail['path']['title'] === 'أساسيات الويب ' . $token, 'detail title');
        p6Expect($detail['path']['courses_count'] === 2, 'detail count');

        $courseIds = array_map(static fn (array $card): int => (int) $card['id'], $detail['courses']);
        p6Expect($courseIds === [$c2, $c1], 'roadmap order ' . implode(',', $courseIds));
        foreach ($detail['courses'] as $card) {
            p6Expect(isset($card['title'], $card['url'], $card['level_label']), 'card fields missing');
        }

        $bad = PathCatalog::publicBySlug('Not_A_Slug');
        p6Expect(($bad['ok'] ?? null) === false, 'invalid slug accepted');

        return 'ok';
    });

    p6Check('unpublishing a linked course hides it and can hide the whole path', function () use ($pathA, $pathB, $c1, $c2, $c3, $slugBase) {
        DB::execute('UPDATE nv_courses SET status = ? WHERE id = ?', ['draft', $c2]);

        $detail = PathCatalog::publicBySlug($slugBase . 'a');
        p6ExpectOk($detail, 'detail after unpublish');
        p6Expect($detail['path']['courses_count'] === 1, 'count after unpublish ' . $detail['path']['courses_count']);
        p6Expect($detail['path']['total_seconds'] === 1800, 'seconds after unpublish ' . $detail['path']['total_seconds']);
        $ids = array_map(static fn (array $card): int => (int) $card['id'], $detail['courses']);
        p6Expect($ids === [$c1], 'draft course leaked into detail');

        DB::execute('UPDATE nv_courses SET status = ? WHERE id = ?', ['archived', $c1]);
        $hidden = PathCatalog::publicPaginate(['q' => $slugBase . 'a']);
        p6Expect(($hidden['ok'] ?? null) === true && $hidden['items'] === [], 'path with no published courses still visible');

        DB::execute('UPDATE nv_courses SET status = ? WHERE id = ?', ['published', $c1]);
        DB::execute('UPDATE nv_courses SET status = ? WHERE id = ?', ['published', $c2]);

        DB::execute('UPDATE nv_courses SET status = ? WHERE id = ?', ['draft', $c3]);
        $bGone = PathCatalog::publicPaginate(['q' => $slugBase . 'b']);
        p6Expect($bGone['items'] === [], 'path B stayed visible without published courses');
        DB::execute('UPDATE nv_courses SET status = ? WHERE id = ?', ['published', $c3]);

        $restored = PathCatalog::publicBySlug($slugBase . 'a');
        p6Expect($restored['path']['courses_count'] === 2, 'restore failed');

        return 'ok';
    });

    // ---------------------------------------------------------- remove/cover

    p6Check('removing a link is audited and safe to repeat', function () use ($pathA, $c2) {
        $removed = AdminLearningPaths::removeCourse($_SESSION['auth_user_id'], $pathA, $c2);
        p6ExpectOk($removed, 'remove linked course');
        p6Expect(($removed['changed'] ?? null) === true, 'remove not reported');
        p6Expect(
            (int) DB::scalar('SELECT COUNT(*) FROM nv_learning_path_courses WHERE path_id = ? AND course_id = ?', [$pathA, $c2]) === 0,
            'link survived remove'
        );

        $again = AdminLearningPaths::removeCourse($_SESSION['auth_user_id'], $pathA, $c2);
        p6ExpectOk($again, 'remove missing link');
        p6Expect(($again['changed'] ?? null) === false, 'missing link reported a change');

        $readd = AdminLearningPaths::addCourses($_SESSION['auth_user_id'], $pathA, [$c2]);
        p6ExpectOk($readd, 're-add course');

        return 'ok';
    });

    p6Check('path covers serve only when a stored file exists', function () use ($pathA, $pathDraft) {
        p6Expect(AdminLearningPaths::coverForServing($pathA, 0) === null, 'missing file served');

        $fake = 'paths/covers/' . str_repeat('a', 32) . '.webp';
        p6Expect(CourseMedia::isPathCoverPath($fake), 'fixture path not shaped like a cover');
        DB::execute('UPDATE nv_learning_paths SET image_path = ? WHERE id = ?', [$fake, $pathA]);
        p6Expect(AdminLearningPaths::coverForServing($pathA, 0) === null, 'nonexistent file served');
        DB::execute('UPDATE nv_learning_paths SET image_path = NULL WHERE id = ?', [$pathA]);

        p6Expect(AdminLearningPaths::coverForServing($pathDraft, 0) === null, 'draft path served without a file');

        return 'ok';
    });

    // ------------------------------------------------------------ permission

    p6Check('students and instructors cannot read or write learning paths', function () use ($studentId, $instructorId, $adminId, $slugBase) {
        foreach ([$studentId, $instructorId] as $actorId) {
            p6Session($actorId);

            $read = AdminLearningPaths::paginate($actorId);
            p6Expect(($read['ok'] ?? null) === false && ($read['reason'] ?? '') === 'forbidden', 'read allowed for actor ' . $actorId);

            $write = AdminLearningPaths::create($actorId, p6PathInput($slugBase . 'denied' . $actorId));
            p6Expect(($write['ok'] ?? null) === false && ($write['reason'] ?? '') === 'forbidden', 'write allowed for actor ' . $actorId);

            p6Expect(
                (int) DB::scalar('SELECT COUNT(*) FROM nv_learning_paths WHERE slug = ?', [$slugBase . 'denied' . $actorId]) === 0,
                'denied write stored a row'
            );
        }

        p6Session($adminId);

        return 'ok';
    });

    p6Check('find and status reject unknown ids', function () use ($adminId) {
        $missing = AdminLearningPaths::find($adminId, 999999999);
        p6Expect(($missing['ok'] ?? null) === false && ($missing['reason'] ?? '') === 'not_found', 'find unknown id');

        $missingStatus = AdminLearningPaths::setStatus($adminId, 999999999, 'draft');
        p6Expect(($missingStatus['ok'] ?? null) === false && ($missingStatus['reason'] ?? '') === 'not_found', 'status unknown id');

        return 'ok';
    });
} finally {
    $pathIds = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll("SELECT id FROM nv_learning_paths WHERE slug LIKE 'p6path-%'")
    );

    if ($pathIds !== []) {
        $placeholders = implode(',', array_fill(0, count($pathIds), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'learning_path' AND target_id IN (" . $placeholders . ')',
            $pathIds
        );
    }

    DB::execute("DELETE FROM nv_learning_paths WHERE slug LIKE 'p6path-%'");
    DB::execute("DELETE FROM nv_courses WHERE slug LIKE 'p6path-%'");
    DB::execute("DELETE FROM nv_course_categories WHERE slug LIKE 'p6path-%'");
    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase6.paths.%@novavix.test'");

    $_SESSION = [];
}

// -------------------------------------------------------------------- report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 6 learning-path test suite' . PHP_EOL;
echo str_repeat('-', 70) . PHP_EOL;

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

echo str_repeat('-', 70) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
