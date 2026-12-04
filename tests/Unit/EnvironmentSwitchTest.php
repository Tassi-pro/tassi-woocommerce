<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\WooCommerce\Admin\SettingsPage;
use Tassi\WooCommerce\Settings;
use Tassi\WooCommerce\Tests\Support\Wp;

final class EnvironmentSwitchTest extends TestCase
{
    protected function setUp(): void
    {
        Wp::reset();
        Wp::$options = [
            Settings::OPT_ENVIRONMENT => 'sandbox',
            Settings::OPT_PICKUP_POINT_ID => '112',
            Settings::OPT_WEBHOOK_SECRET => 'tassi1:encrypted',
            Settings::OPT_WEBHOOK_ENDPOINT_ID => '7',
            Settings::OPT_ORIGIN_COUNTRY => 'BJ',
        ];
    }

    /** Same order as WooCommerce: every field is sanitized, then every option is saved. */
    public function testSwitchingToProductionClearsTheSandboxSettings(): void
    {
        $settings = new Settings();
        $page = new SettingsPage($settings);

        $environment = $page->sanitizeEnvironment('sandbox', [], 'production');
        $pickup = $page->sanitizePickupPointId('112', [], '112'); // still posted by the sandbox list
        $this->assertSame('production', $environment);
        $this->assertNull($pickup, 'The sandbox pickup point is not saved again.');

        $old = Wp::$options[Settings::OPT_ENVIRONMENT];
        Wp::$options[Settings::OPT_ENVIRONMENT] = $environment;
        $page->onEnvironmentChanged($old, $environment);

        $this->assertNull($settings->pickupPointId());
        $this->assertNull($settings->webhookEndpointId());
        $this->assertNull($settings->webhookSecret());
        $this->assertSame('BJ', $settings->originCountry(), 'The warehouse country does not change.');
    }

    public function testSavingWithoutSwitchingKeepsEverything(): void
    {
        $page = new SettingsPage(new Settings());

        $page->sanitizeEnvironment('sandbox', [], 'sandbox');
        $this->assertSame('115', $page->sanitizePickupPointId('115', [], '115'));
        $page->onEnvironmentChanged('sandbox', 'sandbox');

        $this->assertSame('7', Wp::$options[Settings::OPT_WEBHOOK_ENDPOINT_ID]);
    }

    public function testCachesAreKeptApartPerEnvironment(): void
    {
        $settings = new Settings();
        $sandbox = $settings->cacheKey('pickup_points');
        Wp::$options[Settings::OPT_ENVIRONMENT] = 'production';

        $this->assertNotSame($sandbox, $settings->cacheKey('pickup_points'));
    }
}
