<?php

declare(strict_types=1);

namespace CeibaAse\Application\Payments;

/** Why a hosted checkout form cannot be produced: not_found | not_pending | gateway_unavailable. */
final class HostedCheckoutException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
