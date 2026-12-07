<?php

declare(strict_types=1);

/**
 * Phase 4 — Step 1: AdminCourses service.
 * Run: php tests/admin-courses.php
 *
 * Runs only against the isolated *_test database. Fixtures use the
 * phase4.courses.* e-mail prefix and p4c- slug prefix. Course images are
 * absolute URLs, so no files are written to disk by these tests.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support/admin-test-bypass.php';

use App\Core\Database as DB;
use App\Services\AdminAudit;
use App\Services\AdminCourses;

final class CoursesSkip extends RuntimeException
{
}

$results = [];

function p4Check(string $name, callable $test): void
{
    global $results;

    try {
        $detail    = $test();
        $results[] = ['name' => $name, 'ok' => true, 'detail' => is_string($detail) ? $detail : ''];
    } catch (CoursesSkip $exception) {
        $results[] = [
            'name'    => $name,
            'ok'      => true,
            'skipped' => true,
            'detail'  => $exception->getMessage(),
        ];
    } catch (Throwable $exception) {
        $results[] = ['name' => $name, 'ok' => false, 'detail' => $exception->getMessage()];
    }
}

function p4Expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param array<string, mixed> $result
 */
function p4ExpectOk(array $result, string $context): void
{
    p4Expect(($result['ok'] ?? null) === true, $context . ' expected ok, got ' . p4Describe($result));
}

/**
 * @param array<string, mixed> $result
 */
function p4ExpectReason(array $result, string $reason, string $context): void
{
    p4Expect(
        ($result['ok'] ?? null) === false && ($result['reason'] ?? null) === $reason,
        $context . ' expected reason "' . $reason . '", got ' . p4Describe($result)
    );
}

/**
 * @param array<string, mixed> $result
 */
function p4Describe(array $result): string
{
    return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: 'unprintable';
}

function p4RoleId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_roles WHERE name = ?', [$name]);
    p4Expect($id > 0, 'missing seeded role ' . $name);

    return $id;
}

function p4PermissionId(string $name): int
{
    $id = (int) DB::scalar('SELECT id FROM nv_permissions WHERE name = ?', [$name]);
    p4Expect($id > 0, 'missing seeded permission ' . $name);

    return $id;
}

function p4CreateUser(int $roleId, string $status, string $label): int
{
    DB::execute(
        'INSERT INTO nv_users
            (role_id, first_name, last_name, email, password_hash, status)
         VALUES (?, ?, ?, ?, ?, ?)',
        [
            $roleId,
            'Phase4',
            $label,
            'phase4.courses.' . $label . '@novavix.test',
            '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
            $status,
        ]
    );

    return DB::lastInsertId();
}

function p4User(int $userId): array
{
    $row = DB::fetch('SELECT * FROM nv_users WHERE id = ?', [$userId]);
    p4Expect($row !== null, 'fixture user #' . $userId . ' missing');

    $row['id']              = (int) $row['id'];
    $row['role_id']         = (int) $row['role_id'];
    $row['session_version'] = (int) $row['session_version'];

    return $row;
}

/**
 * Bind the CLI session to a fixture actor, exactly like a logged-in request.
 */
function p4Session(int $userId): void
{
    $user = p4User($userId);

    $_SESSION['auth_user_id']         = $userId;
    $_SESSION['auth_session_version'] = $user['session_version'];
    $_SESSION['auth_started_at']      = time();
    $_SESSION['auth_last_seen']       = time();
}

/**
 * @return array<string, mixed>
 */
function p4Base(string $slug): array
{
    return [
        'title_ar'       => 'كورس اختبار ' . $slug,
        'title_en'       => 'Test course ' . $slug,
        'slug'           => $slug,
        'summary_ar'     => 'ملخص',
        'summary_en'     => 'Summary',
        'description_ar' => 'وصف',
        'description_en' => 'Description',
        'level'          => 'beginner',
        'duration'       => '4 hours',
        'price'          => '199',
        'discount_price' => '',
        'status'         => 'draft',
    ];
}

function p4CourseRow(int $courseId): array
{
    $row = DB::fetch('SELECT * FROM nv_courses WHERE id = ?', [$courseId]);
    p4Expect($row !== null, 'course #' . $courseId . ' disappeared');

    return $row;
}

/**
 * @return array<int, array<string, mixed>>
 */
