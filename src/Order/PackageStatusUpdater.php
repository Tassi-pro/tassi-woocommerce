<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\PackageStatus;

/**
 * Applies a package status to an order. Used by webhooks and by the hourly sync.
 * The status comes from the carriers: the shop reads it, never writes it at Tassi.
 */
final class PackageStatusUpdater
{
    /** Successful delivery: a "Processing" order becomes "Completed". */
    public const DELIVERED = [PackageStatus::DELIVERED, PackageStatus::CONFIRM_DELIVERED];
    /** Abnormal outcomes: the merchant may need to act. */
    public const PROBLEMS = [
        PackageStatus::ROUTE_REJECTED,
        PackageStatus::CANCELLED,
        PackageStatus::RETURNED,
        PackageStatus::EXCEPTION,
        PackageStatus::DELIVERY_ATTEMPTED,
    ];
    /** Nothing will change any more: the sync stops reading these packages. */
    public const FINAL = PackageStatus::FINAL;

    /**
     * @return bool true when the order was changed.
     */
    public static function apply(\WC_Order $order, string $status, string $updatedAt, string $location = ''): bool
    {
        if ($status === '') {
            return false;
        }
        $knownStatus = (string) $order->get_meta(OrderMeta::PACKAGE_STATUS);
        $knownUpdatedAt = (string) $order->get_meta(OrderMeta::PACKAGE_UPDATED_AT);

        if (!self::isNewer($updatedAt, $knownUpdatedAt) || ($status === $knownStatus && $updatedAt === $knownUpdatedAt)) {
            return false; // Older or already known (webhooks may arrive out of order).
        }

        $order->update_meta_data(OrderMeta::PACKAGE_STATUS, $status);
        if ($updatedAt !== '') {
            $order->update_meta_data(OrderMeta::PACKAGE_UPDATED_AT, $updatedAt);
        }
        delete_transient(Tracking::cacheKey((int) $order->get_meta(OrderMeta::SHIPMENT_ID)));

        if ($status === $knownStatus) {
            $order->save(); // Same status, newer date: nothing to tell the merchant.

            return true;
        }

        $note = sprintf(
            /* translators: 1: package status, 2: location */
            __('Tassi: package "%1$s"%2$s.', 'tassi-woocommerce'),
            Tracking::statusLabel($status),
            $location !== '' ? ' (' . $location . ')' : '',
        );

        if (in_array($status, self::DELIVERED, true) && $order->has_status('processing')) {
            $order->update_status('completed', $note . ' ' . __('Order completed.', 'tassi-woocommerce'));

            return true;
        }
        if (in_array($status, self::PROBLEMS, true)) {
            $note .= ' ' . __('The merchant may need to act.', 'tassi-woocommerce');
        }
        $order->save();
        $order->add_order_note($note);

        return true;
    }

    /** An empty received date is accepted; a date older than the known one is refused. ISO 8601 dates. */
    public static function isNewer(string $received, string $known): bool
    {
        if ($received === '' || $known === '') {
            return true;
        }
        $r = strtotime($received);
        $k = strtotime($known);

        return $r === false || $k === false ? strcmp($received, $known) >= 0 : $r >= $k;
    }
}
