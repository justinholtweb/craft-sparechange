# Accessibility

Spare Change has two audiences: donors, who use the public pages, and staff, who use the control
panel. The public pages are the donation form, campaign pages, the thank-you page, printable
receipts, annual statements, the donor portal and fundraiser pages. The control panel screens are
the overview, donations, donors, campaigns, recurring gifts, reports and settings. Both aim to meet
**WCAG 2.2 level AA**. This file says what that means in practice, what has been checked and how,
what hasn't been checked yet, and what is known to fall short.

This file covers Spare Change 5 (Craft CMS 5). Spare Change 6 has its own copy on the `6.0.0`
branch, because Craft 6 draws the control panel differently.

## Status

**Target: WCAG 2.2 AA. Status: partially verified (2026-12-19).**

- **Review:** every template, the stylesheets and the scripts were checked against the list below
  and changed where they fell short.
- **Automated scan:** every public page and every control panel screen was rendered on the Craft 5
  test site and scanned in Chromium with axe-core 4.10, with the WCAG 2.0, 2.1 and 2.2 A and AA rules
  plus best practices. That includes a donation form after a failed submission.
- **Not yet done:** no screen reader has been run. See [Not yet verified](#not-yet-verified).

## What was checked, and how

| Check | How | Result |
| --- | --- | --- |
| Automated rules | axe-core on the campaign page and donation form, the form with errors, the thank-you page (paid and pledged), the printable receipt, the annual statement, the portal sign-in and portal, the fundraiser page, and 20 control panel screens, on Pro | No violations in Spare Change's markup. What remains belongs to Craft or to other plugins on the test site; see [What Craft is responsible for](#what-craft-is-responsible-for). |
| Contrast | WCAG 2.x relative-luminance formula, from the colours in the stylesheets | Table below. Two pairings failed and were replaced. |
| Colour is never the only signal | Read through every template and stylesheet | Statuses are written out in words. Errors are text, and fields with errors are flagged. The chosen amount and frequency are outlined in forced-colour modes, where background fills are dropped. |
| Form labels, instructions and errors | Read through the templates; axe on the form with errors | Every control has a visible label. Required fields say "(required)". The custom amount's minimum and maximum are visible text, not placeholder. Each error is tied to its field with `aria-describedby` and `aria-invalid`. A summary at the top of the form links to each field that needs fixing. |
| Focus after a failed submission | Playwright | Focus moves to the error summary, and the summary is announced. When the Stripe Payment Element replaces the details step, focus moves to the payment section instead of being left on a hidden button. |
| Keeping what was typed | Read through the controller | A refused form keeps every answer, including address, dedication, Gift Aid and the cover-the-fees choice, so nobody types anything twice (3.3.7). |
| Status messages | Read through the templates and script | The running total is a polite live region. The "confirming your payment" message is a status region. If confirming takes more than two minutes, it says so in words instead of going quiet. Errors after pressing Give use `role="alert"`. |
| Headings, landmarks and tables | Read through every template, and axe | Public pages have one `main`, one `h1`, and headings that don't skip levels. Every data table has column headers with `scope`, row headers where a row has a name, and a caption or heading. The control panel's detail sidebars use Craft's own `dl` markup. |
| Keyboard | Read through the templates; Playwright for focus | Every control is a native link, button, radio, checkbox, select or text field. Amount and frequency choices are styled radios, so the arrow keys move between them. They show a 3px focus ring. |
| Reflow | Playwright at 320 CSS pixels | The campaign page and form don't scroll sideways. |
| Links that open a new tab | Read through the templates | They say so to screen readers. |
| Templates render | `checks.php` (223) and `screens.php` (52 on Pro, 50 on Lite) | All pass. |

To repeat the scan, run `tests/integration/_a11y-fixtures.php seed`. It creates `chk-a11y` data and
prints the URLs to scan. `_a11y-fixtures.php clean` removes the data again.

### Contrast

Ratios are against the background each colour actually appears on. AA needs 4.5:1 for normal text,
3:1 for large text, and 3:1 for control borders and graphics that carry meaning.

| Foreground | Background | Ratio | Used for |
| --- | --- | --- | --- |
| `--sc-ink` #1f2933 | white | 14.76:1 | body text |
| `--sc-muted` #5f6b76 | white / `--sc-soft` #f4f7f8 | 5.45:1 / 5.06:1 | secondary text, hints, table headers |
| `--sc-accent` #0f766e | white / `--sc-soft` | 5.47:1 / 5.08:1 | links, quiet buttons, progress fill |
| white | `--sc-accent` | 5.47:1 | primary buttons, selected amount and frequency |
| `--sc-danger` #b42318 | white | 6.57:1 | errors, the error summary's border |
| `--sc-control-line` #7b8794 | white | 3.66:1 | borders of text fields, selects, amounts and gateways |
| `--sc-focus` #0f766e | white | 5.47:1 | the 3px focus ring |
| #166534 / #92400e / #991b1b | their badge backgrounds | 6.49:1 / 6.37:1 / 6.80:1 | paid, pending and failed badges in the portal |
| Control panel meters #0f766e | gray-100 | 4.78:1 | campaign progress and report bars |

Replaced because they failed:

| Was | Ratio | Where |
| --- | --- | --- |
| `--sc-line` #d9e0e6 as a control border | 1.33:1 | every text field, select, amount and gateway option. Field edges are now `--sc-control-line`. `--sc-line` stays for dividers, which carry no meaning. |
| A 25–35% transparent teal focus outline | under 3:1 | every control. It is now solid `--sc-focus`. |
| Control panel meters in teal-500 #14b8a6 | 2.49:1 | overview and reports. They are now teal-700. |

Sites restyle the front end through the `--sc-*` custom properties on `.sc`. A site that changes
them takes on the contrast of its own choices.

## Changes

Made in the 2026-12-19 accessibility pass:

- **Errors** are tied to their fields, and a summary at the top links to each one and takes focus.
  Required fields are marked in words, and the custom amount's limits are visible.
- **A refused form keeps everything that was typed.** It used to drop the address, dedication and
  checkbox answers.
- **A failed submission without JavaScript showed a 404 page.** The form posted to the action URL,
  so when validation failed Craft tried to render that URL as a page. The form now posts to the page
  it's on, which renders again with the errors.
- **Control borders and focus rings** meet 3:1. The frequency choice has a focus ring.
- **Forced colours** (Windows high contrast): the chosen amount, frequency and gateway keep an
  outline, and the progress bar keeps its edge.
- **The Payment Element step** is a named group, and focus moves to it.
- **The dedication checkbox** reports whether its fields are shown (`aria-expanded`).
- **The confirming message** is a status region and says when confirmation is taking a while.
- **Script messages** are translated. They used to be English only.
- **Tables**: the portal's, the statement's and every control panel table have scoped headers.
  Tables that had no header row now have one. Statement totals are row headers.
- **Buttons** in table rows name the row they act on, for example "Delete General fund" and
  "Retry #12". The portal's Cancel button names the gift.
- **Filter buttons** mark the current one with `aria-current`.
- **Report bars** have names that give the percentage. Overview meters sit next to the same figure
  in text and are hidden from screen readers.
- **Detail sidebars** use `dl` markup, as Craft's own do, instead of `h5` headings that skipped
  levels.
- **Autocomplete** tokens on every address and contact field, including the portal's.
- **Motion**: Spare Change animates nothing. A `prefers-reduced-motion` block keeps anything a
  site adds from moving without asking.

## Not yet verified

- **A screen reader pass** with VoiceOver and Safari, and NVDA and Firefox, over the donation form
  (amounts, the error summary, the Payment Element step), the thank-you page while it confirms, and
  the portal.
- **A full keyboard pass** by hand. The controls are native and focus was checked by script, but no
  one has given a gift with the keyboard alone.
- **Forced colours** in Windows itself. The rules are in the stylesheet but haven't been looked at
  in Windows High Contrast.
- **Zoom to 400%** and **text-spacing overrides** (1.4.12) on every page. Only 320px reflow was
  checked.
- **Stripe's Payment Element and PayPal's pages** belong to Stripe and PayPal; their accessibility is
  theirs.

## Known limitations

- **Sites that restyle the front end** through `--sc-*` or their own CSS are responsible for the
  contrast they choose.
- **Overridden templates** (copied into `templates/spare-change/_front/`) keep whatever markup the
  site gives them. They don't pick up later fixes.
- **The portal's Cancel confirmation and the control panel's prompts** (refund amount, note on
  "mark received") use the browser's built-in `confirm()` and `prompt()` dialogs.
- **Commerce mode** adds the gift to Commerce's cart, and from there checkout is Commerce's.

## What Craft is responsible for

Spare Change's control panel screens render inside Craft's control panel. They rely on it for:

- the page `h1`, landmarks, sidebar and navigation;
- flash messages;
- form field markup and how errors are tied to fields;
- the date and time pickers;
- element indexes and the campaign editor;
- the colour tokens.

The scan found three things there that aren't Spare Change's:

- Craft's time picker sets `aria-expanded` on a text input.
- Links in the right-hand details pane are 4.36:1, Craft's link colour on Craft's pane background.
  Craft's own breadcrumb links show the same.
- On the test site, several findings came from other plugins' bars and panels.

Problems with Craft's parts belong with Craft:
[craftcms/cms issues](https://github.com/craftcms/cms/issues).

## Reporting a problem

Open an issue at
[justinholtweb/craft-sparechange](https://github.com/justinholtweb/craft-sparechange/issues) with
the page, what you were trying to do, and the browser and assistive technology you were using.
Accessibility problems are treated as bugs, not feature requests.
