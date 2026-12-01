# Spare Change — plan

Donations and fundraising for Craft CMS 5. The Craft answer to GiveWP.

Package `justinholtweb/craft-spare-change`, handle `spare-change` (checked against the Plugin Store
API on 2026-12-01: no plugin uses it; "Small Change" exists under `small-change`, a different
plugin), namespace `justinholtweb\sparechange`. Lite + Pro.

## What exists today, and why it isn't enough

**GiveWP (free core)** gives WordPress a donation form builder with levels and a custom amount,
campaigns with goals and progress bars, a donor database, email receipts, Stripe / PayPal / offline
/ test gateways, a donor dashboard, reports and exports, and blocks for donor walls and goal
progress. **Its paid add-ons** are where a real charity's money goes: Recurring Donations, Fee
Recovery, Tributes (in honour / in memory, with e-cards), Peer-to-Peer fundraising, Funds &
Designations, Gift Aid, PDF Receipts, Annual Receipts (tax statements), Currency Switcher, Manual
Donations and Form Field Manager.

**Craft's existing option** is Commerce's `craft\commerce\elements\Donation`: one purchasable per
store, a `donationAmount` line item option, tax-free and not shippable, off by default. It is a
*cart line*, not a fundraising system: no campaigns, no goals, no donor record beyond the order's
customer, no receipt numbering, no recurring giving, no fee recovery, no tribute, no fund, no
annual statement, and every donation drags a checkout and an order along with it. It is the right
cart primitive for a shop that also takes donations, and nothing more. (Enupal Stripe Payments and
Donate Fast take one-off Stripe payments; neither is a donor ledger.)

## Positioning

**The donor ledger is the product; the gateways are plumbing.** Every route a gift can take —
Stripe, PayPal, a cheque in the post, a staff member keying in a gift at a gala, a Commerce
checkout — ends as the same row in the same ledger, with the same receipt number sequence, the same
donor, the same campaign total and the same annual statement. A charity's finance person needs one
answer to "what did we receive in March, for which fund, and did everybody get a receipt?", and
that is the question Spare Change is built to answer correctly.

Second sentence of the pitch: **it never guesses whether money moved.** A donation is marked paid
only by an event the gateway can prove it sent (a signed webhook, or a response to an
authenticated API call the server made itself), or by a named staff member recording an offline
gift. Never by a browser coming back to a "thank you" URL.

## Load-bearing architecture decisions

### 1. Money is an integer and a currency, everywhere

`amount` columns are `bigint` minor units (cents, pence, yen) with an explicit `char(3)` currency on
the same row. `helpers\Money` converts between minor units and decimal strings *without floats*
using a per-currency exponent table (JPY 0, KWD 3, everything else 2 unless listed). Gateway
amounts arrive as integers (Stripe) or decimal strings (PayPal: `"10.00"`) and are parsed exactly.
A float appears in one place only: converting a foreign-currency gift into the base currency for
goal totals and reports (Pro multi-currency), and the result is rounded straight back to an integer
and stored next to the rate that produced it.

