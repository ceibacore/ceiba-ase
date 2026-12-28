<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Support;

use CeibaAse\AseManager;
use CeibaAse\Infrastructure\Customers\CustomerContacts;
use CeibaAse\Infrastructure\Events\AseEventDispatcher;
use PDO;
use Stripe\ApiRequestor;

/** One paid subscription in an in-memory database, with Stripe answered by FakeStripeClient. */
trait WithPaidSubscription
{
    private PDO $pdo;
    private FakeStripeClient $stripe;
    /** @var list<array<string, mixed>> */
    private array $ended = [];
    private ?string $previousLog = null;

    protected function setUp(): void
    {
        $this->pdo = AseSqliteSchema::create();
        $this->previousLog = ini_set('error_log', '/dev/null') ?: null;
        CustomerContacts::resolveUsing(fn (string $id) => ['email' => 'owner@academy.test', 'name' => 'Owner']);
        ApiRequestor::setHttpClient($this->stripe = new FakeStripeClient());
        AseManager::listen('subscription.canceled', function (array $payload) { $this->ended[] = $payload; });
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        CustomerContacts::resolveUsing(null);
        AseEventDispatcher::forget();
        AseSqliteSchema::reset();
        ini_set('error_log', (string) $this->previousLog);
    }

    /** A paid subscription (sub_1) of client 42 whose period ends in a month. */
    private function subscription(string $provider = 'stripe', string $status = 'active', string $type = 'recurring'): string
    {
        AseManager::upsertGateway($provider, match ($provider) {
            'stripe' => ['publishable_key' => 'pk_test', 'secret_key' => 'sk_test_platform', 'webhook_secret' => 'whsec'],
            'paypal' => ['client_id' => 'a', 'client_secret' => 'b', 'webhook_id' => 'w'],
            default => ['instructions' => 'Cuenta 123'],
        }, true);
        $plan = AseManager::createPlan('pro', 'Pro', null, true);
        $price = AseManager::createPlanPrice($plan['id'], $type, 100.00, 'USD', $type === 'recurring' ? 'month' : null)['id'];
        AseManager::upsertGateway('manual', ['instructions' => 'Cuenta 123'], true);
        AseManager::createCheckoutSession('42', $price, 'manual', 'https://c.test/ok', 'https://c.test/no');
        AseManager::confirmManualOrder((string) $this->pdo->query('SELECT id FROM ase_orders')->fetchColumn(), 'TRX', 100.00);
        $gateway = $this->pdo->query("SELECT id FROM ase_gateways WHERE provider = '{$provider}'")->fetchColumn();
        $this->pdo->exec("UPDATE ase_subscriptions SET gateway_id = '{$gateway}', external_subscription_id = 'sub_1', status = '{$status}'");

        return (string) $this->row()['id'];
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        return $this->pdo->query('SELECT * FROM ase_subscriptions')->fetch(PDO::FETCH_ASSOC);
    }

    private function notice(string $action, array $data = [], string $id = 'evt_1', string $provider = 'stripe'): void
    {
        $gateway = $this->row()['gateway_id'];
        AseManager::processEvent($provider, $action, $data + ['external_subscription_id' => 'sub_1', 'external_client_id' => '42',
            'gateway_id' => $gateway, 'amount' => 0, 'currency' => 'USD'], $id);
    }
}
