<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Product;

/**
 * Données douanières d'un produit. Une variation sans valeur hérite de son produit parent.
 */
final class ProductData
{
    public const META_HS_CODE = '_tassi_hs_code';
    public const META_ORIGIN = '_tassi_country_of_origin';

    public static function hsCode(\WC_Product $product): ?string
    {
        return self::inherited($product, self::META_HS_CODE);
    }

    public static function countryOfOrigin(\WC_Product $product): ?string
    {
        return self::inherited($product, self::META_ORIGIN);
    }

    /**
     * Garde uniquement les chiffres : « 6109.10.00 » → « 61091000 ».
     * Un code SH fait 6 chiffres, les nomenclatures nationales vont jusqu'à 10.
     * Renvoie null si le code est invalide, '' si le champ est vide.
     */
    public static function normalizeHsCode(string $input): ?string
    {
        $digits = preg_replace('/[\s.\-]/', '', trim($input)) ?? '';
        if ($digits === '') {
            return '';
        }

        return preg_match('/^\d{6,10}$/', $digits) ? $digits : null;
    }

    private static function inherited(\WC_Product $product, string $key): ?string
    {
        $value = (string) $product->get_meta($key);
        if ($value === '' && $product->is_type('variation') && $product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());
            $value = $parent ? (string) $parent->get_meta($key) : '';
        }

        return $value === '' ? null : $value;
    }
}
