<?php

namespace CeibaAse\Domain\Repositories;

use CeibaAse\Domain\ValueObjects\EntityId;

interface TransactionLogRepositoryInterface
{
    public function log(array $data): void;
    public function exists(string $externalTransactionId): bool;
}
