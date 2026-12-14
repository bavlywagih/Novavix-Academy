<?php

declare(strict_types=1);

/**
 * Phase 22 — disposable homepage fixture (published course + published review).
 *
 *   php tests/phase22-home-fixture.php create
 *   php tests/phase22-home-fixture.php cleanup
 *
 * Only the isolated *_test database is touched.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;

$action    = $argv[1] ?? 'create';
$stateFile = __DIR__ . '/storage/phase22-home-fixture.json';

function p22hState(string $file): array
{
    return is_file($file) ? (array) (json_decode((string) file_get_contents($file), true) ?: []) : [];
}

if ($action === 'cleanup') {
    $state = p22hState($stateFile);
    $courseId = (int) ($state['course_id'] ?? 0);
    $userId = (int) ($state['user_id'] ?? 0);

    if ($courseId > 0) {
        DB::execute('DELETE FROM nv_course_reviews WHERE course_id = ?', [$courseId]);
        DB::execute('DELETE FROM nv_courses WHERE id = ?', [$courseId]);
    }

    if ($userId > 0) {
        DB::execute('DELETE FROM nv_users WHERE id = ?', [$userId]);
    }

    @unlink($stateFile);
    echo "clean course={$courseId} user={$userId}\n";
    exit(0);
}

if ($action !== 'create') {
    exit("usage: create|cleanup\n");
}

$suffix   = bin2hex(random_bytes(4));
$roleId   = (int) DB::scalar("SELECT id FROM nv_roles WHERE name = 'student'");

DB::execute(
    'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status, last_login_at)
     VALUES (?, ?, ?, ?, ?, "active", NOW())',
    [$roleId, 'سارة', 'التجربة', 'p22.home.' . $suffix . '@example.test', password_hash('Phase22HomeUi12345!', PASSWORD_DEFAULT)]
);
$userId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, level, duration, price, is_free,
                             status, is_featured, created_by, updated_by)
     VALUES (?, ?, ?, ?, "beginner", "ساعة", "0.00", 1, "published", 1, ?, ?)',
    ['كورس الصفحة الرئيسية ' . $suffix, 'p22-home-' . $suffix, 'ملخص تجريبي', 'وصف تجريبي', $userId, $userId]
);
$courseId = (int) DB::lastInsertId();

DB::execute(
    'INSERT INTO nv_course_reviews (course_id, user_id, rating, body, status)
     VALUES (?, ?, 5, ?, "published")',
    [$courseId, $userId, 'تجربة تعلم ممتازة وشرح واضح خطوة بخطوة.']
);

file_put_contents($stateFile, json_encode([
    'suffix'    => $suffix,
    'user_id'   => $userId,
    'course_id' => $courseId,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "created suffix={$suffix} course={$courseId}\n";
