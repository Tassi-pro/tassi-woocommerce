<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Psr18Client;
use Tassi\Exception\AuthenticationException;
use Tassi\Exception\InvalidParametersException;
use Tassi\Exception\NotFoundException;
use Tassi\TassiClient;
use Tassi\WooCommerce\Order\ShipmentPayload;
use Tassi\WooCommerce\Shipping\RateQuoter;

/**
 * Real flow against the Tassi SANDBOX, with the plugin code on top of tassi-php.
 *
 *   TASSI_API_KEY=tassi_sec_... TASSI_PICKUP_POINT_ID=112 composer test:integration
 *
 * Holds about €11 of test money on the wallet, then cancels the shipment.
 * Never run it with a production key.
 */
final class SandboxFlowTest extends TestCase
{
    private static function client(?string $key = null): TassiClient
    {
        return new TassiClient($key ?? (string) getenv('TASSI_API_KEY'), [
            'environment' => TassiClient::ENV_SANDBOX,
            'http_client' => new Psr18Client(),
            'user_agent_suffix' => 'tassi-woocommerce-tests',
        ]);
    }

    protected function setUp(): void
    {
        if (!getenv('TASSI_API_KEY') || !getenv('TASSI_PICKUP_POINT_ID')) {
            $this->markTestSkipped('Set TASSI_API_KEY and TASSI_PICKUP_POINT_ID (sandbox).');
        }
    }

    public function testRatesCreateConfirmCancel(): void
    {
        $client = self::client();
        $pickup = (int) getenv('TASSI_PICKUP_POINT_ID');

        // 1. Rates, read as at checkout. "Rue du marché" is not located by the sandbox:
        //    the plugin must fall back to the city (RateQuoter::fetch).
        $quotes = RateQuoter::parse(RateQuoter::fetch($client, ['pickup_point_id' => $pickup] + [
            'destination' => RateQuoter::destinationPayload(['country' => 'BJ', 'city' => 'Parakou', 'address' => 'Rue du marché']),
            'package' => ['weight' => 1.2],
        ]));
        $economy = array_values(array_filter($quotes, static fn (array $q): bool => $q['option_type'] === 'economy'))[0] ?? null;
        $this->assertNotNull($economy, 'No economy option for Parakou.');
        $this->assertMatchesRegularExpression('/^\d+(\.\d+)?$/', $economy['total_price'], 'Amount expected as a decimal string.');

        // 2. Creation (nothing is charged). One key per test run.
        $run = 'it-' . bin2hex(random_bytes(4));
        $payload = [
            'pickup_point_id' => $pickup,
            'customer' => [
                'firstname' => 'Test', 'lastname' => 'Integration', 'email' => 'integration@example.com',
                'phone_number' => '+2290197000001', 'address' => 'Rue du marché', 'city' => 'Parakou', 'country_code' => 'BJ',
            ],
            'package' => [
                'description' => 'Integration test ' . $run, 'weight' => 1.2, 'declared_value' => 10, 'currency' => 'EUR',
                'items' => [['description' => 'T-shirt', 'quantity' => 1, 'unit_value' => 10, 'net_weight' => 1.2, 'country_of_origin' => 'BJ', 'hs_code' => '610910']],
            ],
        ];
        $created = ShipmentPayload::create($client, $payload, $run . '-create', false)['response'];
        $shipmentId = (int) ($created['shipment']['id'] ?? 0);
        $this->assertGreaterThan(0, $shipmentId);

        // Replaying the same key must not create a second shipment.
        $replayed = ShipmentPayload::create($client, $payload, $run . '-create', false)['response'];
        $this->assertSame($shipmentId, (int) ($replayed['shipment']['id'] ?? 0), 'Idempotency-Key: same shipment expected.');

        // 3. Confirmation of the paid option (funds held), then cancellation (funds released).
        $routeId = ShipmentPayload::routeId($created, 'economy');
        $this->assertNotNull($routeId);
        try {
            $client->shipments->confirm($routeId, $run . '-confirm');
            $this->assertSame($shipmentId, (int) ($client->shipments->get($shipmentId)['package']['id'] ?? 0));
        } finally {
            $client->shipments->cancel($shipmentId, 'Integration test', $run . '-cancel');
        }
    }

    public function testValidationErrorsReachTheMerchantBeforeAnyCall(): void
    {
        $this->expectException(InvalidParametersException::class);
        self::client()->shipments->create(['pickup_point_id' => 1, 'customer' => ['firstname' => 'X'], 'package' => ['weight' => 1]], 'it-invalid-' . bin2hex(random_bytes(4)));
    }

    public function testUnknownPickupPointIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        self::client()->rates->get(['pickup_point_id' => 999999999, 'destination' => ['city' => 'Parakou', 'country_code' => 'BJ'], 'package' => ['weight' => 1.2]]);
    }

    public function testWrongKeyIsAnAuthenticationError(): void
    {
        $this->expectException(AuthenticationException::class);
        self::client('tassi_sec_invalid_key_for_tests')->shipments->get(1);
    }
}
