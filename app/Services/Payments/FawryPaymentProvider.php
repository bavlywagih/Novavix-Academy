<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * Fawry Accept adapter boundary — intentionally NOT implemented.
 *
 * The project has no approved Fawry merchant account, no reviewed API
 * contract and no verified signature specification in this repository.
 * Inventing endpoints or signature rules here would create a false sense of
 * safety and could mis-handle real money.
 *
 * Therefore:
 *   * isConfigured() stays false unless a real merchant code, security key
 *     and base URL are supplied through server-side config.local.php;
 *   * even then, this class does not fabricate requests or verification.
 *     Implementation waits for the official documentation and merchant
 *     onboarding, and for a separate live-payments approval.
 *   * Methods using this provider are never shown to students while it is
 *     unavailable.
 */
final class FawryPaymentProvider implements PaymentProvider
{
    public const NAME = 'fawry';

    public function name(): string
    {
        return self::NAME;
    }

    public function isConfigured(): bool
    {
        // Deliberately false: a merchant code alone is not an implementation.
        return false;
    }

    public function unavailableReason(): string
    {
        return 'fawry_not_configured';
    }

    /** @return array<string, mixed> */
    public function start(array $order, array $payment, string $returnUrl): array
    {
        return ['ok' => false, 'reason' => 'fawry_not_configured'];
    }

    /** @return array<string, mixed> */
    public function verifyCallback(array $headers, string $rawBody): array
    {
        return [
            'ok'              => false,
            'reason'          => 'fawry_not_configured',
            'signature_valid' => false,
            'payload'         => null,
        ];
    }
}
