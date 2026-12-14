<?php

declare(strict_types=1);

namespace CeibaAse\Infrastructure\Payments\AuthorizeNet;

/** An Authorize.net API error, with the API's own code (E00007, …) when it gave one. */
final class AuthorizeNetException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $apiCode = '', public readonly array $response = [])
    {
        parent::__construct($message);
    }
}
