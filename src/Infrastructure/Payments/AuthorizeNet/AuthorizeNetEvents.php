<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\AuthorizeNet;

/**
 * Maps Authorize.net webhooks to ceiba-ase actions. The webhook only carries the transaction
 * id: every event is checked against getTransactionDetails before anything is applied.
 *
 * - authcapture.created / fraud.approved, captured → INITIAL_PAYMENT
 * - fraud.declined                                 → PAYMENT_FAILED
 * - refund.created                                 → REFUND_PROCESSED (refTransId = the charge)
 * - void.created, transaction voided               → REFUND_PROCESSED (full)
 * - declined, held for review, anything else       → UNKNOWN (acknowledged, nothing applied)
 *
 * Accounts operate one currency: transactions carry none, so the account currency is used.
 */
final class AuthorizeNetEvents
{
    public const PREFIX = 'net.authorize.payment.';
    public const CAPTURED = ['capturedPendingSettlement', 'settledSuccessfully'];

    private function __construct() {}

    /** @return array{action: string, external_id: string, data: array} */
    public static function normalize(array $event, AuthorizeNetClient $api, string $currency): array
    {
        $type = (string) ($event['eventType'] ?? '');
        $transId = (string) ($event['payload']['id'] ?? '');
        $externalId = sprintf('authorizenet:%s:%s', $type !== '' ? $type : 'unknown', $transId !== '' ? $transId : hash('sha256', json_encode($event) ?: ''));
        $unknown = ['action' => 'UNKNOWN', 'external_id' => $externalId, 'data' => ['raw_payload' => $event]];
        $short = str_starts_with($type, self::PREFIX) ? substr($type, strlen(self::PREFIX)) : '';
        if (!in_array($short, ['authcapture.created', 'fraud.approved', 'fraud.declined', 'refund.created', 'void.created'], true)) {
            return $unknown;
        }
        if (!AuthorizeNetSignature::isTransactionId($transId)) {
            throw new \UnexpectedValueException('Authorize.net event without a valid transaction id.');
        }

        $transaction = self::details($api, $transId);
        $data = match ($short) {
            'authcapture.created', 'fraud.approved' => self::isCaptured($transaction) ? ['INITIAL_PAYMENT', self::paymentData($transaction, $currency, $event)] : null,
            'fraud.declined' => ['PAYMENT_FAILED', self::references($transaction) + ['raw_payload' => $event]],
            'refund.created' => self::refund($api, $transaction, $currency, $event),
            'void.created' => self::void($transaction, $currency, $event),
        };

        return $data === null ? $unknown : ['action' => $data[0], 'external_id' => $externalId, 'data' => $data[1]];
    }

    /** getTransactionDetails → the `transaction` object. */
    public static function details(AuthorizeNetClient $api, string $transId): array
    {
        if (!AuthorizeNetSignature::isTransactionId($transId)) {
            throw new \InvalidArgumentException('Authorize.net: invalid transaction id');
        }
        $transaction = $api->call('getTransactionDetailsRequest', ['transId' => $transId])['transaction'] ?? null;
        if (!is_array($transaction) || (string) ($transaction['transId'] ?? '') !== $transId) {
            throw new AuthorizeNetException("Authorize.net: no details for transaction {$transId}.");
        }

        return $transaction;
    }

    public static function isCaptured(array $transaction): bool
    {
        return in_array((string) ($transaction['transactionStatus'] ?? ''), self::CAPTURED, true)
            && (int) ($transaction['responseCode'] ?? 0) === 1;
    }

    /** INITIAL_PAYMENT data of a captured charge (webhook or lookup). */
    public static function paymentData(array $transaction, string $currency, array $raw): array
    {
        return self::references($transaction) + [
            'amount' => self::amount($transaction),
            'currency' => strtoupper($currency),
            'raw_payload' => $raw,
        ];
    }

    /** Charged amount: settled amount once settled, the authorized amount before. */
    public static function amount(array $transaction): float
    {
        $settled = (float) ($transaction['settleAmount'] ?? 0);

        return $settled > 0 ? $settled : (float) ($transaction['authAmount'] ?? 0);
    }

    private static function references(array $transaction): array
    {
        return [
            'external_subscription_id' => (string) ($transaction['order']['invoiceNumber'] ?? ''),
            'external_transaction_id' => (string) ($transaction['transId'] ?? ''),
        ];
    }

    private static function refund(AuthorizeNetClient $api, array $refund, string $currency, array $event): ?array
    {
        $chargeId = (string) ($refund['refTransId'] ?? '');
        if (($refund['transactionType'] ?? '') !== 'refundTransaction' || (int) ($refund['responseCode'] ?? 0) !== 1 || $chargeId === '') {
            return null;
        }
        $charge = self::details($api, $chargeId);
        $amount = self::amount($refund);

        return ['REFUND_PROCESSED', [
            'external_transaction_id' => $chargeId,
            'external_refund_id' => 'authorizenet:refund:' . $refund['transId'],
            'amount' => $amount,
            'currency' => strtoupper($currency),
            'full_refund' => $amount >= self::amount($charge),
            'raw_payload' => $event,
        ]];
    }

    private static function void(array $transaction, string $currency, array $event): ?array
    {
        if (($transaction['transactionStatus'] ?? '') !== 'voided') {
            return null;
        }

        return ['REFUND_PROCESSED', [
            'external_transaction_id' => (string) $transaction['transId'],
            'external_refund_id' => 'authorizenet:void:' . $transaction['transId'],
            'amount' => (float) ($transaction['authAmount'] ?? 0),
            'currency' => strtoupper($currency),
            'full_refund' => true,
            'raw_payload' => $event,
        ]];
    }
}
