<?php

declare(strict_types=1);

namespace CeibaAse\Application\Payments;

use CeibaAse\AseManager;
use CeibaAse\Domain\Gateways\FormPostCheckoutInterface;
use CeibaAse\Domain\ValueObjects\AccountRef;
use CeibaAse\Domain\ValueObjects\EntityId;
use CeibaAse\Infrastructure\Payments\GatewayAdapterRegistry;
use Ramsey\Uuid\Uuid;

/**
 * Form that opens the hosted payment page of a pending payment whose gateway needs a form
 * POST (Authorize.net). Each call asks the provider for a fresh token, so the same bridge
 * page also resumes a payment whose earlier token expired.
 */
final class HostedCheckout
{
    private function __construct() {}

    /**
     * @param string|null $accountRef the account the host serves (an academy): another account's payment is refused
     * @param array{merchant_name?: string} $options
     * @return array{action: string, fields: array<string, string>, origins: list<string>}
     * @throws HostedCheckoutException when the payment cannot be paid through a form.
     */
    public static function form(string $paymentId, ?string $accountRef, string $successUrl, string $cancelUrl, array $options = []): array
    {
        if (!Uuid::isValid($paymentId)) {
            throw new HostedCheckoutException('not_found', 'Unknown payment.');
        }
        $ase = AseManager::getInstance();
        $payment = $ase->paymentRepo->findById(EntityId::fromString($paymentId));
        if ($payment === null || $payment->accountRef() !== AccountRef::normalize($accountRef)) {
            throw new HostedCheckoutException('not_found', 'Unknown payment.');
        }
        if ($payment->status() !== 'pending' || (string) $payment->externalId() === '') {
            throw new HostedCheckoutException('not_pending', "Payment is {$payment->status()}.");
        }
        $gateway = $ase->gatewayRepo->findById($payment->gatewayId());
        if ($gateway === null || !$gateway->isActive() || $gateway->provider() !== $payment->provider()) {
            throw new HostedCheckoutException('gateway_unavailable', 'The payment gateway is not active.');
        }
        $adapter = GatewayAdapterRegistry::make($gateway->provider(), $gateway->credentials());
        if (!$adapter instanceof FormPostCheckoutInterface) {
            throw new HostedCheckoutException('gateway_unavailable', "Gateway '{$gateway->provider()}' does not use a checkout form.");
        }

        return $adapter->checkoutForm($payment, (string) $payment->externalId(), $successUrl, $cancelUrl, $options)
            + ['origins' => array_values($adapter->formOrigins())];
    }
}
