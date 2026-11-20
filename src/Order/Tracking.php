<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\WooCommerce\Api\ClientInterface;

/**
 * Suivi d'une expédition : statut (GET /packages/{id}), événements (GET /shipments/search),
 * étiquette (GET /packages/{id}/shipping_labels).
 *
 * Le statut vient des transporteurs : on le lit, on ne l'écrit jamais.
 */
final class Tracking
{
    public const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * Statut, délai et événements, avec un cache court pour ne pas ralentir l'administration.
     *
     * @return array{status:string,status_label:string,estimated_delivery:?string,customs_total:?string,events:list<array{time:string,description:string,location:string}>}
     */
    public static function fetch(ClientInterface $client, int $shipmentId, string $trackingNumber, bool $refresh = false): array
    {
        $cacheKey = 'tassi_tracking_' . $shipmentId;
        if (!$refresh) {
            $cached = get_transient($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $package = $client->getPackage($shipmentId)['package'] ?? [];
        $package = is_array($package) ? $package : [];
        $search = $trackingNumber !== '' ? $client->searchShipments($trackingNumber) : [];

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
     * Événements de suivi de l'expédition $shipmentId, du plus récent au plus ancien.
     *
     * @param array<string,mixed> $searchResponse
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
     * Lien de téléchargement de l'étiquette la plus récente prête à imprimer, ou null.
     * L'API renvoie les étiquettes de la plus récente à la plus ancienne.
     * Le lien expire (environ 2 h) : il est relu à chaque clic, jamais enregistré.
     *
     * @param array<string,mixed> $response Réponse de GET /packages/{id}/shipping_labels
     */
    public static function latestLabelUrl(array $response): ?string
    {
        foreach ((array) ($response['shipping_labels'] ?? []) as $label) {
            if (!is_array($label)) {
                continue;
            }
            if (isset($label['status']) && !in_array($label['status'], ['generated', 'printed'], true)) {
                continue; // Étiquette pas encore prête (ou annulée).
            }
            $url = $label['download_url'] ?? null;
            if (is_string($url) && str_starts_with($url, 'https://')) {
                return $url;
            }
        }

        return null;
    }

    public static function statusLabel(string $status): string
    {
        $labels = [
            'created' => __('Créée', 'tassi-woocommerce'),
            'pending_carrier_confirmation' => __('En attente d\'un transporteur', 'tassi-woocommerce'),
            'route_rejected' => __('Refusée par les transporteurs', 'tassi-woocommerce'),
            'confirmed' => __('Confirmée par le transporteur', 'tassi-woocommerce'),
            'picked_up' => __('Colis récupéré', 'tassi-woocommerce'),
            'in_transit' => __('En transit', 'tassi-woocommerce'),
            'out_for_delivery' => __('En cours de livraison', 'tassi-woocommerce'),
            'delivered' => __('Livré', 'tassi-woocommerce'),
            'cancelled' => __('Annulée', 'tassi-woocommerce'),
            'returned' => __('Retourné', 'tassi-woocommerce'),
        ];

        // Statut inconnu (l'API peut en ajouter) : affiché tel quel, lisiblement.
        return $labels[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }
}
