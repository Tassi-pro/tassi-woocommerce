<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Shipping;

use Tassi\WooCommerce\Api\ClientInterface;
use Tassi\WooCommerce\Api\Exception\BusinessRuleException;
use Tassi\WooCommerce\Api\Exception\NotFoundException;

/**
 * Appelle POST /rates avec un cache court par destination et poids.
 */
final class RateQuoter
{
    public const CACHE_TTL = 10 * MINUTE_IN_SECONDS;
    public const NO_ROUTE_TTL = 5 * MINUTE_IN_SECONDS;

    public function __construct(
        private ClientInterface $client,
        private int $pickupPointId,
        private string $cacheNamespace,
    ) {
    }

    /**
     * @return list<array{option_type:string,total_price:string,estimated_days:int|null}>
     *         Liste vide si aucun itinéraire ne dessert la destination (422).
     * @throws \Tassi\WooCommerce\Api\Exception\TassiException pour toute autre erreur
     */
    public function quote(string $countryCode, string $city, float $weightKg): array
    {
        $payload = [
            'pickup_point_id' => $this->pickupPointId,
            'destination' => [
                'city' => $city,
                'country_code' => strtoupper($countryCode),
            ],
            'package' => ['weight' => $weightKg],
        ];

        $cacheKey = 'tassi_rates_' . md5((string) wp_json_encode([$this->cacheNamespace, $payload, strtolower($city)]));
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = $this->client->rates($payload);
        } catch (BusinessRuleException) {
            // « No route available » ou destination introuvable : Tassi ne dessert pas cette adresse.
            set_transient($cacheKey, [], self::NO_ROUTE_TTL);

            return [];
        }

        $quotes = self::parse($response);
        set_transient($cacheKey, $quotes, self::CACHE_TTL);

        return $quotes;
    }

    /**
     * Ne garde que ce dont on a besoin ; ignore les champs inconnus et les lignes incomplètes.
     * Les montants restent des chaînes (jamais de flottant).
     *
     * @param array<string,mixed> $response
     * @return list<array{option_type:string,total_price:string,estimated_days:int|null}>
     */
    public static function parse(array $response): array
    {
        $quotes = [];
        foreach ((array) ($response['rates'] ?? []) as $rate) {
            if (!is_array($rate) || !is_string($rate['option_type'] ?? null) || !is_numeric($rate['total_price'] ?? null)) {
                continue;
            }
            if (isset($rate['currency']) && $rate['currency'] !== 'EUR') {
                continue;
            }
            $quotes[] = [
                'option_type' => $rate['option_type'],
                'total_price' => (string) $rate['total_price'],
                'estimated_days' => isset($rate['estimated_days']) && is_numeric($rate['estimated_days']) ? (int) $rate['estimated_days'] : null,
            ];
        }

        return $quotes;
    }
}
