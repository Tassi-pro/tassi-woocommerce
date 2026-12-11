<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\Currency;
use Tassi\Exception\ApiException;
use Tassi\Exception\InvalidRequestException;
use Tassi\Service\Shipments;
use Tassi\TassiClient;
use Tassi\WooCommerce\Product\ProductData;
use Tassi\WooCommerce\Shipping\PackageWeight;
use Tassi\WooCommerce\Support\ApiErrors;

/**
 * Builds the POST /shipments body from an order, and checks before sending what the API
 * requires (at least one item, the recipient's address, an HS code for international shipments).
 */
final class ShipmentPayload
{
    /**
     * @param list<string> $problems Filled with the messages to show the merchant.
     * @return array<string,mixed>|null null when the order cannot be sent.
     */
    public static function fromOrder(\WC_Order $order, int $pickupPointId, string $originCountry, bool $international, array &$problems): ?array
    {
        $problems = [];
        $country = strtoupper($order->get_shipping_country() ?: $order->get_billing_country());
        $address = trim($order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2());
        $city = trim($order->get_shipping_city());

        if ($address === '') {
            $problems[] = __('the shipping address (street) is empty.', 'tassi-woocommerce');
        }
        if ($city === '' || $country === '') {
            $problems[] = __('the shipping city or country is missing.', 'tassi-woocommerce');
        }
        $phone = trim($order->get_shipping_phone() ?: $order->get_billing_phone());
        if ($phone === '') {
            // Tassi refuses a recipient without a phone number (400 "phone_number can't be blank").
            $problems[] = __('the recipient\'s phone number is empty (required by Tassi).', 'tassi-woocommerce');
        }
        if ($order->get_currency() !== Currency::EUR) {
            $problems[] = __('the order is not in euros.', 'tassi-woocommerce');
        }

        $items = [];
        $contents = [];
        foreach ($order->get_items() as $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            if (!$product instanceof \WC_Product || !$product->needs_shipping()) {
                continue;
            }
            $quantity = max(1, (int) $item->get_quantity());
            $contents[] = ['data' => $product, 'quantity' => $quantity];

            $hsCode = ProductData::hsCode($product);
            if ($international && $hsCode === null) {
                /* translators: %s: product name */
                $problems[] = sprintf(__('the product "%s" has no HS code (product Shipping tab) or Commodity code (WooCommerce 11.3+), required for international shipping.', 'tassi-woocommerce'), $product->get_name());
            }

            $line = [
                'description' => self::truncate(ProductData::customsDescription($product) ?? $product->get_name(), 100),
                'quantity' => $quantity,
                'unit_value' => round((float) $item->get_total() / $quantity, 2),
                'net_weight' => round((float) wc_get_weight((float) $product->get_weight(), 'kg'), 3),
                'country_of_origin' => ProductData::countryOfOrigin($product) ?? $originCountry,
            ];
            if ($hsCode !== null) {
                $line['hs_code'] = $hsCode;
            }
            $items[] = $line;
        }

        if ($items === []) {
            $problems[] = __('no item to ship in the order.', 'tassi-woocommerce');
        }
        $weight = PackageWeight::kilograms($contents);
        if ($items !== [] && $weight === null) {
            $problems[] = __('a product of the order has no weight.', 'tassi-woocommerce');
        }

        if ($problems !== []) {
            return null;
        }

        $customer = [
            'firstname' => $order->get_shipping_first_name() ?: $order->get_billing_first_name(),
            'lastname' => $order->get_shipping_last_name() ?: $order->get_billing_last_name(),
            'email' => $order->get_billing_email(),
            'phone_number' => $phone,
            'address' => $address,
            'city' => $city,
            'country_code' => $country,
        ];
        $postcode = trim($order->get_shipping_postcode());
        if ($postcode !== '') {
            $customer['postal_code'] = $postcode;
        }

        return [
            'pickup_point_id' => $pickupPointId,
            'customer' => $customer,
            'package' => [
                /* translators: %s: order number */
                'description' => sprintf(__('Order %s', 'tassi-woocommerce'), $order->get_order_number()),
                'weight' => PackageWeight::roundUp((float) $weight),
                'declared_value' => round(array_sum(array_map(static fn (array $l): float => $l['unit_value'] * $l['quantity'], $items)), 2),
                'currency' => Currency::EUR,
                'order_reference' => (string) $order->get_order_number(),
                'items' => $items,
            ],
        ];
    }

