<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\WooCommerce\Api\Exception\ApiException;
use Tassi\WooCommerce\Api\Exception\BusinessRuleException;
use Tassi\WooCommerce\Api\Exception\InvalidRequestException;
use Tassi\WooCommerce\Order\ShipmentPayload;
use Tassi\WooCommerce\Order\Tracking;
use Tassi\WooCommerce\Product\ProductData;

final class ShipmentTest extends TestCase
{
    public function testFindOptionMatchesTheTypePaidByTheCustomer(): void
    {
        $response = ['delivery_options' => [
            ['id' => 661, 'option_type' => 'express', 'cost' => '12.38', 'route' => ['id' => 661]],
            ['id' => 662, 'option_type' => 'economy', 'cost' => '11.13', 'route' => ['id' => '662']],
        ]];

        $this->assertSame(['id' => 661, 'route_id' => 661], ShipmentPayload::findOption($response, 'express'));
        $this->assertSame(662, ShipmentPayload::findOption($response, 'economy')['route_id'] ?? null);
        $this->assertNull(ShipmentPayload::findOption($response, 'standard'));
    }

    public function testIdempotencyKeyIsStablePerOrderOperationAndAttempt(): void
    {
        $key = ShipmentPayload::idempotencyKey('http://shop.test', 42, 'create', 1);

        $this->assertMatchesRegularExpression('/^wc-[0-9a-f]{10}-42-create-1$/', $key);
        $this->assertSame($key, ShipmentPayload::idempotencyKey('http://shop.test', 42, 'create', 1));
        $this->assertNotSame($key, ShipmentPayload::idempotencyKey('http://shop.test', 42, 'create', 2));
        $this->assertNotSame($key, ShipmentPayload::idempotencyKey('http://other.test', 42, 'create', 1));
        $this->assertLessThanOrEqual(255, strlen($key));
    }

    public function testHsCodeNormalization(): void
    {
        $this->assertSame('610910', ProductData::normalizeHsCode('6109.10'));
        $this->assertSame('61091000', ProductData::normalizeHsCode(' 6109 10 00 '));
        $this->assertSame('', ProductData::normalizeHsCode(''));
        $this->assertNull(ProductData::normalizeHsCode('1234'));
        $this->assertNull(ProductData::normalizeHsCode('61a910'));
    }

    public function testApiErrorsAreMappedAndDescribed(): void
    {
        $e = ApiException::fromResponse(400, ['message' => 'Customer invalid', 'errors' => ['phone_number' => ["can't be blank"]]]);
        $this->assertInstanceOf(InvalidRequestException::class, $e);
        $this->assertSame("Customer invalid (phone_number : can't be blank)", $e->describe());

        $this->assertInstanceOf(BusinessRuleException::class, ApiException::fromResponse(422, ['message' => 'No route available']));
        $this->assertSame(['a', 'b'], ApiException::fromResponse(400, ['message' => ['a', 'b']])->messages);
    }

    public function testTrackingEventsAndLabel(): void
    {
        $search = ['data' => [['id' => 347, 'tracking_events' => [
            ['description' => 'Colis créé dans le système', 'location' => 'Système', 'event_time' => '2026-11-20T10:00:06Z'],
            ['description' => 'Pris en charge', 'location' => 'Cotonou', 'event_time' => '2026-11-21T08:00:00Z'],
        ]]]];
        $events = Tracking::parseEvents($search, 347);

        $this->assertCount(2, $events);
        $this->assertSame('Pris en charge', $events[0]['description']);
        $this->assertSame([], Tracking::parseEvents($search, 1));

        // L'API renvoie la plus récente en premier ; seules les étiquettes prêtes comptent.
        $this->assertNull(Tracking::latestLabelUrl(['shipping_labels' => []]));
        $this->assertSame('https://x/new.pdf', Tracking::latestLabelUrl(['shipping_labels' => [
            ['status' => 'generated', 'download_url' => 'https://x/new.pdf'],
            ['status' => 'printed', 'download_url' => 'https://x/old.pdf'],
        ]]));
        $this->assertSame('https://x/ok.pdf', Tracking::latestLabelUrl(['shipping_labels' => [
            ['status' => 'pending', 'download_url' => 'https://x/pending.pdf'],
            ['status' => 'generated', 'download_url' => 'https://x/ok.pdf'],
        ]]));
        $this->assertNull(Tracking::latestLabelUrl(['shipping_labels' => [['status' => 'generated', 'download_url' => 'http://x/1.pdf']]]));
        $this->assertSame('Something new', Tracking::statusLabel('something_new'));
    }
}
