<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\WebhookManagement;

use CeibaAse\WebhookManagement\Domain\WebhookEvent;
use CeibaAse\WebhookManagement\Infrastructure\Adapters\StripeWebhookAdapter;
use PHPUnit\Framework\TestCase;

/** What a signed Stripe notice says about the period and the cancellation of a subscription. */
final class StripeSubscriptionNoticeTest extends TestCase
{
    private function parse(string $type, array $object, array $previous = []): WebhookEvent
    {
        $payload = (string) json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => $type,
            'data' => ['object' => $object] + ($previous ? ['previous_attributes' => $previous] : [])]);
        $time = time();
        $signature = "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$payload}", 'whsec_x');

        return (new StripeWebhookAdapter())->parse($payload, ['stripe-signature' => $signature], ['webhook_secret' => 'whsec_x']);
    }

    private function scheduled(array $object, array $previous = []): ?bool
    {
        return $this->parse('customer.subscription.updated', $object + ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active'], $previous)
            ->data['cancel_scheduled'];
    }

    public function test_it_tells_a_scheduled_an_undone_and_an_unrelated_change_apart(): void
    {
        $this->assertTrue($this->scheduled(['cancel_at_period_end' => true]));
        $this->assertTrue($this->scheduled(['cancel_at_period_end' => false, 'cancel_at' => 1800000000]));
        $this->assertFalse($this->scheduled(['cancel_at_period_end' => false], ['cancel_at_period_end' => true]));
        $this->assertNull($this->scheduled(['cancel_at_period_end' => false], ['default_payment_method' => 'pm_1']));
    }

    public function test_it_reads_the_period_and_the_subscription_in_both_api_shapes(): void
    {
        foreach ([['current_period_end' => 1800000000], ['items' => ['data' => [['current_period_end' => 1800000000]]]]] as $shape) {
            $event = $this->parse('customer.subscription.updated', $shape + ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active']);
            $this->assertSame(1800000000, $event->data['current_period_end']);
        }
        foreach ([['subscription' => 'sub_1'], ['parent' => ['subscription_details' => ['subscription' => 'sub_1']]]] as $shape) {
            $event = $this->parse('invoice.payment_succeeded', $shape + ['id' => 'in_1', 'object' => 'invoice', 'amount_paid' => 100, 'currency' => 'usd']);
            $this->assertSame('sub_1', $event->data['external_subscription_id']);
        }
    }

    /** @return array<string, mixed> */
    private function invoice(string $reason): array
    {
        return ['id' => 'in_1', 'object' => 'invoice', 'amount_paid' => 100, 'currency' => 'usd', 'subscription' => 'sub_1', 'billing_reason' => $reason,
            'period_start' => 1700000000, 'period_end' => 1800000000, // of the invoice: the period that ended
            'lines' => ['data' => [['period' => ['start' => 1800000000, 'end' => 1800000000]], ['period' => ['start' => 1800000000, 'end' => 1802600000]]]]];
    }

    public function test_the_first_invoice_is_not_a_renewal(): void
    {
        $this->assertSame('UNKNOWN', $this->parse('invoice.payment_succeeded', $this->invoice('subscription_create'))->action);
    }

    public function test_a_renewal_carries_the_period_that_was_paid(): void
    {
        $event = $this->parse('invoice.payment_succeeded', $this->invoice('subscription_cycle'));
        $this->assertSame(['RENEWAL_PAYMENT', '@1800000000', '@1802600000'], [$event->action, $event->data['period_start'], $event->data['period_end']]);
    }
}
