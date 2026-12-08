<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use PDOException;
use Throwable;

/**
 * Course completion certificates.
 *
 * A certificate is issued only from server-side evidence:
 *   - the student has a real enrollment row for the course,
 *   - the course is published,
 *   - every visible lesson in the curriculum is completed,
 *   - no certificate exists yet for this student/course.
 *
 * Issuance runs in one transaction that first locks the enrollment row, so two
 * concurrent completion requests cannot create two certificates. The unique
 * keys are the final backstop. Revocation keeps the row (and therefore the
 * one-per-course rule) and records the administrator and the reason in the
 * administrative audit trail.
 *
 * Opening a lesson or a certificate never marks anything complete. Certificate
 * failure is never allowed to abort lesson progress; callers wrap issuance in
 * their own failure handling.
 */
final class CertificateService
{
    public const STATUS_VALID   = 'valid';
    public const STATUS_REVOKED = 'revoked';

    public const DEFAULT_PER_PAGE  = 20;
    public const MAX_PER_PAGE      = 100;
    public const MAX_SEARCH_LENGTH = 100;
    public const MAX_REASON_LENGTH = 500;
    public const MIN_REASON_LENGTH = 3;

    /** @var array<int, string> */
    public const STATUSES = [self::STATUS_VALID, self::STATUS_REVOKED];

    private const PERM_VIEW   = 'courses.view';
    private const PERM_MANAGE = 'courses.manage';

    private const CODE_PATTERN = '/^[a-f0-9]{48}$/';

    /**
     * Issue a certificate when every rule passes. Returns `already` when the
     * student already owns one (valid or revoked); a revoked certificate is
     * never silently reissued.
     *
     * @return array<string, mixed>
     */
    public static function issueIfEligible(int $userId, int $courseId): array
    {
        if ($userId <= 0 || $courseId <= 0) {
            return self::failure('invalid');
        }

        if (Database::connection()->inTransaction()) {
            return self::failure('server');
        }

        try {
            return Database::transaction(
                static fn (): array => self::issueLocked($userId, $courseId)
            );
        } catch (Throwable $exception) {
            Logger::error('certificate.issue_failed', [
                'user_id'   => $userId,
                'course_id' => $courseId,
                'message'   => $exception->getMessage(),
            ]);

            return self::failure('server');
        }
    }

    /**
     * Try to issue every certificate that has become due. Used when the
     * certificates page opens, so an earlier non-blocking failure is retried
     * without ever trusting client input. Individual failures are logged and
     * never abort the page.
     */
    public static function syncForStudent(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        try {
            $rows = Database::fetchAll(
                'SELECT e.course_id
                 FROM nv_course_enrollments e
                 INNER JOIN nv_courses c ON c.id = e.course_id AND c.status = ?
                 WHERE e.user_id = ?
                   AND EXISTS (
                       SELECT 1 FROM nv_course_lessons l
                       WHERE l.course_id = e.course_id AND l.is_visible = 1
                   )
                   AND NOT EXISTS (
                       SELECT 1
                       FROM nv_course_lessons l
                       WHERE l.course_id = e.course_id
                         AND l.is_visible = 1
                         AND NOT EXISTS (
                             SELECT 1 FROM nv_lesson_progress p
                             WHERE p.user_id = e.user_id
                               AND p.lesson_id = l.id
                               AND p.completed_at IS NOT NULL
                         )
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM nv_certificates cert
                       WHERE cert.user_id = e.user_id AND cert.course_id = e.course_id
                   )
                 ORDER BY e.id ASC
                 LIMIT 100',
                [AdminCourses::STATUS_PUBLISHED, $userId]
            );
        } catch (Throwable $exception) {
            Logger::error('certificate.sync_query_failed', [
                'user_id' => $userId,
                'message' => $exception->getMessage(),
            ]);

            return 0;
        }

        $issued = 0;

        foreach ($rows as $row) {
            $result = self::issueIfEligible($userId, (int) $row['course_id']);

            if (($result['ok'] ?? false) === true && ($result['already'] ?? false) !== true) {
                $issued++;
            }
        }

        return $issued;
    }

