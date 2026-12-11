<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Shipping;

use Tassi\Currency;
use Tassi\Exception\UnprocessableEntityException;
use Tassi\Service\Rates;
use Tassi\TassiClient;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Support\ApiErrors;

/**
 * Calls POST /rates with a short cache per destination and weight.
 */
final class RateQuoter
{
    public const CACHE_TTL = 10 * MINUTE_IN_SECONDS;
    public const NO_ROUTE_TTL = 5 * MINUTE_IN_SECONDS;

    public function __construct(
        private TassiClient $client,
        private int $pickupPointId,
        private string $cacheNamespace,
    ) {
    }

    /**
     * @param array{country:string,city:string,address?:string,postcode?:string} $destination
     * @return list<array{option_type:string,total_price:string,estimated_days:int|null,international:bool|null}>
     *         Empty when no route serves the destination (422).
     * @throws \Tassi\Exception\TassiException for any other error
     */
    public function quote(array $destination, float $weightKg): array
    {
        $payload = [
            'pickup_point_id' => $this->pickupPointId,
            'destination' => self::destinationPayload($destination),
            'package' => ['weight' => $weightKg],
        ];

        $cacheKey = 'tassi_rates_' . md5($this->cacheNamespace . '|' . Rates::cacheKey($payload));
        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = self::fetch($this->client, $payload);
        } catch (UnprocessableEntityException $e) {
            // "No route available" or destination not found: Tassi does not serve this address.
            set_transient($cacheKey, [], self::NO_ROUTE_TTL);
            $where = trim(($payload['destination']['city'] ?? '') . ', ' . ($payload['destination']['country_code'] ?? ''), ', ');
            Plugin::instance()->logOnce('no-route', [$where], static fn (string $place): string => sprintf(
                'Tassi does not serve %s (%s): Tassi shipping is not offered there.',
                $place,
                ApiErrors::describe($e),
            ), 'info');

            return [];
        }

        $quotes = self::parse($response);
        set_transient($cacheKey, $quotes, self::CACHE_TTL);

        return $quotes;
    }

    /**
     * POST /rates. When Tassi cannot locate the precise address (422, e.g. "Destination not found"
     * for a street it does not know), asks again with the city and country only:
     * an unknown street must not hide Tassi for a city it serves.
     *
     * @param array<string,mixed> $payload
     * @return array<mixed>
     * @throws UnprocessableEntityException when the city itself is not served
     */
    public static function fetch(TassiClient $client, array $payload): array
    {
        try {
            return $client->rates->get($payload);
        } catch (UnprocessableEntityException $e) {
            $destination = is_array($payload['destination'] ?? null) ? $payload['destination'] : [];
            if (!isset($destination['address']) && !isset($destination['postal_code'])) {
                throw $e;
            }
            unset($destination['address'], $destination['postal_code']);
            $payload['destination'] = $destination;

            return $client->rates->get($payload);
        }
    }

    /**
     * Destination sent to Tassi: always city and country, address and postcode when entered
     * (Tassi locates better with the full address).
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
     * Keeps only what is needed; ignores unknown fields and incomplete lines.
     * Amounts stay strings (never floats).
     *
     * @param array<mixed> $response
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
            if (isset($rate['currency']) && $rate['currency'] !== Currency::EUR) {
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
