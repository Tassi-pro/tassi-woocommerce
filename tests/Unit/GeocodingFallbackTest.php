<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\Exception\ApiException;
use Tassi\WooCommerce\Order\ShipmentPayload;

final class GeocodingFallbackTest extends TestCase
{
    public function testDetectsTheSandboxGeocodingError(): void
    {
        $e = ApiException::fromResponse(400, (string) json_encode(['message' => 'Customer invalid', 'errors' => [
            'base' => ['Address notfound: Unable to get latitude/longitude'],
            'latitude' => ['missing'],
            'longitude' => ['missing'],
        ]]));
        $this->assertTrue(ShipmentPayload::isGeocodingError($e));

        $phone = ApiException::fromResponse(400, (string) json_encode(['message' => 'Customer invalid', 'errors' => ['phone_number' => ["can't be blank"]]]));
        $this->assertFalse(ShipmentPayload::isGeocodingError($phone));
    }

    public function testStreetBecomesALandmarkAndCityTheAddress(): void
    {
        $payload = ['customer' => ['address' => 'Rue du marché', 'city' => 'Parakou', 'country_code' => 'BJ'], 'package' => []];
        $fallback = ShipmentPayload::withCityAsAddress($payload);

        $this->assertSame('Parakou', $fallback['customer']['address'] ?? null);
        $this->assertSame('Rue du marché', $fallback['customer']['landmark'] ?? null);
        $this->assertSame('BJ', $fallback['customer']['country_code'] ?? null);
    }

    public function testNoFallbackWhenAddressIsAlreadyTheCity(): void
    {
        $this->assertNull(ShipmentPayload::withCityAsAddress(['customer' => ['address' => 'parakou', 'city' => 'Parakou']]));
        $this->assertNull(ShipmentPayload::withCityAsAddress(['customer' => ['address' => 'Rue X', 'city' => '']]));
    }
}
