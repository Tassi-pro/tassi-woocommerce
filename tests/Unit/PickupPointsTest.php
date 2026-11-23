<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\WooCommerce\Shipping\PickupPoints;

final class PickupPointsTest extends TestCase
{
    public function testCountriesFromTheSandboxResponse(): void
    {
        $countries = PickupPoints::parseCountries(['countries' => [
            ['id' => 12, 'name_fr' => 'Allemagne', 'code' => 'DE', 'available' => true, 'flag_emoji' => '🇩🇪', 'name' => 'Allemagne'],
            ['id' => 5, 'name_fr' => 'Bénin', 'code' => 'BJ', 'available' => true, 'flag_emoji' => '🇧🇯', 'name' => 'Bénin'],
            ['id' => 99, 'name' => 'Ailleurs', 'code' => 'XX', 'available' => false],
        ]]);

        $this->assertCount(2, $countries);
        $this->assertSame(['id' => 12, 'code' => 'DE', 'name' => '🇩🇪 Allemagne'], $countries[0]);
        $this->assertSame(5, $countries[1]['id']);
    }

    public function testPickupPointsList(): void
    {
        $points = PickupPoints::parseList(['pickup_points' => [
            ['id' => 112, 'name' => 'Entrepôt Cotonou', 'address' => 'Rue 12.150', 'city' => 'Cotonou', 'country_id' => 5, 'serviceable' => true, 'is_active' => true],
            ['name' => 'sans id'],
        ], 'meta' => []]);

        $this->assertCount(1, $points);
        $this->assertSame(112, $points[0]['id']);
        $this->assertTrue($points[0]['serviceable']);
    }

    public function testValidFormBuildsTheTassiPayload(): void
    {
        $problems = [];
        $payload = PickupPoints::buildCreatePayload([
            'name' => 'Entrepôt', 'address' => 'Rue 12.150', 'city' => 'Cotonou', 'country_id' => '5',
            'phone' => '+2290197000000', 'latitude' => '6,3654', 'longitude' => '2.4183', 'open' => '09:00', 'close' => '',
        ], $problems);

        $this->assertSame([], $problems);
        $this->assertSame(5, $payload['country_id'] ?? null);
        $this->assertSame(6.3654, $payload['latitude'] ?? null);
        $this->assertSame(['open' => '09:00', 'close' => '18:00', 'days' => ['mon', 'tue', 'wed', 'thu', 'fri']], $payload['collection_hours'] ?? null);
    }

    public function testInvalidFormListsEveryProblem(): void
    {
        $problems = [];
        $this->assertNull(PickupPoints::buildCreatePayload(['name' => 'X', 'latitude' => '95', 'longitude' => 'abc'], $problems));
        $this->assertCount(6, $problems); // adresse, ville, téléphone, pays, latitude, longitude
    }
}
