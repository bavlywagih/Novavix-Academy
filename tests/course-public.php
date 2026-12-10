<?php

declare(strict_types=1);

/**
 * Phase 4 — Step 4: HTTP tests for the public catalogue, course details and
 * free lesson player.
 * Run (server must already listen on 127.0.0.1:8099):
 *   php -S 127.0.0.1:8099 tests/server.php
 *   php tests/course-public.php
 *
 * Only the isolated *_test database is served. Fixtures use the p4pub- slug
 * prefix and phase4.public.* e-mail prefix.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Config;
use App\Core\Database as DB;

$base = rtrim((string) Config::get('app.url', ''), '/');
if ($base === '') {
    fwrite(STDERR, "app.url is not configured; cannot run HTTP tests.\n");
    exit(1);
}

/** @var array<int, array{name: string, ok: bool, detail: string}> $results */
$results = [];

$suffix    = bin2hex(random_bytes(6));
$slugBase  = 'p4pub-' . $suffix;
$emailBase = 'phase4.public.' . $suffix . '.';
$password  = 'PublicCourse12345';

function cpCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function cpExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function cpAround(string $body, string $needle): string
{
    $position = stripos($body, $needle);

    return $position === false ? '' : substr($body, max(0, $position - 90), 220);
}

/**
 * @param array<string, mixed>|null $data
 * @param array<int, string> $headers
 * @return array{status: int, body: string, headers: array<string, array<int, string>>}
 */
function cpHttp(
    string $base,
    string $jar,
    string $method,
    string $path,
    ?array $data = null,
    array $headers = ['Accept: text/html']
): array {
    $ch  = curl_init($base . $path);
    $raw = [];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$raw): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $raw[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }

            return strlen($line);
        },
    ];

    if ($method === 'POST') {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query((array) $data);
    }

    curl_setopt_array($ch, $options);

    $body   = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body, 'headers' => $raw];
}

function cpHeader(array $response, string $name): string
{
    return implode(' | ', array_map('strval', (array) ($response['headers'][$name] ?? [])));
}

function cpJson(array $response, string $label): array
{
    $type = cpHeader($response, 'content-type');
    cpExpect(stripos($type, 'application/json') !== false, $label . ' content-type ' . $type);

    $data = json_decode($response['body'], true);
    cpExpect(is_array($data), $label . ' is not valid JSON: ' . json_last_error_msg());

    return $data;
}

function cpNoLeak(string $body, string $label): void
{
    foreach (['SQLSTATE', 'PDOException', 'Stack trace', 'private/uploads', 'storage/private', 'nv_course_'] as $needle) {
        cpExpect(stripos($body, $needle) === false, $label . ' exposes ' . $needle);
    }
}

function cpCourse(string $slug, string $titleAr, string $titleEn, string $status, int $instructorId, array $overrides = []): int
{
    $fields = array_merge([
        'summary_ar'     => 'ملخص ' . $titleAr,
        'summary_en'     => 'Summary for ' . $titleEn,
        'description_ar' => 'وصف كامل لـ ' . $titleAr,
        'description_en' => 'Full description for ' . $titleEn,
        'level'          => 'beginner',
        'duration'       => '2 hours',
        'price'          => null,
        'discount_price' => null,
        'is_free'        => 0,
        'sort_order'     => 50,
    ], $overrides);

    DB::execute(
        'INSERT INTO nv_courses
            (title_ar, title_en, slug, summary_ar, summary_en, description_ar, description_en,
             instructor_id, level, duration, price, discount_price, is_free, status, sort_order,
             created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL)',
        [
            $titleAr,
            $titleEn,
            $slug,
            $fields['summary_ar'],
            $fields['summary_en'],
            $fields['description_ar'],
            $fields['description_en'],
            $instructorId,
            $fields['level'],
            $fields['duration'],
            $fields['price'],
            $fields['discount_price'],
            $fields['is_free'],
            $status,
            $fields['sort_order'],
        ]
    );

    return (int) DB::lastInsertId();
}

