<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Http;

/**
 * Checkout URL of gateways that cannot be opened with a plain redirect (a form POST with a
 * short-lived token): the host serves a page that asks ceiba-ase for a fresh form.
 *
 *   CheckoutUrls::resolveUsing(fn (string $provider, string $paymentId, ?string $accountRef,
 *       string $successUrl, string $cancelUrl) => …);
 *
 * The page needs the payment's return URLs to build the form: the host carries them in its
 * own (signed) URL.
 */
final class CheckoutUrls
{
    /** @var (callable(string, string, ?string, string, string): ?string)|null */
    private static $resolver = null;

    private function __construct() {}

    /** @param (callable(string, string, ?string, string, string): ?string)|null $resolver */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * Absolute http(s) URL of the host's bridge page (a signed query is allowed).
     *
     * @throws \RuntimeException when the host gave none or an unusable one.
     */
    public static function for(string $provider, string $paymentId, ?string $accountRef = null, string $successUrl = '', string $cancelUrl = ''): string
    {
        $url = self::$resolver === null ? null : (self::$resolver)($provider, $paymentId, $accountRef, $successUrl, $cancelUrl);
        if ($url === null || $url === '') {
            throw new \RuntimeException("No checkout page configured for {$provider}: call CheckoutUrls::resolveUsing().");
        }
        $parts = parse_url((string) $url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])
            || isset($parts['fragment']) || isset($parts['user']) || !str_starts_with($parts['path'] ?? '', '/')) {
            throw new \RuntimeException("Invalid checkout URL for {$provider}: absolute http(s) URL expected.");
        }

        return (string) $url;
    }
}
