<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\AuthorizeNet;

/** Credential check and the single currency an Authorize.net account operates. */
final class AuthorizeNetAccount
{
    private function __construct() {}

    /** @return array{ok: bool, livemode: ?bool, message: string, currency?: string} */
    public static function probe(AuthorizeNetClient $api, string $signatureKey): array
    {
        try {
            $api->call('authenticateTestRequest');
        } catch (AuthorizeNetException $e) {
            $message = $e->apiCode === 'E00007'
                ? ($api->sandbox()
                    ? 'Authorize.net: credenciales no válidas para sandbox. ¿Son de producción? Desmarca «Sandbox».'
                    : 'Authorize.net: credenciales no válidas para producción. Si son de sandbox, marca «Sandbox».')
                : $e->getMessage();
            return ['ok' => false, 'livemode' => null, 'message' => $message];
        } catch (\Throwable $e) {
            return ['ok' => false, 'livemode' => null, 'message' => $e->getMessage()];
        }
        if (!AuthorizeNetSignature::isSignatureKey($signatureKey)) {
            return ['ok' => false, 'livemode' => !$api->sandbox(),
                'message' => 'Authorize.net: la Signature Key debe tener 128 caracteres hexadecimales.'];
        }
        try {
            $currencies = self::currencies($api);
        } catch (\Throwable $e) {
            return ['ok' => false, 'livemode' => !$api->sandbox(), 'message' => $e->getMessage()];
        }
        if (count($currencies) !== 1) {
            return ['ok' => false, 'livemode' => !$api->sandbox(),
                'message' => 'Authorize.net: no se pudo leer la moneda única de la cuenta.'];
        }

        return [
            'ok' => true, 'livemode' => !$api->sandbox(), 'currency' => $currencies[0],
            'message' => sprintf('Authorize.net: credenciales válidas (%s, moneda %s).', $api->sandbox() ? 'sandbox' : 'producción', $currencies[0]),
        ];
    }

    /** The configured currency (saved by the credential check), or the account's own from the API. */
    public static function currency(AuthorizeNetClient $api, string $configured): string
    {
        $configured = strtoupper(trim($configured));
        if (preg_match('/^[A-Z]{3}$/D', $configured)) {
            return $configured;
        }
        $currencies = self::currencies($api);
        if (count($currencies) !== 1) {
            throw new AuthorizeNetException('Authorize.net: the account currency is unknown; test the credentials again.');
        }

        return $currencies[0];
    }

    /** getMerchantDetails → ISO codes (`currencies` as a list or as {currency: [...]}). @return list<string> */
    public static function currencies(AuthorizeNetClient $api): array
    {
        $raw = $api->call('getMerchantDetailsRequest')['currencies'] ?? [];
        $raw = is_array($raw) && array_key_exists('currency', $raw) ? (array) $raw['currency'] : (array) $raw;

        return array_values(array_unique(array_filter(array_map(fn ($c) => strtoupper(trim((string) $c)), $raw),
            fn (string $c) => (bool) preg_match('/^[A-Z]{3}$/D', $c))));
    }
}
