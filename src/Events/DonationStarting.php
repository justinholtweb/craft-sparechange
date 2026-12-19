<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Events;

use JustinHoltWeb\SpareChange\Elements\Donation;

/**
 * A donor pressed Give and the donation is about to be saved and sent to the gateway. Set
 * `$isValid` to false to stop it, with an `$error` for the donor. (5.x: `Donations::EVENT_BEFORE_START`)
 */
final class DonationStarting
{
    public bool $isValid = true;

    public ?string $error = null;

    public function __construct(
        public readonly Donation $donation,
    ) {}
}
