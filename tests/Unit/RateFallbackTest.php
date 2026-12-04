<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\Exception\UnprocessableEntityException;
use Tassi\TassiClient;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Shipping\RateQuoter;
use Tassi\WooCommerce\Tests\Support\Wp;

final class RateFallbackTest extends TestCase
{
    private const PAYLOAD = [
        'pickup_point_id' => 112,
        'destination' => ['address' => 'Rue inconnue', 'city' => 'Parakou', 'postal_code' => '02BP', 'country_code' => 'BJ'],
        'package' => ['weight' => 1.2],
    ];

    protected function setUp(): void
    {
        Wp::reset();
    }

    private static function client(): TassiClient
    {
        return Plugin::instance()->client(null, 0);
    }

    public function testUnknownStreetFallsBackToCity(): void
    {
        Wp::respond(422, ['message' => 'Destination not found']);
        Wp::respond(200, ['rates' => [['option_type' => 'economy', 'total_price' => '11.35', 'currency' => 'EUR']]]);

        $response = RateQuoter::fetch(self::client(), self::PAYLOAD);

        $this->assertSame('11.35', $response['rates'][0]['total_price']);
        $this->assertSame(['POST /rates', 'POST /rates'], Wp::calls());
        $this->assertSame(['city' => 'Parakou', 'country_code' => 'BJ'], Wp::$requests[1]['body']['destination']);
    }

    public function testCityNotServedStillHidesTassi(): void
    {
        Wp::respond(422, ['message' => 'Destination not found']);
        Wp::respond(422, ['message' => 'No route available']);

        $this->expectException(UnprocessableEntityException::class);
        RateQuoter::fetch(self::client(), self::PAYLOAD);
    }

    public function testNoSecondCallWithoutAddress(): void
    {
        Wp::respond(422, ['message' => 'No route available']);
        try {
            RateQuoter::fetch(self::client(), ['destination' => ['city' => 'Agadez', 'country_code' => 'NE']] + self::PAYLOAD);
        } catch (UnprocessableEntityException) {
        }
        $this->assertCount(1, Wp::$requests);
    }
}
