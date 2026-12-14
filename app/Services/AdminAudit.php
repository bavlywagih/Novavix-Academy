<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Request;
use InvalidArgumentException;
use JsonException;
use LogicException;
use RuntimeException;

/**
 * Append-only audit trail for sensitive administrative actions.
 *
 * Callers MUST invoke record() inside Database::transaction() together with
 * the business write it describes. record() refuses to run outside an active
 * PDO transaction; this class never starts or commits a transaction itself.
 * If the insert fails, the exception bubbles up and the surrounding transaction
 * rolls the whole administrative action back.
 *
 * Metadata is deliberately narrower than a generic JSON bag: only known keys
 * with known shapes are accepted. E-mail addresses, passwords, tokens, session
 * identifiers and CSRF values have no valid path into this table.
 */
final class AdminAudit
{
    public const USER_CREATED            = 'user.create';
    public const USER_SETUP_LINK_ISSUED  = 'user.setup_link_issued';
    public const USER_PROFILE_UPDATE     = 'user.profile.update';
    public const USER_STATUS_ACTIVATE    = 'user.status.activate';
    public const USER_STATUS_SUSPEND     = 'user.status.suspend';
    public const USER_ROLE_UPDATE        = 'user.role.update';
    public const ROLE_PERMISSIONS_UPDATE = 'role.permissions.update';

    public const COURSE_CREATED         = 'course.create';
    public const COURSE_UPDATED         = 'course.update';
    public const COURSE_STATUS_UPDATE   = 'course.status.update';
    public const COURSE_CONTENT_UPDATE  = 'course.content.update';
    public const MEDIA_LIBRARY_UPDATE   = 'media_library.update';
    public const ASSIGNMENT_UPDATE      = 'assignment.update';

    public const COURSE_CATEGORY_CREATED = 'course_category.create';
    public const COURSE_CATEGORY_UPDATED = 'course_category.update';
    public const COURSE_CATEGORY_DELETED = 'course_category.delete';

    public const LEARNING_PATH_CREATED       = 'learning_path.create';
    public const LEARNING_PATH_UPDATED       = 'learning_path.update';
    public const LEARNING_PATH_STATUS_UPDATE = 'learning_path.status.update';
    public const LEARNING_PATH_COURSES_UPDATE = 'learning_path.courses.update';

    public const CERTIFICATE_ISSUED  = 'certificate.issue';
    public const CERTIFICATE_REVOKED = 'certificate.revoke';
    public const CERTIFICATE_EXCEPTION = 'certificate.exception';

    public const ORDER_CREATED         = 'order.create';
    public const ORDER_PROOF_SUBMITTED = 'order.proof.submit';
    public const ORDER_APPROVED        = 'order.approve';
    public const ORDER_REJECTED        = 'order.reject';
    public const ORDER_CANCELLED       = 'order.cancel';

    public const PAYMENT_METHOD_CREATED = 'payment_method.create';
    public const PAYMENT_METHOD_UPDATED = 'payment_method.update';

    public const COUPON_CREATED      = 'coupon.create';
    public const COUPON_UPDATED      = 'coupon.update';
    public const COUPON_STATUS_UPDATE = 'coupon.status.update';

    public const INSTRUCTOR_RATING_STATUS_UPDATE = 'instructor_rating.status.update';

