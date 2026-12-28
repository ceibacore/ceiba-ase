<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments;

use CeibaAse\Domain\Entities\Order;
use CeibaAse\Domain\Gateways\CredentialProbeInterface;
use CeibaAse\Domain\Gateways\PaymentGatewayInterface;

/**
 * Bank transfers and other offline payments.
 *
 * The checkout only creates the pending order and sends the payer to the host's page
 * (the success URL), where the transfer is registered. Nothing is ever confirmed by the
 * adapter itself: a person reviews the transfer and calls AseManager::confirmManualOrder()
 * or AseManager::renewManualSubscription(). Webhooks are always rejected.
 */
final class ManualAdapter implements PaymentGatewayInterface, \CeibaAse\Domain\Gateways\OneTimeOnlyInterface, CredentialProbeInterface
{
    public const PROVIDER = 'manual';

    public function createCheckoutSession(Order $order, string $successUrl, string $cancelUrl): array
    {
        return [
            'checkout_url' => $successUrl,
            'external_id'  => 'manual_' . $order->id()->uuid(),
        ];
    }

    public function validateWebhook(array $payload, array $headers): bool
    {
        return false;
    }

    public function parseWebhookEvent(array $payload): array
    {
        throw new \RuntimeException('Manual payments have no webhooks.');
    }

    /** Money goes back by the same offline channel; the platform only records it. */
    public function refund(string $externalTransactionId, float $amount, string $reason): array
    {
        return ['status' => 'manual', 'external_refund_id' => 'manual_refund_' . bin2hex(random_bytes(4))];
    }

    public function verifyTransaction(string $externalId): array
    {
        return ['action' => 'PENDING', 'external_id' => $externalId];
    }

    public function cancelSubscription(string $externalId, bool $atPeriodEnd = true): array
    {
        return ['status' => 'success'];
    }

    public function pauseSubscription(string $externalId): array
    {
        return ['status' => 'success'];
    }

    public function probeCredentials(): array
    {
        return ['ok' => true, 'livemode' => true, 'message' => 'Transferencia manual: no usa credenciales.'];
    }
}
