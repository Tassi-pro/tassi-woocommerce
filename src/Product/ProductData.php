<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Product;

/**
 * Customs data of a product.
 *
 * WooCommerce 11.3+ has its own "Customs" fields (Commodity code, Country of origin,
 * Customs description): they are read first, the merchant enters nothing twice.
 * Before 11.3, the plugin adds its own fields (see ProductFields).
 * Either way, a variation without a value inherits from its parent product.
 */
final class ProductData
{
    public const META_HS_CODE = '_tassi_hs_code';
    public const META_ORIGIN = '_tassi_country_of_origin';

    /** Does WooCommerce handle customs fields natively? (added in 11.3.0) */
    public static function hasNativeCustoms(): bool
    {
        return defined('WC_VERSION') && version_compare((string) constant('WC_VERSION'), '11.3.0', '>=');
    }

    /** Normalized HS code (digits only), or null when missing or invalid. */
    public static function hsCode(\WC_Product $product): ?string
    {
        $raw = self::hasNativeCustoms()
            ? (string) $product->get_customs_commodity_code()
            : (string) self::inheritedMeta($product, self::META_HS_CODE);

        $code = self::normalizeHsCode($raw);

        return $code === null || $code === '' ? null : $code;
    }

    /** Country of origin (ISO alpha-2), or null. */
    public static function countryOfOrigin(\WC_Product $product): ?string
    {
        $value = self::hasNativeCustoms()
            ? (string) $product->get_customs_country_of_origin()
            : (string) self::inheritedMeta($product, self::META_ORIGIN);

        return $value === '' ? null : strtoupper($value);
    }

    /** Customs description (WooCommerce 11.3+ only), or null. */
    public static function customsDescription(\WC_Product $product): ?string
    {
        if (!self::hasNativeCustoms()) {
            return null;
        }
        $value = trim((string) $product->get_customs_description());

        return $value === '' ? null : $value;
    }

    /**
     * Keeps digits only: "6109.10.00" → "61091000".
     * An HS code has 6 digits, national nomenclatures go up to 10.
     * Returns null when the code is invalid, '' when the field is empty.
     */
    public static function normalizeHsCode(string $input): ?string
    {
        $digits = preg_replace('/[\s.\-]/', '', trim($input)) ?? '';
        if ($digits === '') {
            return '';
        }

        return preg_match('/^\d{6,10}$/', $digits) ? $digits : null;
    }

    private static function inheritedMeta(\WC_Product $product, string $key): string
    {
        $value = (string) $product->get_meta($key);
        if ($value === '' && $product->is_type('variation') && $product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());
            $value = $parent ? (string) $parent->get_meta($key) : '';
        }

        return $value;
    }
}