    public const STATUS_ACTIVE    = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    /** @var array<string, array{target: string, metadata: string}> */
    private const ACTIONS = [
        self::USER_CREATED            => ['target' => 'user', 'metadata' => 'none'],
        self::USER_SETUP_LINK_ISSUED  => ['target' => 'user', 'metadata' => 'none'],
        self::USER_PROFILE_UPDATE     => ['target' => 'user', 'metadata' => 'profile'],
        self::USER_STATUS_ACTIVATE    => ['target' => 'user', 'metadata' => 'status'],
        self::USER_STATUS_SUSPEND     => ['target' => 'user', 'metadata' => 'status'],
        self::USER_ROLE_UPDATE        => ['target' => 'user', 'metadata' => 'role'],
        self::ROLE_PERMISSIONS_UPDATE => ['target' => 'role', 'metadata' => 'permissions'],
        self::COURSE_CREATED          => ['target' => 'course', 'metadata' => 'course'],
        self::COURSE_UPDATED          => ['target' => 'course', 'metadata' => 'course'],
        self::COURSE_STATUS_UPDATE    => ['target' => 'course', 'metadata' => 'course_status'],
        self::COURSE_CONTENT_UPDATE   => ['target' => 'course', 'metadata' => 'course_content'],
        self::MEDIA_LIBRARY_UPDATE    => ['target' => 'media_library', 'metadata' => 'course_content'],
        self::ASSIGNMENT_UPDATE       => ['target' => 'assignment', 'metadata' => 'course_content'],
        self::COURSE_CATEGORY_CREATED => ['target' => 'course_category', 'metadata' => 'course_category'],
        self::COURSE_CATEGORY_UPDATED => ['target' => 'course_category', 'metadata' => 'course_category'],
        self::COURSE_CATEGORY_DELETED => ['target' => 'course_category', 'metadata' => 'none'],
        self::LEARNING_PATH_CREATED        => ['target' => 'learning_path', 'metadata' => 'learning_path'],
        self::LEARNING_PATH_UPDATED        => ['target' => 'learning_path', 'metadata' => 'learning_path'],
        self::LEARNING_PATH_STATUS_UPDATE  => ['target' => 'learning_path', 'metadata' => 'learning_path_status'],
        self::LEARNING_PATH_COURSES_UPDATE => ['target' => 'learning_path', 'metadata' => 'learning_path_courses'],
        self::CERTIFICATE_ISSUED  => ['target' => 'certificate', 'metadata' => 'certificate_issue'],
        self::CERTIFICATE_REVOKED => ['target' => 'certificate', 'metadata' => 'certificate_revoke'],
        self::CERTIFICATE_EXCEPTION => ['target' => 'certificate', 'metadata' => 'certificate_exception'],
        self::ORDER_CREATED         => ['target' => 'order', 'metadata' => 'order_create'],
        self::ORDER_PROOF_SUBMITTED => ['target' => 'order', 'metadata' => 'order_proof'],
        self::ORDER_APPROVED        => ['target' => 'order', 'metadata' => 'order_status'],
        self::ORDER_REJECTED        => ['target' => 'order', 'metadata' => 'order_reject'],
        self::ORDER_CANCELLED       => ['target' => 'order', 'metadata' => 'order_status'],
        self::PAYMENT_METHOD_CREATED => ['target' => 'payment_method', 'metadata' => 'payment_method'],
        self::PAYMENT_METHOD_UPDATED => ['target' => 'payment_method', 'metadata' => 'payment_method'],
        self::COUPON_CREATED       => ['target' => 'coupon', 'metadata' => 'coupon'],
        self::COUPON_UPDATED       => ['target' => 'coupon', 'metadata' => 'coupon'],
        self::COUPON_STATUS_UPDATE => ['target' => 'coupon', 'metadata' => 'coupon_status'],
        self::INSTRUCTOR_RATING_STATUS_UPDATE => ['target' => 'instructor_rating', 'metadata' => 'rating_status'],
    ];

    /** @var array<int, string> */
    private const PROFILE_FIELDS = ['first_name', 'last_name', 'phone', 'bio'];

    /** @var array<int, string> */
    private const COURSE_FIELDS = [
        'title_ar',
        'slug',
        'summary_ar',
        'description_ar',
        'level',
        'duration',
        'price',
        'discount_price',
        'discount_starts_at',
        'discount_ends_at',
        'image',
        'status',
        'instructor',
        'is_free',
        'is_featured',
        'price_visible',
        'sales_enabled',
        'enrollment_open',
        'categories',
        'sort_order',
    ];

    /** @var array<int, string> */
    private const COUPON_FIELDS = [
        'code',
        'name_ar',
        'description_ar',
        'discount_type',
        'discount_value',
        'starts_at',
        'ends_at',
        'max_uses',
        'max_uses_per_student',
        'min_order_amount',
        'scope',
        'courses',
        'categories',
        'is_active',
    ];

    /** @var array<int, string> */
    private const COURSE_CATEGORY_FIELDS = [
        'title_ar',
        'slug',
        'description_ar',
        'icon',
        'is_active',
        'sort_order',
    ];

    /** @var array<int, string> */
    private const LEARNING_PATH_FIELDS = [
        'title_ar',
        'slug',
        'summary_ar',
        'description_ar',
        'image',
        'level',
        'estimated_duration',
        'category',
        'status',
        'sort_order',
    ];

