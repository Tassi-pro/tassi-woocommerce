<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\WooCommerce\Api\ClientInterface;
use Tassi\WooCommerce\Api\Exception\BusinessRuleException;
use Tassi\WooCommerce\Shipping\RateQuoter;

final class RateFallbackTest extends TestCase
{
    /** Faux client : refuse toute destination avec une adresse, accepte ville + pays. */
    private static function client(bool $cityServed = true): ClientInterface
    {
        return new class ($cityServed) implements ClientInterface {
            /** @var list<array<string,mixed>> */
            public array $calls = [];

            public function __construct(private bool $cityServed)
            {
            }

            public function rates(array $payload): array
            {
                $this->calls[] = $payload;
                if (isset($payload['destination']['address']) || !$this->cityServed) {
                    throw new BusinessRuleException(422, ['Destination not found']);
                }

                return ['rates' => [['option_type' => 'economy', 'total_price' => '11.35', 'currency' => 'EUR']]];
            }

            public function createShipment(array $payload, string $idempotencyKey, bool $international = false): array { return []; }
            public function confirmShipment(int $routeId, string $idempotencyKey): array { return []; }
            public function cancelShipment(int $shipmentId, string $idempotencyKey, ?string $reason = null): array { return []; }
            public function getPackage(int $packageId): array { return []; }
            public function searchShipments(string $query): array { return []; }
            public function createWebhookEndpoint(string $url, array $events, string $description): array { return []; }
            public function testWebhookEndpoint(int $endpointId): array { return []; }
            public function getShippingLabels(int $packageId): array { return []; }
            public function listPickupPoints(): array { return []; }
            public function createPickupPoint(array $fields): array { return []; }
            public function listCountries(): array { return []; }
        };
    }

    private const PAYLOAD = [
        'pickup_point_id' => 112,
        'destination' => ['address' => 'Rue inconnue', 'city' => 'Parakou', 'postal_code' => '02BP', 'country_code' => 'BJ'],
        'package' => ['weight' => 1.2],
    ];

    public function testUnknownStreetFallsBackToCity(): void
    {
        $client = self::client();
        $response = RateQuoter::fetch($client, self::PAYLOAD);

        $this->assertSame('11.35', $response['rates'][0]['total_price']);
        $this->assertCount(2, $client->calls);
        $this->assertSame(['city' => 'Parakou', 'country_code' => 'BJ'], $client->calls[1]['destination']);
    }

    public function testCityNotServedStillHidesTassi(): void
    {
        $this->expectException(BusinessRuleException::class);
        RateQuoter::fetch(self::client(false), self::PAYLOAD);
    }

    public function testNoSecondCallWithoutAddress(): void
    {
        $client = self::client(false);
        try {
            RateQuoter::fetch($client, ['destination' => ['city' => 'Agadez', 'country_code' => 'NE']] + self::PAYLOAD);
        } catch (BusinessRuleException) {
        }
        $this->assertCount(1, $client->calls);
    }
}
