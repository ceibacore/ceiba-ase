<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\SharedAccount;

use CeibaAse\Infrastructure\Http\HttpClientFactory;
use CeibaAse\Shared\Infrastructure\AseConfig;
use CeibaAse\Tests\Support\SignsStripeNotices;
use CeibaAse\Tests\Support\WithPaidSubscription;
use CeibaAse\WebhookManagement\Domain\WebhookSignatureException;
use CeibaAse\WebhookManagement\Infrastructure\Adapters\MercadoPagoWebhookAdapter;
use CeibaAse\WebhookManagement\Infrastructure\Adapters\PayPalWebhookAdapter;
use CeibaAse\WebhookManagement\Infrastructure\Adapters\StripeWebhookAdapter;
use CeibaAse\WebhookManagement\Infrastructure\Adapters\WebhookAdapterInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The tag authenticates nothing, and a bad signature is told apart from a failure of ours (FEAT-069). */
final class SharedAccountSecurityTest extends TestCase
{
    use SignsStripeNotices;
    use WithPaidSubscription { setUp as private database; tearDown as private closeDatabase; }

    private const PAYPAL = ['client_id' => 'cid', 'secret' => 'sec', 'webhook_id' => 'WH-1'];

    protected function setUp(): void
    {
        $this->database();
        $this->subscription();
        AseConfig::set(['ASE_APP' => 'core']);
    }

    protected function tearDown(): void
    {
        HttpClientFactory::useHandler(null);
        AseConfig::reset();
        $this->closeDatabase();
    }

    #[DataProvider('tags')]
    public function test_a_tag_never_replaces_the_signature(string $app): void
    {
        $before = $this->stored();
        foreach (self::unknownNotices() as [$type, $object]) {
            try {
                $this->deliver($type, self::tagged($object, $app), 'evt_1', 'whsec_of_the_other_webhook');
                $this->fail('A notice signed for the other webhook was accepted');
            } catch (WebhookSignatureException) {
                $this->assertSame($before, $this->stored());
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function tags(): array
    {
        return ['ours' => ['core'], 'the other one' => ['campus']];
    }

    /** @return array<string, mixed> */
    private static function paypalHeaders(array $override = []): array
    {
        return $override + ['paypal-transmission-id' => '8b7f0a10-1d11-11ef-9b8c-0b3b8a8f1d2e', 'paypal-transmission-time' => gmdate('Y-m-d\TH:i:s\Z'),
            'paypal-cert-url' => 'https://api.paypal.com/v1/notifications/certs/CERT-1', 'paypal-transmission-sig' => 'c2ln', 'paypal-auth-algo' => 'SHA256withRSA'];
    }

    /** @return array<string, array{WebhookAdapterInterface, array<string, mixed>, array<string, mixed>}> */
    public static function badSignatures(): array
    {
        $time = time();

        return [
            'Stripe, none' => [new StripeWebhookAdapter(), [], ['webhook_secret' => 'whsec']],
            'Stripe, wrong' => [new StripeWebhookAdapter(), ['stripe-signature' => "t={$time},v1=" . str_repeat('a', 64)], ['webhook_secret' => 'whsec']],
            'Stripe, malformed' => [new StripeWebhookAdapter(), ['stripe-signature' => 'x'], ['webhook_secret' => 'whsec']],
            'PayPal, none' => [new PayPalWebhookAdapter(), [], self::PAYPAL],
            'PayPal, foreign certificate' => [new PayPalWebhookAdapter(), self::paypalHeaders(['paypal-cert-url' => 'https://evil.test/c']), self::PAYPAL],
            'PayPal, refused by PayPal' => [new PayPalWebhookAdapter(), self::paypalHeaders(), self::PAYPAL],
            'MercadoPago, none' => [new MercadoPagoWebhookAdapter(), [], ['webhook_secret' => 's', 'access_token' => 't']],
            'MercadoPago, wrong' => [new MercadoPagoWebhookAdapter(), ['x-signature' => "ts={$time},v1=" . str_repeat('a', 64), 'x-request-id' => 'r'],
                ['webhook_secret' => 's', 'access_token' => 't']],
        ];
    }

    #[DataProvider('badSignatures')]
    public function test_a_missing_or_wrong_signature_is_a_signature_error(WebhookAdapterInterface $adapter, array $headers, array $config): void
    {
        $this->paypalAnswers(new Response(200, [], '{"access_token":"tok"}'), new Response(200, [], '{"verification_status":"FAILURE"}'));

        $this->expectException(WebhookSignatureException::class);
        $adapter->parse('{"id":"evt_1","data":{"id":"123"}}', $headers, $config);
    }

    /** @return array<string, array{WebhookAdapterInterface, array<string, mixed>, array<string, mixed>}> */
    public static function ourFailures(): array
    {
        return [
            'Stripe without a secret' => [new StripeWebhookAdapter(), ['stripe-signature' => 't=1,v1=a'], []],
            'Stripe without a secret or a signature' => [new StripeWebhookAdapter(), [], []],
            'PayPal without credentials' => [new PayPalWebhookAdapter(), self::paypalHeaders(), []],
            'PayPal does not answer' => [new PayPalWebhookAdapter(), self::paypalHeaders(), self::PAYPAL],
            'MercadoPago without a secret' => [new MercadoPagoWebhookAdapter(), ['x-signature' => 'ts=1,v1=a', 'x-request-id' => 'r'], ['access_token' => 't']],
        ];
    }

    #[DataProvider('ourFailures')]
    public function test_a_failure_of_ours_is_not_reported_as_a_bad_signature(WebhookAdapterInterface $adapter, array $headers, array $config): void
    {
        $this->paypalAnswers(new Response(200, [], '{"access_token":"tok"}'), new Response(503));
        try {
            $adapter->parse('{"id":"evt_1","data":{"id":"123"}}', $headers, $config);
            $this->fail('Accepted');
        } catch (\Exception $e) {
            $this->assertNotInstanceOf(WebhookSignatureException::class, $e);
        }
    }

    private function paypalAnswers(Response ...$responses): void
    {
        HttpClientFactory::useHandler(HandlerStack::create(new MockHandler($responses)));
    }
}
