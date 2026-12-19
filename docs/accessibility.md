---
title: Accessibility
slug: accessibility
order: 55
summary: "What Spare Change does for donors and staff who use assistive technology, measured against WCAG 2.2 AA: what has been checked, how, and what hasn't been yet."
---

Spare Change has two audiences: donors, who use the public pages, and staff, who use the control panel. Both aim to meet **WCAG 2.2 level AA**. This page says what has been checked, how, and what hasn't been checked yet. The same statement ships in the plugin as `ACCESSIBILITY.md`, one for each version.

**Status: partially verified (December 19, 2026).** The automated scan passes on both Spare Change 5 (Craft 5) and Spare Change 6 (Craft 6 beta). No screen reader has been run yet.

## What was checked

Every public page and every control panel screen was rendered on a real Craft site and scanned in Chromium with axe-core 4.10, using the WCAG 2.0, 2.1 and 2.2 A and AA rules plus best practices. The public pages are the campaign page and donation form, the form after a failed submission, the thank-you page, the printable receipt, the annual statement, the donor portal and fundraiser pages.

- **Public pages:** no violations on either version.
- **Control panel:** no violations in Spare Change's own markup. What the scan still reports belongs to Craft, or to other plugins installed on the test site.

The templates, stylesheets and scripts were also reviewed by hand, and the colours were checked against the WCAG contrast formula.

## The donation form

- Every field has a visible label. Required fields say "(required)", and the custom amount's minimum and maximum are written out, not left in a placeholder.
- When the server refuses a gift, each error is tied to its field. A summary at the top of the form links to each field and takes keyboard focus. Everything the donor typed is kept.
- Amounts, frequency and payment method are ordinary radio buttons, so the keyboard works the way it does everywhere else. They have a visible 3px focus ring, and the selected choice stays outlined in Windows High Contrast and other forced-colours modes.
- The running total is announced as it changes. The "confirming your payment" message is a status region, and it says so in words if confirming takes longer than usual.
- Text is at least 4.5:1 against its background, and field borders and focus rings are at least 3:1.
- The campaign page and form fit a 320px-wide screen without scrolling sideways.

Sites restyle the front end through the `--sc-*` custom properties. If you change those colours, the contrast is yours to check.

## The control panel

- Every table has header cells, with row headers where a row has a name.
- Buttons in a table row name what they act on, for example "Delete General fund".
- Report bars are labelled with their percentage.
- Links that open a new tab say so.
- Statuses are written out in words, never shown by colour alone.

In Spare Change 6, messages after an action are announced by screen readers, and error messages stay until you dismiss them.

The page heading, navigation, element indexes, editors and date pickers are Craft's. Problems with those belong with [Craft](https://github.com/craftcms/cms/issues).

## Not yet verified

- A screen reader pass (VoiceOver with Safari, NVDA with Firefox) over the donation form, the thank-you page and the donor portal.
- A full keyboard-only gift, start to finish, by a person rather than a script.
- Forced colours in Windows itself, zoom to 400%, and text-spacing overrides.
- Stripe's Payment Element and PayPal's own pages, which belong to Stripe and PayPal.

## Reporting a problem

Open an issue on [GitHub](https://github.com/justinholtweb/craft-sparechange/issues) with the page, what you were trying to do, and the browser and assistive technology you were using. Accessibility problems are treated as bugs, not feature requests.
