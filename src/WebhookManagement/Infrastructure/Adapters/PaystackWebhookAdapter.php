<?php

declare(strict_types=1);

namespace CeibaAse\WebhookManagement\Infrastructure\Adapters;

use CeibaAse\Infrastructure\Payments\Paystack\PaystackClient;
use CeibaAse\Infrastructure\Payments\Paystack\PaystackEvents;
use CeibaAse\Infrastructure\Payments\Paystack\PaystackSignature;
use CeibaAse\WebhookManagement\Domain\WebhookEvent;
use CeibaAse\WebhookManagement\Domain\WebhookSignatureException;

/** Paystack webhooks: verified over the raw body with the secret key, then normalized. Config: secret_key. */
final class PaystackWebhookAdapter implements WebhookAdapterInterface
{
    public function parse(string $payload, array $headers, array $config): WebhookEvent
    {
        $secretKey = (string) ($config['secret_key'] ?? '');
        try {
            PaystackSignature::verify($payload, $headers, $secretKey);
        } catch (\InvalidArgumentException $e) {
            throw new WebhookSignatureException($e->getMessage(), 0, $e);
        }
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            throw new \Exception('Invalid JSON payload');
        }

        $normalized = PaystackEvents::normalize($decoded, new PaystackClient($secretKey));

        return new WebhookEvent(
            action:     $normalized['action'],
            data:       $normalized['data'],
            externalId: $normalized['external_id'],
            provider:   'paystack',
            rawPayload: $decoded,
        );
    }
}
