<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\Payments\AuthorizeNet;

/** Void vs refund, lookup by invoice number and webhook registration. */
final class AuthorizeNetRefundLookupTest extends AuthorizeNetTestCase
{
    private function transactionOk(string $transId): \GuzzleHttp\Psr7\Response
    {
        return $this->ok(['transactionResponse' => ['responseCode' => '1', 'transId' => $transId]]);
    }

    public function testUnsettledChargeIsVoidedOnlyInFull(): void
    {
        $this->http->append($this->details('6001', 'capturedPendingSettlement', 49.99), $this->transactionOk('6001'));
        $result = $this->adapter()->refund('6001', 49.99, 'requested');
        $this->assertSame(['status' => 'success', 'external_refund_id' => 'authorizenet:void:6001'], $result);
        $this->assertSame(['transactionType' => 'voidTransaction', 'refTransId' => '6001'], $this->sentBody(1)['createTransactionRequest']['transactionRequest']);

        $this->http->append($this->details('6001', 'capturedPendingSettlement', 49.99));
        $partial = $this->adapter()->refund('6001', 10.00, 'requested');
        $this->assertSame('failed', $partial['status']);
        $this->assertStringContainsString('espera a la liquidación', $partial['error']);
        $this->assertCount(3, $this->sent, 'No void attempted for a partial amount');
    }

    public function testSettledChargeIsRefundedWithTheLastFourDigits(): void
    {
        $this->http->append($this->details('6001', 'settledSuccessfully', 49.99), $this->transactionOk('7001'));
        $result = $this->adapter()->refund('6001', 20.00, 'requested');

        $this->assertSame(['status' => 'success', 'external_refund_id' => 'authorizenet:refund:7001'], $result);
        $request = $this->sentBody(1)['createTransactionRequest']['transactionRequest'];
        $this->assertSame(['transactionType', 'amount', 'payment', 'refTransId'], array_keys($request));
        $this->assertSame(['refundTransaction', '20.00', '1111', 'XXXX', '6001'], [$request['transactionType'], $request['amount'],
            $request['payment']['creditCard']['cardNumber'], $request['payment']['creditCard']['expirationDate'], $request['refTransId']]);
    }

    public function testRejectedOrImpossibleRefundsFail(): void
    {
        $this->http->append($this->details('6001', 'settledSuccessfully'), $this->ok(['transactionResponse' => [
            'responseCode' => '3', 'errors' => [['errorCode' => '55', 'errorText' => 'The sum of credits exceeds the original amount.']]]]));
        $this->assertStringContainsString('55 The sum', $this->adapter()->refund('6001', 20.00, 'r')['error']);

        $this->http->append($this->details('6001', 'declined'));
        $this->assertSame('failed', $this->adapter()->refund('6001', 20.00, 'r')['status']);
        $this->assertSame('failed', $this->adapter()->refund('../x', 20.00, 'r')['status']);
    }

    public function testVerifyFindsTheInvoiceAmongUnsettledTransactions(): void
    {
        $this->http->append(
            $this->ok(['transactions' => [
                ['transId' => '5999', 'invoiceNumber' => 'AN0011223344556677', 'transactionStatus' => 'declined'],
                ['transId' => '6001', 'invoiceNumber' => 'AN0011223344556677', 'transactionStatus' => 'capturedPendingSettlement'],
                ['transId' => '6002', 'invoiceNumber' => 'ANOTHER'],
            ]]),
            $this->details('5999', 'declined', 49.99, ['responseCode' => 2]),
            $this->details('6001', 'capturedPendingSettlement', 49.99),
        );
        $result = $this->adapter()->verifyTransaction('AN0011223344556677');

        $this->assertSame(['INITIAL_PAYMENT', '6001', 49.99, 'USD'], [$result['action'], $result['external_transaction_id'], $result['amount'], $result['currency']]);
    }

    public function testVerifyLooksInRecentBatchesAndReportsMissingInvoices(): void
    {
        $this->http->append(
            $this->ok(),
            $this->ok(['batchList' => [['batchId' => '880']]]),
            $this->ok(['transactions' => [['transId' => '6001', 'invoiceNumber' => 'AN0011223344556677']]]),
            $this->details('6001', 'settledSuccessfully'),
        );
        $this->assertSame('INITIAL_PAYMENT', $this->adapter()->verifyTransaction('AN0011223344556677')['action']);
        $this->assertSame('880', $this->sentBody(2)['getTransactionListRequest']['batchId']);

        $this->http->append($this->ok(), $this->ok());
        $this->assertSame(['action' => 'IGNORED', 'status' => 'not_found'], $this->adapter()->verifyTransaction('AN0011223344556677'));
    }

    public function testWebhookIsCreatedOrReactivated(): void
    {
        $url = 'https://academy.test/webhooks/marketplace/academy/authorizenet';
        $events = ['net.authorize.payment.authcapture.created'];
        $this->http->append(new \GuzzleHttp\Psr7\Response(200, [], '[]'), new \GuzzleHttp\Psr7\Response(200, [], '{"webhookId":"w1"}'));
        $this->assertSame('created', $this->adapter()->registerWebhook($url, $events)['status']);
        $this->assertSame('Basic ' . base64_encode(self::LOGIN . ':' . self::KEY), $this->sent[0]['request']->getHeaderLine('Authorization'));
        $this->assertSame('https://apitest.authorize.net/rest/v1/webhooks', (string) $this->sent[1]['request']->getUri());

        $existing = json_encode([['webhookId' => 'w1', 'url' => $url, 'status' => 'inactive', 'eventTypes' => $events]]);
        $this->http->append(new \GuzzleHttp\Psr7\Response(200, [], $existing), new \GuzzleHttp\Psr7\Response(200, [], '{}'));
        $this->assertSame('updated', $this->adapter()->registerWebhook($url, $events)['status']);
        $this->assertSame('PUT', $this->sent[3]['request']->getMethod());
        $this->assertSame('active', json_decode((string) $this->sent[3]['request']->getBody(), true)['status']);

        $this->http->append(new \GuzzleHttp\Psr7\Response(401, [], '{"reason":"Unauthorized"}'));
        $failed = $this->adapter()->registerWebhook($url, $events);
        $this->assertSame([false, 'failed'], [$failed['ok'], $failed['status']]);
    }
}
