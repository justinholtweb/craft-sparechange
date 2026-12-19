<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Events;

use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Models\GatewayEvent;

/**
 * Something the ledger did to a donation. Listen for the subclasses with `Event::listen()`.
 */
abstract class DonationEvent
{
    public function __construct(
        public readonly Donation $donation,
        /** The payment status before the change. */
        public readonly ?string $fromStatus = null,
        /** What the gateway (or a staff member) proved. */
        public readonly ?GatewayEvent $gatewayEvent = null,
    ) {}
}
