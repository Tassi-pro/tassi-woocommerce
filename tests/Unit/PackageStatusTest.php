<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\PackageStatus;
use Tassi\WooCommerce\Order\PackageStatusUpdater;
use Tassi\WooCommerce\Order\Tracking;

final class PackageStatusTest extends TestCase
{
    public function testOlderEventsAreIgnored(): void
    {
        $this->assertTrue(PackageStatusUpdater::isNewer('2026-11-20T12:00:00Z', '2026-11-20T11:00:00Z'));
        $this->assertTrue(PackageStatusUpdater::isNewer('2026-11-20T12:00:00Z', '2026-11-20T12:00:00Z'));
        $this->assertFalse(PackageStatusUpdater::isNewer('2026-11-20T10:00:00Z', '2026-11-20T11:00:00Z'));
        // Different time zones: the instants are compared, not the text.
        $this->assertFalse(PackageStatusUpdater::isNewer('2026-11-20T12:30:00+01:00', '2026-11-20T11:45:00Z'));
    }

    public function testUnknownDatesAreAccepted(): void
    {
        $this->assertTrue(PackageStatusUpdater::isNewer('', '2026-11-20T11:00:00Z'));
        $this->assertTrue(PackageStatusUpdater::isNewer('2026-11-20T11:00:00Z', ''));
    }

    public function testFinalStatusesStopTheSync(): void
    {
        $this->assertContains('delivered', PackageStatusUpdater::FINAL);
        $this->assertContains('route_rejected', PackageStatusUpdater::FINAL);
        $this->assertNotContains('in_transit', PackageStatusUpdater::FINAL);
    }

    public function testEveryTassiStatusHasALabel(): void
    {
        $statuses = array_filter((new \ReflectionClass(PackageStatus::class))->getConstants(), 'is_string');

        $this->assertSame([], array_values(array_diff($statuses, array_keys(Tracking::statusLabels()))), 'Statuses shown raw to the merchant.');
        $this->assertSame('Awaiting pickup', Tracking::statusLabel('awaiting_pickup'));
        $this->assertSame('Something new', Tracking::statusLabel('something_new'));
    }
}
