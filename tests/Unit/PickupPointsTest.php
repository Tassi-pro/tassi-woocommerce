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

    public function testCountriesReadEveryPage(): void
    {
        $queries = [];
        $pages = [
            1 => ['countries' => [['id' => 5, 'code' => 'BJ', 'name' => 'Benin']], 'meta' => ['next_page' => 2]],
            2 => ['countries' => [['id' => 31, 'code' => 'TG', 'name' => 'Togo']], 'meta' => ['next_page' => null]],
        ];

        $countries = PickupPoints::fetchCountries(function (array $query) use (&$queries, $pages): array {
            $queries[] = $query;

            return $pages[$query['page']];
        }, 'en');

        $this->assertSame([5, 31], array_column($countries, 'id'));
        $this->assertSame(['page' => 1, 'per_page' => PickupPoints::COUNTRIES_PER_PAGE, 'locale' => 'en'], $queries[0]);
        $this->assertCount(2, $queries);
    }

    public function testCountriesStopWithoutPagination(): void
    {
        $calls = 0;
        PickupPoints::fetchCountries(function () use (&$calls): array {
            $calls++;

            return ['countries' => [['id' => 5, 'code' => 'BJ', 'name' => 'Benin']]];
        }, 'fr');

        $this->assertSame(1, $calls);
    }

    public function testCountryLanguage(): void
    {
        $this->assertSame('fr', PickupPoints::countryLanguage('fr_FR'));
        $this->assertSame('fr', PickupPoints::countryLanguage('fr_BE'));
        $this->assertSame('en', PickupPoints::countryLanguage('en_US'));
        $this->assertSame('en', PickupPoints::countryLanguage('de_DE'));
    }

    public function testPickupPointsList(): void
    {
        $points = PickupPoints::parseList(['pickup_points' => [
            ['id' => 112, 'name' => 'Cotonou warehouse', 'address' => 'Rue 12.150', 'city' => 'Cotonou', 'country_id' => 5, 'serviceable' => true, 'is_active' => true],
            ['name' => 'no id'],
        ], 'meta' => []]);

        $this->assertCount(1, $points);
        $this->assertSame(112, $points[0]['id']);
        $this->assertTrue($points[0]['serviceable']);
    }

    public function testValidFormBuildsTheTassiPayload(): void
    {
        $problems = [];
        $payload = PickupPoints::buildCreatePayload([
            'name' => 'Warehouse', 'address' => 'Rue 12.150', 'city' => 'Cotonou', 'country_id' => '5',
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
        $this->assertCount(6, $problems); // address, city, phone, country, latitude, longitude
    }
}
