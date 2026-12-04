<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Admin;

use Tassi\Exception\TassiException;
use Tassi\WooCommerce\Order\OrderMeta;
use Tassi\WooCommerce\Order\Tracking;
use Tassi\WooCommerce\Plugin;

/**
 * "Tassi shipment" box on the order page (status, tracking, label),
 * and tracking number shown to the customer in the order details.
 */
final class OrderMetaBox
{
    public const LABEL_ACTION = 'tassi_wc_label';

    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('admin_post_' . self::LABEL_ACTION, [$this, 'downloadLabel']);
        add_action('admin_notices', [$this, 'labelNotice']);
        add_action('woocommerce_order_details_after_order_table', [$this, 'customerTracking']);
    }

    public function addMetaBox(): void
    {
        add_meta_box('tassi-shipment', __('Tassi shipment', 'tassi-woocommerce'), [$this, 'render'], wc_get_page_screen_id('shop-order'), 'side', 'high');
    }

    /** @param \WP_Post|\WC_Order $object */
    public function render($object): void
    {
        $order = $object instanceof \WC_Order ? $object : wc_get_order($object->ID);
        if (!$order instanceof \WC_Order) {
            return;
        }
        $shipmentId = (int) $order->get_meta(OrderMeta::SHIPMENT_ID);
        $tracking = (string) $order->get_meta(OrderMeta::TRACKING_NUMBER);
        $status = (string) $order->get_meta(OrderMeta::STATUS);

        if ($shipmentId === 0) {
            echo '<p>' . esc_html($status === ''
                ? __('No Tassi shipment for this order.', 'tassi-woocommerce')
                : __('Shipment not created yet: see the order notes.', 'tassi-woocommerce')) . '</p>';

            return;
        }

        echo '<p><strong>' . esc_html__('Tracking number', 'tassi-woocommerce') . '</strong><br><code>' . esc_html($tracking) . '</code></p>';

        if ($status !== OrderMeta::STATUS_CONFIRMED) {
            echo '<p>' . esc_html__('Shipment created but not confirmed: see the order notes.', 'tassi-woocommerce') . '</p>';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, nothing is written.
        $refresh = isset($_GET['tassi_refresh']);
        try {
            $info = Tracking::fetch(Plugin::instance()->client(), $shipmentId, $tracking, $refresh);
        } catch (TassiException $e) {
            Plugin::instance()->log('warning', sprintf('Tracking of order %d: %s', $order->get_id(), $e->getMessage()));
            echo '<p>' . esc_html__('Tracking unavailable for now (Tassi is not answering).', 'tassi-woocommerce') . '</p>';

            return;
        }

        echo '<p><strong>' . esc_html__('Status', 'tassi-woocommerce') . '</strong><br>' . esc_html($info['status_label']) . '</p>';
        if ($info['estimated_delivery'] !== null) {
            echo '<p><strong>' . esc_html__('Estimated delivery', 'tassi-woocommerce') . '</strong><br>' . esc_html(self::formatDate($info['estimated_delivery'])) . '</p>';
        }
        if ($info['customs_total'] !== null && (float) $info['customs_total'] > 0) {
            echo '<p><strong>' . esc_html__('Estimated duties and taxes', 'tassi-woocommerce') . '</strong><br>'
                . wp_kses_post(wc_price((float) $info['customs_total'])) . '</p>';
        }

        if ($info['events'] !== []) {
            echo '<p><strong>' . esc_html__('Tracking', 'tassi-woocommerce') . '</strong></p><ul style="margin-top:0">';
            foreach (array_slice($info['events'], 0, 8) as $event) {
                echo '<li><span style="color:#646970">' . esc_html(self::formatDate($event['time'])) . '</span><br>'
                    . esc_html($event['description'])
                    . ($event['location'] !== '' ? ' — ' . esc_html($event['location']) : '') . '</li>';
            }
            echo '</ul>';
        }

        $labelUrl = wp_nonce_url(admin_url('admin-post.php?action=' . self::LABEL_ACTION . '&order_id=' . $order->get_id()), self::LABEL_ACTION . '_' . $order->get_id());
        echo '<p><a class="button button-primary" href="' . esc_url($labelUrl) . '" target="_blank" rel="noopener">'
            . esc_html__('Download the label', 'tassi-woocommerce') . '</a> ';
        echo '<a class="button" href="' . esc_url(add_query_arg('tassi_refresh', '1')) . '">' . esc_html__('Refresh', 'tassi-woocommerce') . '</a></p>';
    }

    /** Reads the label link when clicked (it expires), then redirects to the PDF. */
    public function downloadLabel(): void
    {
        $orderId = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        check_admin_referer(self::LABEL_ACTION . '_' . $orderId);
        if (!current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('Access denied.', 'tassi-woocommerce'), '', ['response' => 403]);
        }
        $order = wc_get_order($orderId);
        $shipmentId = $order instanceof \WC_Order ? (int) $order->get_meta(OrderMeta::SHIPMENT_ID) : 0;
        $back = $order instanceof \WC_Order ? $order->get_edit_order_url() : admin_url();

        $url = null;
        if ($shipmentId > 0) {
            try {
                $url = Tracking::labelUrl(Plugin::instance()->client()->labels->latest($shipmentId));
            } catch (TassiException $e) {
                Plugin::instance()->log('warning', sprintf('Label of order %d: %s', $orderId, $e->getMessage()));
            }
        }

        if ($url === null) {
            wp_safe_redirect(add_query_arg('tassi_label', 'none', $back));
            exit;
        }
        // External host (Tassi storage): wp_safe_redirect would refuse it. The URL comes from the API and starts with https://.
        wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }

    public function labelNotice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        if (($_GET['tassi_label'] ?? '') === 'none') {
            echo '<div class="notice notice-warning is-dismissible"><p>'
                . esc_html__('Tassi: no label yet for this shipment. It is available once a carrier has accepted the transport.', 'tassi-woocommerce')
                . '</p></div>';
        }
    }

    /** Tracking number shown to the customer, in "My account › Orders" and on the confirmation page. */
    public function customerTracking(\WC_Order $order): void
    {
        $tracking = (string) $order->get_meta(OrderMeta::TRACKING_NUMBER);
        if ($tracking === '' || $order->get_meta(OrderMeta::STATUS) !== OrderMeta::STATUS_CONFIRMED) {
            return;
        }
        echo '<section class="woocommerce-tassi-tracking"><h2>' . esc_html__('Delivery tracking', 'tassi-woocommerce') . '</h2><p>'
            . esc_html__('Tassi tracking number:', 'tassi-woocommerce') . ' <strong>' . esc_html($tracking) . '</strong></p></section>';
    }

    private static function formatDate(string $iso): string
    {
        $timestamp = strtotime($iso);

        return $timestamp === false ? $iso : wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp);
    }
}
