<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Shipping;

use Tassi\WooCommerce\Api\ClientInterface;
use Tassi\WooCommerce\Api\Exception\BusinessRuleException;
use Tassi\WooCommerce\Api\Exception\NotFoundException;
use Tassi\WooCommerce\Plugin;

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
     * @param array{country:string,city:string,address?:string,postcode?:string} $destination
     * @return list<array{option_type:string,total_price:string,estimated_days:int|null,international:bool|null}>
     *         Liste vide si aucun itinéraire ne dessert la destination (422).
     * @throws \Tassi\WooCommerce\Api\Exception\TassiException pour toute autre erreur
     */
    public function quote(array $destination, float $weightKg): array
    {
        $payload = [
            'pickup_point_id' => $this->pickupPointId,
            'destination' => self::destinationPayload($destination),
            'package' => ['weight' => $weightKg],
        ];

        $cacheKey = 'tassi_rates_' . md5((string) wp_json_encode([$this->cacheNamespace, self::normalizeForCache($payload)]));
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = self::fetch($this->client, $payload);
        } catch (BusinessRuleException $e) {
            // « No route available » ou destination introuvable : Tassi ne dessert pas cette adresse.
            set_transient($cacheKey, [], self::NO_ROUTE_TTL);
            $where = trim(($payload['destination']['city'] ?? '') . ', ' . ($payload['destination']['country_code'] ?? ''), ', ');
            Plugin::instance()->logOnce('no-route', [$where], static fn (string $place): string => sprintf(
                'Tassi ne dessert pas %s (%s) : la livraison Tassi n\'y est pas proposée.',
                $place,
                $e->describe(),
            ), 'info');

            return [];
        }

        $quotes = self::parse($response);
        set_transient($cacheKey, $quotes, self::CACHE_TTL);

        return $quotes;
    }

    /**
     * POST /rates. Si Tassi ne localise pas l'adresse précise (422, ex. « Destination not found »
     * pour une rue qu'il ne connaît pas), redemande avec la ville et le pays seulement :
     * une rue inconnue ne doit pas masquer Tassi pour une ville desservie.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     * @throws BusinessRuleException si la ville elle-même n'est pas desservie
     */
    public static function fetch(ClientInterface $client, array $payload): array
    {
        try {
            return $client->rates($payload);
        } catch (BusinessRuleException $e) {
            $destination = is_array($payload['destination'] ?? null) ? $payload['destination'] : [];
            if (!isset($destination['address']) && !isset($destination['postal_code'])) {
                throw $e;
            }
            unset($destination['address'], $destination['postal_code']);
            $payload['destination'] = $destination;

            return $client->rates($payload);
        }
    }

    /**
     * Destination envoyée à Tassi : ville et pays toujours, adresse et code postal s'ils sont saisis
     * (Tassi géolocalise mieux avec l'adresse complète).
     *
     * @param array{country:string,city:string,address?:string,postcode?:string} $destination
     * @return array<string,string>
     */
    public static function destinationPayload(array $destination): array
    {
        $payload = [];
        $address = trim((string) ($destination['address'] ?? ''));
        if ($address !== '') {
            $payload['address'] = $address;
        }
        $payload['city'] = trim($destination['city']);
        $postcode = trim((string) ($destination['postcode'] ?? ''));
        if ($postcode !== '') {
            $payload['postal_code'] = $postcode;
        }
        $payload['country_code'] = strtoupper(trim($destination['country']));

        return $payload;
    }

    /**
     * « Parakou » et « parakou  » donnent la même clé de cache.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private static function normalizeForCache(array $payload): array
    {
        array_walk_recursive($payload, static function (&$value): void {
            if (is_string($value)) {
                $value = strtolower((string) preg_replace('/\s+/', ' ', trim($value)));
            }
        });

        return $payload;
    }

    /**
     * Ne garde que ce dont on a besoin ; ignore les champs inconnus et les lignes incomplètes.
     * Les montants restent des chaînes (jamais de flottant).
     *
     * @param array<string,mixed> $response
     * @return list<array{option_type:string,total_price:string,estimated_days:int|null,international:bool|null}>
     */
    public static function parse(array $response): array
    {
        $international = isset($response['international']) && is_bool($response['international']) ? $response['international'] : null;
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
                'international' => $international,
            ];
        }

        return $quotes;
    }
}
