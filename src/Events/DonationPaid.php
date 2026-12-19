<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Events;

/**
 * A donation was marked paid: a first payment or a renewal. Fired once per payment, after the receipt number is drawn. (5.x: `Ledger::EVENT_AFTER_PAY`)
 */
final class DonationPaid extends DonationEvent {}