    /** @var array<int, string> */
    private const LEARNING_PATH_COURSE_FIELDS = ['courses', 'order'];

    /** @var array<int, string> */
    private const CONTENT_ENTITIES = ['section', 'lesson', 'file', 'block', 'media_library', 'assignment'];

    /** @var array<int, string> */
    private const CONTENT_OPERATIONS = ['create', 'update', 'delete', 'reorder', 'upload', 'attach', 'grade'];

    /** @var array<int, string> */
    private const COURSE_STATUSES = ['draft', 'published', 'archived'];

    /** @var array<int, string> */
    private const ORDER_STATUSES = [
        'pending_payment',
        'payment_submitted',
        'under_review',
        'paid',
        'rejected',
        'cancelled',
        'refunded',
    ];

    /** @var array<int, string> */
    private const PAYMENT_METHOD_FIELDS = [
        'slug',
        'name_ar',
        'instructions_ar',
        'details_ar',
        'provider',
        'is_active',
        'sort_order',
    ];

    /** @var array<int, string> */
    private const PATH_STATUSES = ['draft', 'published', 'archived'];

    /** @var array<int, string> */
    private const STATUSES = [self::STATUS_ACTIVE, self::STATUS_SUSPENDED];

    /**
     * Persist one audit row and return its id.
     *
     * @param array<string, mixed> $metadata Shape depends on the action; see
     *                                      normalizeMetadata().
     */
    public static function record(
        int $actorUserId,
        string $action,
        int $targetId,
        array $metadata = []
    ): int {
        if ($actorUserId <= 0) {
            throw new InvalidArgumentException('Audit actor must be a positive user id.');
        }

        if ($targetId <= 0) {
            throw new InvalidArgumentException('Audit target must be a positive id.');
        }

        $definition = self::ACTIONS[$action] ?? null;
        if ($definition === null) {
            throw new InvalidArgumentException('Unknown audit action.');
        }

        $metadata = self::normalizeMetadata($definition['metadata'], $metadata);
        $json     = self::encodeMetadata($metadata);

        if (!Database::connection()->inTransaction()) {
            throw new LogicException(
                'AdminAudit::record() must be called inside Database::transaction().'
            );
        }

        Database::execute(
            'INSERT INTO nv_activity_log
                (actor_user_id, action, target_type, target_id, metadata, ip)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $actorUserId,
                $action,
                $definition['target'],
                $targetId,
                $json,
                self::actorIp(),
            ]
        );

