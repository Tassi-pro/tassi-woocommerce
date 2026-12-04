<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Webhook;

use Tassi\Exception\SignatureVerificationException;
use Tassi\Webhook;
use Tassi\WooCommerce\Order\OrderMeta;
use Tassi\WooCommerce\Order\PackageStatusUpdater;
use Tassi\WooCommerce\Plugin;

/**
 * Receives the Tassi webhooks.
 *
 * POST /wp-json/tassi-wc/v1/webhook
 * 1. Checks the signature on the raw body (400 otherwise).
 * 2. Ignores an event already received (same id: retry or resend).
 * 3. Answers 200 right away and processes in the background (Tassi only waits 10 s).
 *    The event only counts as received once it is queued: if queuing fails, the answer
 *    is 500 and Tassi sends it again.
 * 4. Ignores an event older than the known state (delivery order is not guaranteed).
 * The status comes from the carriers: the shop reads it, never writes it at Tassi.
 */
final class WebhookController
{
    public const NAMESPACE = 'tassi-wc/v1';
    public const ROUTE = '/webhook';
    public const PROCESS_HOOK = 'tassi_wc_process_webhook';
    /** Tassi retries for about 3 days: ids are kept a bit longer. */
    private const DEDUP_TTL = 4 * DAY_IN_SECONDS;

    public static function url(): string
    {
        return rest_url(self::NAMESPACE . self::ROUTE);
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_action(self::PROCESS_HOOK, [$this, 'process'], 10, 1);
    }

    public function registerRoute(): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
            'methods' => 'POST',
            'callback' => [$this, 'receive'],
            'permission_callback' => '__return_true', // The signature is the authentication.
        ]);
    }

    public function receive(\WP_REST_Request $request): \WP_REST_Response
    {
        $plugin = Plugin::instance();
        $body = $request->get_body();
        // WordPress normalizes headers: lower case, dashes replaced by "_".
        $header = $request->get_header('tassi_signature');
        $secret = $plugin->settings()->webhookSecret();

        if ($secret === null) {
            $plugin->log('warning', 'Webhook refused: no signing secret in the settings.');

            return new \WP_REST_Response(['error' => 'invalid_signature'], 400);
        }
        try {
            // tassi-php: signature on the raw body, ±5 minutes, then the event is decoded.
            $event = Webhook::constructEvent($body, $header, $secret);
        } catch (SignatureVerificationException $e) {
            $plugin->log('warning', 'Webhook refused: ' . $e->getMessage());

            return new \WP_REST_Response(['error' => 'invalid_signature'], 400);
        }

        $eventId = (string) $event['id'];
        $type = (string) ($event['type'] ?? '');
        $dedupKey = 'tassi_evt_' . md5($eventId);
        if (get_transient($dedupKey) !== false) {
            return new \WP_REST_Response(['received' => true, 'duplicate' => true], 200);
        }

        if (!str_starts_with($type, 'package.')) {
            // Test event (ping) or future type: acknowledged only.
            set_transient($dedupKey, 1, self::DEDUP_TTL);
            $plugin->log('info', sprintf('Webhook "%s" received (id %s).', $type, $eventId));

            return new \WP_REST_Response(['received' => true], 200);
        }

        $object = $event['data']['object'] ?? [];
        try {
            $actionId = as_enqueue_async_action(self::PROCESS_HOOK, [[
                'event_id' => $eventId,
                'type' => $type,
                'package_id' => (int) ($object['id'] ?? 0),
                'order_reference' => (string) ($object['order_reference'] ?? ''),
                'status' => (string) ($object['status'] ?? substr($type, strlen('package.'))),
                'updated_at' => (string) ($object['updated_at'] ?? $event['created_at'] ?? ''),
                'event' => is_array($object['last_tracking_event'] ?? null) ? $object['last_tracking_event'] : null,
            ]], 'tassi');
        } catch (\Throwable $e) {
            $plugin->log('error', sprintf('Webhook %s not queued: %s', $eventId, $e->getMessage()));
            $actionId = 0;
        }
        if (!$actionId) {
            // Not marked as seen: Tassi will deliver it again.
            return new \WP_REST_Response(['error' => 'not_queued'], 500);
        }
        set_transient($dedupKey, 1, self::DEDUP_TTL);

        return new \WP_REST_Response(['received' => true], 200);
    }

    /**
     * @param array{event_id:string,type:string,package_id:int,order_reference:string,status:string,updated_at:string,event:array<string,mixed>|null} $data
     */
    public function process(array $data): void
    {
        $order = self::findOrder($data['package_id'], $data['order_reference']);
        if (!$order instanceof \WC_Order) {
            Plugin::instance()->log('info', sprintf('Webhook %s: no order for package %d.', $data['event_id'], $data['package_id']));

            return;
        }
        $location = is_array($data['event']) && is_string($data['event']['location'] ?? null) ? $data['event']['location'] : '';
        PackageStatusUpdater::apply($order, $data['status'], $data['updated_at'], $location);
    }

    private static function findOrder(int $packageId, string $orderReference): ?\WC_Order
    {
        if ($packageId > 0) {
            $orders = wc_get_orders([
                'limit' => 1,
                'meta_key' => OrderMeta::SHIPMENT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                'meta_value' => (string) $packageId, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            ]);
            if (is_array($orders) && ($orders[0] ?? null) instanceof \WC_Order) {
                return $orders[0];
            }
        }
        // Fallback: the reference sent at creation is the order number.
        if (ctype_digit($orderReference)) {
            $order = wc_get_order((int) $orderReference);
            if ($order instanceof \WC_Order && (int) $order->get_meta(OrderMeta::SHIPMENT_ID) === $packageId) {
                return $order;
            }
        }

        return null;
    }
}