    /**
     * Certificates owned by one student. Revoked rows stay visible with their
     * status but have no printable view.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listForStudent(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $rows = self::studentRows($userId);

        return array_map(static fn (array $row): array => self::present($row), $rows);
    }

    /**
     * One certificate owned by this student, or null. Never accepts an owner
     * id from the request.
     *
     * @return array<string, mixed>|null
     */
    public static function findForStudent(int $userId, int $certificateId): ?array
    {
        if ($userId <= 0 || $certificateId <= 0) {
            return null;
        }

        $row = self::studentRows($userId, $certificateId)[0] ?? null;

        return $row === null ? null : self::present($row);
    }

    /**
     * Public verification by random code. Unknown and revoked codes are
     * deliberately indistinguishable to the caller's rendered page; the status
     * distinguishes them only for tests and logging.
     *
     * @return array<string, mixed>
     */
    public static function verify(string $code): array
    {
        $code = strtolower(trim($code));

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            return ['ok' => false, 'status' => 'invalid'];
        }

        $row = Database::fetch(
            'SELECT cert.id, cert.certificate_number, cert.status, cert.issued_at,
                    u.first_name AS student_first_name, u.last_name AS student_last_name,
                    c.title_ar AS course_title_ar, c.title_en AS course_title_en
             FROM nv_certificates cert
             INNER JOIN nv_users u ON u.id = cert.user_id
             INNER JOIN nv_courses c ON c.id = cert.course_id
             WHERE cert.verification_code = ?
             LIMIT 1',
            [$code]
        );

        if ($row === null) {
            return ['ok' => false, 'status' => 'invalid'];
        }

        if ((string) $row['status'] !== self::STATUS_VALID) {
            return ['ok' => false, 'status' => 'revoked'];
        }

