<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\WooCommerce\Order\OrderMeta;
use Tassi\WooCommerce\Order\ShipmentCreator;
use Tassi\WooCommerce\Settings;
use Tassi\WooCommerce\Tests\Support\Wp;

/**
 * Shipment creation as run by Action Scheduler, against answers queued in Wp::respond().
 */
final class ShipmentCreatorTest extends TestCase
{
    private const CREATED = ['shipment' => ['id' => 501, 'tracking_number' => 'TS501']];

    protected function setUp(): void
    {
        Wp::reset();
        Wp::$options[Settings::OPT_PICKUP_POINT_ID] = '112';
        Wp::$options[Settings::OPT_ORIGIN_COUNTRY] = 'BJ';
    }

    /** @param array<string,string> $itemMeta */
    private static function order(string $optionType = 'express', array $itemMeta = []): \WC_Order
    {
        $product = new \WC_Product(7, ['name' => 'T-shirt', 'weight' => '1.2']);
        $order = new \WC_Order(42, [
            'shipping_country' => 'BJ', 'shipping_address_1' => 'Rue 12', 'shipping_city' => 'Cotonou',
            'billing_phone' => '+2290197000001', 'billing_email' => 'client@example.com',
            'shipping_first_name' => 'Ada', 'shipping_last_name' => 'Doe', 'currency' => 'EUR', 'order_number' => '42',
        ], [new \WC_Order_Item_Product($product, 1, 10.0)], [new \WC_Order_Item_Shipping('tassi', array_merge([
            '_tassi_option_type' => $optionType, '_tassi_quoted_price' => '12.63', '_tassi_international' => 'no', 'total' => '12.63',
        ], $itemMeta))]);
        Wp::$orders[42] = $order;

        return $order;
    }

    /** @param list<array<string,mixed>> $options */
    private static function created(array $options): array
    {
        return self::CREATED + ['delivery_options' => $options];
    }

    public function testShipmentIsCreatedThenConfirmed(): void
    {
        $order = self::order();
        Wp::respond(200, self::created([['option_type' => 'express', 'route' => ['id' => 661]]]));
        Wp::respond(200, ['message' => 'ok']);

        (new ShipmentCreator())->run(42);

        $this->assertSame(['POST /shipments', 'POST /shipments/confirm'], Wp::calls());
        $this->assertSame(661, Wp::$requests[1]['body']['route_id']);
        $this->assertSame(OrderMeta::STATUS_CONFIRMED, $order->get_meta(OrderMeta::STATUS));
        $this->assertSame('TS501', $order->get_meta(OrderMeta::TRACKING_NUMBER));
    }

    public function testPaidOptionNoLongerOfferedFallsBackToTheCheapestOne(): void
    {
        $order = self::order('economy');
        Wp::respond(200, self::created([
            ['option_type' => 'express', 'cost' => '20.00', 'route' => ['id' => 661]],
            ['option_type' => 'standard', 'cost' => '14.50', 'route' => ['id' => 662]],
        ]));
        Wp::respond(200, ['message' => 'ok', 'breakdown' => ['total_charged' => '15.95']]);

        (new ShipmentCreator())->run(42);

        $this->assertSame(['POST /shipments', 'POST /shipments/confirm'], Wp::calls());
        $this->assertSame(662, Wp::$requests[1]['body']['route_id']);
        $this->assertSame('standard', $order->get_meta(OrderMeta::OPTION_TYPE));
        $this->assertSame(OrderMeta::STATUS_CONFIRMED, $order->get_meta(OrderMeta::STATUS));
        $notes = implode("\n", $order->notes);
        $this->assertStringContainsString('"Economy" option paid by the customer is no longer offered', $notes);
        $this->assertStringContainsString('"Standard", with a carrier cost of €14.50 before the Tassi commission (the customer paid €12.63)', $notes);
        $this->assertStringContainsString('(Standard option, €15.95 charged to your Tassi wallet)', $notes);
    }

    public function testShipmentWithNoOptionLeftIsCancelled(): void
    {
        $order = self::order();
        Wp::respond(200, self::created([]));
        Wp::respond(200, ['message' => 'cancelled']);

        (new ShipmentCreator())->run(42);

        $this->assertSame(['POST /shipments', 'POST /shipments/501/cancel'], Wp::calls());
        $this->assertSame(OrderMeta::STATUS_NEEDS_ACTION, $order->get_meta(OrderMeta::STATUS));
        $this->assertSame('', $order->get_meta(OrderMeta::SHIPMENT_ID), 'The cancelled shipment is forgotten.');
        $this->assertStringContainsString('Tassi dashboard', end($order->notes));
        $this->assertStringNotContainsString('another option', end($order->notes));
    }