        return Database::lastInsertId();
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private static function normalizeMetadata(string $kind, array $metadata): array
    {
        $allowed = match ($kind) {
            'none'          => [],
            'profile'       => ['fields'],
            'status'        => ['old_status', 'new_status'],
            'role'          => ['old_role', 'new_role'],
            'permissions'   => ['granted', 'revoked'],
            'course'        => ['fields'],
            'course_status' => ['old_status', 'new_status'],
            'course_content' => ['entity', 'operation', 'entity_id'],
            'course_category' => ['fields'],
            'learning_path'  => ['fields'],
            'learning_path_status'  => ['old_status', 'new_status'],
            'learning_path_courses' => ['fields'],
            'certificate_issue'  => ['course_id', 'student_user_id'],
            'certificate_revoke' => ['reason'],
            'certificate_exception' => ['course_id', 'student_user_id', 'reason'],
            'order_create'       => ['course_id', 'amount', 'currency'],
            'order_proof'        => ['payment_id', 'mime'],
            'order_status'       => ['from_status', 'to_status', 'amount', 'currency'],
            'order_reject'       => ['from_status', 'to_status', 'reason'],
            'payment_method'     => ['fields'],
            'coupon'             => ['fields'],
            'coupon_status'      => ['old_status', 'new_status'],
            'rating_status'      => ['old_status', 'new_status'],
            default         => [],
        };

        foreach (array_keys($metadata) as $key) {
            if (!in_array((string) $key, $allowed, true)) {
                throw new InvalidArgumentException('Audit metadata contains a disallowed key.');
            }
        }

        if ($kind === 'none') {
            return [];
        }

        if ($kind === 'profile') {
            $fields = self::stringList($metadata['fields'] ?? null, self::PROFILE_FIELDS, 'profile field');
            if ($fields === []) {
                throw new InvalidArgumentException('Profile audit metadata needs at least one field.');
            }

            return ['fields' => $fields];
        }

        if ($kind === 'course') {
            $fields = self::stringList($metadata['fields'] ?? null, self::COURSE_FIELDS, 'course field');
            if ($fields === []) {
                throw new InvalidArgumentException('Course audit metadata needs at least one field.');
            }

            return ['fields' => $fields];
        }

        if ($kind === 'course_category') {
            $fields = self::stringList(
                $metadata['fields'] ?? null,
                self::COURSE_CATEGORY_FIELDS,
                'course category field'
            );
            if ($fields === []) {
                throw new InvalidArgumentException('Course category audit metadata needs at least one field.');
            }

            return ['fields' => $fields];
        }

        if ($kind === 'coupon') {
            $fields = self::stringList($metadata['fields'] ?? null, self::COUPON_FIELDS, 'coupon field');
            if ($fields === []) {
                throw new InvalidArgumentException('Coupon audit metadata needs at least one field.');
            }

            return ['fields' => $fields];
        }

        if ($kind === 'coupon_status') {
            $old = (string) ($metadata['old_status'] ?? '');
            $new = (string) ($metadata['new_status'] ?? '');

            if (!in_array($old, ['active', 'inactive'], true)
                || !in_array($new, ['active', 'inactive'], true)
                || $old === $new
            ) {
                throw new InvalidArgumentException('Coupon status audit metadata must describe a change.');
            }

            return ['old_status' => $old, 'new_status' => $new];
        }

        if ($kind === 'course_status') {
            $old = self::courseStatus($metadata['old_status'] ?? null);
            $new = self::courseStatus($metadata['new_status'] ?? null);

            if ($old === $new) {
                throw new InvalidArgumentException('Course status audit metadata must describe a change.');
            }

            return ['old_status' => $old, 'new_status' => $new];
        }

        if ($kind === 'learning_path') {
            $fields = self::stringList($metadata['fields'] ?? null, self::LEARNING_PATH_FIELDS, 'learning path field');
            if ($fields === []) {
                throw new InvalidArgumentException('Learning path audit metadata needs at least one field.');
            }

            return ['fields' => $fields];
        }

        if ($kind === 'learning_path_status') {
            $old = self::pathStatus($metadata['old_status'] ?? null);
            $new = self::pathStatus($metadata['new_status'] ?? null);

            if ($old === $new) {
                throw new InvalidArgumentException('Learning path status audit metadata must describe a change.');
            }

            return ['old_status' => $old, 'new_status' => $new];
        }

        if ($kind === 'learning_path_courses') {
            $fields = self::stringList(
                $metadata['fields'] ?? null,
                self::LEARNING_PATH_COURSE_FIELDS,
                'learning path course field'
            );
            if ($fields === []) {
                throw new InvalidArgumentException('Learning path course audit metadata needs at least one field.');
            }

            return ['fields' => $fields];
        }

        if ($kind === 'course_content') {
            $entity = $metadata['entity'] ?? null;
            $operation = $metadata['operation'] ?? null;
            $entityId = $metadata['entity_id'] ?? null;

            if (!is_string($entity) || !in_array($entity, self::CONTENT_ENTITIES, true)) {
                throw new InvalidArgumentException('Course content entity is invalid.');
            }

            if (!is_string($operation) || !in_array($operation, self::CONTENT_OPERATIONS, true)) {
                throw new InvalidArgumentException('Course content operation is invalid.');
            }

            if (!is_int($entityId) || $entityId <= 0) {
                throw new InvalidArgumentException('Course content target is invalid.');
            }

            return ['entity' => $entity, 'operation' => $operation, 'entity_id' => $entityId];
        }

        if ($kind === 'certificate_issue') {
            $courseId  = $metadata['course_id'] ?? null;
            $studentId = $metadata['student_user_id'] ?? null;

            if (!is_int($courseId) || $courseId <= 0) {
                throw new InvalidArgumentException('Certificate course id is invalid.');
            }

            if (!is_int($studentId) || $studentId <= 0) {
                throw new InvalidArgumentException('Certificate student id is invalid.');
            }

            return ['course_id' => $courseId, 'student_user_id' => $studentId];
        }

        if ($kind === 'certificate_revoke') {
            return ['reason' => self::reason($metadata['reason'] ?? null)];
        }

        if ($kind === 'order_create') {
            $courseId = $metadata['course_id'] ?? null;
            $amount   = self::money($metadata['amount'] ?? null);
            $currency = self::currency($metadata['currency'] ?? null);

            if (!is_int($courseId) || $courseId <= 0) {
                throw new InvalidArgumentException('Order course id is invalid.');
            }

            return [
                'course_id' => $courseId,
                'amount'    => $amount,
                'currency'  => $currency,
            ];
        }

        if ($kind === 'order_proof') {
            $paymentId = $metadata['payment_id'] ?? null;
            $mime      = $metadata['mime'] ?? null;

            if (!is_int($paymentId) || $paymentId <= 0) {
                throw new InvalidArgumentException('Order payment id is invalid.');
            }

            if (!is_string($mime)
                || preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime) !== 1
                || strlen($mime) > 100
            ) {
                throw new InvalidArgumentException('Order proof mime is invalid.');
            }

            return ['payment_id' => $paymentId, 'mime' => $mime];
        }