A donation stores three amounts: `amount` (the gift the donor chose), `feeAmount` (fees the donor
chose to cover, Pro) and `totalAmount` (what the gateway charged, `amount + feeAmount`), plus
`refundedAmount` and `baseAmount` (the gift in the site's base currency). Goals count `baseAmount`
— the gift, not the fee cover, which the charity never keeps.

### 2. One ledger, one state machine, idempotent by construction

`services\Ledger::apply(GatewayEvent)` is the only code that changes a donation's payment state.
Gateways do not touch donations; they *normalise* what they receive into `models\GatewayEvent`
(`payment.succeeded`, `payment.failed`, `payment.processing`, `refund`, `dispute`,
`subscription.payment`, `subscription.payment_failed`, `subscription.status`) and hand it over.

Idempotency is layered, and every layer is enforced by the database rather than by a `SELECT` first:

1. **Webhook ledger.** `sparechange_webhooks` has a unique key on `(gateway, eventId)`. A delivery
   is verified, inserted, then *claimed* with a conditional `UPDATE … WHERE status IN ('received',
   'failed')` that bumps an `attempts` counter (MySQL reports a no-op update as zero rows, so the
   counter is what makes the claim distinguishable). A duplicate delivery hits the unique key and
   is answered 200 without doing anything; two concurrent deliveries of the same event cannot both
   claim it.
2. **Transitions are conditional updates.** Pending → paid is `UPDATE … SET status='paid' WHERE
   id=? AND status IN ('pending','processing','failed')`. Only the request that changed the row
   allocates a receipt number, recomputes totals and sends the receipt. A second, different event
   saying the same thing (Stripe's `checkout.session.completed` *and* `payment_intent.succeeded`
   for one payment) finds nothing to update.
3. **One charge, one row.** `(gateway, transactionRef)` is a unique index on donations.
   `transactionRef` is the gateway's id for the money movement — a PaymentIntent, a PayPal capture,
   a Stripe invoice, a PayPal sale, a Commerce line item. Renewals are *inserted* under it, so a
   renewal event processed twice by two different routes collides on the index instead of
   recording the gift twice.
4. **Amount check.** An event whose amount or currency doesn't match the donation it names doesn't
   mark it paid; the donation is flagged *needs review* and the event recorded.

### 3. "Verified" means one of three things

- a webhook whose signature checked out against the gateway's secret (Stripe:
  HMAC-SHA256 over `t.payload`, constant-time compare, 5-minute tolerance, every `v1` candidate
  tried so secret rotation works; PayPal: by default PayPal's own `verify-webhook-signature` API
  with our credentials and webhook id, so no certificate trust is involved; optionally offline,
  RSA-SHA256 over `transmissionId|time|webhookId|crc32(body)` against PayPal's certificate,
  fetched with no redirects from PayPal's exact API hosts over HTTPS, chained to a trusted CA and
  checked for its subject and validity dates before its key is used);
- the response to an **authenticated API call the server itself made** (capturing a PayPal order on
  return, a CP refund, `spare-change/donations/reconcile`, the return page asking Stripe about the
  PaymentIntent it was given) — the same trust as the webhook, because the secret key made the
  request;
- a **staff action** recorded with the user's id (marking an offline gift received, entering a
  manual donation).

Unconfigured = refused. A webhook arriving for a gateway with no signing secret is a 403, never
"no secret, so skip the check". Bad signature = 400 before anything is decoded or stored. The
browser's return trip proves nothing and changes nothing; the thank-you page shows "confirming…" and
polls Spare Change's own status endpoint.

### 4. Recurring giving is the gateway's schedule, reconciled from webhooks

Spare Change never charges a card on a cron. A recurring gift is a Stripe Subscription or a PayPal
billing subscription; the gateway owns the schedule, retries and dunning. Locally a
`sparechange_subscriptions` row mirrors it, and **every renewal arrives as a webhook** (`invoice.paid`
/ `PAYMENT.SALE.COMPLETED`), which inserts a new donation linked to the subscription — under the
invoice's or sale's id, so it can only be inserted once. Status changes (past due, cancelled,
expired) come the same way. The first payment marks the *initial* donation (created when the donor
pressed Give) paid instead of inserting a second one; Stripe's event order isn't guaranteed, so
the subscription's metadata carries the initial donation's reference onto every invoice, and either
event can arrive first.

### 5. Donations, donors and campaigns are elements; forms and funds are project config

- **Campaign** (element, URIs, field layout) — created by fundraising staff in production, and in
  Pro by supporters (peer-to-peer pages are child campaigns). That is content, not deployment
  config, so it is an element with its own pages, status, search and index.
- **Donation** (element) — the ledger row. Element index, search, sources by status, Craft's
  exporter, condition builder. Not editable through the element editor: payment state belongs to
  the ledger.
- **Donor** (element) — one per normalised email, optionally linked to a Craft user. Denormalised
  lifetime total / count / first and last gift, recomputed from donations (not incremented, so a
  re-run is harmless).
