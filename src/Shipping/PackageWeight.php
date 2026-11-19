<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Shipping;

/**
 * Poids d'un colis WooCommerce, en kilogrammes.
 */
final class PackageWeight
{
    /**
     * Somme des poids × quantités, convertie depuis l'unité de la boutique.
     * Renvoie null si un produit à expédier n'a pas de poids : on ne peut pas tarifer.
     *
     * @param array<int|string,array<string,mixed>> $contents  $package['contents']
     */
    public static function kilograms(array $contents): ?float
    {
        $total = 0.0;
        foreach ($contents as $item) {
            $product = $item['data'] ?? null;
            if (!$product instanceof \WC_Product || !$product->needs_shipping()) {
                continue;
            }
            $weight = (float) $product->get_weight();
            if ($weight <= 0) {
                return null;
            }
            $total += (float) wc_get_weight($weight, 'kg') * (int) ($item['quantity'] ?? 1);
        }

        return $total > 0 ? $total : null;
    }

    /**
     * Arrondi au 0,1 kg supérieur (jamais en dessous du poids réel), minimum 0,1 kg.
     * Sert à la fois au cache et à la requête, pour que le prix affiché corresponde au poids envoyé.
     */
    public static function roundUp(float $kg): float
    {
        return max(0.1, ceil(round($kg * 10, 6)) / 10);
    }
}
