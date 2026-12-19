<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Events;

/**
 * A payment failed. (5.x: `Ledger::EVENT_AFTER_FAIL`)
 */
final class DonationFailed extends DonationEvent {}
