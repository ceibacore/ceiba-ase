<?php

declare(strict_types=1);

namespace CeibaAse\WebhookManagement\Infrastructure\Adapters;

use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetAccount;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetClient;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetEvents;
use CeibaAse\Infrastructure\Payments\AuthorizeNet\AuthorizeNetSignature;
use CeibaAse\WebhookManagement\Domain\WebhookEvent;
use CeibaAse\WebhookManagement\Domain\WebhookSignatureException;

/**
 * Authorize.net webhooks: verified over the raw body with the account's Signature Key, then
 * checked against the transaction details. Config: api_login_id, transaction_key,
 * signature_key, sandbox, currency.
 */
final class AuthorizeNetWebhookAdapter implements WebhookAdapterInterface
{
    public function parse(string $payload, array $headers, array $config): WebhookEvent
    {
        try {
            AuthorizeNetSignature::verify($payload, $headers, (string) ($config['signature_key'] ?? ''));
        } catch (\InvalidArgumentException $e) {
            throw new WebhookSignatureException($e->getMessage(), 0, $e);
        }
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            throw new \Exception('Invalid JSON payload');
        }

        $api = new AuthorizeNetClient((string) ($config['api_login_id'] ?? ''), (string) ($config['transaction_key'] ?? ''),
            filter_var($config['sandbox'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $normalized = AuthorizeNetEvents::normalize($decoded, $api,
            AuthorizeNetAccount::currency($api, (string) ($config['currency'] ?? '')));

        return new WebhookEvent(
            action:     $normalized['action'],
            data:       $normalized['data'],
            externalId: $normalized['external_id'],
            provider:   'authorizenet',
            rawPayload: $decoded,
        );
    }
}
