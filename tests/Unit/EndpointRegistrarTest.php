<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Tests\Support\Wp;
use Tassi\WooCommerce\Webhook\EndpointRegistrar;

final class EndpointRegistrarTest extends TestCase
{
    private const URL = 'https://shop.test/wp-json/tassi-wc/v1/webhook';

    protected function setUp(): void
    {
        Wp::reset();
    }

    private static function register(?int $storedId, bool $hasSecret): array
    {
        return (new EndpointRegistrar(Plugin::instance()->client()))->register(self::URL, $storedId, $hasSecret, 'WooCommerce https://shop.test');
    }

    public function testClickingAgainReusesTheStoredEndpoint(): void
    {
        Wp::respond(200, ['webhook_endpoint' => ['id' => 7, 'url' => self::URL, 'status' => 'enabled', 'enabled_events' => ['*']]]);

        $result = self::register(7, true);

        $this->assertSame(['GET /webhook_endpoints/7'], Wp::calls(), 'No second endpoint is created.');
        $this->assertSame(['id' => 7, 'secret' => null, 'created' => false], $result);
    }

    public function testEndpointAlreadyDeclaredForThisUrlIsReusedWithANewSecret(): void
    {
        Wp::respond(200, ['webhook_endpoints' => [
            ['id' => 3, 'url' => 'https://other.test/hook'],
            ['id' => 9, 'url' => self::URL, 'status' => 'enabled', 'enabled_events' => ['*']],
        ]]);
        Wp::respond(200, ['webhook_endpoint' => ['id' => 9, 'secret' => 'whsec_rolled']]);

        $result = self::register(null, false);

        $this->assertSame(['GET /webhook_endpoints', 'POST /webhook_endpoints/9/roll_secret'], Wp::calls());
        $this->assertSame(['id' => 9, 'secret' => 'whsec_rolled', 'created' => false], $result);
    }

    public function testEndpointDeletedAtTassiIsCreatedAgain(): void
    {
        Wp::respond(404, ['message' => 'Not found']);
        Wp::respond(200, ['webhook_endpoints' => []]);
        Wp::respond(201, ['webhook_endpoint' => ['id' => 12, 'secret' => 'whsec_new']]);

        $result = self::register(7, true);

        $this->assertSame(['GET /webhook_endpoints/7', 'GET /webhook_endpoints', 'POST /webhook_endpoints'], Wp::calls());
        $this->assertSame(['id' => 12, 'secret' => 'whsec_new', 'created' => true], $result);
    }

    public function testDisabledEndpointOfAMovedShopIsUpdated(): void
    {
        Wp::respond(200, ['webhook_endpoint' => ['id' => 7, 'url' => 'https://old.test/hook', 'status' => 'disabled', 'enabled_events' => ['*']]]);
        Wp::respond(200, ['webhook_endpoint' => ['id' => 7]]);

        self::register(7, true);

        $this->assertSame(['GET /webhook_endpoints/7', 'PATCH /webhook_endpoints/7'], Wp::calls());
        $this->assertSame(['url' => self::URL, 'status' => 'enabled'], Wp::$requests[1]['body']);
    }
}
