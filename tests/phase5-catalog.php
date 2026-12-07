<?php

declare(strict_types=1);

/**
 * Phase 5 — catalogue services: CourseCatalog, CourseCards, CourseCatalog
 * filters, view debounce and the category service used by the admin screens.
 * Run: php tests/phase5-catalog.php
 *
 * Runs only against the isolated *_test database. Fixtures use the
 * phase5.catalog.* e-mail prefix and p5cat- slug prefix and are removed
 * afterwards, including their audit rows.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Core\Locale;
use App\Services\AdminCourseCategories;
use App\Services\AdminCourses;
use App\Services\CourseCards;
use App\Services\CourseCatalog;

$results = [];

function p5Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p5Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed> $result
 */
function p5ExpectOk(array $result, string $context): void
{
    p5Expect(
        ($result['ok'] ?? null) === true,
        $context . ' expected ok, got ' . json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
    );
}

function p5RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p5Expect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function p5CreateUser(int $roleId, string $first, string $last, string $status, string $email): int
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

function p5Session(int $userId): void
{
    $row = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$userId]);
    p5Expect($row !== null, 'fixture actor #' . $userId . ' missing');

    $_SESSION['auth_user_id']         = (int) $row['id'];
    $_SESSION['auth_session_version'] = (int) $row['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function p5CourseInput(string $slug, array $overrides = []): array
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
        'price'          => '199',
        'discount_price' => '',
        'is_free'        => '',
        'is_featured'    => '',
        'status'         => 'draft',
        'sort_order'     => '0',
        'category_ids'   => [],
    ], $overrides);
}

function p5AddLesson(int $courseId, int $seconds, bool $visible): void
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
function p5AuditRows(int $courseId): array
{
    return DB::fetchAll(
        "SELECT * FROM nv_activity_log WHERE target_type = 'course' AND target_id = ? ORDER BY id ASC",
        [$courseId]
    );
}

// ------------------------------------------------------------------ fixtures

$suffix    = bin2hex(random_bytes(5));
$token     = 'p5t' . $suffix;
$slugBase  = 'p5cat-' . $suffix . '-';
$emailBase = 'phase5.catalog.' . $suffix . '.';

$adminRoleId      = p5RoleId('admin');
$instructorRoleId = p5RoleId('instructor');
$studentRoleId    = p5RoleId('student');

$baseline = CourseCatalog::stats();

$adminId = p5CreateUser($adminRoleId, 'Phase5', 'Admin', 'active', $emailBase . 'admin@novavix.test');
$instructorId = p5CreateUser($instructorRoleId, 'Sara', 'Hassan', 'active', $emailBase . 'instructor@novavix.test');
$studentId = p5CreateUser($studentRoleId, 'Phase5', 'Student', 'active', $emailBase . 'student@novavix.test');

p5Session($adminId);
Locale::set('ar');

$catOne = $catTwo = $catOff = $catTemp = 0;
$courseIds = [];

