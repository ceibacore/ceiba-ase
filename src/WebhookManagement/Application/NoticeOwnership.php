<?php

declare(strict_types=1);

namespace CeibaAse\WebhookManagement\Application;

use CeibaAse\Domain\Entities\Order;
use CeibaAse\Domain\Repositories\OrderRepositoryInterface;
use CeibaAse\Domain\Repositories\SubscriptionRepositoryInterface;
use CeibaAse\Domain\ValueObjects\EntityId;
use CeibaAse\Shared\Infrastructure\AppTag;
use CeibaAse\WebhookManagement\Domain\NoticeOwner;
use CeibaAse\WebhookManagement\Domain\WebhookEvent;
use Ramsey\Uuid\Uuid;

/**
 * Whether a notice of the platform account is about a plan sale of this application. A Stripe account shared by several
 * applications sends every notice to all of them.
 */
final class NoticeOwnership
{
    /** Notices that are lost money when the sale is ours and cannot be found: they must fail, so the provider retries. */
    private const RETRIED = ['INITIAL_PAYMENT', 'RENEWAL_PAYMENT'];

    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly SubscriptionRepositoryInterface $subscriptions,
    ) {}

    public function of(WebhookEvent $event): NoticeOwner
    {
        // Our own records decide first: a tag can be missing (older sales) or wrong.
        if ($this->isRecorded($event)) {
            return NoticeOwner::Known;
        }
        $app = AppTag::current();
        $tag = AppTag::normalize($event->data['app_tag'] ?? null);
        if ($app === null || $tag === null) {
            return NoticeOwner::Unknown;
        }

        return $tag === $app ? NoticeOwner::Claimed : NoticeOwner::Foreign;
    }

    public static function mustBeApplied(NoticeOwner $owner, WebhookEvent $event): bool
    {
        return $owner === NoticeOwner::Known || ($owner === NoticeOwner::Claimed && in_array($event->action, self::RETRIED, true));
    }

    private function isRecorded(WebhookEvent $event): bool
    {
        $subscription = (string) ($event->data['external_subscription_id'] ?? '');
        if ($subscription !== '' && $this->subscriptions->findByExternalId($subscription) !== null) {
            return true;
        }

        return $this->order($event) !== null;
    }

    private function order(WebhookEvent $event): ?Order
    {
        $id = (string) ($event->data['internal_order_id'] ?? '');
        if ($id !== '' && Uuid::isValid($id) && ($order = $this->orders->findById(EntityId::fromString($id))) !== null) {
            return $order;
        }
        // A refund may name the provider's own id of the order (ProcessRefund).
        $external = $event->action === 'REFUND_PROCESSED' ? (string) ($event->data['external_transaction_id'] ?? '') : '';

        return $external === '' ? null : $this->orders->findByExternalTransactionId($external);
    }
}
