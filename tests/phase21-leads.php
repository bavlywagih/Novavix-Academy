<?php

declare(strict_types=1);

/**
 * Phase 21 SP3 — purchase enquiry notifications (unit level).
 *
 * Run: php tests/phase21-leads.php
 *
 * Isolated *_test database only. Fixtures use the p21l-/phase21.leads. prefix
 * and every row they create (including notifications) is removed in the finally
 * block, so repeated runs stay deterministic.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\PurchaseRequests;

$results = [];

function p21lCheck(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p21lExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function p21lRoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p21lExpect($id > 0, 'missing role ' . $name);

    return $id;
}

function p21lUser(string $role, string $first, string $email, string $status = 'active'): int
{
    // The seeded admin/super_admin roles already carry orders.review, so a new
    // user only needs the role id: no permission rows are invented here.
    DB::execute(
        'INSERT INTO nv_users (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [p21lRoleId($role), $first, 'leads', $email, password_hash('Test12345!', PASSWORD_DEFAULT), $status]
    );

    return (int) DB::lastInsertId();
}

/**
 * @return array<int, array<string, mixed>>
 */
function p21lNotifs(int $userId, string $type): array
{
    return DB::fetchAll(
        'SELECT * FROM nv_notifications WHERE user_id = ? AND type = ? ORDER BY id ASC',
        [$userId, $type]
    );
}

function p21lRead(string $path): string
{
    $content = file_get_contents(NV_BASE_PATH . '/' . $path);
    p21lExpect($content !== false, 'missing ' . $path);

    return (string) $content;
}

$suffix      = bin2hex(random_bytes(4));
$slug        = 'p21l-' . $suffix;
$adminId     = 0;
$superId     = 0;
$pausedId    = 0;
$instructorId = 0;
$studentId   = 0;
$secondStudent = 0;
$courseId    = 0;
$requestIds  = [];

