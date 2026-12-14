<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments;

use CeibaAse\Domain\Gateways\PaymentGatewayInterface;

/**
 * Registry of payment gateway adapters.
 *
 * This enables the Open-Closed Principle (OCP) by allowing the host application
 * to register custom adapters for existing or new gateways without modifying
 * the core AseManager or adapter builder methods.
 */
final class GatewayAdapterRegistry
{
    /** @var array<string, \Closure> */
    private static array $factories = [];
    private static bool $booted = false;

    private function __construct() {}

    /**
     * Boot the registry with default providers.
     */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        // Default Stripe adapter
        if (!isset(self::$factories['stripe'])) {
            self::register('stripe', function (array $credentials): PaymentGatewayInterface {
                $publishableKey = $credentials['publishable_key'] ?? throw new \RuntimeException("Stripe credential 'publishable_key' missing.");
                $secretKey     = $credentials['secret_key']     ?? throw new \RuntimeException("Stripe credential 'secret_key' missing.");
                $webhookSecret = $credentials['webhook_secret'] ?? throw new \RuntimeException("Stripe credential 'webhook_secret' missing.");
                $testMode      = (bool) ($credentials['test_mode'] ?? false);

                return new StripeAdapter($publishableKey, $secretKey, $webhookSecret, $testMode);
            });
        }

        // Default PayPal adapter
        if (!isset(self::$factories['paypal'])) {
            self::register('paypal', function (array $credentials): PaymentGatewayInterface {
                $clientId     = $credentials['client_id']     ?? throw new \RuntimeException("PayPal credential 'client_id' missing.");
                $clientSecret = $credentials['client_secret'] ?? throw new \RuntimeException("PayPal credential 'client_secret' missing.");
                $webhookId    = $credentials['webhook_id']    ?? throw new \RuntimeException("PayPal credential 'webhook_id' missing.");
                $sandbox      = (bool) ($credentials['sandbox'] ?? false);

                return new PayPalAdapter($clientId, $clientSecret, $webhookId, $sandbox);
            });
        }

        // Bank transfers: confirmed by a person, never by the adapter.
        if (!isset(self::$factories['manual'])) {
            self::register('manual', fn (array $credentials = []): PaymentGatewayInterface => new ManualAdapter());
        }

