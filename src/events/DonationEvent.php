<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\events;

use justinholtweb\sparechange\elements\Donation;
use justinholtweb\sparechange\models\GatewayEvent;
use yii\base\Event;

/**
 * Fired by the ledger after a donation changes state (paid, refunded, failed …).
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class DonationEvent extends Event
{
    public ?Donation $donation = null;

    /** The status before the change. */
    public ?string $fromStatus = null;

    /** The gateway fact that caused it, when there was one. */
    public ?GatewayEvent $gatewayEvent = null;
}
