<?php

declare(strict_types=1);

/**
 * Phase 12 — service tests for the expanded student experience: dashboard
 * stats and activity, My Courses search/filter/pagination, resume behaviour,
 * related courses and the new bilingual strings.
 *
 * Run: php tests/phase12-student.php
 *
 * Only the isolated *_test database is used. Fixtures are prefixed with
 * "p12svc-" and removed afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Core\Lang;
use App\Core\Locale;
use App\Services\AdminCourseCategories;
use App\Services\AdminCourses;
use App\Services\CourseCatalog;
use App\Services\StudentLearning;

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

function p12Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p12Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p12RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p12Expect($id > 0, 'missing role ' . $name);

    return $id;
}

function p12User(int $roleId, string $first, string $last, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, $first, $last, $email, password_hash('Phase12Svc12345', PASSWORD_DEFAULT), 'active']
    );

    return DB::lastInsertId();
}

/**
 * @param array<string, mixed> $overrides
 */
function p12Course(int $adminId, string $slug, array $overrides = []): int
{
    $form = array_merge([
        'title_ar'       => 'كورس المرحلة ' . $slug,
        'title_en'       => 'Phase Twelve ' . $slug,
        'slug'           => $slug,
        'summary_ar'     => 'ملخص',
        'summary_en'     => 'Summary',
        'description_ar' => 'وصف',
        'description_en' => 'Description',
        'level'          => 'beginner',
        'duration'       => '2 hours',
        'price'          => '0',
        'discount_price' => '',
        'is_free'        => '1',
        'is_featured'    => '',
        'status'         => 'published',
        'sort_order'     => '0',
        'category_ids'   => [],
    ], $overrides);

    $result = AdminCourses::create($adminId, $form);
    p12Expect(($result['ok'] ?? null) === true, 'course ' . $slug . ' failed: ' . json_encode($result));

    return (int) $result['id'];
}

/**
 * @return array<int, int>
 */
function p12Lessons(int $courseId, int $count, int $seconds = 600): array
{
    DB::execute(
        'INSERT INTO nv_course_sections (course_id, title_ar, title_en, sort_order) VALUES (?, ?, ?, ?)',
        [$courseId, 'القسم', 'Section', 0]
    );
    $sectionId = DB::lastInsertId();

    $lessons = [];

    for ($i = 1; $i <= $count; $i++) {
        DB::execute(
            'INSERT INTO nv_course_lessons
                (course_id, section_id, title_ar, title_en, content_type, duration_seconds, is_visible, is_free)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$courseId, $sectionId, 'درس ' . $i, 'Lesson ' . $i, 'text', $seconds, 1, 1]
        );
        $lessons[] = DB::lastInsertId();
    }

    return $lessons;
}

/**
 * @param array<int, array<string, mixed>> $items
 * @return array<string, mixed>|null
 */
function p12BySlug(array $items, string $slug): ?array
{
    foreach ($items as $item) {
        if ((string) ($item['slug'] ?? '') === $slug) {
            return $item;
        }
    }

    return null;
}

// ------------------------------------------------------------------ fixtures

Lang::load('ar');
Lang::load('en');
Locale::set('ar');

$adminRole   = p12RoleId('admin');
$studentRole = p12RoleId('student');
$instructorRole = p12RoleId('instructor');

$suffix    = bin2hex(random_bytes(5));
$emailBase = 'phase12.svc.' . $suffix . '.';
$slugBase  = 'p12svc-' . $suffix . '-';

$adminId   = p12User($adminRole, 'Phase12', 'Admin', $emailBase . 'admin@novavix.test');
$instructorId = p12User($instructorRole, 'Phase12', 'Tutor', $emailBase . 'tutor@novavix.test');
$studentId = p12User($studentRole, 'Sara', 'Mahmoud', $emailBase . 'student@novavix.test');
$otherId   = p12User($studentRole, 'Tarek', 'Nabil', $emailBase . 'other@novavix.test');

