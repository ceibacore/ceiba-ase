<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\Payments\AuthorizeNet;

use CeibaAse\Infrastructure\Customers\CustomerContacts;
use CeibaAse\Infrastructure\Http\CheckoutUrls;
use CeibaAse\Infrastructure\Http\HttpClientFactory;
use CeibaAse\Infrastructure\Payments\AuthorizeNetAdapter;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** Authorize.net responses are mocked at the Guzzle handler (ceiba-ase does not use Laravel's Http). */
abstract class AuthorizeNetTestCase extends TestCase
{
    protected const LOGIN = 'login7abc';
    protected const KEY = '0123456789ABCDEF';
    protected const SIGNATURE = 'A1B2C3D4E5F60718293A4B5C6D7E8F90A1B2C3D4E5F60718293A4B5C6D7E8F90A1B2C3D4E5F60718293A4B5C6D7E8F90A1B2C3D4E5F60718293A4B5C6D7E8F90';

    protected MockHandler $http;
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    protected array $sent = [];
    private ?string $previousLog = null;

    protected function setUp(): void
    {
        $this->http = new MockHandler();
        $stack = HandlerStack::create($this->http);
        $stack->push(Middleware::history($this->sent));
        HttpClientFactory::useHandler($stack);
        CustomerContacts::resolveUsing(fn (string $id) => ['email' => "{$id}@students.test", 'name' => 'Student']);
        CheckoutUrls::resolveUsing(fn (string $provider, string $id, ?string $account, string $ok, string $back) =>
            "https://academy.test/marketplace/pay/{$id}/card?ok=" . rawurlencode($ok) . '&back=' . rawurlencode($back) . '&signature=abc');
        $this->previousLog = ini_set('error_log', '/dev/null') ?: null;
    }

    protected function tearDown(): void
    {
        HttpClientFactory::useHandler(null);
        CustomerContacts::resolveUsing(null);
        CheckoutUrls::resolveUsing(null);
        ini_set('error_log', (string) $this->previousLog);
    }

    protected function adapter(string $currency = 'USD', bool $sandbox = true): AuthorizeNetAdapter
    {
        return new AuthorizeNetAdapter(self::LOGIN, self::KEY, self::SIGNATURE, $sandbox, $currency);
    }

    /** API answer with resultCode Ok (optionally prefixed with the BOM the API sometimes sends). */
    protected function ok(array $body = [], bool $bom = false): Response
    {
        $json = json_encode($body + ['messages' => ['resultCode' => 'Ok', 'message' => [['code' => 'I00001', 'text' => 'Successful.']]]]);

        return new Response(200, ['Content-Type' => 'application/json'], ($bom ? "\xEF\xBB\xBF" : '') . $json);
    }

    protected function error(string $code, string $text = 'Error.'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'],
            json_encode(['messages' => ['resultCode' => 'Error', 'message' => [['code' => $code, 'text' => $text]]]]));
    }

    protected function details(string $transId, string $status, float $amount = 49.99, array $extra = []): Response
    {
        return $this->ok(['transaction' => $extra + [
            'transId' => $transId, 'transactionType' => 'authCaptureTransaction', 'transactionStatus' => $status,
            'responseCode' => 1, 'authAmount' => $amount, 'settleAmount' => $amount,
            'order' => ['invoiceNumber' => 'AN0011223344556677'], 'payment' => ['creditCard' => ['cardNumber' => 'XXXX1111']],
        ]]);
    }

    /** Decoded JSON body of the request number $index. */
    protected function sentBody(int $index): array
    {
        return json_decode((string) $this->sent[$index]['request']->getBody(), true);
    }

    protected function signed(array $event, string $key = self::SIGNATURE, bool $lower = false): array
    {
        $raw = json_encode($event);
        $hex = hash_hmac('sha512', $raw, $key);

        return [$raw, ['X-ANET-Signature' => ['sha512=' . ($lower ? $hex : strtoupper($hex))], 'X-RAW-BODY' => $raw]];
    }

    protected function event(string $type, string $transId): array
    {
        return ['notificationId' => 'n-' . $transId, 'eventType' => 'net.authorize.payment.' . $type,
            'eventDate' => '2026-12-14T10:00:00Z', 'webhookId' => 'wh-1',
            'payload' => ['responseCode' => 1, 'authAmount' => 49.99, 'entityName' => 'transaction', 'id' => $transId]];
    }
}
