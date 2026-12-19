---
title: Gateways and webhooks
slug: gateways
order: 20
summary: Stripe (Checkout or the Payment Element), PayPal and offline gifts, the webhook URLs, how deliveries are verified, and why a donation is only ever marked paid by the gateway.
---

## The rule

A donation becomes **paid** in only three ways:

1. A **webhook** whose signature checks out against the gateway's secret.
2. The answer to an **authenticated API call** the server made itself, such as capturing a PayPal order when the donor comes back, a refund made from the control panel, or a reconcile.
3. A **member of staff** marking an offline gift received. The timeline records who did it.

The donor's browser returning to the thank-you page proves nothing. The page says "confirming…" and checks the status until one of the three above happens.

## Credentials

Enter every key as an environment variable, for example `$STRIPE_SECRET_KEY`, so live keys never end up in project config. **Test mode** (Settings → Plugins → Spare Change → General) switches every gateway to its test or sandbox keys. Test donations are flagged, use a separate `TEST-` receipt sequence and are left out of every total. Test mode can also be an environment variable:

```
SPARE_CHANGE_TEST_MODE=true
```

## Stripe

| Setting | Env var (suggested) |
| --- | --- |
| Live publishable / secret key | `STRIPE_PUBLISHABLE_KEY`, `STRIPE_SECRET_KEY` |
| Live webhook signing secret | `STRIPE_WEBHOOK_SECRET` |
| Test publishable / secret key | `STRIPE_TEST_PUBLISHABLE_KEY`, `STRIPE_TEST_SECRET_KEY` |
| Test webhook signing secret | `STRIPE_TEST_WEBHOOK_SECRET` |

**Payment page.** *Checkout* (the default) sends the donor to a Stripe-hosted page and works without JavaScript. The *Payment Element* embeds the card form in your page. The PaymentIntent or Subscription is only created when the donor presses Give, so an abandoned page leaves nothing behind at Stripe.

**Webhook.** In Stripe go to Developers → Webhooks → Add endpoint, and use

```
https://example.com/actions/spare-change/webhooks/receive?gateway=stripe
```

with these events: `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `payment_intent.succeeded`, `payment_intent.processing`, `payment_intent.payment_failed`, `charge.refunded`, `charge.dispute.created`, `charge.dispute.closed`, `invoice.paid`, `invoice.payment_failed`, `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`.

Each delivery is checked against the live secret and then the test secret. Whichever secret matches decides whether the event counts as live or test, and a test event can never touch a live donation. Signatures older than five minutes are refused, so a captured delivery can't be replayed.

## PayPal

| Setting | Env var (suggested) |
| --- | --- |
| Live client ID / secret / webhook ID | `PAYPAL_CLIENT_ID`, `PAYPAL_SECRET`, `PAYPAL_WEBHOOK_ID` |
| Sandbox client ID / secret / webhook ID | `PAYPAL_SANDBOX_CLIENT_ID`, `PAYPAL_SANDBOX_SECRET`, `PAYPAL_SANDBOX_WEBHOOK_ID` |

In your PayPal app, add a webhook pointing at

```
https://example.com/actions/spare-change/webhooks/receive?gateway=paypal
```

with `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.PENDING`, `PAYMENT.CAPTURE.DENIED`, `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.SALE.COMPLETED`, `PAYMENT.SALE.REFUNDED`, `BILLING.SUBSCRIPTION.ACTIVATED`, `BILLING.SUBSCRIPTION.CANCELLED`, `BILLING.SUBSCRIPTION.SUSPENDED`, `BILLING.SUBSCRIPTION.EXPIRED` and `BILLING.SUBSCRIPTION.PAYMENT.FAILED`. Then paste its **webhook ID** into the settings.

**Verification** has two modes:

- **Ask PayPal** (the default and the recommended one). Each delivery is sent to PayPal's `verify-webhook-signature` API with your credentials and webhook ID. Only a `SUCCESS` answer is accepted. If PayPal can't be reached, Spare Change returns 503 so PayPal retries later, and the delivery is never accepted unverified.
- **Offline certificate check.** The certificate URL must be HTTPS on one of PayPal's API hosts exactly, and is fetched without following redirects. The certificate must chain to a trusted CA in the system bundle and carry PayPal's subject name before its key is used.

Either way, a delivery that names a certificate anywhere other than PayPal is refused straight away.

**The return URL.** PayPal adds `?token=<order id>` when it sends the donor back. Craft 6 lets an unknown `token` through, and Spare Change only ever captures the order stored on the donation, whatever the URL says.

## Offline

On by default. The pledge is recorded as pending, the donor sees your instructions on the thank-you page and in an email, and a member of staff presses **Mark as received** on the donation when the money arrives. Pending pledges never expire on their own.

Gifts that arrive with no pledge at all, such as cash at an event, go in through **Donations → Record a donation**. They are recorded, marked received and numbered in one step.

## Idempotency, in brief

- Each webhook event is recorded once, keyed on `(gateway, eventId)`. A redelivery gets a 200 and nothing else happens.
- Every change of status is a conditional `UPDATE`, so only one request can mark a donation paid, and only that request draws the receipt number and sends the receipt.
- Every charge is recorded once, keyed on `(gateway, transactionRef)`. A renewal reported by two different events is inserted once.
- An event whose amount or currency doesn't match the donation is flagged for review, and the donation is not marked paid.
- A delivery that fails while it is being processed is logged as failed and answered with a 500, so the gateway retries it. You can also retry it from **Spare Change → Settings → Webhook log** or with `php artisan spare-change:webhooks:retry`.

## Adding a gateway

Implement `JustinHoltWeb\SpareChange\Gateways\GatewayInterface` (extending `BaseGateway` saves most of the work) and register it, in a module's or plugin's `boot()`:

```php
use Illuminate\Support\Facades\Event;
use JustinHoltWeb\SpareChange\Events\GatewayTypesResolving;

Event::listen(GatewayTypesResolving::class, function (GatewayTypesResolving $e) {
    $e->gateways[] = new MyGateway();
});
```

A gateway never changes a donation itself. It starts payments, verifies webhooks, and turns what it has verified into `GatewayEvent`s for the ledger to apply.