        return [
            'ok'                 => true,
            'status'             => self::STATUS_VALID,
            'certificate_number' => (string) $row['certificate_number'],
            'student_name'       => self::fullName($row, 'student_first_name', 'student_last_name'),
            'course_title'       => self::localized($row, 'course_title_ar', 'course_title_en'),
            'issued_at'          => (string) $row['issued_at'],
            'issued_label'       => self::dateLabel((string) $row['issued_at']),
            'academy'            => (string) setting('brand.name', 'Novavix Academy'),
        ];
    }

    /**
     * Administrative list. Requires admin.access + courses.view.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function adminPaginate(int $actorUserId, array $filters = []): array
    {
        $auth = self::authorizeRead($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $filters = self::normalizeFilters($filters);

        if (!$filters['valid']) {
            return [
                'ok'         => true,
                'items'      => [],
                'pagination' => self::pagination(1, $filters['per_page'], 0),
                'query'      => ['q' => $filters['search'], 'status' => $filters['status']],
            ];
        }

        $total = (int) Database::scalar(
            'SELECT COUNT(*)
             FROM nv_certificates cert
             INNER JOIN nv_users u ON u.id = cert.user_id
             INNER JOIN nv_courses c ON c.id = cert.course_id
             ' . $filters['where'],
            $filters['params']
        );

        $perPage = $filters['per_page'];
        $pages   = $total > 0 ? (int) ceil($total / $perPage) : 0;
        $page    = $pages > 0 ? min($filters['page'], $pages) : 1;
        $offset  = ($page - 1) * $perPage;

        $rows = [];

        if ($total > 0) {
            $rows = Database::fetchAll(
                'SELECT cert.id, cert.user_id, cert.course_id, cert.certificate_number,
                        cert.verification_code, cert.status, cert.issued_at,
                        cert.revoked_at, cert.revoked_by, cert.revocation_reason,
                        u.first_name, u.last_name, u.email,
                        c.slug AS course_slug, c.title_ar AS course_title_ar,
                        c.title_en AS course_title_en,
                        i.first_name AS instructor_first_name, i.last_name AS instructor_last_name,
                        rb.first_name AS revoked_by_first_name, rb.last_name AS revoked_by_last_name
                 FROM nv_certificates cert
                 INNER JOIN nv_users u ON u.id = cert.user_id
                 INNER JOIN nv_courses c ON c.id = cert.course_id
                 LEFT JOIN nv_users i ON i.id = c.instructor_id
                 LEFT JOIN nv_users rb ON rb.id = cert.revoked_by
                 ' . $filters['where'] . '
                 ORDER BY cert.issued_at DESC, cert.id DESC
                 LIMIT ' . $perPage . ' OFFSET ' . $offset,
                $filters['params']
            );
        }

        $items = array_map(static fn (array $row): array => self::presentAdmin($row), $rows);

        return [
            'ok'         => true,
            'items'      => $items,
            'pagination' => self::pagination($page, $perPage, $total),
            'query'      => ['q' => $filters['search'], 'status' => $filters['status']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function adminFind(int $actorUserId, int $certificateId): array
    {
        $auth = self::authorizeRead($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        if ($certificateId <= 0) {
            return self::failure('not_found');
        }

        $row = Database::fetch(
            'SELECT cert.id, cert.user_id, cert.course_id, cert.certificate_number,
                    cert.verification_code, cert.status, cert.issued_at,
                    cert.revoked_at, cert.revoked_by, cert.revocation_reason,
                    u.first_name, u.last_name, u.email,
                    c.slug AS course_slug, c.title_ar AS course_title_ar,
                    c.title_en AS course_title_en,
                    i.first_name AS instructor_first_name, i.last_name AS instructor_last_name,
                    rb.first_name AS revoked_by_first_name, rb.last_name AS revoked_by_last_name
             FROM nv_certificates cert
             INNER JOIN nv_users u ON u.id = cert.user_id
             INNER JOIN nv_courses c ON c.id = cert.course_id
             LEFT JOIN nv_users i ON i.id = c.instructor_id
             LEFT JOIN nv_users rb ON rb.id = cert.revoked_by
             WHERE cert.id = ?
             LIMIT 1',
            [$certificateId]
        );

        if ($row === null) {
            return self::failure('not_found');
        }

        return ['ok' => true, 'certificate' => self::presentAdmin($row)];
    }

    /**
     * Revoke one certificate with a reason. The write authorization is locked
     * inside the same transaction as the update, and the audit row is written
     * before commit.
     *
     * @return array<string, mixed>
     */
    public static function adminRevoke(int $actorUserId, int $certificateId, string $reason): array
    {
        if ($actorUserId <= 0 || $certificateId <= 0) {
            return self::failure('not_found');
        }

        $reasonCheck = self::normalizeReason($reason);

        if (($reasonCheck['ok'] ?? false) !== true) {
            return ['ok' => false, 'reason' => 'validation', 'errors' => ['reason' => 'required']];
        }

        $reason = (string) $reasonCheck['reason'];

        if (Database::connection()->inTransaction()) {
            return self::failure('server');
        }

        try {
            return Database::transaction(static function () use (
                $actorUserId,
                $certificateId,
                $reason
            ): array {
                $context = AdminPolicy::lockWriteContext($actorUserId);
                $actor   = $context['actor'];

                if ($actor === null || $context['actor_role'] === null) {
                    return self::failure('forbidden');
                }

                $sessionVersion = self::sessionVersion();

                if ($sessionVersion === null
                    || $sessionVersion !== (int) ($actor['session_version'] ?? 0)
                ) {
                    return self::failure('stale_session');
                }

                if (!AdminPolicy::canAccessAdmin($actor, $context['permissions'])
                    || !in_array(self::PERM_MANAGE, $context['permissions'], true)
                ) {
                    return self::failure('forbidden');
                }

                $row = Database::fetch(
                    'SELECT id, status FROM nv_certificates WHERE id = ? LIMIT 1 FOR UPDATE',
                    [$certificateId]
                );

                if ($row === null) {
                    return self::failure('not_found');
                }

                if ((string) $row['status'] === self::STATUS_REVOKED) {
                    return self::failure('already_revoked');
                }

                Database::execute(
                    'UPDATE nv_certificates
                     SET status = ?, revoked_at = NOW(), revoked_by = ?, revocation_reason = ?
                     WHERE id = ?',
                    [self::STATUS_REVOKED, $actorUserId, $reason, $certificateId]
                );

                AdminAudit::record(
                    $actorUserId,
                    AdminAudit::CERTIFICATE_REVOKED,
                    $certificateId,
                    ['reason' => $reason]
                );

                return [
                    'ok'     => true,
                    'status' => self::STATUS_REVOKED,
                    'reason' => $reason,
                ];
            });
        } catch (Throwable $exception) {
            Logger::error('certificate.revoke_failed', [
                'actor_id'       => $actorUserId,
                'certificate_id' => $certificateId,
                'message'        => $exception->getMessage(),
            ]);

            return self::failure('server');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function issueLocked(int $userId, int $courseId): array
    {
        $enrollment = Database::fetch(
            'SELECT id FROM nv_course_enrollments
             WHERE user_id = ? AND course_id = ?
             LIMIT 1 FOR UPDATE',
            [$userId, $courseId]
        );

        if ($enrollment === null) {
            return self::failure('not_enrolled');
        }

        $course = Database::fetch(
            'SELECT id, status FROM nv_courses WHERE id = ? LIMIT 1',
            [$courseId]
        );

        if ($course === null) {
            return self::failure('not_found');
        }

        if ((string) $course['status'] !== AdminCourses::STATUS_PUBLISHED) {
            return self::failure('not_published');
        }

        $existing = Database::fetch(
            'SELECT id FROM nv_certificates WHERE user_id = ? AND course_id = ? LIMIT 1',
            [$userId, $courseId]
        );

        if ($existing !== null) {
            return ['ok' => true, 'already' => true, 'id' => (int) $existing['id']];
        }

        $lessons = Database::fetch(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN p.id IS NOT NULL AND p.completed_at IS NOT NULL
                                      THEN 1 ELSE 0 END), 0) AS done
             FROM nv_course_lessons l
             LEFT JOIN nv_lesson_progress p
                    ON p.lesson_id = l.id AND p.user_id = ?
             WHERE l.course_id = ? AND l.is_visible = 1',
            [$userId, $courseId]
        );

        $total = (int) ($lessons['total'] ?? 0);
        $done  = (int) ($lessons['done'] ?? 0);

        if ($total <= 0) {
            return self::failure('incomplete');
        }

        if ($done < $total) {
            return self::failure('incomplete');
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $number = self::generateNumber();
            $code   = bin2hex(random_bytes(24));

            try {
                Database::execute(
                    'INSERT INTO nv_certificates
                        (user_id, course_id, certificate_number, verification_code, status, issued_at)
                     VALUES (?, ?, ?, ?, ?, NOW())',
                    [$userId, $courseId, $number, $code, self::STATUS_VALID]
                );
            } catch (PDOException $exception) {
                if ((string) $exception->getCode() !== '23000') {
                    throw $exception;
                }

                // A concurrent request may have inserted the certificate
                // between the lock check and this insert.
                $existing = Database::fetch(
                    'SELECT id FROM nv_certificates WHERE user_id = ? AND course_id = ? LIMIT 1',
                    [$userId, $courseId]
                );

                if ($existing !== null) {
                    return ['ok' => true, 'already' => true, 'id' => (int) $existing['id']];
                }

                // Otherwise the random number or code collided; retry.
                continue;
            }

            $certificateId = Database::lastInsertId();

            AdminAudit::record(
                $userId,
                AdminAudit::CERTIFICATE_ISSUED,
                $certificateId,
                ['course_id' => $courseId, 'student_user_id' => $userId]
            );

            return [
                'ok'      => true,
                'already' => false,
                'id'      => $certificateId,
                'number'  => $number,
            ];
        }

        return self::failure('server');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function studentRows(int $userId, ?int $certificateId = null): array
    {
        $sql = 'SELECT cert.id, cert.certificate_number, cert.verification_code,
                       cert.status, cert.issued_at, cert.revoked_at,
                       u.first_name AS student_first_name, u.last_name AS student_last_name,
                       c.slug AS course_slug, c.title_ar AS course_title_ar,
                       c.title_en AS course_title_en,
                       i.first_name AS instructor_first_name, i.last_name AS instructor_last_name
                FROM nv_certificates cert
                INNER JOIN nv_users u ON u.id = cert.user_id
                INNER JOIN nv_courses c ON c.id = cert.course_id
                LEFT JOIN nv_users i ON i.id = c.instructor_id
                WHERE cert.user_id = ?';

        $params = [$userId];

        if ($certificateId !== null) {
            $sql .= ' AND cert.id = ?';
            $params[] = $certificateId;
        }

        $sql .= ' ORDER BY cert.issued_at DESC, cert.id DESC';

        return Database::fetchAll($sql, $params);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        $id      = (int) $row['id'];
        $slug    = (string) $row['course_slug'];
        $code    = (string) $row['verification_code'];

        return [
            'id'                 => $id,
            'number'             => (string) $row['certificate_number'],
            'verification_code'  => $code,
            'status'             => (string) $row['status'],
            'issued_at'          => (string) $row['issued_at'],
            'issued_label'       => self::dateLabel((string) $row['issued_at']),
            'revoked_at'         => $row['revoked_at'] === null ? null : (string) $row['revoked_at'],
            'student_name'       => self::fullName($row, 'student_first_name', 'student_last_name'),
            'course_title'       => self::localized($row, 'course_title_ar', 'course_title_en'),
            'course_slug'        => $slug,
            'course_url'         => url('courses/' . $slug),
            'instructor'         => self::fullName($row, 'instructor_first_name', 'instructor_last_name'),
            'view_url'           => url('student/certificates/' . $id),
            'print_url'          => url('student/certificates/' . $id) . '?print=1',
            'verification_url'   => url('verify/' . $code),
            'academy'            => (string) setting('brand.name', 'Novavix Academy'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function presentAdmin(array $row): array
    {
        $id = (int) $row['id'];

        return [
            'id'                => $id,
            'number'            => (string) $row['certificate_number'],
            'status'            => (string) $row['status'],
            'issued_at'         => (string) $row['issued_at'],
            'issued_label'      => self::dateLabel((string) $row['issued_at']),
            'revoked_at'        => $row['revoked_at'] === null ? null : (string) $row['revoked_at'],
            'revoked_label'     => $row['revoked_at'] === null
                ? ''
                : self::dateLabel((string) $row['revoked_at']),
            'revocation_reason' => (string) ($row['revocation_reason'] ?? ''),
            'revoked_by'        => self::fullName($row, 'revoked_by_first_name', 'revoked_by_last_name'),
            'student_name'      => self::fullName($row, 'first_name', 'last_name'),
            'student_email'     => (string) ($row['email'] ?? ''),
            'course_title'      => self::localized($row, 'course_title_ar', 'course_title_en'),
            'course_slug'       => (string) $row['course_slug'],
            'course_url'        => url('courses/' . (string) $row['course_slug']),
            'instructor'        => self::fullName($row, 'instructor_first_name', 'instructor_last_name'),
            'verify_url'        => url('verify/' . (string) $row['verification_code']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function authorizeRead(int $actorUserId): array
    {
        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $actor = AdminPolicy::actor($actorUserId);

        if ($actor === null) {
            return self::failure('forbidden');
        }

        $permissions = AdminPolicy::permissions($actor);

        if (!AdminPolicy::canAccessAdmin($actor, $permissions)
            || !in_array(self::PERM_VIEW, $permissions, true)
        ) {
            return self::failure('forbidden');
        }

        return ['ok' => true, 'actor' => $actor, 'permissions' => $permissions];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private static function normalizeFilters(array $filters): array
    {
        $page    = self::positiveInt($filters['page'] ?? null, 1);
        $perPage = min(
            self::MAX_PER_PAGE,
            self::positiveInt($filters['per_page'] ?? null, self::DEFAULT_PER_PAGE)
        );

        $valid  = true;
        $search = '';
        $status = '';

        if (array_key_exists('search', $filters)) {
            $value = $filters['search'];

            if ($value !== null && !is_scalar($value)) {
                $valid = false;
            } elseif ($value !== null) {
                $search = mb_substr(trim((string) $value), 0, self::MAX_SEARCH_LENGTH);
            }
        }

        if (array_key_exists('status', $filters)) {
            $value = $filters['status'];

            if ($value !== null && !is_scalar($value)) {
                $valid = false;
            } elseif ($value !== null) {
                $status = strtolower(trim((string) $value));
            }
        }

        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            $valid = false;
        }

        $where  = [];
        $params = [];

        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where[] = '(cert.certificate_number LIKE ?
                         OR u.first_name LIKE ?
                         OR u.last_name LIKE ?
                         OR u.email LIKE ?
                         OR CONCAT(u.first_name, \' \', u.last_name) LIKE ?
                         OR c.title_ar LIKE ?
                         OR c.title_en LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ($status !== '') {
            $where[] = 'cert.status = ?';
            $params[] = $status;
        }

        return [
            'valid'    => $valid,
            'where'    => $where === [] ? '' : 'WHERE ' . implode(' AND ', $where),
            'params'   => $params,
            'page'     => $page,
            'per_page' => $perPage,
            'search'   => $search,
            'status'   => $status,
        ];
    }

    /**
     * @return array{page: int, per_page: int, total: int, pages: int}
     */
    private static function pagination(int $page, int $perPage, int $total): array
    {
        $pages = $total > 0 ? (int) ceil($total / max(1, $perPage)) : 0;

        return [
            'page'     => $pages > 0 ? min(max(1, $page), $pages) : 1,
            'per_page' => $perPage,
            'total'    => $total,
            'pages'    => $pages,
        ];
    }

    /**
     * @return array{ok: bool, reason?: string}
     */
    private static function normalizeReason(string $reason): array
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        $reason = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $reason);

        $length = mb_strlen($reason);

        if ($length < self::MIN_REASON_LENGTH || $length > self::MAX_REASON_LENGTH) {
            return ['ok' => false, 'reason' => 'required'];
        }

        return ['ok' => true, 'reason' => $reason];
    }

    private static function generateNumber(): string
    {
        return 'NV-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(5)));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function fullName(array $row, string $firstKey, string $lastKey): string
    {
        $name = trim(
            (string) ($row[$firstKey] ?? '') . ' ' . (string) ($row[$lastKey] ?? '')
        );

        return $name;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function localized(array $row, string $arKey, string $enKey): string
    {
        $ar = trim((string) ($row[$arKey] ?? ''));
        $en = trim((string) ($row[$enKey] ?? ''));

        if (locale() === 'en') {
            return $en !== '' ? $en : $ar;
        }

        return $ar !== '' ? $ar : $en;
    }

    private static function dateLabel(string $value): string
    {
        $timestamp = strtotime($value);

        if ($timestamp === false) {
            return '';
        }

        return date('d/m/Y', $timestamp);
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @param mixed $value
     */
    private static function positiveInt($value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d{1,10}$/', $value) === 1) {
            $number = (int) $value;

            return $number > 0 ? $number : $default;
        }

        return $default;
    }

    private static function sessionVersion(): ?int
    {
        if (!isset($_SESSION)
            || !is_array($_SESSION)
            || !array_key_exists('auth_session_version', $_SESSION)
        ) {
            return null;
        }

        $version = $_SESSION['auth_session_version'];

        return is_int($version) && $version > 0 ? $version : null;
    }

    /**
     * @return array{ok: false, reason: string}
     */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
