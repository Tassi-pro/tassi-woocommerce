<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\WooCommerce\Shipping\PackageWeight;
use Tassi\WooCommerce\Shipping\RateQuoter;

final class RatesTest extends TestCase
{
    public function testParseKeepsAmountsAsStringsAndIgnoresUnknownFields(): void
    {
        $quotes = RateQuoter::parse([
            'rates' => [
                ['option_type' => 'express', 'total_price' => '12.63', 'currency' => 'EUR', 'estimated_days' => 1, 'new_field' => true],
                ['option_type' => 'economy', 'total_price' => '11.35', 'currency' => 'EUR', 'estimated_days' => 2],
                ['option_type' => 'standard', 'total_price' => null],
                ['option_type' => 'other', 'total_price' => '5.00', 'currency' => 'USD'],
            ],
            'international' => false,
        ]);

        $this->assertCount(2, $quotes);
        $this->assertSame('12.63', $quotes[0]['total_price']);
        $this->assertSame(2, $quotes[1]['estimated_days']);
        $this->assertFalse($quotes[0]['international']);
    }

    public function testDestinationPayload(): void
    {
        $this->assertSame(
            ['address' => 'Rue du marché', 'city' => 'Parakou', 'postal_code' => '02BP', 'country_code' => 'BJ'],
            RateQuoter::destinationPayload(['country' => 'bj', 'city' => ' Parakou ', 'address' => 'Rue du marché ', 'postcode' => '02BP']),
        );
        $this->assertSame(
            ['city' => 'Lomé', 'country_code' => 'TG'],
            RateQuoter::destinationPayload(['country' => 'TG', 'city' => 'Lomé', 'address' => '', 'postcode' => '']),
        );
    }

    public function testWeightIsRoundedUpToTenthOfKilo(): void
    {
        $this->assertSame(1.2, PackageWeight::roundUp(1.2));
        $this->assertSame(1.3, PackageWeight::roundUp(1.21));
        $this->assertSame(0.1, PackageWeight::roundUp(0.01));
        $this->assertSame(0.3, PackageWeight::roundUp(0.1 + 0.2));
    }
}
