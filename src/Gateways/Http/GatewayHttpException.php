<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways\Http;

use RuntimeException;

/**
 * A gateway could not be reached, or answered with an error.
 *
 * The message is safe to log; it never contains a credential.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class GatewayHttpException extends RuntimeException
{
    public function __construct(string $message, public ?HttpResponse $response = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $response->status ?? 0, $previous);
    }
}
