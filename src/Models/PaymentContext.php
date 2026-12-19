<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Models;

/**
 * Everything a gateway needs to start a payment that isn't on the donation itself.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class PaymentContext
{
    public function __construct(
        /** Where the gateway sends the donor after paying. */
        public string $returnUrl,
        /** Where the gateway sends the donor who backs out. */
        public string $cancelUrl,
        /** What the donor sees on the gateway's page and their statement. */
        public string $description,
        public bool $testMode = false,
    ) {
    }
}
