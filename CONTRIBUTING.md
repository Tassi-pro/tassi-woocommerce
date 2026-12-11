# Contributing

```bash
git clone git@github.com:Tassi-pro/tassi-woocommerce.git wp-content/plugins/tassi-woocommerce
cd wp-content/plugins/tassi-woocommerce
composer install
```

The plugin uses the official [`tassi/tassi-php`](https://packagist.org/packages/tassi/tassi-php) library directly
(services, exceptions, constants). HTTP goes through `wp_remote_request()` (`src/Http/WpPsr18Client.php`).
In development, `TASSI_API_KEY` can be defined in `wp-config.php` instead of the settings page.

## Tests

```bash
composer test
```

Unit tests need neither WordPress nor the network: `tests/Support` stubs the WordPress functions the plugin calls
and answers the tassi-php HTTP requests from a queue (`Wp::respond()`).

Integration tests run the real flow against the **sandbox** (holds about €11 of test money, then cancels):

```bash
TASSI_API_KEY=tassi_sec_... TASSI_PICKUP_POINT_ID=<sandbox pickup point id> composer test:integration
```

Never run them with a production key.

## Translations

Source strings are in English. After changing one:

```bash
composer i18n   # updates languages/tassi-woocommerce.pot, checks the .po files, compiles the .mo files
```

Translate new strings in `languages/tassi-woocommerce-fr_FR.po` first: `composer i18n` fails while one is missing.

## Release

```bash
composer build   # build/tassi-woocommerce-<version>.zip
```

The zip holds production dependencies only, prefixed with [Strauss](https://github.com/BrianHenryIE/strauss)
(`TassiWC\Vendor\`), so other plugins bundling the same libraries cannot conflict. CI builds it on every push.
Bump `Version` and `TASSI_WC_VERSION` in `tassi-woocommerce.php` and update `CHANGELOG.md`, then tag and attach the built zip to the GitHub release.
