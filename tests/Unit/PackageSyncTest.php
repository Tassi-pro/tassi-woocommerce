<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\WooCommerce\Order\OrderMeta;
use Tassi\WooCommerce\Order\PackageSync;
use Tassi\WooCommerce\Settings;
use Tassi\WooCommerce\Support\Crypto;
use Tassi\WooCommerce\Tests\Support\Wp;

final class PackageSyncTest extends TestCase
{
    public function testPackagesInAFinalStatusNeverFillTheBatch(): void
    {
        Wp::reset();
        Wp::$options[Settings::OPT_PICKUP_POINT_ID] = '112';
        Wp::$options[Settings::OPT_API_KEY] = Crypto::encrypt('tassi_sec_test');

        (new PackageSync())->run();

        $query = Wp::$orderQueries[0]['meta_query'];
        $this->assertSame(OrderMeta::STATUS_CONFIRMED, $query[0]['value']);
        $final = $query[1][1];
        $this->assertSame(OrderMeta::PACKAGE_STATUS, $final['key']);
        $this->assertSame('NOT IN', $final['compare']);
        $this->assertContains('delivered', $final['value']);
        $this->assertSame('NOT EXISTS', $query[1][0]['compare'], 'A package never read yet is still synced.');
    }
}