$adminRow = DB::fetch('SELECT id, session_version FROM nv_users WHERE id = ?', [$adminId]);
$_SESSION['auth_user_id']         = (int) $adminRow['id'];
$_SESSION['auth_session_version'] = (int) $adminRow['session_version'];
$_SESSION['auth_started_at']      = time();
$_SESSION['auth_last_seen']       = time();

$courseIds = [];
$categoryIds = [];
$titles = [
    ['ar' => 'كورس الأساسيات', 'en' => 'Phase Twelve Alpha'],
    ['ar' => 'كورس التصميم', 'en' => 'Phase Twelve Bravo'],
    ['ar' => 'كورس الجافاسكربت', 'en' => 'Phase Twelve Charlie'],
    ['ar' => 'كورس قواعد البيانات', 'en' => 'Phase Twelve Delta'],
];

try {
    $catId = AdminCourseCategories::create($adminId, [
        'slug'           => $slugBase . 'cat',
        'title_ar'       => 'تصنيف المرحلة',
        'title_en'       => 'Phase Twelve Category',
        'description_ar' => '',
        'description_en' => '',
        'icon'           => 'code',
        'sort_order'     => '10',
        'is_active'      => '1',
    ]);
    p12Expect(($catId['ok'] ?? null) === true, 'category failed: ' . json_encode($catId));
    $categoryId = (int) $catId['id'];
    $categoryIds[] = $categoryId;

    // 11 enrolled courses: enough to exercise two pages of nine.
    $courseIdsByIndex = [];

    for ($i = 0; $i < 11; $i++) {
        $overrides = [
            'title_ar'      => $titles[$i]['ar'] ?? ('كورس رقم ' . $i),
            'title_en'      => $titles[$i]['en'] ?? ('Phase Twelve Queue ' . $i),
            'instructor_id' => (string) $instructorId,
        ];

        // Course 0 and course 5 share the category used by the related test.
        if ($i === 0 || $i === 5) {
            $overrides['category_ids'] = [$categoryId];
        }

        $courseIdsByIndex[$i] = p12Course($adminId, $slugBase . 'c' . $i, $overrides);
    }

    $courseIds = array_values($courseIdsByIndex);

    // A draft course in the same category must never be recommended.
    $draftId = p12Course($adminId, $slugBase . 'draft', [
        'title_ar'     => 'مسودة',
        'title_en'     => 'Draft course',
        'status'       => 'draft',
        'category_ids' => [$categoryId],
    ]);
    $courseIds[] = $draftId;

    $lessons = [];

    for ($i = 0; $i < 11; $i++) {
        $lessons[$i] = p12Lessons($courseIdsByIndex[$i], 2, 600);
    }

    p12Lessons($draftId, 1, 300);

    // Enroll the student in every published course.
    for ($i = 0; $i < 11; $i++) {
        $result = StudentLearning::enroll($studentId, $slugBase . 'c' . $i);
        p12Expect(($result['ok'] ?? null) === true, 'enroll c' . $i . ' failed');
    }

    // Completed: courses 0 and 1 (4 of 22 lessons).
    foreach ([0, 1] as $i) {
        foreach ($lessons[$i] as $lessonId) {
            $done = StudentLearning::setCompleted($studentId, $lessonId, true);
            p12Expect(($done['ok'] ?? null) === true, 'complete lesson ' . $lessonId);
        }
    }

    // Started with a zero position (finished-video save): must stay in progress.
    $zero = StudentLearning::savePosition($studentId, $lessons[2][0], 0);
    p12Expect(($zero['ok'] ?? null) === true && (int) $zero['position'] === 0, 'zero position save failed');

    // Started mid-way.
    $mid = StudentLearning::savePosition($studentId, $lessons[3][0], 120);
    p12Expect(($mid['ok'] ?? null) === true && (int) $mid['position'] === 120, 'mid position save failed');

    // ------------------------------------------------------- 1. dashboard

    p12Check('dashboard stats count every enrolled course and every lesson', function () use ($studentId) {
        $dashboard = StudentLearning::dashboard($studentId);
        $stats = $dashboard['stats'];

        p12Expect((int) $stats['courses'] === 11, 'courses ' . $stats['courses']);
        p12Expect((int) $stats['completed_courses'] === 2, 'completed ' . $stats['completed_courses']);
        p12Expect((int) $stats['in_progress_courses'] === 2, 'in progress ' . $stats['in_progress_courses']);
        p12Expect((int) $stats['completed_lessons'] === 4, 'completed lessons ' . $stats['completed_lessons']);
        p12Expect((int) $stats['total_lessons'] === 22, 'total lessons ' . $stats['total_lessons']);
        p12Expect((int) $stats['percent'] === 18, 'percent ' . $stats['percent']);

        return '11 courses, 4/22 lessons, 18%';
    });

    p12Check('Continue Learning is limited to three and never contains completed courses', function () use ($studentId) {
        $dashboard = StudentLearning::dashboard($studentId);
        $continue = $dashboard['continue'];

        p12Expect(count($continue) <= 3, 'continue count ' . count($continue));
        p12Expect($continue !== [], 'continue is empty');

        foreach ($continue as $item) {
            p12Expect((string) $item['learning_status'] !== StudentLearning::LEARNING_COMPLETED, 'completed course in continue');
            p12Expect(str_contains((string) $item['continue_url'], '/lesson/'), 'continue url ' . $item['continue_url']);
        }

        return count($continue) . ' resumable';
    });

    p12Check('a zero-position progress row still counts as in progress (no double count)', function () use ($studentId, $slugBase, $courseIdsByIndex) {
        $progress = StudentLearning::courseProgress($studentId, $courseIdsByIndex[2]);
        p12Expect($progress['status'] === StudentLearning::LEARNING_IN_PROGRESS, 'status ' . $progress['status']);
        p12Expect((int) $progress['completed'] === 0, 'completed ' . $progress['completed']);
        p12Expect((int) $progress['percent'] === 0, 'percent ' . $progress['percent']);

        $card = p12BySlug(StudentLearning::courses($studentId), $slugBase . 'c2');
        p12Expect($card !== null, 'course card missing');
        p12Expect((string) $card['learning_status'] === StudentLearning::LEARNING_IN_PROGRESS, 'card status ' . $card['learning_status']);

        $row = DB::fetch(
            'SELECT COUNT(*) AS c FROM nv_lesson_progress WHERE user_id = ? AND course_id = ?',
            [$studentId, $courseIdsByIndex[2]]
        );
        p12Expect((int) $row['c'] === 1, 'progress rows ' . $row['c']);

        return 'position 0 keeps in_progress';
    });

    p12Check('recent activity merges lesson events and started enrollments', function () use ($studentId, $slugBase) {
        $dashboard = StudentLearning::dashboard($studentId);
        $activity  = $dashboard['activity'];

        p12Expect($activity !== [], 'activity is empty');
        p12Expect($dashboard['last_activity'] !== null, 'last_activity is null');

        $types = array_map(static fn (array $item): string => (string) $item['type'], $activity);
        p12Expect(in_array(StudentLearning::LEARNING_COMPLETED, $types, true), 'no completed event');

        $startedSlugs = [];

        foreach ($activity as $item) {
            if ((string) $item['type'] !== 'started') {
                continue;
            }

            p12Expect($item['label'] !== '', 'started label empty');
            p12Expect(!str_contains((string) $item['url'], '/lesson/'), 'started event points at a lesson');
            $startedSlugs[] = (string) $item['url'];
        }

        // Enrollments that produced any progress must not appear as 'started'.
        foreach ($startedSlugs as $url) {
            p12Expect(!str_contains($url, $slugBase . 'c0'), 'completed course leaked as started');
            p12Expect(!str_contains($url, $slugBase . 'c3'), 'mid-progress course leaked as started');
        }

        p12Expect(count($activity) <= 5, 'activity not capped: ' . count($activity));

        return count($activity) . ' events';
    });

    p12Check('another student never sees the first student data', function () use ($otherId, $studentId, $courseIdsByIndex) {
        p12Expect(StudentLearning::courses($otherId) === [], 'other sees courses');
        p12Expect(StudentLearning::dashboard($otherId)['stats']['courses'] === 0, 'other dashboard not empty');
        p12Expect(StudentLearning::paginatedCourses($otherId)['items'] === [], 'other sees paginated courses');
        p12Expect(StudentLearning::courseProgress($otherId, $courseIdsByIndex[0])['status'] === StudentLearning::LEARNING_NOT_STARTED, 'other sees progress');

        p12Expect(StudentLearning::courses($studentId) !== [], 'owner lost courses');

        return 'isolated';
    });

    // --------------------------------------------- 2. search / filter / pages

    p12Check('My Courses paginates nine per page with the real total', function () use ($studentId) {
        $page = StudentLearning::paginatedCourses($studentId);
        p12Expect((int) $page['enrolled_total'] === 11, 'enrolled_total ' . $page['enrolled_total']);
        p12Expect((int) $page['pagination']['total'] === 11, 'total ' . $page['pagination']['total']);
        p12Expect((int) $page['pagination']['pages'] === 2, 'pages ' . $page['pagination']['pages']);
        p12Expect(count($page['items']) === 9, 'page 1 items ' . count($page['items']));

        $second = StudentLearning::paginatedCourses($studentId, ['page' => 2]);
        p12Expect((int) $second['pagination']['page'] === 2, 'page ' . $second['pagination']['page']);
        p12Expect(count($second['items']) === 2, 'page 2 items ' . count($second['items']));

        $clamped = StudentLearning::paginatedCourses($studentId, ['page' => 99]);
        p12Expect((int) $clamped['pagination']['page'] === 2, 'page not clamped: ' . $clamped['pagination']['page']);

        return '9 + 2';
    });

    p12Check('status filters use the derived progress state and expose counts', function () use ($studentId) {
        $all = StudentLearning::paginatedCourses($studentId);
        p12Expect((int) $all['counts']['all'] === 11, 'counts.all ' . $all['counts']['all']);
        p12Expect((int) $all['counts']['completed'] === 2, 'counts.completed ' . $all['counts']['completed']);
        p12Expect((int) $all['counts']['in_progress'] === 2, 'counts.in_progress ' . $all['counts']['in_progress']);
        p12Expect((int) $all['counts']['not_started'] === 7, 'counts.not_started ' . $all['counts']['not_started']);

        $completed = StudentLearning::paginatedCourses($studentId, ['filter' => 'completed']);
        p12Expect(count($completed['items']) === 2, 'completed items ' . count($completed['items']));
        foreach ($completed['items'] as $item) {
            p12Expect((string) $item['learning_status'] === StudentLearning::LEARNING_COMPLETED, 'non-completed item');
        }

        $inProgress = StudentLearning::paginatedCourses($studentId, ['filter' => 'in_progress']);
        p12Expect(count($inProgress['items']) === 2, 'in_progress items ' . count($inProgress['items']));

        $notStarted = StudentLearning::paginatedCourses($studentId, ['filter' => 'not_started']);
        p12Expect(count($notStarted['items']) === 7, 'not_started items ' . count($notStarted['items']));

        $bogus = StudentLearning::paginatedCourses($studentId, ['filter' => 'archive']);
        p12Expect($bogus['query']['filter'] === 'all', 'bogus filter ' . $bogus['query']['filter']);

        return '2/2/7 + counts';
    });

    p12Check('search matches Arabic, English and instructor names case-insensitively', function () use ($studentId, $slugBase) {
        $arabic = StudentLearning::paginatedCourses($studentId, ['search' => 'الجافاسكربت']);
        p12Expect($arabic['pagination']['total'] === 1, 'arabic total ' . $arabic['pagination']['total']);
        p12Expect((string) $arabic['items'][0]['slug'] === $slugBase . 'c2', 'arabic hit ' . $arabic['items'][0]['slug']);

        $english = StudentLearning::paginatedCourses($studentId, ['search' => 'bravo']);
        p12Expect($english['pagination']['total'] === 1, 'english total ' . $english['pagination']['total']);
        p12Expect((string) $english['items'][0]['slug'] === $slugBase . 'c1', 'english hit ' . $english['items'][0]['slug']);

        $instructor = StudentLearning::paginatedCourses($studentId, ['search' => 'phase12 tutor']);
        p12Expect($instructor['pagination']['total'] === 11, 'instructor total ' . $instructor['pagination']['total']);

        $trimmed = StudentLearning::paginatedCourses($studentId, ['search' => '  Bravo  ']);
        p12Expect($trimmed['query']['q'] === 'Bravo', 'trimmed q ' . $trimmed['query']['q']);

        return 'ar + en + instructor';
    });

    p12Check('search input is capped, escaped from SQL and never drops the enrolled total', function () use ($studentId) {
        $injection = "'; DROP TABLE nv_courses; --";
        $result = StudentLearning::paginatedCourses($studentId, ['search' => $injection]);
        p12Expect((int) $result['pagination']['total'] === 0, 'injection matched ' . $result['pagination']['total']);
        p12Expect((int) $result['enrolled_total'] === 11, 'enrolled_total lost ' . $result['enrolled_total']);

        $table = (int) DB::scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'nv_courses'");
        p12Expect($table === 1, 'nv_courses table missing after injection attempt');

        $wildcards = StudentLearning::paginatedCourses($studentId, ['search' => '%_\\']);
        p12Expect($wildcards['pagination']['total'] === 0, 'wildcards matched ' . $wildcards['pagination']['total']);

        $long = StudentLearning::paginatedCourses($studentId, ['search' => str_repeat('ا', 250)]);
        p12Expect(mb_strlen((string) $long['query']['q']) === StudentLearning::MAX_COURSE_SEARCH, 'long q length ' . mb_strlen((string) $long['query']['q']));
        p12Expect($long['pagination']['total'] === 0, 'long q matched');

        return 'prepared + capped';
    });

    p12Check('a combined search and filter returns only matching rows', function () use ($studentId, $slugBase) {
        $combined = StudentLearning::paginatedCourses($studentId, [
            'search' => 'Phase Twelve',
            'filter' => 'completed',
        ]);
        p12Expect($combined['pagination']['total'] === 2, 'combined total ' . $combined['pagination']['total']);
        p12Expect((int) $combined['counts']['completed'] === 2, 'combined counts.completed ' . $combined['counts']['completed']);

        $empty = StudentLearning::paginatedCourses($studentId, [
            'search' => 'Delta',
            'filter' => 'completed',
        ]);
        p12Expect($empty['pagination']['total'] === 0, 'empty combined total ' . $empty['pagination']['total']);
        p12Expect((int) $empty['enrolled_total'] === 11, 'enrolled_total changed with filters');

        return '2 then 0';
    });

    // ---------------------------------------------------- 3. related courses

    p12Check('related courses come from the same category and exclude the current course', function () use ($slugBase, $courseIdsByIndex) {
        $current = $courseIdsByIndex[0];
        $rows = CourseCatalog::related($current, 3);

        p12Expect($rows !== [], 'no related rows');

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        p12Expect(!in_array($current, $ids, true), 'current course recommended');

        $slugs = array_map(static fn (array $row): string => (string) $row['slug'], $rows);
        p12Expect(in_array($slugBase . 'c5', $slugs, true), 'same-category course missing: ' . json_encode($slugs));
        p12Expect(!in_array($slugBase . 'draft', $slugs, true), 'draft course recommended');

        $statuses = array_map(static fn (array $row): string => (string) $row['status'], $rows);
        foreach ($statuses as $status) {
            p12Expect($status === 'published', 'non-published related row ' . $status);
        }

        p12Expect(count($rows) <= 3, 'limit not respected: ' . count($rows));

        return count($rows) . ' recommended';
    });

    p12Check('related and rail queries are safe for unknown ids', function () {
        p12Expect(CourseCatalog::related(0) === [], 'related(0) not empty');
        p12Expect(CourseCatalog::rail('nonsense') === [], 'unknown rail not empty');

        return 'empty';
    });

    // ------------------------------------------------ 4. translations & view

    p12Check('both language files define the Phase 12 strings', function () {
        $keys = [
            'home.features.eyebrow', 'home.features.title', 'home.cta.title', 'home.cta.primary',
            'student.dashboard.last_activity', 'student.stats.in_progress_courses',
            'student.courses.search_label', 'student.courses.loading', 'student.courses.retry',
            'student.courses.no_results', 'student.courses.pagination_label', 'student.activity.started',
            'paths.owned_badge', 'paths.owned_summary', 'paths.continue_path',
            'course_public.related_title', 'course_public.related_lead',
        ];

        foreach (['ar', 'en'] as $code) {
            Lang::load($code);
            Locale::set($code);

            foreach ($keys as $key) {
                $line = (string) __($key);
                p12Expect($line !== $key && $line !== '', $code . ' missing ' . $key);
            }

            $items = lang_array('home.features.items');
            p12Expect(is_array($items) && count($items) >= 3, $code . ' home.features.items too small');
        }

        Locale::set('ar');
        Lang::load('ar');

        return count($keys) . ' keys x2';
    });

    p12Check('the home view renders features and the closing CTA', function () {
        Locale::set('ar');
        $html = App\Core\View::render('site.home', [
            'seo'        => [],
            'bodyClass'  => 'page-home',
            'categories' => [
                ['id' => 1, 'slug' => 'demo', 'title' => 'تصنيف', 'icon' => 'code', 'courses_count' => 2],
            ],
        ]);

        foreach (['home-features', 'home-feature-card', 'home-cta', 'home-cta-actions', 'home-category-grid'] as $marker) {
            p12Expect(str_contains($html, $marker), 'missing ' . $marker);
        }

        p12Expect(str_contains($html, 'منصة') || str_contains($html, 'ابدأ'), 'Arabic CTA copy missing');
        p12Expect(str_contains($html, 'https://') === false || str_contains($html, 'youtube') === false, 'home view references remote assets');
        p12Expect(!preg_match('/[\x{0600}-\x{06FF}]/u', (string) file_get_contents(NV_BASE_PATH . '/app/Views/site/home.php')), 'hardcoded Arabic in the view');

        return strlen($html) . ' bytes';
    });
} catch (Throwable $exception) {
    $results[] = ['name' => 'fixture setup', 'ok' => false, 'detail' => $exception->getMessage()];
} finally {
    // ---------------------------------------------------------------- cleanup

    if ($courseIds !== []) {
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

        try {
            DB::execute('DELETE FROM nv_lesson_progress WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_lessons WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_sections WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_course_category WHERE course_id IN (' . $placeholders . ')', $courseIds);
            DB::execute('DELETE FROM nv_courses WHERE id IN (' . $placeholders . ')', $courseIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'course cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    if ($categoryIds !== []) {
        $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));

        try {
            DB::execute('DELETE FROM nv_course_categories WHERE id IN (' . $placeholders . ')', $categoryIds);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'category cleanup: ' . $exception->getMessage() . "\n");
        }
    }

    try {
        DB::execute('DELETE FROM nv_users WHERE id IN (?, ?, ?, ?)', [$adminId, $instructorId, $studentId, $otherId]);
        DB::execute(
            'DELETE FROM nv_activity_log WHERE actor_user_id IN (?, ?, ?, ?)',
            [$adminId, $instructorId, $studentId, $otherId]
        );
    } catch (Throwable $exception) {
        fwrite(STDERR, 'user cleanup: ' . $exception->getMessage() . "\n");
    }
}

$failed = 0;

foreach ($results as $result) {
    echo ($result['ok'] ? 'PASS' : 'FAIL') . '  ' . $result['name'];

    if ($result['detail'] !== '') {
        echo ' — ' . $result['detail'];
    }

    echo "\n";

    if (!$result['ok']) {
        $failed++;
    }
}

echo "\n" . (count($results) - $failed) . '/' . count($results) . " checks passed\n";
exit($failed === 0 ? 0 : 1);
