---
title: Privacy
slug: privacy
order: 50
summary: What Spare Change stores about donors, how it follows Craft's user deletion, anonymizing on request, and what is kept for the books.
---

## What is stored

- **Donor**: name, email, phone, address, linked user, Gift Aid declaration date, gateway customer IDs, and lifetime totals.
- **Donation**: a snapshot of the name, email, phone and address as typed, the amounts, the campaign, fund and tribute, the gateway references, the receipt number, and a keyed **hash** of the IP address (used only for rate limits and card-testing checks).
- **Webhook log**: the raw payload of each delivery. Payloads are pruned after `webhookRetentionDays` (90); the rows stay because they are what stops the same event being processed twice.

## Donors are created when money arrives

A donor record is created when a donation is paid, not when someone starts a donation. Abandoned checkouts and card-testing bots leave no donor records.

A guest who gives using an existing donor's email adds a donation to that donor and can fill in any blanks, but can't overwrite a stored name or address. Otherwise anyone could edit a donor's record by giving a dollar. A signed-in user is linked to a donor only when their account email is the donor's email.

## Following Craft's user deletion

| What happens to the user | What happens to the donor |
| --- | --- |
| Soft-deleted (in the trash) | Marked for erasure; data kept, because the user can be restored |
| Restored | The mark is cleared |
| Hard-deleted | Anonymized immediately |
| Purged from the trash by garbage collection | Anonymized by Spare Change's own garbage collection step. Craft's purge fires no events, so the marked donor whose link has gone is the signal |

Set **When a donor's user account is deleted** to *Just unlink it* if you'd rather keep donor records.

## Anonymizing

From a donor's page (with the *Anonymize donors* permission), or for donors who never had an account:

```sh
php artisan spare-change:donors:anonymize donor@example.com
```

This removes name, email, phone and address from the donor and from every one of their donations, along with comments, tribute recipient details, IP hashes and any outstanding portal links. The search index is rebuilt for those records.

Amounts, dates, campaigns, funds, gateway references and receipt numbers are **kept**, because a charity is generally obliged to keep its financial records. Check what applies to you, especially if you claim Gift Aid, where HMRC expects records to be kept for six years.
