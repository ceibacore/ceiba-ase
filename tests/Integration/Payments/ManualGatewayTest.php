<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Integration\Payments;

use CeibaAse\AseManager;
use CeibaAse\Infrastructure\Customers\CustomerContacts;
use CeibaAse\Infrastructure\Events\AseEventDispatcher;
use CeibaAse\Tests\Support\AseSqliteSchema;
use CeibaAse\WebhookManagement\Domain\PaymentVerificationException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Bank transfers for platform plans: the checkout only creates the order, a person confirms
 * the transfer, and the subscription then starts and renews exactly as with any provider.
 */
final class ManualGatewayTest extends TestCase
{
    private PDO $pdo;
    private ?string $previousLog = null;
    private string $priceId;

    protected function setUp(): void
    {
        $this->pdo = AseSqliteSchema::create();
        CustomerContacts::resolveUsing(fn (string $id) => ['email' => 'owner@academy.test', 'name' => 'Owner']);
        $this->previousLog = ini_set('error_log', '/dev/null') ?: null;
        $plan = AseManager::createPlan('pro', 'Pro', null, true);
        $this->priceId = AseManager::createPlanPrice($plan['id'], 'recurring', 100.00, 'USD', 'month')['id'];
    }

    protected function tearDown(): void
    {
        CustomerContacts::resolveUsing(null);
        AseEventDispatcher::forget();
        AseSqliteSchema::reset();
        ini_set('error_log', (string) $this->previousLog);
    }

    private function manualGateway(): void
    {
        AseManager::upsertGateway('manual', ['instructions' => 'Cuenta 123'], true);
    }

    private function order(): string
    {
        $url = AseManager::createCheckoutSession('42', $this->priceId, 'manual', 'https://campus.test/transfer', 'https://campus.test/no');
        $this->assertSame('https://campus.test/transfer', $url, 'The payer goes to the host page to register the transfer.');

        return (string) $this->pdo->query('SELECT id FROM ase_orders ORDER BY created_at DESC LIMIT 1')->fetchColumn();
    }

    public function test_checkout_leaves_the_order_pending_until_a_person_confirms_it(): void
    {
        $this->manualGateway();
        $this->assertSame('Cuenta 123', AseManager::getGatewayCredentialsByProvider('manual')['instructions']);

        $orderId = $this->order();
        $this->assertFalse(AseManager::verifyOrder($orderId), 'The adapter never confirms a transfer on its own.');
        $this->assertNull(AseManager::getClientActiveSubscription('42'));
        try {
            AseManager::handleWebhook('manual', '{"type":"checkout.completed","order_id":"' . $orderId . '"}', []);
            $this->fail('A webhook can never confirm a transfer.');
        } catch (\InvalidArgumentException) {
        }
        $this->assertNull(AseManager::getClientActiveSubscription('42'));

        $activated = [];
        AseManager::listen('subscription.activated', function (array $payload) use (&$activated) { $activated[] = $payload; });

        $this->assertTrue(AseManager::confirmManualOrder($orderId, 'TRX-001', 100.00));
        $sub = AseManager::getClientActiveSubscription('42');
        $this->assertSame('active', $sub['status']);
        $this->assertSame('manual', $sub['provider']);
        $this->assertCount(1, $activated);

        // A second confirmation of the same order changes nothing.
        $this->assertTrue(AseManager::confirmManualOrder($orderId, 'TRX-001', 100.00));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ase_subscriptions')->fetchColumn());
    }

    public function test_an_expired_order_can_still_be_confirmed_but_never_for_less_than_its_amount(): void
    {
        $this->manualGateway();
        $orderId = $this->order();
        $this->pdo->exec("UPDATE ase_orders SET status = 'expired'");

        try {
            AseManager::confirmManualOrder($orderId, 'TRX-low', 99.99);
            $this->fail('A short transfer must not activate the plan.');
        } catch (PaymentVerificationException) {
        }
        $this->assertNull(AseManager::getClientActiveSubscription('42'));

        $this->assertTrue(AseManager::confirmManualOrder($orderId, 'TRX-ok', 100.00));
        $this->assertNotNull(AseManager::getClientActiveSubscription('42'));
    }

    public function test_orders_of_other_gateways_cannot_be_confirmed_by_hand(): void
    {
        AseManager::upsertGateway('mock', ['auto_approve' => false], true);
        AseManager::createCheckoutSession('42', $this->priceId, 'mock', 'https://campus.test/ok', 'https://campus.test/no');
        $orderId = (string) $this->pdo->query('SELECT id FROM ase_orders LIMIT 1')->fetchColumn();

        $this->expectException(PaymentVerificationException::class);
        AseManager::confirmManualOrder($orderId, 'TRX-002', 100.00);
    }

    public function test_renewal_extends_from_the_end_of_the_current_period(): void
    {
        $this->manualGateway();
        AseManager::confirmManualOrder($this->order(), 'TRX-001', 100.00);
        $sub = AseManager::getClientActiveSubscription('42');
        $end = new \DateTimeImmutable($sub['current_period_end']);

        try {
            AseManager::renewManualSubscription($sub['id'], 'TRX-low', 50.00, 'campus-1');
            $this->fail('A short transfer must not renew the plan.');
        } catch (PaymentVerificationException) {
        }

        $this->assertTrue(AseManager::renewManualSubscription($sub['id'], 'TRX-002', 100.00, 'campus-2'));
        $renewed = AseManager::getClientActiveSubscription('42');
        $this->assertSame($end->format('Y-m-d H:i'), (new \DateTimeImmutable($renewed['current_period_start']))->format('Y-m-d H:i'),
            'Paying before the period ends keeps the remaining days.');
        $this->assertGreaterThan($end, new \DateTimeImmutable($renewed['current_period_end']));

        // The same transfer recorded twice renews once.
        AseManager::renewManualSubscription($sub['id'], 'TRX-002', 100.00, 'campus-2');
        $this->assertSame($renewed['current_period_end'], AseManager::getClientActiveSubscription('42')['current_period_end']);
    }
}
