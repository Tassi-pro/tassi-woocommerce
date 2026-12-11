# Tassi for WooCommerce

Live shipping rates, shipments, labels and tracking with the [Tassi](https://docs.tassi.pro) logistics API.

Requires WordPress 6.5+, WooCommerce 8.0+, PHP 8.1+, and a shop in euros.

## Install

Download `tassi-woocommerce-<version>.zip` from the [releases](https://github.com/Tassi-pro/tassi-woocommerce/releases),
then **Plugins › Add New › Upload Plugin**. The zip contains its dependencies.

## Configure

1. **WooCommerce › Settings › Shipping › Tassi**: choose the environment, paste your `tassi_sec_…` secret key and save.
   Then pick a pickup point, or create one with its GPS coordinates.
2. In the same page, click **Declare this address at Tassi** so package statuses arrive by webhook
   (the shop needs a public HTTPS address).
3. **WooCommerce › Settings › Shipping › Zones**: add the **Tassi** method to your zones.
4. Products need a weight. International shipping also needs an HS code ("HS code" in the product Shipping tab,
   or "Commodity code" in WooCommerce 11.3+).
5. Make the phone number required at checkout: Tassi needs it.

Switching between sandbox and production clears the pickup point and the webhook: set them again.

The pickup point country decides what is international. It is set automatically when you create the point from the
plugin; when you pick an existing point, the store country is used.

## How it works

- **Checkout**: rates come from Tassi for each option (express, standard, economy).
- **Fallback rate**: offered when Tassi cannot be reached or returns an error. Set it in the zone's Tassi method
  settings. Orders paid at that rate wait for your confirmation with the **Tassi: create or retry the shipment** order action.
- **Paid order**: the shipment is created and the option paid by the customer is confirmed, in the background.
  Confirming holds the shipment cost on your Tassi wallet, which must be funded. A retry never creates or charges
  a second shipment. Temporary failures are retried automatically; anything else adds a note to the order, and the
  same order action tries again once fixed.
- **Labels** appear once a carrier accepts the transport.
- **Tracking**: the order page shows the status, tracking events and a link to the label. The customer sees the
  tracking number on the order page and in My account. Statuses arrive by webhook, with an hourly check as a safety net.
  A delivered package completes the order.
- **Cancelled order**: the shipment is cancelled at Tassi while the package has not left.

Errors are logged in **WooCommerce › Status › Logs** (source `tassi`).

## Troubleshooting: Tassi not shown at checkout

- The shop currency is euro.
- The API key and a pickup point are set.
- The customer has entered a city.
- Every product has a weight.
- International: every product has an HS code.
- Tassi does not serve the destination (the log says so).

## Support

- Tassi API documentation: https://docs.tassi.pro
- Issues: https://github.com/Tassi-pro/tassi-woocommerce/issues

Development: see [CONTRIBUTING.md](CONTRIBUTING.md). License: MIT.
