<?php

namespace CeibaAse\Infrastructure\Payments\Stripe;

/** Verifies and normalizes Stripe events for PaymentGatewayInterface. Webhooks go through StripeWebhookAdapter. */
final class StripeEvents
{
    /**
     * Validate Stripe webhook signature using HMAC-SHA256.
     *
     * CRITICAL SECURITY: This prevents webhook spoofing.
     *
     * @param array $headers The HTTP headers (must include 'stripe-signature' or 'Stripe-Signature')
     *
     * @return bool True if signature is valid, false otherwise
     */
    public static function isAuthentic(array $headers, string $webhookSecret): bool
    {
        if (!$webhookSecret) {
            error_log("Stripe: webhook secret not configured");
            return false;
        }

        $sigHeader = $headers['stripe-signature']
                  ?? $headers['Stripe-Signature']
                  ?? $headers['STRIPE-SIGNATURE']
                  ?? '';

        $rawBody = $headers['X-RAW-BODY'] ?? '';

        try {
            // This method validates the signature and the timestamp automatically
            \Stripe\WebhookSignature::verifyHeader(
                $rawBody,
                $sigHeader,
                $webhookSecret,
                300 // 5 minutes tolerance
            );
            return true;
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            error_log("Stripe: signature verification failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Parse a Stripe webhook event into normalized form.
     *
     * @param array $payload The decoded webhook payload
     * @return array Normalized event data
     */
    public static function normalize(array $payload): array
    {
        $type = $payload['type'] ?? 'unknown';
        $data = $payload['data']['object'] ?? [];

        $action = match ($type) {
            // A completed session may still be unpaid (asynchronous methods): only paid
            // or no-payment-required (trial) sessions activate.
            'checkout.session.completed' => in_array($data['payment_status'] ?? '', ['paid', 'no_payment_required'], true)
                ? 'INITIAL_PAYMENT' : 'IGNORED',
            'checkout.session.async_payment_succeeded' => 'INITIAL_PAYMENT',
            'checkout.session.async_payment_failed' => 'PAYMENT_FAILED',
            'invoice.paid' => 'RENEWAL_PAYMENT',
            'invoice.payment_failed' => 'PAYMENT_FAILED',
            'customer.subscription.deleted', 'customer.subscription.canceled' => 'SUBSCRIPTION_CANCELED',
            'customer.subscription.updated' => 'SUBSCRIPTION_UPDATED',
            'charge.refunded' => 'REFUND_PROCESSED',
            default => 'IGNORED'
        };

        // Extract trial end if present
        $trialEnd = null;
        if (isset($data['trial_end'])) {
            $trialEnd = new \DateTimeImmutable('@' . $data['trial_end']);
        }

        // Base fields for all events
        $result = [
            'action' => $action,
            'external_order_id' => $data['id'] ?? null,
            'external_subscription_id' => $data['subscription'] ?? $data['id'] ?? null,
            'external_transaction_id' => $payload['id'] ?? null,
            'internal_order_id' => $data['metadata']['order_id'] ?? $data['client_reference_id'] ?? null,
            'amount' => \CeibaAse\Domain\ValueObjects\MinorUnits::fromMinor($data['amount_total'] ?? $data['amount_paid'] ?? $data['amount'] ?? 0, (string) ($data['currency'] ?? 'USD')),
            'currency' => strtoupper($data['currency'] ?? 'USD'),
            'status' => 'paid',
            'external_client_id' => $data['client_reference_id'] ?? $data['customer'] ?? null,
            'trial_end' => $trialEnd,
            'full_refund' => isset($data['refunded']) && $data['refunded'],
            'raw_payload' => $payload
        ];

        // Additional fields for SUBSCRIPTION_UPDATED
        if ($action === 'SUBSCRIPTION_UPDATED') {
            $result = array_merge($result, [
                'new_status'                  => $data['status'] ?? 'active',
                'current_period_start'        => $data['current_period_start'] ?? null,
                'current_period_end'          => $data['current_period_end'] ?? null,
                'cancel_at_period_end'        => $data['cancel_at_period_end'] ?? false,
                'new_plan_price_external_id'  => $data['items']['data'][0]['price']['id'] ?? null,
            ]);
        }

        return $result;
    }
}
