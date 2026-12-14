<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\Payments\AuthorizeNet;

use CeibaAse\AseManager;
use CeibaAse\Domain\Entities\Payment;
use CeibaAse\Domain\ValueObjects\Currency;
use CeibaAse\Domain\ValueObjects\EntityId;
use CeibaAse\Domain\ValueObjects\Money;
use CeibaAse\FormManagement\Infrastructure\GatewayFormRegistry;
use CeibaAse\Infrastructure\Http\CheckoutUrls;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetClient;
use CeibaAse\Infrastructure\Payments\GatewayAdapterRegistry;
use CeibaAse\Infrastructure\Payments\ProviderCurrencies;

/** Session (bridge URL), hosted form token, credential check and registration. */
final class AuthorizeNetCheckoutTest extends AuthorizeNetTestCase
{
    private function payment(float $amount = 49.99, string $currency = 'USD'): Payment
    {
        return new Payment(EntityId::generate(), 'marketplace', 'order-9', 'tenant:7', 'student-5', EntityId::generate(),
            'authorizenet', Money::create($amount, Currency::fromString($currency)), 'Curso <b>Laravel</b>');
    }

    public function testSessionReturnsTheBridgePageWithoutCallingTheProvider(): void
    {
        $payment = $this->payment();
        $session = $this->adapter()->createPaymentSession($payment, 'https://academy.test/ok', 'https://academy.test/cancel');

        $this->assertSame("https://academy.test/marketplace/pay/{$payment->id()->uuid()}/card?ok=https%3A%2F%2Facademy.test%2Fok"
            . '&back=https%3A%2F%2Facademy.test%2Fcancel&signature=abc', $session['checkout_url']);
        $this->assertMatchesRegularExpression('/^AN[0-9A-F]{18}$/', $session['external_id']);
        $this->assertCount(0, $this->sent);
    }

    public function testSessionRefusesAnotherCurrencyOrAMissingBridgePage(): void
    {
        try {
            $this->adapter('CAD')->createPaymentSession($this->payment(), 'https://a.test/ok', 'https://a.test/no');
            $this->fail('Charged USD on a CAD account');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('charges CAD, not USD', $e->getMessage());
        }
        CheckoutUrls::resolveUsing(null);
        $this->expectExceptionMessage('No checkout page configured');
        $this->adapter()->createPaymentSession($this->payment(), 'https://a.test/ok', 'https://a.test/no');
    }

    public function testCheckoutUrlsRejectUnusableUrls(): void
    {
        CheckoutUrls::resolveUsing(fn () => 'javascript:alert(1)');
        $this->expectException(\RuntimeException::class);
        CheckoutUrls::for('authorizenet', 'x');
    }

    public function testFormAsksForAFreshTokenWithTheInvoiceAndReturnOptions(): void
    {
        $this->http->append($this->ok(['token' => 'tok-1'], bom: true));
        $form = $this->adapter()->checkoutForm($this->payment(), 'AN0011223344556677', 'https://academy.test/ok', 'https://academy.test/cancel',
            ['merchant_name' => 'Cuentas Claras']);

        $this->assertSame(['action' => AuthorizeNetClient::SANDBOX_FORM, 'fields' => ['token' => 'tok-1']], $form);
        $this->assertSame(AuthorizeNetClient::SANDBOX_URL, (string) $this->sent[0]['request']->getUri());
        $body = $this->sentBody(0)['getHostedPaymentPageRequest'];
        $this->assertSame(['merchantAuthentication', 'refId', 'transactionRequest', 'hostedPaymentSettings'], array_keys($body));
        $this->assertSame(['name' => self::LOGIN, 'transactionKey' => self::KEY], $body['merchantAuthentication']);
        $request = $body['transactionRequest'];
        $this->assertSame(['transactionType', 'amount', 'order', 'customer'], array_keys($request), 'Schema order');
        $this->assertSame(['authCaptureTransaction', '49.99', 'AN0011223344556677', 'Curso Laravel', 'student-5@students.test'],
            [$request['transactionType'], $request['amount'], $request['order']['invoiceNumber'], $request['order']['description'], $request['customer']['email']]);
        $settings = array_column($body['hostedPaymentSettings']['setting'], 'settingValue', 'settingName');
        $return = json_decode($settings['hostedPaymentReturnOptions'], true);
        $this->assertSame([true, 'https://academy.test/ok', 'https://academy.test/cancel'], [$return['showReceipt'], $return['url'], $return['cancelUrl']]);
        $this->assertSame(['cardCodeRequired' => true, 'showCreditCard' => true, 'showBankAccount' => false],
            json_decode($settings['hostedPaymentPaymentOptions'], true));
        $this->assertSame('Cuentas Claras', json_decode($settings['hostedPaymentOrderOptions'], true)['merchantName']);
    }