function cpSection(int $courseId, string $titleAr, string $titleEn, int $sort = 0): int
{
    DB::execute(
        'INSERT INTO nv_course_sections
            (course_id, title_ar, title_en, summary_ar, summary_en, sort_order, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)',
        [$courseId, $titleAr, $titleEn, 'ملخص القسم', 'Section summary', $sort]
    );

    return (int) DB::lastInsertId();
}

function cpLesson(int $courseId, int $sectionId, string $titleAr, string $titleEn, array $overrides = []): int
{
    $fields = array_merge([
        'description_ar'   => 'وصف ' . $titleAr,
        'description_en'   => 'Description ' . $titleEn,
        'content'          => 'محتوى ' . $titleAr,
        'content_type'     => 'text',
        'duration_seconds' => 95,
        'sort_order'       => 0,
        'is_free'          => 0,
        'is_visible'       => 1,
    ], $overrides);

    DB::execute(
        'INSERT INTO nv_course_lessons
            (course_id, section_id, title_ar, title_en, description_ar, description_en,
             content, content_type, duration_seconds, sort_order, is_free, is_visible,
             created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL)',
        [
            $courseId,
            $sectionId,
            $titleAr,
            $titleEn,
            $fields['description_ar'],
            $fields['description_en'],
            $fields['content'],
            $fields['content_type'],
            $fields['duration_seconds'],
            $fields['sort_order'],
            $fields['is_free'],
            $fields['is_visible'],
        ]
    );

    return (int) DB::lastInsertId();
}

function cpStoredImage(int $courseId, int $lessonId): array
{
    $directory = NV_BASE_PATH . '/storage/private/uploads/courses/' . $courseId
        . '/lessons/' . $lessonId . '/images';

    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create media directory');
    }

    $name = bin2hex(random_bytes(16)) . '.webp';
    $absolute = $directory . '/' . $name;
    $image = imagecreatetruecolor(12, 12);

    if ($image === false) {
        throw new RuntimeException('Could not create test image');
    }

    imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 200));
    imagewebp($image, $absolute, 82);
    imagedestroy($image);
    clearstatcache(true, $absolute);

    if (!is_file($absolute)) {
        throw new RuntimeException('WebP test image was not written');
    }

    $relative = 'courses/' . $courseId . '/lessons/' . $lessonId . '/images/' . $name;

    DB::execute(
        'INSERT INTO nv_course_lesson_files
            (course_id, lesson_id, kind, original_name, path, thumb_path, mime, size_bytes,
             width, height, duration_seconds, state, error_message, sort_order, created_by)
         VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, NULL, ?, NULL, 0, NULL)',
        [
            $courseId,
            $lessonId,
            'image',
            'lesson-test.webp',
            $relative,
            'image/webp',
            (int) filesize($absolute),
            12,
            12,
            'ready',
        ]
    );

    return ['id' => (int) DB::lastInsertId(), 'absolute' => $absolute, 'relative' => $relative, 'path' => '/' . $relative];
}

// ------------------------------------------------------------------ fixtures

$instructorRoleId = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'instructor'");
cpExpect($instructorRoleId > 0, 'instructor role missing');

$hash = password_hash($password, PASSWORD_DEFAULT);
cpExpect(is_string($hash), 'password_hash failed');

DB::execute(
    'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
     VALUES (?, ?, ?, ?, ?, ?)',
    [$instructorRoleId, 'Public', 'Teacher', $emailBase . 'teacher@novavix.test', $hash, 'active']
);
$instructorId = (int) DB::lastInsertId();

$publishedPaidSlug = $slugBase . '-paid';
$publishedFreeSlug = $slugBase . '-free';
$draftSlug         = $slugBase . '-draft';
$archivedSlug      = $slugBase . '-archived';

$courseIds = [];

/* The isolated test database may already contain the published visual
   fixtures. Count only that known prefix as the baseline so this suite's 13
   courses must account for every other published row: a leaked fixture or an
   unrelated course now changes the total and fails instead of being absorbed. */
$baselinePublished = (int) DB::scalar("SELECT COUNT(*) FROM nv_courses WHERE status = 'published' AND slug LIKE 'visual-%'");
$baselineIntermediate = (int) DB::scalar("SELECT COUNT(*) FROM nv_courses WHERE status = 'published' AND level = 'intermediate' AND slug LIKE 'visual-%'");

