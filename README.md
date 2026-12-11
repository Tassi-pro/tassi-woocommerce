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
4. Products need a weight. International shipping also needs an HS code ("HS code" in the product Shipping tab, or "Commodity code" in WooCommerce 11.3+).
5. Make the phone number required at checkout: Tassi needs it.

Switching between sandbox and production clears the pickup point and the webhook: set them again.

## How it works

- **Checkout**: rates come from Tassi for each option (express, standard, economy). If Tassi does not answer in time,
  an optional fallback rate is offered.
- **Paid order**: the shipment is created and the option paid by the customer is confirmed, in the background.
  Requests carry an Idempotency-Key, so a retry never creates a second shipment.
  Temporary failures are retried automatically; anything else adds a note to the order, and the
  **Tassi: create or retry the shipment** order action tries again once fixed.
- **Tracking**: the order page shows the status, tracking events and a link to the label. Statuses arrive by webhook,
  with an hourly check as a safety net. A delivered package completes the order.
- **Cancelled order**: the shipment is cancelled at Tassi while the package has not left.

Errors are logged in **WooCommerce › Status › Logs** (source `tassi`).

## Support

- Tassi API documentation: https://docs.tassi.pro
- Issues: https://github.com/Tassi-pro/tassi-woocommerce/issues

Development: see [CONTRIBUTING.md](CONTRIBUTING.md). License: MIT.
