<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Infrastructure\Payments;

use CeibaAse\Infrastructure\Payments\ProviderCurrencies;
use PHPUnit\Framework\TestCase;

final class ProviderCurrenciesTest extends TestCase
{
    public function test_each_provider_accepts_its_currencies_and_rejects_others(): void
    {
        $this->assertTrue(ProviderCurrencies::supports('stripe', 'COP'));
        $this->assertTrue(ProviderCurrencies::supports('paypal', 'USD'));
        $this->assertFalse(ProviderCurrencies::supports('paypal', 'COP'));
        $this->assertTrue(ProviderCurrencies::supports('mercadopago', 'COP'));
        $this->assertFalse(ProviderCurrencies::supports('mercadopago', 'USD'));
        $this->assertTrue(ProviderCurrencies::supports('paystack', 'NGN'));
        $this->assertTrue(ProviderCurrencies::supports('razorpay', 'INR'));
        $this->assertFalse(ProviderCurrencies::supports('alipay', 'USD'));
    }

    public function test_input_is_normalised(): void
    {
        $this->assertTrue(ProviderCurrencies::supports(' PayPal ', ' usd '));
    }

    public function test_unknown_providers_charge_nothing(): void
    {
        $this->assertFalse(ProviderCurrencies::supports('acme', 'USD'));
        $this->assertSame([], ProviderCurrencies::for('acme'));
    }

    public function test_manual_and_mock_charge_any_currency(): void
    {
        $this->assertTrue(ProviderCurrencies::supports('manual', 'XYZ'));
        $this->assertTrue(ProviderCurrencies::supports('mock', 'COP'));
        $this->assertNull(ProviderCurrencies::for('manual'));
    }

    public function test_lists_hold_unique_iso_codes(): void
    {
        foreach (['stripe', 'paypal', 'paystack', 'mercadopago', 'razorpay', 'alipay'] as $provider) {
            $codes = ProviderCurrencies::for($provider);
            $this->assertNotEmpty($codes, $provider);
            $this->assertSame($codes, array_values(array_unique($codes)), $provider);
            foreach ($codes as $code) {
                $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $code, $provider);
            }
        }
    }
}
