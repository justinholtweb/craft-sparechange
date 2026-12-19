# Upgrading Spare Change from Craft 5 to Craft 6

Spare Change 6 is a native Craft 6 plugin. It runs on Laravel and has no dependency on the Yii 2
adapter. Your donations, donors, campaigns, receipt numbers, subscriptions, forms, funds and
settings carry over: Spare Change's tables are unchanged.

> **Beta.** Spare Change 6 is in beta, like Craft 6 itself. Test the upgrade on a copy of your site
> before relying on it in production. Spare Change 5 remains the stable release for Craft 5.

> **No Commerce mode yet.** Craft Commerce 6 has no tagged release, so Spare Change 6.0.0-beta.2
> leaves Commerce mode out. Donations already recorded through Commerce stay in the ledger with
> their receipts. A form that used Commerce mode shows a notice instead of taking gifts until
> Commerce mode returns. If you depend on it, stay on Spare Change 5.

## Before you start

| | Spare Change 5.x | Spare Change 6.x |
| --- | --- | --- |
| Status | Stable | Beta |
| Craft CMS | 5.3.0+ | 6.0.0-beta.1+ |
| PHP | 8.2+ | 8.5+ |
| Commerce mode | Yes | Not yet (waits for Commerce 6) |
| Install command | `php craft plugin/install spare-change` | `php artisan craft:plugin:install spare-change` |
| Console commands | `php craft spare-change/donations/reconcile` | `php artisan spare-change:donations:reconcile` (old names still work) |

1. **Update to Spare Change 5.0.0 or later first**, while the site is still on Craft 5, and run
   `php craft up`.
2. **Let pending webhooks land.** Gateways retry failed deliveries, so nothing is lost while the
   site is down for the upgrade, but a quiet moment is easier to check afterwards.
3. **Keep your old security key.** See [Receipt and statement links](#receipt-and-statement-links).

## Upgrade

Follow Craft's [Craft 6 upgrade guide](https://craftcms.com/docs/6.x/upgrade.html), and require
Spare Change 6 at the same time as Craft:

```bash
composer require "craftcms/cms:^6.0@beta" "justinholtweb/craft-spare-change:^6.0@beta" -W
php artisan craft:up
```

Drop the `@beta` flags once Craft 6 and Spare Change 6 have stable releases.

`craft:up` runs one Spare Change migration. It renames Spare Change's element classes in
`elements` and `fieldlayouts` (`justinholtweb\sparechange\elements\Donation` becomes
`JustinHoltWeb\SpareChange\Elements\Donation`, and the same for campaigns and donors). Nothing else
in your data changes.

## Receipt and statement links

Spare Change signs the links in receipts, statements and portal emails so they can't be guessed.
Spare Change 5 signed them with Craft 5's `CRAFT_SECURITY_KEY`; Craft 6 has Laravel's `APP_KEY`
instead. So that links already in donors' inboxes keep opening, add your old key to Laravel's
previous keys in `.env`:

```dotenv
APP_PREVIOUS_KEYS=your-old-CRAFT_SECURITY_KEY-value
```

New links are signed with `APP_KEY`. If Craft's upgrade had you reuse the old security key as
`APP_KEY`, old links already work and this step changes nothing.

## What carries over

- **Everything in the ledger.** Donations, their timelines, receipt numbers and counters, donors,
  campaigns and their totals, subscriptions, the webhook log. Same tables, same rows.
- **Webhook URLs.** Still `https://example.com/actions/spare-change/webhooks/receive?gateway=stripe`
  (and `…=paypal`). There is nothing to change in Stripe or PayPal.
- **Settings, forms and funds.** Same project config keys. A `config/spare-change.php` file moves to
  `config/craft/spare-change.php`, with the same keys.
- **Permissions.** Same names (`spare-change:viewDonations`, `spare-change:refundDonations` and the
  rest), so user and group permissions carry over.
- **Public URLs.** Campaign pages, the thank-you page, the donor portal and fundraiser pages keep
  their paths. The form still posts to `actions/spare-change/donate/start`.
- **Twig.** `craft.spareChange` works as before, and there's a `spareChange` global for Twig and
  Blade.
- **PHP.** `Plugin::getInstance()->ledger` (and the other services) still work. In new code,
  resolve the service class from the container.

## What changed

### Template overrides

Spare Change 5 looked for overrides in `templates/spare-change/_front/`. Those still win, so an
upgraded site's overrides keep working. Craft 6's own place is `templates/_spare-change/`, so put
new overrides there. In a template that extends or includes one of Spare Change's own, use
`{% extends craft.spareChange.template('_layout') %}` so an override is honoured either way.

`craft.app` isn't available in Craft 6 templates. If your overrides used it:

| Craft 5 | Craft 6 |
| --- | --- |
| `craft.app.urlManager.getRouteParams().spareChangeErrors` | `session('spareChangeErrors')` |
| `craft.app.session.getFlash('notice')` | `session('success') ?? session('notice')` |
| `craft.app.sites.currentSite.name` | `siteName` |
| amount ÷ `10 ** exponent` | `craft.spareChange.decimal(amount, currency)` |

### Settings

General, gateway, receipt, email and privacy settings are tabs on Craft's standard plugin settings
screen (**Settings → Plugins → Spare Change**). Forms, funds, the campaign field layout and the
webhook log stay under **Spare Change → Settings**.

### Campaigns

Campaigns open in Craft's own element editor (`admin/edit/{id}`). The old
`admin/spare-change/campaigns/{id}` URLs redirect there.

### Events

Spare Change's Yii events are Laravel event classes. Listen with `Event::listen()`:

| Spare Change 5 | Spare Change 6 |
| --- | --- |
| `Ledger::EVENT_AFTER_PAY` | `JustinHoltWeb\SpareChange\Events\DonationPaid` |
| `Ledger::EVENT_AFTER_REFUND` | `JustinHoltWeb\SpareChange\Events\DonationRefunded` |
| `Ledger::EVENT_AFTER_FAIL` | `JustinHoltWeb\SpareChange\Events\DonationFailed` |
| `Donations::EVENT_BEFORE_START` | `JustinHoltWeb\SpareChange\Events\DonationStarting` (set `$isValid = false` to refuse) |
| `Gateways::EVENT_REGISTER_GATEWAY_TYPES` | `JustinHoltWeb\SpareChange\Events\GatewayTypesResolving` (add to `$gateways`) |

### Console commands

| Spare Change 5 | Spare Change 6 |
| --- | --- |
| `spare-change/donations/reconcile` | `spare-change:donations:reconcile` |
| `spare-change/donations/recompute` | `spare-change:donations:recompute` |
| `spare-change/donors/anonymize <email>` | `spare-change:donors:anonymize <email>` |
| `spare-change/statements/send [year] --dryRun` | `spare-change:statements:send [year] --dry-run` |
| `spare-change/webhooks/list` | `spare-change:webhooks:list` |
| `spare-change/webhooks/retry --webhook=<id>` | `spare-change:webhooks:retry --webhook=<id>` |

The old names still work (`php artisan craft:spare-change/donations/reconcile`). The scheduled
cron line for reconciling becomes `php artisan spare-change:donations:reconcile`.

### PayPal returns

Craft 5.9 rejected PayPal's `?token=` on the return URL, so Spare Change 5 renamed it. Craft 6 lets
an unknown token through, so the workaround is gone. Nothing to do.

### Multiple web servers

The per-IP rate limit and the portal-link throttle use Laravel's cache atomically. On more than one
web server, use a shared cache store (`database` or `redis`, Craft 6's default is `database`), not
`file`.
