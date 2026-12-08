<?php

declare(strict_types=1);

/**
 * Phase 10.1 — runtime/test schema parity.
 *
 * Run against the normal test database (13 migrations):
 *   php tests/runtime-parity.php
 *
 * Run against a legacy clone at 11 migrations:
 *   NV_TEST_DB_NAME=novavix_academy_legacy_test php tests/runtime-parity.php
 *
 * The test adapts its expectations to the migration count, so the same file
 * proves that the 11-migration path degrades safely (no blocks, no orders, no
 * discount windows) and that the 13-migration path enables them. It never
 * connects to the runtime database; the caller must pass an isolated *_test
 * database through the existing NV_TEST_DB_NAME switch.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\AdminCourseContent;
use App\Services\AdminCourses;
use App\Services\CourseBlocks;
use App\Services\CoursePricing;
use App\Services\OrderService;
use App\Services\PaymentMethodsService;
use App\Services\Schema;

$results = [];

function rpCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function rpExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$migrations = (int) DB::scalar('SELECT COUNT(*) FROM nv_schema_migrations');
$hasOrders = Schema::hasTable('nv_course_orders');
$hasBlocks = Schema::hasTable('nv_course_content_blocks');
$hasDiscounts = Schema::hasColumn('nv_courses', 'discount_starts_at');

$adminRole = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'admin'");
$email = 'phase10.parity.' . bin2hex(random_bytes(4)) . '@novavix.test';

DB::execute(
    'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
     VALUES (?, ?, ?, ?, ?, ?)',
    [$adminRole, 'Parity', 'Admin', $email, password_hash('ParityPass12345', PASSWORD_DEFAULT), 'active']
);
$adminId = (int) DB::lastInsertId();
$adminRow = DB::fetch('SELECT session_version FROM nv_users WHERE id = ?', [$adminId]);
$_SESSION['auth_user_id']         = $adminId;
$_SESSION['auth_session_version'] = (int) $adminRow['session_version'];
$_SESSION['auth_started_at']      = time();
$_SESSION['auth_last_seen']       = time();

$courseId = 0;

try {
    rpCheck('schema guards report the real migration state', function () use ($migrations, $hasOrders, $hasBlocks, $hasDiscounts) {
        rpExpect(CourseBlocks::supported() === $hasBlocks, 'CourseBlocks guard mismatch');
        rpExpect(OrderService::available() === $hasOrders, 'OrderService guard mismatch');
        rpExpect(PaymentMethodsService::available() === $hasOrders, 'PaymentMethods guard mismatch');
        rpExpect(CoursePricing::supportsDiscountDates() === $hasDiscounts, 'discount guard mismatch');

        return $migrations . ' migrations; blocks=' . ($hasBlocks ? 'on' : 'off')
            . ' orders=' . ($hasOrders ? 'on' : 'off');
    });

    $slug = 'p10parity-' . bin2hex(random_bytes(4));

    rpCheck('course creation works with or without the newer columns', function () use ($adminId, $slug, &$courseId) {
        $created = AdminCourses::create($adminId, [
            'title_ar' => 'كورس توافق',
            'title_en' => 'Parity course',
            'slug' => $slug,
            'summary_ar' => 'ملخص',
            'summary_en' => 'Summary',
            'description_ar' => 'وصف',
            'description_en' => 'Description',
            'level' => 'beginner',
            'duration' => '1 hour',
            'price' => '',
            'discount_price' => '',
            'discount_starts_at' => '01/12/2099',
            'discount_ends_at' => '02/12/2099',
            'is_free' => '1',
            'status' => 'published',
        ]);
        rpExpect(($created['ok'] ?? null) === true, 'create failed: ' . json_encode($created));
        $courseId = (int) $created['id'];

        return 'course #' . $courseId;
    });

    $sectionId = 0;
    $lessonId = 0;

    rpCheck('a legacy lesson keeps its plain content and never queries missing tables', function () use ($adminId, &$courseId, &$sectionId, &$lessonId, $slug) {
        $section = AdminCourseContent::createSection($adminId, $courseId, [
            'title_ar' => 'قسم', 'title_en' => 'Section', 'summary_ar' => '', 'summary_en' => '',
        ]);
        rpExpect(($section['ok'] ?? null) === true, 'section failed: ' . json_encode($section));
        $sectionId = (int) $section['id'];

        $lesson = AdminCourseContent::createLesson($adminId, $courseId, $sectionId, [
            'title_ar' => 'درس قديم',
            'title_en' => 'Legacy lesson',
            'description_ar' => '',
            'description_en' => '',
            'content' => 'Legacy body text',
            'content_type' => 'text',
            'duration_seconds' => '60',
            'is_free' => '1',
            'is_visible' => '1',
        ]);
        rpExpect(($lesson['ok'] ?? null) === true, 'lesson failed: ' . json_encode($lesson));
        $lessonId = (int) $lesson['id'];

        $tree = AdminCourseContent::publicTree($slug, $lessonId, 0);
        rpExpect(($tree['ok'] ?? null) === true, 'public tree failed: ' . json_encode($tree));
        rpExpect((string) ($tree['selected']['content'] ?? '') === 'Legacy body text', 'legacy content missing');
        rpExpect((array) ($tree['selected']['blocks'] ?? []) === [], 'unexpected blocks');

        return 'legacy content intact';
    });

    rpCheck('block writes behave according to the schema', function () use ($adminId, &$courseId, &$lessonId, $slug) {
        $result = CourseBlocks::create($adminId, $courseId, $lessonId, [
            'type' => 'text', 'body_ar' => 'بلوك', 'body_en' => 'Block',
        ]);

        if (!CourseBlocks::supported()) {
            rpExpect(($result['ok'] ?? null) === false, 'blocks accepted without schema');
            rpExpect((string) ($result['reason'] ?? '') === 'unavailable', 'reason ' . ($result['reason'] ?? ''));

            return 'refused safely';
        }

        rpExpect(($result['ok'] ?? null) === true, 'block failed: ' . json_encode($result));
        $tree = AdminCourseContent::publicTree($slug, $lessonId, 0);
        rpExpect((array) ($tree['selected']['blocks'] ?? []) !== [], 'block missing from public tree');

        return 'block created';
    });
} finally {
    if ($courseId > 0) {
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    DB::execute('DELETE FROM nv_users WHERE id = ?', [$adminId]);
}

$passed = 0;
$failed = 0;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'] . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        $failed++;
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo 'Result: ' . $passed . ' passed, ' . $failed . ' failed, ' . count($results) . ' total' . PHP_EOL;

exit($failed > 0 ? 1 : 0);
