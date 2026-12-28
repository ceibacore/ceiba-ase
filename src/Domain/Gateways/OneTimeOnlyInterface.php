<?php

declare(strict_types=1);

namespace CeibaAse\Domain\Gateways;

/**
 * Marks a gateway that never charges a subscription again on its own: ceiba-ase collects each period as a one-time
 * payment. Cancelling or resuming such a subscription changes only the local record; the provider has nothing to stop.
 */
interface OneTimeOnlyInterface
{
}
