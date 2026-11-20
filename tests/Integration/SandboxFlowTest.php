<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Psr18Client;
use Tassi\WooCommerce\Api\Exception\AuthenticationException;
use Tassi\WooCommerce\Api\Exception\InvalidRequestException;
use Tassi\WooCommerce\Api\Exception\NotFoundException;
use Tassi\WooCommerce\Api\TassiPhpClient;
use Tassi\WooCommerce\Order\ShipmentPayload;
use Tassi\WooCommerce\Shipping\RateQuoter;

/**
 * Parcours réel contre la SANDBOX Tassi, avec le client du plugin (TassiPhpClient + tassi-php).
 *
 *   TASSI_API_KEY=tassi_sec_... TASSI_PICKUP_POINT_ID=112 composer test:integration
 *
 * Bloque environ 11 € fictifs sur le wallet, puis annule l'expédition.
 * Ne jamais lancer avec une clé de production.
 */
final class SandboxFlowTest extends TestCase
{
    private const SANDBOX = 'https://sandbox-api.tassi.pro';

    private static function client(?string $key = null): TassiPhpClient
    {
        return new TassiPhpClient(
            $key ?? (string) getenv('TASSI_API_KEY'),
            self::SANDBOX,
            15.0,
            'tassi-woocommerce-tests',
            new Psr18Client(),
        );
    }

    protected function setUp(): void
    {
        if (!getenv('TASSI_API_KEY') || !getenv('TASSI_PICKUP_POINT_ID')) {
            $this->markTestSkipped('Définir TASSI_API_KEY et TASSI_PICKUP_POINT_ID (sandbox).');
        }
    }

    public function testRatesCreateConfirmCancel(): void
    {
        $client = self::client();
        $pickup = (int) getenv('TASSI_PICKUP_POINT_ID');

        // 1. Tarifs, lus comme au paiement. « Rue du marché » n'est pas localisée par la sandbox :
        //    le plugin doit se rabattre sur la ville (RateQuoter::fetch).
        $quotes = RateQuoter::parse(RateQuoter::fetch($client, ['pickup_point_id' => $pickup] + [
            'destination' => RateQuoter::destinationPayload(['country' => 'BJ', 'city' => 'Parakou', 'address' => 'Rue du marché']),
            'package' => ['weight' => 1.2],
        ]));
        $economy = array_values(array_filter($quotes, static fn (array $q): bool => $q['option_type'] === 'economy'))[0] ?? null;
        $this->assertNotNull($economy, 'Pas d\'option economy pour Parakou.');
        $this->assertMatchesRegularExpression('/^\d+(\.\d+)?$/', $economy['total_price'], 'Montant attendu en chaîne décimale.');

        // 2. Création (rien n'est facturé). Clé unique par exécution du test.
        $run = 'it-' . bin2hex(random_bytes(4));
        // « Rue du marché » n'est pas localisée par la sandbox : le plugin se replie sur la ville.
        $result = ShipmentPayload::create($client, [
            'pickup_point_id' => $pickup,
            'customer' => [
                'firstname' => 'Test', 'lastname' => 'Integration', 'email' => 'integration@example.com',
                'phone_number' => '+2290197000001', 'address' => 'Rue du marché', 'city' => 'Parakou', 'country_code' => 'BJ',
            ],
            'package' => [
                'description' => 'Test d\'intégration ' . $run, 'weight' => 1.2, 'declared_value' => 10, 'currency' => 'EUR',
                'items' => [['description' => 'T-shirt', 'quantity' => 1, 'unit_value' => 10, 'net_weight' => 1.2, 'country_of_origin' => 'BJ', 'hs_code' => '610910']],
            ],
        ], $run . '-create', false);
        $created = $result['response'];
        $shipmentId = (int) ($created['shipment']['id'] ?? 0);
        $this->assertGreaterThan(0, $shipmentId);

        // Rejouer la même clé ne doit pas créer une deuxième expédition.
        $replayed = ShipmentPayload::create($client, [
            'pickup_point_id' => $pickup,
            'customer' => [
                'firstname' => 'Test', 'lastname' => 'Integration', 'email' => 'integration@example.com',
                'phone_number' => '+2290197000001', 'address' => 'Rue du marché', 'city' => 'Parakou', 'country_code' => 'BJ',
            ],
            'package' => [
                'description' => 'Test d\'intégration ' . $run, 'weight' => 1.2, 'declared_value' => 10, 'currency' => 'EUR',
                'items' => [['description' => 'T-shirt', 'quantity' => 1, 'unit_value' => 10, 'net_weight' => 1.2, 'country_of_origin' => 'BJ', 'hs_code' => '610910']],
            ],
        ], $run . '-create', false)['response'];
        $this->assertSame($shipmentId, (int) ($replayed['shipment']['id'] ?? 0), 'Idempotency-Key : même expédition attendue.');

        // 3. Confirmation de l'option payée (fonds bloqués), puis annulation (fonds libérés).
        $option = ShipmentPayload::findOption($created, 'economy');
        $this->assertNotNull($option);
        try {
            $client->confirmShipment($option['route_id'], $run . '-confirm');
            $this->assertSame($shipmentId, (int) ($client->getPackage($shipmentId)['package']['id'] ?? 0));
        } finally {
            $client->cancelShipment($shipmentId, $run . '-cancel', 'Test d\'intégration');
        }
    }

    public function testValidationErrorsReachTheMerchantBeforeAnyCall(): void
    {
        $this->expectException(InvalidRequestException::class);
        self::client()->createShipment(['pickup_point_id' => 1, 'customer' => ['firstname' => 'X'], 'package' => ['weight' => 1]], 'it-invalid-' . bin2hex(random_bytes(4)));
    }

    public function testUnknownPickupPointIsMappedToNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        self::client()->rates(['pickup_point_id' => 999999999, 'destination' => ['city' => 'Parakou', 'country_code' => 'BJ'], 'package' => ['weight' => 1.2]]);
    }

    public function testWrongKeyIsMappedToAuthentication(): void
    {
        $this->expectException(AuthenticationException::class);
        self::client('tassi_sec_invalid_key_for_tests')->getPackage(1);
    }
}
