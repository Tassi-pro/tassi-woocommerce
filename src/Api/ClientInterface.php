<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Api;

/**
 * Ce dont le plugin a besoin de l'API Tassi.
 *
 * Implémentée par TassiPhpClient, avec la bibliothèque officielle tassi/tassi-php.
 * Le reste du plugin ne dépend que de cette interface.
 *
 * Les réponses sont renvoyées telles que décodées du JSON : montants en chaînes, jamais en flottants.
 * Les erreurs sont levées en sous-classes de Exception\TassiException.
 */
interface ClientInterface
{
    /**
     * POST /rates — tarifs par option (express, economy, standard).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function rates(array $payload): array;

    /**
     * POST /shipments — crée l'expédition et renvoie ses delivery_options. Rien n'est facturé.
     * $international : le code SH devient obligatoire sur chaque article.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function createShipment(array $payload, string $idempotencyKey, bool $international = false): array;

    /**
     * POST /shipments/confirm — bloque les fonds sur le wallet pour la route choisie.
     *
     * @return array<string,mixed>
     */
    public function confirmShipment(int $routeId, string $idempotencyKey): array;

    /**
     * POST /shipments/{id}/cancel — avant la mise en transit.
     *
     * @return array<string,mixed>
     */
    public function cancelShipment(int $shipmentId, string $idempotencyKey, ?string $reason = null): array;

    /**
     * GET /packages/{id} — statut, route et événements de suivi.
     *
     * @return array<string,mixed>
     */
    public function getPackage(int $packageId): array;

    /**
     * GET /shipments/search?q=… — expéditions, avec leurs événements de suivi (tracking_events).
     *
     * @return array<string,mixed>
     */
    public function searchShipments(string $query): array;

    /**
     * POST /webhook_endpoints — le secret n'est renvoyé qu'une fois : l'enregistrer tout de suite.
     *
     * @param list<string> $events
     * @return array<string,mixed>
     */
    public function createWebhookEndpoint(string $url, array $events, string $description): array;

    /**
     * POST /webhook_endpoints/{id}/test — envoie un événement de test signé.
     *
     * @return array<string,mixed>
     */
    public function testWebhookEndpoint(int $endpointId): array;

    /**
     * GET /marketplace_module/pickup_points — points de collecte du compte.
     *
     * @return array<string,mixed>
     */
    public function listPickupPoints(): array;

    /**
     * POST /marketplace_module/pickup_points — toujours avec latitude et longitude.
     *
     * @param array<string,mixed> $fields name, address, city, country_id, phone, latitude, longitude, collection_hours
     * @return array<string,mixed>
     */
    public function createPickupPoint(array $fields): array;

    /**
     * GET /countries — pays connus de Tassi (id, code ISO, disponibilité).
     *
     * @return array<string,mixed>
     */
    public function listCountries(): array;

    /**
     * GET /packages/{id}/shipping_labels
     *
     * @return array<string,mixed>
     */
    public function getShippingLabels(int $packageId): array;
}
