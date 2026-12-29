<?php

namespace CeibaAse\WebhookManagement\Infrastructure\Adapters;

use CeibaAse\Shared\Infrastructure\AppTag;
use CeibaAse\WebhookManagement\Domain\WebhookEvent;
use CeibaAse\WebhookManagement\Domain\WebhookSignatureException;
use CeibaAse\Domain\ValueObjects\MinorUnits;

final class StripeWebhookAdapter implements WebhookAdapterInterface
{
    public function parse(string $payload, array $headers, array $config): WebhookEvent
    {
        if (empty($config['webhook_secret'])) {
            throw new \Exception("Missing Stripe webhook_secret in configuration");
        }

        // Hosts pass headers either as strings or as arrays of values (Symfony/Laravel).
        $sigHeader = null;
        foreach (['stripe-signature', 'Stripe-Signature', 'STRIPE_SIGNATURE'] as $name) {
            $value = $headers[$name] ?? null;
            if (is_array($value)) {
                $value = $value[0] ?? null;
            }
            if (is_string($value) && $value !== '') {
                $sigHeader = $value;
                break;
            }
        }
        
        if (!$sigHeader) {
            throw new WebhookSignatureException("Missing stripe-signature header");
        }
        
        try {
            $stripeEvent = \Stripe\Webhook::constructEvent($payload, $sigHeader, $config['webhook_secret']);
        } catch (\UnexpectedValueException $e) {
            throw new \Exception("Invalid payload");
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            throw new WebhookSignatureException("Invalid signature");
        }
        
        $event = $stripeEvent->toArray();

        $type = $event['type'] ?? '';
        $data = $event['data']['object'] ?? [];

        $action = $this->mapTypeToAction($type, $data);
        $normalizedData = $this->normalizeData($action, $data, $event['data']['previous_attributes'] ?? []);

        return new WebhookEvent(
            action: $action,
            data: $normalizedData,
            externalId: $event['id'] ?? 'evt_unknown',
            provider: 'stripe',
            rawPayload: $event
        );
    }

    private function mapTypeToAction(string $type, array $data): string
    {
        return match ($type) {
            // A completed session may still be unpaid (asynchronous methods such as bank
            // debits): only paid or no-payment-required (trial) sessions activate now.
            'checkout.session.completed' => in_array($data['payment_status'] ?? '', ['paid', 'no_payment_required'], true)
                ? 'INITIAL_PAYMENT' : 'UNKNOWN',
            'checkout.session.async_payment_succeeded' => 'INITIAL_PAYMENT',
            'checkout.session.async_payment_failed' => 'PAYMENT_FAILED',
            // The first invoice of a subscription is the checkout that activates it, not a renewal.
            'invoice.payment_succeeded'  => ($data['billing_reason'] ?? '') === 'subscription_create' ? 'UNKNOWN' : 'RENEWAL_PAYMENT',
            'invoice.payment_failed'     => 'PAYMENT_FAILED',
            'customer.subscription.deleted' => 'SUBSCRIPTION_CANCELED',
            'customer.subscription.updated' => 'SUBSCRIPTION_UPDATED',
            'charge.refunded'            => 'REFUND_PROCESSED',
            'charge.dispute.created'     => 'DISPUTE_OPENED',
            'charge.dispute.closed'      => 'DISPUTE_CLOSED',
            default => 'UNKNOWN'
        };
    }

