<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Integration\Payments;

use CeibaAse\AseManager;
use CeibaAse\Tests\Support\WithPaidSubscription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Cancelling now or at the end of the period, and undoing it. */
final class SubscriptionCancellationTest extends TestCase
{
    use WithPaidSubscription;

    #[DataProvider('statuses')]
    public function test_a_scheduled_cancellation_tells_stripe_and_keeps_the_status(string $status): void
    {
        $id = $this->subscription('stripe', $status);

        $this->assertSame(['status' => 'success'], AseManager::cancelSubscription('42', $id));

        [$method, $url, $params, $headers] = $this->stripe->requests[0];
        $this->assertSame(['post', true], [$method, str_ends_with($url, '/v1/subscriptions/sub_1')]);
        $this->assertSame('true', (string) json_encode(filter_var($params['cancel_at_period_end'], FILTER_VALIDATE_BOOL)));
        $this->assertContains('Authorization: Bearer sk_test_platform', $headers, 'The key of this gateway is used.');
        $this->assertSame($status, $this->row()['status']);
        $this->assertNotNull($this->row()['canceled_at']);
    }

    /** @return array<string, array{string}> */
    public static function statuses(): array
    {
        return ['active' => ['active'], 'trial' => ['trialing'], 'pending charge' => ['past_due']];
    }

    public function test_nothing_changes_when_stripe_refuses(): void
    {
        $id = $this->subscription();
        $this->stripe->status = 404;

        $result = AseManager::cancelSubscription('42', $id);

        $this->assertSame('failed', $result['status']);
        $this->assertNotSame('', $result['error']);
        $this->assertNull($this->row()['canceled_at']);
        $this->assertSame('active', $this->row()['status']);
    }

    public function test_an_immediate_cancellation_ends_it_now(): void
    {
        $id = $this->subscription();
        $this->assertSame('success', AseManager::cancelSubscription('42', $id, false)['status']);
        $this->assertSame(['get', 'delete'], array_column($this->stripe->requests, 0));
        $this->assertSame('canceled', $this->row()['status']);

        $this->notice('SUBSCRIPTION_CANCELED');
        $this->assertTrue($this->ended[0]['immediate']);
    }

    public function test_gateways_that_charge_once_are_cancelled_and_resumed_without_calling_them(): void
    {
        $id = $this->subscription('paypal');
        $this->assertSame('success', AseManager::cancelSubscription('42', $id)['status']);
        $first = $this->row()['canceled_at'];
        $this->assertNotNull($first);
        $this->pdo->exec("UPDATE ase_subscriptions SET canceled_at = '2026-01-01 00:00:00'");
        AseManager::cancelSubscription('42', $id);
        $this->assertSame('2026-01-01 00:00:00', $this->row()['canceled_at'], 'Repeating it keeps the first date.');

        $this->assertSame('success', AseManager::resumeSubscription('42', $id)['status']);
        $this->assertNull($this->row()['canceled_at']);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_a_one_time_plan_has_nothing_to_stop_at_the_gateway(): void
    {
        $this->assertSame('success', AseManager::cancelSubscription('42', $this->subscription('stripe', 'active', 'one_time'))['status']);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_a_gateway_switched_off_can_still_be_told_to_stop_charging(): void
    {
        $id = $this->subscription();
        $this->pdo->exec('UPDATE ase_gateways SET is_active = 0');
        $this->assertSame('success', AseManager::cancelSubscription('42', $id)['status']);
        $this->assertCount(1, $this->stripe->requests);
    }

    public function test_resuming_tells_stripe_and_is_refused_once_ended(): void
    {
        $id = $this->subscription();
        AseManager::cancelSubscription('42', $id);
        $this->stripe->status = 500;
        $this->assertSame('failed', AseManager::resumeSubscription('42', $id)['status']);
        $this->assertNotNull($this->row()['canceled_at']);

        $this->stripe->status = 200;
        $this->assertSame('success', AseManager::resumeSubscription('42', $id)['status']);
        $this->assertNull($this->row()['canceled_at']);

        AseManager::cancelSubscription('42', $id);
        $this->pdo->exec("UPDATE ase_subscriptions SET current_period_end = '2026-01-01 00:00:00'");
        $this->assertSame('failed', AseManager::resumeSubscription('42', $id)['status']);
        $this->assertNotNull($this->row()['canceled_at']);
    }

    public function test_another_client_can_neither_cancel_nor_resume(): void
    {
        $id = $this->subscription();
        foreach (['cancelSubscription', 'resumeSubscription'] as $method) {
            try {
                AseManager::$method('43', $id);
                $this->fail("{$method} must reject another client.");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame([], $this->stripe->requests);
    }
}
