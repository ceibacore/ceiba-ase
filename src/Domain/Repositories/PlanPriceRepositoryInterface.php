<?php

namespace CeibaAse\Domain\Repositories;

use CeibaAse\Domain\Entities\PlanPrice;
use CeibaAse\Domain\ValueObjects\EntityId;

interface PlanPriceRepositoryInterface
{
    public function save(PlanPrice $planPrice): void;

    public function findById(EntityId $id): ?PlanPrice;
}
