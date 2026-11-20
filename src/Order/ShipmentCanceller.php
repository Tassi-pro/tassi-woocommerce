<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\WooCommerce\Api\Exception\ApiException;
use Tassi\WooCommerce\Api\Exception\TransportException;
use Tassi\WooCommerce\Plugin;

/**
 * Annulation : quand le marchand annule une commande, annule l'expédition chez Tassi
 * (POST /shipments/{id}/cancel), possible tant que le colis n'est pas parti en transit.
 */
final class ShipmentCanceller
{
    public const HOOK = 'tassi_wc_cancel_shipment';
    private const MAX_RETRIES = 3;

    public function register(): void
    {
        add_action('woocommerce_order_status_cancelled', [$this, 'onOrderCancelled'], 10, 1);
        add_action(self::HOOK, [$this, 'run'], 10, 1);
    }

    /** @param int|string $orderId */
    public function onOrderCancelled($orderId): void
    {
        $order = wc_get_order((int) $orderId);
        if (!$order instanceof \WC_Order || (int) $order->get_meta(OrderMeta::SHIPMENT_ID) === 0) {
            return; // Pas d'expédition chez Tassi : ShipmentCreator ne la créera pas pour une commande annulée.
        }
        if (!in_array($order->get_meta(OrderMeta::STATUS), [OrderMeta::STATUS_CREATED, OrderMeta::STATUS_CONFIRMED, OrderMeta::STATUS_NEEDS_ACTION], true)
            || in_array($order->get_meta(OrderMeta::PACKAGE_STATUS), PackageStatusUpdater::FINAL, true)) {
            return;
        }
        $args = ['order_id' => $order->get_id()];
        if (!as_has_scheduled_action(self::HOOK, $args, 'tassi')) {
            as_enqueue_async_action(self::HOOK, $args, 'tassi');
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
            $plugin->client()->cancelShipment(
                $shipmentId,
                ShipmentPayload::idempotencyKey(home_url(), $order->get_id(), 'cancel', $attempt),
                __('Commande annulée dans WooCommerce', 'tassi-woocommerce'),
            );
            $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_CANCELLED);
            $order->save();
            $order->add_order_note(sprintf(__('Tassi : expédition %d annulée.', 'tassi-woocommerce'), $shipmentId));
        } catch (TransportException $e) {
            $this->retryLater($order, $e->getMessage());
        } catch (ApiException $e) {
            if ($e->status >= 500) {
                $this->retryLater($order, $e->describe());

                return;
            }
            $order->add_order_note(sprintf(
                /* translators: %s: message de Tassi */
                __('Tassi : annulation refusée (%s). Si le colis est déjà en route, voyez avec Tassi depuis le dashboard.', 'tassi-woocommerce'),
                $e->describe(),
            ));
            $plugin->log('error', sprintf('Annulation de la commande %d : %s', $order->get_id(), $e->describe()));
        }
    }

    private function retryLater(\WC_Order $order, string $reason): void
    {
        $key = '_tassi_cancel_retries';
        $retries = (int) $order->get_meta($key) + 1;
        $order->update_meta_data($key, (string) $retries);
        $order->save();
        if ($retries > self::MAX_RETRIES) {
            $order->add_order_note(sprintf(__('Tassi : annulation impossible pour le moment (%s). Annulez l\'expédition depuis le dashboard Tassi.', 'tassi-woocommerce'), $reason));

            return;
        }
        as_schedule_single_action(time() + 5 * MINUTE_IN_SECONDS * $retries, self::HOOK, ['order_id' => $order->get_id()], 'tassi');
    }
}
