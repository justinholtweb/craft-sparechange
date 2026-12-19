# Spare Change — Craft CMS 6 (branch `6.0.0`)

Donations and fundraising for Craft CMS, the Craft answer to GiveWP. Lite + Pro. This branch is the
native Craft 6 port: **Laravel only — no `craftcms/yii2-adapter`, no `yiisoft/yii2`, no
`craft\`/`yii\` namespaces, no `Craft::`.** `bin/port-check craft-spare-change` in
`~/Sites/plugin-testing-craft6` enforces it. Craft 5 is `main` (5.x) in `~/Sites/craft-spare-change`;
this branch is the worktree `~/Sites/craft6-ports/craft-spare-change`. Fixes that apply to both go on
`main` first. `docs/plan.md` has the positioning and the load-bearing decisions.

- **Package** `justinholtweb/craft-spare-change` 6.0.0-beta.1 · **Namespace** `JustinHoltWeb\SpareChange`
  · **Handle** `spare-change` · **Class** `JustinHoltWeb\SpareChange\Plugin`
- **Craft** `^6.0.0-beta.1` · **PHP** `^8.5` · no other runtime dependencies (Guzzle comes with Laravel)
- **Schema** 6.0.0 (tables unchanged from 5.x) · `$minVersionRequired = '5.0.0'`
- **Commerce mode is out** until Commerce 6 is tagged. The `commerce*` columns and `PaymentMode::Commerce`
  stay so 5.x data loads; a Commerce-mode form shows a notice.
- Porting plan, cookbook and harness: `~/Sites/plugin-testing-craft6/{PLAN.md,porting/COOKBOOK.md}`

## Layout

```
src/
├── Plugin.php            # services as container singletons + __get for 5.x's ->ledger etc.; permissions, nav, settingsUi(), events
├── Console/Commands/     # spare-change:donations:reconcile|recompute, donors:anonymize, statements:send, webhooks:list|retry (5.x names aliased)
├── Database/             # Tables (names), Sql (insert/update that stamp dateCreated/dateUpdated/uid; update() returns rows changed)
├── Elements/             # Campaign, Donation, Donor + Queries/ + Validation/ (Laravel rulesets)
├── Enums/ Events/ Gateways/ (Stripe, PayPal, Offline, Http/TransportInterface) Helpers/ Jobs/ Models/
├── Http/Controllers/     # public: Donate, Front, Webhooks, Portal, Fundraisers · CP: Overview, Donations, Donors, Campaigns, Subscriptions, Reports, Settings, Forms, Funds
├── Services/             # Ledger (the only code that changes payment state), Receipts, Webhooks, Donors, …
├── Support/              # Signing (donor links: APP_KEY + app.previous_keys), Random
└── Twig/SpareChangeVariable.php   # craft.spareChange (macro) and the `spareChange` global
routes/{actions,web,cp}.php · database/migrations/{Install.php, 2026_12_19_…_upgrade_to_craft_6.php}
resources/{site (front templates, root `_spare-change`), templates (CP partials), public (form JS/CSS), js, css, icon.svg}
lang/en/spare-change.php · tests/ (Pest on PluginTestCase, in-memory SQLite)
```

## The load-bearing rules (unchanged from 5.x)

1. **Money is `int` minor units + a `char(3)` currency.** `Helpers/Money` converts without floats. Never
   divide by 100 — in PHP or in Twig (`craft.spareChange.decimal()`).
2. **Only `Services/Ledger` changes a donation's payment state.** The element save writes ledger columns
   on insert only (`Donation::PROFILE_COLUMNS` on update), and `setAttributesFromRequest()` allowlists
   what a request may set on every element.
3. **Idempotency is the database's**: unique `(gateway, eventId)`, `(gateway, transactionRef)`,
   conditional `UPDATE … WHERE paymentStatus IN (…)` through `Sql::update()` (returns rows changed), a
   claim that bumps `attempts`. Unique violations are `UniqueConstraintViolationException`.
4. **Verified = signed webhook, authenticated API response, or a named staff member.** Never the return URL.
5. **Test events never touch live donations** (`Ledger::sameMode`).
6. **Recurring = the gateway's schedule.** Cancelled/expired are terminal; renewals recorded after a downgrade.
7. **Receipt numbers are drawn inside the pending→paid transaction** (`ensureCounter()` before it).
8. **Donors are created on payment**; a guest gift can't overwrite a donor; users linked only on matching email.
9. **PII follows user deletion** (`ElementDeleting` before delete; GC sweep for purges).
10. **Forms and funds are project config.**

## Craft 6 traps found in this port

- **`$user->can('x', $element)` calls the element's `canX()`.** An override that calls `parent::canSave()`
  recurses until memory runs out. Element `can*()` overrides check permissions only.
- **PHP class names are case-insensitive**, so a helper named `Db` collides with Laravel's `DB` facade
  in any file that imports both. Ours is `Database\Sql`.
- **macOS paths are case-insensitive too**: `rm -rf src/elements` deletes `src/Elements`. Move with two
  `git mv` steps and never `rm` a lowercase twin.
- **Ui node uids must be unique across a whole Ui** (a `Tab` and a `Heading` both `sc-privacy` 500s).
- **`routes/actions.php` is public** (registered under the site action prefix too). CP endpoints live in
  `routes/cp.php`; every group checks `can:accessPlugin-spare-change` plus its 5.x permission.
- **`env()` returns null once config is cached** — read keys through `config()`.
- **`afterInstall()` runs inside the install transaction**; a project-config write there can hit
  `StaleResourceException` on a busy harness, so the starter form is best-effort.
- **No `craft.app` in Craft 6 templates.** Flash is `session('success'|'notice'|'error')`, globals are
  `currentSite`, `siteName`, `currentUser`.
- **Unknown `?token=` passes in Craft 6** (5.x 400'd), so PayPal's return token arrives as `token`.

## Testing

```sh
# unit + feature (in-memory SQLite, never the shared harness DB)
docker exec -w /var/www/ports/craft-spare-change ddev-plugin-testing-craft6-web vendor/bin/pest
docker exec -w /var/www/ports/craft-spare-change ddev-plugin-testing-craft6-web vendor/bin/pint --test
docker exec -w /var/www/ports/craft-spare-change ddev-plugin-testing-craft6-web php -d memory_limit=3G vendor/bin/phpstan analyse
~/Sites/plugin-testing-craft6/bin/port-check craft-spare-change
```

The plugin is wired into the Craft 6 harness (https://plugin-testing-craft6.ddev.site) as a path repo.
`bin/cp-session` gives a logged-in cookie jar for CP checks over HTTP. The harness is shared with other
ports: delete test data you create, and don't run the queue.

## Conventions

- `t('…', category: 'spare-change')`; regenerate `lang/en/spare-change.php` from the sources when strings change.
- CP secondary actions are `data-sc-action` buttons (full CP URLs) posted by `resources/js/cp.js` with fetch
  + `X-XSRF-TOKEN`; the server answers JSON through `RespondsWithFlash`.
- Bespoke CP screens are `CpScreenResponse` + a Twig partial; editable config screens are Ui (`->ui()`).
