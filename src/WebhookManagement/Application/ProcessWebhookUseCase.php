<?php

namespace CeibaAse\WebhookManagement\Application;

use CeibaAse\Domain\ValueObjects\EntityId;
use CeibaAse\Domain\Entities\Subscription;
use CeibaAse\Domain\Entities\Invoice;
use CeibaAse\Domain\Repositories\OrderRepositoryInterface;
use CeibaAse\Domain\Repositories\SubscriptionRepositoryInterface;
use CeibaAse\Domain\Repositories\InvoiceRepositoryInterface;
use CeibaAse\Domain\Repositories\TransactionLogRepositoryInterface;
use CeibaAse\Domain\Repositories\PlanPriceRepositoryInterface;
use CeibaAse\Domain\Repositories\PlanRepositoryInterface;
use CeibaAse\Domain\Repositories\GatewayRepositoryInterface;
use CeibaAse\Domain\Services\BillingPeriodCalculator;
use CeibaAse\Shared\Infrastructure\CeibaInstance;
use CeibaAse\WebhookManagement\Domain\WebhookEvent;
use CeibaAse\WebhookManagement\Domain\PaymentVerificationException;
use CeibaAse\Domain\ValueObjects\MinorUnits;
use CeibaAse\Application\UseCases\ProcessRefund;
use CeibaAse\Infrastructure\Events\AseEventDispatcher;