- **Donation forms** and **funds** are project config (`spare-change.forms.{uid}`,
  `spare-change.funds.{uid}`): they are defined once, referenced by handle in templates, and must
  be identical on staging and production. Donations keep the form's and fund's *uid*, so a deleted
  fund still reports as "Deleted fund" rather than taking history with it.
- **Gateway settings** live in plugin settings with credentials as environment variables
  (`$STRIPE_SECRET_KEY`), so the live key is never in YAML.

### 6. Gateways sit behind an interface

`gateways\GatewayInterface`: `startPayment()` (returns a redirect URL or a client secret),
`verifyWebhook()` (raw request → verified payload or exception), `normaliseWebhook()` (payload →
`GatewayEvent[]`), `refund()`, `cancelSubscription()`, `fetchPayment()` (for reconcile).
`Stripe`, `PayPal` and `Offline` ship; `Gateways::EVENT_REGISTER_GATEWAY_TYPES` adds more. All HTTP
goes through `gateways\http\TransportInterface` — Guzzle in production, a recording fake in the
test suite — so the whole gateway layer is tested against fixture payloads with no network.

Stripe has two modes: **Checkout** (default; a plain form POST and a redirect, works without
JavaScript) and the **Payment Element** (embedded, deferred-intent: the PaymentIntent or
Subscription is created only when the donor presses Give, so abandoned pages create nothing at
Stripe). PayPal uses Orders v2 (redirect, captured server-side on return) and the Subscriptions API
(plans created on demand per amount/currency/interval and cached).

PayPal appends `?token=<order id>` to its return URL, and since Craft 5.9 an unknown `token` is a
hard 400 before any controller runs. Spare Change renames it at plugin init — only on its own
return route, only for a value shaped like a PayPal id — the Dispatch rescue pattern.

### 7. Commerce mode is a soft dependency

When Commerce is installed, a form can be switched to **Commerce mode**: it posts to
`commerce/cart/update-cart` with Commerce's own Donation purchasable and Spare Change options
(`campaign`, `fund`, `form`, tribute…) on the line item. Spare Change validates those options as
line item rules (so a forged campaign id is a cart error, not a ledger row), and on
`Order::EVENT_AFTER_ORDER_PAID` writes one donation per donation line item under
`transactionRef = commerce-li-<lineItemId>` — Commerce's own payment verification is the proof, and
the unique index makes a doubled event harmless. Refunds follow `Payments::EVENT_AFTER_REFUND_TRANSACTION`.
Commerce is detected at runtime (`class_exists` + plugin enabled) and never imported at the top of
a file that loads without it. Recurring and fee recovery are standalone-only: Commerce has its own
subscription system and its own fees.

### 8. Receipt numbers are allocated when money arrives, never before

Format `{prefix}{year}-{number}` (configurable, zero-padded, optional yearly reset). A number is
allocated **inside the pending→paid transition**, from a counter row incremented with a single
`UPDATE` in the same transaction — gapless and race-free, because abandoned checkouts never draw
one. Test-mode donations use a separate `TEST-` sequence so they cannot leave holes in the live
one. A refunded gift keeps its number; the receipt shows it voided. Receipts are print-styled HTML
(inline CSS, "Save as PDF" from the browser): dompdf's advisory history blocks installs across the
family, and a charity's receipt doesn't need a PDF library to be a receipt.

### 9. Donor PII follows Craft's user deletion

`donors.userId` is `SET NULL`. When a Craft user is **soft-deleted**, their donor is marked for
erasure (`erasureRequestedAt`) but kept linked, because the user can be restored (restoring clears
the mark). When the user is **hard-deleted** — directly, or by Craft's garbage collection purging
the trash, which fires no element events and simply nulls the foreign key — Spare Change's own GC
step anonymises every donor that is marked and no longer linked. Anonymising removes name, email,
phone, address, the per-donation donor snapshot, comments and tribute recipient details, and keeps
the amount, date, campaign, fund, gateway reference and receipt number, which a charity is
generally obliged to retain. `onUserDelete` can be set to `detach` instead (unlink only), and
`spare-change/donors/anonymize` handles erasure requests from donors who never had an account.

