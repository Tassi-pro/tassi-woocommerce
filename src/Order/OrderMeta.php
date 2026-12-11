<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

/**
 * Keys of the Tassi metadata stored on orders (HPOS compatible: always through WC_Order).
 */
final class OrderMeta
{
    public const SHIPMENT_ID = '_tassi_shipment_id';
    public const TRACKING_NUMBER = '_tassi_tracking_number';
    public const ROUTE_ID = '_tassi_route_id';
    public const OPTION_TYPE = '_tassi_option_type';
    /** Price of the option confirmed for this order, in euros (what the wallet is charged when known, else Tassi's cost). */
    public const OPTION_PRICE = '_tassi_option_price';
    /** Attempt that created SHIPMENT_ID: a shipment left without a route by an earlier attempt is an orphan. */
    public const SHIPMENT_ATTEMPT = '_tassi_shipment_attempt';
    /** pending | created | confirmed | needs_action | error | cancelled */
    public const STATUS = '_tassi_status';
    /** Attempt number: changes the Idempotency-Key once the merchant has fixed an error. */
    public const ATTEMPT = '_tassi_attempt';
    /** Automatic retries after a network failure, a 5xx, a 429 or an idempotency conflict. */
    public const RETRIES = '_tassi_retries';

    /** Metadata of the Tassi shipping item of an order, set when the rate is added to the cart. */
    public const ITEM_OPTION_TYPE = '_tassi_option_type';
    public const ITEM_QUOTED_PRICE = '_tassi_quoted_price';
    public const ITEM_INTERNATIONAL = '_tassi_international';
    public const ITEM_FALLBACK = '_tassi_fallback';

    /** Package status on the carrier side (received by webhook), and the date of that state. */
    public const PACKAGE_STATUS = '_tassi_package_status';
    public const PACKAGE_UPDATED_AT = '_tassi_package_updated_at';

    public const STATUS_PENDING = 'pending';
    public const STATUS_CREATED = 'created';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_NEEDS_ACTION = 'needs_action';
    public const STATUS_ERROR = 'error';
    public const STATUS_CANCELLED = 'cancelled';
}
