# Changelog

## 0.1.2 - 2026-12-11

- A paid option that is no longer offered falls back to the cheapest one still offered, with an order note.
- Fallback rate: the order note shows the carrier cost before the Tassi commission.
- The confirmation note shows the option name and the amount charged to the Tassi wallet.
- The hourly sync no longer lets delivered or cancelled packages fill its batch.
- Webhooks find the order by package id only.
- Rate errors are logged once a day instead of on every recalculation.
- The log and notes name both the HS code and the Commodity code field.
- The "Network timeout" setting is removed (10 s, 5 s at checkout).
- README: wallet, fallback rate, labels, troubleshooting.

## 0.1.1 - 2026-12-11

- Pickup point countries are read from every page and named in the admin language.

## 0.1.0 - 2026-12-04

- First release: live rates at checkout with an optional fallback rate, shipment creation and confirmation
  after payment, labels, tracking by webhook and hourly sync, cancellation, and a sandbox/production switch.
- Pickup point chosen or created from the settings page, with a geocoding fallback to the city.
- Uses the official `tassi/tassi-php` library; English source strings with a French translation.
