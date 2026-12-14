<?php

declare(strict_types=1);

/**
 * Phase 21 SP2 — instructor rating moderation (unit level).
 *
 * Run: php tests/phase21-ratings.php
 *
 * Isolated *_test database only. Fixtures use the p21rt. prefix and are
 * removed in the finally block.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';

use App\Core\Database as DB;
use App\Services\AdminAudit;
use App\Services\InstructorRatings;

$results = [];

function p21rtCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p21rtExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p21rtRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p21rtExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p21rtUser(string $role, string $first, string $last, string $email): int
{
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, "active")',
        [p21rtRoleId($role), $first, $last, $email, password_hash('Test12345!', PASSWORD_DEFAULT)]
    );

    return (int) DB::lastInsertId();
}

function p21rtEnrollAndRate(int $studentId, int $courseId, int $instructorId, int $rating, string $body): void
{
    DB::execute(
        'INSERT INTO nv_course_enrollments (user_id, course_id, status, source, completed_at)
         VALUES (?, ?, "active", "self", NOW())
         ON DUPLICATE KEY UPDATE completed_at = NOW()',
        [$studentId, $courseId]
    );

    $saved = InstructorRatings::save($studentId, $instructorId, $rating, $body);
    p21rtExpect(($saved['ok'] ?? false) === true, 'rating fixture failed: ' . ($saved['error'] ?? '?'));
}

function p21rtAuditRows(int $ratingId): array
{
    return DB::fetchAll(
        'SELECT * FROM nv_activity_log WHERE target_type = "instructor_rating" AND target_id = ? ORDER BY id ASC',
        [$ratingId]
    );
}

$suffix   = bin2hex(random_bytes(4));
$slug     = 'p21rt-' . $suffix;
$adminId     = 0;
$instructorA = 0;
$instructorB = 0;
$studentIds  = [];
$courseA     = 0;
$courseB     = 0;
$ratingIds   = [];

try {
    $adminId     = p21rtUser('admin', 'RT', 'Admin', 'p21rt.' . $suffix . '.admin@novavix.test');
    $instructorA = p21rtUser('instructor', 'منى', 'شعراوي', 'p21rt.' . $suffix . '.instA@novavix.test');
    $instructorB = p21rtUser('instructor', 'كريم', 'فتحي', 'p21rt.' . $suffix . '.instB@novavix.test');

    foreach (['A', 'B'] as $slot => $label) {
        $instructor = $label === 'A' ? $instructorA : $instructorB;
        $title      = 'دورة تقييم ' . $label;
        $courseSlug = $slug . '-' . strtolower($label);

        DB::execute(
            'INSERT INTO nv_courses (title_ar, slug, summary_ar, price, status, instructor_id, created_by, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$title, $courseSlug, 'اختبار آلي', '0.00', 'published', $instructor, $adminId, $adminId]
        );

        if ($label === 'A') {
            $courseA = (int) DB::lastInsertId();
        } else {
            $courseB = (int) DB::lastInsertId();
        }
    }

    p21rtCheck('the moderation list reports items, counts and joined names', function () use (
        $adminId, $instructorA, $instructorB, $courseA, $courseB, $suffix, &$studentIds, &$ratingIds
    ): string {
        for ($index = 1; $index <= 3; $index++) {
            $studentIds[] = p21rtUser('student', 'طالب' . $index, 'رد', 'p21rt.' . $suffix . '.s' . $index . '@novavix.test');
        }

        p21rtEnrollAndRate($studentIds[0], $courseA, $instructorA, 5, 'شرح مرتب وأمثلة كافية.');
        p21rtEnrollAndRate($studentIds[1], $courseA, $instructorA, 2, 'الصوت منخفض في بعض الدروس.');
        p21rtEnrollAndRate($studentIds[2], $courseB, $instructorB, 4, 'دورة جيدة وسريعة.');

        $ratingIds = array_map(static function (int $studentId) use ($instructorA, $instructorB): int {
            $row = DB::fetch(
                'SELECT id FROM nv_instructor_ratings WHERE user_id = ? AND instructor_id IN (?, ?)',
                [$studentId, $instructorA, $instructorB]
            );

            return (int) ($row['id'] ?? 0);
        }, $studentIds);

        $page = InstructorRatings::moderation(1, 'all');

        p21rtExpect(($page['counts']['all'] ?? 0) >= 3, 'all count missing');
        p21rtExpect(($page['counts']['published'] ?? 0) >= 3, 'published count missing');
        p21rtExpect(($page['pagination']['total'] ?? 0) === (int) $page['counts']['all'], 'total disagrees with counts');

        $mine = [];
        foreach ($page['items'] as $item) {
            if (in_array((int) $item['id'], $ratingIds, true)) {
                $mine[(int) $item['id']] = $item;
            }
        }

        p21rtExpect(count($mine) === 3, 'fixture ratings are not all listed');
        p21rtExpect(($mine[$ratingIds[0]]['instructor_first'] ?? '') === 'منى', 'instructor name missing');
        p21rtExpect(($mine[$ratingIds[0]]['student_first'] ?? '') === 'طالب1', 'student name missing');
        p21rtExpect((int) $mine[$ratingIds[0]]['shared_courses'] === 1, 'shared course count wrong');
        p21rtExpect((int) $page['items'][0]['created_at'] >= (int) end($page['items'])['created_at'], 'ordering is not newest first');

        return 'listed ' . count($mine) . ' rows with names';
    });

    p21rtCheck('hiding a rating removes it from the public summary and writes an audit row', function () use (
        $adminId, $instructorA, &$ratingIds
    ): string {
        $before = InstructorRatings::summary($instructorA);
        p21rtExpect($before['count'] === 2, 'expected two published ratings before hiding');

        $result = InstructorRatings::setStatus($ratingIds[0], 'hidden', $adminId);
        p21rtExpect(($result['ok'] ?? false) === true, 'hide failed: ' . ($result['error'] ?? '?'));
        p21rtExpect(($result['changed'] ?? false) === true, 'hide reported no change');

        $after = InstructorRatings::summary($instructorA);
        p21rtExpect($after['count'] === 1, 'hidden rating still counted');
        p21rtExpect(abs((float) $after['average'] - 2.0) < 0.01, 'hidden rating still averaged');

        $recent = InstructorRatings::recent($instructorA);
        foreach ($recent as $row) {
            p21rtExpect((int) $row['id'] !== $ratingIds[0], 'hidden rating still listed publicly');
        }

        $audit = p21rtAuditRows($ratingIds[0]);
        p21rtExpect(count($audit) === 1, 'audit row not written: ' . count($audit));
        p21rtExpect((string) $audit[0]['action'] === AdminAudit::INSTRUCTOR_RATING_STATUS_UPDATE, 'wrong audit action');
        p21rtExpect((int) $audit[0]['actor_user_id'] === $adminId, 'wrong audit actor');
        p21rtExpect(
            strpos((string) $audit[0]['metadata'], '"new_status":"hidden"') !== false
                && strpos((string) $audit[0]['metadata'], '"old_status":"published"') !== false,
            'audit metadata incomplete: ' . (string) $audit[0]['metadata']
        );

        $hiddenPage = InstructorRatings::moderation(1, 'hidden');
        $listed = array_column($hiddenPage['items'], 'id');
        p21rtExpect(in_array($ratingIds[0], array_map('intval', $listed), true), 'hidden tab misses the row');
        p21rtExpect((int) $hiddenPage['counts']['hidden'] === 1, 'hidden count wrong');

        return 'hidden, counted and audited';
    });

    p21rtCheck('a student edit does not launder a hidden rating back into public view', function () use (
        $instructorA, $studentIds, &$ratingIds
    ): string {
        $saved = InstructorRatings::save($studentIds[0], $instructorA, 5, 'عدّلت نصي بعد الإخفاء');
        p21rtExpect(($saved['ok'] ?? false) === true, 'edit failed');

        $row = DB::fetch('SELECT status, body, rating FROM nv_instructor_ratings WHERE id = ?', [$ratingIds[0]]);
        p21rtExpect((string) $row['status'] === 'hidden', 'the edit un-hidden itself: ' . $row['status']);
        p21rtExpect((int) $row['rating'] === 5, 'the edited rating was not stored');
        p21rtExpect(strpos((string) $row['body'], 'عدّلت') === 0, 'the edited body was not stored');

        $own = InstructorRatings::own($studentIds[0], $instructorA);
        p21rtExpect($own !== null && (string) $own['status'] === 'hidden', 'own() lost the hidden status for the hint');

        return 'hidden survives edits';
    });

    p21rtCheck('restoring publishes the rating again and a repeat decision still audits', function () use (
        $adminId, $instructorA, &$ratingIds
    ): string {
        $restored = InstructorRatings::setStatus($ratingIds[0], 'published', $adminId);
        p21rtExpect(($restored['ok'] ?? false) === true, 'restore failed');
        p21rtExpect((int) InstructorRatings::summary($instructorA)['count'] === 2, 'summary did not include the restored row');

        $repeat = InstructorRatings::setStatus($ratingIds[0], 'published', $adminId);
        p21rtExpect(($repeat['ok'] ?? false) === true, 'repeat decision failed');
        p21rtExpect(($repeat['changed'] ?? false) === false, 'repeat reported a change');
        p21rtExpect(count(p21rtAuditRows($ratingIds[0])) === 3, 'every decision must be audited');

        return 'restored + 3 audit rows';
    });

    p21rtCheck('invalid ids, states and anonymous actors are refused without writes', function () use (
        $adminId, $instructorA, &$ratingIds
    ): string {
        p21rtExpect((InstructorRatings::setStatus(0, 'hidden', $adminId)['error'] ?? '') === 'invalid', 'id 0 accepted');
        p21rtExpect((InstructorRatings::setStatus($ratingIds[0], 'deleted', $adminId)['error'] ?? '') === 'invalid', 'unknown status accepted');
        p21rtExpect((InstructorRatings::setStatus($ratingIds[0], 'published', 0)['error'] ?? '') === 'forbidden', 'anonymous actor accepted');
        p21rtExpect((InstructorRatings::setStatus(99999999, 'hidden', $adminId)['error'] ?? '') === 'not_found', 'missing row reported as found');

        $row = DB::fetch('SELECT status FROM nv_instructor_ratings WHERE id = ?', [$ratingIds[0]]);
        p21rtExpect((string) $row['status'] === 'published', 'a refused call mutated the row');
        p21rtExpect(count(p21rtAuditRows($ratingIds[0])) === 3, 'a refused call wrote an audit row');
        p21rtExpect((int) InstructorRatings::summary($instructorA)['count'] === 2, 'summary drifted');

        return 'guarded';
    });

    p21rtCheck('the staff search matches instructor, student and body text safely', function () use (
        $instructorA, $instructorB, &$ratingIds
    ): string {
        $mine = array_map('intval', $ratingIds);
        $only = static function (array $page) use ($mine): array {
            return array_values(array_filter(array_map('intval', array_column($page['items'], 'id')),
                static fn (int $id): bool => in_array($id, $mine, true)));
        };

        $byInstructor = InstructorRatings::moderation(1, 'all', 'منى');
        $byStudent    = InstructorRatings::moderation(1, 'all', 'طالب2');
        $byBody       = InstructorRatings::moderation(1, 'all', 'الصوت منخفض');
        $wildcard     = InstructorRatings::moderation(1, 'all', '%');
        $empty        = InstructorRatings::moderation(1, 'all', '   ');
        $all          = InstructorRatings::moderation(1, 'all');

        $found = $only($byInstructor);
        sort($found);
        $expected = [$ratingIds[0], $ratingIds[1]];
        sort($expected);

        p21rtExpect($found === $expected, 'instructor search: ' . implode(',', $found));
        p21rtExpect($only($byStudent) === [$ratingIds[1]], 'student search: ' . implode(',', $only($byStudent)));
        p21rtExpect($only($byBody) === [$ratingIds[1]], 'body search: ' . implode(',', $only($byBody)));
        p21rtExpect($wildcard['items'] === [], 'a bare wildcard matched everything');
        p21rtExpect((int) $empty['pagination']['total'] === (int) $all['pagination']['total'],
            'a blank search changed the result set');
        p21rtExpect((int) $empty['counts']['all'] === (int) $all['counts']['all'], 'blank search lost the counts');
        p21rtExpect((int) $empty['counts']['all'] >= 3, 'counts vanished with a blank search');

        return 'search scoped correctly';
    });

    p21rtCheck('the list paginates fully and clamps an out-of-range page', function () use (
        $adminId, $instructorB, $courseB, $suffix
    ): string {
        $baseline = (int) InstructorRatings::moderation(1, 'all')['pagination']['total'];
        $hiddenBefore = (int) InstructorRatings::counts()['hidden'];
        $extra = [];

        for ($index = 1; $index <= 22; $index++) {
            $studentId = p21rtUser('student', 'مجموعة', (string) $index, 'p21rt.' . $suffix . '.g' . $index . '@novavix.test');
            $extra[]   = $studentId;
            p21rtEnrollAndRate($studentId, $courseB, $instructorB, 3, 'تقييم مجموعة ' . $index);
        }

        $perPage = InstructorRatings::ADMIN_PER_PAGE;
        $page1   = InstructorRatings::moderation(1, 'all');
        $total   = (int) $page1['pagination']['total'];
        $pages   = (int) $page1['pagination']['pages'];

        p21rtExpect($total === $baseline + 22, 'total did not follow the new rows: ' . $total . ' vs ' . ($baseline + 22));
        p21rtExpect($pages === (int) ceil($total / $perPage), 'page count wrong: ' . $pages);
        p21rtExpect(count($page1['items']) === $perPage, 'first page is not full: ' . count($page1['items']));

        $seen = [];
        for ($number = 1; $number <= $pages; $number++) {
            foreach (InstructorRatings::moderation($number, 'all')['items'] as $item) {
                $seen[] = (int) $item['id'];
            }
        }

        p21rtExpect(count($seen) === $total, 'walked ' . count($seen) . ' rows of ' . $total);
        p21rtExpect(count($seen) === count(array_unique($seen)), 'a rating appears on two pages');

        $climb = InstructorRatings::moderation(999, 'all');
        p21rtExpect((int) $climb['pagination']['page'] === $pages, 'page 999 was not clamped to ' . $pages);
        p21rtExpect((int) $climb['pagination']['pages'] === $pages, 'clamped page lost its total');

        $target = (int) DB::scalar('SELECT id FROM nv_instructor_ratings WHERE user_id = ?', [$extra[0]]);
        $hidden = InstructorRatings::setStatus($target, 'hidden', $adminId);
        p21rtExpect(($hidden['ok'] ?? false) === true, 'batch hide failed');
        p21rtExpect((int) InstructorRatings::counts()['hidden'] === $hiddenBefore + 1, 'hidden count did not move by one');
        p21rtExpect((int) InstructorRatings::moderation(1, 'all')['pagination']['total'] === $total,
            'hiding must not remove the row from the all tab');

        return 'total=' . $total . ' pages=' . $pages;
    });

    p21rtCheck('the moderation view and routes are wired for staff only', function (): string {
        $view   = file_get_contents(NV_BASE_PATH . '/app/Views/admin/instructor-ratings.php');
        $routes = file_get_contents(NV_BASE_PATH . '/app/routes.php');
        $nav    = file_get_contents(NV_BASE_PATH . '/app/Views/admin/partials/nav.php');
        $public = file_get_contents(NV_BASE_PATH . '/app/Views/instructor/show.php');

        p21rtExpect(is_string($view) && $view !== '', 'moderation view missing');
        p21rtExpect(strpos((string) $view, 'admin/instructor-ratings/') !== false, 'moderation form endpoint missing');
        p21rtExpect(strpos((string) $view, 'data-guard-submit') !== false, 'double-submit guard not used');
        p21rtExpect(strpos((string) $routes, "'/admin/instructor-ratings'") !== false, 'GET route missing');
        p21rtExpect(strpos((string) $routes, "'/admin/instructor-ratings/{id}/status'") !== false, 'POST route missing');
        p21rtExpect(substr_count((string) $routes, "new Permission('admin.access')") > 4, 'permission middleware count dropped');
        p21rtExpect(strpos((string) $nav, 'phase21.admin.nav_ratings') !== false, 'nav link missing');
        p21rtExpect(strpos((string) $public, 'instructor_rating.hidden_note') !== false, 'student hint missing');

        return 'wired';
    });
} finally {
    foreach ($ratingIds as $id) {
        if ($id > 0) {
            try {
                DB::execute('DELETE FROM nv_activity_log WHERE target_type = "instructor_rating" AND target_id = ?', [$id]);
            } catch (Throwable $exception) {
                // Best-effort fixture cleanup.
            }
        }
    }

    foreach ([$courseA, $courseB] as $id) {
        if ($id > 0) {
            try {
                DB::execute('DELETE FROM nv_instructor_ratings WHERE instructor_id IN (?, ?)', [$instructorA, $instructorB]);
                DB::execute('DELETE FROM nv_course_enrollments WHERE course_id = ?', [$id]);
                DB::execute('DELETE FROM nv_courses WHERE id = ?', [$id]);
            } catch (Throwable $exception) {
                // Best-effort fixture cleanup.
            }
        }
    }

    $allUsers = array_merge($studentIds, [$adminId, $instructorA, $instructorB], p21rtBulkStudents($suffix));

    foreach ($allUsers as $id) {
        if ($id > 0) {
            try {
                DB::execute('DELETE FROM nv_instructor_ratings WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_activity_log WHERE actor_user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_course_enrollments WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_rate_limits WHERE identifier = ?', ['u' . $id]);
                DB::execute('DELETE FROM nv_users WHERE id = ?', [$id]);
            } catch (Throwable $exception) {
                // Best-effort fixture cleanup.
            }
        }
    }
}

/**
 * Ids of every generated group student, collected straight from the database so
 * a crash halfway through the pagination fixture is still cleaned up.
 */
function p21rtBulkStudents(string $suffix): array
{
    try {
        $rows = DB::fetchAll(
            'SELECT id FROM nv_users WHERE email LIKE ?',
            ['p21rt.' . $suffix . '.g%@novavix.test']
        );
    } catch (Throwable $exception) {
        return [];
    }

    return array_map('intval', array_column($rows, 'id'));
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
