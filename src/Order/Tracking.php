<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\PackageStatus;
use Tassi\TassiClient;
use Tassi\WooCommerce\Plugin;

/**
 * Tracking of a shipment: status (GET /packages/{id}), events (GET /shipments/search),
 * label (GET /packages/{id}/shipping_labels).
 *
 * The status comes from the carriers: it is read, never written.
 */
final class Tracking
{
    public const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

    public static function cacheKey(int $shipmentId): string
    {
        return Plugin::instance()->settings()->cacheKey('tracking_' . $shipmentId);
    }

    /**
     * Status, delivery estimate and events, with a short cache so the admin stays fast.
     *
     * @return array{status:string,status_label:string,estimated_delivery:?string,customs_total:?string,events:list<array{time:string,description:string,location:string}>}
     */
    public static function fetch(TassiClient $client, int $shipmentId, string $trackingNumber, bool $refresh = false): array
    {
        $cacheKey = self::cacheKey($shipmentId);
        if (!$refresh) {
            $cached = get_transient($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $package = $client->shipments->get($shipmentId)['package'] ?? [];
        $package = is_array($package) ? $package : [];
        $search = $trackingNumber !== '' ? $client->shipments->search($trackingNumber) : [];

        $status = is_string($package['status'] ?? null) ? $package['status'] : '';
        $customs = $package['customs_estimate']['total'] ?? null;

        $info = [
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'estimated_delivery' => is_string($package['estimated_delivery'] ?? null) ? $package['estimated_delivery'] : null,
            'customs_total' => is_scalar($customs) ? (string) $customs : null,
            'events' => self::parseEvents($search, $shipmentId),
        ];
        set_transient($cacheKey, $info, self::CACHE_TTL);

        return $info;
    }

    /**
     * Tracking events of shipment $shipmentId, most recent first.
     *
     * @param array<mixed> $searchResponse
     * @return list<array{time:string,description:string,location:string}>
     */
    public static function parseEvents(array $searchResponse, int $shipmentId): array
    {
        foreach ((array) ($searchResponse['data'] ?? []) as $shipment) {
            if (!is_array($shipment) || (int) ($shipment['id'] ?? 0) !== $shipmentId) {
                continue;
            }
            $events = [];
            foreach ((array) ($shipment['tracking_events'] ?? []) as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $events[] = [
                    'time' => (string) ($event['event_time'] ?? ''),
                    'description' => (string) ($event['description'] ?? $event['event_type'] ?? ''),
                    'location' => (string) ($event['location'] ?? ''),
                ];
            }
            usort($events, static fn (array $a, array $b): int => strcmp($b['time'], $a['time']));

            return $events;
        }

        return [];
    }

    /**
     * Download link of a label returned by tassi-php (Labels::latest()), or null.
     * The link expires (about 2 hours): it is read again on every click, never stored.
     *
     * @param array<string,mixed>|null $label
     */
    public static function labelUrl(?array $label): ?string
    {
        $url = $label['download_url'] ?? null;

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    public static function statusLabel(string $status): string
    {
        // Unknown status (the API may add some): shown as is, readably.
        return self::statusLabels()[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    /** @return array<string,string> Label of every status in Tassi\PackageStatus. */
    public static function statusLabels(): array
    {
        return [
            PackageStatus::CREATED => __('Created', 'tassi-woocommerce'),
            PackageStatus::PENDING_CARRIER_CONFIRMATION => __('Waiting for a carrier', 'tassi-woocommerce'),
            PackageStatus::CONFIRMED => __('Confirmed by the carrier', 'tassi-woocommerce'),
            PackageStatus::LABEL_PRINTED => __('Label printed', 'tassi-woocommerce'),
            PackageStatus::AWAITING_PICKUP => __('Awaiting pickup', 'tassi-woocommerce'),
            PackageStatus::PICKED_UP => __('Picked up', 'tassi-woocommerce'),
            PackageStatus::IN_TRANSIT => __('In transit', 'tassi-woocommerce'),
            PackageStatus::OUT_FOR_DELIVERY => __('Out for delivery', 'tassi-woocommerce'),
            PackageStatus::DELIVERY_ATTEMPTED => __('Delivery attempted', 'tassi-woocommerce'),
            PackageStatus::DELIVERED => __('Delivered', 'tassi-woocommerce'),
            PackageStatus::CONFIRM_DELIVERED => __('Delivery confirmed', 'tassi-woocommerce'),
            PackageStatus::EXCEPTION => __('Delivery problem', 'tassi-woocommerce'),
            PackageStatus::CANCELLED => __('Cancelled', 'tassi-woocommerce'),
            PackageStatus::ROUTE_REJECTED => __('Rejected by the carriers', 'tassi-woocommerce'),
            PackageStatus::RETURNED => __('Returned', 'tassi-woocommerce'),
        ];
    }
}
