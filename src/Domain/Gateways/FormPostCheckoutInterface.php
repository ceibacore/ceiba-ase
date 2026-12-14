<?php

declare(strict_types=1);

namespace CeibaAse\Domain\Gateways;

/**
 * Gateways whose hosted page is opened with a form POST instead of a GET redirect
 * (Authorize.net Accept Hosted). The host renders a self-submitting form.
 */
interface FormPostCheckoutInterface
{
    /**
     * Fresh form for a pending payment: each call asks the provider for a new token.
     * $reference is the payment's external id, returned by createPaymentSession().
     *
     * @param array{merchant_name?: string} $options
     * @return array{action: string, fields: array<string, string>}
     */
    public function checkoutForm(Chargeable $payment, string $reference, string $successUrl, string $cancelUrl, array $options = []): array;

    /** Origins the form posts to (for the host's Content-Security-Policy form-action). */
    public function formOrigins(): array;
}
