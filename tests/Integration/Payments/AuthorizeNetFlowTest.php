<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Integration\Payments;

use CeibaAse\Application\Payments\GatewayWebhookSync;
use CeibaAse\Application\Payments\HostedCheckout;
use CeibaAse\Application\Payments\HostedCheckoutException;
use CeibaAse\AseManager;
use CeibaAse\Domain\ValueObjects\PaymentRequest;
use CeibaAse\Infrastructure\Events\AseEventDispatcher;
use CeibaAse\Tests\Support\AseSqliteSchema;
use CeibaAse\Tests\Unit\Payments\AuthorizeNet\AuthorizeNetTestCase;
use CeibaAse\WebhookManagement\Domain\PaymentVerificationException;
use CeibaAse\WebhookManagement\Domain\WebhookSignatureException;
use PDO;

/** Marketplace payment of an academy through Authorize.net, on the real schema (SQLite). */
final class AuthorizeNetFlowTest extends AuthorizeNetTestCase
{
    private const ACADEMY = 'tenant:7';
    private const OTHER = 'tenant:8';
    private const OTHER_SIGNATURE = 'B1B2C3D4E5F60718293A4B5C6D7E8F90A1B2C3D4E5F60718293A4B5C6D7E8F90A1B2C3D4E5F60718293A4B5C6D7E8F90A1B2C3D4E5F60718293A4B5C6D7E8F90';

    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = AseSqliteSchema::create();
        $credentials = ['api_login_id' => self::LOGIN, 'transaction_key' => self::KEY, 'sandbox' => true, 'currency' => 'USD'];
        AseManager::upsertGateway('authorizenet', $credentials + ['signature_key' => self::SIGNATURE], true, self::ACADEMY);
        AseManager::upsertGateway('authorizenet', ['api_login_id' => 'login8'] + $credentials + ['signature_key' => self::OTHER_SIGNATURE], true, self::OTHER);
    }

    protected function tearDown(): void
    {
        AseEventDispatcher::forget();
        AseSqliteSchema::reset();
        parent::tearDown();
    }

    private function start(string $account = self::ACADEMY): array
    {
        return AseManager::createPayment(new PaymentRequest(
            context: 'marketplace', reference: 'order-41', externalClientId: 'student-5', amount: 49.99, currency: 'USD',
            provider: 'authorizenet', description: 'Curso', successUrl: 'https://academy.test/ok', cancelUrl: 'https://academy.test/no',
            accountRef: $account,
        ));
    }

    private function webhook(array $event, string $account = self::ACADEMY, string $key = self::SIGNATURE): bool
    {
        [$raw, $headers] = $this->signed($event, $key);

        return AseManager::handleWebhook('authorizenet', $raw, $headers, $account);
    }

    private function chargeDetails(string $invoice, float $amount = 49.99, string $status = 'capturedPendingSettlement', string $transId = '6001'): \GuzzleHttp\Psr7\Response
    {
        return $this->details($transId, $status, $amount, ['order' => ['invoiceNumber' => $invoice]]);
    }

    private function outbox(): array
    {
        return $this->pdo->query('SELECT event_name FROM ase_outbox_events ORDER BY created_at, rowid')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testPaymentIsPaidThroughTheBridgeFormAndTheSignedWebhook(): void
    {
        $session = $this->start();
        $invoice = AseManager::getPayment($session['payment_id'])['external_id'];
        $this->assertStringContainsString($session['payment_id'], $session['checkout_url']);

        $this->http->append($this->ok(['token' => 'tok-a']), $this->ok(['token' => 'tok-b']));
        $first = HostedCheckout::form($session['payment_id'], self::ACADEMY, 'https://academy.test/ok', 'https://academy.test/no');
        $again = HostedCheckout::form($session['payment_id'], self::ACADEMY, 'https://academy.test/ok', 'https://academy.test/no');
        $this->assertSame(['tok-a', 'tok-b', ['https://test.authorize.net']], [$first['fields']['token'], $again['fields']['token'], $first['origins']]);
        $this->assertSame($invoice, $this->sentBody(0)['getHostedPaymentPageRequest']['transactionRequest']['order']['invoiceNumber']);

        $this->http->append($this->chargeDetails($invoice), $this->chargeDetails($invoice));
        $this->assertTrue($this->webhook($this->event('authcapture.created', '6001')));
        $this->assertTrue($this->webhook($this->event('authcapture.created', '6001')), 'Retry');

        $payment = AseManager::getPayment($session['payment_id']);
        $this->assertSame(['paid', '6001'], [$payment['status'], $payment['external_payment_id']]);
        $this->assertSame(['payment.succeeded'], $this->outbox());

        try {
            HostedCheckout::form($session['payment_id'], self::ACADEMY, 'https://a.test/ok', 'https://a.test/no');
            $this->fail('Form produced for a paid payment');
        } catch (HostedCheckoutException $e) {
            $this->assertSame('not_pending', $e->reason);
        }
    }

    public function testBridgeFormRefusesAnotherAcademyOrUnknownPayments(): void
    {
        $paymentId = $this->start()['payment_id'];
        foreach ([[$paymentId, self::OTHER], [$paymentId, null], ['not-a-uuid', self::ACADEMY], ['0b9f4f5e-3c55-4ad8-8f0c-6f2b6a2d1e10', self::ACADEMY]] as [$id, $account]) {
            try {
                HostedCheckout::form($id, $account, 'https://a.test/ok', 'https://a.test/no');
                $this->fail('Form produced for a foreign or unknown payment');
            } catch (HostedCheckoutException $e) {
                $this->assertSame('not_found', $e->reason);
            }
        }
        $this->assertCount(0, $this->sent);
    }

    public function testAnotherAcademyCannotSettleThePaymentAndUnderpaymentIsRejected(): void
    {
        $invoice = AseManager::getPayment($this->start()['payment_id'])['external_id'];

        try {
            $this->webhook($this->event('authcapture.created', '6001'), self::OTHER);
            $this->fail('Accepted a webhook signed with another key on another URL');
        } catch (WebhookSignatureException) {
            $this->addToAssertionCount(1);
        }
        $this->http->append($this->chargeDetails($invoice));
        try {
            $this->webhook($this->event('authcapture.created', '6001'), self::OTHER, self::OTHER_SIGNATURE);
            $this->fail("Academy 8 settled academy 7's payment");
        } catch (PaymentVerificationException) {
            $this->addToAssertionCount(1);
        }
        $this->http->append($this->chargeDetails($invoice, 49.98, transId: '6002'));
        try {
            $this->webhook($this->event('authcapture.created', '6002'));
            $this->fail('Settled with one cent less');
        } catch (PaymentVerificationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame([], $this->outbox());
    }

    public function testRefundByApiAndItsWebhookAreAppliedOnce(): void
    {
        $paymentId = $this->start()['payment_id'];
        $invoice = AseManager::getPayment($paymentId)['external_id'];
        $this->http->append($this->chargeDetails($invoice));
        $this->webhook($this->event('authcapture.created', '6001'));

        $this->http->append($this->chargeDetails($invoice, 49.99, 'settledSuccessfully'),
            $this->ok(['transactionResponse' => ['responseCode' => '1', 'transId' => '7001']]));
        $this->assertSame('success', AseManager::refundPayment($paymentId, 20.00, 'requested')['status']);

        $this->http->append(
            $this->details('7001', 'refundSettledSuccessfully', 20.00, ['transactionType' => 'refundTransaction', 'refTransId' => '6001']),
            $this->chargeDetails($invoice, 49.99, 'settledSuccessfully'),
        );
        $this->assertTrue($this->webhook($this->event('refund.created', '7001')));

        $payment = AseManager::getPayment($paymentId);
        $this->assertSame(['partially_refunded', 2000], [$payment['status'], $payment['refunded_minor']]);
        $this->assertSame(['payment.succeeded', 'payment.refunded'], $this->outbox());
    }

    public function testStalePaymentIsSettledByLookupInsteadOfExpired(): void
    {
        $paymentId = $this->start()['payment_id'];
        $invoice = AseManager::getPayment($paymentId)['external_id'];
        $this->pdo->exec("UPDATE ase_payments SET created_at = '2026-01-01 00:00:00'");

        $this->http->append($this->ok(['transactions' => [['transId' => '6001', 'invoiceNumber' => $invoice]]]), $this->chargeDetails($invoice));
        $this->assertSame(['verified_paid' => 1, 'expired' => 0], AseManager::expireStalePayments(3600));
        $this->assertSame('paid', AseManager::getPayment($paymentId)['status']);
    }

    public function testWebhookSyncUsesTheAcademyCredentials(): void
    {
        $this->http->append(new \GuzzleHttp\Psr7\Response(200, [], '[]'), new \GuzzleHttp\Psr7\Response(200, [], '{}'));
        $result = GatewayWebhookSync::sync('authorizenet', self::OTHER, 'https://academy.test/webhooks/marketplace/b/authorizenet', ['net.authorize.payment.authcapture.created']);

        $this->assertSame([true, 'created'], [$result['ok'], $result['status']]);
        $this->assertSame('Basic ' . base64_encode('login8:' . self::KEY), $this->sent[0]['request']->getHeaderLine('Authorization'));
        $this->assertSame('failed', GatewayWebhookSync::sync('authorizenet', 'tenant:99', 'https://x.test/w', [])['status']);
        $this->assertFalse(GatewayWebhookSync::supports('paystack'));
    }
}
