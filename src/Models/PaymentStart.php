<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Models;

/**
 * What a gateway hands back when a payment is started: where to send the donor next.
 *
 * Exactly one of `redirectUrl` (Stripe Checkout, PayPal approval) or `clientSecret` (Stripe's
 * Payment Element) is set, or neither for gateways that finish on our own page (offline).
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class PaymentStart
{
    /**
     * @param  array<string,mixed>  $clientData  Anything else the front-end script needs.
     */
    public function __construct(
        public ?string $redirectUrl = null,
        public ?string $clientSecret = null,
        public ?string $paymentRef = null,
        public ?string $subscriptionRef = null,
        public ?string $customerRef = null,
        public array $clientData = [],
    ) {}
}
