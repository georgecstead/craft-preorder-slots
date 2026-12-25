# Release Notes for Preorder Slots

## 1.0.1 - 2026-12-26

### Fixed
- Widget now renders on the front end: registered the site template root
  (Craft only auto-registers the CP template root for plugins). Found by
  live-install testing on Craft CMS 5; settings page was unaffected.

## 1.0.0 - 2026-12-26

### Added
- Preorder slot picker widget (`craft.preorderSlots.render()`) for bakeries
  and local shops: opening days/hours per weekday, configurable slot
  length, lead-time cutoff in hours, booking horizon, blackout dates and
  per-slot capacity with remaining-spots display.
- Pickup and/or delivery with a flat delivery fee that can be free over an
  order amount, plus an optional minimum order amount.
- WhatsApp, email and print enquiry summary with a stable reference code
  (e.g. `PS-20261227-0830-P`); no visitor data stored and no external
  requests. Booked counts per slot are supplied by your template/config,
  so capacity stays under your control.
- Control-panel settings with validated opening-hours JSON.
- Server-side `craft.preorderSlots.slots()`, `dates()` and `enquiry()`
  using the same tested slot logic as the frontend widget.
