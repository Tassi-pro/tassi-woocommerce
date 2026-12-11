<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\Webhook;
use Tassi\WooCommerce\Settings;
use Tassi\WooCommerce\Support\Crypto;
use Tassi\WooCommerce\Tests\Support\Wp;
use Tassi\WooCommerce\Webhook\WebhookController;

final class WebhookReceiveTest extends TestCase
{
    private const SECRET = 'whsec_unit_tests';

    protected function setUp(): void
    {
        Wp::reset();
        Wp::$options[Settings::OPT_WEBHOOK_SECRET] = Crypto::encrypt(self::SECRET);
    }

    private static function delivery(): \WP_REST_Request
    {
        $body = (string) json_encode([
            'id' => 'evt_1',
            'type' => 'package.in_transit',
            'created_at' => '2026-11-20T12:00:00Z',
            'data' => ['object' => ['id' => 501, 'status' => 'in_transit', 'order_reference' => '42']],
        ]);

        return new \WP_REST_Request($body, ['tassi_signature' => Webhook::signatureHeader($body, time(), self::SECRET)]);
    }

    public function testEventIsOnlyMarkedAsSeenOnceQueued(): void
    {
        $controller = new WebhookController();

        Wp::$enqueueFails = true;
        $this->assertSame(500, $controller->receive(self::delivery())->get_status(), 'Tassi will send it again.');
        $this->assertSame([], Wp::$transients, 'Not marked as seen.');

        Wp::$enqueueFails = false;
        $this->assertSame(200, $controller->receive(self::delivery())->get_status());
        $this->assertCount(1, Wp::$actions);

        $duplicate = $controller->receive(self::delivery());
        $this->assertSame(200, $duplicate->get_status());
        $this->assertTrue($duplicate->data['duplicate'] ?? false);
        $this->assertCount(1, Wp::$actions, 'Not queued twice.');
    }

    public function testWrongSignatureIsRefused(): void
    {
        $request = new \WP_REST_Request('{"id":"evt_2","type":"package.delivered"}', ['tassi_signature' => 't=1,v1=00']);

        $this->assertSame(400, (new WebhookController())->receive($request)->get_status());
        $this->assertSame([], Wp::$actions);
    }

    public function testPackageIdIsTheOnlyLookup(): void
    {
        $controller = new WebhookController();
        $data = ['event_id' => 'evt_1', 'type' => 'package.in_transit', 'package_id' => 0, 'status' => 'in_transit', 'updated_at' => '', 'event' => null];

        $controller->process($data);
        $this->assertSame([], Wp::$orderQueries, 'No package id: no order is guessed.');

        $controller->process(['package_id' => 501] + $data);
        $this->assertSame(501, (int) Wp::$orderQueries[0]['meta_value']);
    }
}
