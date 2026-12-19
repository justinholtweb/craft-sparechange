# Release Notes for Spare Change

## 6.0.0-beta.2 - 2026-12-19

### Changed

- Spare Change is sold as one edition, Lite, until Pro is approved in the Plugin Store. Pro's features are built but switched off, and the control panel no longer advertises an edition that can't be bought yet.
- An accessibility pass against WCAG 2.2 AA, recorded in `ACCESSIBILITY.md`. On the donation form, each error is tied to its field, a summary links to each one and takes focus, required fields are marked, and the custom amount's limits are shown. Control borders and focus rings meet 3:1, and the chosen amount and frequency stay visible in forced-colours modes.
- The donation form's script messages are translated.
- Control panel tables have header rows, buttons in a row name what they act on, and report bars are labelled.
- Control panel messages are announced by screen readers, and error messages stay until dismissed.

### Fixed

- A refused donation form kept the amount and the donor's name and email but dropped their address, dedication, Gift Aid declaration and cover-the-fees choice. It now keeps everything.

## 6.0.0-beta.1 - 2026-12-19

Spare Change for Craft CMS 6, rebuilt as a native Craft 6 plugin. It runs on Laravel and has no
dependency on the Yii 2 adapter. Craft 6 is in beta, and so is this release. Update to Spare Change
5.0.0 or later before upgrading Craft, and see [the upgrade guide](UPGRADING.md).

### Changed

- Requires Craft CMS 6.0.0-beta.1 or later and PHP 8.5 or later.
- The general, gateway, receipt, email and privacy settings are tabs on Craft's standard plugin settings screen. Forms, funds, the campaign field layout and the webhook log stay under **Spare Change → Settings**.
- Campaigns open in Craft's own element editor. The donations, donors and campaigns lists are Craft's element index.
- Front-end template overrides go in `templates/_spare-change/`. Overrides in Spare Change 5's `templates/spare-change/_front/` still win.
- Spare Change's events are Laravel event classes: `DonationPaid`, `DonationRefunded`, `DonationFailed`, `DonationStarting` and `GatewayTypesResolving`.
- Console commands are Artisan commands (`spare-change:donations:reconcile` and so on). The 5.x names still work.
- Donor links are signed with `APP_KEY`. Links signed by Spare Change 5 still open when the old key is in `APP_PREVIOUS_KEYS`.
- The per-IP rate limit and the portal-link throttle are atomic, so simultaneous requests can't slip past them.
- Signing in to the donor portal with an emailed link starts a new session.

### Removed

- Commerce mode, until Craft Commerce 6 is released. Donations recorded through Commerce stay in the ledger, and a form set to Commerce mode shows a notice instead of taking gifts.
- The PayPal return-token workaround, which Craft 6 doesn't need.

### Security

- The element editor sets only what a person may edit: a campaign's totals, parent and owner, a donation's payment state and amounts, and a donor's account link and totals can't be set from a request.

## 5.0.0 - 2026-12-19

### Added

- Donation forms in project config: suggested amounts, a custom amount with a minimum and maximum, anonymous giving, comments, address and phone.
- Campaigns as elements, with goals counted in money raised, number of donations or number of donors, start and end dates, progress bars, a donor wall and a field layout for the page.
- Donations and donors as elements, with sources, search and Craft's exporter.
- Stripe through Checkout (works without JavaScript) or the embedded Payment Element. PayPal through Orders v2. An offline gateway for cheques and bank transfers. Register more with `Gateways::EVENT_REGISTER_GATEWAY_TYPES`.
- Signed webhooks for Stripe (HMAC-SHA256 with a replay window) and PayPal. PayPal webhooks are checked by PayPal's verify-webhook-signature API by default, with an offline certificate check available. A webhook arriving for a gateway with no secret configured gets a 403. Every delivery is logged.
- An idempotent ledger. Each webhook event is recorded once, every state change is a conditional update, and each charge can only be recorded once (`gateway` plus `transactionRef` is a unique key). If the amount reported doesn't match the donation, the gift is flagged for review rather than marked paid.
- Gapless receipt numbers (`SC-2026-00001`), drawn only when money arrives. Test donations use a separate sequence. Receipts go out by email and as a printable page.
- Staff can record offline and manual gifts and refund donations. "Check with the gateway" and `spare-change/donations/reconcile` look up the status of a payment whose webhook never arrived.
- Commerce mode, which adds Commerce's donation purchasable to the cart with campaign, form and fund options. The line items are validated, and each paid donation line becomes one ledger row.
- Donor personal data follows Craft's user deletion. A soft-deleted user marks the donor for erasure. A hard-deleted or purged user leads to anonymization, which keeps amounts and receipt numbers. `spare-change/donors/anonymize` handles erasure requests from donors who never had an account.
- Defences on the public form: a honeypot, a signed render timestamp, a per-IP rate limit and a card-testing guard.
- Pro: recurring gifts through Stripe and PayPal subscriptions, recorded from webhooks with no local cron charging. Also fee recovery, tributes with e-cards, funds, annual statements, the donor portal, peer-to-peer fundraiser pages, reports, a Gift Aid export and multi-currency giving at configured exchange rates.
- `craft.spareChange` Twig API, and front-end templates you can override.
