<?php

declare(strict_types=1);

namespace CeibaAse\Tests\Support;

use Stripe\HttpClient\ClientInterface;

/** Records what is sent to Stripe and answers every call with the same status; never touches the network. */
final class FakeStripeClient implements ClientInterface
{
    public int $status = 200;

    /** @var list<array{string, string, array<string, mixed>, list<string>}> */
    public array $requests = [];

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = [$method, $absUrl, (array) $params, (array) $headers];
        $body = $this->status === 200 ? ['id' => 'sub_1', 'object' => 'subscription']
            : ['error' => ['type' => 'invalid_request_error', 'message' => 'No such subscription']];

        return [(string) json_encode($body), $this->status, []];
    }
}