try {
    p21lCheck('the fixture has the tables the lead flow needs', function () use ($suffix, $slug): string {
        p21lExpect(PurchaseRequests::available(), 'nv_purchase_requests missing');
        p21lExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_roles WHERE name IN ("admin","super_admin")') > 0, 'missing staff roles');
        p21lExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_permissions WHERE name = "orders.review"') === 1, 'orders.review permission missing');

        $base = 'phase21.leads.' . $suffix;

        $GLOBALS['adminId']       = p21lUser('admin', 'مدير', $base . '.admin@novavix.test');
        $GLOBALS['superId']       = p21lUser('super_admin', 'مشرف عام', $base . '.super@novavix.test');
        $GLOBALS['pausedId']      = p21lUser('admin', 'مدير موقوف', $base . '.paused@novavix.test', 'suspended');
        $GLOBALS['instructorId']  = p21lUser('instructor', 'مدرب', $base . '.inst@novavix.test');
        $GLOBALS['studentId']     = p21lUser('student', 'طالب', $base . '.student@novavix.test');
        $GLOBALS['secondStudent'] = p21lUser('student', 'طالبة', $base . '.student2@novavix.test');

        DB::execute(
            'INSERT INTO nv_courses (title_ar, slug, summary_ar, description_ar, price, status, instructor_id, created_by, updated_by)
             VALUES (?, ?, ?, ?, 950, "published", ?, ?, ?)',
            ['كورس تنبيهات الطلبات', $slug, 'ملخص', 'وصف.', $GLOBALS['instructorId'], $GLOBALS['adminId'], $GLOBALS['adminId']]
        );
        $GLOBALS['courseId'] = (int) DB::lastInsertId();

        return 'fixture ready';
    });

    p21lCheck('a new enquiry reaches every active staff member and nobody else', function (): string {
        $before = (int) DB::scalar('SELECT COUNT(*) FROM nv_purchase_requests');
        $made   = PurchaseRequests::create($GLOBALS['studentId'], $GLOBALS['courseId'], '01012345678', 'أفضل التحويل البنكي');
        p21lExpect(($made['ok'] ?? false) === true, 'create failed: ' . ($made['error'] ?? '?'));

        $id = (int) $made['id'];
        $GLOBALS['requestIds'][] = $id;

        p21lExpect((int) DB::scalar('SELECT COUNT(*) FROM nv_purchase_requests') === $before + 1, 'row not stored');

        $admins = p21lNotifs($GLOBALS['adminId'], 'purchase_request');
        $supers = p21lNotifs($GLOBALS['superId'], 'purchase_request');
        p21lExpect(count($admins) === 1, 'admin got ' . count($admins) . ' notifications');
        p21lExpect(count($supers) === 1, 'super_admin got ' . count($supers) . ' notifications');
        p21lExpect(count(p21lNotifs($GLOBALS['pausedId'], 'purchase_request')) === 0, 'suspended staff was notified');
        p21lExpect(count(p21lNotifs($GLOBALS['instructorId'], 'purchase_request')) === 0, 'instructor was notified');
        p21lExpect(count(p21lNotifs($GLOBALS['studentId'], 'purchase_request')) === 0, 'student was notified as staff');

        return 'stored row ' . $id;
    });

    p21lCheck('the staff notification carries the lead and links to the queue row', function (): string {
        $row = p21lNotifs($GLOBALS['adminId'], 'purchase_request')[0] ?? null;
        p21lExpect($row !== null, 'no staff notification');

        $title = (string) $row['title_ar'];
        $body  = (string) $row['body_ar'];
        $url   = (string) $row['url'];

        p21lExpect(str_contains($title, 'كورس تنبيهات الطلبات'), 'course title missing: ' . $title);
        p21lExpect(str_contains($body, '01012345678'), 'phone missing: ' . $body);
        p21lExpect(str_contains($body, 'طالب'), 'student name missing: ' . $body);
        p21lExpect(str_contains($url, 'admin/purchase-requests'), 'wrong target: ' . $url);
        p21lExpect(str_contains($url, 'status=new'), 'target does not open the new tab: ' . $url);
        p21lExpect(str_contains($url, '#purchase-' . $GLOBALS['requestIds'][0]), 'target does not anchor the row: ' . $url);

        return $title . ' / ' . $body;
    });

    p21lCheck('re-running the staff notification cannot duplicate it', function (): string {
        $id   = $GLOBALS['requestIds'][0];
        $sent = PurchaseRequests::notifyStaff($id);
        p21lExpect($sent >= 1, 'notifyStaff returned ' . $sent);
        p21lExpect(count(p21lNotifs($GLOBALS['adminId'], 'purchase_request')) === 1, 'staff notification duplicated');

        $missing = PurchaseRequests::create($GLOBALS['secondStudent'], $GLOBALS['courseId'], '01098765432', '');
        p21lExpect(($missing['ok'] ?? false) === true, 'second enquiry failed');
        $GLOBALS['requestIds'][] = (int) $missing['id'];

        p21lExpect(PurchaseRequests::notifyStaff(0) === 0, 'id 0 notified someone');
        p21lExpect(PurchaseRequests::notifyStaff(99999999) === 0, 'unknown id notified someone');
        p21lExpect(count(p21lNotifs($GLOBALS['adminId'], 'purchase_request')) === 2, 'second lead did not reach staff');

        return 'deduped + second lead';
    });

    p21lCheck('staff recipients stay capped and put super admins first', function (): string {
        $method = new ReflectionMethod(PurchaseRequests::class, 'staffRecipients');
        $method->setAccessible(true);

        $all   = $method->invoke(null);
        $two   = $method->invoke(null, 2);
        p21lExpect(is_array($all) && is_array($two), 'staffRecipients did not return an array');
        p21lExpect(count($all) <= PurchaseRequests::STAFF_NOTIFY_LIMIT, 'cap ignored: ' . count($all));
        p21lExpect(count($two) <= 2 && count($two) >= 1, 'limit not applied: ' . count($two));

        foreach ($two as $id) {
            $row = DB::fetch('SELECT r.name, u.status FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id WHERE u.id = ?', [$id]);
            p21lExpect($row !== null, 'unknown staff id ' . $id);
            p21lExpect(in_array((string) $row['name'], ['admin', 'super_admin'], true), 'non-staff id notified: ' . (string) $row['name']);
            p21lExpect((string) $row['status'] === 'active', 'inactive staff id notified');
        }

        $firstRole = (string) DB::scalar(
            'SELECT r.name FROM nv_users u INNER JOIN nv_roles r ON r.id = u.role_id WHERE u.id = ?',
            [$two[0]]
        );
        p21lExpect($firstRole === 'super_admin', 'super admins are not first: got ' . $firstRole);

        return count($all) . ' staff, capped at ' . PurchaseRequests::STAFF_NOTIFY_LIMIT;
    });

    p21lCheck('the recipient cap rotates to staff that have not heard about a lead', function () use ($suffix): string {
        /*
         * A cap ordered by seniority alone quietly mutes the newest staff once a
         * team is bigger than the cap. Ranking by "when did this account last get
         * a lead alert" keeps the same write bound but reaches everybody, so the
         * never-alerted admin must be picked before an admin alerted a week ago.
         */
        $base = 'phase21.leads.' . $suffix . '.rot';
        $quiet   = p21lUser('admin', 'مدير صامت', $base . '.quiet@novavix.test');
        $recent  = p21lUser('admin', 'مدير نشط', $base . '.recent@novavix.test');
        $ancient = p21lUser('admin', 'مدير قديم', $base . '.ancient@novavix.test');

        $alert = static function (int $userId, string $whenSql) use ($suffix): void {
            DB::execute(
                'INSERT INTO nv_notifications (user_id, type, title_ar, title_en, body_ar, body_en, url, dedupe_key, created_at)
                 VALUES (?, "purchase_request", ?, ?, ?, ?, ?, ?, ' . $whenSql . ')',
                [$userId, 'طلب شراء', 'lead', 'تفاصيل', 'body', '/ar/admin/purchase-requests', 'phase21.leads.' . $suffix . '.rot.' . $userId]
            );
        };
        $alert($recent, 'NOW()');
        $alert($ancient, 'DATE_SUB(NOW(), INTERVAL 7 DAY)');

        $method = new ReflectionMethod(PurchaseRequests::class, 'staffRecipients');
        $method->setAccessible(true);
        $order = $method->invoke(null);
        p21lExpect(is_array($order) && $order !== [], 'no recipients resolved');

        $rank = static function (int $id) use ($order): int {
            $at = array_search($id, $order, true);
            return $at === false ? PHP_INT_MAX : $at;
        };
        p21lExpect($rank($quiet) < $rank($ancient), 'week-old admin outranks the never-alerted one');
        p21lExpect($rank($ancient) < $rank($recent), 'recently-alerted admin outranks the older one');
        p21lExpect($rank($quiet) !== PHP_INT_MAX, 'never-alerted admin was dropped from the window');

        /* A second pass must not re-notify: dedupe stays per request, not per staff. */
        $quietAgain = p21lNotifs($quiet, 'purchase_request');
        p21lExpect(count($quietAgain) === 0, 'rotation invented a notification for the quiet admin');

        return 'quiet=' . $rank($quiet) . ' ancient=' . $rank($ancient) . ' recent=' . $rank($recent);
    });

    p21lCheck('counts() is shared by the tabs and the sidebar badge', function (): string {
        $counts = PurchaseRequests::counts();
        p21lExpect(isset($counts['new'], $counts['contacted'], $counts['closed']), 'unexpected shape: ' . json_encode(array_keys($counts)));

        $page = PurchaseRequests::adminPage($GLOBALS['adminId'], 'new');
        p21lExpect(($page['ok'] ?? false) === true, 'admin page failed');
        p21lExpect($counts === (array) ($page['counts'] ?? []), 'adminPage and counts disagree');

        $expected = [
            'new'       => (int) DB::scalar('SELECT COUNT(*) FROM nv_purchase_requests WHERE status = "new"'),
            'contacted' => (int) DB::scalar('SELECT COUNT(*) FROM nv_purchase_requests WHERE status = "contacted"'),
            'closed'    => (int) DB::scalar('SELECT COUNT(*) FROM nv_purchase_requests WHERE status = "closed"'),
        ];
        p21lExpect($counts === $expected, 'counts do not match the table: ' . json_encode($counts) . ' vs ' . json_encode($expected));
        p21lExpect($counts['new'] >= 2, 'fixture leads missing from the new counter');

        return 'new=' . $counts['new'];
    });

    p21lCheck('moving an enquiry to contacted tells the student once', function (): string {
        $id     = $GLOBALS['requestIds'][0];
        $result = PurchaseRequests::setStatus($GLOBALS['adminId'], $id, 'contacted', 'اتصلنا به');
        p21lExpect(($result['ok'] ?? false) === true, 'setStatus failed: ' . ($result['error'] ?? '?'));
        p21lExpect(($result['changed'] ?? null) === true, 'transition not reported as changed');

        $mine = p21lNotifs($GLOBALS['studentId'], 'purchase_update');
        p21lExpect(count($mine) === 1, 'student got ' . count($mine) . ' updates');
        p21lExpect(str_contains((string) $mine[0]['title_ar'], 'كورس تنبيهات الطلبات'), 'course missing from the student title');
        p21lExpect(str_contains((string) $mine[0]['url'], 'student/checkout/' . $GLOBALS['slug']), 'wrong student link: ' . $mine[0]['url']);

        // The other student's lead must not leak into this notification.
        p21lExpect(count(p21lNotifs($GLOBALS['secondStudent'], 'purchase_update')) === 0, 'wrong student notified');
        p21lExpect(count(p21lNotifs($GLOBALS['instructorId'], 'purchase_update')) === 0, 'instructor notified about a lead');

        return 'contacted → 1 notification';
    });

    p21lCheck('repeating a decision is silent and moving back to new stays internal', function (): string {
        $id = $GLOBALS['requestIds'][0];

        $again = PurchaseRequests::setStatus($GLOBALS['adminId'], $id, 'contacted', 'اتصلنا به');
        p21lExpect(($again['ok'] ?? false) === true, 'repeat update failed');
        p21lExpect(($again['changed'] ?? null) === false, 'repeat reported as a change');
        p21lExpect(count(p21lNotifs($GLOBALS['studentId'], 'purchase_update')) === 1, 'student pinged for a no-op');

        $back = PurchaseRequests::setStatus($GLOBALS['adminId'], $id, 'new', '');
        p21lExpect(($back['ok'] ?? false) === true, 'move back failed');
        p21lExpect(count(p21lNotifs($GLOBALS['studentId'], 'purchase_update')) === 1, 'internal bookkeeping reached the student');

        return 'no noise';
    });

    p21lCheck('closing an enquiry notifies again with the closing wording', function (): string {
        $id     = $GLOBALS['requestIds'][0];
        $result = PurchaseRequests::setStatus($GLOBALS['adminId'], $id, 'closed', 'اشترى لاحقًا');
        p21lExpect(($result['ok'] ?? false) === true, 'close failed');

        $rows = p21lNotifs($GLOBALS['studentId'], 'purchase_update');
        p21lExpect(count($rows) === 2, 'expected two updates, got ' . count($rows));
        p21lExpect(str_contains((string) $rows[1]['title_ar'], 'أُغلق'), 'closing wording missing: ' . $rows[1]['title_ar']);
        p21lExpect((string) $rows[1]['dedupe_key'] === 'purchase-request.closed.' . $id, 'unexpected dedupe key: ' . $rows[1]['dedupe_key']);

        // A closed enquiry frees the student to ask again, and the new lead
        // must reach staff even though the same course was already reported.
        $again = PurchaseRequests::create($GLOBALS['studentId'], $GLOBALS['courseId'], '01012345678', 'محاولة جديدة');
        p21lExpect(($again['ok'] ?? false) === true, 're-open after close failed: ' . ($again['error'] ?? '?'));
        $GLOBALS['requestIds'][] = (int) $again['id'];
        p21lExpect(count(p21lNotifs($GLOBALS['adminId'], 'purchase_request')) === 3, 'new lead did not reach staff');

        return 'closed + reopened';
    });

    p21lCheck('invalid, unknown and unauthorised changes write nothing', function (): string {
        // The freshest lead is still "new"; the older ones were already moved.
        $id   = (int) end($GLOBALS['requestIds']);
        $seen = [
            'before_staff'   => (int) DB::scalar('SELECT COUNT(*) FROM nv_notifications WHERE type = "purchase_request"'),
            'before_student' => (int) DB::scalar('SELECT COUNT(*) FROM nv_notifications WHERE type = "purchase_update"'),
        ];

        $invalid = PurchaseRequests::setStatus($GLOBALS['adminId'], $id, 'deleted', '');
        p21lExpect(($invalid['error'] ?? '') === 'invalid', 'invalid status accepted');

        $missing = PurchaseRequests::setStatus($GLOBALS['adminId'], 99999999, 'closed', '');
        p21lExpect(($missing['error'] ?? '') === 'not_found', 'unknown id did not report not_found');

        $forbidden = PurchaseRequests::setStatus($GLOBALS['studentId'], $id, 'closed', '');
        p21lExpect(($forbidden['error'] ?? '') === 'forbidden', 'student moved an enquiry');

        $noActor = PurchaseRequests::setStatus(0, $id, 'closed', '');
        p21lExpect(($noActor['error'] ?? '') === 'forbidden', 'anonymous actor moved an enquiry');

        p21lExpect(PurchaseRequests::notifyStudent($id, 'new') === false, 'notifyStudent accepted "new"');
        p21lExpect(PurchaseRequests::notifyStudent(0, 'closed') === false, 'notifyStudent accepted id 0');

        $after = [
            'before_staff'   => (int) DB::scalar('SELECT COUNT(*) FROM nv_notifications WHERE type = "purchase_request"'),
            'before_student' => (int) DB::scalar('SELECT COUNT(*) FROM nv_notifications WHERE type = "purchase_update"'),
        ];
        p21lExpect($after === $seen, 'a refused change still wrote notifications');

        p21lExpect((string) DB::scalar('SELECT status FROM nv_purchase_requests WHERE id = ?', [$id]) === 'new', 'status moved anyway');

        return 'guarded';
    });

    p21lCheck('the surfaces that consume the notifications are wired', function (): string {
        $nav = p21lRead('app/Views/admin/partials/nav.php');
        p21lExpect(str_contains($nav, 'PurchaseRequests::counts()'), 'sidebar badge does not use the shared counter');
        p21lExpect(str_contains($nav, 'admin-subnav-count'), 'badge markup missing');
        p21lExpect(str_contains($nav, "status=new"), 'badge link does not open the new tab');

        $adminIndex = p21lRead('app/Views/admin/purchase-requests/index.php');
        p21lExpect(str_contains($adminIndex, 'id="purchase-'), 'rows are not anchorable from a notification');

        $checkout = p21lRead('app/Views/student/checkout.php');
        p21lExpect(str_contains($checkout, 'student.checkout.request_contacted'), 'checkout ignores the contacted stage');
        p21lExpect(str_contains($checkout, 'student.checkout.request_closed'), 'checkout ignores the closed stage');

        $list = p21lRead('app/Views/student/notifications.php');
        p21lExpect(str_contains($list, "'purchase_request'"), 'notification list has no icon for leads');
        p21lExpect(str_contains($list, "'purchase_update'"), 'notification list has no icon for status updates');

        $css = p21lRead('assets/css/phase14.css');
        p21lExpect(str_contains($css, '.admin-subnav-count'), 'badge styles missing');
        p21lExpect(str_contains($css, '.checkout-request-pending.is-contacted'), 'stage styles missing');

        foreach ([
            'admin.purchase_requests.notify_title' => ['course' => 'X'],
            'admin.purchase_requests.notify_body'  => ['student' => 'Y', 'phone' => 'Z'],
            'student.checkout.notify_contacted_title' => ['course' => 'X'],
            'student.checkout.notify_closed_title'    => ['course' => 'X'],
            'student.checkout.request_contacted'      => [],
            'admin.purchase_requests.pending_count'   => ['count' => 4],
        ] as $key => $params) {
            $line = __($key, $params);
            p21lExpect($line !== '' && $line !== $key, 'lang key did not resolve: ' . $key);
            p21lExpect(preg_match('/:[a-z_]+/i', $line) !== 1, 'unreplaced placeholder in ' . $key . ': ' . $line);
        }

        return 'markup + lang';
    });
} finally {
    foreach ($GLOBALS['requestIds'] as $id) {
        try {
            DB::execute(
                'DELETE FROM nv_notifications
                 WHERE type IN ("purchase_request", "purchase_update")
                   AND dedupe_key IN (?, ?, ?)',
                ['purchase-request.staff.' . $id, 'purchase-request.contacted.' . $id, 'purchase-request.closed.' . $id]
            );
            DB::execute('DELETE FROM nv_purchase_requests WHERE id = ?', [$id]);
        } catch (Throwable $exception) {
            // Best-effort fixture cleanup.
        }
    }

    foreach ([$GLOBALS['adminId'], $GLOBALS['superId'], $GLOBALS['pausedId'], $GLOBALS['instructorId'], $GLOBALS['studentId'], $GLOBALS['secondStudent']] as $id) {
        if ($id > 0) {
            try {
                DB::execute('DELETE FROM nv_notifications WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_purchase_requests WHERE user_id = ?', [$id]);
                DB::execute('DELETE FROM nv_users WHERE id = ?', [$id]);
            } catch (Throwable $exception) {
                // Best-effort fixture cleanup.
            }
        }
    }

    try {
        if ($GLOBALS['courseId'] > 0) {
            DB::execute('DELETE FROM nv_purchase_requests WHERE course_id = ?', [$GLOBALS['courseId']]);
            DB::execute('DELETE FROM nv_courses WHERE id = ?', [$GLOBALS['courseId']]);
        }
        DB::execute('DELETE FROM nv_courses WHERE slug = ?', [$slug]);
        DB::execute('DELETE FROM nv_users WHERE email LIKE ?', ['phase21.leads.' . $suffix . '%']);
    } catch (Throwable $exception) {
        // Best-effort fixture cleanup.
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
