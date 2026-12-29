<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Support;

use CeibaAse\WebhookManagement\UI\WebhookManager;

/** Delivers signed Stripe notices to this installation, as Stripe does. Needs $this->pdo (WithPaidSubscription). */
trait SignsStripeNotices
{
    private const OTHER_ORDER = '7d9f0e2a-3f7b-4a55-9c53-0f1f6b7a1c22';

    /**
     * The eight notices both webhooks are subscribed to, for a sale this installation does not have.
     *
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function unknownNotices(): array
    {
        $invoice = ['object' => 'invoice', 'subscription' => 'sub_other', 'customer_email' => 'person@other.example',
            'customer_name' => 'Other Person', 'currency' => 'usd', 'amount_paid' => 249000];
        $session = ['object' => 'checkout.session', 'currency' => 'usd', 'amount_total' => 249000, 'subscription' => 'sub_other',
            'customer_details' => ['email' => 'person@other.example', 'name' => 'Other Person'], 'metadata' => ['order_id' => self::OTHER_ORDER]];

        return [
            'initial payment' => ['checkout.session.completed', ['id' => 'cs_1', 'payment_status' => 'paid'] + $session],
            'delayed payment' => ['checkout.session.async_payment_succeeded', ['id' => 'cs_2', 'payment_status' => 'paid'] + $session],
            'delayed payment failed' => ['checkout.session.async_payment_failed', ['id' => 'cs_3', 'payment_status' => 'unpaid'] + $session],
            'renewal' => ['invoice.payment_succeeded', ['id' => 'in_1', 'billing_reason' => 'subscription_cycle'] + $invoice],
            'failed charge' => ['invoice.payment_failed', ['id' => 'in_2', 'billing_reason' => 'subscription_cycle'] + $invoice],
            'updated' => ['customer.subscription.updated', ['id' => 'sub_other', 'object' => 'subscription', 'status' => 'active']],
            'ended' => ['customer.subscription.deleted', ['id' => 'sub_other', 'object' => 'subscription', 'status' => 'canceled']],
            'refund' => ['charge.refunded', ['id' => 'ch_1', 'object' => 'charge', 'amount' => 249000, 'amount_refunded' => 249000, 'currency' => 'usd',
                'refunded' => true, 'payment_intent' => 'pi_1', 'billing_details' => ['email' => 'person@other.example']]],
        ];
    }

    /** The same object with the tag where Stripe returns it. */
    private static function tagged(array $object, string $app): array
    {
        if ($object['object'] === 'invoice') {
            return $object + ['subscription_details' => ['metadata' => ['ase_app' => $app]]];
        }

        return ['metadata' => ['ase_app' => $app] + ($object['metadata'] ?? [])] + $object;
    }

    private function deliver(string $type, array $object, string $id = 'evt_1', string $secret = 'whsec'): bool
    {
        $body = (string) json_encode(['id' => $id, 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
        $time = time();

        return WebhookManager::handle($body, ['stripe-signature' => "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$body}", $secret)], 'stripe');
    }

    /** Every row a notice could add or change. @return array<string, list<array<string, mixed>>> */
    private function stored(): array
    {
        $tables = ['orders', 'payments', 'subscriptions', 'invoices', 'transactions_log', 'outbox_events'];

        return array_combine($tables, array_map(fn (string $t) => $this->pdo->query("SELECT * FROM ase_{$t}")->fetchAll(\PDO::FETCH_ASSOC), $tables));
    }

    /** @return list<array<string, mixed>> */
    private function unmatched(): array
    {
        return $this->pdo->query("SELECT * FROM ase_outbox_events WHERE event_name = 'webhook.unmatched'")->fetchAll(\PDO::FETCH_ASSOC);
    }
}
