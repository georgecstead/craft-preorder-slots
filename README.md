# Preorder Slots for Craft CMS

A lightweight preorder pickup/delivery slot picker for bakeries and local
shops. Visitors pick a date and time slot, see how many spots are left, and
send the preorder enquiry through their own WhatsApp or email app — no
Craft Commerce, no form backend, no spam, no data stored on your server.

## Features

- **Opening days/hours per weekday** — each day can have its own window or
  be closed, edited as validated JSON in the control panel.
- **Configurable slot length** — 15, 30, 60 minutes, whatever fits your
  kitchen; the slot length must divide each opening window evenly and the
  settings are rejected with a clear message if it does not.
- **Lead-time cutoff** — slots sooner than your notice period (in hours,
  decimals allowed) are shown as "too soon" instead of being bookable.
- **Booking horizon** — preorders open a set number of days ahead, no
  further.
- **Blackout dates** — holidays and fully-booked days are blocked.
- **Per-slot capacity** — set how many preorders each slot can take; the
  widget shows remaining spots and disables full slots. Booked counts are
  supplied by your template/config (see below), so they stay in sync with
  however you already track orders.
- **Pickup and/or delivery** — enable either or both, with a flat delivery
  fee that can be free over an order amount.
- **Optional minimum order amount** — enforced with a clear message.
- **WhatsApp / email / print** — one tap sends a complete enquiry summary
  with a stable reference code (e.g. `PS-20261227-0830-P`), clearly
  labelled as an enquiry to confirm.
- **Accessible, dependency-free frontend** — labelled fields, live region
  updates, inherits your site's fonts and colours, no external requests,
  no tracking.

## Requirements

Craft CMS 5.0.0+ and PHP 8.2+ (the same floor as Craft 5 itself).

## Install

Install from the Craft Plugin Store, or with Composer:

```bash
composer require georgecstead/craft-preorder-slots
./craft plugin/install preorder-slots
```

## Setup

1. Go to **Settings → Plugins → Preorder Slots**.
2. Set your business name, currency symbol, WhatsApp number and/or contact
   email, slot length, lead time, booking horizon and capacity per slot.
3. Turn pickup and/or delivery on, and set the delivery fee, the
   free-delivery threshold and any minimum order amount.
4. Edit the **Opening hours** JSON to match your week and add any
   **Blackout dates** (one `YYYY-MM-DD` per line).

### Worked example: a bakery taking next-day preorders

A bakery open Mon–Fri 08:00–16:00 and Sat 08:00–14:00, closed Sundays,
30-minute slots, 4 orders per slot, 4 hours' notice, preorders open
14 days ahead, pickup plus local delivery ($3.50, free over $30):

Opening hours JSON (copy-paste ready):

```json
{"mon":{"open":"08:00","close":"16:00"},"tue":{"open":"08:00","close":"16:00"},"wed":{"open":"08:00","close":"16:00"},"thu":{"open":"08:00","close":"16:00"},"fri":{"open":"08:00","close":"16:00"},"sat":{"open":"08:00","close":"14:00"},"sun":null}
```

Settings: slot length `30`, lead time `4`, horizon `14`, capacity `4`,
pickup on, delivery on, delivery fee `3.50`, free delivery over `30`,
minimum order `0`.

A visitor ordering at 06:00 on Saturday sees Saturday slots from 10:00
(4 hours' notice), each showing spots left; a $24 delivery order shows a
$3.50 fee and $27.50 estimated total, and the enquiry arrives on WhatsApp
with reference `PS-…-1000-D` so it is easy to match when they call.

## Twig usage

Render the widget anywhere in a template:

```twig
{{ craft.preorderSlots.render({
    heading: 'Preorder for pickup or delivery',
    intro: 'Choose a date and time slot — we confirm before you pay.'
}) }}
```

Pass the already-booked counts from your own order list so remaining
capacity is accurate (nested by date, then slot start):

```twig
{% set bookedCounts = {
    '2026-12-28': {'10:00': 3, '10:30': 4}
} %}
{{ craft.preorderSlots.render({ bookedCounts: bookedCounts }) }}
```

Where the counts come from is up to you — a Craft section of confirmed
preorders, a config file you update, or an entry field. The plugin never
stores visitor data itself; it only reads the counts you pass in. If you
pass none, every slot simply shows full capacity.

Server-side, the same tested slot logic is available in Twig:

```twig
{% set day = craft.preorderSlots.slots('2026-12-28', bookedCounts) %}
{% for slot in day.slots if slot.available %}
    {{ slot.label }} — {{ slot.remaining }} spots left
{% endfor %}

{% set dates = craft.preorderSlots.dates(bookedCounts) %}
{% set enquiry = craft.preorderSlots.enquiry({
    date: '2026-12-28', slotStart: '10:00', fulfilment: 'delivery',
    name: 'Sam Baker', phone: '07700 900123',
    orderNote: '1 sourdough, 6 croissants', orderAmount: 24,
    bookedCounts: bookedCounts
}) %}
{% if enquiry.ok %}Reference {{ enquiry.referenceCode }}{% endif %}
```

`craft.preorderSlots.config()` returns the full settings array.

## FAQ

**Does it need Craft Commerce?**
No. It is built for shops that take preorders by WhatsApp, phone or email
and do not run a full online store. If you already run Commerce checkout,
a Commerce click-and-collect add-on may fit better.

**Does it take payment or confirm bookings?**
No. The visitor sends a preorder enquiry (WhatsApp, email or print) with a
reference code; you confirm availability and take payment however you
normally do. Nothing is promised to the visitor automatically.

**How does capacity work if nothing is stored?**
You pass in the booked count per slot from wherever you track confirmed
orders, and the widget subtracts it from your per-slot capacity. Full
slots are disabled. If counts are not passed in, slots show full
capacity — so keep the counts current for accurate remaining spots.

**What if my hours change for a holiday?**
Add the date to Blackout dates, or edit that weekday's window in the
opening-hours JSON. Settings are validated on save: bad times, a slot
length that does not divide a window, capacity below 1 and similar
mistakes are rejected with a clear message instead of breaking the widget.

**Can I trial it before buying?**
Yes — Craft plugins can be trialled free in development/staging through
the Plugin Store.

## What it deliberately does not do

- It does not take payment or confirm bookings — the shop confirms each
  preorder from the enquiry, which is how most bakeries and local shops
  already work.
- It stores no visitor data and makes no external requests.

## Support

Questions and bug reports: https://github.com/georgecstead/craft-preorder-slots/issues

## Disclosure

This plugin was developed with AI assistance, then reviewed and tested by
the developer (slot logic covered by automated PHP and JavaScript tests in
`tests/`). Support is provided by the developer, George C Stead.

## License

Commercial plugin under the Craft License — see `LICENSE.md`. One licence
per production site; trial free in development/staging via the Plugin Store.
