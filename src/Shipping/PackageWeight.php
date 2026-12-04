<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Shipping;

/**
 * Weight of a WooCommerce package, in kilograms.
 */
final class PackageWeight
{
    /**
     * Sum of weights × quantities, converted from the shop's unit.
     * Returns null when a product to ship has no weight: no rate can be computed.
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
     * Rounded up to the next 0.1 kg (never below the real weight), at least 0.1 kg.
     * Used for both the cache and the request, so the price shown matches the weight sent.
     */
    public static function roundUp(float $kg): float
    {
        return max(0.1, ceil(round($kg * 10, 6)) / 10);
    }
}
