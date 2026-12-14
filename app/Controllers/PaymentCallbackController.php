<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Services\OrderService;
use App\Services\Payments\PaymentProviderRegistry;
use Throwable;

/**
 * Provider-to-server callbacks.
 *
 * This endpoint is intentionally outside the authenticated area and has no
 * CSRF token: a payment provider cannot know a student session. Trust comes
 * only from the adapter's signature verification, and every accepted event is
 * idempotent on (provider, event_id). A callback never activates a course by
 * itself; OrderService re-checks the order, the amount and the currency.
 */
final class PaymentCallbackController extends Controller
{
    /**
     * @param array<string, string> $params
     */
    public function handle(array $params): Response
    {
        $provider = strtolower(trim((string) ($params['provider'] ?? '')));

        if (!in_array($provider, PaymentProviderRegistry::callbackNames(), true)) {
            return $this->plain(404, 'unknown_provider');
        }

        $adapter = PaymentProviderRegistry::adapter($provider);

        if ($adapter === null || !$adapter->isConfigured()) {
            return $this->plain(503, 'provider_unavailable');
        }

        $raw = (string) file_get_contents('php://input');

        try {
            $verified = $adapter->verifyCallback($this->headers(), $raw);

            if (($verified['ok'] ?? false) !== true) {
                $this->log($provider, (string) ($verified['reason'] ?? 'invalid'));

                return $this->plain(400, 'invalid_callback');
            }

            $result = OrderService::handleProviderCallback($provider, $verified, $raw);
        } catch (Throwable $exception) {
            Logger::error('payments.callback_failed', [
                'provider' => $provider,
                'message'  => $exception->getMessage(),
            ]);

            return $this->plain(500, 'server_error');
        }

        if (($result['ok'] ?? false) !== true) {
            $this->log($provider, (string) ($result['reason'] ?? 'rejected'));

            return $this->plain(422, (string) ($result['reason'] ?? 'rejected'));
        }

        return $this->plain(200, (string) ($result['status'] ?? 'accepted'));
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }

            if (strncmp($key, 'HTTP_', 5) === 0) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }

        if (!isset($headers['content-type']) && isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }

        return $headers;
    }

    private function log(string $provider, string $reason): void
    {
        Logger::warning('payments.callback_rejected', [
            'provider' => $provider,
            'reason'   => $reason,
            'ip'       => Request::ip(),
        ]);
    }

    private function plain(int $status, string $message): Response
    {
        return new Response($message, $status, [
            'Content-Type'     => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'    => 'no-store',
        ]);
    }
}
