<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Core\Config;
use App\Services\CoursePricing;

/**
 * Clearly labelled test-only provider.
 *
 * It exists so the callback, idempotency and activation code paths can be
 * exercised end to end without pretending any real money moved. It is
 * unavailable unless NV_PAYMENTS_MOCK=1 and the application is not in
 * production. A callback is accepted only when its HMAC matches the
 * server-side key derived from the application key.
 */
final class MockPaymentProvider implements PaymentProvider
{
    public const HEADER = 'x-novavix-signature';
    public const NAME   = 'mock';

    public function name(): string
    {
        return self::NAME;
    }

    public function isConfigured(): bool
    {
        return (bool) Config::get('payments.mock.enabled', false)
            && (string) Config::get('app.env', 'production') !== 'production';
    }

    public function unavailableReason(): string
    {
        return 'mock_disabled';
    }

    /** @return array<string, mixed> */
    public function start(array $order, array $payment, string $returnUrl): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'reason' => 'not_configured'];
        }

        return [
            'ok'                 => true,
            'provider_reference' => 'MOCK-' . (string) ($order['order_number'] ?? ''),
            'redirect_url'       => null,
            'notice'             => 'mock_provider_no_redirect',
        ];
    }

    /** @return array<string, mixed> */
    public function verifyCallback(array $headers, string $rawBody): array
    {
        $invalid = static fn (string $reason, bool $signature = false): array => [
            'ok'              => false,
            'reason'          => $reason,
            'signature_valid' => $signature,
            'payload'         => null,
        ];

        if (!$this->isConfigured()) {
            return $invalid('not_configured');
        }

        if ($rawBody === '' || strlen($rawBody) > 65536) {
            return $invalid('invalid_body');
        }

        $signature = (string) ($headers[self::HEADER] ?? '');

        if ($signature === '' || preg_match('/^[a-f0-9]{64}$/i', $signature) !== 1) {
            return $invalid('missing_signature');
        }

        $expected = hash_hmac('sha256', $rawBody, self::secret());

        if (!hash_equals($expected, strtolower($signature))) {
            return $invalid('invalid_signature');
        }

        $payload = json_decode($rawBody, true);

        if (!is_array($payload)) {
            return $invalid('invalid_body', true);
        }

        foreach (['event_id', 'order_number', 'transaction_id'] as $field) {
            if (!isset($payload[$field]) || !is_scalar($payload[$field])
                || trim((string) $payload[$field]) === ''
                || mb_strlen((string) $payload[$field]) > 191
            ) {
                return $invalid('invalid_payload', true);
            }
        }

        $status = strtolower(trim((string) ($payload['status'] ?? '')));

        if (!in_array($status, ['paid', 'failed', 'pending'], true)) {
            return $invalid('invalid_status', true);
        }

        $amount =trim((string) ($payload['amount'] ?? ''));
        $currency = strtoupper(trim((string) ($payload['currency'] ?? CoursePricing::currency())));

        if (preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $amount) !== 1
            || preg_match('/^[A-Z]{3}$/', $currency) !== 1
        ) {
            return $invalid('invalid_amount', true);
        }

        return [
            'ok'                     => true,
            'reason'                 => '',
            'signature_valid'        => true,
            'event_id'               => (string) $payload['event_id'],
            'order_number'           => (string) $payload['order_number'],
            'provider_transaction_id' => (string) $payload['transaction_id'],
            'amount'                 => number_format((float) $amount, 2, '.', ''),
            'currency'               => $currency,
            'status'                 => $status,
            'payload'                => $payload,
        ];
    }

    /** The signature key is derived server-side; it is never exposed. */
    public static function secret(): string
    {
        return hash(
            'sha256',
            'novavix-mock-provider|' . (string) Config::get('app.key', '')
        );
    }
}
