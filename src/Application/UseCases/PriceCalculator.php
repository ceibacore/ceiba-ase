<?php

namespace CeibaAse\Application\UseCases;

use CeibaAse\Domain\Entities\PlanPrice;
use CeibaAse\Domain\ValueObjects\Money;
use CeibaAse\Domain\Repositories\CustomPriceRepositoryInterface;

final class PriceCalculator
{
    public function __construct(
        private readonly CustomPriceRepositoryInterface $customPriceRepo
    ) {}

    public function calculate(string $clientId, PlanPrice $planPrice): Money
    {
        $customPrice = $this->customPriceRepo->findByClientAndPlanPrice($clientId, $planPrice->id());

        if ($customPrice !== null) {
            $isValid = $customPrice->valid_until === null || $customPrice->valid_until > new \DateTimeImmutable();
            if ($isValid) {
                return Money::create($customPrice->amount, $planPrice->price()->currency());
            }
        }

        return $planPrice->price();
    }
}
