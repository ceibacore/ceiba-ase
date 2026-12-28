<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\Stripe;

use Stripe\Subscription;

/** Changes to a Stripe subscription. The key travels with each call: Stripe's global key may belong to another account. */
final class StripeSubscriptions
{
    public function __construct(private readonly string $secretKey) {}

    /** @return array{status: string, error?: string} */
    public function cancel(string $externalId, bool $atPeriodEnd): array
    {
        return $this->attempt(fn (array $options) => $atPeriodEnd
            ? Subscription::update($externalId, ['cancel_at_period_end' => true], $options)
            : Subscription::retrieve($externalId, $options)->cancel(null, $options));
    }

    /** @return array{status: string, error?: string} */
    public function resume(string $externalId): array
    {
        return $this->attempt(fn (array $options) => Subscription::update($externalId, ['cancel_at_period_end' => false], $options));
    }

    /** @return array{status: string, error?: string} */
    public function pause(string $externalId): array
    {
        return $this->attempt(fn (array $options) => Subscription::update($externalId, ['pause_collection' => ['behavior' => 'void']], $options));
    }

    /** @return array{status: string, error?: string} */
    private function attempt(callable $call): array
    {
        try {
            $call(['api_key' => $this->secretKey]);

            return ['status' => 'success'];
        } catch (\Exception $e) {
            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }
}
