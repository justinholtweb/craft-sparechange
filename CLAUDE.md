# Spare Change — Craft CMS 5 Plugin

## Project Overview

Donations and fundraising for Craft CMS 5, the Craft answer to GiveWP. Distributed as
`justinholtweb/craft-spare-change`, handle `spare-change`, namespace `justinholtweb\sparechange`.
Lite + Pro. `docs/plan.md` has the positioning, the load-bearing decisions and the edition line;
read it before changing anything structural.

## Tech Stack

- PHP 8.2+, Craft CMS 5.3+, no build step. The front end is one plain script and one stylesheet;
  Stripe.js is loaded from js.stripe.com only when the Payment Element is used.
- No payment SDKs. Stripe and PayPal are spoken to over HTTP through
  `gateways/http/TransportInterface` (Guzzle in production, `FakeTransport` in the tests).
- Commerce is a soft dependency (`services/CommerceBridge`), detected at runtime; its classes are
  only referenced inside handlers that run after the check. It's in `require-dev` for phpstan.

## The load-bearing rules

1. **Money is `int` minor units + a `char(3)` currency.** `helpers/Money` converts without floats.
   Never divide by 100 anywhere — JPY has no minor unit, KWD has three.
2. **Only `services/Ledger` changes a donation's payment state.** Gateways normalise what they
   proved into `models/GatewayEvent`s. The element save writes ledger columns on *insert only*
   (`Donation::PROFILE_COLUMNS` on update) — otherwise a CP save could race a webhook and revert a
   payment.
3. **Idempotency is enforced by the database**: unique `(gateway, eventId)` on webhooks, unique
   `(gateway, transactionRef)` on donations, conditional `UPDATE … WHERE paymentStatus IN (…)` for
   every transition, a claim `UPDATE` that bumps `attempts` (MySQL reports no-op updates as 0
   rows). Only the request that changed the row draws the receipt number and sends email.
4. **"Verified" = signed webhook, authenticated API response, or a named staff member.** Never the
   return URL. `completeReturn()` only ever looks up the object stored on the donation
   (`paymentRef`) and checks its metadata names this donation.
5. **Test events never touch live donations** (`Ledger::sameMode`). Stripe's mode is decided by
   *which secret* verified the delivery; PayPal's by which webhook id did.
6. **Recurring = the gateway's schedule.** Renewals are inserted from `invoice.paid` /
   `PAYMENT.SALE.COMPLETED`; the first payment pays the initial donation. Cancelled/expired are
   terminal. Renewals are recorded even after a downgrade to Lite.
7. **Receipt numbers are drawn inside the pending→paid transaction**, from a counter row
   (`ensureCounter()` runs *before* the transaction so a creation race can't abort it on Postgres).
8. **Donors are created on payment, never on intent**; a guest gift can't overwrite a donor's name
   or address; a user is linked only when their account email matches.
9. **PII follows user deletion**: soft delete → `erasureRequestedAt`; hard delete → anonymize in
   `EVENT_BEFORE_DELETE_ELEMENT` (a hard delete nulls the FK before any after-event); GC purge
   (no events) → `Donors::collectGarbage()` finds marked donors whose `userId` was nulled.
10. **Forms and funds are project config** (no mirror tables — donations store uids). Campaigns,
   donations and donors are elements. `Forms::register()` / `Funds::register()` define them in
   code for a request (modules, and the test suite — a project-config write takes the
   harness-wide lock for the rest of the process).

## PayPal webhook verification (security-reviewed)

Default mode `api`: POST to `/v1/notifications/verify-webhook-signature` with our credentials and
webhook id; only `SUCCESS` passes; PayPal unreachable → 503 (retried), never accepted. Mode
`certificate`: cert URL must be https on an exact PayPal API host (checked in both modes, before
anything else), fetched by a transport that **never follows redirects**, must chain to a trusted
CA (`PayPalSignature::assertChain`, system bundle; `PayPal::$caFile` is code-only for tests) and
carry CN `messageverificationcerts.paypal.com`.

## Traps found while building this

- **PayPal appends `?token=` to the return URL** and Craft 5.9+ 400s an unknown token before any
  controller runs. `Plugin::rescuePayPalReturnToken()` renames it on our return URL (`sc=1`) only,
  Dispatch-style. screens.php proves both halves.
- **`status` is Element's** — the donation column is `paymentStatus`; `DonationQuery` maps
  `status()` to it and defaults to `status(null)`.
- **A console option named `$id` is a compile fatal** (`yii\base\Controller::$id`); found by the
  class walk in checks.php. It's `--webhook`.
- **`|pad` and `|max` aren't Twig filters** (`max()` is a function) — compile fine, 500 at render.
- **A title-bearing custom element needs `TitleField` registered as a native layout field**
  (`FieldLayout::EVENT_DEFINE_NATIVE_FIELDS`), or the editor has no title input.
- **Rendering `csrfInput()` from a console script fails** (console Response has no
  `setNoCacheHeaders()`), so form markup is asserted over HTTP in screens.php.
- **No inline `style=` in CP templates** — progress bars in the CP are `<progress class="sc-meter">`.
- **Commerce's Donation purchasable can be missing** (the harness had none); checks.php creates one
  for the run and deletes it.

## Testing

No local PHP; everything runs in the plugin-testing container.

```sh
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-spare-change/tests/integration/checks.php   # 223
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-spare-change/tests/integration/_edition.php pro
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-spare-change/tests/integration/screens.php  # 52 Pro / 50 Lite
docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-spare-change/tests/integration/_edition.php lite
docker exec -w /sites/craft-spare-change ddev-phpstan-runner-web php vendor/bin/phpstan analyse --memory-limit=2G
docker exec -w /sites/craft-spare-change ddev-phpstan-runner-web php vendor/bin/ecs check
```

`checks.php` never touches the network: gateways get a `FakeTransport`, webhooks are real payload
shapes signed with test secrets (a throwaway CA + PayPal-named leaf is minted per run). Settings,
edition, forms and funds are in memory. Everything is `chk`-prefixed, swept first and last;
receipt counters are snapshotted and restored. Don't run the queue; nothing is mailed
(`sendReceipts` off, `queueEmails` off).

## Conventions

- `Craft::t('spare-change', …)`; regenerate `src/translations/en/spare-change.php` from the
  sources when strings change.
- Front-end templates live in `src/templates/_front/` and are overridden by copying one file to
  `templates/spare-change/_front/` (`helpers/Templates`).
- CP secondary actions are `data-sc-action` buttons posted by `web/assets/cp/dist/cp.js`, never
  nested forms.
