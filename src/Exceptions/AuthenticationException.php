<?php

declare(strict_types=1);

namespace Add\McpAuth\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * The host refused this application's token: unknown, revoked, or expired.
 *
 * A distinct type because the fix is never in the calling code — it is a token to reissue.
 * Left as a generic HTTP failure it gets folded into transient-error handling and retried
 * forever against a host that will keep saying no.
 */
final class AuthenticationException extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly int $status,
        public readonly string $connection,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response, string $connection): self
    {
        return new self(
            "The \"{$connection}\" host rejected this service token ({$response->status()}). "
            .'It is unknown, revoked or expired — ask the host team to reissue it.',
            $response->status(),
            $connection,
        );
    }
}
