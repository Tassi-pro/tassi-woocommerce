<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\WooCommerce\Api\ClientInterface;
use Tassi\WooCommerce\Api\Exception\ApiException;
use Tassi\WooCommerce\Api\Exception\InvalidRequestException;
use Tassi\WooCommerce\Product\ProductData;
use Tassi\WooCommerce\Shipping\PackageWeight;

/**
 * Construit le corps de POST /shipments à partir d'une commande, et vérifie avant l'envoi
 * ce que l'API exige (au moins un article, adresse du destinataire, code SH à l'international).
 */
final class ShipmentPayload
{
    /**
     * @param list<string> $problems Rempli avec les messages à afficher au marchand.
     * @return array<string,mixed>|null null si la commande ne peut pas être envoyée.
     */
    public static function fromOrder(\WC_Order $order, int $pickupPointId, string $originCountry, bool $international, array &$problems): ?array
    {
        $problems = [];
        $country = strtoupper($order->get_shipping_country() ?: $order->get_billing_country());
        $address = trim($order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2());
        $city = trim($order->get_shipping_city());

        if ($address === '') {
            $problems[] = __('l\'adresse de livraison (rue) est vide.', 'tassi-woocommerce');
        }
        if ($city === '' || $country === '') {
            $problems[] = __('la ville ou le pays de livraison manque.', 'tassi-woocommerce');
        }
        $phone = trim($order->get_shipping_phone() ?: $order->get_billing_phone());
        if ($phone === '') {
            // Tassi refuse un destinataire sans téléphone (400 « phone_number can't be blank »).
            $problems[] = __('le téléphone du destinataire est vide (obligatoire pour Tassi).', 'tassi-woocommerce');
        }
        if ($order->get_currency() !== 'EUR') {
            $problems[] = __('la commande n\'est pas en euros.', 'tassi-woocommerce');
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
                /* translators: %s: nom du produit */
                $problems[] = sprintf(__('le produit « %s » n\'a pas de code SH (Commodity code), obligatoire à l\'international.', 'tassi-woocommerce'), $product->get_name());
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
            $problems[] = __('aucun article à expédier dans la commande.', 'tassi-woocommerce');
        }
        $weight = PackageWeight::kilograms($contents);
        if ($items !== [] && $weight === null) {
            $problems[] = __('un produit de la commande n\'a pas de poids.', 'tassi-woocommerce');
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
                /* translators: %s: numéro de commande */
                'description' => sprintf(__('Commande %s', 'tassi-woocommerce'), $order->get_order_number()),
                'weight' => PackageWeight::roundUp((float) $weight),
                'declared_value' => round(array_sum(array_map(static fn (array $l): float => $l['unit_value'] * $l['quantity'], $items)), 2),
                'currency' => 'EUR',
                'order_reference' => (string) $order->get_order_number(),
                'items' => $items,
            ],
        ];
    }

    /**
     * POST /shipments, avec un repli si Tassi ne localise pas la rue du destinataire
     * (400 « Customer invalid » : latitude/longitude manquantes). On renvoie alors la ville
     * comme adresse, et la rue saisie par le client comme point de repère (landmark) :
     * le transporteur reçoit toujours le texte exact du client.
     *
     * @param array<string,mixed> $payload
     * @return array{response: array<string,mixed>, geocoding_fallback: bool}
     */
    public static function create(ClientInterface $client, array $payload, string $idempotencyKey, bool $international): array
    {
        try {
            return ['response' => $client->createShipment($payload, $idempotencyKey, $international), 'geocoding_fallback' => false];
        } catch (InvalidRequestException $e) {
            $fallback = self::withCityAsAddress($payload);
            if ($fallback === null || !self::isGeocodingError($e)) {
                throw $e;
            }

            // Autres paramètres : nouvelle clé, sinon Tassi rejouerait l'erreur.
            return ['response' => $client->createShipment($fallback, $idempotencyKey . '-city', $international), 'geocoding_fallback' => true];
        }
    }

    /** Tassi n'a pas pu calculer les coordonnées GPS de l'adresse du destinataire. */
    public static function isGeocodingError(ApiException $e): bool
    {
        $errors = is_array($e->errors) ? $e->errors : [];
        if (isset($errors['latitude']) || isset($errors['longitude'])) {
            return true;
        }

        return (bool) preg_match('/latitude|longitude|address\s*not\s*found/i', $e->describe());
    }

    /**
     * Copie du corps où l'adresse devient la ville, et l'ancienne adresse un repère.
     * Null si ce repli n'a pas de sens (pas de ville, ou adresse déjà égale à la ville).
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
     * Trouve, dans la réponse de POST /shipments, l'option du même type que celle payée par le client.
     *
     * @param array<string,mixed> $response
     * @return array{id:int|null,route_id:int}|null
     */
    public static function findOption(array $response, string $optionType): ?array
    {
        foreach ((array) ($response['delivery_options'] ?? []) as $option) {
            if (!is_array($option) || ($option['option_type'] ?? null) !== $optionType) {
                continue;
            }
            $routeId = $option['route']['id'] ?? null;
            if (is_numeric($routeId)) {
                return [
                    'id' => isset($option['id']) && is_numeric($option['id']) ? (int) $option['id'] : null,
                    'route_id' => (int) $routeId,
                ];
            }
        }

        return null;
    }

    /**
     * Clé d'idempotence stable pour une commande, une opération et une tentative.
     * Le hash du site évite les collisions entre deux boutiques branchées sur le même compte Tassi.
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