    public function testFallbackRateShowsTheRealPriceThenConfirmsWithIt(): void
    {
        $order = self::order('standard', ['_tassi_fallback' => 'yes', '_tassi_quoted_price' => '', 'total' => '9.00']);
        Wp::respond(200, self::created([['option_type' => 'standard', 'cost' => '14.50', 'route' => ['id' => 662]]]));
        $creator = new ShipmentCreator();

        $creator->run(42);

        $this->assertSame(['POST /shipments'], Wp::calls());
        $this->assertSame(OrderMeta::STATUS_NEEDS_ACTION, $order->get_meta(OrderMeta::STATUS));
        $this->assertStringContainsString('"Standard" option is €14.50 before the Tassi commission, and the customer paid €9.00', end($order->notes));

        $creator->onManualAction($order);
        Wp::respond(200, ['message' => 'ok', 'breakdown' => ['total_charged' => '15.95']]);
        $creator->run(42);

        $this->assertSame(['POST /shipments', 'POST /shipments/confirm'], Wp::calls());
        $this->assertStringContainsString('(Standard option, €15.95 charged to your Tassi wallet)', end($order->notes));
    }

    public function testManualRetryCancelsTheOrphanLeftByAFailedCancellation(): void
    {
        $order = self::order();
        // Attempt 1: no option is offered and Tassi refuses the cancellation for now.
        Wp::respond(200, self::created([]));
        Wp::respond(422, ['message' => 'Shipment is being processed']);
        Wp::respond(200, ['package' => ['id' => 501, 'status' => 'created']]);
        $creator = new ShipmentCreator();
        $creator->run(42);
        $this->assertSame('501', $order->get_meta(OrderMeta::SHIPMENT_ID), 'Kept so the next attempt cancels it.');

        // Attempt 2, started by the merchant: cancel 501 first, then create and confirm a new one.
        $creator->onManualAction($order);
        Wp::respond(200, ['message' => 'cancelled']);
        Wp::respond(200, ['shipment' => ['id' => 502, 'tracking_number' => 'TS502'], 'delivery_options' => [['option_type' => 'express', 'route' => ['id' => 700]]]]);
        Wp::respond(200, ['message' => 'ok']);
        $creator->run(42);

        $this->assertSame([
            'POST /shipments', 'POST /shipments/501/cancel', 'GET /packages/501',
            'POST /shipments/501/cancel', 'POST /shipments', 'POST /shipments/confirm',
        ], Wp::calls());
        $this->assertStringEndsWith('-create-2', Wp::$requests[4]['headers']['Idempotency-Key']);
        $this->assertSame('502', $order->get_meta(OrderMeta::SHIPMENT_ID));
        $this->assertSame(OrderMeta::STATUS_CONFIRMED, $order->get_meta(OrderMeta::STATUS));
    }

    public function testIdempotencyConflictIsRetriedLaterNotMarkedAsError(): void
    {
        $order = self::order();
        // 409 on a keyed request: tassi-php waits and retries twice, then gives up.
        for ($i = 0; $i < 3; $i++) {
            Wp::respond(409, ['message' => 'A request with this Idempotency-Key is in progress']);
        }

        (new ShipmentCreator())->run(42);

        $this->assertNotSame(OrderMeta::STATUS_ERROR, $order->get_meta(OrderMeta::STATUS));
        $this->assertSame('1', $order->get_meta(OrderMeta::RETRIES));
        $this->assertSame(ShipmentCreator::HOOK, Wp::$actions[0]['hook'] ?? null, 'A retry is scheduled.');
    }

    public function testBusinessRuleErrorIsReportedToTheMerchant(): void
    {
        $order = self::order();
        Wp::respond(200, self::created([['option_type' => 'express', 'route' => ['id' => 661]]]));
        Wp::respond(422, ['message' => 'Insufficient balance']);

        (new ShipmentCreator())->run(42);

        $this->assertSame(OrderMeta::STATUS_ERROR, $order->get_meta(OrderMeta::STATUS));
        $this->assertStringContainsString('Insufficient balance', end($order->notes));
        $this->assertSame([], Wp::$actions, 'Not retried automatically.');
    }
}
