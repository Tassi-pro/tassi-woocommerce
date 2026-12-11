<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Shipping;

use Tassi\Currency;
use Tassi\Exception\TassiException;
use Tassi\OptionType;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Product\ProductData;
use Tassi\WooCommerce\Support\ApiErrors;

/**
 * "Tassi" shipping method, to add to a shipping zone.
 * Every option returned by POST /rates becomes a rate at checkout.
 */
class TassiShippingMethod extends \WC_Shipping_Method
{
    public const ID = 'tassi';

    /** @param int $instance_id */
    public function __construct($instance_id = 0)
    {
        $this->id = self::ID;
        $this->instance_id = absint($instance_id);
        $this->method_title = __('Tassi', 'tassi-woocommerce');
        $this->method_description = __('Rates calculated live by Tassi (express, standard, economy).', 'tassi-woocommerce');
        $this->supports = ['shipping-zones', 'instance-settings', 'instance-settings-modal'];

        $this->instance_form_fields = [
            'title' => [
                'title' => __('Title shown', 'tassi-woocommerce'),
                'type' => 'text',
                'default' => __('Tassi delivery', 'tassi-woocommerce'),
            ],
            'options' => [
                'title' => __('Options offered', 'tassi-woocommerce'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'default' => OptionType::ALL,
                'options' => self::optionLabels(),
            ],
            'fallback_cost' => [
                'title' => __('Fallback cost (€)', 'tassi-woocommerce'),
                'type' => 'price',
                'default' => '',
                'placeholder' => __('Empty = no fallback rate', 'tassi-woocommerce'),
                'description' => __('Offered when Tassi cannot be reached or returns an error. Orders paid at this rate wait for your confirmation (order action). Leave empty to hide Tassi in that case.', 'tassi-woocommerce'),
                'desc_tip' => true,
            ],
            'fallback_option' => [
                'title' => __('Fallback rate option', 'tassi-woocommerce'),
                'type' => 'select',
                'default' => OptionType::STANDARD,
                'options' => self::optionLabels(),
            ],
        ];

        $this->init_settings();
        $this->title = (string) $this->get_option('title', __('Tassi delivery', 'tassi-woocommerce'));

        add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
    }

    /** @return array<string,string> */
    public static function optionLabels(): array
    {
        return [
            OptionType::EXPRESS => __('Express', 'tassi-woocommerce'),
            OptionType::STANDARD => __('Standard', 'tassi-woocommerce'),
            OptionType::ECONOMY => __('Economy', 'tassi-woocommerce'),
        ];
    }

    /** @param array<string,mixed> $package */
    public function calculate_shipping($package = []): void
    {
        $plugin = Plugin::instance();
        $settings = $plugin->settings();

        if (get_woocommerce_currency() !== Currency::EUR || !$settings->isConfigured()) {
            return; // Tassi only charges in euros.
        }

        $country = strtoupper((string) ($package['destination']['country'] ?? ''));
        $city = trim((string) ($package['destination']['city'] ?? ''));
        if ($country === '' || $city === '') {
            return; // Address not entered yet: WooCommerce will recalculate.
        }

        $contents = (array) ($package['contents'] ?? []);
        $weight = PackageWeight::kilograms($contents);
        if ($weight === null) {
            $plugin->logOnce('no-weight', self::productNames($contents, static fn (\WC_Product $p): bool => (float) $p->get_weight() <= 0), static fn (string $names): string => sprintf(
                'Tassi hidden at checkout: no weight for %s. Set the weight (Shipping tab of the product).',
                $names,
            ));

            return;
        }

        if ($country !== $settings->originCountry()) {
            $missing = self::productNames($contents, static fn (\WC_Product $p): bool => ProductData::hsCode($p) === null);
            if ($missing !== []) {
                $plugin->logOnce('no-hs-' . $country, $missing, static fn (string $names): string => sprintf(
                    'International shipping to %s hidden: no HS code for %s. Set the "HS code" (Shipping tab of the product) or, in WooCommerce 11.3+, the "Commodity code" (Customs).',
                    $country,
                    $names,
                ));

                return;
            }
        }

        $enabled = array_intersect(OptionType::ALL, (array) $this->get_option('options', OptionType::ALL));

        try {
            $quotes = $plugin->rateQuoter()->quote([
                'country' => $country,
                'city' => $city,
                'address' => trim((string) ($package['destination']['address'] ?? '') . ' ' . (string) ($package['destination']['address_2'] ?? '')),
                'postcode' => (string) ($package['destination']['postcode'] ?? ''),
            ], PackageWeight::roundUp($weight));
        } catch (TassiException $e) {
            $plugin->logOnce('rates-' . $e::class, [], static fn (): string => 'POST /rates: ' . ApiErrors::describe($e), 'error');
            $this->addFallbackRate($package);

            return;
        }

        $labels = self::optionLabels();
        foreach ($quotes as $quote) {
            if (!in_array($quote['option_type'], $enabled, true)) {
                continue;
            }
            $label = $this->title . ' – ' . ($labels[$quote['option_type']] ?? $quote['option_type']);
            if ($quote['estimated_days'] !== null) {
                /* translators: %d: number of business days */
                $label .= ' ' . sprintf(_n('(%d business day)', '(%d business days)', $quote['estimated_days'], 'tassi-woocommerce'), $quote['estimated_days']);
            }
            $this->add_rate([
                'id' => $this->get_rate_id($quote['option_type']),
                'label' => $label,
                'cost' => $quote['total_price'],
                'package' => $package,
                'meta_data' => [
                    OrderMeta::ITEM_OPTION_TYPE => $quote['option_type'],
                    OrderMeta::ITEM_QUOTED_PRICE => $quote['total_price'],
                    // Reused when the shipment is created.
                    OrderMeta::ITEM_INTERNATIONAL => $quote['international'] === null ? '' : ($quote['international'] ? 'yes' : 'no'),
                ],
            ]);
        }
    }

    /** @param array<string,mixed> $package */
    private function addFallbackRate(array $package): void
    {
        $cost = (string) $this->get_option('fallback_cost');
        if ($cost === '' || !is_numeric(wc_format_decimal($cost))) {
            return;
        }
        $option = (string) $this->get_option('fallback_option');
        $this->add_rate([
            'id' => $this->get_rate_id($option),
            'label' => $this->title,
            'cost' => wc_format_decimal($cost),
            'package' => $package,
            'meta_data' => [
                OrderMeta::ITEM_OPTION_TYPE => $option,
                OrderMeta::ITEM_FALLBACK => 'yes', // ShipmentCreator then knows Tassi did not confirm the price.
            ],
        ]);
    }

    /**
     * Names of the products to ship that match $condition (e.g. no weight, no HS code).
     *
     * @param array<int|string,array<string,mixed>> $contents
     * @param callable(\WC_Product): bool $condition
     * @return list<string>
     */
    private static function productNames(array $contents, callable $condition): array
    {
        $names = [];
        foreach ($contents as $item) {
            $product = $item['data'] ?? null;
            if ($product instanceof \WC_Product && $product->needs_shipping() && $condition($product)) {
                $names[$product->get_id()] = sprintf('"%s" (#%d)', $product->get_name(), $product->get_id());
            }
        }

        return array_values($names);
    }
}
