<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Events;

/**
 * A refund was recorded on a donation (full or partial). (5.x: `Ledger::EVENT_AFTER_REFUND`)
 */
final class DonationRefunded extends DonationEvent {}
