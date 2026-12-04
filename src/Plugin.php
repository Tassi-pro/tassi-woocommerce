<?php

declare(strict_types=1);

namespace Tassi\WooCommerce;

use Nyholm\Psr7\Factory\Psr17Factory;
use Tassi\Exception\TassiException;
use Tassi\TassiClient;
use Tassi\WooCommerce\Admin\OrderMetaBox;
use Tassi\WooCommerce\Admin\SettingsPage;
use Tassi\WooCommerce\Http\WpPsr18Client;
use Tassi\WooCommerce\Order\PackageSync;
use Tassi\WooCommerce\Order\ShipmentCanceller;
use Tassi\WooCommerce\Order\ShipmentCreator;
use Tassi\WooCommerce\Product\ProductData;
use Tassi\WooCommerce\Product\ProductFields;
use Tassi\WooCommerce\Shipping\RateQuoter;
use Tassi\WooCommerce\Shipping\TassiShippingMethod;
use Tassi\WooCommerce\Webhook\WebhookController;

/**
 * Plugin entry point: registers the hooks and builds the services.
 */
final class Plugin
{
    /** Longest wait for POST /rates: checkout must not hang. */
    private const RATES_TIMEOUT = 5;

    private static ?self $instance = null;
    private bool $booted = false;
    private ?Settings $settings = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        add_action('init', [$this, 'loadTextDomain']);

        (new SettingsPage($this->settings()))->register();

        add_filter('woocommerce_shipping_methods', static function (array $methods): array {
            $methods[TassiShippingMethod::ID] = TassiShippingMethod::class;

            return $methods;
        });

        // WooCommerce 11.3+ has its own "Customs" product fields: nothing to add then.
        if (!ProductData::hasNativeCustoms()) {
            (new ProductFields())->register();
        }

        (new ShipmentCreator())->register();
        (new OrderMetaBox())->register();
        (new WebhookController())->register();
        (new PackageSync())->register();
        (new ShipmentCanceller())->register();
    }

    public function loadTextDomain(): void
    {
        load_plugin_textdomain('tassi-woocommerce', false, dirname(plugin_basename(TASSI_WC_FILE)) . '/languages');
    }

    public function settings(): Settings
    {
        return $this->settings ??= new Settings();
    }

    /**
     * A new tassi-php client on every call: settings may have changed in between.
     * HTTP goes through wp_remote_request() (WpPsr18Client), which applies the timeout.
     *
     * @param int|null $maxRetries null = tassi-php default
     * @throws TassiException when the stored API key is missing or malformed
     */
    public function client(?int $timeout = null, ?int $maxRetries = null): TassiClient
    {
        $settings = $this->settings();
        $factory = new Psr17Factory();
        $options = [
            'environment' => $settings->environment(),
            'http_client' => new WpPsr18Client($factory, $factory, (float) ($timeout ?? $settings->timeout())),
            'request_factory' => $factory,
            'stream_factory' => $factory,
            'user_agent_suffix' => $this->userAgentSuffix(),
        ];
        if ($maxRetries !== null) {
            $options['max_retries'] = $maxRetries;
        }

        try {
            return new TassiClient((string) $settings->apiKey(), $options);
        } catch (\InvalidArgumentException $e) {
            // Missing or malformed key: reported like any other Tassi error.
            throw new TassiException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Rates for checkout: short timeout and no retry, the fallback rate takes over if Tassi is slow.
     *
     * @throws TassiException when the stored API key is missing or malformed
     */
    public function rateQuoter(): RateQuoter
    {
        $settings = $this->settings();

        return new RateQuoter(
            $this->client(min(self::RATES_TIMEOUT, $settings->timeout()), 0),
            (int) $settings->pickupPointId(),
            $settings->environment() . '|' . substr(hash('sha256', (string) $settings->apiKey()), 0, 12),
        );
    }

    /** Appended to the tassi-php User-Agent: "tassi-php/0.1.3 PHP/8.3 tassi-woocommerce/0.1.0 WordPress/…". */
    public function userAgentSuffix(): string
    {
        $wc = defined('WC_VERSION') ? constant('WC_VERSION') : '?';

        return sprintf('tassi-woocommerce/%s WordPress/%s WooCommerce/%s', TASSI_WC_VERSION, get_bloginfo('version'), $wc);
    }

    /**
     * Logs a warning at most once a day for the same problem and subjects:
     * checkout recalculates shipping on every field change, the log must not repeat itself.
     *
     * @param list<string> $subjects Products or destinations concerned.
     * @param callable(string): string $message Receives the subjects, comma separated.
     */
    public function logOnce(string $problem, array $subjects, callable $message, string $level = 'warning'): void
    {
        sort($subjects);
        $key = 'tassi_logged_' . md5($problem . '|' . implode('|', $subjects));
        if (get_transient($key) !== false) {
            return;
        }
        set_transient($key, 1, DAY_IN_SECONDS);
        $this->log($level, $message(implode(', ', $subjects)));
    }

    /** Log shown in WooCommerce › Status › Logs (source "tassi"). */
    public function log(string $level, string $message): void
    {
        wc_get_logger()->log($level, $message, ['source' => 'tassi']);
    }
}
