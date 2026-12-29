<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\Payments;

use CeibaAse\AseManager;
use CeibaAse\Domain\ValueObjects\EntityId;
use CeibaAse\Infrastructure\Payments\StripeAdapter;
use CeibaAse\Shared\Infrastructure\AseConfig;
use CeibaAse\Tests\Support\WithPaidSubscription;
use PHPUnit\Framework\TestCase;

/** The free days a price offers reach Stripe, and the subscription says what was really charged (FEAT-070). */
final class StripeTrialDaysTest extends TestCase
{
    use WithPaidSubscription { tearDown as private closeDatabase; }

    protected function tearDown(): void
    {
        AseConfig::reset();
        $this->closeDatabase();
    }

    public function test_stripe_receives_the_trial_days_next_to_the_application(): void
    {
        AseConfig::set(['ASE_APP' => 'campus']);

        $sent = $this->checkout($this->order(14));

        $this->assertSame(['metadata' => ['ase_app' => 'campus'], 'trial_period_days' => 14], $sent['subscription_data']);
    }

    public function test_a_price_without_trial_sends_none(): void
    {
        $this->assertArrayNotHasKey('subscription_data', $this->checkout($this->order(0)));
    }

    public function test_a_start_without_charge_is_a_trial(): void
    {
        $this->pay($this->order(14), 0.0);

        $this->assertSame('trialing', $this->row()['status']);
        $this->assertPeriodEnds('+14 day');
    }

    public function test_a_full_charge_buys_a_full_period(): void
    {
        $this->pay($this->order(14), 100.0);

        $this->assertSame('active', $this->row()['status']);
        $this->assertPeriodEnds('+1 month');
    }

    private function assertPeriodEnds(string $after): void
    {
        $row = $this->row();
        $expected = (new \DateTimeImmutable($row['current_period_start']))->modify($after);
        $this->assertSame($expected->format('Y-m-d'), substr($row['current_period_end'], 0, 10));
    }

    private function order(int $trialDays): string
    {
        AseManager::upsertGateway('stripe', ['publishable_key' => 'pk_test', 'secret_key' => 'sk_test', 'webhook_secret' => 'whsec'], true);
        $plan = AseManager::createPlan('pro', 'Pro', null, true);
        $price = AseManager::createPlanPrice($plan['id'], 'recurring', 100.00, 'USD', 'month', 1, $trialDays);
        AseManager::upsertGateway('manual', ['instructions' => 'Cuenta 123'], true); // opens the order without a Stripe answer
        AseManager::createCheckoutSession('42', $price['id'], 'manual', 'https://c.test/ok', 'https://c.test/no');

        return (string) $this->pdo->query('SELECT id FROM ase_orders')->fetchColumn();
    }

    /** @return array<string, mixed> what Stripe receives */
    private function checkout(string $orderId): array
    {
        $order = AseManager::getInstance()->orderRepo->findById(EntityId::fromString($orderId));
        $this->stripe->requests = [];
        (new StripeAdapter('pk_test', 'sk_test', 'whsec'))->createCheckoutSession($order, 'https://c.test/ok', 'https://c.test/no');

        return $this->stripe->requests[0][2];
    }

    private function pay(string $orderId, float $amount): void
    {
        $gateway = (string) $this->pdo->query("SELECT id FROM ase_gateways WHERE provider = 'stripe'")->fetchColumn();
        AseManager::processEvent('stripe', 'INITIAL_PAYMENT', ['internal_order_id' => $orderId, 'external_subscription_id' => 'sub_1',
            'external_client_id' => '42', 'gateway_id' => $gateway, 'amount' => $amount, 'currency' => 'USD'], 'evt_1');
    }
}