try {
    $createCategory = static function (string $slug, string $titleAr, string $titleEn, int $sort, bool $active): int {
        $result = AdminCourseCategories::create($_SESSION['auth_user_id'], [
            'slug'           => $slug,
            'title_ar'       => $titleAr,
            'title_en'       => $titleEn,
            'description_ar' => '',
            'description_en' => '',
            'icon'           => 'code',
            'sort_order'     => (string) $sort,
            'is_active'      => $active ? '1' : '',
        ]);
        p5ExpectOk($result, 'category create ' . $slug);

        return (int) ($result['id'] ?? 0);
    };

    $catOne = $createCategory($slugBase . 'one', 'تصنيف ' . $token, 'Zephyr ' . $token . ' One', 10, true);
    $catTwo = $createCategory($slugBase . 'two', 'تصنيف ' . $token . ' اثنان', 'Category ' . $token . ' Two', 20, true);
    $catOff = $createCategory($slugBase . 'off', 'تصنيف مغلق ' . $token, 'Hidden ' . $token, 30, false);
    $catTemp = $createCategory($slugBase . 'temp', 'مؤقت ' . $token, 'Temp ' . $token, 40, true);

    $createCourse = static function (string $slug, array $overrides) use (&$courseIds): int {
        $result = AdminCourses::create($_SESSION['auth_user_id'], p5CourseInput($slug, $overrides));
        p5ExpectOk($result, 'course create ' . $slug);
        $id = (int) ($result['id'] ?? 0);
        $courseIds[] = $id;

        return $id;
    };

    $alphaId = $createCourse($slugBase . 'alpha', [
        'title_ar'     => 'ألفا ' . $token,
        'title_en'     => 'Alpha ' . $token,
        'summary_ar'   => 'ملخص ألفا',
        'summary_en'   => 'Alpha summary',
        'is_free'      => '1',
        'is_featured'  => '1',
        'status'       => 'published',
        'sort_order'   => '5',
        'instructor_id'=> (string) $instructorId,
        'category_ids' => [$catOne, $catTwo],
    ]);

    $betaId = $createCourse($slugBase . 'beta', [
        'title_ar'     => 'بيتا ' . $token,
        'title_en'     => 'Beta ' . $token,
        'level'        => 'intermediate',
        'price'        => '500',
        'discount_price' => '400',
        'status'       => 'published',
        'sort_order'   => '30',
        'instructor_id'=> (string) $instructorId,
        'category_ids' => [$catTwo],
    ]);

    $gammaId = $createCourse($slugBase . 'gamma', [
        'title_ar'     => 'جاما ' . $token,
        'title_en'     => 'Gamma ' . $token,
        'level'        => 'advanced',
        'price'        => '300',
        'status'       => 'published',
        'sort_order'   => '10',
        'instructor_id'=> (string) $instructorId,
        'category_ids' => [$catOne],
    ]);

    $deltaId = $createCourse($slugBase . 'delta', [
        'title_ar'     => 'دلتا ' . $token,
        'title_en'     => 'Delta ' . $token,
        'price'        => '200',
        'status'       => 'published',
        'sort_order'   => '40',
        'instructor_id'=> (string) $instructorId,
        'category_ids' => [$catTwo],
    ]);

    $draftId = $createCourse($slugBase . 'draft', [
        'title_ar'     => 'مسودة ' . $token,
        'title_en'     => 'Draft ' . $token,
        'is_free'      => '1',
        'is_featured'  => '1',
        'status'       => 'draft',
        'sort_order'   => '1',
        'instructor_id'=> (string) $instructorId,
        'category_ids' => [$catOne],
    ]);

    $archivedId = $createCourse($slugBase . 'archived', [
        'title_ar'     => 'مؤرشف ' . $token,
        'title_en'     => 'Archived ' . $token,
        'status'       => 'archived',
        'category_ids' => [$catOne],
    ]);

    // Lessons: alpha 1 visible (30 min) + 1 hidden; beta 2 visible (160 min);
    // gamma 1 visible (10 min); delta 1 visible (333 min); draft hidden from all.
    p5AddLesson($alphaId, 1800, true);
    p5AddLesson($alphaId, 7200, false);
    p5AddLesson($betaId, 8000, true);
    p5AddLesson($betaId, 8000, true);
    p5AddLesson($gammaId, 600, true);
    p5AddLesson($deltaId, 20000, true);
    p5AddLesson($draftId, 300, true);

    DB::execute('UPDATE nv_courses SET views_count = ?, created_at = ? WHERE id = ?', [50, '2026-01-01 00:00:00', $alphaId]);
    DB::execute('UPDATE nv_courses SET views_count = ?, created_at = ? WHERE id = ?', [5, '2026-02-01 00:00:00', $betaId]);
    DB::execute('UPDATE nv_courses SET views_count = ?, created_at = ? WHERE id = ?', [100, '2026-03-01 00:00:00', $gammaId]);
    DB::execute('UPDATE nv_courses SET views_count = ?, created_at = ? WHERE id = ?', [1, '2025-12-01 00:00:00', $deltaId]);
    DB::execute('UPDATE nv_courses SET views_count = ? WHERE id = ?', [999, $draftId]);

    // Baseline values recorded before any fixture exists, so every assertion
    // below measures a delta instead of assuming an empty database.

    // ------------------------------------------------------- categories

    p5Check('categories are active, localized, ordered and count published courses', function () use ($slugBase, $token) {
        $rows = CourseCatalog::categories();
        $map  = [];

        foreach ($rows as $row) {
            $map[$row['slug']] = $row;
        }

        p5Expect(isset($map[$slugBase . 'one']), 'active category one missing');
        p5Expect(isset($map[$slugBase . 'two']), 'active category two missing');
        p5Expect(!isset($map[$slugBase . 'off']), 'inactive category must be hidden');
        p5Expect($map[$slugBase . 'one']['title'] === 'تصنيف ' . $token, 'unexpected category title: ' . $map[$slugBase . 'one']['title']);

        $slugs = array_column($rows, 'slug');
        p5Expect(array_search($slugBase . 'one', $slugs, true) < array_search($slugBase . 'two', $slugs, true), 'category order not respected');

        return count($rows) . ' active';
    });

    p5Check('category published counts ignore drafts, archives and other categories', function () use ($catOne, $catTwo, $slugBase) {
        $map = [];
        foreach (CourseCatalog::categories() as $row) {
            $map[$row['slug']] = $row;
        }

        p5Expect($map[$slugBase . 'one']['courses_count'] === 2, 'one should hold alpha + gamma, got ' . $map[$slugBase . 'one']['courses_count']);
        p5Expect($map[$slugBase . 'two']['courses_count'] === 3, 'two should hold alpha + beta + delta, got ' . $map[$slugBase . 'two']['courses_count']);

        return 'ok';
    });

    // ------------------------------------------------------------- rails

    p5Check('the featured rail only carries published featured courses', function () use ($alphaId, $draftId) {
        $ids = array_map(static fn (array $row): int => (int) $row['id'], CourseCatalog::rail('featured', 12));

        p5Expect(in_array($alphaId, $ids, true), 'featured alpha missing');
        p5Expect(!in_array($draftId, $ids, true), 'draft featured course leaked');

        foreach (CourseCatalog::rail('featured', 12) as $row) {
            p5Expect((int) $row['is_featured'] === 1 && $row['status'] === 'published', 'rail row not published+featured');
        }

        return count($ids) . ' rows';
    });

    p5Check('the free rail only carries published free courses', function () use ($alphaId, $draftId) {
        $ids = array_map(static fn (array $row): int => (int) $row['id'], CourseCatalog::rail('free', 12));

        p5Expect(in_array($alphaId, $ids, true), 'free alpha missing');
        p5Expect(!in_array($draftId, $ids, true), 'draft free course leaked');
        foreach (CourseCatalog::rail('free', 12) as $row) {
            p5Expect($row['status'] === 'published' && (int) $row['is_free'] === 1, 'free rail row invalid');
        }

        return 'ok';
    });

    p5Check('the newest rail orders by creation date and the views rail by counter', function () use ($alphaId, $betaId, $gammaId, $deltaId) {
        $newest = array_map(static fn (array $row): int => (int) $row['id'], CourseCatalog::rail('newest', 12));
        $views  = array_map(static fn (array $row): int => (int) $row['id'], CourseCatalog::rail('views', 12));

        $subset = static fn (array $ids): array => array_values(array_intersect($ids, [$alphaId, $betaId, $gammaId, $deltaId]));

        p5Expect($subset($newest) === [$gammaId, $betaId, $alphaId, $deltaId], 'newest order wrong: ' . implode(',', $subset($newest)));
        p5Expect($subset($views) === [$gammaId, $alphaId, $betaId, $deltaId], 'views order wrong: ' . implode(',', $subset($views)));

        return 'ok';
    });

    p5Check('an unknown rail mode is empty and the limit is clamped', function () {
        p5Expect(CourseCatalog::rail('unknown', 4) === [], 'unknown mode must be empty');
        p5Expect(count(CourseCatalog::rail('newest', 1)) === 1, 'limit 1 not applied');
        p5Expect(count(CourseCatalog::rail('newest', 999)) <= 12, 'limit upper clamp not applied');

        return 'ok';
    });

    // ------------------------------------------------------------- stats

    p5Check('stats count published courses, visible lessons, active people and views', function () use ($baseline) {
        $stats = CourseCatalog::stats();

        p5Expect($stats['courses'] === $baseline['courses'] + 4, 'courses delta ' . ($stats['courses'] - $baseline['courses']));
        p5Expect($stats['lessons'] === $baseline['lessons'] + 5, 'lessons delta ' . ($stats['lessons'] - $baseline['lessons']));
        p5Expect($stats['views'] === $baseline['views'] + 156, 'views delta ' . ($stats['views'] - $baseline['views']));
        p5Expect($stats['instructors'] === $baseline['instructors'] + 1, 'instructor delta');
        p5Expect($stats['students'] === $baseline['students'] + 1, 'student delta');

        return json_encode($stats);
    });

    p5Check('stats lessons exclude hidden lessons and non-published courses', function () {
        $expected = (int) DB::scalar(
            'SELECT COUNT(*) FROM nv_course_lessons l
             INNER JOIN nv_courses c ON c.id = l.course_id
             WHERE c.status = ? AND l.is_visible = 1',
            [AdminCourses::STATUS_PUBLISHED]
        );

        p5Expect(CourseCatalog::stats()['lessons'] === $expected, 'visible lesson count mismatch');

        return 'ok';
    });

    // -------------------------------------------------------- trackView

    p5Check('trackView counts once per session and debounces repeats', function () use ($alphaId, $draftId) {
        p5Expect(CourseCatalog::VIEW_DEBOUNCE_SECONDS === 21600, 'debounce window changed');

        unset($_SESSION['nv_course_view_' . $alphaId]);
        $before = (int) DB::scalar('SELECT views_count FROM nv_courses WHERE id = ?', [$alphaId]);

        CourseCatalog::trackView($alphaId);
        $afterFirst = (int) DB::scalar('SELECT views_count FROM nv_courses WHERE id = ?', [$alphaId]);
        p5Expect($afterFirst === $before + 1, 'first view not counted');

        CourseCatalog::trackView($alphaId);
        $afterSecond = (int) DB::scalar('SELECT views_count FROM nv_courses WHERE id = ?', [$alphaId]);
        p5Expect($afterSecond === $afterFirst, 'repeat view inflated the counter');

        unset($_SESSION['nv_course_view_' . $alphaId]);
        CourseCatalog::trackView($alphaId);
        $afterSession = (int) DB::scalar('SELECT views_count FROM nv_courses WHERE id = ?', [$alphaId]);
        p5Expect($afterSession === $afterFirst + 1, 'new session view not counted');

        $beforeDraft = (int) DB::scalar('SELECT views_count FROM nv_courses WHERE id = ?', [$draftId]);
        CourseCatalog::trackView($draftId);
        p5Expect((int) DB::scalar('SELECT views_count FROM nv_courses WHERE id = ?', [$draftId]) === $beforeDraft, 'unpublished view counted');

        CourseCatalog::trackView(0);
        unset($_SESSION['nv_course_view_' . $alphaId]);

        return 'debounced';
    });

    // -------------------------------------------------------- cards

    p5Check('CourseCards maps price, chips, lessons and duration labels', function () use ($alphaId, $slugBase, $token) {
        $items = AdminCourses::publicPaginate(['category' => $slugBase . 'one', 'sort' => 'views'])['items'];
        $alpha = null;

        foreach ($items as $item) {
            if ((int) $item['id'] === $alphaId) {
                $alpha = $item;
            }
        }

        p5Expect($alpha !== null, 'alpha missing from filtered page');

        Locale::set('ar');
        $card = CourseCards::map([$alpha])[0];
        p5Expect($card['title'] === 'ألفا ' . $token, 'arabic title mismatch');
        p5Expect(str_starts_with($card['url'], url('courses/' . $slugBase . 'alpha')), 'card url wrong');
        p5Expect($card['is_free'] === true && $card['is_featured'] === true, 'flags wrong');
        p5Expect($card['lessons_count'] === 1, 'hidden lesson counted');
        p5Expect($card['total_time'] === '30:00', 'duration label wrong: ' . $card['total_time']);
        p5Expect(count($card['categories']) === 2, 'category chips missing');
        p5Expect($card['price_display'] === (string) __('course_catalog.free'), 'free price label wrong');

        Locale::set('en');
        $cardEn = CourseCards::map([$alpha])[0];
        p5Expect(str_starts_with($cardEn['title'], 'Alpha '), 'english title mismatch');

        Locale::set('ar');

        return 'ok';
    });

    p5Check('durationLabel formats minutes and hours', function () {
        p5Expect(CourseCards::durationLabel(0) === '', 'zero should be empty');
        p5Expect(CourseCards::durationLabel(59) === '00:59', '59s');
        p5Expect(CourseCards::durationLabel(65) === '01:05', '65s');
        p5Expect(CourseCards::durationLabel(3600) === '1:00:00', '1h');
        p5Expect(CourseCards::durationLabel(3661) === '1:01:01', '1h1m1s');

        return 'ok';
    });

    // --------------------------------------------------- public filters

    $p5Page = static function (array $filters) use ($token): array {
        $filters['search'] = $token;
        $result = AdminCourses::publicPaginate($filters);
        p5ExpectOk($result, 'public paginate');

        return $result;
    };

    $p5Ids = static function (array $result): array {
        return array_map(static fn (array $item): int => (int) $item['id'], $result['items']);
    };

    p5Check('search matches titles, slugs, instructors and category titles', function () use ($token, $slugBase, $alphaId, $betaId, $gammaId, $deltaId) {
        $result = AdminCourses::publicPaginate(['search' => $token]);
        p5ExpectOk($result, 'search');
        p5Expect((int) $result['pagination']['total'] === 4, 'token search total ' . $result['pagination']['total']);

        $bySlug = AdminCourses::publicPaginate(['search' => $slugBase . 'beta']);
        p5Expect((int) $bySlug['pagination']['total'] === 1, 'slug search total');

        $byInstructor = AdminCourses::publicPaginate(['search' => 'Sara']);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $byInstructor['items']);
        p5Expect(in_array($alphaId, $ids, true), 'instructor search missed alpha');

        $byCategory = AdminCourses::publicPaginate(['search' => 'Zephyr']);
        $catIds = array_map(static fn (array $row): int => (int) $row['id'], $byCategory['items']);
        p5Expect(in_array($alphaId, $catIds, true) && in_array($gammaId, $catIds, true), 'category-title search wrong');
        p5Expect(!in_array($betaId, $catIds, true) && !in_array($deltaId, $catIds, true), 'category-title search leaked');

        return 'ok';
    });

    p5Check('level, category, price and duration filters narrow the page', function () use ($token, $slugBase, $p5Ids, $alphaId, $betaId, $gammaId, $deltaId) {
        $level = AdminCourses::publicPaginate(['search' => $token, 'level' => 'advanced']);
        p5Expect($p5Ids($level) === [$gammaId], 'level filter');

        $cat = AdminCourses::publicPaginate(['search' => $token, 'category' => $slugBase . 'two']);
        $catIds = $p5Ids($cat);
        sort($catIds);
        p5Expect($catIds === [$alphaId, $betaId, $deltaId], 'category filter');

        $free = AdminCourses::publicPaginate(['search' => $token, 'price' => 'free']);
        p5Expect($p5Ids($free) === [$alphaId], 'free filter');

        $paid = AdminCourses::publicPaginate(['search' => $token, 'price' => 'paid']);
        p5Expect(count($p5Ids($paid)) === 3, 'paid filter');

        $short = AdminCourses::publicPaginate(['search' => $token, 'duration' => 'short']);
        $shortIds = $p5Ids($short);
        sort($shortIds);
        p5Expect($shortIds === [$alphaId, $gammaId], 'short duration filter');

        $medium = AdminCourses::publicPaginate(['search' => $token, 'duration' => 'medium']);
        p5Expect($p5Ids($medium) === [$betaId], 'medium duration filter');

        $long = AdminCourses::publicPaginate(['search' => $token, 'duration' => 'long']);
        p5Expect($p5Ids($long) === [$deltaId], 'long duration filter');

        return 'ok';
    });

    p5Check('sort order is default by sort_order, newest and views', function () use ($token, $p5Ids, $alphaId, $betaId, $gammaId, $deltaId) {
        $default = $p5Ids(AdminCourses::publicPaginate(['search' => $token]));
        p5Expect($default === [$alphaId, $gammaId, $betaId, $deltaId], 'default order ' . implode(',', $default));

        $newest = $p5Ids(AdminCourses::publicPaginate(['search' => $token, 'sort' => 'newest']));
        p5Expect($newest === [$gammaId, $betaId, $alphaId, $deltaId], 'newest order');

        $views = $p5Ids(AdminCourses::publicPaginate(['search' => $token, 'sort' => 'views']));
        p5Expect($views === [$gammaId, $alphaId, $betaId, $deltaId], 'views order');

        return 'ok';
    });

    p5Check('an invalid category slug yields an empty valid page', function () {
        $result = AdminCourses::publicPaginate(['category' => 'Not_A_Slug']);
        p5ExpectOk($result, 'invalid category');
        p5Expect($result['items'] === [], 'invalid category must return no items');
        p5Expect((int) $result['pagination']['total'] === 0, 'invalid category total');

        return 'ok';
    });

    p5Check('page numbers clamp to the last available page', function () use ($token) {
        $result = AdminCourses::publicPaginate(['search' => $token, 'page' => 99]);
        p5Expect((int) $result['pagination']['page'] === max(1, (int) $result['pagination']['pages']), 'page clamp');

        return 'ok';
    });

    // ------------------------------------------------- category service

    p5Check('validateIds accepts a clean list and rejects every malformed shape', function () use ($catOne, $catTwo) {
        p5Expect(AdminCourseCategories::validateIds(null) === [], 'null must mean no categories');
        p5Expect(AdminCourseCategories::validateIds('1') === null, 'scalar must be rejected');
        p5Expect(AdminCourseCategories::validateIds(['x']) === null, 'non-numeric string must be rejected');
        p5Expect(AdminCourseCategories::validateIds([0]) === null, 'zero must be rejected');
        p5Expect(AdminCourseCategories::validateIds([$catOne, '999999999']) === null, 'missing id must be rejected');
        p5Expect(AdminCourseCategories::validateIds([$catOne, $catTwo, $catOne]) === [$catOne, $catTwo], 'duplicates must collapse');

        $tooMany = [];
        for ($i = 1; $i <= AdminCourseCategories::MAX_COURSE_CATEGORIES + 1; $i++) {
            $tooMany[] = $i;
        }
        p5Expect(AdminCourseCategories::validateIds($tooMany) === null, 'upper bound not enforced');

        return 'ok';
    });

    p5Check('syncCourse replaces links and forCourses groups them', function () use ($alphaId, $catOne, $catTwo, $catTemp, $slugBase) {
        p5Expect(AdminCourseCategories::idsForCourse($alphaId) === [$catOne, $catTwo], 'initial ids');

        AdminCourseCategories::syncCourse($alphaId, [$catTemp, $catOne]);
        p5Expect(AdminCourseCategories::idsForCourse($alphaId) === [$catOne, $catTemp], 'replacement ids');

        $grouped = AdminCourseCategories::forCourses([$alphaId]);
        p5Expect(isset($grouped[$alphaId]) && count($grouped[$alphaId]) === 2, 'grouped rows');

        AdminCourseCategories::syncCourse($alphaId, [$catOne, $catTwo]);

        return 'ok';
    });

    p5Check('a category-only update rewrites the pivot without touching course fields', function () use ($alphaId, $catOne, $catTemp) {
        $current = AdminCourses::find($_SESSION['auth_user_id'], $alphaId);
        p5ExpectOk($current, 'find alpha');
        $course = $current['course'];

        $input = [
            'title_ar'       => $course['title_ar'],
            'title_en'       => $course['title_en'],
            'slug'           => $course['slug'],
            'summary_ar'     => $course['summary_ar'],
            'summary_en'     => $course['summary_en'],
            'description_ar' => (string) ($course['description_ar'] ?? ''),
            'description_en' => (string) ($course['description_en'] ?? ''),
            'level'          => $course['level'],
            'duration'       => $course['duration'],
            'price'          => (string) ($course['price'] ?? ''),
            'discount_price' => (string) ($course['discount_price'] ?? ''),
            'is_free'        => $course['is_free'] ? '1' : '',
            'is_featured'    => $course['is_featured'] ? '1' : '',
            'instructor_id'  => (string) ($course['instructor_id'] ?? ''),
            'sort_order'     => (string) $course['sort_order'],
            'image_url'      => (string) ($course['image_url'] ?? ''),
            'cover_path'     => (string) ($course['cover_path'] ?? ''),
            'status'         => $course['status'],
            'category_ids'   => [$catTemp],
        ];

        $auditBefore = count(p5AuditRows($alphaId));
        $result = AdminCourses::update($_SESSION['auth_user_id'], $alphaId, $input);
        p5ExpectOk($result, 'category-only update');
        p5Expect(($result['changed'] ?? false) === true, 'category-only update must count as changed');
        p5Expect(AdminCourseCategories::idsForCourse($alphaId) === [$catTemp], 'pivot not replaced');

        $rows = p5AuditRows($alphaId);
        p5Expect(count($rows) === $auditBefore + 1, 'expected exactly one audit row');
        $meta = json_decode((string) end($rows)['metadata'], true);
        p5Expect(is_array($meta) && $meta['fields'] === ['categories'], 'audit fields should be only categories: ' . json_encode($meta));

        $again = AdminCourses::update($_SESSION['auth_user_id'], $alphaId, $input);
        p5ExpectOk($again, 'no-op update');
        p5Expect(($again['changed'] ?? false) === false, 'identical update must be a no-op');
        p5Expect(count(p5AuditRows($alphaId)) === $auditBefore + 1, 'no-op wrote an audit row');

        $input['category_ids'] = [$catOne];
        p5ExpectOk(AdminCourses::update($_SESSION['auth_user_id'], $alphaId, $input), 'restore categories');

        return 'ok';
    });

    p5Check('course create stores featured, categories and whitelisted audit fields', function () use ($slugBase, $catOne, $catTwo) {
        $result = AdminCourses::create($_SESSION['auth_user_id'], p5CourseInput($slugBase . 'audit', [
            'is_featured'  => '1',
            'status'       => 'draft',
            'category_ids' => [$catOne, $catTwo],
        ]));
        p5ExpectOk($result, 'create audit course');

        $id = (int) $result['id'];

        $row = DB::fetch('SELECT is_featured FROM nv_courses WHERE id = ?', [$id]);
        p5Expect((int) $row['is_featured'] === 1, 'featured flag not stored');
        p5Expect(AdminCourseCategories::idsForCourse($id) === [$catOne, $catTwo], 'pivot not written');

        $rows = p5AuditRows($id);
        p5Expect(count($rows) === 1, 'create audit row count ' . count($rows));
        $meta = json_decode((string) $rows[0]['metadata'], true);
        p5Expect(is_array($meta), 'audit metadata not JSON');
        p5Expect(in_array('categories', $meta['fields'], true), 'categories missing from audit');
        p5Expect(in_array('is_featured', $meta['fields'], true), 'is_featured missing from audit');

        return 'ok';
    });

    p5Check('an unknown category id rejects course creation', function () use ($slugBase) {
        $result = AdminCourses::create($_SESSION['auth_user_id'], p5CourseInput($slugBase . 'badcat', [
            'status'       => 'draft',
            'category_ids' => [999999999],
        ]));
        p5Expect(($result['ok'] ?? null) === false, 'bad category must fail');
        p5Expect((int) DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE slug = ?', [$slugBase . 'badcat']) === 0, 'bad course was stored');

        return 'ok';
    });

    p5Check('category detail returns its public fields and usage count', function () use ($catTwo, $slugBase) {
        $found = AdminCourseCategories::find($_SESSION['auth_user_id'], $catTwo);
        p5ExpectOk($found, 'find category');
        p5Expect($found['category']['slug'] === $slugBase . 'two', 'slug mismatch');
        p5Expect($found['category']['is_active'] === true, 'active flag');

        return 'ok';
    });

    p5Check('deleting a category cascades its course links', function () use ($catTemp, $alphaId) {
        AdminCourseCategories::syncCourse($alphaId, [$catTemp]);

        $deleted = AdminCourseCategories::delete($_SESSION['auth_user_id'], $catTemp);
        p5ExpectOk($deleted, 'delete category');
        p5Expect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_category WHERE category_id = ?', [$catTemp]) === 0, 'pivot rows survived delete');
        p5Expect(AdminCourseCategories::idsForCourse($alphaId) === [], 'course kept a deleted category');

        return 'ok';
    });

    p5Check('a student actor cannot manage categories', function () use ($studentId, $adminId, $slugBase) {
        p5Session($studentId);
        try {
            $result = AdminCourseCategories::create($studentId, [
                'slug'     => $slugBase . 'denied',
                'title_ar' => 'مرفوض',
                'title_en' => 'Denied',
                'icon'     => 'code',
                'sort_order' => '0',
            ]);
            p5Expect(($result['ok'] ?? null) === false, 'student category write must fail');
            p5Expect((int) DB::scalar('SELECT COUNT(*) FROM nv_course_categories WHERE slug = ?', [$slugBase . 'denied']) === 0, 'student row stored');

            return 'ok';
        } finally {
            p5Session($adminId);
        }
    });
} finally {
    $allIds = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll("SELECT id FROM nv_courses WHERE slug LIKE 'p5cat-%'")
    );

    if ($allIds !== []) {
        $placeholders = implode(',', array_fill(0, count($allIds), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'course' AND target_id IN (" . $placeholders . ')',
            $allIds
        );
    }

    $categoryIds = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll("SELECT id FROM nv_course_categories WHERE slug LIKE 'p5cat-%'")
    );

    if ($catTemp > 0) {
        $categoryIds[] = $catTemp;
    }

    if ($categoryIds !== []) {
        $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'course_category' AND target_id IN (" . $placeholders . ')',
            $categoryIds
        );
    }

    DB::execute("DELETE FROM nv_courses WHERE slug LIKE 'p5cat-%'");
    DB::execute("DELETE FROM nv_course_categories WHERE slug LIKE 'p5cat-%'");
    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase5.catalog.%@novavix.test'");

    $_SESSION = [];
}

// -------------------------------------------------------------------- report

$passed = 0;
$failed = 0;

echo PHP_EOL . 'Novavix Academy — Phase 5 catalogue test suite' . PHP_EOL;
echo str_repeat('-', 68) . PHP_EOL;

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

echo str_repeat('-', 68) . PHP_EOL;
echo sprintf('Result: %d passed, %d failed, %d total', $passed, $failed, count($results)) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
