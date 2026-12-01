---
title: Troubleshooting
slug: troubleshooting
order: 70
summary: Webhooks returning 403 or 400, donations stuck on pending, the PayPal token error, and gaps in the receipt sequence.
---

## Webhooks return 403

The gateway has no signing secret or webhook ID for the mode the event was sent in. Spare Change refuses rather than skipping the check. Check the environment variables on the server that receives the webhook, not just your local one.

## Webhooks return 400

The signature doesn't match. Common causes:

- The wrong secret. Each Stripe endpoint has its own, and the CLI's `stripe listen` uses a different one again.
- A proxy or CDN rewriting the request body. Signatures are computed over the raw bytes.
- The server's clock is off by more than five minutes (Stripe's replay window).
- For PayPal: the webhook ID in the settings belongs to a different webhook or app.

Refused deliveries are logged in `storage/logs/web.log` with the reason.

## Webhooks return 503 (PayPal)

PayPal's verification API couldn't be reached. PayPal retries the delivery. If it happens constantly, the server can't reach `api-m.paypal.com`; either allow it, or switch to the offline certificate check.

## A donation is stuck on "pending"

Open it and press **Check with the gateway**. If that settles it, your webhook isn't arriving: compare the endpoint URL and events with **Settings → Gateways**, and look at **Settings → Webhook log**. Card donations nobody finished are closed as *abandoned* after 48 hours.

## "Invalid token" after returning from PayPal

Something on the site is changing the return URL. Spare Change only renames PayPal's `token` on its own thank-you URL (which carries `sc=1`).

## The receipt sequence has a gap

Numbers are only drawn for paid gifts, so pending, failed and abandoned donations never use one. A gap means a number was drawn and the donation was then deleted, which only test donations can be. Test donations use the `TEST-` sequence, though, so look for a database restore or a manual edit.

## Totals look wrong

Run `php craft spare-change/donations/recompute`. Totals are always recalculated from the ledger, never incremented, so this is always safe.
