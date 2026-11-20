<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

/**
 * Clés des métadonnées Tassi enregistrées sur les commandes (compatibles HPOS : toujours via WC_Order).
 */
final class OrderMeta
{
    public const SHIPMENT_ID = '_tassi_shipment_id';
    public const TRACKING_NUMBER = '_tassi_tracking_number';
    public const ROUTE_ID = '_tassi_route_id';
    public const OPTION_TYPE = '_tassi_option_type';
    /** pending | created | confirmed | needs_action | error | cancelled */
    public const STATUS = '_tassi_status';
    /** Numéro de tentative : change la clé d'idempotence après une erreur corrigée par le marchand. */
    public const ATTEMPT = '_tassi_attempt';
    /** Nombre de nouveaux essais automatiques après une panne réseau ou une erreur 5xx. */
    public const RETRIES = '_tassi_retries';

    /** Statut du colis côté transporteurs (reçu par webhook), et date de cet état. */
    public const PACKAGE_STATUS = '_tassi_package_status';
    public const PACKAGE_UPDATED_AT = '_tassi_package_updated_at';

    public const STATUS_PENDING = 'pending';
    public const STATUS_CREATED = 'created';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_NEEDS_ACTION = 'needs_action';
    public const STATUS_ERROR = 'error';
    public const STATUS_CANCELLED = 'cancelled';
}