        if ($kind === 'order_status') {
            $from     = self::orderStatus($metadata['from_status'] ?? null);
            $to       = self::orderStatus($metadata['to_status'] ?? null);
            $amount   = self::money($metadata['amount'] ?? null);
            $currency = self::currency($metadata['currency'] ?? null);

            if ($from === $to) {
                throw new InvalidArgumentException('Order status audit metadata must describe a change.');
            }

            return [
                'from_status' => $from,
                'to_status'   => $to,
                'amount'      => $amount,
                'currency'    => $currency,
            ];
        }

        if ($kind === 'order_reject') {
            $from = self::orderStatus($metadata['from_status'] ?? null);
            $to   = self::orderStatus($metadata['to_status'] ?? null);

            if ($from === $to || $to !== 'rejected') {
                throw new InvalidArgumentException('Order rejection metadata is invalid.');
            }

            return [
                'from_status' => $from,
                'to_status'   => $to,
                'reason'      => self::reason($metadata['reason'] ?? null),
            ];
        }

        if ($kind === 'payment_method') {
            $fields = self::stringList(
                $metadata['fields'] ?? null,
                self::PAYMENT_METHOD_FIELDS,
                'payment method field'
            );

            if ($fields === []) {
                throw new InvalidArgumentException('Payment method audit metadata needs at least one field.');
            }

            return ['fields' => $fields];
        }

        if ($kind === 'status') {
            $old = self::status($metadata['old_status'] ?? null);
            $new = self::status($metadata['new_status'] ?? null);

            if ($old === $new) {
                throw new InvalidArgumentException('Status audit metadata must describe a change.');
            }

            return ['old_status' => $old, 'new_status' => $new];
        }

        if ($kind === 'rating_status') {
            // Moderation is auditable even when the state did not move: the
            // trail proves that staff reviewed the rating.
            return [
                'old_status' => self::ratingStatus($metadata['old_status'] ?? null),
                'new_status' => self::ratingStatus($metadata['new_status'] ?? null),
            ];
        }

        if ($kind === 'role') {
            $old = self::roleName($metadata['old_role'] ?? null);
            $new = self::roleName($metadata['new_role'] ?? null);

            if ($old === $new) {
                throw new InvalidArgumentException('Role audit metadata must describe a change.');
            }

            return ['old_role' => $old, 'new_role' => $new];
        }

        if ($kind === 'permissions') {
            $granted = self::stringList($metadata['granted'] ?? null, null, 'permission');
            $revoked = self::stringList($metadata['revoked'] ?? null, null, 'permission');

            if ($granted === [] && $revoked === []) {
                throw new InvalidArgumentException('Permission audit metadata must describe a change.');
            }

            if (array_intersect($granted, $revoked) !== []) {
                throw new InvalidArgumentException('A permission cannot be granted and revoked together.');
            }

            return ['granted' => $granted, 'revoked' => $revoked];
        }

