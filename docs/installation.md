---
title: Installation
slug: installation
order: 10
summary: Requirements, installing, what you get on day one, the two editions, and the cron line worth adding.
---

## Requirements

- Craft CMS 6.0.0-beta.1 or later
- PHP 8.5 or later with the `openssl` extension

Commerce mode isn't in the Craft 6 beta; it returns once Craft Commerce 6 is released. Upgrading from Craft 5? See [UPGRADING.md](https://github.com/justinholtweb/craft-spare-change/blob/6.0.0/UPGRADING.md).

## Install

```sh
composer require "justinholtweb/craft-spare-change:^6.0@beta"
php artisan craft:plugin:install spare-change
```

## What you get straight away

- A **Donate** form with four suggested amounts and a custom amount.
- The **offline** gateway, switched on. Donors can pledge a gift by cheque or bank transfer, and a member of staff marks it received when the money arrives.
- A **Spare Change** section in the control panel with an overview, donations, donors, campaigns and settings.

To take card payments, follow [Gateways and webhooks](gateways) to add Stripe or PayPal.

## Your first campaign

1. **Spare Change → Campaigns → New campaign.** Give it a title, a goal, and dates if it has them.
2. Save it. The page appears at `donate/<slug>` with a progress bar, the donation form and a donor wall.
3. To restyle it, copy `vendor/justinholtweb/craft-spare-change/resources/site/campaign.twig` to `templates/_spare-change/campaign.twig` and edit your copy. See [Templates](templates).

## Editions

**Lite** is a complete donation desk for one-off gifts: forms, campaigns with goals, Stripe/PayPal/offline, donor records, numbered receipts, manual gifts, refunds and the webhook log.

**Pro** adds what a fundraising programme needs: recurring giving, fee recovery, tributes, funds, annual statements, the donor portal, peer-to-peer fundraiser pages, reports, Gift Aid and multi-currency.

If you downgrade, nothing is deleted. Gifts already recorded keep their funds, tributes and fees, and **renewals of existing subscriptions keep being recorded**. Donors can no longer manage those subscriptions themselves, so cancel them from **Spare Change → Recurring**.

## Cron (recommended)

Craft's garbage collection closes abandoned checkouts and prunes old webhook payloads. If a webhook can go missing (a firewall change, an outage), add a reconcile job as well:

```sh
*/30 * * * * php artisan spare-change:donations:reconcile --hours=6
```

It asks Stripe and PayPal about recent pending donations and applies their answers through the same ledger the webhooks use.
