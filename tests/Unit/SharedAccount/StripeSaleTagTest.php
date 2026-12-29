<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\SharedAccount;

use CeibaAse\AseManager;
use CeibaAse\Domain\Gateways\Chargeable;
use CeibaAse\Domain\ValueObjects\EntityId;
use CeibaAse\Domain\ValueObjects\Money;
use CeibaAse\Domain\ValueObjects\Currency;
use CeibaAse\Infrastructure\Payments\StripeAdapter;
use CeibaAse\Shared\Infrastructure\AseConfig;
use CeibaAse\Tests\Support\WithPaidSubscription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What is sent to Stripe says which application sold it (FEAT-069). */
final class StripeSaleTagTest extends TestCase
{
    use WithPaidSubscription { tearDown as private closeDatabase; }

    protected function tearDown(): void
    {
        AseConfig::reset();
        $this->closeDatabase();
    }

    /** @return array<string, array{string, string, string}> */
    public static function plans(): array
    {
        return ['subscription' => ['recurring', 'subscription_data', 'payment_intent_data'], 'one-time price' => ['one_time', 'payment_intent_data', 'subscription_data']];
    }

    #[DataProvider('plans')]
    public function test_a_plan_sale_carries_the_application(string $type, string $holder, string $other): void
    {
        AseConfig::set(['ASE_APP' => ' Core ']);
        $sent = $this->checkout($type);

        $this->assertSame('core', $sent['metadata']['ase_app']);
        $this->assertNotEmpty($sent['metadata']['order_id']);
        $this->assertSame(['metadata' => ['ase_app' => 'core']], $sent[$holder]);
        $this->assertArrayNotHasKey($other, $sent, 'Stripe refuses it in this mode');
    }

    #[DataProvider('plans')]
    public function test_without_a_configured_application_nothing_is_tagged(string $type, string $holder, string $other): void
    {
        $sent = $this->checkout($type);

        $this->assertSame(['order_id'], array_keys($sent['metadata']));
        $this->assertSame([], array_intersect([$holder, $other], array_keys($sent)));
    }

    public function test_a_one_time_payment_carries_the_application_and_its_reference(): void
    {
        AseConfig::set(['ASE_APP' => 'campus']);
        $payment = $this->createStub(Chargeable::class);
        $payment->method('id')->willReturn($id = EntityId::generate());
        $payment->method('amount')->willReturn(Money::create(10.0, Currency::fromString('USD')));
        $payment->method('externalClientId')->willReturn('42');
        $payment->method('description')->willReturn('Course');
        $payment->method('context')->willReturn('marketplace');

        $this->adapter()->createPaymentSession($payment, 'https://c.test/ok', 'https://c.test/no');

        $sent = $this->stripe->requests[0][2];
        $this->assertSame(['order_id' => $id->uuid(), 'ase_context' => 'marketplace', 'ase_app' => 'campus'], $sent['metadata']);
        $this->assertSame($sent['metadata'], $sent['payment_intent_data']['metadata']);
    }

    /** @return array<string, mixed> what Stripe receives */
    private function checkout(string $type): array
    {
        $this->subscription('stripe', 'active', $type);
        $order = AseManager::getInstance()->orderRepo->findById(EntityId::fromString((string) $this->pdo->query('SELECT id FROM ase_orders')->fetchColumn()));
        $this->stripe->requests = [];
        $this->adapter()->createCheckoutSession($order, 'https://c.test/ok', 'https://c.test/no');

        return $this->stripe->requests[0][2];
    }

    private function adapter(): StripeAdapter
    {
        return new StripeAdapter('pk_test', 'sk_test', 'whsec');
    }
}