final class ProcessWebhookUseCase
{
    /** Orders that may still receive a successful initial payment (a late payment still activates). */
    private const PAYABLE_ORDER_STATUSES = ['pending', 'expired', 'failed'];

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepo,
        private readonly SubscriptionRepositoryInterface $subRepo,
        private readonly InvoiceRepositoryInterface $invoiceRepo,
        private readonly TransactionLogRepositoryInterface $logRepo,
        private readonly PlanPriceRepositoryInterface $planPriceRepo,
        private readonly PlanRepositoryInterface $planRepo,
        private readonly GatewayRepositoryInterface $gatewayRepo
    ) {}

    public function execute(WebhookEvent $event): bool
    {
        $action = $event->action;
        $data   = $event->data;
        $extId  = $event->externalId;

        // 1. Idempotency Check
        if ($this->logRepo->exists($extId)) {
            return true; 
        }

        $db = CeibaInstance::get();

        // 2. Atomic Transaction
        return $db->transaction(function() use ($action, $data, $event) {
            $canceled = null;
            match($action) {
                'INITIAL_PAYMENT'       => $this->handleInitialPayment($data),
                'RENEWAL_PAYMENT'       => $this->handleRenewal($data, $event->provider),
                'PAYMENT_FAILED'        => $this->handlePaymentFailed($data),
                'SUBSCRIPTION_CANCELED' => $canceled = $this->handleCancellation($data),
                'SUBSCRIPTION_UPDATED'  => $this->handleSubscriptionUpdated($data),
                'REFUND_PROCESSED'      => $this->handleRefund($data),
                'UNKNOWN'               => true, // Gracefully ignore unhandled events
                // Disputes of plan charges are handled in the provider's dashboard.
                'DISPUTE_OPENED', 'DISPUTE_CLOSED' => error_log("ASE webhook: dispute {$event->externalId} of a plan charge; review it with the provider.") || true,
                default => throw new \InvalidArgumentException("Unhandled webhook action: {$action}")
            };

            // Log Transaction
            if (in_array($action, ['INITIAL_PAYMENT', 'RENEWAL_PAYMENT', 'PAYMENT_FAILED', 'SUBSCRIPTION_UPDATED', 'REFUND_PROCESSED'])) {
                $this->logTransaction($action, $data, $event);
            }

            // Logged so that a repeated notice is not applied again as an immediate cancellation.
            if ($canceled !== null) {
                $this->logTransaction($action, $canceled, $event);
            }

            return true;
        });
    }

    private function handleInitialPayment(array $data): void
    {
        if (empty($data['internal_order_id'])) {
            throw new PaymentVerificationException('Initial payment event has no internal order reference.');
        }
        $orderId = EntityId::fromString((string) $data['internal_order_id']);
        $order = $this->orderRepo->findById($orderId);
        if (!$order) throw new \Exception("Order not found.");

        // One activation per order: a second event for the same order (webhook plus manual
        // verification, or two provider events) must not create another subscription.
        if ($order->status() === 'paid') {
            return;
        }
        if (!in_array($order->status(), self::PAYABLE_ORDER_STATUSES, true)) {
            throw new PaymentVerificationException("Order {$orderId->uuid()} is {$order->status()}; payment not applied.");
        }

        $planPrice = $this->planPriceRepo->findById($order->planPriceId());
        if (!$planPrice) throw new \Exception("PlanPrice not found.");

        $plan = $this->planRepo->findById($planPrice->planId());
        if (!$plan) throw new \Exception("Plan not found.");
        $planSlug = $plan->slug();

        $this->assertPaidAmountCoversOrder($order, $planPrice, $data);

        $order->markAsPaid();
        $this->orderRepo->save($order);

        $now = new \DateTimeImmutable();
        $trialDays = $planPrice->trialDays();

        // Whoever was charged at once has bought a full period, even if the price offers a trial.
        if ($trialDays > 0 && $planPrice->type() === 'recurring' && (float) $data['amount'] <= 0.0) {
            $periodStart = $now;
            $periodEnd = $now->modify("+{$trialDays} day");
            $status = 'trialing';
        } else {
            $periodStart = $now;
            $periodEnd = BillingPeriodCalculator::calculate($planPrice, $periodStart);
            $status = 'active';
        }

        $subId = EntityId::generate();
        $subscription = new Subscription(
            $subId, $order->id(), $order->externalClientId(),
            $order->planPriceId(), $order->gatewayId(), $status,
            $periodStart, $periodEnd, null, $data['external_subscription_id']
        );
        $this->subRepo->save($subscription);

        $this->createInvoice($order, $subId, $data['amount'], ($status === 'trialing' ? 'draft' : 'paid'), $periodStart, $periodEnd);
        
        // Dispatch event for host application
        AseEventDispatcher::dispatch('subscription.activated', [
            'external_client_id' => $order->externalClientId(),
            'subscription_id'    => $subId->uuid(),
            'order_id'           => $order->id()->uuid(),
            'plan_id'            => $plan->id()->uuid(),
            'plan_slug'          => $planSlug,
            'account_ref'        => $plan->accountRef(),
            'status'             => $status,
            'amount'             => (float) $data['amount'],
            'currency'           => strtoupper($order->amount()->currency()->toString()),
            'expires_at'         => $periodEnd?->format(DATE_ATOM), // null: one-time price, no expiry
        ], 'subscription', $subId->uuid());
    }

    /**
     * The provider must report the order currency and at least the order amount
     * (compared in minor units). A trial may start with a zero amount.
     */
    private function assertPaidAmountCoversOrder($order, $planPrice, array $data): void
    {
        $expectedCurrency = strtoupper($order->amount()->currency()->toString());
        $paidCurrency = strtoupper(trim((string) ($data['currency'] ?? '')));
        if ($paidCurrency === '' || !array_key_exists('amount', $data) || !is_numeric($data['amount'])) {
            throw new PaymentVerificationException('Payment event does not report amount and currency.');
        }
        if ($paidCurrency !== $expectedCurrency) {
            throw new PaymentVerificationException("Paid currency {$paidCurrency} does not match order currency {$expectedCurrency}.");
        }
        $paid = MinorUnits::toMinor($data['amount'], $expectedCurrency);
        $expected = MinorUnits::toMinor($order->amount()->amount(), $expectedCurrency);
        $isTrialStart = $planPrice->trialDays() > 0 && $planPrice->type() === 'recurring' && $paid === 0;
        if ($paid < $expected && !$isTrialStart) {
            throw new PaymentVerificationException(sprintf(
                'Paid amount %s %s is lower than the order amount %s %s.',
                MinorUnits::format(MinorUnits::fromMinor($paid, $expectedCurrency), $expectedCurrency), $expectedCurrency,
                MinorUnits::format($order->amount()->amount(), $expectedCurrency), $expectedCurrency
            ));
        }
    }

    private function handleRenewal(array $data, string $provider): void
    {
        $subscription = $this->subRepo->findByExternalId($data['external_subscription_id']);
        if (!$subscription) throw new \Exception("Subscription not found for renewal.");

        $planPrice = $this->planPriceRepo->findById($subscription->planPriceId());
        // The period the notice says; without it, one that starts now.
        $newStart = isset($data['period_start']) ? self::moment((string) $data['period_start']) : new \DateTimeImmutable();
        $newEnd = isset($data['period_end']) ? self::moment((string) $data['period_end']) : BillingPeriodCalculator::calculate($planPrice, $newStart);
        if (isset($data['period_end']) && $subscription->currentPeriodEnd() > $newEnd) { // an older invoice, paid late
            [$newStart, $newEnd] = [$subscription->currentPeriodStart(), $subscription->currentPeriodEnd()];
        }
        // Paying the next period by hand undoes a scheduled cancellation. A provider's late charge notice does not:
        // the provider reports itself when the cancellation is undone (SUBSCRIPTION_UPDATED).
        $canceledAt = $provider === \CeibaAse\Infrastructure\Payments\ManualAdapter::PROVIDER || $subscription->status() === 'canceled'
            ? null : $subscription->canceledAt();

        $updatedSub = new Subscription(
            $subscription->id(), $subscription->orderId(), $subscription->externalClientId(),
            $subscription->planPriceId(), $subscription->gatewayId(), 'active',
            $newStart, $newEnd, $canceledAt, $subscription->externalSubscriptionId()
        );
        $this->subRepo->save($updatedSub);

        $order = $this->orderRepo->findById($subscription->orderId());
        $this->createInvoice($order, $subscription->id(), $data['amount'], 'paid', $newStart, $newEnd);

        AseEventDispatcher::dispatch('subscription.renewed', $this->subscriptionContext($subscription) + [
            'amount'          => (float) ($data['amount'] ?? 0),
            'currency'        => strtoupper((string) ($data['currency'] ?? $order?->amount()->currency()->toString() ?? '')),
            'invoice_reference' => (string) ($data['external_transaction_id'] ?? ''),
            'expires_at'      => $newEnd?->format(DATE_ATOM),
        ], 'subscription', $subscription->id()->uuid());
    }

    /** A date, or a Unix time as "@1800000000", in the time zone dates are stored in. */
    private static function moment(string $value): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private function handlePaymentFailed(array $data): void
    {
        $subscription = $this->subRepo->findByExternalId($data['external_subscription_id']);
        if (!$subscription) return;

        $updatedSub = new Subscription(
            $subscription->id(), $subscription->orderId(), $subscription->externalClientId(),
            $subscription->planPriceId(), $subscription->gatewayId(), 'past_due',
            $subscription->currentPeriodStart(), $subscription->currentPeriodEnd(),
            $subscription->canceledAt(), $subscription->externalSubscriptionId()
        );
        $this->subRepo->save($updatedSub);

        AseEventDispatcher::dispatch('subscription.payment_failed', $this->subscriptionContext($subscription) + [
            'reason'             => $data['failure_reason'] ?? 'payment_failed',
        ], 'subscription', $subscription->id()->uuid());
    }

    /** @return array<string, mixed> the event data with the client and gateway of the subscription, for the log */
    private function handleCancellation(array $data): ?array
    {
        $subscription = $this->subRepo->findByExternalId($data['external_subscription_id']);
        if (!$subscription) return null;

        $scheduled = $subscription->canceledAt() !== null && $subscription->status() !== 'canceled';
        $updatedSub = new Subscription(
            $subscription->id(), $subscription->orderId(), $subscription->externalClientId(),
            $subscription->planPriceId(), $subscription->gatewayId(), 'canceled',
            $subscription->currentPeriodStart(), $subscription->currentPeriodEnd(),
            $scheduled ? $subscription->canceledAt() : new \DateTimeImmutable(), $subscription->externalSubscriptionId()
        );
        $this->subRepo->save($updatedSub);

        AseEventDispatcher::dispatch('subscription.canceled', $this->subscriptionContext($subscription) + [
            'immediate'       => !$scheduled, // false: the end of a cancellation scheduled earlier
            'expires_at'      => $subscription->currentPeriodEnd()?->format(DATE_ATOM),
        ], 'subscription', $subscription->id()->uuid());

        return ['external_client_id' => $subscription->externalClientId(), 'gateway_id' => $subscription->gatewayId()->uuid()] + $data + ['amount' => 0];
    }

    private function handleSubscriptionUpdated(array $data): void
    {
        $subscription = $this->subRepo->findByExternalId($data['external_subscription_id']);
        if (!$subscription) return;

        $newStatus = $this->mapProviderStatus($data['new_status'] ?? 'active');

        $periodStart = isset($data['current_period_start'])
            ? (new \DateTimeImmutable())->setTimestamp((int) $data['current_period_start'])
            : $subscription->currentPeriodStart();

        $periodEnd = isset($data['current_period_end'])
            ? (new \DateTimeImmutable())->setTimestamp((int) $data['current_period_end'])
            : $subscription->currentPeriodEnd();

        $canceledAt = match (true) {
            $newStatus === 'canceled'                => new \DateTimeImmutable(),
            ($data['cancel_scheduled'] ?? null) === true  => $subscription->canceledAt() ?? new \DateTimeImmutable(),
            ($data['cancel_scheduled'] ?? null) === false => null,
            default                                  => $subscription->canceledAt(),
        };

        $updated = new Subscription(
            $subscription->id(), $subscription->orderId(), $subscription->externalClientId(),
            $subscription->planPriceId(), $subscription->gatewayId(), $newStatus,
            $periodStart, $periodEnd, $canceledAt, $subscription->externalSubscriptionId()
        );

        $this->subRepo->save($updated);

        if ($newStatus === 'canceled') {
            AseEventDispatcher::dispatch('subscription.canceled', $this->subscriptionContext($subscription) + [
                'immediate'       => false,
                'expires_at'      => $periodEnd?->format(DATE_ATOM),
            ], 'subscription', $subscription->id()->uuid());
        } elseif ($newStatus === 'past_due' || $newStatus === 'suspended') {
            AseEventDispatcher::dispatch('subscription.suspended', $this->subscriptionContext($subscription) + [
                'reason'          => 'provider_status_' . $newStatus,
            ], 'subscription', $subscription->id()->uuid());
        }
    }

    /** Who and what a subscription event is about (hosts route academy plans by account_ref). */
    private function subscriptionContext($subscription): array
    {
        $price = $this->planPriceRepo->findById($subscription->planPriceId());
        $plan = $price ? $this->planRepo->findById($price->planId()) : null;

        return [
            'subscription_id'    => $subscription->id()->uuid(),
            'order_id'           => $subscription->orderId()->uuid(),
            'external_client_id' => $subscription->externalClientId(),
            'plan_id'            => $plan?->id()->uuid(),
            'plan_slug'          => $plan?->slug(),
            'account_ref'        => $plan?->accountRef(),
        ];
    }

    private function handleRefund(array $data): void
    {
        $processRefund = new ProcessRefund($this->orderRepo, $this->subRepo, null);
        $processRefund->execute($data);
    }

    private function mapProviderStatus(string $status): string
    {
        return match ($status) {
            'active', 'trialing'             => 'active',
            'past_due'                       => 'past_due',
            'canceled', 'incomplete_expired' => 'canceled',
            'unpaid'                         => 'unpaid',
            default                          => 'active',
        };
    }

    private function createInvoice($order, $subId, float $amount, string $status, $start, $end): void
    {
        $planSnapshot = null;
        try {
            $planPrice = $this->planPriceRepo->findById($order->planPriceId());
            if ($planPrice) {
                $plan = $this->planRepo->findById($planPrice->planId());
                $gateway = $this->gatewayRepo->findById($order->gatewayId());
                
                if ($plan) {
                    $planSnapshot = [
                        'plan' => [
                            'id' => $plan->id()->uuid(),
                            'name' => $plan->name(),
                            'slug' => $plan->slug(),
                            'description' => $plan->description(),
                            'metadata' => $plan->metadata(),
                        ],
                        'price' => [
                            'id' => $planPrice->id()->uuid(),
                            'amount' => $planPrice->price()->amount(),
                            'currency' => $planPrice->price()->currency()->toString(),
                            'type' => $planPrice->type(),
                            'interval' => $planPrice->interval(),
                            'interval_count' => $planPrice->intervalCount(),
                            'trial_days' => $planPrice->trialDays(),
                        ],
                        'gateway' => [
                            'id' => $order->gatewayId()->uuid(),
                            'provider' => $gateway ? $gateway->provider() : 'unknown',
                        ]
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Silently fallback if snapshot fails to build
        }

        $invoiceNumber = $this->invoiceRepo->getNextInvoiceNumber($order->externalClientId());
        $invoice = new Invoice(
            EntityId::generate(), $order->id(), $order->externalClientId(),
            $invoiceNumber, $order->amount(), $status, $subId, $amount, 0,
            $start, $end, ($status === 'paid' ? new \DateTimeImmutable() : null),
            null, ($status === 'paid' ? new \DateTimeImmutable() : null),
            $planSnapshot
        );
        $this->invoiceRepo->save($invoice);
    }

    private function logTransaction(string $action, array $data, WebhookEvent $event): void
    {
        $status = $action === 'PAYMENT_FAILED' ? 'failed' : 'success';
        $type = match ($action) {
            'REFUND_PROCESSED'     => 'refund',
            'SUBSCRIPTION_UPDATED', 'SUBSCRIPTION_CANCELED' => 'subscription_event',
            default                => 'payment',
        };
        
        $this->logRepo->log([
            'id' => EntityId::generate()->uuid(),
            'short_id' => EntityId::generate()->short(),
            'external_client_id' => $data['external_client_id'] ?? 'unknown',
            'gateway_id' => $data['gateway_id'] ?? 'unknown',
            'external_transaction_id' => $event->externalId,
            'type' => $type,
            'amount' => $data['amount'],
            'status' => $status,
            'security_hash' => 'auto-generated',
            'raw_payload' => json_encode($event->rawPayload)
        ]);
    }
}
