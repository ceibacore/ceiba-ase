<?php

declare(strict_types=1);

namespace CeibaAse\WebhookManagement\Application;

use CeibaAse\Infrastructure\Events\AseEventDispatcher;
use CeibaAse\Infrastructure\Persistence\TableNames;
use CeibaAse\Shared\Infrastructure\CeibaInstance;
use CeibaAse\WebhookManagement\Domain\WebhookEvent;
use Ramsey\Uuid\Uuid;

/**
 * Authentic notices that match no sale. They are accepted (the provider must not retry forever) and kept once in the
 * outbox as webhook.unmatched, for reconciliation, without the customer's data or the original content.
 */
final class UnmatchedNotices
{
    public const EVENT = 'webhook.unmatched';

    /** @param string|null $accountRef account that received it (null = platform) */
    public static function record(string $provider, WebhookEvent $event, ?string $accountRef): void
    {
        if ($event->action === 'UNKNOWN') {
            return;
        }
        // aggregate_id holds 36 characters and provider ids can be longer.
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, implode('|', [self::EVENT, $accountRef ?? '', $provider, $event->externalId]))->toString();
        if (CeibaInstance::get()->query(TableNames::OUTBOX_EVENTS)->where(['event_name' => self::EVENT, 'aggregate_id' => $id])->first()) {
            return;
        }
        AseEventDispatcher::recordOutbox(self::EVENT, [
            'provider' => $provider,
            'account_ref' => $accountRef,
            'external_id' => $event->externalId,
            'action' => $event->action,
            'amount' => $event->data['amount'] ?? null,
            'currency' => $event->data['currency'] ?? null,
            'reference' => (string) ($event->data['internal_order_id'] ?? $event->data['refund_reference'] ?? $event->data['external_transaction_id'] ?? ''),
        ], 'webhook', $id);
        error_log(sprintf('ASE webhook: %s event %s of %s matches no sale; recorded as %s.', $provider, $event->externalId,
            $accountRef === null ? 'the platform account' : "account {$accountRef}", self::EVENT));
    }
}
