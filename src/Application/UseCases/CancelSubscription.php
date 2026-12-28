<?php

declare(strict_types=1);

namespace CeibaAse\Application\UseCases;

use CeibaAse\Domain\Entities\PlanPrice;
use CeibaAse\Domain\Entities\Subscription;
use CeibaAse\Domain\Gateways\OneTimeOnlyInterface;
use CeibaAse\Domain\Gateways\PaymentGatewayInterface;
use CeibaAse\Domain\Gateways\ResumesSubscriptionsInterface;
use CeibaAse\Infrastructure\Persistence\TableNames;
use CeibaAse\Shared\Infrastructure\CeibaInstance;

/**
 * Cancels a subscription, now or at the end of its period, and undoes a scheduled cancellation.
 *
 * Scheduled: canceled_at is set and the status is kept until the period ends. The local record changes only after the
 * gateway accepts; when it does not, the result is ['status' => 'failed', 'error' => …] and nothing changes.
 */
final class CancelSubscription
{
    /** @param \Closure(Subscription): PaymentGatewayInterface $adapterFor */
    public function __construct(private readonly \Closure $adapterFor) {}

    /** @return array{status: string, error?: string} */
    public function cancel(Subscription $subscription, ?PlanPrice $price, bool $atPeriodEnd): array
    {
        if ($subscription->status() === 'canceled') {
            return ['status' => 'success'];
        }
        $adapter = $this->chargingAdapter($subscription, $price);
        if ($adapter !== null) {
            $externalId = (string) $subscription->externalSubscriptionId();
            $result = $externalId === '' ? self::failed('The subscription has no reference at the gateway.')
                : $adapter->cancelSubscription($externalId, $atPeriodEnd);
            if (($result['status'] ?? 'failed') !== 'success') {
                return $result + self::failed('The gateway did not cancel the subscription.');
            }
        }

        // Scheduled twice: the first date is kept.
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $canceledAt = $atPeriodEnd ? ($subscription->canceledAt()?->format('Y-m-d H:i:s') ?? $now) : $now;
        $this->save($subscription, ($atPeriodEnd ? [] : ['status' => 'canceled']) + ['canceled_at' => $canceledAt]);

        return ['status' => 'success'];
    }

    /** @return array{status: string, error?: string} */
    public function resume(Subscription $subscription, ?PlanPrice $price): array
    {
        $end = $subscription->currentPeriodEnd();
        if ($subscription->status() === 'canceled' || ($end !== null && $end <= new \DateTimeImmutable())) {
            return self::failed('The subscription has already ended.');
        }
        if ($subscription->canceledAt() === null) {
            return ['status' => 'success'];
        }
        $adapter = $this->chargingAdapter($subscription, $price);
        if ($adapter !== null) {
            $result = $adapter instanceof ResumesSubscriptionsInterface
                ? $adapter->resumeSubscription((string) $subscription->externalSubscriptionId())
                : self::failed('This gateway cannot undo a cancellation.');
            if (($result['status'] ?? 'failed') !== 'success') {
                return $result + self::failed('The gateway did not resume the subscription.');
            }
        }
        $this->save($subscription, ['canceled_at' => null]);

        return ['status' => 'success'];
    }

    /** The adapter to tell, or null when nothing at the provider charges this subscription again. */
    private function chargingAdapter(Subscription $subscription, ?PlanPrice $price): ?PaymentGatewayInterface
    {
        if ($price !== null && $price->type() !== 'recurring') {
            return null;
        }
        $adapter = ($this->adapterFor)($subscription);

        return $adapter instanceof OneTimeOnlyInterface ? null : $adapter;
    }

    /** @param array<string, ?string> $values */
    private function save(Subscription $subscription, array $values): void
    {
        CeibaInstance::get()->query(TableNames::SUBSCRIPTIONS)->where(['id' => $subscription->id()->uuid()])->update($values);
    }

    /** @return array{status: string, error: string} */
    private static function failed(string $error): array
    {
        return ['status' => 'failed', 'error' => $error];
    }
}