        return [];
    }

    /**
     * @param mixed $value
     * @param array<int, string>|null $allowed
     * @return array<int, string>
     */
    private static function stringList($value, ?array $allowed, string $label): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('Audit metadata list is invalid.');
        }

        $result = [];

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidArgumentException('Audit metadata ' . $label . ' is invalid.');
            }

            $item = trim($item);

            if ($item === '' || strlen($item) > 80) {
                throw new InvalidArgumentException('Audit metadata ' . $label . ' is invalid.');
            }

            if ($allowed !== null && !in_array($item, $allowed, true)) {
                throw new InvalidArgumentException('Audit metadata ' . $label . ' is not allowed.');
            }

            if ($allowed === null && preg_match('/^[a-z][a-z0-9._]{2,79}$/', $item) !== 1) {
                throw new InvalidArgumentException('Audit metadata ' . $label . ' is invalid.');
            }

            $result[] = $item;
        }

        $result = array_values(array_unique($result));
        sort($result, SORT_STRING);

        return $result;
    }

    /**
     * @param mixed $value
     */
    private static function status($value): string
    {
        if (!is_string($value) || !in_array($value, self::STATUSES, true)) {
            throw new InvalidArgumentException('Audit status is invalid.');
        }

        return $value;
    }

    /**
     * Moderation states for instructor ratings. Kept local to the audit layer so
     * AdminAudit does not depend on the service that owns the table.
     */
    private static function ratingStatus($value): string
    {
        if (!is_string($value) || !in_array($value, ['published', 'hidden'], true)) {
            throw new InvalidArgumentException('Audit rating status is invalid.');
        }

        return $value;
    }

    /**
     * @param mixed $value
     */
    private static function courseStatus($value): string
    {
        if (!is_string($value) || !in_array($value, self::COURSE_STATUSES, true)) {
            throw new InvalidArgumentException('Audit course status is invalid.');
        }

        return $value;
    }

    /**
     * @param mixed $value
     */
    private static function pathStatus($value): string
    {
        if (!is_string($value) || !in_array($value, self::PATH_STATUSES, true)) {
            throw new InvalidArgumentException('Audit learning path status is invalid.');
        }

        return $value;
    }

    /**
     * @param mixed $value
     */
    private static function orderStatus($value): string
    {
        if (!is_string($value) || !in_array($value, self::ORDER_STATUSES, true)) {
            throw new InvalidArgumentException('Audit order status is invalid.');
        }

        return $value;
    }

    /**
     * @param mixed $value
     */
    private static function money($value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('Audit amount is invalid.');
        }

        $value = trim((string) $value);

        if (preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $value) !== 1) {
            throw new InvalidArgumentException('Audit amount is invalid.');
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @param mixed $value
     */
    private static function currency($value): string
    {
        if (!is_string($value) || preg_match('/^[A-Z]{3}$/', $value) !== 1) {
            throw new InvalidArgumentException('Audit currency is invalid.');
        }

        return $value;
    }

    /**
     * Single-line, control-character-free free text between 3 and 500 chars.
     *
     * @param mixed $value
     */
    private static function reason($value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Audit reason is invalid.');
        }

        $reason = trim((string) preg_replace('/\s+/u', ' ', $value));
        $reason = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $reason);
        $length = mb_strlen($reason);

        if ($length < 3 || $length > 500) {
            throw new InvalidArgumentException('Audit reason is invalid.');
        }

        return $reason;
    }

    /**
     * @param mixed $value
     */
    private static function roleName($value): string
    {
        if (!is_string($value) || preg_match('/^[a-z][a-z0-9_]{2,39}$/', $value) !== 1) {
            throw new InvalidArgumentException('Audit role is invalid.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function encodeMetadata(array $metadata): ?string
    {
        if ($metadata === []) {
            return null;
        }

        try {
            $json = json_encode(
                $metadata,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode audit metadata.', 0, $exception);
        }

        return $json;
    }

    private static function actorIp(): string
    {
        if (PHP_SAPI === 'cli') {
            return '';
        }

        return self::truncateIp(Request::ip());
    }

    /**
     * Reduce an address to its network prefix so the audit trail does not keep
     * a full client IP address.
     *
     * IPv4 addresses are reduced to /24 and IPv6 addresses to /64. Invalid or
     * unavailable values are discarded.
     */
    private static function truncateIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '';
        }

        $packed = inet_pton($ip);

        if ($packed === false) {
            return '';
        }

        if (strlen($packed) === 4) {
            $packed = substr($packed, 0, 3) . "\0";
        } elseif (strlen($packed) === 16) {
            $packed = substr($packed, 0, 8) . str_repeat("\0", 8);
        } else {
            return '';
        }

        $network = inet_ntop($packed);

        return is_string($network) ? $network : '';
    }
}
