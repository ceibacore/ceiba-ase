<?php

namespace CeibaAse\Domain\Repositories;

use CeibaAse\Domain\Entities\Invoice;
use CeibaAse\Domain\ValueObjects\EntityId;

interface InvoiceRepositoryInterface
{
    public function save(Invoice $invoice): void;
    public function findById(EntityId $id): ?Invoice;
    public function getNextInvoiceNumber(string $externalClientId): string;
    
    /**
     * @return Invoice[]
     */
    public function findByClient(string $clientId): array;
}
