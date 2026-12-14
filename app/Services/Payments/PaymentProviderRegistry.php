<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * The only place that decides whether a provider may be offered.
 *
 * Manual proof payments are always available. Online adapters must report
 * themselves configured; card and wallet still have no adapter at all, so
 * they are listed for administrators but can never appear at checkout.
 */
final class PaymentProviderRegistry
{
    public const MANUAL = 'manual';
    public const MOCK   = 'mock';
    public const FAWRY  = 'fawry';
    public const CARD   = 'card';
    public const WALLET = 'wallet';

    /** @var array<int, string> */
    private const ALL = [
        self::MANUAL,
        self::FAWRY,
        self::CARD,
        self::WALLET,
        self::MOCK,
    ];

    /** @return array<int, string> */
    public static function names(): array
    {
        return self::ALL;
    }

    public static function adapter(string $provider): ?PaymentProvider
    {
        return match ($provider) {
            self::MOCK  => new MockPaymentProvider(),
            self::FAWRY => new FawryPaymentProvider(),
            default     => null,
        };
    }

    public static function isAvailable(string $provider): bool
    {
        $provider = strtolower(trim($provider));

        if ($provider === self::MANUAL) {
            return true;
        }

        $adapter = self::adapter($provider);

        return $adapter !== null && $adapter->isConfigured();
    }

    /**
     * Admin-facing provider choices with availability. The label is a
     * translation key so the view can localise it.
     *
     * @return array<int, array{value: string, label_key: string, available: bool, reason: string}>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::ALL as $provider) {
            $adapter = self::adapter($provider);
            $available = $provider === self::MANUAL
                ? true
                : ($adapter !== null && $adapter->isConfigured());
            $reason = '';

            if (!$available) {
                $reason = $adapter === null
                    ? 'adapter_not_implemented'
                    : $adapter->unavailableReason();
            }

            $options[] = [
                'value'     => $provider,
                'label_key' => 'admin.payment_methods.providers.' . $provider,
                'available' => $available,
                'reason'    => $reason,
            ];
        }

        return $options;
    }

    /** @return array<int, string> */
    public static function callbackNames(): array
    {
        $names = [];

        foreach ([self::MOCK, self::FAWRY] as $provider) {
            $adapter = self::adapter($provider);

            if ($adapter !== null) {
                $names[] = $provider;
            }
        }

        return $names;
    }
}