A guest who gives using an existing donor's email adds a donation to that donor but **cannot
overwrite** the stored name or address (the donation keeps its own snapshot); otherwise anybody
could edit a donor record by donating a dollar.

### 10. The public form is hostile territory

Amounts are validated against the *form's* configuration (levels, custom amount min/max, allowed
frequencies and currencies), never the request's. Campaign, fund and form are resolved by handle /
id and re-asked whether they accept gifts. Honeypot, signed render timestamp, per-IP rate limit on
starting a payment, and a **card-testing guard**: an IP with N failed payments in the last hour can't
start another. Fraudsters test stolen cards on donation forms precisely because a $1 gift looks
innocent.

## Lite / Pro

The line: **Lite is a complete, honest donation desk for an organisation taking one-off gifts.**
Everything that makes a single gift correct is in Lite — because a plugin that takes money must
be right in its cheapest edition. Pro is what a fundraising *programme* needs: sustained giving,
donor self-service, the year-end tax cycle and the reporting a development director asks for.

| Lite | Pro |
| --- | --- |
| Donation forms (levels, custom amount, min/max, anonymous giving, comment) | Recurring giving (weekly/monthly/quarterly/yearly) via Stripe & PayPal subscriptions |
| One-time donations: Stripe (Checkout + Payment Element), PayPal, offline | Fee recovery ("cover the fees"), per-gateway rates |
| Campaigns with goals (amount, donations, donors), dates, progress, donor wall | Tributes (in honour / in memory) with e-card email |
| Donor records, lifetime totals, user linking, PII anonymisation | Funds & designations, with fund reporting |
| Numbered email + print receipts | Annual tax statements (print + bulk email) |
| Offline gifts and manual (staff-entered) donations | Donor portal: history, receipts, statements, manage/cancel recurring |
| Webhook ledger, reconcile, refunds | Peer-to-peer fundraiser pages (child campaigns, leaderboard, approval) |
| Commerce mode | Reports: period, campaign, fund, gateway, recurring, retention; Gift Aid export |
| Element exporter (CSV), Twig API, overridable templates | Multi-currency (donor-chosen currency, base-currency conversion) |

Why manual/offline gifts and refunds are Lite when GiveWP sells Manual Donations: a ledger that
can't hold the cheque from the trustee isn't a ledger, and a charity's year-end numbers are wrong
without it. Why the donor portal is Pro when GiveWP's dashboard is free: in Spare Change Lite every
receipt is already reachable from its email link, and the portal's real jobs — cancelling a
recurring gift and downloading a year's statement — are Pro features.

**Downgrade:** Pro data stays in the database and keeps reporting truthfully (a fund on a past
donation still shows). New Pro-only input is refused or ignored server-side (a forged `frequency`
on a Lite site is a one-off; a forged `coverFees` adds nothing). Active subscriptions keep
renewing at the gateway and **renewal webhooks are still recorded** — a downgrade must never make
the ledger lose money that really arrived. Donors can't manage them from a portal that no longer
exists, so the docs and the downgrade notice say to cancel them from the CP.

## Screens

CP: Overview (Lite: last 30 days + campaign progress; Pro adds the reports), Donations (index →
detail with timeline, mark received, refund, resend receipt), Donors (index → detail, anonymise),
Campaigns (element editor), Subscriptions (Pro), Reports (Pro), Settings (General, Gateways, Forms,
Funds (Pro), Receipts, Emails, Campaign fields).

Front end (copy one template into `templates/spare-change/` to override it): campaign page,
donation form partial, thank-you + receipt, annual statement, donor portal, fundraiser create/edit.
`craft.spareChange` Twig API.

## Out of scope for 5.0.0

Text-to-give, in-person tap-to-pay, donor-chosen recurring *start dates*, gateway-hosted PDF
receipts, Authorize.net/Square/Mollie gateways (the interface is there), Commerce subscriptions,
automatic exchange rates (rates are configured, because a fetched rate needs a network call on
every gift and a provider account).