$paidCourseId = cpCourse(
    $publishedPaidSlug,
    'كورس مدفوع منشور ' . $suffix,
    'Public paid course ' . $suffix,
    'published',
    $instructorId,
    [
        'level'          => 'intermediate',
        'duration'       => '3 hours',
        'price'          => '250.00',
        'discount_price' => '199.00',
        'sort_order'     => 0,
    ]
);
$courseIds[] = $paidCourseId;

$freeCourseId = cpCourse(
    $publishedFreeSlug,
    'كورس مجاني منشور ' . $suffix,
    'Public free course ' . $suffix,
    'published',
    $instructorId,
    [
        'level'      => 'beginner',
        'duration'   => '1 hour',
        'is_free'    => 1,
        'sort_order' => 1,
    ]
);
$courseIds[] = $freeCourseId;

$draftCourseId = cpCourse(
    $draftSlug,
    'كورس مسودة ' . $suffix,
    'Draft course ' . $suffix,
    'draft',
    $instructorId
);
$courseIds[] = $draftCourseId;

$archivedCourseId = cpCourse(
    $archivedSlug,
    'كورس مؤرشف ' . $suffix,
    'Archived course ' . $suffix,
    'archived',
    $instructorId
);
$courseIds[] = $archivedCourseId;

for ($index = 1; $index <= 11; $index++) {
    $courseIds[] = cpCourse(
        $slugBase . '-extra-' . $index,
        'كورس إضافي ' . $index . ' ' . $suffix,
        'Extra course ' . $index . ' ' . $suffix,
        'published',
        $instructorId,
        ['sort_order' => 100 + $index, 'duration' => $index . ' hours']
    );
}

$paidSectionId = cpSection($paidCourseId, 'القسم الأول ' . $suffix, 'First section ' . $suffix);
$freeSectionId = cpSection($freeCourseId, 'قسم الكورس المجاني ' . $suffix, 'Free course section ' . $suffix);

$freeTextLessonId = cpLesson(
    $paidCourseId,
    $paidSectionId,
    'درس مجاني نصي ' . $suffix,
    'Free text lesson ' . $suffix,
    [
        'content'          => 'FREE-TEXT-CONTENT-' . $suffix,
        'duration_seconds' => 95,
        'sort_order'       => 1,
        'is_free'          => 1,
    ]
);

$paidLessonId = cpLesson(
    $paidCourseId,
    $paidSectionId,
    'درس مدفوع ' . $suffix,
    'Paid lesson ' . $suffix,
    [
        'content'          => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'content_type'     => 'video',
        'duration_seconds' => 300,
        'sort_order'       => 2,
        'is_free'          => 0,
    ]
);

$youtubeLessonId = cpLesson(
    $paidCourseId,
    $paidSectionId,
    'درس يوتيوب مجاني ' . $suffix,
    'Free YouTube lesson ' . $suffix,
    [
        'content'      => 'https://youtu.be/dQw4w9WgXcQ',
        'content_type' => 'video',
        'sort_order'   => 3,
        'is_free'      => 1,
    ]
);

$invalidVideoLessonId = cpLesson(
    $paidCourseId,
    $paidSectionId,
    'درس فيديو غير صالح ' . $suffix,
    'Invalid video lesson ' . $suffix,
    [
        'content'      => 'https://example.com/video',
        'content_type' => 'video',
        'sort_order'   => 4,
        'is_free'      => 1,
    ]
);

cpLesson(
    $paidCourseId,
    $paidSectionId,
    'درس مخفي ' . $suffix,
    'Hidden lesson ' . $suffix,
    [
        'content'    => 'SENTINEL-HIDDEN-LESSON',
        'sort_order' => 5,
        'is_free'    => 1,
        'is_visible' => 0,
    ]
);

$freeCourseLessonId = cpLesson(
    $freeCourseId,
    $freeSectionId,
    'درس الكورس المجاني ' . $suffix,
    'Free course paid-flag lesson ' . $suffix,
    [
        'content'    => 'FREE-COURSE-UNLOCK-' . $suffix,
        'sort_order' => 1,
        'is_free'    => 0,
    ]
);

