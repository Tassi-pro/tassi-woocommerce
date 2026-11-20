<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Webhook;

use Tassi\WooCommerce\Order\OrderMeta;
use Tassi\WooCommerce\Order\Tracking;
use Tassi\WooCommerce\Plugin;

/**
 * Étape 8 : réception des webhooks Tassi.
 *
 * POST /wp-json/tassi-wc/v1/webhook
 * 1. Vérifie la signature sur le corps brut (400 sinon).
 * 2. Ignore un événement déjà reçu (même id : relance ou renvoi).
 * 3. Répond 200 tout de suite et traite en arrière-plan (Tassi n'attend que 10 s).
 * 4. Ignore un événement plus ancien que l'état déjà connu (l'ordre n'est pas garanti).
 * Le statut vient des transporteurs : la boutique le lit, ne l'écrit jamais chez Tassi.
 */
final class WebhookController
{
    public const NAMESPACE = 'tassi-wc/v1';
    public const ROUTE = '/webhook';
    public const PROCESS_HOOK = 'tassi_wc_process_webhook';
    /** Tassi relance pendant environ 3 jours : on retient les id un peu plus longtemps. */
    private const DEDUP_TTL = 4 * DAY_IN_SECONDS;

    /** Statuts qui terminent la livraison avec succès. */
    private const DELIVERED = ['delivered', 'confirm_delivered'];
    /** Fins anormales : le marchand doit agir. */
    private const PROBLEMS = ['route_rejected', 'cancelled', 'returned', 'exception', 'delivery_attempted'];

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
            'permission_callback' => '__return_true', // La signature fait office d'authentification.
        ]);
    }

    public function receive(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_body();
        // WordPress normalise les en-têtes : minuscules, tirets remplacés par « _ ».
        $header = $request->get_header('tassi_signature');
        $secret = Plugin::instance()->settings()->webhookSecret();

        if ($secret === null || !WebhookSignature::verify($body, $header, [$secret])) {
            Plugin::instance()->log('warning', 'Webhook refusé : signature absente ou invalide.');

            return new \WP_REST_Response(['error' => 'invalid_signature'], 400);
        }

        $event = json_decode($body, true);
        if (!is_array($event) || !isset($event['id'])) {
            return new \WP_REST_Response(['error' => 'invalid_payload'], 400);
        }

        $eventId = (string) $event['id'];
        $type = (string) ($event['type'] ?? '');
        $dedupKey = 'tassi_evt_' . md5($eventId);
        if (get_transient($dedupKey) !== false) {
            return new \WP_REST_Response(['received' => true, 'duplicate' => true], 200);
        }
        set_transient($dedupKey, 1, self::DEDUP_TTL);

        if (!str_starts_with($type, 'package.')) {
            // Événement de test (ping) ou type futur : accusé de réception seulement.
            Plugin::instance()->log('info', sprintf('Webhook « %s » reçu (id %s).', $type, $eventId));

            return new \WP_REST_Response(['received' => true], 200);
        }

        $object = $event['data']['object'] ?? [];
        as_enqueue_async_action(self::PROCESS_HOOK, [[
            'event_id' => $eventId,
            'type' => $type,
            'package_id' => (int) ($object['id'] ?? 0),
            'order_reference' => (string) ($object['order_reference'] ?? ''),
            'status' => (string) ($object['status'] ?? substr($type, strlen('package.'))),
            'updated_at' => (string) ($object['updated_at'] ?? $event['created_at'] ?? ''),
            'event' => is_array($object['last_tracking_event'] ?? null) ? $object['last_tracking_event'] : null,
        ]], 'tassi');

        return new \WP_REST_Response(['received' => true], 200);
    }

    /**
     * @param array{event_id:string,type:string,package_id:int,order_reference:string,status:string,updated_at:string,event:array<string,mixed>|null} $data
     */
    public function process(array $data): void
    {
        $order = self::findOrder($data['package_id'], $data['order_reference']);
        if (!$order instanceof \WC_Order) {
            Plugin::instance()->log('info', sprintf('Webhook %s : aucune commande pour le colis %d.', $data['event_id'], $data['package_id']));

            return;
        }

        $knownUpdatedAt = (string) $order->get_meta(OrderMeta::PACKAGE_UPDATED_AT);
        if ($knownUpdatedAt !== '' && $data['updated_at'] !== '' && strcmp($data['updated_at'], $knownUpdatedAt) < 0) {
            return; // Événement arrivé en retard : l'état connu est plus récent.
        }

        $status = $data['status'];
        $order->update_meta_data(OrderMeta::PACKAGE_STATUS, $status);
        if ($data['updated_at'] !== '') {
            $order->update_meta_data(OrderMeta::PACKAGE_UPDATED_AT, $data['updated_at']);
        }
        delete_transient('tassi_tracking_' . (int) $order->get_meta(OrderMeta::SHIPMENT_ID));

        $where = is_array($data['event']) && !empty($data['event']['location']) ? ' (' . (string) $data['event']['location'] . ')' : '';
        $note = sprintf(__('Tassi : colis « %1$s »%2$s.', 'tassi-woocommerce'), Tracking::statusLabel($status), $where);

        if (in_array($status, self::DELIVERED, true) && $order->has_status('processing')) {
            $order->update_status('completed', $note . ' ' . __('Commande terminée.', 'tassi-woocommerce'));

            return; // update_status enregistre la commande et la note.
        }
        if (in_array($status, self::PROBLEMS, true)) {
            $note .= ' ' . __('Une action du marchand peut être nécessaire.', 'tassi-woocommerce');
        }
        $order->save();
        $order->add_order_note($note);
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
        // Secours : la référence envoyée à la création est le numéro de commande.
        if (ctype_digit($orderReference)) {
            $order = wc_get_order((int) $orderReference);
            if ($order instanceof \WC_Order && (int) $order->get_meta(OrderMeta::SHIPMENT_ID) === $packageId) {
                return $order;
            }
        }

        return null;
    }
}