    private function normalizeData(string $action, array $data, array $previous = []): array
    {
        // Extract common fields needed by ProcessWebhookUseCase
        $normalized = [
            'external_subscription_id' => $data['subscription']
                ?? $data['parent']['subscription_details']['subscription'] // invoices, API 2025-03-31 and later
                ?? ($data['id'] ?? null),
            'external_transaction_id'  => $data['id'] ?? null,
            // Checkout sessions report amount_total, invoices amount_paid, charges amount;
            // all in the currency's minor unit.
            'amount'                   => MinorUnits::fromMinor($data['amount_total'] ?? $data['amount_paid'] ?? $data['amount'] ?? 0, (string) ($data['currency'] ?? 'usd')),
            'currency'                 => strtoupper((string) ($data['currency'] ?? 'usd')),
            'app_tag'                  => self::appTag($data),
            'raw_payload'              => $data
        ];

        // Specific mappings for INITIAL_PAYMENT (from checkout session metadata)
        if ($action === 'INITIAL_PAYMENT') {
            // Async payment events carry the session too, so metadata is still available.
            $normalized['internal_order_id'] = $data['metadata']['order_id'] ?? null;
            $normalized['external_client_id'] = $data['client_reference_id'] ?? null;
            // Refunds are issued against the payment intent, not the checkout session.
            $normalized['refund_reference'] = $data['payment_intent'] ?? null;
        }

        // charge.refunded: the charge carries the payment intent metadata (order_id).
        if ($action === 'REFUND_PROCESSED') {
            $normalized['internal_order_id'] = $data['metadata']['order_id'] ?? null;
            $normalized['refund_reference'] = $data['payment_intent'] ?? null;
            $normalized['full_refund'] = (bool) ($data['refunded'] ?? false);
            $normalized['refunded_total'] = MinorUnits::fromMinor($data['amount_refunded'] ?? 0, (string) ($data['currency'] ?? 'usd'));
        }

        // Disputes: the object is the dispute; the payment is found by its payment intent.
        if ($action === 'DISPUTE_OPENED' || $action === 'DISPUTE_CLOSED') {
            $normalized['external_subscription_id'] = null;
            $normalized['refund_reference'] = $data['payment_intent'] ?? null;
            $normalized['dispute_id'] = (string) ($data['id'] ?? '');
            $normalized['reason'] = (string) ($data['reason'] ?? '');
            // won | lost; warning_closed (inquiry closed without a chargeback) is not an outcome.
            $normalized['outcome'] = in_array($data['status'] ?? '', ['won', 'lost'], true) ? $data['status'] : null;
        }

        // The period that was paid is the one of the invoice's lines; the invoice's own is the period before it.
        if ($action === 'RENEWAL_PAYMENT') {
            $periods = array_filter(array_column($data['lines']['data'] ?? [], 'period'), fn ($p) => ($p['end'] ?? 0) > ($p['start'] ?? 0));
            if ($periods !== []) {
                usort($periods, fn ($a, $b) => $b['end'] <=> $a['end']);
                $normalized['period_start'] = '@' . $periods[0]['start'];
                $normalized['period_end'] = '@' . $periods[0]['end'];
            }
        }

        // Specific mappings for SUBSCRIPTION_UPDATED
        if ($action === 'SUBSCRIPTION_UPDATED') {
            $normalized['new_status'] = $data['status'] ?? null;
            $normalized['current_period_start'] = $data['current_period_start'] ?? $data['items']['data'][0]['current_period_start'] ?? null;
            $normalized['current_period_end'] = $data['current_period_end'] ?? $data['items']['data'][0]['current_period_end'] ?? null;
            // Cancellation scheduled (true) or undone (false) at Stripe; null when this event says nothing about it.
            // Undone only when the event itself changed it: a late notice must not undo a newer cancellation.
            $scheduled = ($data['cancel_at_period_end'] ?? false) === true || !empty($data['cancel_at']);
            $changed = array_key_exists('cancel_at_period_end', $previous) || array_key_exists('cancel_at', $previous);
            $normalized['cancel_scheduled'] = $scheduled ? true : ($changed ? false : null);
        }

        return $normalized;
    }

    /** The application that made the sale: its tag comes back in a different place in each object and API version. */
    private static function appTag(array $data): ?string
    {
        $places = [$data['metadata'] ?? null, $data['subscription_details']['metadata'] ?? null,
            $data['parent']['subscription_details']['metadata'] ?? null, ...array_column($data['lines']['data'] ?? [], 'metadata')];
        foreach ($places as $metadata) {
            if (is_array($metadata) && is_string($metadata[AppTag::KEY] ?? null)) {
                return $metadata[AppTag::KEY];
            }
        }

        return null;
    }
}
