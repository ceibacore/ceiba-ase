<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\AuthorizeNet;

/**
 * Webhook endpoints of an Authorize.net account (REST /rest/v1/webhooks). After ten failed
 * deliveries Authorize.net marks an endpoint inactive and stops sending: registering again
 * makes it active.
 */
final class AuthorizeNetWebhooksApi
{
    private function __construct() {}

    /**
     * @param list<string> $events
     * @return array{ok: bool, status: 'created'|'updated'|'unchanged'|'failed', message: string}
     */
    public static function register(AuthorizeNetClient $api, string $url, array $events): array
    {
        try {
            $existing = self::find($api, $url);
            if ($existing === null) {
                $api->rest('POST', 'webhooks', ['name' => 'Ceiba', 'url' => $url, 'eventTypes' => $events, 'status' => 'active']);
                return ['ok' => true, 'status' => 'created', 'message' => 'Webhook de Authorize.net creado.'];
            }
            $current = array_map('strval', (array) ($existing['eventTypes'] ?? []));
            if (($existing['status'] ?? '') === 'active' && array_diff($events, $current) === []) {
                return ['ok' => true, 'status' => 'unchanged', 'message' => 'El webhook de Authorize.net ya está activo.'];
            }
            $id = (string) ($existing['webhookId'] ?? '');
            if (!preg_match('/^[A-Za-z0-9-]{1,64}$/D', $id)) {
                throw new AuthorizeNetException('Authorize.net returned a webhook without a valid id.');
            }
            $api->rest('PUT', 'webhooks/' . $id, [
                'url' => $url, 'eventTypes' => array_values(array_unique([...$current, ...$events])), 'status' => 'active',
            ]);

            return ['ok' => true, 'status' => 'updated', 'message' => 'Webhook de Authorize.net reactivado y actualizado.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 'failed', 'message' => $e->getMessage()];
        }
    }

    /** The endpoint registered for $url, or null. */
    private static function find(AuthorizeNetClient $api, string $url): ?array
    {
        $list = $api->rest('GET', 'webhooks');
        foreach (array_is_list($list) ? $list : [] as $webhook) {
            if (is_array($webhook) && rtrim((string) ($webhook['url'] ?? ''), '/') === rtrim($url, '/')) {
                return $webhook;
            }
        }

        return null;
    }
}
