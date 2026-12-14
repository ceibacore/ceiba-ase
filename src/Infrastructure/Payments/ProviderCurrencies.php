<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments;

/**
 * Currencies each provider can charge (ISO 4217).
 *
 * A provider capability, not an account one: no adapter or credentials are needed to ask. Lists are conservative;
 * a merchant account may still restrict them further. `manual` and `mock` charge any currency.
 */
final class ProviderCurrencies
{
    private const ANY = ['manual', 'mock'];

    private const CURRENCIES = [
        'stripe' => 'USD AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BIF BMD BND BOB BRL BSD BWP BYN BZD CAD '
            . 'CDF CHF CLP CNY COP CRC CVE CZK DJF DKK DOP DZD EGP ETB EUR FJD FKP GBP GEL GIP GMD GNF GTQ GYD HKD HNL '
            . 'HTG HUF IDR ILS INR ISK JMD JPY KES KGS KHR KMF KRW KYD KZT LAK LBP LKR LRD LSL MAD MDL MGA MKD MMK MNT '
            . 'MOP MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR '
            . 'SBD SCR SEK SGD SHP SLE SOS SRD STD SZL THB TJS TOP TRY TTD TWD TZS UAH UGX UYU UZS VND VUV WST XAF XCD '
            . 'XCG XOF XPF YER ZAR ZMW',
        'paypal' => 'AUD BRL CAD CHF CNY CZK DKK EUR GBP HKD HUF ILS JPY MXN MYR NOK NZD PHP PLN SEK SGD THB TWD USD',
        'paystack' => 'NGN GHS ZAR KES USD',
        'mercadopago' => 'ARS BRL CLP COP MXN PEN UYU',
        'razorpay' => 'INR',
        'alipay' => 'CNY',
        // One currency per account (checked against the account at checkout).
        'authorizenet' => 'USD CAD GBP EUR CHF DKK NOK PLN SEK AUD NZD',
    ];

    public static function supports(string $provider, string $currency): bool
    {
        $provider = strtolower(trim($provider));
        if (in_array($provider, self::ANY, true)) {
            return true;
        }

        return in_array(strtoupper(trim($currency)), self::for($provider) ?? [], true);
    }

    /** @return list<string>|null The provider's currencies; null when it charges any currency; [] when unknown. */
    public static function for(string $provider): ?array
    {
        $provider = strtolower(trim($provider));
        if (in_array($provider, self::ANY, true)) {
            return null;
        }

        return isset(self::CURRENCIES[$provider]) ? explode(' ', self::CURRENCIES[$provider]) : [];
    }
}
