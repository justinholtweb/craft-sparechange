<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Models;

use DateTime;
use JustinHoltWeb\SpareChange\Enums\EventType;
use JustinHoltWeb\SpareChange\Enums\SubscriptionStatus;

/**
 * One fact a gateway proved, in Spare Change's vocabulary.
 *
 * Gateways build these from verified webhooks and authenticated API responses; the ledger is the
 * only thing that reads them. A single webhook can produce several (a Stripe `invoice.paid` is a
 * subscription payment *and* a link between a subscription and a donation).
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class GatewayEvent
{
    // Constants
    // =========================================================================

    /** A signed webhook. */
    public const SOURCE_WEBHOOK = 'webhook';

    /** The response to an authenticated API call the server made itself. */
    public const SOURCE_API = 'api';

    /** A named staff member. */
    public const SOURCE_STAFF = 'staff';

    /** Commerce's own payment pipeline. */
    public const SOURCE_COMMERCE = 'commerce';

    // Properties
    // =========================================================================

    /** Our donation reference, from the payment's metadata, when the gateway carried it back. */
    public ?string $donationReference = null;

    /** Our subscription reference, from metadata. */
    public ?string $subscriptionReference = null;

    /** The gateway's id for the payment attempt (PaymentIntent, Checkout Session, PayPal order). */
    public ?string $paymentRef = null;

    /** The gateway's id for the money movement — unique per charge; the ledger's idempotency key. */
    public ?string $transactionRef = null;

    /** The gateway's subscription id. */
    public ?string $subscriptionRef = null;

    /** The gateway's customer / payer id. */
    public ?string $customerRef = null;

    /** Amount in minor units: charged for payments, *cumulative* refunded for refunds. */
    public ?int $amount = null;

    public ?string $currency = null;

    /** For subscription status events: a {@see SubscriptionStatus} value. */
    public ?string $subscriptionStatus = null;

    /** Whether a subscription payment is the first one (Stripe `billing_reason`). Null = unknown. */
    public ?bool $isFirstPayment = null;

    /** The next billing date the gateway reports. */
    public ?DateTime $nextPaymentAt = null;

    /** Human-readable reason, for failures and disputes. */
    public ?string $message = null;

    /** Payer email the gateway reported, for renewals of donors we can't otherwise find. */
    public ?string $email = null;

    public ?DateTime $occurredAt = null;

    /** Set by the webhook pipeline: which `sparechange_webhooks` row this came from. */
    public ?int $webhookId = null;

    public string $source = self::SOURCE_WEBHOOK;

    // Public Methods
    // =========================================================================

    public function __construct(
        public EventType $type,
        public string $gateway,
        public bool $testMode = false,
    ) {}

    /** Builds an event with properties in one call. */
    public static function make(EventType $type, string $gateway, bool $testMode = false, array $props = []): self
    {
        $event = new self($type, $gateway, $testMode);

        foreach ($props as $name => $value) {
            if (property_exists($event, $name)) {
                $event->$name = $value;
            }
        }

        return $event;
    }
}
