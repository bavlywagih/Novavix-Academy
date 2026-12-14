<?php

declare(strict_types=1);

/**
 * Phase 21 — purchase enquiries, instructor ratings and rating prompts.
 *
 * Run: php tests/phase21.php
 *
 * Only the isolated *_test database is used. Fixtures use the p21.
 * prefix and are removed afterwards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\InstructorRatings;
use App\Services\PurchaseRequests;
use App\Services\Reviews;

$results = [];

function p21Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p21Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p21Read(string $path): string
{
    $content = file_get_contents(NV_BASE_PATH . '/' . $path);
    p21Expect($content !== false, 'missing ' . $path);

    return (string) $content;
}

function p21RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p21Expect($id > 0, 'missing role ' . $name);

    return $id;
}

function p21User(int $roleId, string $first, string $last, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [$roleId, $first, $last, $email, password_hash('Test12345!', PASSWORD_DEFAULT)]
    );

    return (int) DB::lastInsertId();
}

$suffix   = bin2hex(random_bytes(4));
$slug     = 'p21-svc-' . $suffix;
$emails   = [
    'student'    => 'p21.' . $suffix . '.student@novavix.test',
    'instructor' => 'p21.' . $suffix . '.instructor@novavix.test',
];
$adminEmail  = 'p21.' . $suffix . '.admin@novavix.test';
$adminId     = 0;
$studentId = 0;
$instructorId = 0;
$courseId = 0;
$requestId = 0;
$cleanup = [];

try {
    $adminId      = p21User(p21RoleId('admin'), 'P21', 'Admin', $adminEmail);
    $studentId    = p21User(p21RoleId('student'), 'P21', 'Student', $emails['student']);
    $instructorId = p21User(p21RoleId('instructor'), 'P21', 'Instructor', $emails['instructor']);
    p21Expect($adminId > 0, 'admin fixture could not be created');

    DB::execute(
        'INSERT INTO nv_courses (title_ar, slug, summary_ar, price, status, instructor_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        ['دورة اختبار المرحلة 21', $slug, 'اختبار آلي', '500.00', 'published', $instructorId, $adminId, $adminId]
    );
    $courseId = (int) DB::lastInsertId();
    $cleanup[] = $courseId;

    p21Check('purchase requests table and services are available', function (): string {
        p21Expect(PurchaseRequests::available(), 'purchase table missing');

        return 'available';
    });

    p21Check('a valid enquiry is stored once and duplicates are refused', function () use ($studentId, $courseId, &$requestId): string {
        $first = PurchaseRequests::create($studentId, $courseId, '01012345678', 'أفضل التحويل');

        p21Expect(($first['ok'] ?? false) === true, 'first enquiry failed: ' . ($first['error'] ?? '?'));
        $requestId = (int) ($first['id'] ?? 0);
        p21Expect($requestId > 0, 'missing request id');

        $duplicate = PurchaseRequests::create($studentId, $courseId, '01012345678', 'مرة أخرى');
        p21Expect(($duplicate['error'] ?? '') === 'duplicate', 'duplicate was accepted');

        $open = PurchaseRequests::openFor($studentId, $courseId);
        p21Expect($open !== null && (string) $open['status'] === 'new', 'open enquiry not found');

        return 'stored + duplicate guarded';
    });

    p21Check('phone and note validation reject empty or oversized input', function () use ($studentId): string {
        $phone = PurchaseRequests::create($studentId, 99999999, '12', '');
        p21Expect(($phone['error'] ?? '') === 'phone', 'short phone accepted');

        $note = PurchaseRequests::create($studentId, 99999999, '01012345678', str_repeat('س', 1001));
        p21Expect(($note['error'] ?? '') === 'note', 'long note accepted');

        return 'validated';
    });

    p21Check('staff can move an enquiry and the counts follow', function () use ($adminId, &$requestId): string {
        $page = PurchaseRequests::adminPage($adminId, 'new');
        p21Expect(($page['ok'] ?? false) === true, 'admin page failed');
        p21Expect((int) ($page['counts']['new'] ?? 0) >= 1, 'new count missing');

        $updated = PurchaseRequests::setStatus($adminId, $requestId, 'contacted', 'تم الاتصال');
        p21Expect(($updated['ok'] ?? false) === true, 'status update failed');

        $after = PurchaseRequests::adminPage($adminId, 'contacted');
        p21Expect((int) ($after['counts']['contacted'] ?? 0) >= 1, 'contacted count missing');

        $invalid = PurchaseRequests::setStatus($adminId, $requestId, 'deleted', '');
        p21Expect(($invalid['error'] ?? '') === 'invalid', 'invalid status accepted');

        return 'contacted + counts';
    });

    p21Check('instructor ratings require enrolment and save once per pair', function () use ($studentId, $instructorId, $courseId): string {
        p21Expect(InstructorRatings::available(), 'instructor ratings table missing');

        $blocked = InstructorRatings::save($studentId, $instructorId, 5, 'بدون تسجيل');
        p21Expect(($blocked['error'] ?? '') === 'enrollment_required', 'un-enrolled rating accepted');

        DB::execute(
            'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, completed_at)
             VALUES (?, ?, "active", "self", NOW())',
            [$studentId, $courseId]
        );

        $saved = InstructorRatings::save($studentId, $instructorId, 5, 'شرح ممتاز');
        p21Expect(($saved['ok'] ?? false) === true, 'rating save failed: ' . ($saved['error'] ?? '?'));

        $summary = InstructorRatings::summary($instructorId);
        p21Expect((int) $summary['count'] === 1, 'summary count wrong');
        p21Expect(abs((float) $summary['average'] - 5.0) < 0.01, 'summary average wrong');

        $updated = InstructorRatings::save($studentId, $instructorId, 4, 'محدث');
        p21Expect(($updated['ok'] ?? false) === true, 'rating update failed');

        $own = InstructorRatings::own($studentId, $instructorId);
        p21Expect($own !== null && (int) $own['rating'] === 4, 'own rating not updated');

        return 'guarded + upserted';
    });

    p21Check('pending prompts hide after rating and course prompt targets completed courses', function () use ($studentId, $instructorId, $courseId): string {
        $instructorPrompts = InstructorRatings::pendingForStudent($studentId);
        p21Expect($instructorPrompts === [], 'rated instructor still prompts');

        $coursePrompt = Reviews::pendingForStudent($studentId);
        p21Expect($coursePrompt !== null && (int) $coursePrompt['id'] === $courseId, 'completed course prompt missing');

        return 'prompts cleared';
    });

    p21Check('the checkout enquiry form and admin page are wired in Arabic', function (): string {
        $checkout = p21Read('app/Views/student/checkout.php');
        $admin    = p21Read('app/Views/admin/purchase-requests/index.php');
        $lang     = p21Read('lang/ar.php');
        $routes   = p21Read('app/routes.php');

        p21Expect(strpos($checkout, 'student/purchase-requests') !== false, 'checkout form endpoint missing');
        p21Expect(strpos($checkout, 'request_pending') !== false, 'pending state missing');
        p21Expect(strpos($admin, 'admin-purchase-form') !== false, 'admin form missing');
        p21Expect(strpos($routes, "'/admin/purchase-requests'") !== false, 'admin route missing');
        p21Expect(strpos($lang, "'request_title'") !== false, 'Arabic enquiry copy missing');

        return 'wired';
    });

    p21Check('the periodic rating prompt uses a local weekly throttle', function (): string {
        $js = p21Read('assets/js/phase14.js');

        p21Expect(strpos($js, 'nv.ratingPrompt.lastShown') !== false, 'throttle key missing');
        p21Expect(strpos($js, 'showModal') !== false, 'dialog trigger missing');
        p21Expect(strpos($js, 'weekMs') !== false, 'weekly window missing');

        return 'weekly throttle';
    });

    p21Check('migrations add the two new tables without touching existing columns', function (): string {
        $purchase = p21Read('database/migrations/021_purchase_requests.sql');
        $ratings  = p21Read('database/migrations/022_instructor_ratings.sql');

        p21Expect(strpos($purchase, 'CREATE TABLE IF NOT EXISTS nv_purchase_requests') !== false, 'enquiry table missing');
        p21Expect(strpos($ratings, 'CREATE TABLE IF NOT EXISTS nv_instructor_ratings') !== false, 'ratings table missing');
        p21Expect(stripos($purchase . $ratings, 'DROP ') === false, 'destructive SQL found');
        p21Expect(stripos($purchase . $ratings, 'TRUNCATE') === false, 'TRUNCATE found');

        return 'additive only';
    });
} finally {
    // A new enquiry notifies every active staff member, including the seeded
    // admins, so those rows are removed by their dedupe keys.
    if ($requestId > 0) {
        try {
            DB::execute(
                'DELETE FROM nv_notifications
                 WHERE type IN ("purchase_request", "purchase_update")
                   AND dedupe_key IN (?, ?, ?)',
                [
                    'purchase-request.staff.' . $requestId,
                    'purchase-request.contacted.' . $requestId,
                    'purchase-request.closed.' . $requestId,
                ]
            );
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    foreach (array_reverse($cleanup) as $id) {
        try {
            DB::execute('DELETE FROM nv_purchase_requests WHERE course_id = ?', [$id]);
            DB::execute('DELETE FROM nv_instructor_ratings WHERE instructor_id = ?', [$instructorId]);
            DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$id]);
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$id]);
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    foreach ([$studentId, $instructorId, $adminId] as $id) {
        if ($id > 0) {
            try {
                // Audit and side tables keep the actor alive through FKs.
                DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_course_reviews WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_instructor_ratings WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_purchase_requests WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_course_enrollments WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_users WHERE id = ?', [$id]);
            } catch (Throwable $exception) {
                // Best-effort fixture cleanup.
            }
        }
    }
}

$passed = 0;

foreach ($results as $result) {
    if ($result['ok']) {
        $passed++;
        echo '[PASS] ' . $result['name'] . ($result['detail'] !== '' ? ' — ' . $result['detail'] : '') . PHP_EOL;
    } else {
        echo '[FAIL] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
    }
}

echo str_repeat('-', 64) . PHP_EOL;
echo 'Result: ' . $passed . ' passed, ' . (count($results) - $passed) . ' failed, ' . count($results) . ' total' . PHP_EOL;

exit($passed === count($results) ? 0 : 1);
