<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Events;

use craft\events\CancelableEvent;
use JustinHoltWeb\SpareChange\Elements\Donation;

/**
 * Fired before a pending donation is created from the public form. Set `isValid = false` (and
 * `error`) to refuse it — a fraud screen, a blocklist.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class StartDonationEvent extends CancelableEvent
{
    public ?Donation $donation = null;
    public ?string $error = null;
}
