<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Enums;

/**
 * The vocabulary every gateway's webhooks are normalised into.
 *
 * The ledger speaks only this; a gateway that cannot say which of these a payload means returns
 * nothing and the delivery is recorded as ignored.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
enum EventType: string
{
    case PaymentSucceeded = 'payment.succeeded';
    case PaymentProcessing = 'payment.processing';
    case PaymentFailed = 'payment.failed';
    /** Carries the *cumulative* refunded amount, so applying it twice is harmless. */
    case Refunded = 'refund';
    case DisputeOpened = 'dispute.opened';
    case DisputeClosed = 'dispute.closed';
    /** A subscription invoice or sale was paid — the first payment or a renewal. */
    case SubscriptionPayment = 'subscription.payment';
    case SubscriptionPaymentFailed = 'subscription.payment_failed';
    /** The gateway reports a subscription's new status. */
    case SubscriptionStatus = 'subscription.status';
    /** The gateway linked a subscription to one of our donations (Checkout, PayPal activation). */
    case SubscriptionLinked = 'subscription.linked';
}
