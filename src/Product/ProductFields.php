<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Product;

/**
 * "HS code" and "Country of origin" fields in the Shipping tab of products and variations.
 * Only for WooCommerce < 11.3: from 11.3 on, the native "Customs" fields are used.
 */
final class ProductFields
{
    public function register(): void
    {
        add_action('woocommerce_product_options_shipping', [$this, 'renderProductFields']);
        add_action('woocommerce_admin_process_product_object', [$this, 'saveProduct']);
        add_action('woocommerce_product_after_variable_attributes', [$this, 'renderVariationFields'], 10, 3);
        add_action('woocommerce_save_product_variation', [$this, 'saveVariation'], 10, 2);
    }

    public function renderProductFields(): void
    {
        echo '<div class="options_group">';
        woocommerce_wp_text_input([
            'id' => ProductData::META_HS_CODE,
            'label' => __('HS code', 'tassi-woocommerce'),
            'placeholder' => __('e.g. 6109.10', 'tassi-woocommerce'),
            'desc_tip' => true,
            'description' => __('Harmonized System code (6 to 10 digits). Required for international Tassi deliveries.', 'tassi-woocommerce'),
        ]);
        woocommerce_wp_select([
            'id' => ProductData::META_ORIGIN,
            'label' => __('Country of origin', 'tassi-woocommerce'),
            'options' => $this->countryOptions(__('— Pickup point country —', 'tassi-woocommerce')),
            'desc_tip' => true,
            'description' => __('Country of manufacture, declared to customs.', 'tassi-woocommerce'),
        ]);
        echo '</div>';
    }

    public function saveProduct(\WC_Product $product): void
    {
        // The product form nonce is already checked by WooCommerce.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $this->apply(
            $product,
            isset($_POST[ProductData::META_HS_CODE]) ? sanitize_text_field(wp_unslash($_POST[ProductData::META_HS_CODE])) : '',
            isset($_POST[ProductData::META_ORIGIN]) ? sanitize_text_field(wp_unslash($_POST[ProductData::META_ORIGIN])) : '',
        );
        // phpcs:enable
    }

    /**
     * @param int $loop
     * @param array<string,mixed> $variationData
     * @param \WP_Post $variation
     */
    public function renderVariationFields($loop, $variationData, $variation): void
    {
        $product = wc_get_product($variation->ID);
        if (!$product) {
            return;
        }
        woocommerce_wp_text_input([
            'id' => ProductData::META_HS_CODE . "_{$loop}",
            'name' => ProductData::META_HS_CODE . "[{$loop}]",
            'value' => (string) $product->get_meta(ProductData::META_HS_CODE),
            'label' => __('HS code', 'tassi-woocommerce'),
            'placeholder' => __('Inherited from the parent product', 'tassi-woocommerce'),
            'wrapper_class' => 'form-row form-row-first',
        ]);
        woocommerce_wp_select([
            'id' => ProductData::META_ORIGIN . "_{$loop}",
            'name' => ProductData::META_ORIGIN . "[{$loop}]",
            'value' => (string) $product->get_meta(ProductData::META_ORIGIN),
            'label' => __('Country of origin', 'tassi-woocommerce'),
            'options' => $this->countryOptions(__('— Inherited from the parent product —', 'tassi-woocommerce')),
            'wrapper_class' => 'form-row form-row-last',
        ]);
    }

    public function saveVariation(int $variationId, int $loop): void
    {
        $product = wc_get_product($variationId);
        if (!$product) {
            return;
        }
        // Nonce checked by the WooCommerce AJAX call that saves variations.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $hs = isset($_POST[ProductData::META_HS_CODE][$loop]) ? sanitize_text_field(wp_unslash($_POST[ProductData::META_HS_CODE][$loop])) : '';
        $origin = isset($_POST[ProductData::META_ORIGIN][$loop]) ? sanitize_text_field(wp_unslash($_POST[ProductData::META_ORIGIN][$loop])) : '';
        // phpcs:enable
        $this->apply($product, $hs, $origin);
        $product->save();
    }

    private function apply(\WC_Product $product, string $hsInput, string $origin): void
    {
        $hs = ProductData::normalizeHsCode($hsInput);
        if ($hs === null) {
            \WC_Admin_Meta_Boxes::add_error(sprintf(
                /* translators: 1: code entered, 2: product name */
                __('HS code "%1$s" ignored for "%2$s": it must have 6 to 10 digits.', 'tassi-woocommerce'),
                $hsInput,
                $product->get_name(),
            ));
        } elseif ($hs === '') {
            $product->delete_meta_data(ProductData::META_HS_CODE);
        } else {
            $product->update_meta_data(ProductData::META_HS_CODE, $hs);
        }

        $origin = strtoupper($origin);
        if ($origin !== '' && isset(WC()->countries->get_countries()[$origin])) {
            $product->update_meta_data(ProductData::META_ORIGIN, $origin);
        } else {
            $product->delete_meta_data(ProductData::META_ORIGIN);
        }
    }

    /** @return array<string,string> */
    private function countryOptions(string $emptyLabel): array
    {
        return ['' => $emptyLabel] + WC()->countries->get_countries();
    }
}
