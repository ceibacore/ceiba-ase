<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Unit\Payments\AuthorizeNet;

use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetSignature;
use CeibaAse\WebhookManagement\Domain\WebhookSignatureException;
use CeibaAse\WebhookManagement\Infrastructure\Adapters\AuthorizeNetWebhookAdapter;

/** Signature (D-PG5) and the event map: every event is checked against the transaction details. */
final class AuthorizeNetWebhookTest extends AuthorizeNetTestCase
{
    private function parse(array $event, ?array $headers = null, string $key = self::SIGNATURE): \CeibaAse\WebhookManagement\Domain\WebhookEvent
    {
        [$raw, $signed] = $this->signed($event);

        return (new AuthorizeNetWebhookAdapter())->parse($raw, $headers ?? $signed, [
            'api_login_id' => self::LOGIN, 'transaction_key' => self::KEY, 'signature_key' => $key, 'sandbox' => true, 'currency' => 'USD',
        ]);
    }

    public function testSignatureIsCheckedCaseBlindOverTheRawBody(): void
    {
        [$raw, $headers] = $this->signed(['a' => 1], lower: true);
        AuthorizeNetSignature::verify($raw, $headers, self::SIGNATURE);
        $this->addToAssertionCount(1);

        foreach ([
            'missing' => [],
            'no prefix' => ['X-ANET-Signature' => [strtoupper(hash_hmac('sha512', $raw, self::SIGNATURE))]],
            'other key' => $this->signed(['a' => 1], str_repeat('F', 128))[1],
            'other body' => $this->signed(['a' => 2])[1],
        ] as $case => $bad) {
            try {
                AuthorizeNetSignature::verify($raw, $bad, self::SIGNATURE);
                $this->fail("Accepted a webhook with {$case} signature");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUnsignedOrUnconfiguredWebhooksAreRejectedBeforeAnyApiCall(): void
    {
        try {
            $this->parse($this->event('authcapture.created', '6001'), ['X-ANET-Signature' => ['sha512=' . str_repeat('0', 128)]]);
            $this->fail('Forged signature accepted');
        } catch (WebhookSignatureException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->parse($this->event('authcapture.created', '6001'), key: '');
            $this->fail('Accepted without a configured signature key');
        } catch (WebhookSignatureException) {
            $this->addToAssertionCount(1);
        }
        $this->assertCount(0, $this->sent);
    }

    public function testCapturedChargeIsAPaymentWithAmountFromTheDetails(): void
    {
        $this->http->append($this->details('6001', 'capturedPendingSettlement', 49.99));
        $event = $this->parse($this->event('authcapture.created', '6001'));

        $this->assertSame(['INITIAL_PAYMENT', 'authorizenet:net.authorize.payment.authcapture.created:6001'], [$event->action, $event->externalId]);
        $this->assertSame(['AN0011223344556677', '6001', 49.99, 'USD'], [$event->data['external_subscription_id'],
            $event->data['external_transaction_id'], $event->data['amount'], $event->data['currency']]);
        $this->assertSame('6001', $this->sentBody(0)['getTransactionDetailsRequest']['transId']);
    }

    public function testDeclinedAndHeldChargesApplyNothing(): void
    {
        $this->http->append($this->details('6002', 'declined', 49.99, ['responseCode' => 2]));
        $this->assertSame('UNKNOWN', $this->parse($this->event('authcapture.created', '6002'))->action);

        $this->http->append($this->details('6003', 'FDSPendingReview', 49.99, ['responseCode' => 4]));
        $this->assertSame('UNKNOWN', $this->parse($this->event('authcapture.created', '6003'))->action);

        $this->assertSame('UNKNOWN', $this->parse($this->event('fraud.held', '6003'))->action, 'Held: waits for the review');
        $this->assertCount(2, $this->sent);
    }

    public function testFraudReviewOutcomes(): void
    {
        $this->http->append($this->details('6004', 'capturedPendingSettlement'));
        $this->assertSame('INITIAL_PAYMENT', $this->parse($this->event('fraud.approved', '6004'))->action);

        $this->http->append($this->details('6005', 'declined', 49.99, ['responseCode' => 2]));
        $failed = $this->parse($this->event('fraud.declined', '6005'));
        $this->assertSame(['PAYMENT_FAILED', 'AN0011223344556677'], [$failed->action, $failed->data['external_subscription_id']]);
    }

    public function testRefundPointsAtTheChargeAndSaysWhetherItIsFull(): void
    {
        $this->http->append(
            $this->details('7001', 'refundSettledSuccessfully', 20.00, ['transactionType' => 'refundTransaction', 'refTransId' => '6001']),
            $this->details('6001', 'settledSuccessfully', 49.99),
        );
        $event = $this->parse($this->event('refund.created', '7001'));

        $this->assertSame(['REFUND_PROCESSED', '6001', 'authorizenet:refund:7001', 20.0, false],
            [$event->action, $event->data['external_transaction_id'], $event->data['external_refund_id'], $event->data['amount'], $event->data['full_refund']]);
    }

    public function testVoidIsAFullRefundOfTheSameTransaction(): void
    {
        $this->http->append($this->details('6001', 'voided', 49.99));
        $event = $this->parse($this->event('void.created', '6001'));

        $this->assertSame(['REFUND_PROCESSED', '6001', 'authorizenet:void:6001', true],
            [$event->action, $event->data['external_transaction_id'], $event->data['external_refund_id'], $event->data['full_refund']]);
    }

    public function testOtherEventsAndBadIdsAreNotApplied(): void
    {
        $this->assertSame('UNKNOWN', $this->parse(['eventType' => 'net.authorize.customer.created', 'payload' => ['id' => '1']])->action);
        $this->assertCount(0, $this->sent);

        $this->expectException(\UnexpectedValueException::class);
        $this->parse($this->event('authcapture.created', '../6001'));
    }
}