function p4Audit(int $courseId, ?string $action = null): array
{
    $sql    = 'SELECT * FROM nv_activity_log WHERE target_type = ? AND target_id = ?';
    $params = ['course', $courseId];

    if ($action !== null) {
        $sql .= ' AND action = ?';
        $params[] = $action;
    }

    return DB::fetchAll($sql . ' ORDER BY id ASC', $params);
}

function p4CourseCount(string $slug): int
{
    return (int) DB::scalar('SELECT COUNT(*) FROM nv_courses WHERE slug = ?', [$slug]);
}

function p4CanCreateTrigger(): bool
{
    static $allowed = null;

    if ($allowed !== null) {
        return $allowed;
    }

    try {
        $grants = DB::connection()->query('SHOW GRANTS')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $exception) {
        return $allowed = false;
    }

    foreach ($grants as $grant) {
        $line = strtoupper(implode(' ', array_map('strval', array_values($grant))));

        if (str_contains($line, 'ALL PRIVILEGES') || preg_match('/\bTRIGGER\b/', $line) === 1) {
            return $allowed = true;
        }
    }

    return $allowed = false;
}

/**
 * @return array<int, int>
 */
function p4RolePermissions(int $roleId): array
{
    $rows = DB::fetchAll(
        'SELECT permission_id FROM nv_role_permissions WHERE role_id = ? ORDER BY permission_id',
        [$roleId]
    );

    return array_map(static fn (array $row): int => (int) $row['permission_id'], $rows);
}

/**
 * @param array<int, int> $ids
 */
function p4RestoreRolePermissions(int $roleId, array $ids): void
{
    DB::execute('DELETE FROM nv_role_permissions WHERE role_id = ?', [$roleId]);

    foreach ($ids as $id) {
        DB::execute(
            'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
            [$roleId, $id]
        );
    }
}

function p4RemoveRolePermission(int $roleId, int $permissionId): void
{
    DB::execute(
        'DELETE FROM nv_role_permissions WHERE role_id = ? AND permission_id = ?',
        [$roleId, $permissionId]
    );
}

// ------------------------------------------------------------------ fixtures

$superRoleId      = p4RoleId('super_admin');
$adminRoleId      = p4RoleId('admin');
$instructorRoleId = p4RoleId('instructor');
$studentRoleId    = p4RoleId('student');
$viewPermissionId = p4PermissionId('courses.view');
$managePermission = p4PermissionId('courses.manage');
$adminPermissions = p4RolePermissions($adminRoleId);

$superActor      = p4CreateUser($superRoleId, 'active', 'super');
$adminActor      = p4CreateUser($adminRoleId, 'active', 'admin');
$instructorActor = p4CreateUser($instructorRoleId, 'active', 'instructor');
$studentActor    = p4CreateUser($studentRoleId, 'active', 'student');
$suspendedActor  = p4CreateUser($adminRoleId, 'suspended', 'suspended');

$createdIds  = [];
$triggerName = 'trg_p4_courses_audit_fail';
$auditTriggerCreated = false;

