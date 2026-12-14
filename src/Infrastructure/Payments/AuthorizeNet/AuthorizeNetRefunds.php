<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\AuthorizeNet;

use CeibaAse\Domain\ValueObjects\MinorUnits;

/**
 * Refunds a charge. Before settlement only a full void is possible; after settlement a linked
 * refund (total or partial, up to 180 days) needs the card's last four digits, which the
 * transaction details give masked (XXXX1111).
 *
 * Refund ids use the webhook's format, so the later webhook is not applied twice.
 */
final class AuthorizeNetRefunds
{
    private function __construct() {}

    /** @return array{status: 'success'|'failed', external_refund_id?: string, error?: string} */
    public static function refund(AuthorizeNetClient $api, string $transId, float $amount, string $currency): array
    {
        try {
            $charge = AuthorizeNetEvents::details($api, $transId);
            $status = (string) ($charge['transactionStatus'] ?? '');
            $chargedMinor = MinorUnits::toMinor(AuthorizeNetEvents::amount($charge), $currency);
            $refundMinor = MinorUnits::toMinor($amount, $currency);
            if ($refundMinor <= 0 || $refundMinor > $chargedMinor) {
                return ['status' => 'failed', 'error' => 'Authorize.net: invalid refund amount.'];
            }

            if ($status === 'capturedPendingSettlement') {
                if ($refundMinor < $chargedMinor) {
                    return ['status' => 'failed', 'error' => 'Authorize.net: el cargo aún no está liquidado; solo se puede anular completo. '
                        . 'Para un reembolso parcial espera a la liquidación (normalmente 24 h).'];
                }
                self::transaction($api, ['transactionType' => 'voidTransaction', 'refTransId' => $transId]);

                return ['status' => 'success', 'external_refund_id' => 'authorizenet:void:' . $transId];
            }
            if ($status !== 'settledSuccessfully') {
                return ['status' => 'failed', 'error' => "Authorize.net: transaction is {$status}; not refundable."];
            }

            $last4 = substr(preg_replace('/\D/', '', (string) ($charge['payment']['creditCard']['cardNumber'] ?? '')) ?? '', -4);
            if (strlen($last4) !== 4) {
                return ['status' => 'failed', 'error' => 'Authorize.net: only card payments can be refunded here.'];
            }
            // Schema order: transactionType, amount, payment, refTransId.
            $response = self::transaction($api, [
                'transactionType' => 'refundTransaction',
                'amount' => number_format(MinorUnits::fromMinor($refundMinor, $currency), MinorUnits::exponent($currency), '.', ''),
                'payment' => ['creditCard' => ['cardNumber' => $last4, 'expirationDate' => 'XXXX']],
                'refTransId' => $transId,
            ]);
            $refundId = (string) ($response['transactionResponse']['transId'] ?? '');
            if (!AuthorizeNetSignature::isTransactionId($refundId) || $refundId === '0') {
                return ['status' => 'failed', 'error' => 'Authorize.net returned no refund transaction.'];
            }

            return ['status' => 'success', 'external_refund_id' => 'authorizenet:refund:' . $refundId];
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    /** createTransactionRequest; fails unless the transaction itself was approved (responseCode 1). */
    private static function transaction(AuthorizeNetClient $api, array $request): array
    {
        $response = $api->call('createTransactionRequest', ['transactionRequest' => $request]);
        if ((string) ($response['transactionResponse']['responseCode'] ?? '') !== '1') {
            [$code, $text] = AuthorizeNetClient::firstError($response);
            throw new AuthorizeNetException(trim("Authorize.net rejected the {$request['transactionType']}: {$code} {$text}"), $code, $response);
        }

        return $response;
    }
}
