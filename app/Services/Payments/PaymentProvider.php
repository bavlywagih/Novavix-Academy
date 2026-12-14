<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * Boundary between the academy and a payment provider.
 *
 * An adapter may only report itself as configured when it has a real,
 * reviewed contract and its credentials are present in server-side
 * configuration. It must never fabricate an endpoint, a signature algorithm
 * or a successful callback.
 */
interface PaymentProvider
{
    /** Stable adapter key stored in nv_payment_methods.provider. */
    public function name(): string;

    /** Whether this adapter can be offered to students right now. */
    public function isConfigured(): bool;

    /** Reason shown to administrators when the adapter is not configured. */
    public function unavailableReason(): string;

    /**
     * Begin a provider payment. The order and payment rows already exist with
     * frozen amounts. Return ['ok' => true, 'provider_reference' => string,
     * 'redirect_url' => ?string] or ['ok' => false, 'reason' => string].
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $payment
     * @return array<string, mixed>
     */
    public function start(array $order, array $payment, string $returnUrl): array;

    /**
     * Verify and decode one callback. Never trust the body before the
     * signature check. Return:
     *   ok, reason, signature_valid, event_id, order_number,
     *   provider_transaction_id, amount, currency, status, payload
     *
     * @param array<string, string> $headers Lower-cased header names.
     * @return array<string, mixed>
     */
    public function verifyCallback(array $headers, string $rawBody): array;
}
