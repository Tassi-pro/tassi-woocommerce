<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\Exception\ApiException;
use Tassi\Exception\IdempotencyException;
use Tassi\Exception\InvalidRequestException;
use Tassi\Exception\NetworkException;
use Tassi\Exception\UnprocessableEntityException;
use Tassi\WooCommerce\Order\ShipmentPayload;
use Tassi\WooCommerce\Order\Tracking;
use Tassi\WooCommerce\Product\ProductData;
use Tassi\WooCommerce\Support\ApiErrors;

final class ShipmentTest extends TestCase
{
    public function testRouteOfTheOptionPaidByTheCustomer(): void
    {
        $response = ['delivery_options' => [
            ['id' => 661, 'option_type' => 'express', 'cost' => '12.38', 'route' => ['id' => 661]],
            ['id' => 662, 'option_type' => 'economy', 'cost' => '11.13', 'route' => ['id' => '662']],
        ]];

        $this->assertSame(661, ShipmentPayload::routeId($response, 'express'));
        $this->assertSame(662, ShipmentPayload::routeId($response, 'economy'));
        $this->assertNull(ShipmentPayload::routeId($response, 'standard'));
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

    public function testApiErrorsAreDescribedForTheMerchant(): void
    {
        $e = ApiException::fromResponse(400, (string) json_encode(['message' => 'Customer invalid', 'errors' => ['phone_number' => ["can't be blank"]]]));
        $this->assertInstanceOf(InvalidRequestException::class, $e);
        $this->assertSame("Customer invalid (phone_number: can't be blank)", ApiErrors::describe($e));
        $this->assertSame('a; b', ApiErrors::describe(ApiException::fromResponse(400, '{"message":["a","b"]}')));
    }

    public function testOnlyTemporaryErrorsAreRetried(): void
    {
        $this->assertTrue(ApiErrors::isTemporary(new NetworkException('timeout')));
        $this->assertTrue(ApiErrors::isTemporary(ApiException::fromResponse(503, '')));
        $this->assertTrue(ApiErrors::isTemporary(ApiException::fromResponse(429, '')));
        $conflict = ApiException::fromResponse(409, '', true);
        $this->assertInstanceOf(IdempotencyException::class, $conflict);
        $this->assertTrue(ApiErrors::isTemporary($conflict));

        $this->assertFalse(ApiErrors::isTemporary(ApiException::fromResponse(409, '', false)));
        $this->assertFalse(ApiErrors::isTemporary(ApiException::fromResponse(422, '')));
        $this->assertInstanceOf(UnprocessableEntityException::class, ApiException::fromResponse(422, ''));
    }

    public function testTrackingEventsAndLabel(): void
    {
        $search = ['data' => [['id' => 347, 'tracking_events' => [
            ['description' => 'Package created', 'location' => 'System', 'event_time' => '2026-11-20T10:00:06Z'],
            ['description' => 'Picked up', 'location' => 'Cotonou', 'event_time' => '2026-11-21T08:00:00Z'],
        ]]]];
        $events = Tracking::parseEvents($search, 347);

        $this->assertCount(2, $events);
        $this->assertSame('Picked up', $events[0]['description']);
        $this->assertSame([], Tracking::parseEvents($search, 1));

        $this->assertNull(Tracking::labelUrl(null));
        $this->assertSame('https://x/new.pdf', Tracking::labelUrl(['status' => 'generated', 'download_url' => 'https://x/new.pdf']));
        $this->assertNull(Tracking::labelUrl(['status' => 'generated', 'download_url' => 'http://x/1.pdf']));
    }
}
