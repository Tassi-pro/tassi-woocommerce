<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Product;

/**
 * Données douanières d'un produit.
 *
 * WooCommerce 11.3+ a ses propres champs « Customs » (Commodity code, Country of origin,
 * Customs description) : on les lit en priorité, le marchand ne saisit rien en double.
 * Avant 11.3, le plugin ajoute ses propres champs (voir ProductFields).
 * Dans les deux cas, une variation sans valeur hérite de son produit parent.
 */
final class ProductData
{
    public const META_HS_CODE = '_tassi_hs_code';
    public const META_ORIGIN = '_tassi_country_of_origin';

    /** WooCommerce gère-t-il nativement les champs douane ? (ajoutés en 11.3.0) */
    public static function hasNativeCustoms(): bool
    {
        return defined('WC_VERSION') && version_compare((string) constant('WC_VERSION'), '11.3.0', '>=');
    }

    /** Code SH normalisé (chiffres seulement), ou null s'il manque ou est invalide. */
    public static function hsCode(\WC_Product $product): ?string
    {
        $raw = self::hasNativeCustoms()
            ? (string) $product->get_customs_commodity_code()
            : (string) self::inheritedMeta($product, self::META_HS_CODE);

        $code = self::normalizeHsCode($raw);

        return $code === null || $code === '' ? null : $code;
    }

    /** Pays d'origine (ISO alpha-2), ou null. */
    public static function countryOfOrigin(\WC_Product $product): ?string
    {
        $value = self::hasNativeCustoms()
            ? (string) $product->get_customs_country_of_origin()
            : (string) self::inheritedMeta($product, self::META_ORIGIN);

        return $value === '' ? null : strtoupper($value);
    }

    /** Description douanière (WooCommerce 11.3+ seulement), ou null. */
    public static function customsDescription(\WC_Product $product): ?string
    {
        if (!self::hasNativeCustoms()) {
            return null;
        }
        $value = trim((string) $product->get_customs_description());

        return $value === '' ? null : $value;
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
