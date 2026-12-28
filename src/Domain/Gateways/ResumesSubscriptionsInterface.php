<?php

declare(strict_types=1);

namespace CeibaAse\Domain\Gateways;

/** Gateways that can undo a cancellation scheduled for the end of the period. */
interface ResumesSubscriptionsInterface
{
    /** @return array{status: string, error?: string} */
    public function resumeSubscription(string $externalId): array;
}
