<?php

namespace CeibaAse\Infrastructure\Persistence;

use CeibaAse\Domain\ValueObjects\EntityId;
use CeibaAse\Domain\Repositories\CustomPriceRepositoryInterface;
use CeibaAse\Shared\Infrastructure\CeibaInstance;
use CeibaAse\Infrastructure\Persistence\TableNames;

final class CeibaCustomPriceRepository implements CustomPriceRepositoryInterface
{
    public function findByClientAndPlanPrice(string $clientId, EntityId $planPriceId): ?object
    {
        $db = CeibaInstance::get();
        $row = $db->query(TableNames::CUSTOM_PRICES)
            ->where([
                'external_client_id' => $clientId,
                'plan_price_id' => $planPriceId->uuid()
            ])
            ->first();

        if (!$row) return null;

        // Simple DTO-like object for CustomPrice as it's small
        return (object)[
            'amount' => (float)$row['custom_amount'],
            'valid_until' => $row['valid_until'] ? new \DateTimeImmutable($row['valid_until']) : null
        ];
    }
}
