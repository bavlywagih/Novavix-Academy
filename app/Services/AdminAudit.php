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
    public const USER_PROFILE_UPDATE     = 'user.profile.update';
    public const USER_STATUS_ACTIVATE    = 'user.status.activate';
    public const USER_STATUS_SUSPEND     = 'user.status.suspend';
    public const USER_ROLE_UPDATE        = 'user.role.update';
    public const ROLE_PERMISSIONS_UPDATE = 'role.permissions.update';

    public const STATUS_ACTIVE    = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    /** @var array<string, array{target: string, metadata: string}> */
    private const ACTIONS = [
        self::USER_PROFILE_UPDATE     => ['target' => 'user', 'metadata' => 'profile'],
        self::USER_STATUS_ACTIVATE    => ['target' => 'user', 'metadata' => 'status'],
        self::USER_STATUS_SUSPEND     => ['target' => 'user', 'metadata' => 'status'],
        self::USER_ROLE_UPDATE        => ['target' => 'user', 'metadata' => 'role'],
        self::ROLE_PERMISSIONS_UPDATE => ['target' => 'role', 'metadata' => 'permissions'],
    ];

    /** @var array<int, string> */
    private const PROFILE_FIELDS = ['first_name', 'last_name', 'phone', 'bio'];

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
            'profile'     => ['fields'],
            'status'      => ['old_status', 'new_status'],
            'role'        => ['old_role', 'new_role'],
            'permissions' => ['granted', 'revoked'],
            default       => [],
        };

        foreach (array_keys($metadata) as $key) {
            if (!in_array((string) $key, $allowed, true)) {
                throw new InvalidArgumentException('Audit metadata contains a disallowed key.');
            }
        }

        if ($kind === 'profile') {
            $fields = self::stringList($metadata['fields'] ?? null, self::PROFILE_FIELDS, 'profile field');
            if ($fields === []) {
                throw new InvalidArgumentException('Profile audit metadata needs at least one field.');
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