        // Default Mock adapter
        if (!isset(self::$factories['mock'])) {
            self::register('mock', function (array $credentials = []): PaymentGatewayInterface {
                // The mock approves every payment: never usable in production unless explicitly allowed.
                $env = strtolower((string) (getenv('ASE_ENV') ?: getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? '')));
                $allowed = filter_var(getenv('ASE_ALLOW_MOCK_GATEWAY') ?: ($_ENV['ASE_ALLOW_MOCK_GATEWAY'] ?? 'false'), FILTER_VALIDATE_BOOLEAN);
                if ($env === 'production' && !$allowed) {
                    throw new \RuntimeException('The mock payment gateway is disabled in production.');
                }
                $autoApprove = (bool) ($credentials['auto_approve'] ?? true);
                return new MockAdapter($autoApprove);
            });
        }


        // Default Mercado Pago adapter
        if (!isset(self::$factories['mercadopago'])) {
            self::register('mercadopago', function (array $credentials): PaymentGatewayInterface {
                $accessToken   = $credentials['access_token']   ?? throw new \RuntimeException("MercadoPago credential 'access_token' missing.");
                $publicKey     = $credentials['public_key']     ?? throw new \RuntimeException("MercadoPago credential 'public_key' missing.");
                $webhookSecret = $credentials['webhook_secret'] ?? throw new \RuntimeException("MercadoPago credential 'webhook_secret' missing.");
                $sandbox       = (bool) ($credentials['sandbox'] ?? false);

                return new MercadoPagoAdapter($accessToken, $publicKey, $webhookSecret, $sandbox);
            });
        }


        // Default Alipay Global adapter
        if (!isset(self::$factories['alipay'])) {
            self::register('alipay', function (array $credentials): PaymentGatewayInterface {
                $clientId       = $credentials['client_id']         ?? throw new \RuntimeException("Alipay credential 'client_id' missing.");
                $privateKey     = $credentials['private_key']       ?? throw new \RuntimeException("Alipay credential 'private_key' missing.");
                $alipayPubKey   = $credentials['alipay_public_key'] ?? throw new \RuntimeException("Alipay credential 'alipay_public_key' missing.");
                $merchantId     = $credentials['merchant_id']       ?? throw new \RuntimeException("Alipay credential 'merchant_id' missing.");
                $sandbox        = (bool) ($credentials['sandbox'] ?? false);

                return new AlipayAdapter($clientId, $privateKey, $alipayPubKey, $merchantId, $sandbox);
            });
        }

        // Default Paystack adapter (webhooks are signed with the secret key)
        if (!isset(self::$factories['paystack'])) {
            self::register('paystack', function (array $credentials): PaymentGatewayInterface {
                $secretKey = $credentials['secret_key'] ?? throw new \RuntimeException("Paystack credential 'secret_key' missing.");
                $publicKey = $credentials['public_key'] ?? throw new \RuntimeException("Paystack credential 'public_key' missing.");

                return new PaystackAdapter((string) $secretKey, (string) $publicKey);
            });
        }

        // Default Razorpay adapter (Payment Links)
        if (!isset(self::$factories['razorpay'])) {
            self::register('razorpay', function (array $credentials): PaymentGatewayInterface {
                $keyId         = $credentials['key_id']         ?? throw new \RuntimeException("Razorpay credential 'key_id' missing.");
                $keySecret     = $credentials['key_secret']     ?? throw new \RuntimeException("Razorpay credential 'key_secret' missing.");
                $webhookSecret = $credentials['webhook_secret'] ?? throw new \RuntimeException("Razorpay credential 'webhook_secret' missing.");

                return new RazorpayAdapter((string) $keyId, (string) $keySecret, (string) $webhookSecret);
            });
        }

        // Default Authorize.net adapter (Accept Hosted; webhooks signed with the Signature Key)
        if (!isset(self::$factories['authorizenet'])) {
            self::register('authorizenet', fn (array $credentials): PaymentGatewayInterface => new AuthorizeNetAdapter(
                (string) ($credentials['api_login_id'] ?? throw new \RuntimeException("Authorize.net credential 'api_login_id' missing.")),
                (string) ($credentials['transaction_key'] ?? throw new \RuntimeException("Authorize.net credential 'transaction_key' missing.")),
                (string) ($credentials['signature_key'] ?? ''),
                filter_var($credentials['sandbox'] ?? false, FILTER_VALIDATE_BOOLEAN),
                (string) ($credentials['currency'] ?? ''),
            ));
        }

        self::$booted = true;
    }

    /**
     * Register a factory closure for a specific provider.
     * The closure must accept an array of credentials and return a PaymentGatewayInterface.
     */
    public static function register(string $provider, \Closure $factory): void
    {
        self::$factories[$provider] = $factory;
    }

    /**
     * Check if a factory is registered for the provider.
     */
    public static function has(string $provider): bool
    {
        self::boot();
        return isset(self::$factories[$provider]);
    }

    /**
     * Instantiate the adapter using the registered factory.
     */
    public static function make(string $provider, array $credentials): PaymentGatewayInterface
    {
        self::boot();

        if (!isset(self::$factories[$provider])) {
            throw new \RuntimeException("No adapter factory registered for provider: {$provider}");
        }

        $adapter = (self::$factories[$provider])($credentials);

        if (!$adapter instanceof PaymentGatewayInterface) {
            throw new \RuntimeException("Factory for '{$provider}' must return an instance of PaymentGatewayInterface.");
        }

        return $adapter;
    }

    /**
     * Reset the registry (useful for tests).
     */
    public static function reset(): void
    {
        self::$factories = [];
        self::$booted = false;
    }
}