    public function testFormUsesProductionEndpointsAndRejectsBadInvoices(): void
    {
        $this->http->append($this->ok(['token' => 'tok-live']));
        $form = $this->adapter(sandbox: false)->checkoutForm($this->payment(), 'AN1', 'https://a.test/ok', 'https://a.test/no');
        $this->assertSame(AuthorizeNetClient::LIVE_FORM, $form['action']);
        $this->assertSame(AuthorizeNetClient::LIVE_URL, (string) $this->sent[0]['request']->getUri());
        $this->assertSame(['https://accept.authorize.net'], $this->adapter(sandbox: false)->formOrigins());

        $this->expectException(\InvalidArgumentException::class);
        $this->adapter()->checkoutForm($this->payment(), 'AN1"><script>', 'https://a.test/ok', 'https://a.test/no');
    }

    public function testApiErrorsAreReportedWithTheirCode(): void
    {
        $this->http->append($this->error('E00003', 'The element is invalid.'));
        $this->expectExceptionMessage('E00003 The element is invalid.');
        $this->adapter()->checkoutForm($this->payment(), 'AN1', 'https://a.test/ok', 'https://a.test/no');
    }

    public function testProbeAuthenticatesAndReadsTheSingleCurrency(): void
    {
        $this->http->append($this->ok(), $this->ok(['currencies' => ['USD']], bom: true));
        $result = AseManager::testGatewayCredentials('authorizenet', [
            'api_login_id' => self::LOGIN, 'transaction_key' => self::KEY, 'signature_key' => self::SIGNATURE, 'sandbox' => '1',
        ]);

        $this->assertSame([true, false, 'USD'], [$result['ok'], $result['livemode'], $result['currency']]);
        $this->assertArrayHasKey('authenticateTestRequest', $this->sentBody(0));
        $this->assertArrayHasKey('getMerchantDetailsRequest', $this->sentBody(1));
    }

    public function testProbeExplainsSandboxMismatchAndBadSignatureKeys(): void
    {
        $this->http->append($this->error('E00007', 'User authentication failed due to invalid authentication values.'));
        $live = $this->adapter(sandbox: false)->probeCredentials();
        $this->assertFalse($live['ok']);
        $this->assertStringContainsString('marca «Sandbox»', $live['message']);

        $this->http->append($this->ok());
        $bad = (new \CeibaAse\Infrastructure\Payments\AuthorizeNetAdapter(self::LOGIN, self::KEY, 'short', true))->probeCredentials();
        $this->assertFalse($bad['ok']);
        $this->assertStringContainsString('128', $bad['message']);
        $this->assertStringNotContainsString(self::KEY, $bad['message'] . $live['message']);
    }

    public function testProviderIsRegisteredEverywhere(): void
    {
        $this->assertTrue(GatewayAdapterRegistry::has('authorizenet'));
        $this->assertSame('Authorize.net', GatewayFormRegistry::get('authorizenet')->label());
        $sensitive = array_map(fn ($f) => [$f->name(), $f->isSensitive()], GatewayFormRegistry::get('authorizenet')->fields());
        $this->assertContains(['transaction_key', true], $sensitive);
        $this->assertContains(['signature_key', true], $sensitive);
        $this->assertTrue(ProviderCurrencies::supports('authorizenet', 'usd'));
        $this->assertFalse(ProviderCurrencies::supports('authorizenet', 'MXN'));
    }
}
