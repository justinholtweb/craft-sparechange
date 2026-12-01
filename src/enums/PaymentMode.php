<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\enums;

/**
 * How a form takes the money.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
enum PaymentMode: string
{
    /** Spare Change's own gateways. */
    case Standalone = 'standalone';
    /** A Commerce cart and checkout, through Commerce's Donation purchasable. */
    case Commerce = 'commerce';
}
