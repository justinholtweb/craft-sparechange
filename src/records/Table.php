<?php

declare(strict_types=1);

namespace justinholtweb\sparechange\records;

/**
 * Spare Change's table names.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
abstract class Table
{
    public const CAMPAIGNS = '{{%sparechange_campaigns}}';
    public const DONORS = '{{%sparechange_donors}}';
    public const DONATIONS = '{{%sparechange_donations}}';
    public const DONATION_EVENTS = '{{%sparechange_donationevents}}';
    public const SUBSCRIPTIONS = '{{%sparechange_subscriptions}}';
    public const WEBHOOKS = '{{%sparechange_webhooks}}';
    public const RECEIPT_COUNTERS = '{{%sparechange_receiptcounters}}';
    public const PORTAL_TOKENS = '{{%sparechange_portaltokens}}';
    public const GATEWAY_CACHE = '{{%sparechange_gatewaycache}}';
}
