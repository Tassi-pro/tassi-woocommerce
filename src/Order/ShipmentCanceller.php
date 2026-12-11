<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\Exception\TassiException;
use Tassi\PackageStatus;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Support\ApiErrors;

/**
 * When the merchant cancels an order, cancels its shipment at Tassi
 * (POST /shipments/{id}/cancel), possible as long as the package has not left.
 */
final class ShipmentCanceller
{
    public const HOOK = 'tassi_wc_cancel_shipment';
    private const MAX_RETRIES = 3;
    private const RETRIES_META = '_tassi_cancel_retries';

    public function register(): void
    {
        add_action('woocommerce_order_status_cancelled', [$this, 'onOrderCancelled']);
        add_action(self::HOOK, [$this, 'run']);
    }

    /** @param int|string $orderId */
    public function onOrderCancelled($orderId): void
    {
        $order = wc_get_order((int) $orderId);
        if (!$order instanceof \WC_Order || (int) $order->get_meta(OrderMeta::SHIPMENT_ID) === 0) {
            return; // No shipment at Tassi: ShipmentCreator will not create one for a cancelled order.
        }
        if (!in_array($order->get_meta(OrderMeta::STATUS), [OrderMeta::STATUS_CREATED, OrderMeta::STATUS_CONFIRMED, OrderMeta::STATUS_NEEDS_ACTION], true)
            || in_array($order->get_meta(OrderMeta::PACKAGE_STATUS), PackageStatus::FINAL, true)) {
            return;
        }
        $args = ['order_id' => $order->get_id()];
        if (!as_has_scheduled_action(self::HOOK, $args, Plugin::AS_GROUP)) {
            as_enqueue_async_action(self::HOOK, $args, Plugin::AS_GROUP);
        }
    }

    /** @param int|string $orderId */
    public function run($orderId): void
    {
        $order = wc_get_order((int) $orderId);
        if (!$order instanceof \WC_Order || $order->get_meta(OrderMeta::STATUS) === OrderMeta::STATUS_CANCELLED) {
            return;
        }
        $shipmentId = (int) $order->get_meta(OrderMeta::SHIPMENT_ID);
        $attempt = max(1, (int) $order->get_meta(OrderMeta::ATTEMPT));
        $plugin = Plugin::instance();

        try {
            $plugin->client()->shipments->cancel(
                $shipmentId,
                'Order cancelled in WooCommerce',
                ShipmentPayload::idempotencyKey(home_url(), $order->get_id(), 'cancel', $attempt),
            );
            $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_CANCELLED);
            $order->save();
            /* translators: %d: shipment number */
            $order->add_order_note(sprintf(__('Tassi: shipment %d cancelled.', 'tassi-woocommerce'), $shipmentId));
        } catch (TassiException $e) {
            if (ApiErrors::isTemporary($e)) {
                $this->retryLater($order, ApiErrors::describe($e));

                return;
            }
            $order->add_order_note(sprintf(
                /* translators: %s: message from Tassi */
                __('Tassi: cancellation refused (%s). If the package has already left, contact Tassi from the dashboard.', 'tassi-woocommerce'),
                ApiErrors::describe($e),
            ));
            $plugin->log('error', sprintf('Cancelling order %d: %s', $order->get_id(), ApiErrors::describe($e)));
        }
    }

    private function retryLater(\WC_Order $order, string $reason): void
    {
        $retries = (int) $order->get_meta(self::RETRIES_META) + 1;
        $order->update_meta_data(self::RETRIES_META, (string) $retries);
        $order->save();
        if ($retries > self::MAX_RETRIES) {
            /* translators: %s: error */
            $order->add_order_note(sprintf(__('Tassi: cancellation not possible for now (%s). Cancel the shipment from the Tassi dashboard.', 'tassi-woocommerce'), $reason));

            return;
        }
        // Same Idempotency-Key: a cancellation that went through is replayed, not repeated.
        as_schedule_single_action(time() + 5 * MINUTE_IN_SECONDS * $retries, self::HOOK, ['order_id' => $order->get_id()], Plugin::AS_GROUP);
    }
}
