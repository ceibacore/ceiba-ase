<?php

declare(strict_types=1);

namespace CeibaAse\Application\Payments;

use CeibaAse\AseManager;
use CeibaAse\Domain\Gateways\WebhookRegistrationInterface;
use CeibaAse\Domain\ValueObjects\AccountRef;
use CeibaAse\Infrastructure\Payments\GatewayAdapterRegistry;

/**
 * Registers an account's webhook endpoint at its provider, for gateways that allow it
 * (Authorize.net). Never throws: the host shows the message and the manual steps.
 */
final class GatewayWebhookSync
{
    private function __construct() {}

    public static function supports(string $provider): bool
    {
        return $provider === 'authorizenet';
    }

    /**
     * @param list<string> $events
     * @return array{ok: bool, status: 'created'|'updated'|'unchanged'|'failed'|'unsupported', message: string}
     */
    public static function sync(string $provider, ?string $accountRef, string $url, array $events): array
    {
        try {
            $gateway = AseManager::getInstance()->gatewayRepo->findByProviderForAccount($provider, AccountRef::normalize($accountRef), false);
            if ($gateway === null) {
                return ['ok' => false, 'status' => 'failed', 'message' => 'La pasarela no está configurada.'];
            }
            $adapter = GatewayAdapterRegistry::make($gateway->provider(), $gateway->credentials());
            if (!$adapter instanceof WebhookRegistrationInterface) {
                return ['ok' => false, 'status' => 'unsupported', 'message' => 'Esta pasarela no permite registrar el webhook por API.'];
            }

            return $adapter->registerWebhook($url, $events);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 'failed', 'message' => $e->getMessage()];
        }
    }
}