    /**
     * POST /shipments, with a fallback when Tassi cannot locate the recipient's street
     * (400 "Customer invalid": latitude/longitude missing). The city is then sent as the address,
     * and the street entered by the customer as a landmark: the carrier still gets the exact text.
     *
     * @param array<string,mixed> $payload
     * @return array{response: array<string,mixed>, geocoding_fallback: bool}
     */
    public static function create(TassiClient $client, array $payload, string $idempotencyKey, bool $international): array
    {
        try {
            return ['response' => $client->shipments->create($payload, $idempotencyKey, $international), 'geocoding_fallback' => false];
        } catch (InvalidRequestException $e) {
            $fallback = self::withCityAsAddress($payload);
            if ($fallback === null || !self::isGeocodingError($e)) {
                throw $e;
            }

            // Different parameters: a new key, otherwise Tassi would replay the error.
            return ['response' => $client->shipments->create($fallback, $idempotencyKey . '-city', $international), 'geocoding_fallback' => true];
        }
    }

    /** Tassi could not compute the GPS coordinates of the recipient's address. */
    public static function isGeocodingError(ApiException $e): bool
    {
        $errors = $e->getErrors();
        if (isset($errors['latitude']) || isset($errors['longitude'])) {
            return true;
        }

        return (bool) preg_match('/latitude|longitude|address\s*not\s*found/i', ApiErrors::describe($e));
    }

    /**
     * Copy of the body where the address becomes the city, and the former address a landmark.
     * Null when this fallback makes no sense (no city, or the address already is the city).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>|null
     */
    public static function withCityAsAddress(array $payload): ?array
    {
        $customer = is_array($payload['customer'] ?? null) ? $payload['customer'] : null;
        $city = trim((string) ($customer['city'] ?? ''));
        $address = trim((string) ($customer['address'] ?? ''));
        if ($customer === null || $city === '' || strcasecmp($address, $city) === 0) {
            return null;
        }
        $landmark = trim((string) ($customer['landmark'] ?? ''));
        $customer['landmark'] = $landmark === '' ? $address : $address . ' — ' . $landmark;
        $customer['address'] = $city;
        $payload['customer'] = $customer;

        return $payload;
    }

    /**
     * Route of the delivery option of the type paid by the customer, in the POST /shipments response.
     *
     * @param array<mixed> $response
     */
    public static function routeId(array $response, string $optionType): ?int
    {
        $routeId = Shipments::findOption($response, $optionType)['route']['id'] ?? null;

        return is_numeric($routeId) ? (int) $routeId : null;
    }

    /**
     * The cheapest delivery option that has a route, in the POST /shipments response.
     *
     * @param array<mixed> $response
     * @return array<string,mixed>|null
     */
    public static function cheapestOption(array $response): ?array
    {
        $options = array_filter(
            (array) ($response['delivery_options'] ?? []),
            static fn (mixed $o): bool => is_array($o) && is_string($o['option_type'] ?? null) && is_numeric($o['route']['id'] ?? null),
        );
        usort($options, static fn (array $a, array $b): int => (float) ($a['cost'] ?? INF) <=> (float) ($b['cost'] ?? INF));

        return $options[0] ?? null;
    }

    /**
     * Stable Idempotency-Key for an order, an operation and an attempt.
     * The site hash avoids collisions between two shops on the same Tassi account.
     */
    public static function idempotencyKey(string $siteUrl, int $orderId, string $operation, int $attempt): string
    {
        return sprintf('wc-%s-%d-%s-%d', substr(hash('sha256', $siteUrl), 0, 10), $orderId, $operation, max(1, $attempt));
    }

    private static function truncate(string $text, int $max): string
    {
        $text = trim(wp_strip_all_tags($text));

        return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    }
}
