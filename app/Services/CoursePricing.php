<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * One source of truth for course money.
 *
 * A time-limited discount is only effective inside its window. Outside the
 * window the original price applies and the discount is not advertised. A
 * paid course without a price is never treated as free and can never be
 * ordered; the admin form still allows saving it as a draft while it is being
 * prepared.
 */
final class CoursePricing
{
    public const DATE_FORMAT = 'Y-m-d';

    /**
     * Discount windows arrived with migration 012. The runtime database may
     * still be at the previous migration, so every query must be able to fall
     * back to the base/discount price without those two columns.
     */
    public static function supportsDiscountDates(): bool
    {
        return Schema::hasColumn('nv_courses', 'discount_starts_at')
            && Schema::hasColumn('nv_courses', 'discount_ends_at');
    }

    /**
     * Commerce availability flags arrived with migration 018. Until the
     * runtime database is migrated they do not exist, and the historical
     * behaviour (course is sellable and open for enrollment) must be kept.
     */
    public static function supportsAvailabilityFlags(): bool
    {
        return Schema::hasColumn('nv_courses', 'price_visible')
            && Schema::hasColumn('nv_courses', 'sales_enabled')
            && Schema::hasColumn('nv_courses', 'enrollment_open');
    }

    /**
     * SELECT list for the optional availability columns.
     */
    public static function availabilitySelect(string $alias = 'c'): string
    {
        return self::supportsAvailabilityFlags()
            ? $alias . '.price_visible, ' . $alias . '.sales_enabled, ' . $alias . '.enrollment_open'
            : '1 AS price_visible, 1 AS sales_enabled, 1 AS enrollment_open';
    }

    /**
     * SELECT list for the optional discount window columns.
     */
    public static function dateSelect(string $alias = 'c'): string
    {
        return self::supportsDiscountDates()
            ? $alias . '.discount_starts_at, ' . $alias . '.discount_ends_at'
            : 'NULL AS discount_starts_at, NULL AS discount_ends_at';
    }

    /** @param array<string, mixed> $course */
    public static function priceVisible(array $course): bool
    {
        return (int) ($course['price_visible'] ?? 1) === 1;
    }

    /** @param array<string, mixed> $course */
    public static function salesEnabled(array $course): bool
    {
        return (int) ($course['sales_enabled'] ?? 1) === 1;
    }

    /** @param array<string, mixed> $course */
    public static function enrollmentOpen(array $course): bool
    {
        return (int) ($course['enrollment_open'] ?? 1) === 1;
    }

    /**
     * Why a visitor cannot start a new enrollment for this course, or null
     * when enrollment is open. "free_course" is not a reason here: the caller
     * decides whether it is purchasing or joining.
     *
     * @param array<string, mixed> $course
     */
    public static function checkoutBlockReason(array $course, bool $paid): ?string
    {
        if (!self::salesEnabled($course)) {
            return 'sales_paused';
        }

        if (!self::enrollmentOpen($course)) {
            return 'enrollment_closed';
        }

        if ($paid) {
            $effective = self::effective($course);

            if ($effective['amount'] === null || (float) $effective['amount'] <= 0) {
                return 'price_missing';
            }
        }

        return null;
    }

    /**
     * Write the current time window only when the schema carries it.
     *
     * @return array{0: string, 1: array<int, \PDO::PARAM_STR|int|float|null>}
     */
    public static function writableDates(?string $starts, ?string $ends): array
    {
        if (!self::supportsDiscountDates()) {
            return ['', []];
        }

        return [', discount_starts_at, discount_ends_at', [$starts, $ends]];
    }

    /**
     * @param array<string, mixed> $course
     * @return array{
     *     is_free: bool,
     *     price: ?string,
     *     discount: ?string,
     *     amount: ?string,
     *     discount_active: bool,
     *     starts_at: ?string,
     *     ends_at: ?string
     * }
     */
    public static function effective(array $course, ?int $now = null): array
    {
        $isFree   = (int) ($course['is_free'] ?? 0) === 1;
        $price    = self::nullablePrice($course['price'] ?? null);
        $discount = self::nullablePrice($course['discount_price'] ?? null);
        $starts   = self::nullableDate($course['discount_starts_at'] ?? null);
        $ends     = self::nullableDate($course['discount_ends_at'] ?? null);
        $now      = $now ?? time();

        if ($isFree) {
            return [
                'is_free'         => true,
                'price'           => null,
                'discount'        => null,
                'amount'          => null,
                'discount_active' => false,
                'starts_at'       => null,
                'ends_at'         => null,
            ];
        }

        $active = $discount !== null
            && $price !== null
            && (float) $discount < (float) $price
            && ($starts === null || strtotime($starts) <= $now)
            && ($ends === null || strtotime($ends . ' 23:59:59') >= $now);

        return [
            'is_free'         => false,
            'price'           => $price,
            'discount'        => $discount,
            'amount'          => $active ? $discount : $price,
            'discount_active' => $active,
            'starts_at'       => $starts,
            'ends_at'         => $ends,
        ];
    }

