---
title: Templates and the Twig API
slug: templates
order: 30
summary: Overriding the built-in pages, the craft.spareChange API, building your own form, the routes, events and console commands.
---

## Override one template, not all of them

Spare Change ships with working pages: the campaign page, the donation form, the thank-you and receipt pages, the donor portal, the annual statement and the start-a-fundraiser page. To change one, copy it from

```
vendor/justinholtweb/craft-spare-change/resources/site/
```

to `templates/_spare-change/` and edit your copy. A file there takes over from the plugin's own. Every other page carries on using the plugin's version. (Overrides in Spare Change 5's `templates/spare-change/_front/` still work.) In your copy, extend and include the others with `craft.spareChange.template('_layout')`, so an override is used wherever there is one.

| Template | Page |
| --- | --- |
| `_layout.twig` | The page shell. Copy this first so the pages sit inside your header and footer |
| `campaign.twig` | A campaign or fundraiser page |
| `_form.twig` | The donation form |
| `_progress.twig` | The progress bar |
| `donation.twig` | Thank-you page |
| `receipt.twig` | Printable receipt |
| `pay.twig` | Payment Element completion for browsers without JavaScript |
| `portal.twig` | Donor portal (Pro) |
| `statement.twig` | Annual statement (Pro) |
| `fundraiser.twig` | Start or edit a fundraiser page (Pro) |

**Spare Change → Settings** lists the templates your site currently overrides.

## craft.spareChange

```twig
{# A campaign page of your own #}
{% set campaign = craft.spareChange.campaign('clean-water') %}
<h1>{{ campaign.title }}</h1>
{{ craft.spareChange.progress(campaign) }}
{{ craft.spareChange.donationForm(null, { campaign: campaign }) }}

{% for gift in craft.spareChange.donorWall(campaign, 12) %}
    {{ gift.publicName }} · {{ gift.paidAt|date('short') }}
{% endfor %}
```

| Method | Returns |
| --- | --- |
| `campaigns(criteria)` | A campaign query (top-level campaigns) |
| `campaign(slugOrId)` | One campaign |
| `donations(criteria)` | A donation query |
| `donation(reference, access)` | One donation, only with its signed access key |
| `form(handle)`, `forms()` | Donation form models |
| `donationForm(handle, { campaign })` | The rendered form |
| `progress(campaign)` | The rendered progress bar |
| `donorWall(campaign, limit)` | Recent paid gifts. `gift.publicName` respects "give anonymously" |
| `fundraisers(campaign, limit)` | Live fundraiser pages, highest raised first (Pro) |
| `funds()` | Enabled funds (Pro) |
| `currentDonor()` | The donor signed in to the portal (Pro) |
| `money(minor, currency)` | Formats minor units, e.g. `2500` → "$25.00" |
| `portalUrl()`, `startFundraiserUrl(campaign)` | URLs |

Campaign properties you'll want: `raisedAmount`, `getRaised()`, `getGoal()`, `getGoalLabel()`, `getPercent()`, `donationCount`, `donorCount`, `startDate`, `endDate`, `getIsAcceptingDonations()`, `getStoryHtml()`.

All amounts are **integers in minor units** (cents). Format them with `money()`, never by dividing by 100: yen has no minor unit, and the Kuwaiti dinar has three decimal places.

## Building your own form

Post to `spare-change/donate/start` with `{{ csrfInput() }}`:

| Field | |
| --- | --- |
| `form` | The form handle (required) |
| `campaign` | Campaign ID (optional) |
| `amount` | One of the form's suggested amounts, as a decimal (`25.00`) |
| `customAmount` | Or a custom amount, if the form allows it |
| `frequency` | `once`, `weekly`, `monthly`, `quarterly`, `yearly` (Pro) |
| `currency` | One of the form's currencies |
| `gateway` | `stripe`, `paypal`, `offline` |
| `firstName`, `lastName`, `email` | `firstName` and `email` are required |
| `phone`, `address[line1\|city\|postalCode\|country]` | When the form asks for them |
| `anonymous`, `comment` | |
| `coverFees`, `fund`, `tribute[type\|name\|recipientName\|recipientEmail\|message]`, `giftAid` | Pro |
| `sc-ts` | `{{ craft.spareChange.timestamp() }}` |
| `sc-website` | The honeypot. Leave it empty and hide it |

Anything the form doesn't allow is refused or ignored. Send `Accept: application/json` to get `{ success, redirect, clientSecret, returnUrl }` back instead of a redirect.

**Static caching:** the form contains a CSRF token and a signed timestamp, so a fully cached page needs those injected dynamically (Blitz's `craft.blitz.csrfInput()`, for example).

## Routes

| URL | |
| --- | --- |
| `donate/{slug}` | Campaign page (configurable) |
| `donation/{reference}?access=…` | Thank-you and receipt (`&print=1` for the printable receipt) |
| `donor-portal` | Donor portal (Pro) |
| `donor-portal/statement/{year}` | Annual statement (Pro) |
| `fundraise/start/{campaign slug}` | Start a fundraiser page (Pro) |
| `actions/spare-change/webhooks/receive?gateway=…` | Webhooks |

## Events

```php
use Illuminate\Support\Facades\Event;
use JustinHoltWeb\SpareChange\Events\DonationPaid;

Event::listen(DonationPaid::class, function (DonationPaid $e) {
    // $e->donation was just paid: a first gift or a renewal
});
```

- `DonationPaid`, `DonationRefunded`, `DonationFailed` (each has `donation`, `fromStatus` and `gatewayEvent`)
- `DonationStarting`: set `$event->isValid = false` and `$event->error` to refuse a gift, for example from a fraud screen.
- `GatewayTypesResolving`: add gateways to `$event->gateways`

## Console

| Command | |
| --- | --- |
| `spare-change:donations:reconcile [--hours=72] [--reference=…]` | Ask the gateways about pending donations |
| `spare-change:donations:recompute` | Rebuild every donor and campaign total from the ledger |
| `spare-change:webhooks:list [--status=failed]` | The webhook log |
| `spare-change:webhooks:retry [--webhook=ID]` | Re-process failed deliveries |
| `spare-change:statements:send [year] [--dry-run]` | Email every donor their statement for the year (Pro) |
| `spare-change:donors:anonymize <email>` | Anonymize a donor on request |

Run them with `php artisan`. The Spare Change 5 names (`spare-change/donations/reconcile` and so on) still work.

## Permissions

View donations, and nested under it: record offline and manual gifts, refund, and cancel recurring gifts. View donors, and nested under it: edit donor details and anonymize. Create and edit campaigns, and nested under it: delete campaigns. View reports. Settings are admin-only.
