<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\AuthorizeNet;

use CeibaAse\Infrastructure\Http\RequestHeaders;

/**
 * Authorize.net signs each webhook with X-ANET-Signature: "sha512=<HEX>", the HMAC-SHA512 of
 * the exact raw body keyed with the account's Signature Key. The HEX is compared case-blind.
 */
final class AuthorizeNetSignature
{
    private function __construct() {}

    /** @throws \InvalidArgumentException when the webhook must be rejected. */
    public static function verify(string $rawBody, array $headers, string $signatureKey): void
    {
        if (!self::isSignatureKey($signatureKey)) {
            throw new \InvalidArgumentException('Authorize.net: signature key is not configured');
        }
        $header = trim(RequestHeaders::get($headers, 'x-anet-signature'));
        if (!preg_match('/^sha512=([A-Fa-f0-9]{128})$/D', $header, $match)) {
            throw new \InvalidArgumentException('Authorize.net: missing or malformed X-ANET-Signature header');
        }
        $expected = strtoupper(hash_hmac('sha512', $rawBody, $signatureKey));
        if ($rawBody === '' || !hash_equals($expected, strtoupper($match[1]))) {
            throw new \InvalidArgumentException('Authorize.net webhook signature verification failed');
        }
    }

    /** A Signature Key is 128 hexadecimal characters. */
    public static function isSignatureKey(string $key): bool
    {
        return (bool) preg_match('/^[A-Fa-f0-9]{128}$/D', $key);
    }

    /** Transaction ids are numeric. */
    public static function isTransactionId(string $id): bool
    {
        return (bool) preg_match('/^[0-9]{1,30}$/D', $id);
    }
}
