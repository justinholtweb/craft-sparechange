<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways;

use RuntimeException;

/**
 * A webhook that could not be proven to come from the gateway.
 *
 * Carries the HTTP status to answer with: 403 when the gateway has no secret configured (refused,
 * never "no secret, so skip the check"), 400 for a missing or wrong signature.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class WebhookVerificationException extends RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 400)
    {
        parent::__construct($message, $httpStatus);
    }
}