$freeFile   = cpStoredImage($paidCourseId, $freeTextLessonId);
$paidFile   = cpStoredImage($paidCourseId, $paidLessonId);

$guestJar = NV_BASE_PATH . '/storage/temp/phase4-public-' . getmypid() . '.txt';
@unlink($guestJar);

$cleanup = static function () use ($courseIds, $instructorId, $guestJar, $freeFile, $paidFile): void {
    foreach (array_reverse($courseIds) as $courseId) {
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    DB::execute('DELETE FROM nv_users WHERE id = ?', [$instructorId]);

    foreach ([$freeFile, $paidFile] as $file) {
        @unlink($file['absolute']);
    }

    cpRemoveTree(NV_BASE_PATH . '/storage/private/uploads/courses/' . $courseIds[0]);

    @unlink($guestJar);
};

function cpRemoveTree(string $directory): void
{
    $directory = rtrim(str_replace('\\', '/', $directory), '/');

    if ($directory === '' || !is_dir($directory)) {
        return;
    }

    $items = scandir($directory) ?: [];

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $directory . '/' . $item;

        if (is_dir($path)) {
            cpRemoveTree($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($directory);
}

// ------------------------------------------------------------------ tests

cpCheck('guests can open the Arabic catalogue without signing in', function () use ($base, $guestJar, $publishedPaidSlug, $slugBase, $suffix) {
    $page = cpHttp($base, $guestJar, 'GET', '/ar/courses');
    cpExpect($page['status'] === 200, 'catalogue status ' . $page['status']);
    cpExpect(str_contains($page['body'], 'data-catalog-form'), 'catalogue form missing');
    cpExpect(str_contains($page['body'], 'id="catalog-results"'), 'results root missing');
    cpExpect(str_contains($page['body'], 'كورس مدفوع منشور ' . $suffix), 'Arabic title missing');
    cpExpect(str_contains($page['body'], 'href="' . $base . '/ar/courses/' . $publishedPaidSlug . '"'), 'course link missing');
    cpExpect(str_contains($page['body'], 'Draft course ' . $suffix) === false, 'draft course leaked into catalogue');
    cpExpect(str_contains($page['body'], 'Archived course ' . $suffix) === false, 'archived course leaked into catalogue');
    cpExpect(str_contains($page['body'], '<meta name="robots" content="index,follow">'), 'catalogue is not indexable');
    cpExpect(stripos(cpHeader($page, 'x-robots-tag'), 'noindex') === false, 'catalogue header blocks indexing');
    cpExpect(str_contains($page['body'], '<link rel="canonical" href="' . $base . '/ar/courses">'), 'catalogue canonical missing');
    cpNoLeak($page['body'], 'catalogue');

    return 'published only';
});

cpCheck('the English catalogue and navbar expose the course link', function () use ($base, $guestJar, $suffix) {
    $page = cpHttp($base, $guestJar, 'GET', '/en/courses');
    cpExpect($page['status'] === 200, 'English catalogue status ' . $page['status']);
    cpExpect(str_contains($page['body'], 'Public paid course ' . $suffix), 'English title missing');
    cpExpect(str_contains($page['body'], 'Search by course title'), 'English search label missing');
    cpExpect(str_contains($page['body'], 'Intermediate'), 'English level label missing');
    cpExpect(str_contains($page['body'], 'href="' . $base . '/en/courses"'), 'navbar catalogue link missing');

    $home = cpHttp($base, $guestJar, 'GET', '/ar');
    cpExpect($home['status'] === 200, 'home status ' . $home['status']);
    cpExpect(str_contains($home['body'], 'href="' . $base . '/ar/courses"'), 'guest navbar link missing');
    cpExpect(str_contains($home['body'], 'الكورسات'), 'guest navbar label missing');

    return 'AR/EN labels';
});

cpCheck('catalogue JSON searches titles, filters levels and paginates', function () use ($base, $guestJar, $suffix, $publishedPaidSlug, $publishedFreeSlug, $baselinePublished, $baselineIntermediate) {
    $all = cpJson(cpHttp($base, $guestJar, 'GET', '/ar/courses/data', null, ['Accept: application/json']), 'catalogue JSON');
    cpExpect(($all['ok'] ?? null) === true, 'catalogue JSON not ok');
    cpExpect(($all['data']['pagination']['total'] ?? 0) === $baselinePublished + 13, 'published total ' . json_encode($all['data']['pagination'] ?? []));
    cpExpect(($all['data']['pagination']['pages'] ?? 0) === 2, 'pagination pages ' . json_encode($all['data']['pagination'] ?? []));
    cpExpect(($all['data']['pagination']['page'] ?? 0) === 1, 'first page mismatch');
    cpExpect(str_contains((string) ($all['data']['html'] ?? ''), 'كورس مدفوع منشور ' . $suffix), 'HTML fragment missing course');
    cpExpect(str_contains((string) ($all['data']['html'] ?? ''), 'Draft course ' . $suffix) === false, 'draft in JSON');

    $search = cpJson(
        cpHttp($base, $guestJar, 'GET', '/ar/courses/data?q=' . rawurlencode('Public paid course ' . $suffix), null, ['Accept: application/json']),
        'search JSON'
    );
    cpExpect(($search['data']['pagination']['total'] ?? 0) === 1, 'search total ' . json_encode($search['data']['pagination'] ?? []));
    cpExpect(str_contains((string) ($search['data']['html'] ?? ''), $publishedPaidSlug), 'search missed paid course');
    cpExpect(str_contains((string) ($search['data']['html'] ?? ''), $publishedFreeSlug) === false, 'search included unrelated course');

    $level = cpJson(
        cpHttp($base, $guestJar, 'GET', '/ar/courses/data?level=intermediate', null, ['Accept: application/json']),
        'level JSON'
    );
    cpExpect(($level['data']['pagination']['total'] ?? 0) === $baselineIntermediate + 1, 'level filter total ' . json_encode($level['data']['pagination'] ?? []));
    cpExpect(str_contains((string) ($level['data']['html'] ?? ''), $publishedPaidSlug), 'level filter missed paid course');
    cpExpect(str_contains((string) ($level['data']['html'] ?? ''), $publishedFreeSlug) === false, 'level filter included beginner');

    $second = cpJson(
        cpHttp($base, $guestJar, 'GET', '/ar/courses/data?page=2', null, ['Accept: application/json']),
        'page 2 JSON'
    );
    cpExpect(($second['data']['pagination']['page'] ?? 0) === 2, 'page 2 not clamped');
    cpExpect(count((array) ($second['data']['items'] ?? [])) === $baselinePublished + 1, 'page 2 item count');

    return '13 published, 2 pages';
});

cpCheck('published course details are localized and indexable', function () use ($base, $guestJar, $publishedPaidSlug, $suffix, $freeTextLessonId) {
    $ar = cpHttp($base, $guestJar, 'GET', '/ar/courses/' . $publishedPaidSlug);
    cpExpect($ar['status'] === 200, 'details status ' . $ar['status']);
    cpExpect(str_contains($ar['body'], 'كورس مدفوع منشور ' . $suffix), 'AR title missing');
    cpExpect(str_contains($ar['body'], 'القسم الأول ' . $suffix), 'AR section title missing');
    cpExpect(str_contains($ar['body'], 'درس مجاني نصي ' . $suffix), 'free lesson name missing');
    cpExpect(str_contains($ar['body'], 'درس مدفوع ' . $suffix), 'paid lesson name missing');
    cpExpect(str_contains($ar['body'], '01:35'), 'lesson duration missing');
    cpExpect(str_contains($ar['body'], 'course-lesson-lock'), 'paid lock icon missing');
    cpExpect(str_contains($ar['body'], '/ar/courses/' . $publishedPaidSlug . '/lesson/' . $freeTextLessonId), 'free start link missing');
    cpExpect(str_contains($ar['body'], 'درس مخفي ' . $suffix) === false, 'hidden lesson leaked');
    cpExpect(str_contains($ar['body'], 'SENTINEL-HIDDEN-LESSON') === false, 'hidden content leaked');
    cpExpect(str_contains($ar['body'], 'youtube.com/watch') === false, 'paid video URL leaked onto the course page');
    cpExpect(str_contains($ar['body'], '<meta name="robots" content="index,follow">'), 'details not indexable');
    cpExpect(str_contains($ar['body'], 'application/ld+json'), 'Course structured data missing');
    cpExpect(str_contains($ar['body'], '"@type":"Course"'), 'Course schema type missing');
    cpExpect(str_contains($ar['body'], 'hreflang="en"'), 'English hreflang missing');
    cpExpect(str_contains($ar['body'], 'hreflang="ar"'), 'Arabic hreflang missing');
    cpNoLeak($ar['body'], 'course details');

    $en = cpHttp($base, $guestJar, 'GET', '/en/courses/' . $publishedPaidSlug);
    cpExpect($en['status'] === 200, 'EN details status ' . $en['status']);
    cpExpect(str_contains($en['body'], 'Public paid course ' . $suffix), 'EN title missing');
    cpExpect(str_contains($en['body'], 'First section ' . $suffix), 'EN section title missing');
    cpExpect(str_contains($en['body'], 'Free text lesson ' . $suffix), 'EN lesson title missing');
    cpExpect(str_contains($en['body'], 'Description Free text lesson ' . $suffix), 'EN lesson description missing');

    return 'AR + EN';
});

cpCheck('draft and archived courses are not reachable', function () use ($base, $guestJar, $draftSlug, $archivedSlug, $suffix) {
    $draft = cpHttp($base, $guestJar, 'GET', '/ar/courses/' . $draftSlug);
    cpExpect($draft['status'] === 404, 'draft details status ' . $draft['status']);
    cpExpect(str_contains($draft['body'], 'Draft course ' . $suffix) === false, 'draft title leaked');

    $archived = cpHttp($base, $guestJar, 'GET', '/en/courses/' . $archivedSlug);
    cpExpect($archived['status'] === 404, 'archived details status ' . $archived['status']);

    return '404';
});

cpCheck('free lessons play without a session and serve free media', function () use ($base, $guestJar, $publishedPaidSlug, $suffix, $freeTextLessonId, $freeFile) {
    $page = cpHttp($base, $guestJar, 'GET', '/ar/courses/' . $publishedPaidSlug . '/lesson/' . $freeTextLessonId);
    cpExpect($page['status'] === 200, 'player status ' . $page['status']);
    cpExpect(str_contains($page['body'], 'FREE-TEXT-CONTENT-' . $suffix), 'free text missing');
    cpExpect(str_contains($page['body'], 'href="' . $base . '/ar/courses/' . $publishedPaidSlug . '"'), 'back to course missing');
    cpExpect(str_contains($page['body'], '/ar/media/lesson/' . $freeFile['id']), 'free media URL missing');
    cpExpect(str_contains($page['body'], '<meta name="robots" content="noindex,follow">'), 'player should not be indexed');
    cpNoLeak($page['body'], 'player');

    $media = cpHttp($base, $guestJar, 'GET', '/ar/media/lesson/' . $freeFile['id'], null, ['Accept: image/webp']);
    cpExpect($media['status'] === 200, 'free media status ' . $media['status']);
    cpExpect(stripos(cpHeader($media, 'content-type'), 'image/webp') !== false, 'free media type ' . cpHeader($media, 'content-type'));

    return '200 + image/webp';
});

cpCheck('valid YouTube lessons embed the privacy domain only', function () use ($base, $guestJar, $publishedPaidSlug, $youtubeLessonId, $suffix) {
    $page = cpHttp($base, $guestJar, 'GET', '/en/courses/' . $publishedPaidSlug . '/lesson/' . $youtubeLessonId);
    cpExpect($page['status'] === 200, 'YouTube player status ' . $page['status']);
    cpExpect(str_contains($page['body'], 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'), 'privacy embed missing');
    cpExpect(str_contains($page['body'], 'youtube.com/watch') === false, 'raw watch URL leaked: ' . cpAround($page['body'], 'youtube.com/watch'));
    cpExpect(str_contains($page['body'], 'Video is played through YouTube.'), 'YouTube notice missing');

    return 'embed + notice';
});

cpCheck('non-YouTube video URLs are rejected, not rendered', function () use ($base, $guestJar, $publishedPaidSlug, $invalidVideoLessonId) {
    $page = cpHttp($base, $guestJar, 'GET', '/ar/courses/' . $publishedPaidSlug . '/lesson/' . $invalidVideoLessonId);
    cpExpect($page['status'] === 200, 'invalid video status ' . $page['status']);
    cpExpect(str_contains($page['body'], '<iframe') === false, 'invalid video rendered an iframe');
    cpExpect(str_contains($page['body'], 'example.com') === false, 'arbitrary URL leaked');
    cpExpect(str_contains($page['body'], 'رابط الفيديو غير صالح'), 'invalid video message missing');

    return 'iframe blocked';
});

cpCheck('a free course unlocks every lesson for guests', function () use ($base, $guestJar, $publishedFreeSlug, $freeCourseLessonId, $suffix) {
    $page = cpHttp($base, $guestJar, 'GET', '/ar/courses/' . $publishedFreeSlug . '/lesson/' . $freeCourseLessonId);
    cpExpect($page['status'] === 200, 'free course player status ' . $page['status']);
    cpExpect(str_contains($page['body'], 'FREE-COURSE-UNLOCK-' . $suffix), 'free course content missing');
    cpExpect(str_contains($page['body'], 'badge-nv ok'), 'free badge missing');

    return 'unlocked';
});

cpCheck('paid lessons redirect to the course page without exposing content or media', function () use ($base, $guestJar, $publishedPaidSlug, $paidLessonId, $paidFile) {
    $player = cpHttp($base, $guestJar, 'GET', '/ar/courses/' . $publishedPaidSlug . '/lesson/' . $paidLessonId);
    cpExpect($player['status'] === 302, 'paid player status ' . $player['status']);
    $location = cpHeader($player, 'location');
    cpExpect(str_contains($location, '/ar/courses/' . $publishedPaidSlug . '?lesson=' . $paidLessonId), 'paid redirect target ' . $location);

    $course = cpHttp($base, $guestJar, 'GET', '/ar/courses/' . $publishedPaidSlug . '?lesson=' . $paidLessonId);
    cpExpect($course['status'] === 200, 'locked course page status ' . $course['status']);
    cpExpect(str_contains($course['body'], 'المحتوى متاح بعد الاشتراك'), 'subscription message missing');
    cpExpect(str_contains($course['body'], 'youtube.com/watch') === false, 'paid video URL leaked');
    cpExpect(str_contains($course['body'], '/media/lesson/' . $paidFile['id']) === false, 'paid file URL leaked');

    $media = cpHttp($base, $guestJar, 'GET', '/ar/media/lesson/' . $paidFile['id'], null, ['Accept: image/webp']);
    cpExpect($media['status'] === 404, 'paid media status ' . $media['status']);
    cpExpect(trim($media['body']) === '', 'paid media body not empty');
    cpNoLeak($media['body'], 'paid media');

    return '302 + 404';
});

cpCheck('hidden lessons are not playable by URL', function () use ($base, $guestJar, $publishedPaidSlug, $paidCourseId) {
    $hiddenId = (int) DB::scalar(
        'SELECT id FROM nv_course_lessons WHERE course_id = ? AND is_visible = 0 ORDER BY id DESC LIMIT 1',
        [$paidCourseId]
    );
    cpExpect($hiddenId > 0, 'hidden fixture missing');

    $player = cpHttp($base, $guestJar, 'GET', '/ar/courses/' . $publishedPaidSlug . '/lesson/' . $hiddenId);
    cpExpect($player['status'] === 404, 'hidden player status ' . $player['status']);
    cpExpect(str_contains($player['body'], 'SENTINEL-HIDDEN-LESSON') === false, 'hidden content leaked');

    return '404';
});

// ------------------------------------------------------------------ output

$cleanup();

foreach ($results as $row) {
    $label = $row['ok'] ? 'PASS' : 'FAIL';
    echo '[' . $label . '] ' . $row['name'] . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '') . PHP_EOL;
}

$failed = count(array_filter($results, static fn (array $row): bool => !$row['ok']));
echo str_repeat('-', 64) . PHP_EOL;
echo 'Result: ' . (count($results) - $failed) . ' passed, ' . $failed . ' failed, ' . count($results) . ' total' . PHP_EOL;

exit($failed === 0 ? 0 : 1);
