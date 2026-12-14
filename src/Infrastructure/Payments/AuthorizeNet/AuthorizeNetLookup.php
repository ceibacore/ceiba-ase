<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\AuthorizeNet;

/**
 * Finds the transaction of an invoice number (the payment's reference). There is no direct
 * query: unsettled transactions first (newest first), then the batches settled in the last
 * two days. A captured transaction wins over declined attempts of the same invoice.
 */
final class AuthorizeNetLookup
{
    private const PAGE = 1000;

    private function __construct() {}

    /** Transaction details of the invoice, or null when none was found. */
    public static function find(AuthorizeNetClient $api, string $invoice, ?\DateTimeImmutable $now = null): ?array
    {
        if (!AuthorizeNetHostedForm::isInvoiceNumber($invoice)) {
            throw new \InvalidArgumentException('Authorize.net: invalid invoice number.');
        }
        $matches = self::matching(self::unsettled($api), $invoice);
        if ($matches === []) {
            $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $matches = self::matching(self::settled($api, $now), $invoice);
        }
        $chosen = null;
        foreach ($matches as $row) {
            $details = AuthorizeNetEvents::details($api, (string) $row['transId']);
            if (AuthorizeNetEvents::isCaptured($details)) {
                return $details;
            }
            $chosen ??= $details;
        }

        return $chosen;
    }

    /** @return list<array> */
    private static function unsettled(AuthorizeNetClient $api): array
    {
        return self::rows($api->call('getUnsettledTransactionListRequest', [
            'sorting' => ['orderBy' => 'submitTimeUTC', 'orderDescending' => true],
            'paging' => ['limit' => self::PAGE, 'offset' => 1],
        ]));
    }

    /** @return list<array> */
    private static function settled(AuthorizeNetClient $api, \DateTimeImmutable $now): array
    {
        $batches = $api->call('getSettledBatchListRequest', [
            'firstSettlementDate' => $now->modify('-2 days')->format('Y-m-d\TH:i:s\Z'),
            'lastSettlementDate' => $now->format('Y-m-d\TH:i:s\Z'),
        ])['batchList'] ?? [];
        $batches = is_array($batches['batch'] ?? null) ? $batches['batch'] : $batches;

        $rows = [];
        foreach (is_array($batches) ? $batches : [] as $batch) {
            $batchId = (string) ($batch['batchId'] ?? '');
            if (!AuthorizeNetSignature::isTransactionId($batchId)) {
                continue;
            }
            $rows = [...$rows, ...self::rows($api->call('getTransactionListRequest', [
                'batchId' => $batchId,
                'sorting' => ['orderBy' => 'submitTimeUTC', 'orderDescending' => true],
                'paging' => ['limit' => self::PAGE, 'offset' => 1],
            ]))];
        }

        return $rows;
    }

    /** `transactions` may come as a list or as {transaction: [...]}. @return list<array> */
    private static function rows(array $response): array
    {
        $rows = $response['transactions'] ?? [];
        $rows = is_array($rows['transaction'] ?? null) ? $rows['transaction'] : $rows;

        return array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
    }

    /** @return list<array> */
    private static function matching(array $rows, string $invoice): array
    {
        return array_values(array_filter($rows, fn (array $row) => (string) ($row['invoiceNumber'] ?? '') === $invoice
            && AuthorizeNetSignature::isTransactionId((string) ($row['transId'] ?? ''))));
    }
}
