<?php

namespace CeibaAse\Application\UseCases;

use CeibaAse\Domain\Entities\Order;
use CeibaAse\Domain\ValueObjects\EntityId;
use CeibaAse\Domain\Services\SecurityService;
use CeibaAse\Domain\Repositories\OrderRepositoryInterface;
use CeibaAse\Domain\Repositories\PlanPriceRepositoryInterface;

final class CreateOrder
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepo,
        private readonly PlanPriceRepositoryInterface $planPriceRepo,
        private readonly PriceCalculator $priceCalculator,
        private readonly SecurityService $securityService
    ) {}

    public function execute(string $clientId, string $planPriceId, string $gatewayId): Order
    {
        $planPrice = $this->planPriceRepo->findById(EntityId::fromString($planPriceId));
        if (!$planPrice) {
            throw new \InvalidArgumentException("Plan Price not found.");
        }

        $amount = $this->priceCalculator->calculate($clientId, $planPrice);

        $dataToHash = [
            'client_id' => $clientId,
            'plan_price_id' => $planPriceId,
            'amount' => $amount->amount(),
            'currency' => $amount->currency()->toString(),
            'timestamp' => time()
        ];

        $hash = $this->securityService->generateHash($dataToHash);

        $order = new Order(
            EntityId::generate(),
            $clientId,
            $planPrice->id(),
            EntityId::fromString($gatewayId),
            $amount,
            $hash,
            'pending',
            null,
            (new \DateTimeImmutable())->modify('+24 hours')
        );

        $this->orderRepo->save($order);

        \CeibaAse\Infrastructure\Events\AseEventDispatcher::dispatch('subscription.created', [
            'order_id'           => $order->id()->uuid(),
            'external_client_id' => $clientId,
            'plan_price_id'      => $planPriceId,
            'gateway_id'         => $gatewayId,
            'amount'             => $amount->amount(),
            'currency'           => $amount->currency()->toString(),
        ], 'order', $order->id()->uuid());

        return $order;
    }
}
