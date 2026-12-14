<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\AuthorizeNet;

use CeibaAse\Domain\Gateways\Chargeable;
use CeibaAse\Domain\ValueObjects\MinorUnits;
use CeibaAse\Infrastructure\Customers\CustomerContacts;

/**
 * Accept Hosted: getHostedPaymentPageRequest returns a single-use token valid for 15 minutes,
 * POSTed to the hosted page. The card is typed on Authorize.net's page only (PCI SAQ A).
 *
 * The payment's external id (≤ 20 characters) travels as order.invoiceNumber and refId: it is
 * how the transaction is found again (webhook details, lookup by invoice).
 */
final class AuthorizeNetHostedForm
{
    private function __construct() {}

    /** @return array{action: string, fields: array{token: string}} */
    public static function create(AuthorizeNetClient $api, Chargeable $payment, string $invoice,
        string $successUrl, string $cancelUrl, array $options = []): array
    {
        if (!self::isInvoiceNumber($invoice)) {
            throw new \InvalidArgumentException('Authorize.net: invalid invoice number.');
        }
        $currency = strtoupper($payment->amount()->currency()->toString());
        $amount = number_format(MinorUnits::fromMinor(MinorUnits::toMinor($payment->amount()->amount(), $currency), $currency),
            MinorUnits::exponent($currency), '.', '');

        // Schema order: transactionType, amount, order, customer.
        $transaction = [
            'transactionType' => 'authCaptureTransaction',
            'amount' => $amount,
            'order' => ['invoiceNumber' => $invoice, 'description' => self::clip($payment->description(), 255)],
        ];
        $email = (string) (CustomerContacts::find($payment->externalClientId())['email'] ?? '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $transaction['customer'] = ['email' => self::clip($email, 255)];
        }

        $response = $api->call('getHostedPaymentPageRequest', [
            'refId' => $invoice,
            'transactionRequest' => $transaction,
            'hostedPaymentSettings' => ['setting' => self::settings($successUrl, $cancelUrl, $options)],
        ]);
        $token = (string) ($response['token'] ?? '');
        if ($token === '') {
            throw new AuthorizeNetException('Authorize.net did not return a hosted payment token.');
        }

        return ['action' => $api->formUrl(), 'fields' => ['token' => $token]];
    }

    /** New reference: "AN" + 18 hexadecimal characters (invoiceNumber allows 20). */
    public static function newInvoiceNumber(): string
    {
        return 'AN' . strtoupper(bin2hex(random_bytes(9)));
    }

    public static function isInvoiceNumber(string $invoice): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{1,20}$/D', $invoice);
    }

    /** @return list<array{settingName: string, settingValue: string}> */
    private static function settings(string $successUrl, string $cancelUrl, array $options): array
    {
        $merchant = self::clip(trim((string) ($options['merchant_name'] ?? '')), 100);
        $settings = [
            'hostedPaymentReturnOptions' => [
                'showReceipt' => true, 'url' => $successUrl, 'urlText' => 'Continuar',
                'cancelUrl' => $cancelUrl, 'cancelUrlText' => 'Cancelar',
            ],
            'hostedPaymentButtonOptions' => ['text' => 'Pagar'],
            'hostedPaymentPaymentOptions' => ['cardCodeRequired' => true, 'showCreditCard' => true, 'showBankAccount' => false],
            'hostedPaymentOrderOptions' => $merchant !== '' ? ['show' => true, 'merchantName' => $merchant] : ['show' => true],
        ];

        return array_map(fn (string $name) => [
            'settingName' => $name,
            'settingValue' => json_encode($settings[$name], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ], array_keys($settings));
    }

    private static function clip(string $value, int $length): string
    {
        return mb_substr(trim(strip_tags($value)), 0, $length);
    }
}