try {
    p4Session($superActor);

    // ---------------------------------------------------------------- reads

    p4Check('super admin reads the course list', function () use ($superActor) {
        $result = AdminCourses::paginate($superActor, ['search' => 'p4c-', 'per_page' => 100]);
        p4ExpectOk($result, 'paginate');
        p4Expect(is_array($result['items'] ?? null), 'items must be an array');
        p4Expect(isset($result['pagination']['total'], $result['pagination']['page'], $result['pagination']['pages']), 'pagination keys missing');

        return 'ok';
    });

    p4Check('admin reads the course list', function () use ($adminActor) {
        p4ExpectOk(AdminCourses::paginate($adminActor), 'paginate');

        return 'ok';
    });

    p4Check('instructor without admin.access is denied read', function () use ($instructorActor) {
        p4ExpectReason(AdminCourses::paginate($instructorActor), 'forbidden', 'paginate');

        return 'ok';
    });

    p4Check('student is denied read', function () use ($studentActor) {
        p4ExpectReason(AdminCourses::paginate($studentActor), 'forbidden', 'paginate');

        return 'ok';
    });

    p4Check('unknown actor id is denied read', function () {
        p4ExpectReason(AdminCourses::paginate(99999999), 'forbidden', 'paginate');

        return 'ok';
    });

    // ------------------------------------------------------------ validation

    p4Check('create requires a title', function () use ($adminActor) {
        $input = p4Base('p4c-missing-title');
        $input['title_ar'] = '   ';
        $result = AdminCourses::create($adminActor, $input);
        p4ExpectReason($result, 'validation', 'create');
        p4Expect(($result['errors']['title_ar'] ?? null) === 'required', 'expected title_ar=required');
        p4Expect(p4CourseCount('p4c-missing-title') === 0, 'invalid course must not be stored');

        return 'ok';
    });

    p4Check('create rejects a malformed slug', function () use ($adminActor) {
        $input = p4Base('p4c bad slug!');
        $result = AdminCourses::create($adminActor, $input);
        p4ExpectReason($result, 'validation', 'create');
        p4Expect(($result['errors']['slug'] ?? null) === 'slug_format', 'expected slug=slug_format');

        return 'ok';
    });

    p4Check('create rejects a malformed price', function () use ($adminActor) {
        $input = p4Base('p4c-bad-price');
        $input['price'] = '12.345';
        $result = AdminCourses::create($adminActor, $input);
        p4ExpectReason($result, 'validation', 'create');
        p4Expect(($result['errors']['price'] ?? null) === 'price_format', 'expected price=price_format');

        return 'ok';
    });

    p4Check('create rejects a discount that is not below the price', function () use ($adminActor) {
        $input = p4Base('p4c-bad-discount');
        $input['price'] = '100';
        $input['discount_price'] = '100';
        $result = AdminCourses::create($adminActor, $input);
        p4ExpectReason($result, 'validation', 'create');
        p4Expect(($result['errors']['discount_price'] ?? null) === 'discount_price', 'expected discount_price rule');
        p4Expect(p4CourseCount('p4c-bad-discount') === 0, 'invalid course must not be stored');

        return 'ok';
    });

    p4Check('create rejects a discount without a price', function () use ($adminActor) {
        $input = p4Base('p4c-discount-only');
        $input['price'] = '';
        $input['discount_price'] = '50';
        $result = AdminCourses::create($adminActor, $input);
        p4ExpectReason($result, 'validation', 'create');
        p4Expect(($result['errors']['discount_price'] ?? null) === 'discount_without_price', 'expected discount_without_price');

        return 'ok';
    });

    p4Check('create rejects an unknown level', function () use ($adminActor) {
        $input = p4Base('p4c-bad-level');
        $input['level'] = 'expert';
        $result = AdminCourses::create($adminActor, $input);
        p4ExpectReason($result, 'validation', 'create');
        p4Expect(($result['errors']['level'] ?? null) === 'invalid_option', 'expected level=invalid_option');

        return 'ok';
    });

    p4Check('create rejects an unknown status', function () use ($adminActor) {
        $input = p4Base('p4c-bad-status');
        $input['status'] = 'live';
        $result = AdminCourses::create($adminActor, $input);
        p4ExpectReason($result, 'validation', 'create');
        p4Expect(($result['errors']['status'] ?? null) === 'invalid_option', 'expected status=invalid_option');

        return 'ok';
    });

    p4Check('create rejects an array value in a scalar field', function () use ($adminActor) {
        $input = p4Base('p4c-array-title');
        $input['title_ar'] = ['nested'];
        $result = AdminCourses::create($adminActor, $input);
        p4ExpectReason($result, 'validation', 'create');
        p4Expect(($result['errors']['title_ar'] ?? null) === 'required', 'expected title_ar=required');

        return 'ok';
    });

    // ---------------------------------------------------------------- create

    $courseId = 0;

    p4Check('create stores a normalized row, stamps the actor and audits inside the transaction', function () use ($adminActor, &$courseId, &$createdIds) {
        $input = p4Base('p4c-First-Course');
        $input['title_ar']       = '  كورس بايثون  ';
        $input['price']          = '199';
        $input['discount_price'] = '149.5';
        $input['description_ar'] = '   ';
        $input['level']          = 'intermediate';

        $result = AdminCourses::create($adminActor, $input);
        p4ExpectOk($result, 'create');
        p4Expect(($result['changed'] ?? null) === true, 'create must report changed=true');
        p4Expect((int) ($result['id'] ?? 0) > 0, 'create must return the id');

        $courseId     = (int) $result['id'];
        $createdIds[] = $courseId;

        $row = p4CourseRow($courseId);
        p4Expect($row['slug'] === 'p4c-first-course', 'slug must be trimmed and lowercased, got ' . $row['slug']);
        p4Expect($row['title_ar'] === 'كورس بايثون', 'title_ar must be trimmed');
        p4Expect((string) $row['price'] === '199.00', 'price must be canonical, got ' . $row['price']);
        p4Expect((string) $row['discount_price'] === '149.50', 'discount must be canonical, got ' . $row['discount_price']);
        p4Expect($row['description_ar'] === null, 'blank description must be stored as NULL');
        p4Expect($row['status'] === 'draft', 'default status must be draft');
        p4Expect($row['level'] === 'intermediate', 'level must be persisted');
        p4Expect((int) $row['created_by'] === $adminActor, 'created_by must be the actor');
        p4Expect((int) $row['updated_by'] === $adminActor, 'updated_by must be the actor');

        $audit = p4Audit($courseId, AdminAudit::COURSE_CREATED);
        p4Expect(count($audit) === 1, 'exactly one course.create audit row expected, got ' . count($audit));
        p4Expect((int) $audit[0]['actor_user_id'] === $adminActor, 'audit actor mismatch');

        $metadata = json_decode((string) $audit[0]['metadata'], true);
        p4Expect(is_array($metadata), 'audit metadata must be JSON');
        p4Expect(in_array('title_ar', $metadata['fields'] ?? [], true), 'audit fields must include title_ar');
        p4Expect(in_array('price', $metadata['fields'] ?? [], true), 'audit fields must include price');
        p4Expect(in_array('discount_price', $metadata['fields'] ?? [], true), 'audit fields must include discount_price');
        p4Expect(in_array('image', $metadata['fields'] ?? [], true) === false, 'audit must not claim an image');

        return 'id=' . $courseId;
    });

    p4Check('duplicate slug is rejected with slug_taken', function () use ($adminActor) {
        $result = AdminCourses::create($adminActor, p4Base('p4c-first-course'));
        p4ExpectReason($result, 'validation', 'create duplicate');
        p4Expect(($result['errors']['slug'] ?? null) === 'slug_taken', 'expected slug=slug_taken');
        p4Expect(p4CourseCount('p4c-first-course') === 1, 'duplicate must not create a second row');

        return 'ok';
    });

    $publishedId = 0;

    p4Check('create accepts the published status', function () use ($adminActor, &$publishedId, &$createdIds) {
        $input = p4Base('p4c-published');
        $input['status'] = 'published';
        $result = AdminCourses::create($adminActor, $input);
        p4ExpectOk($result, 'create published');

        $publishedId   = (int) $result['id'];
        $createdIds[]  = $publishedId;
        p4Expect(p4CourseRow($publishedId)['status'] === 'published', 'status must persist');

        return 'ok';
    });

    // ---------------------------------------------------------------- detail

    p4Check('detail returns the full row including descriptions', function () use ($adminActor, $courseId) {
        $result = AdminCourses::find($adminActor, $courseId);
        p4ExpectOk($result, 'find');
        $course = $result['course'];
        p4Expect($course['id'] === $courseId, 'id mismatch');
        p4Expect($course['description_ar'] === null, 'null description must round-trip');
        p4Expect(array_key_exists('description_en', $course), 'detail must expose description_en');
        p4Expect($course['price'] === '199.00', 'price must be a canonical string');

        return 'ok';
    });

    p4Check('detail reports not_found for an unknown id', function () use ($adminActor) {
        p4ExpectReason(AdminCourses::find($adminActor, 99999999), 'not_found', 'find');

        return 'ok';
    });

    p4Check('detail is denied for a student', function () use ($studentActor, $courseId) {
        p4ExpectReason(AdminCourses::find($studentActor, $courseId), 'forbidden', 'find');

        return 'ok';
    });

    // ---------------------------------------------------------------- update

    p4Check('update changes editable fields and audits only the changed ones', function () use ($adminActor, $courseId) {
        $input = p4Base('p4c-first-course');
        $input['title_ar']   = 'كورس بايثون المتقدم';
        $input['summary_ar'] = 'ملخص جديد';
        $input['price']      = '149';
        $input['status']     = 'published';

        $result = AdminCourses::update($adminActor, $courseId, $input);
        p4ExpectOk($result, 'update');
        p4Expect(($result['changed'] ?? null) === true, 'update must report changed=true');

        $row = p4CourseRow($courseId);
        p4Expect($row['title_ar'] === 'كورس بايثون المتقدم', 'title not updated');
        p4Expect((string) $row['price'] === '149.00', 'price not updated');
        p4Expect((string) $row['discount_price'] === '0.00' || $row['discount_price'] === null, 'discount should clear');
        p4Expect($row['status'] === 'published', 'status not updated');

        $audit = p4Audit($courseId, AdminAudit::COURSE_UPDATED);
        p4Expect(count($audit) === 1, 'one course.update audit row expected');
        $metadata = json_decode((string) $audit[0]['metadata'], true);
        $fields   = $metadata['fields'] ?? [];
        p4Expect(in_array('title_ar', $fields, true), 'changed fields must include title_ar');
        p4Expect(in_array('summary_ar', $fields, true), 'changed fields must include summary_ar');
        p4Expect(in_array('price', $fields, true), 'changed fields must include price');
        p4Expect(in_array('status', $fields, true), 'changed fields must include status');
        p4Expect(in_array('duration', $fields, true) === false, 'unchanged duration must not be listed');

        return 'ok';
    });

    p4Check('update with identical values reports no change and writes no audit', function () use ($adminActor, $courseId) {
        $input = p4Base('p4c-first-course');
        $input['title_ar']   = 'كورس بايثون المتقدم';
        $input['summary_ar'] = 'ملخص جديد';
        $input['price']      = '149';
        $input['status']     = 'published';

        $before = count(p4Audit($courseId));
        $result = AdminCourses::update($adminActor, $courseId, $input);
        p4ExpectOk($result, 'update no-op');
        p4Expect(($result['changed'] ?? null) === false, 'no-op update must report changed=false');
        p4Expect(count(p4Audit($courseId)) === $before, 'no-op update must not audit');

        return 'ok';
    });

    p4Check('update rejects a slug owned by another course', function () use ($adminActor, $courseId, $publishedId) {
        $input = p4Base('p4c-published');
        $result = AdminCourses::update($adminActor, $courseId, $input);
        p4ExpectReason($result, 'validation', 'update duplicate');
        p4Expect(($result['errors']['slug'] ?? null) === 'slug_taken', 'expected slug_taken');
        p4Expect(p4CourseRow($courseId)['slug'] === 'p4c-first-course', 'row must not change');

        return 'ok';
    });

    p4Check('update reports not_found for an unknown id', function () use ($adminActor) {
        p4ExpectReason(AdminCourses::update($adminActor, 99999999, p4Base('p4c-ghost')), 'not_found', 'update');

        return 'ok';
    });

    // ------------------------------------------------------------- setStatus

    p4Check('setStatus archives the course and audits the transition', function () use ($adminActor, $publishedId) {
        $result = AdminCourses::setStatus($adminActor, $publishedId, 'archived');
        p4ExpectOk($result, 'setStatus');
        p4Expect(($result['changed'] ?? null) === true, 'status change must be reported');
        p4Expect(p4CourseRow($publishedId)['status'] === 'archived', 'status must be persisted');

        $audit = p4Audit($publishedId, AdminAudit::COURSE_STATUS_UPDATE);
        p4Expect(count($audit) === 1, 'one course.status.update audit row expected');
        $metadata = json_decode((string) $audit[0]['metadata'], true);
        p4Expect(($metadata['old_status'] ?? null) === 'published', 'audit old_status mismatch');
        p4Expect(($metadata['new_status'] ?? null) === 'archived', 'audit new_status mismatch');

        return 'ok';
    });

    p4Check('setStatus to the same value reports no change', function () use ($adminActor, $publishedId) {
        $result = AdminCourses::setStatus($adminActor, $publishedId, 'archived');
        p4ExpectOk($result, 'setStatus same');
        p4Expect(($result['changed'] ?? null) === false, 'same status must not change');

        return 'ok';
    });

    p4Check('setStatus rejects an unknown status', function () use ($adminActor, $publishedId) {
        $result = AdminCourses::setStatus($adminActor, $publishedId, 'featured');
        p4ExpectReason($result, 'validation', 'setStatus invalid');
        p4Expect(($result['errors']['status'] ?? null) === 'invalid_option', 'expected status=invalid_option');
        p4Expect(p4CourseRow($publishedId)['status'] === 'archived', 'row must not change');

        return 'ok';
    });

    p4Check('setStatus reports not_found for an unknown id', function () use ($adminActor) {
        p4ExpectReason(AdminCourses::setStatus($adminActor, 99999999, 'draft'), 'not_found', 'setStatus');

        return 'ok';
    });

    // ------------------------------------------------- read/write permissions

    p4Check('removing courses.manage denies writes but keeps reads', function () use ($adminActor, $adminRoleId, $managePermission, $adminPermissions) {
        p4RemoveRolePermission($adminRoleId, $managePermission);

        try {
            p4ExpectOk(AdminCourses::paginate($adminActor), 'paginate without manage');
            p4ExpectReason(AdminCourses::create($adminActor, p4Base('p4c-no-manage')), 'forbidden', 'create');
            p4Expect(p4CourseCount('p4c-no-manage') === 0, 'denied create must not store a row');
        } finally {
            p4RestoreRolePermissions($adminRoleId, $adminPermissions);
        }

        return 'ok';
    });

    p4Check('removing courses.view denies reads', function () use ($adminActor, $adminRoleId, $viewPermissionId) {
        p4RemoveRolePermission($adminRoleId, $viewPermissionId);

        try {
            p4ExpectReason(AdminCourses::paginate($adminActor), 'forbidden', 'paginate');
        } finally {
            DB::execute(
                'INSERT IGNORE INTO nv_role_permissions (role_id, permission_id) VALUES (?, ?)',
                [$adminRoleId, $viewPermissionId]
            );
        }

        return 'ok';
    });

    p4Check('a suspended admin is denied writes', function () use ($suspendedActor) {
        p4Session($suspendedActor);
        $result = AdminCourses::create($suspendedActor, p4Base('p4c-suspended'));
        p4ExpectReason($result, 'forbidden', 'create');
        p4Expect(p4CourseCount('p4c-suspended') === 0, 'denied create must not store a row');

        return 'ok';
    });

    p4Check('a stale session version is denied writes', function () use ($adminActor) {
        p4Session($adminActor);
        $current = (int) $_SESSION['auth_session_version'];
        $_SESSION['auth_session_version'] = max(0, $current - 1);

        try {
            p4ExpectReason(AdminCourses::create($adminActor, p4Base('p4c-stale')), 'stale_session', 'create');
            p4Expect(p4CourseCount('p4c-stale') === 0, 'stale write must not store a row');
        } finally {
            $_SESSION['auth_session_version'] = $current;
        }

        return 'ok';
    });

    // ---------------------------------------------------------------- images

    $imagedId = 0;
    $imageUrl = 'https://cdn.example.com/courses/phase4.webp';

    p4Check('a course image URL is stored, exposed and audited', function () use ($adminActor, $imageUrl, &$imagedId, &$createdIds) {
        $input = p4Base('p4c-with-image');
        $input['image_url'] = $imageUrl;

        $result = AdminCourses::create($adminActor, $input);
        p4ExpectOk($result, 'create with image URL');

        $imagedId     = (int) $result['id'];
        $createdIds[] = $imagedId;

        p4Expect(p4CourseRow($imagedId)['image_path'] === $imageUrl, 'image_path must store the URL');

        $detail = AdminCourses::find($adminActor, $imagedId);
        p4ExpectOk($detail, 'read image URL');
        p4Expect(($detail['course']['image_url'] ?? null) === $imageUrl, 'API must expose image_url');
        p4Expect(!array_key_exists('image_path', $detail['course']), 'API must not expose image_path');

        $audit    = p4Audit($imagedId, AdminAudit::COURSE_CREATED);
        $metadata = json_decode((string) $audit[0]['metadata'], true);
        p4Expect(in_array('image', $metadata['fields'] ?? [], true), 'audit must list the image field');

        return $imageUrl;
    });

    p4Check('invalid image URLs are rejected without storing a row', function () use ($adminActor) {
        $cases = [
            'p4c-bad-js'    => ['javascript:alert(1)', 'url_format'],
            'p4c-bad-data'  => ['data:text/html;base64,PHNjcmlwdD4=', 'url_format'],
            'p4c-bad-file'  => ['file:///etc/passwd', 'url_format'],
            'p4c-bad-ftp'   => ['ftp://example.com/x.webp', 'url_format'],
            'p4c-bad-rel'   => ['/uploads/course.webp', 'url_format'],
            'p4c-bad-proto' => ['//example.com/x.webp', 'url_format'],
            'p4c-bad-host'  => ['https://', 'url_format'],
            'p4c-bad-creds' => ['https://user:secret@example.com/x.webp', 'url_format'],
            'p4c-bad-space' => ['https://example.com/a b.webp', 'url_format'],
            'p4c-bad-long'  => ['https://example.com/' . str_repeat('a', 240) . '.webp', 'too_long'],
        ];

        foreach ($cases as $slug => $case) {
            $input = p4Base($slug);
            $input['image_url'] = $case[0];

            $result = AdminCourses::create($adminActor, $input);
            p4ExpectReason($result, 'validation', 'reject ' . $case[0]);
            p4Expect(
                ($result['errors']['image_url'] ?? null) === $case[1],
                'expected image_url=' . $case[1] . ' for ' . $case[0]
            );
            p4Expect(p4CourseCount($slug) === 0, 'invalid URL must not store a row: ' . $slug);
        }

        return (string) count($cases);
    });

    p4Check('changing the image URL reports an image change and audits it', function () use ($adminActor, $imagedId, &$imageUrl) {
        $next  = 'https://cdn.example.com/courses/phase4-v2.webp';
        $input = p4Base('p4c-with-image');
        $input['image_url'] = $next;

        $result = AdminCourses::update($adminActor, $imagedId, $input);
        p4ExpectOk($result, 'update image URL');
        p4Expect(($result['changed'] ?? null) === true, 'image URL change must report a change');
        p4Expect(p4CourseRow($imagedId)['image_path'] === $next, 'image_path must store the new URL');

        $audit    = p4Audit($imagedId, AdminAudit::COURSE_UPDATED);
        $metadata = json_decode((string) $audit[count($audit) - 1]['metadata'], true);
        p4Expect(in_array('image', $metadata['fields'] ?? [], true), 'audit must list the image change');

        $imageUrl = $next;

        return $next;
    });

    p4Check('clearing the image URL stores NULL and audits the change', function () use ($adminActor, $imagedId) {
        $input = p4Base('p4c-with-image');
        $input['image_url'] = '';

        $result = AdminCourses::update($adminActor, $imagedId, $input);
        p4ExpectOk($result, 'clear image URL');
        p4Expect(($result['changed'] ?? null) === true, 'image removal must report a change');
        p4Expect(p4CourseRow($imagedId)['image_path'] === null, 'image_path must be NULL');

        $audit    = p4Audit($imagedId, AdminAudit::COURSE_UPDATED);
        $metadata = json_decode((string) $audit[count($audit) - 1]['metadata'], true);
        p4Expect(in_array('image', $metadata['fields'] ?? [], true), 'audit must list the image change');

        return 'ok';
    });

    p4Check('a failing audit insert rolls back the course row', function () use ($adminActor, $triggerName, &$auditTriggerCreated) {
        if (!p4CanCreateTrigger()) {
            throw new CoursesSkip('account cannot create triggers');
        }

        DB::execute('DROP TRIGGER IF EXISTS ' . $triggerName);
        DB::execute(
            "CREATE TRIGGER " . $triggerName . "
             BEFORE INSERT ON nv_activity_log
             FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'phase4 forced audit failure'"
        );
        $auditTriggerCreated = true;

        $input = p4Base('p4c-audit-fail');
        $input['image_url'] = 'https://cdn.example.com/courses/rollback.webp';

        $failed = false;
        try {
            AdminCourses::create($adminActor, $input);
        } catch (Throwable $exception) {
            $failed = true;
        }
        p4Expect($failed, 'create must surface the audit failure');
        p4Expect(p4CourseCount('p4c-audit-fail') === 0, 'audit failure must roll back the row');

        return 'ok';
    });

    // --------------------------------------------------------------- filters

    p4Check('filters scope by search, status and level', function () use ($adminActor, $courseId, $publishedId) {
        $searched = AdminCourses::paginate($adminActor, ['search' => 'p4c-first', 'per_page' => 100]);
        p4ExpectOk($searched, 'search');
        p4Expect(count($searched['items']) === 1 && $searched['items'][0]['id'] === $courseId, 'search must find exactly the first course');

        $draft = AdminCourses::paginate($adminActor, ['search' => 'p4c-', 'status' => 'draft', 'per_page' => 100]);
        p4ExpectOk($draft, 'status filter');
        foreach ($draft['items'] as $item) {
            p4Expect($item['status'] === 'draft', 'status filter leaked ' . $item['status']);
        }

        $advanced = AdminCourses::paginate($adminActor, ['search' => 'p4c-', 'level' => 'advanced', 'per_page' => 100]);
        p4ExpectOk($advanced, 'level filter');
        p4Expect($advanced['items'] === [], 'no fixture uses the advanced level');

        $archived = AdminCourses::paginate($adminActor, ['search' => 'p4c-', 'status' => 'archived', 'per_page' => 100]);
        p4ExpectOk($archived, 'archived filter');
        p4Expect(count($archived['items']) === 1 && $archived['items'][0]['id'] === $publishedId, 'archived filter must find the archived course');

        return 'ok';
    });

    p4Check('newest courses come first', function () use ($adminActor) {
        $result = AdminCourses::paginate($adminActor, ['search' => 'p4c-', 'per_page' => 100]);
        p4ExpectOk($result, 'paginate');
        $ids = array_map(static fn (array $item): int => (int) $item['id'], $result['items']);
        $sorted = $ids;
        rsort($sorted);
        p4Expect($ids === $sorted, 'items must be ordered by id DESC');

        return 'ok';
    });

    p4Check('an invalid page clamps to the last page and an invalid filter is ignored', function () use ($adminActor) {
        $result = AdminCourses::paginate($adminActor, ['search' => 'p4c-', 'status' => 'bogus', 'page' => 999, 'per_page' => 2]);
        p4ExpectOk($result, 'paginate clamp');
        p4Expect((int) $result['pagination']['per_page'] === 2, 'per_page mismatch');
        p4Expect((int) $result['pagination']['page'] <= max(1, (int) $result['pagination']['pages']), 'page must clamp');
        p4Expect($result['pagination']['pages'] >= 1, 'expected at least one page');

        return 'ok';
    });

    p4Check('a non-scalar filter value returns an empty valid page', function () use ($adminActor) {
        $result = AdminCourses::paginate($adminActor, ['search' => ['x'], 'page' => 1]);
        p4ExpectOk($result, 'paginate invalid filter');
        p4Expect($result['items'] === [], 'invalid filter must return no items');
        p4Expect((int) $result['pagination']['total'] === 0, 'invalid filter must report total 0');

        return 'ok';
    });
} finally {
    if ($auditTriggerCreated) {
        DB::execute('DROP TRIGGER IF EXISTS ' . $triggerName);
    }

    p4RestoreRolePermissions($adminRoleId, $adminPermissions);

    $ids = array_map(
        static fn (array $row): int => (int) $row['id'],
        DB::fetchAll("SELECT id FROM nv_courses WHERE slug LIKE 'p4c-%'")
    );

    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        DB::execute(
            "DELETE FROM nv_activity_log WHERE target_type = 'course' AND target_id IN (" . $placeholders . ')',
            $ids
        );
    }

    DB::execute("DELETE FROM nv_courses WHERE slug LIKE 'p4c-%'");
    DB::execute("DELETE FROM nv_users WHERE email LIKE 'phase4.courses.%@novavix.test'");

    $_SESSION = [];
}

// -------------------------------------------------------------------- report

$passed  = 0;
$failed  = 0;
$skipped = 0;

echo PHP_EOL . 'Novavix Academy — Phase 4 AdminCourses test suite' . PHP_EOL;
echo str_repeat('-', 64) . PHP_EOL;

foreach ($results as $result) {
    if (!empty($result['skipped'])) {
        $skipped++;
        echo '[SKIP] ' . $result['name'] . ' — ' . $result['detail'] . PHP_EOL;
        continue;
    }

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

echo str_repeat('-', 64) . PHP_EOL;
echo sprintf(
    'Result: %d passed, %d failed, %d skipped, %d total',
    $passed,
    $failed,
    $skipped,
    count($results)
) . PHP_EOL;

exit($failed === 0 ? 0 : 1);
