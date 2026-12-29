<?php

namespace CeibaAse\Infrastructure\Payments;

use CeibaAse\Domain\Gateways\PaymentGatewayInterface;
use CeibaAse\Domain\Entities\Order;

/**
 * Stripe payment gateway adapter.
 *
 * Implements checkout sessions, webhook validation (with HMAC-SHA256 signature verification),
 * event parsing, and refunds.
 *
 * SECURITY: Webhook signature verification is CRITICAL. All webhook events must be validated
 * against the Stripe webhook secret before processing.
 */
final class StripeAdapter implements PaymentGatewayInterface, \CeibaAse\Domain\Gateways\ResumesSubscriptionsInterface, \CeibaAse\Domain\Gateways\OneTimePaymentGatewayInterface, \CeibaAse\Domain\Gateways\CredentialProbeInterface
{
    public function __construct(
        private readonly string $publishableKey,
        private readonly string $secretKey,
        private readonly string $webhookSecret,
        private readonly bool   $testMode = false
    ) {}

    public function createCheckoutSession(Order $order, string $successUrl, string $cancelUrl): array
    {
        return (new Stripe\StripeCheckout($this->secretKey))->plan($order, $successUrl, $cancelUrl);
    }

    public function createPaymentSession(\CeibaAse\Domain\Gateways\Chargeable $payment, string $successUrl, string $cancelUrl): array
    {
        return (new Stripe\StripeCheckout($this->secretKey))->payment($payment, $successUrl, $cancelUrl);
    }

    /** CRITICAL SECURITY: prevents webhook spoofing. The raw body comes in the X-RAW-BODY header. */
    public function validateWebhook(array $payload, array $headers): bool
    {
        return Stripe\StripeEvents::isAuthentic($headers, $this->webhookSecret);
    }

    public function parseWebhookEvent(array $payload): array
    {
        return Stripe\StripeEvents::normalize($payload);
    }

    /**
     * Issue a refund for a Stripe charge.
     *
     * @param string $externalTransactionId Stripe charge ID
     * @param float  $amount                Amount to refund (in the original currency)
     * @param string $reason                Reason for refund
     *
     * @return array ['status' => 'success'|'failed', 'external_refund_id' => string, 'error' => string|null]
     */
    public function refund(string $externalTransactionId, float $amount, string $reason): array
    {
        try {
            \Stripe\Stripe::setApiKey($this->secretKey);
            // Minor units depend on the charge currency; payment intents and charges are both accepted.
            $isIntent = str_starts_with($externalTransactionId, 'pi_');
            $source = $isIntent
                ? \Stripe\PaymentIntent::retrieve($externalTransactionId)
                : \Stripe\Charge::retrieve($externalTransactionId);
            $refund = \Stripe\Refund::create([
                ($isIntent ? 'payment_intent' : 'charge') => $externalTransactionId,
                'amount' => \CeibaAse\Domain\ValueObjects\MinorUnits::toMinor($amount, (string) $source->currency),
                'reason' => $reason === 'fraudulent' ? 'fraudulent' : 'requested_by_customer',
                'metadata' => ['refund_reason' => $reason]
            ]);

            return [
                'status' => 'success',
                'external_refund_id' => $refund->id
            ];
        } catch (\Exception $e) {
            return [
                'status' => 'failed',
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Fetch the current status of a Stripe checkout session.
     */
    public function verifyTransaction(string $externalId): array
    {
        \Stripe\Stripe::setApiKey($this->secretKey);
        
        try {
            $session = \Stripe\Checkout\Session::retrieve($externalId);
            
            if (in_array($session->payment_status, ['paid', 'no_payment_required'], true)) {
                return [
                    'action' => 'INITIAL_PAYMENT',
                    'external_id' => $session->id,
                    'external_subscription_id' => $session->subscription ?? $session->id,
                    'external_transaction_id' => $session->payment_intent ?? $session->id,
                    'amount' => \CeibaAse\Domain\ValueObjects\MinorUnits::fromMinor($session->amount_total ?? 0, (string) $session->currency),
                    'currency' => strtoupper($session->currency),
                    'external_client_id' => $session->client_reference_id,
                    'internal_order_id' => $session->metadata->order_id ?? null,
                    'raw_payload' => $session->toArray()
                ];
            }
            
            return [
                'action' => 'IGNORED', 
                'status' => $session->payment_status
            ];
        } catch (\Exception $e) {
             return [
                 'action' => 'FAILED', 
                 'error' => $e->getMessage()
             ];
        }
    }

    public function cancelSubscription(string $externalId, bool $atPeriodEnd = true): array
    {
        return (new Stripe\StripeSubscriptions($this->secretKey))->cancel($externalId, $atPeriodEnd);
    }

    public function resumeSubscription(string $externalId): array
    {
        return (new Stripe\StripeSubscriptions($this->secretKey))->resume($externalId);
    }

    public function pauseSubscription(string $externalId): array
    {
        return (new Stripe\StripeSubscriptions($this->secretKey))->pause($externalId);
    }

    /**
     * Returns the Stripe customer for this email, creating it when none exists.
     *
     * Uses the exact-match `email` list filter instead of the Search query language,
     * so a crafted email (quotes, OR clauses) can never match another customer.
     */
    public static function findOrCreateCustomer(string $email, string $name, string $userId): string
    {
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('A valid customer email is required');
        }
        $existing = \Stripe\Customer::all(['email' => $email, 'limit' => 1]);
        if (!empty($existing->data)) {
            return $existing->data[0]->id;
        }
        return \Stripe\Customer::create([
            'email'    => $email,
            'name'     => $name,
            'metadata' => ['user_id' => $userId],
        ])->id;
    }

    /** GET /v1/balance with the secret key. */
    public function probeCredentials(): array
    {
        try {
            $balance = \Stripe\Balance::retrieve(['api_key' => $this->secretKey]);
            return ['ok' => true, 'livemode' => (bool) ($balance->livemode ?? false), 'message' => 'Stripe: credenciales válidas.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'livemode' => null, 'message' => 'Stripe: ' . $e->getMessage()];
        }
    }
}
