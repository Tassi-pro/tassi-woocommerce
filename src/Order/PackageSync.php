<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\Exception\AuthenticationException;
use Tassi\Exception\TassiException;
use Tassi\WooCommerce\Plugin;

/**
 * Safety net: every hour, reads at Tassi the status of confirmed packages that have not
 * arrived yet, in case a webhook was lost.
 */
final class PackageSync
{
    public const HOOK = 'tassi_wc_sync_packages';
    private const BATCH = 50;
    private const MAX_AGE_DAYS = 60;

    public function register(): void
    {
        add_action('init', [$this, 'schedule']);
        add_action(self::HOOK, [$this, 'run']);
    }

    public function schedule(): void
    {
        if (function_exists('as_has_scheduled_action') && !as_has_scheduled_action(self::HOOK, null, 'tassi')) {
            as_schedule_recurring_action(time() + 5 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK, [], 'tassi');
        }
    }

    public function run(): void
    {
        $plugin = Plugin::instance();
        if (!$plugin->settings()->isConfigured()) {
            return;
        }

        $orders = wc_get_orders([
            'status' => ['processing', 'on-hold'],
            'limit' => self::BATCH,
            'orderby' => 'date',
            'order' => 'ASC',
            'date_created' => '>' . (time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS),
            // Packages in a final status are left out, otherwise they would fill the batch for ever.
            'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                ['key' => OrderMeta::STATUS, 'value' => OrderMeta::STATUS_CONFIRMED],
                [
                    'relation' => 'OR',
                    ['key' => OrderMeta::PACKAGE_STATUS, 'compare' => 'NOT EXISTS'],
                    ['key' => OrderMeta::PACKAGE_STATUS, 'value' => PackageStatusUpdater::FINAL, 'compare' => 'NOT IN'],
                ],
            ],
        ]);
        if (!is_array($orders)) {
            return;
        }

        try {
            $client = $plugin->client();
        } catch (TassiException $e) {
            $plugin->log('error', 'Sync stopped: ' . $e->getMessage());

            return;
        }
        $updated = 0;
        foreach ($orders as $order) {
            $shipmentId = (int) $order->get_meta(OrderMeta::SHIPMENT_ID);
            if ($shipmentId === 0) {
                continue;
            }
            try {
                $package = $client->shipments->get($shipmentId)['package'] ?? [];
            } catch (AuthenticationException) {
                $plugin->log('error', 'Sync stopped: API key refused.');

                return;
            } catch (TassiException $e) {
                $plugin->log('warning', sprintf('Sync of order %d: %s', $order->get_id(), $e->getMessage()));
                continue;
            }
            if (!is_array($package)) {
                continue;
            }
            $status = is_string($package['status'] ?? null) ? $package['status'] : '';
            $updatedAt = is_string($package['updated_at'] ?? null) ? $package['updated_at'] : '';
            if (PackageStatusUpdater::apply($order, $status, $updatedAt)) {
                $updated++;
            }
        }
        if ($updated > 0) {
            $plugin->log('info', sprintf('Sync: %d order(s) updated.', $updated));
        }
    }
}
