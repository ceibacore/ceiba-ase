<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments;

use CeibaAse\Domain\Entities\Order;
use CeibaAse\Domain\Gateways\Chargeable;
use CeibaAse\Domain\Gateways\CredentialProbeInterface;
use CeibaAse\Domain\Gateways\FormPostCheckoutInterface;
use CeibaAse\Domain\Gateways\OneTimePaymentGatewayInterface;
use CeibaAse\Domain\Gateways\PaymentGatewayInterface;
use CeibaAse\Domain\Gateways\WebhookRegistrationInterface;
use CeibaAse\Infrastructure\Http\CheckoutUrls;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetAccount;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetClient;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetEvents;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetHostedForm;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetLookup;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetRefunds;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetSignature;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetWebhooksApi;

/**
 * Authorize.net (United States, Canada), Accept Hosted by redirection (PCI SAQ A).
 *
 * The session needs no API call: it returns the host's bridge page (CheckoutUrls), which asks
 * for a fresh 15-minute token (checkoutForm) and POSTs it to the hosted page. One-time card
 * payments only; one currency per account. Webhooks: X-ANET-Signature with the Signature Key.
 */
final class AuthorizeNetAdapter implements PaymentGatewayInterface, \CeibaAse\Domain\Gateways\OneTimeOnlyInterface, OneTimePaymentGatewayInterface, CredentialProbeInterface,
    FormPostCheckoutInterface, WebhookRegistrationInterface
{
    public const PROVIDER = 'authorizenet';

    private readonly AuthorizeNetClient $api;

    public function __construct(
        string $loginId,
        string $transactionKey,
        private readonly string $signatureKey,
        bool $sandbox,
        private readonly string $currency = '',
    ) {
        $this->api = new AuthorizeNetClient($loginId, $transactionKey, $sandbox);
    }

    public function createCheckoutSession(Order $order, string $successUrl, string $cancelUrl): array
    {
        throw new \RuntimeException('Authorize.net only charges one-time payments in ceiba-ase.');
    }

    public function createPaymentSession(Chargeable $payment, string $successUrl, string $cancelUrl): array
    {
        $this->assertCurrency($payment);

        return [
            'checkout_url' => CheckoutUrls::for(self::PROVIDER, $payment->id()->uuid(), $payment->accountRef(), $successUrl, $cancelUrl),
            'external_id' => AuthorizeNetHostedForm::newInvoiceNumber(),
        ];
    }

    public function checkoutForm(Chargeable $payment, string $reference, string $successUrl, string $cancelUrl, array $options = []): array
    {
        $this->assertCurrency($payment);

        return AuthorizeNetHostedForm::create($this->api, $payment, $reference, $successUrl, $cancelUrl, $options);
    }

    public function formOrigins(): array
    {
        return ['https://' . parse_url($this->api->formUrl(), PHP_URL_HOST)];
    }

    /** Needs the exact raw body in $headers['X-RAW-BODY']. */
    public function validateWebhook(array $payload, array $headers): bool
    {
        try {
            AuthorizeNetSignature::verify((string) ($headers['X-RAW-BODY'] ?? ''), $headers, $this->signatureKey);
            return true;
        } catch (\InvalidArgumentException $e) {
            error_log($e->getMessage());
            return false;
        }
    }

    public function parseWebhookEvent(array $payload): array
    {
        $normalized = AuthorizeNetEvents::normalize($payload, $this->api, $this->accountCurrency());

        return ['action' => $normalized['action'] === 'UNKNOWN' ? 'IGNORED' : $normalized['action']]
            + $normalized['data'] + ['external_id' => $normalized['external_id']];
    }

    public function refund(string $externalTransactionId, float $amount, string $reason): array
    {
        return AuthorizeNetRefunds::refund($this->api, $externalTransactionId, $amount, $this->accountCurrency());
    }

    /** $externalId is the invoice number given by createPaymentSession(). */
    public function verifyTransaction(string $externalId): array
    {
        try {
            $transaction = AuthorizeNetLookup::find($this->api, $externalId);
        } catch (\Throwable $e) {
            return ['action' => 'FAILED', 'error' => $e->getMessage()];
        }
        if ($transaction === null || !AuthorizeNetEvents::isCaptured($transaction)) {
            return ['action' => 'IGNORED', 'status' => (string) ($transaction['transactionStatus'] ?? 'not_found')];
        }

        return ['action' => 'INITIAL_PAYMENT', 'external_id' => $externalId]
            + AuthorizeNetEvents::paymentData($transaction, $this->accountCurrency(), $transaction);
    }

    public function cancelSubscription(string $externalId, bool $atPeriodEnd = true): array
    {
        return ['status' => 'failed', 'error' => 'Authorize.net payments are one-time; ceiba-ase does not support Authorize.net subscriptions.'];
    }

    public function pauseSubscription(string $externalId): array
    {
        return ['status' => 'failed', 'error' => 'Authorize.net payments are one-time; ceiba-ase does not support pausing them.'];
    }

    public function registerWebhook(string $url, array $events): array
    {
        return AuthorizeNetWebhooksApi::register($this->api, $url, $events);
    }

    /** authenticateTestRequest, then the account currency (getMerchantDetails). */
    public function probeCredentials(): array
    {
        return AuthorizeNetAccount::probe($this->api, $this->signatureKey);
    }

    private function accountCurrency(): string
    {
        return AuthorizeNetAccount::currency($this->api, $this->currency);
    }

    private function assertCurrency(Chargeable $payment): void
    {
        $currency = strtoupper($payment->amount()->currency()->toString());
        $account = $this->accountCurrency();
        if ($currency !== $account) {
            throw new \RuntimeException("Authorize.net: this account charges {$account}, not {$currency}.");
        }
    }
}
