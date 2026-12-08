<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use PDOException;
use RuntimeException;

/**
 * Administrator-configurable manual payment methods.
 *
 * Only the manual provider exists. No account number, wallet address or bank
 * detail is ever hardcoded here or seeded by a migration: the administrator
 * writes whatever receiving details are correct for the academy, in Arabic and
 * English. Future Fawry/card/wallet providers need a real contract and their
 * own adapter; they must not be faked through this service.
 */
final class PaymentMethodsService
{
    public const PROVIDER_MANUAL = 'manual';

    public static function available(): bool
    {
        return Schema::hasTable('nv_payment_methods');
    }

    /** @return array<string, mixed> */
    private static function unavailable(): array
    {
        return ['ok' => false, 'reason' => 'unavailable'];
    }

    /** @var array<int, string> */
    private const FIELDS = [
        'slug',
        'name_ar',
        'name_en',
        'instructions_ar',
        'instructions_en',
        'details_ar',
        'details_en',
        'is_active',
        'sort_order',
    ];

    /**
     * Active methods for the checkout page. No authorization: the checkout
     * itself requires a signed-in student.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function activeOptions(): array
    {
        if (!self::available()) {
            return [];
        }

        $rows = Database::fetchAll(
            "SELECT * FROM nv_payment_methods
             WHERE is_active = 1 AND provider = 'manual'
             ORDER BY sort_order ASC, id ASC"
        );

        return array_map([self::class, 'publicMethod'], $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public static function list(int $actorUserId): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        $auth = self::authorize($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $rows = Database::fetchAll(
            'SELECT * FROM nv_payment_methods ORDER BY sort_order ASC, id ASC'
        );

        return [
            'ok'    => true,
            'items' => array_map([self::class, 'publicMethod'], $rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function find(int $actorUserId, int $id): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        $auth = self::authorize($actorUserId);

        if (($auth['ok'] ?? false) !== true) {
            return $auth;
        }

        $row = Database::fetch('SELECT * FROM nv_payment_methods WHERE id = ?', [$id]);

        if ($row === null) {
            return self::failure('not_found');
        }

        return ['ok' => true, 'method' => self::publicMethod($row, true)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function create(int $actorUserId, array $input): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $normalized = self::normalize($input);

        if (($normalized['ok'] ?? false) !== true) {
            return $normalized;
        }

        $values = $normalized['values'];

        return Database::transaction(static function () use ($actorUserId, $values): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            if (self::slugExists($values['slug'])) {
                return self::validation(['slug' => 'slug_taken']);
            }

            try {
                Database::execute(
                    "INSERT INTO nv_payment_methods
                        (slug, name_ar, name_en, instructions_ar, instructions_en,
                         details_ar, details_en, provider, is_active, sort_order,
                         created_by, updated_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'manual', ?, ?, ?, ?)",
                    [
                        $values['slug'],
                        $values['name_ar'],
                        $values['name_en'],
                        $values['instructions_ar'],
                        $values['instructions_en'],
                        $values['details_ar'],
                        $values['details_en'],
                        $values['is_active'] ? 1 : 0,
                        $values['sort_order'],
                        $actorUserId,
                        $actorUserId,
                    ]
                );
            } catch (PDOException $exception) {
                if (self::isDuplicateKey($exception)) {
                    return self::validation(['slug' => 'slug_taken']);
                }

                throw $exception;
            }

            $id = Database::lastInsertId();

            AdminAudit::record(
                $actorUserId,
                AdminAudit::PAYMENT_METHOD_CREATED,
                $id,
                ['fields' => array_values(array_filter(
                    self::auditFields($values),
                    static fn (string $field): bool => $field !== 'slug'
                        || $values['slug'] !== ''
                ))]
            );

            return ['ok' => true, 'changed' => true, 'id' => $id];
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function update(int $actorUserId, int $id, array $input): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        if ($id <= 0) {
            return self::failure('not_found');
        }

        $normalized = self::normalize($input);

        if (($normalized['ok'] ?? false) !== true) {
            return $normalized;
        }

        $values = $normalized['values'];

        return Database::transaction(static function () use ($actorUserId, $id, $values): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $current = Database::fetch(
                'SELECT * FROM nv_payment_methods WHERE id = ? FOR UPDATE',
                [$id]
            );

            if ($current === null) {
                return self::failure('not_found');
            }

            if ((string) $current['provider'] !== self::PROVIDER_MANUAL) {
                return self::failure('invalid_state');
            }

            if (self::slugExists($values['slug'], $id)) {
                return self::validation(['slug' => 'slug_taken']);
            }

            $changed = [];

            foreach (self::FIELDS as $field) {
                $old = $field === 'is_active'
                    ? (int) ($current[$field] ?? 0)
                    : (string) ($current[$field] ?? '');
                $new = $field === 'is_active'
                    ? ($values[$field] ? 1 : 0)
                    : (string) $values[$field];

                if ($old !== $new) {
                    $changed[] = $field;
                }
            }

            if ($changed === []) {
                return ['ok' => true, 'changed' => false, 'id' => $id];
            }

            Database::execute(
                'UPDATE nv_payment_methods
                 SET slug = ?, name_ar = ?, name_en = ?, instructions_ar = ?,
                     instructions_en = ?, details_ar = ?, details_en = ?,
                     is_active = ?, sort_order = ?, updated_by = ?
                 WHERE id = ?',
                [
                    $values['slug'],
                    $values['name_ar'],
                    $values['name_en'],
                    $values['instructions_ar'],
                    $values['instructions_en'],
                    $values['details_ar'],
                    $values['details_en'],
                    $values['is_active'] ? 1 : 0,
                    $values['sort_order'],
                    $actorUserId,
                    $id,
                ]
            );

            AdminAudit::record(
                $actorUserId,
                AdminAudit::PAYMENT_METHOD_UPDATED,
                $id,
                ['fields' => $changed]
            );

            return ['ok' => true, 'changed' => true, 'id' => $id];
        });
    }

    /**
     * Quick activate/deactivate used by the admin switch.
     *
     * @return array<string, mixed>
     */
    public static function setActive(int $actorUserId, int $id, bool $active): array
    {
        if (!self::available()) {
            return self::unavailable();
        }

        if ($id <= 0) {
            return self::failure('not_found');
        }

        return Database::transaction(static function () use ($actorUserId, $id, $active): array {
            $auth = self::authorizeWrite($actorUserId);

            if (($auth['ok'] ?? false) !== true) {
                return $auth;
            }

            $current = Database::fetch(
                'SELECT id, is_active FROM nv_payment_methods WHERE id = ? FOR UPDATE',
                [$id]
            );

            if ($current === null) {
                return self::failure('not_found');
            }

            if ((int) $current['is_active'] === ($active ? 1 : 0)) {
                return ['ok' => true, 'changed' => false, 'id' => $id];
            }

            Database::execute(
                'UPDATE nv_payment_methods SET is_active = ?, updated_by = ? WHERE id = ?',
                [$active ? 1 : 0, $actorUserId, $id]
            );

            AdminAudit::record(
                $actorUserId,
                AdminAudit::PAYMENT_METHOD_UPDATED,
                $id,
                ['fields' => ['is_active']]
            );

            return ['ok' => true, 'changed' => true, 'id' => $id];
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function normalize(array $input): array
    {
        $errors = [];

        $slug = strtolower(trim(self::scalar($input['slug'] ?? '')));

        if ($slug === '') {
            $errors['slug'] = 'required';
        } elseif (preg_match('/^[a-z][a-z0-9-]{1,39}$/', $slug) !== 1) {
            $errors['slug'] = 'slug_format';
        }

        $nameAr = self::scalar($input['name_ar'] ?? '');
        $nameEn = self::scalar($input['name_en'] ?? '');

        if ($nameAr === '') {
            $errors['name_ar'] = 'required';
        } elseif (mb_strlen($nameAr) > 120) {
            $errors['name_ar'] = 'too_long';
        }

        if ($nameEn === '') {
            $nameEn = $nameAr;
        }

        if (mb_strlen($nameEn) > 120) {
            $errors['name_en'] = 'too_long';
        }

        $instructionsAr = self::text($input['instructions_ar'] ?? '');
        $instructionsEn = self::text($input['instructions_en'] ?? '');
        $detailsAr      = self::text($input['details_ar'] ?? '');
        $detailsEn      = self::text($input['details_en'] ?? '');

        foreach ([
            'instructions_ar' => $instructionsAr,
            'instructions_en' => $instructionsEn,
            'details_ar'      => $detailsAr,
            'details_en'      => $detailsEn,
        ] as $field => $value) {
            if (mb_strlen($value) > 2000) {
                $errors[$field] = 'too_long';
            }
        }

        $sort = self::scalar($input['sort_order'] ?? '');

        if ($sort === '') {
            $sort = 0;
        } elseif (preg_match('/^\d{1,6}$/', $sort) !== 1) {
            $errors['sort_order'] = 'invalid_order';
        } else {
            $sort = (int) $sort;
        }

        $active = $input['is_active'] ?? false;

        if (is_string($active)) {
            $active = in_array(strtolower(trim($active)), ['1', 'true', 'on', 'yes'], true);
        } else {
            $active = (bool) $active;
        }

        if ($errors !== []) {
            return self::validation($errors);
        }

        return [
            'ok'     => true,
            'values' => [
                'slug'           => $slug,
                'name_ar'        => $nameAr,
                'name_en'        => $nameEn,
                'instructions_ar' => $instructionsAr === '' ? null : $instructionsAr,
                'instructions_en' => $instructionsEn === '' ? null : $instructionsEn,
                'details_ar'      => $detailsAr === '' ? null : $detailsAr,
                'details_en'      => $detailsEn === '' ? null : $detailsEn,
                'is_active'       => $active,
                'sort_order'      => (int) $sort,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function publicMethod(array $row, bool $detail = false): array
    {
        $method = [
            'id'             => (int) $row['id'],
            'slug'           => (string) $row['slug'],
            'name'           => self::localized($row, 'name_ar', 'name_en'),
            'name_ar'        => (string) $row['name_ar'],
            'name_en'        => (string) $row['name_en'],
            'instructions'   => self::localized($row, 'instructions_ar', 'instructions_en'),
            'instructions_ar' => (string) ($row['instructions_ar'] ?? ''),
            'instructions_en' => (string) ($row['instructions_en'] ?? ''),
            'details'        => self::localized($row, 'details_ar', 'details_en'),
            'details_ar'     => (string) ($row['details_ar'] ?? ''),
            'details_en'     => (string) ($row['details_en'] ?? ''),
            'provider'       => (string) $row['provider'],
            'is_active'      => (int) $row['is_active'] === 1,
            'sort_order'     => (int) $row['sort_order'],
            'created_at'     => (string) $row['created_at'],
            'updated_at'     => (string) $row['updated_at'],
        ];

        if ($detail) {
            $method['used_orders'] = (int) Database::scalar(
                'SELECT COUNT(*) FROM nv_course_orders WHERE payment_method_id = ?',
                [(int) $row['id']]
            );
        }

        return $method;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<int, string>
     */
    private static function auditFields(array $values): array
    {
        $fields = ['slug', 'name_ar', 'name_en'];

        foreach (['instructions_ar', 'instructions_en', 'details_ar', 'details_en'] as $field) {
            if ($values[$field] !== null) {
                $fields[] = $field;
            }
        }

        if ($values['is_active']) {
            $fields[] = 'is_active';
        }

        if ((int) $values['sort_order'] > 0) {
            $fields[] = 'sort_order';
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private static function authorize(int $actorUserId): array
    {
        if ($actorUserId <= 0) {
            return self::failure('forbidden');
        }

        $actor = AdminPolicy::actor($actorUserId);

        if ($actor === null) {
            return self::failure('forbidden');
        }

        $permissions = AdminPolicy::permissions($actor);

        if (!AdminPolicy::canManageSettings($actor, $permissions)) {
            return self::failure('forbidden');
        }

        return ['ok' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private static function authorizeWrite(int $actorUserId): array
    {
        $context = AdminPolicy::lockWriteContext($actorUserId);

        if ($context['actor'] === null || $context['actor_role'] === null) {
            return self::failure('forbidden');
        }

        $version = self::sessionVersion();

        if ($version === null || $version !== (int) $context['actor']['session_version']) {
            return self::failure('stale_session');
        }

        if (!AdminPolicy::canManageSettings($context['actor'], $context['permissions'])) {
            return self::failure('forbidden');
        }

        return ['ok' => true];
    }

    private static function slugExists(string $slug, int $excludeId = 0): bool
    {
        return Database::fetch(
            'SELECT id FROM nv_payment_methods WHERE slug = ? AND id <> ? LIMIT 1',
            [$slug, $excludeId]
        ) !== null;
    }

    private static function isDuplicateKey(PDOException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $exception->getCode() === '23000' || $driverCode === 1062;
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
     * Single-line free text, no control characters, trimmed.
     *
     * @param mixed $value
     */
    private static function scalar($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        return trim((string) $value);
    }

    /**
     * @param mixed $value
     */
    private static function text($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $value = (string) $value;
        $value = (string) preg_replace('/\r\n?/', "\n", $value);

        return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function localized(array $row, string $arKey, string $enKey): string
    {
        $ar = (string) ($row[$arKey] ?? '');
        $en = (string) ($row[$enKey] ?? '');

        return locale() === 'ar' ? $ar : ($en !== '' ? $en : $ar);
    }

    /**
     * @param array<string, string> $errors
     * @return array<string, mixed>
     */
    private static function validation(array $errors): array
    {
        return ['ok' => false, 'reason' => 'validation', 'errors' => $errors];
    }

    /**
     * @return array{ok: false, reason: string}
     */
    private static function failure(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
