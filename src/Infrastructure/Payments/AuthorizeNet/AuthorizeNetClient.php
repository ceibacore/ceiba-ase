<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\AuthorizeNet;

use CeibaAse\Infrastructure\Http\HttpClientFactory;

/**
 * Authorize.net JSON API (one endpoint, the request name is the root key).
 *
 * The API is XML underneath: element order follows the schema, so callers build bodies in
 * schema order. Responses may start with a UTF-8 BOM, removed before decoding.
 */
final class AuthorizeNetClient
{
    public const SANDBOX_URL = 'https://apitest.authorize.net/xml/v1/request.api';
    public const LIVE_URL = 'https://api.authorize.net/xml/v1/request.api';
    public const SANDBOX_REST = 'https://apitest.authorize.net/rest/v1/';
    public const LIVE_REST = 'https://api.authorize.net/rest/v1/';
    public const SANDBOX_FORM = 'https://test.authorize.net/payment/payment';
    public const LIVE_FORM = 'https://accept.authorize.net/payment/payment';

    public function __construct(
        private readonly string $loginId,
        private readonly string $transactionKey,
        private readonly bool $sandbox,
    ) {
        if (trim($loginId) === '' || trim($transactionKey) === '') {
            throw new \RuntimeException("Authorize.net credentials 'api_login_id' and 'transaction_key' are required.");
        }
    }

    public function sandbox(): bool
    {
        return $this->sandbox;
    }

    public function formUrl(): string
    {
        return $this->sandbox ? self::SANDBOX_FORM : self::LIVE_FORM;
    }

    /**
     * Sends {$request: {merchantAuthentication, ...$body}} and returns the decoded response.
     *
     * @throws AuthorizeNetException when the API answers resultCode=Error or an unreadable body.
     */
    public function call(string $request, array $body = []): array
    {
        $payload = [$request => ['merchantAuthentication' => [
            'name' => $this->loginId,
            'transactionKey' => $this->transactionKey,
        ]] + $body];

        $response = HttpClientFactory::create(['http_errors' => false, 'timeout' => 30])
            ->request('POST', $this->sandbox ? self::SANDBOX_URL : self::LIVE_URL, [
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'body' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
        $decoded = self::decode((string) $response->getBody());
        if ($response->getStatusCode() >= 300 || $decoded === null) {
            throw new AuthorizeNetException(sprintf('Authorize.net %s failed (HTTP %d).', $request, $response->getStatusCode()));
        }
        if (($decoded['messages']['resultCode'] ?? '') !== 'Ok') {
            [$code, $text] = self::firstError($decoded);
            throw new AuthorizeNetException(sprintf('Authorize.net %s: %s %s', $request, $code, $text), $code, $decoded);
        }

        return $decoded;
    }

    /** REST webhooks API (Basic auth with the same credentials). Returns the decoded JSON (or []). */
    public function rest(string $method, string $path, ?array $json = null): array
    {
        $options = ['headers' => [
            'Authorization' => 'Basic ' . base64_encode($this->loginId . ':' . $this->transactionKey),
            'Accept' => 'application/json',
        ]];
        if ($json !== null) {
            $options['json'] = $json;
        }
        $response = HttpClientFactory::create(['http_errors' => false, 'timeout' => 30])
            ->request($method, ($this->sandbox ? self::SANDBOX_REST : self::LIVE_REST) . ltrim($path, '/'), $options);
        $decoded = self::decode((string) $response->getBody()) ?? [];
        if ($response->getStatusCode() >= 300) {
            $reason = (string) ($decoded['reason'] ?? ($decoded['message'] ?? ''));
            throw new AuthorizeNetException(sprintf('Authorize.net %s %s failed (HTTP %d)%s', $method, strtok($path, '?'),
                $response->getStatusCode(), $reason !== '' ? ": {$reason}" : ''));
        }

        return $decoded;
    }

    /** JSON body without the BOM the API sometimes prepends, or null. */
    public static function decode(string $body): ?array
    {
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @return array{0: string, 1: string} code and text of the most specific error. */
    public static function firstError(array $response): array
    {
        $error = $response['transactionResponse']['errors'][0] ?? null;
        if (is_array($error)) {
            return [(string) ($error['errorCode'] ?? ''), (string) ($error['errorText'] ?? '')];
        }
        $message = $response['messages']['message'][0] ?? [];

        return [(string) ($message['code'] ?? ''), (string) ($message['text'] ?? 'unknown error')];
    }
}
