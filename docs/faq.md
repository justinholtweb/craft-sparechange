---
title: FAQ
slug: faq
order: 60
summary: Common questions about Commerce mode, PDFs, test mode, multiple currencies and what happens when a webhook goes missing.
---

## Should I use Commerce mode?

Commerce mode isn't in the Craft 6 beta. It returns once Craft Commerce 6 is released; until then it is a Spare Change 5 (Craft 5) feature.

Use it if donations should go through the same cart as your shop, for example "add a donation to your order". Commerce's own donation item goes into the cart with the campaign, form and fund as line item options. Those options are validated as cart rules, and each paid donation line becomes a row in Spare Change's ledger, with a receipt number, donor and campaign total. Recurring gifts and fee recovery need Spare Change's own gateways, because Commerce has its own subscription and fee systems.

Commerce's donation item is switched off by default. Enable it in Commerce → Store Settings → Donations.

## Are receipts PDFs?

Receipts and statements are print-styled pages. The donor uses their browser's "Save as PDF". A PDF library adds a dependency with a long history of security advisories, and a receipt doesn't need one to be a receipt.

## What if a webhook never arrives?

The thank-you page asks the gateway directly when the donor returns, using your own key. Staff can press **Check with Stripe/PayPal** on a donation, and `spare-change/donations/reconcile` does the same in bulk. All three go through the same ledger as the webhooks, so a late webhook afterwards changes nothing.

## Why does a donation say "Needs review"?

The gateway reported a different amount or currency from the donation, a second payment was reported for a donation that was already paid, a dispute was opened, or a partial Commerce refund couldn't be matched to a line. The donation's timeline explains which. Fix whatever needs fixing, then press **Mark as reviewed**.

## Can I test without real money?

Yes. Turn on test mode and use Stripe's test keys or PayPal sandbox credentials. Test donations are flagged, left out of every total and numbered `TEST-…`.

## How are other currencies counted towards a goal?

At the exchange rate configured when the gift was made. The rate is stored on the donation, so a later change of rate doesn't rewrite history.

## Can donors change the amount of a recurring gift?

Not in 5.0. They can cancel it in the portal and start a new one.
