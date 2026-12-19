---
title: Configuration
slug: configuration
order: 15
summary: Donation forms, funds, campaigns, receipts and email, spam protection, privacy, and every setting with its default.
---

All settings live under **Spare Change → Settings** and are stored in project config, so they deploy with the rest of your site. Credentials should be environment variables.

## Donation forms

**Spare Change → Settings → Donation forms.** A form decides what a donor can choose:

- **Suggested amounts**, plus an optional custom amount with a minimum and maximum. The server checks every gift against these, whatever the request says.
- **Currency.** In Pro you can also list other currencies, as long as each one has an exchange rate (see below).
- **Gateways.** Leave them all unticked to offer every enabled gateway.
- **Donor details**: address, phone, anonymous giving and a message.
- **Pro**: frequencies (one time, weekly, monthly, quarterly, yearly), fee recovery (off, donor chooses, always), tributes, Gift Aid and funds.
- **Commerce mode** isn't in the Craft 6 beta. A form that used it shows a notice until it returns with Craft Commerce 6.

Render a form anywhere with `{{ craft.spareChange.donationForm('handle') }}`. A campaign page uses the campaign's own form, or the first form if it has none.

## Funds (Pro)

**Spare Change → Settings → Funds.** These are designations a donor can direct a gift to, such as "General", "Scholarships" or "Building fund". Offer them per form and set a default. Donations remember the fund's uid, so a fund you delete later still shows up in old reports, as "Deleted fund".

## Campaigns

Campaigns are elements, so you manage them under **Spare Change → Campaigns** with Craft's own editor.

- **Goal**: an amount raised, a number of donations, or a number of donors.
- **Dates**: before the start date the campaign shows as *Upcoming*; after the end date it is *Ended* and takes no more gifts.
- **Fields**: **Spare Change → Settings → Campaign fields** sets the field layout, for things like a hero image or a long description.
- **Peer-to-peer (Pro)**: switch on *Supporters can start fundraiser pages*. Supporters must be signed in. Their pages are child campaigns, and what they raise counts towards the parent as well.

URI formats (`donate/{slug}`, `fundraise/{slug}`) and the campaign template are set in **Settings → Plugins → Spare Change → General**.

## Receipts and email

**Settings → Plugins → Spare Change → Receipts and email.**

| Setting | Default | |
| --- | --- | --- |
| Prefix | `SC-` | |
| Digits | 5 | `SC-2026-00042` |
| Restart every year | on | Numbering resets each calendar year |
| Organization name / address / tax ID | | Printed on receipts and statements |
| Receipt footer | "No goods or services were provided…" | Your tax-deductibility statement |
| Email receipts to donors | on | |
| Tell these people about every donation | | Comma-separated addresses |
| Send email from the queue | on | Webhook requests return straight away |

A receipt number is only drawn when the money actually arrives, so the sequence has no gaps. A refunded gift keeps its number, and its receipt is shown as void.

You can reword each email under **Utilities → System Messages**: the donor receipt, the offline pledge, the staff notice, the tribute card, the portal sign-in link and the annual statement.

## Spam and abuse

| Setting | Default | |
| --- | --- | --- |
| Payments per IP per hour | 10 | 0 = unlimited |
| Card-testing threshold | 3 | An IP with this many failed payments in an hour is blocked for the rest of that hour |
| Minimum seconds on the form | 2 | A form submitted faster than this is treated as a bot |

There is also a hidden honeypot field. Every refusal shows the same message, so a bot can't tell which check stopped it. IP addresses are never stored, only a keyed hash of each.

## Multi-currency (Pro)

**Settings → Plugins → Spare Change → General → Exchange rates.** For each currency, enter how many units of your base currency one unit is worth. Goals and reports count every gift in the base currency, converted at the rate in force when the gift was made. That rate is stored on the donation.

## Privacy

| Setting | Default | |
| --- | --- | --- |
| When a donor's user account is deleted | Anonymize | Or *Just unlink it* |
| Close unpaid donations after | 48 hours | Card gifts only; offline pledges stay pending |

See [Privacy](privacy).

## Config file

Every setting can also go in `config/spare-change.php`:

```php
return [
    'testMode' => App::env('SPARE_CHANGE_TEST_MODE') ?? false,
    'baseCurrency' => 'USD',
    'stripeEnabled' => true,
    'stripeMode' => 'checkout',
    'receiptPrefix' => 'GIFT-',
];
```
