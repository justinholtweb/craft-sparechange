---
title: Recurring giving
slug: recurring
order: 40
summary: How weekly, monthly, quarterly and yearly gifts work (Pro), why Spare Change never charges a card itself, and what happens on failure, cancellation and downgrade.
---

## The gateway owns the schedule

A recurring gift is a **Stripe Subscription** or a **PayPal billing subscription**. Stripe or PayPal charges the donor, retries a failed payment and emails them about expired cards. Spare Change never charges anybody from a cron job.

On your side, a subscription record mirrors the gateway's subscription. Every payment arrives as a webhook (Stripe's `invoice.paid`, PayPal's `PAYMENT.SALE.COMPLETED`) and is recorded as its own donation, with its own receipt number.

## The first payment

When the donor presses Give, Spare Change creates a pending donation and a pending subscription. The first payment marks that donation paid rather than adding a second one. Stripe doesn't guarantee the order its events arrive in, so the subscription carries the donation's reference in its metadata, which Stripe copies onto every invoice. That way the payment is matched correctly whichever event comes first.

## Renewals

Each later payment is inserted as a new donation under the gateway's invoice or sale ID. That ID can only be recorded once, so if a payment is reported twice, by two different events or by a redelivery, it still appears once in the ledger.

If a renewal is charged at a different amount than the subscription (someone changed it at the gateway), it is still recorded, because the money really moved. It is flagged for review.

## Failures and cancellation

- A failed renewal moves the subscription to **Past due**. The gateway keeps retrying.
- Cancelled (by the donor in the portal, by staff, or at the gateway) and expired are final. If an "active" event turns up late, it can't bring a cancelled gift back.
- Cancelling from Spare Change calls the gateway with your credentials, and the gateway's answer is what changes the local status. The webhook then confirms it.

## Fee recovery

If the donor chose to cover the fees on their first gift, every renewal includes them as well. The fee is worked out so that the charity receives the whole gift after the gateway's percentage and fixed fee: `ceil((gift + fixed) / (1 − rate)) − gift`.

## Downgrading to Lite

Existing subscriptions keep renewing at the gateway, and Spare Change keeps **recording those renewals**. A downgrade never makes money that really arrived disappear. Donors can no longer manage their gifts in the portal, so cancel any you need to from **Spare Change → Recurring**.
