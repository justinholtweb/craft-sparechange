<p align="center"><img src="src/icon.svg" width="96" alt="Spare Change"></p>

<h1 align="center">Spare Change</h1>

<p align="center">Donations and fundraising for Craft CMS 5.</p>

---

The donor ledger is the product. The gateways are plumbing.

Every way a gift can reach you ends up as the same row in the same ledger: Stripe, PayPal, a cheque in the post, cash a volunteer took at the gala, a donation added to a Commerce cart. Each one gets the same receipt number sequence, the same donor record, the same campaign total and the same annual statement. When your finance person asks what came in during March, for which fund, and whether everybody got a receipt, there is one place to look.

It also never guesses whether money moved. A donation is marked paid only by an event the gateway can prove it sent (a signed webhook, or the answer to an API call the server made with its own key), or by a named staff member recording an offline gift. A browser landing on the thank-you page proves nothing, so it changes nothing.

It is GiveWP for Craft. Campaigns, donors and donations are **elements**, so field layouts, search, element indexes, the exporter and permissions all come from Craft.

## Requirements

Craft CMS 5.3 or later and PHP 8.2 or later. Commerce 5 is optional. It is detected at runtime and only needed for Commerce mode.

## Installation

```sh
composer require justinholtweb/craft-spare-change
php craft plugin/install spare-change
```

Then go to **Spare Change → Settings → Gateways**, add your Stripe and/or PayPal keys as environment variables, and register the webhook URLs shown there. Spare Change installs with a "Donate" form, and offline pledges work straight away.

## Editions

| Lite | Pro |
| --- | --- |
| Donation forms, one-time gifts, Stripe (Checkout or Payment Element), PayPal, offline | Recurring giving through Stripe and PayPal subscriptions |
| Campaigns with goals, progress bars, donor walls | Fee recovery ("cover the fees") |
| Donor records, PII anonymization on user deletion | Tributes (in honor / in memory) with e-cards |
| Gapless receipt numbers, email and printable receipts | Funds and designations |
| Manual gifts, refunds, webhook log, reconcile | Annual tax statements |
| Commerce mode | Donor portal, peer-to-peer fundraiser pages |
| | Reports, Gift Aid export, multi-currency |

## Documentation

See [`docs/`](docs): installation, configuration, gateways and webhooks, templates and the Twig API, recurring giving, privacy, FAQ and troubleshooting.

[ACCESSIBILITY.md](ACCESSIBILITY.md) covers what the public pages and the control panel do for accessibility (target WCAG 2.2 AA), what has been checked, and what hasn't yet.
