<?php

namespace CeibaAse\Domain\Repositories;

use CeibaAse\Domain\ValueObjects\EntityId;

interface CustomPriceRepositoryInterface
{
    public function findByClientAndPlanPrice(string $clientId, EntityId $planPriceId): ?object;
}