    /**
     * Whether the effective discount is running right now.
     *
     * @param array<string, mixed> $course
     */
    public static function discountActive(array $course): bool
    {
        return self::effective($course)['discount_active'];
    }

    /**
     * Canonical two-decimal value, null for empty, false for invalid.
     *
     * @param mixed $value
     * @return string|null|false
     */
    public static function normalize($value)
    {
        if ($value === null) {
            return null;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $value) !== 1) {
            return false;
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * Validate a date input (Y-m-d). Returns null for empty, false for invalid.
     *
     * @param mixed $value
     * @return string|null|false
     */
    public static function normalizeDate($value)
    {
        if ($value === null) {
            return null;
        }

        if (!is_scalar($value)) {
            return false;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        // Accept the dd/mm/yyyy form used across the Arabic UI and store the
        // canonical Y-m-d value.
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $parts) === 1) {
            $day   = (int) $parts[1];
            $month = (int) $parts[2];
            $year  = (int) $parts[3];

            if ($year < 1900 || $year > 2999 || !checkdate($month, $day, $year)) {
                return false;
            }

            return sprintf('%04d-%02d-%02d', $year, $month, $day);
        }

        $date = \DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $value);

        if ($date === false || $date->format(self::DATE_FORMAT) !== $value) {
            return false;
        }

        return $value;
    }

    public static function format(?string $amount, bool $withSymbol = true): string
    {
        if ($amount === null || trim($amount) === '') {
            return '';
        }

        $formatted = number_format((float) $amount, 2, '.', ',');
        $symbol    = $withSymbol ? trim((string) config('currency.symbol', '')) : '';

        return $symbol === '' ? $formatted : $formatted . ' ' . $symbol;
    }

    public static function currency(): string
    {
        $code = strtoupper(trim((string) config('currency.code', 'EGP')));

        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : 'EGP';
    }

    /**
     * Render a stored Y-m-d date as dd/mm/yyyy for the UI, matching the
     * project-wide date convention.
     */
    public static function displayDate(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '';
        }

        $time = strtotime($value);

        return $time === false ? '' : date('d/m/Y', $time);
    }

    /**
     * The price a student pays today, or null when the course is not sellable.
     *
     * @return array{ok: bool, amount?: string, currency?: string, reason?: string}
     */
    public static function checkoutPrice(int $courseId): array
    {
        if ($courseId <= 0) {
            return ['ok' => false, 'reason' => 'not_found'];
        }

        $course = Database::fetch(
            'SELECT id, status, is_free, price, discount_price, '
            . self::dateSelect('nv_courses') . ', '
            . self::availabilitySelect('nv_courses') . '
             FROM nv_courses WHERE id = ? LIMIT 1',
            [$courseId]
        );

        if ($course === null) {
            return ['ok' => false, 'reason' => 'not_found'];
        }

        if ((string) $course['status'] !== AdminCourses::STATUS_PUBLISHED) {
            return ['ok' => false, 'reason' => 'not_available'];
        }

        if ((int) $course['is_free'] === 1) {
            return ['ok' => false, 'reason' => 'free_course'];
        }

        $blocked = self::checkoutBlockReason($course, true);

        if ($blocked !== null) {
            return ['ok' => false, 'reason' => $blocked];
        }

        $effective = self::effective($course);
        $amount    = $effective['amount'];

        if ($amount === null || (float) $amount <= 0) {
            return ['ok' => false, 'reason' => 'price_missing'];
        }

        return [
            'ok'       => true,
            'amount'   => $amount,
            'currency' => self::currency(),
        ];
    }

    /**
     * @param mixed $value
     */
    private static function nullablePrice($value): ?string
    {
        $normalized = self::normalize($value);

        return is_string($normalized) ? $normalized : null;
    }

    /**
     * @param mixed $value
     */
    private static function nullableDate($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = substr((string) $value, 0, 10);
        $date  = self::normalizeDate($value);

        return is_string($date) ? $date : null;
    }
}
