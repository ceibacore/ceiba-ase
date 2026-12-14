<?php

declare(strict_types=1);

namespace CeibaAse\Domain\Gateways;

/** Gateways whose webhook endpoint can be registered through their API. */
interface WebhookRegistrationInterface
{
    /**
     * Creates the endpoint for $url, or updates it to these events and makes it active again.
     *
     * @param list<string> $events
     * @return array{ok: bool, status: 'created'|'updated'|'unchanged'|'failed', message: string}
     */
    public function registerWebhook(string $url, array $events): array;
}
