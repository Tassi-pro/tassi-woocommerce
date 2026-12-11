<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\Exception\ApiException;
use Tassi\Exception\AuthenticationException;
use Tassi\Exception\InvalidParametersException;
use Tassi\Exception\NotFoundException;
use Tassi\Exception\TassiException;
use Tassi\Exception\UnprocessableEntityException;
use Tassi\PackageStatus;
use Tassi\Service\Shipments;
use Tassi\TassiClient;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Shipping\TassiShippingMethod;
use Tassi\WooCommerce\Support\ApiErrors;

/**
 * When an order shipped by Tassi becomes "Processing" (paid), creates the shipment
 * at Tassi, then confirms the option the customer chose.
 *
 * The work runs in the background (Action Scheduler) so checkout is never slowed down.
 * Every call carries an Idempotency-Key derived from the order: a retry never creates
 * a second shipment and never holds the money twice.
 */
final class ShipmentCreator
{
    public const HOOK = 'tassi_wc_create_shipment';
    public const ORDER_ACTION = 'tassi_create_shipment';
    private const MAX_RETRIES = 3;
    private const RETRY_DELAY = 5 * MINUTE_IN_SECONDS;

    public function register(): void
    {
        add_action('woocommerce_order_status_processing', [$this, 'onOrderPaid']);
        add_action('woocommerce_order_status_completed', [$this, 'onOrderPaid']);
        add_action(self::HOOK, [$this, 'run']);
        add_filter('woocommerce_order_actions', [$this, 'addOrderAction'], 10, 2);
        add_action('woocommerce_order_action_' . self::ORDER_ACTION, [$this, 'onManualAction']);
        add_filter('woocommerce_hidden_order_itemmeta', [$this, 'hideItemMeta']);
    }

    /**
     * The technical rate metadata (_tassi_option_type…) is not shown in the order.
     *
     * @param array<int,string> $keys
     * @return array<int,string>
     */
    public function hideItemMeta(array $keys): array
    {
        return array_merge($keys, [OrderMeta::ITEM_OPTION_TYPE, OrderMeta::ITEM_QUOTED_PRICE, OrderMeta::ITEM_INTERNATIONAL, OrderMeta::ITEM_FALLBACK]);
    }

    /** @param int|string $orderId */
    public function onOrderPaid($orderId): void
    {
        $order = wc_get_order((int) $orderId);
        if (!$order instanceof \WC_Order || self::tassiShippingItem($order) === null) {
            return;
        }
        $status = (string) $order->get_meta(OrderMeta::STATUS);
        if (in_array($status, [OrderMeta::STATUS_CONFIRMED, OrderMeta::STATUS_NEEDS_ACTION, OrderMeta::STATUS_ERROR], true)) {
            return; // Already handled, or waiting for the merchant.
        }
        $this->enqueue($order);
    }

    /**
     * @param array<string,string> $actions
     * @return array<string,string>
     */
    public function addOrderAction(array $actions, mixed $order = null): array
    {
        if ($order instanceof \WC_Order && self::tassiShippingItem($order) !== null
            && !in_array($order->get_meta(OrderMeta::STATUS), [OrderMeta::STATUS_CONFIRMED, OrderMeta::STATUS_CANCELLED], true)
            && !$order->has_status(['cancelled', 'refunded', 'failed'])) {
            $actions[self::ORDER_ACTION] = __('Tassi: create or retry the shipment', 'tassi-woocommerce');
        }

        return $actions;
    }

    /** The merchant retries after fixing the order: a new attempt, so a new Idempotency-Key. */
    public function onManualAction(\WC_Order $order): void
    {
        if (in_array($order->get_meta(OrderMeta::STATUS), [OrderMeta::STATUS_ERROR, OrderMeta::STATUS_NEEDS_ACTION], true)) {
            $order->update_meta_data(OrderMeta::ATTEMPT, (string) (max(1, (int) $order->get_meta(OrderMeta::ATTEMPT)) + 1));
        }
        $order->update_meta_data(OrderMeta::RETRIES, '0');
        $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_PENDING);
        $order->save();
        $this->enqueue($order, true);
    }

    /** @param int|string $orderId */
    public function run($orderId): void
    {
        $order = wc_get_order((int) $orderId);
        if (!$order instanceof \WC_Order) {
            return;
        }
        $plugin = Plugin::instance();
        $settings = $plugin->settings();
        $shippingItem = self::tassiShippingItem($order);

        if ($shippingItem === null || in_array($order->get_meta(OrderMeta::STATUS), [OrderMeta::STATUS_CONFIRMED, OrderMeta::STATUS_CANCELLED], true)) {
            return;
        }
        if ($order->has_status(['cancelled', 'refunded', 'failed'])) {
            return; // Cancelled in the meantime: create nothing at Tassi.
        }
        if (!$settings->isConfigured()) {
            $this->fail($order, __('the plugin is not configured (API key or pickup point missing).', 'tassi-woocommerce'));

            return;
        }

        $optionType = (string) $shippingItem->get_meta(OrderMeta::ITEM_OPTION_TYPE);
        $international = $shippingItem->get_meta(OrderMeta::ITEM_INTERNATIONAL) === 'yes'
            || strtoupper($order->get_shipping_country()) !== $settings->originCountry();
        $attempt = max(1, (int) $order->get_meta(OrderMeta::ATTEMPT));
        $site = home_url();

        try {
            $client = $plugin->client();
            $shipmentId = (int) $order->get_meta(OrderMeta::SHIPMENT_ID);
            $routeId = (int) $order->get_meta(OrderMeta::ROUTE_ID);

            // A shipment left without a route by an earlier attempt is cancelled before creating its replacement.
            if ($shipmentId > 0 && $routeId === 0 && (int) $order->get_meta(OrderMeta::SHIPMENT_ATTEMPT) !== $attempt) {
                $this->cancelUnconfirmed($client, $order, $shipmentId);
                $shipmentId = 0;
            }

            // 1. Creation (nothing is charged yet).
            if ($shipmentId === 0 || $routeId === 0) {
                $problems = [];
                $payload = ShipmentPayload::fromOrder($order, (int) $settings->pickupPointId(), $settings->originCountry(), $international, $problems);
                if ($payload === null) {
                    $this->fail($order, implode(' ', $problems));

                    return;
                }

                $result = ShipmentPayload::create($client, $payload, ShipmentPayload::idempotencyKey($site, $order->get_id(), 'create', $attempt), $international);
                $created = $result['response'];
                if ($result['geocoding_fallback']) {
                    $order->add_order_note(sprintf(
                        /* translators: 1: address entered by the customer, 2: city */
                        __('Tassi could not locate the address "%1$s": the shipment was created with the city (%2$s), and the address is passed to the carrier as a landmark.', 'tassi-woocommerce'),
                        (string) ($payload['customer']['address'] ?? ''),
                        (string) ($payload['customer']['city'] ?? ''),
                    ));
                }
                $shipmentId = (int) ($created['shipment']['id'] ?? 0);
                $order->update_meta_data(OrderMeta::SHIPMENT_ID, (string) $shipmentId);
                $order->update_meta_data(OrderMeta::SHIPMENT_ATTEMPT, (string) $attempt);
                $order->update_meta_data(OrderMeta::TRACKING_NUMBER, (string) ($created['shipment']['tracking_number'] ?? ''));

                $routeId = ShipmentPayload::routeId($created, $optionType);
                $price = (string) $shippingItem->get_meta(OrderMeta::ITEM_QUOTED_PRICE);
                if ($routeId === null) {
                    // The paid option is gone and the merchant cannot change it: ship with the cheapest one left.
                    $option = ShipmentPayload::cheapestOption($created);
                    if ($option === null) {
                        $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_NEEDS_ACTION);
                        $order->save();
                        $this->onNoOptionOffered($client, $order, $shipmentId, $optionType);

                        return;
                    }
                    $routeId = (int) $option['route']['id'];
                    $this->noteOptionReplaced($order, $optionType, $option, (string) $shippingItem->get_total());
                    $optionType = $option['option_type'];
                    $price = '';
                }
                // The quote is what the wallet is charged; a fallback or replaced option only has Tassi's cost.
                $optionPrice = $price !== '' ? $price : (string) (Shipments::findOption($created, $optionType)['cost'] ?? '');
                $order->update_meta_data(OrderMeta::OPTION_TYPE, $optionType);
                $order->update_meta_data(OrderMeta::OPTION_PRICE, $optionPrice);
                $order->update_meta_data(OrderMeta::ROUTE_ID, (string) $routeId);
                $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_CREATED);
                $order->save();
            }

            // 2. A fallback rate was not priced by Tassi: the merchant checks the real price first.
            if ($shippingItem->get_meta(OrderMeta::ITEM_FALLBACK) === 'yes' && $order->get_meta(OrderMeta::ATTEMPT) === '') {
                $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_NEEDS_ACTION);
                $order->save();
                $order->add_order_note(sprintf(
                    /* translators: 1: delivery option, 2: price Tassi will charge, 3: price paid by the customer */
                    __('Tassi: the customer paid the fallback rate (Tassi did not answer at checkout). The shipment is created but not confirmed. Tassi\'s price for the "%1$s" option is €%2$s and the customer paid €%3$s: if you accept it, use the "Tassi: create or retry the shipment" action.', 'tassi-woocommerce'),
                    self::optionLabel((string) $order->get_meta(OrderMeta::OPTION_TYPE)),
                    wc_format_localized_price((string) $order->get_meta(OrderMeta::OPTION_PRICE)),
                    wc_format_localized_price((string) $shippingItem->get_total()),
                ));

                return;
            }

            // 3. Confirmation: the funds are held on the wallet.
            $client->shipments->confirm($routeId, ShipmentPayload::idempotencyKey($site, $order->get_id(), 'confirm', $attempt));
            $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_CONFIRMED);
            $order->save();
            $order->add_order_note(sprintf(
                /* translators: 1: delivery option, 2: price, 3: tracking number */
                __('Tassi: shipment confirmed (%1$s option, €%2$s). Tracking number: %3$s.', 'tassi-woocommerce'),
                self::optionLabel((string) $order->get_meta(OrderMeta::OPTION_TYPE)),
                wc_format_localized_price((string) $order->get_meta(OrderMeta::OPTION_PRICE)),
                (string) $order->get_meta(OrderMeta::TRACKING_NUMBER),
            ));
        } catch (InvalidParametersException $e) {
            // Refused by tassi-php before any call: the messages are ready for the merchant.
            $this->fail($order, implode(' ', $e->getProblems()) . ' ' . self::retryHint());
        } catch (TassiException $e) {
            if (ApiErrors::isTemporary($e)) {
                $this->retryLater($order, ApiErrors::describe($e));

                return;
            }
            $message = match (true) {
                $e instanceof AuthenticationException => __('API key refused (401). Check the key in the Tassi settings.', 'tassi-woocommerce'),
                /* translators: %s: message from Tassi */
                $e instanceof UnprocessableEntityException => sprintf(__('refused by Tassi (422): %s.', 'tassi-woocommerce'), ApiErrors::describe($e)),
                /* translators: 1: HTTP status, 2: message from Tassi */
                $e instanceof ApiException => sprintf(__('error %1$d: %2$s.', 'tassi-woocommerce'), $e->getStatusCode(), ApiErrors::describe($e)),
                default => $e->getMessage() . '.',
            };
            $this->fail($order, $message . ' ' . self::retryHint());
        }
    }

    /** @param array<string,mixed> $option The option used instead of the one the customer paid. */
    private function noteOptionReplaced(\WC_Order $order, string $paidType, array $option, string $paidPrice): void
    {
        $order->add_order_note(sprintf(
            /* translators: 1: option paid by the customer, 2: option used instead, 3: price of the option used, 4: price paid by the customer */
            __('Tassi: the "%1$s" option paid by the customer is no longer offered. The shipment will use the cheapest option still offered, "%2$s", at €%3$s (the customer paid €%4$s).', 'tassi-woocommerce'),
            self::optionLabel($paidType),
            self::optionLabel($option['option_type']),
            wc_format_localized_price((string) ($option['cost'] ?? '')),
            wc_format_localized_price($paidPrice),
        ));
    }

    /**
     * No delivery option is offered any more: the shipment just created will never be confirmed.
     * It is cancelled right away, otherwise the merchant's retry would leave it behind.
     */
    private function onNoOptionOffered(TassiClient $client, \WC_Order $order, int $shipmentId, string $optionType): void
    {
        $label = self::optionLabel($optionType);
        try {
            $this->cancelUnconfirmed($client, $order, $shipmentId);
            $order->add_order_note(sprintf(
                /* translators: 1: delivery option, 2: shipment number */
                __('Tassi: no delivery option is offered any more for this order (the customer paid "%1$s"). Nothing was confirmed and shipment %2$d was cancelled. Handle this shipment from the Tassi dashboard.', 'tassi-woocommerce'),
                $label,
                $shipmentId,
            ));
        } catch (TassiException $e) {
            // Kept in SHIPMENT_ID: the next attempt cancels it before creating a new one.
            $order->add_order_note(sprintf(
                /* translators: 1: delivery option, 2: shipment number, 3: error */
                __('Tassi: no delivery option is offered any more for this order (the customer paid "%1$s"). Nothing was confirmed. Shipment %2$d could not be cancelled yet (%3$s): it will be cancelled before the next attempt. Handle this shipment from the Tassi dashboard.', 'tassi-woocommerce'),
                $label,
                $shipmentId,
                ApiErrors::describe($e),
            ));
            Plugin::instance()->log('warning', sprintf('Order %d: unconfirmed shipment %d not cancelled yet: %s', $order->get_id(), $shipmentId, ApiErrors::describe($e)));
        }
    }

    private static function optionLabel(string $optionType): string
    {
        return TassiShippingMethod::optionLabels()[$optionType] ?? $optionType;
    }

    /**
     * Cancels a shipment that was created but never confirmed, then forgets it.
     * A shipment that Tassi no longer knows, or that is already cancelled, counts as cancelled.
     *
     * @throws TassiException when Tassi refuses or cannot be reached
     */
    private function cancelUnconfirmed(TassiClient $client, \WC_Order $order, int $shipmentId): void
    {
        $key = ShipmentPayload::idempotencyKey(home_url(), $order->get_id(), 'cancel-unconfirmed-' . $shipmentId, 1);
        try {
            $client->shipments->cancel($shipmentId, 'Delivery option no longer offered', $key);
        } catch (NotFoundException) {
            // Already gone.
        } catch (ApiException $e) {
            if (ApiErrors::isTemporary($e)) {
                throw $e;
            }
            $status = $client->shipments->get($shipmentId)['package']['status'] ?? null;
            if (!in_array($status, [PackageStatus::CANCELLED, PackageStatus::ROUTE_REJECTED], true)) {
                throw $e;
            }
        }
        $order->delete_meta_data(OrderMeta::SHIPMENT_ID);
        $order->delete_meta_data(OrderMeta::SHIPMENT_ATTEMPT);
        $order->delete_meta_data(OrderMeta::TRACKING_NUMBER);
        $order->delete_meta_data(OrderMeta::ROUTE_ID);
        $order->save();
        Plugin::instance()->log('info', sprintf('Order %d: unconfirmed shipment %d cancelled.', $order->get_id(), $shipmentId));
    }

    private function enqueue(\WC_Order $order, bool $force = false): void
    {
        $args = ['order_id' => $order->get_id()];
        if (!$force && as_has_scheduled_action(self::HOOK, $args, Plugin::AS_GROUP)) {
            return;
        }
        if ($order->get_meta(OrderMeta::STATUS) === '') {
            $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_PENDING);
            $order->save();
        }
        as_enqueue_async_action(self::HOOK, $args, Plugin::AS_GROUP);
    }

    private function retryLater(\WC_Order $order, string $reason): void
    {
        $retries = (int) $order->get_meta(OrderMeta::RETRIES) + 1;
        $order->update_meta_data(OrderMeta::RETRIES, (string) $retries);

        if ($retries > self::MAX_RETRIES) {
            /* translators: %s: error */
            $this->fail($order, sprintf(__('Tassi is not answering (%s). Try again later with the "Tassi: create or retry the shipment" action.', 'tassi-woocommerce'), $reason));

            return;
        }
        $order->save();
        // Same attempt = same Idempotency-Key: if the first call went through, Tassi replays its response.
        as_schedule_single_action(time() + self::RETRY_DELAY * $retries, self::HOOK, ['order_id' => $order->get_id()], Plugin::AS_GROUP);
        Plugin::instance()->log('warning', sprintf('Order %d: retry %d/%d in %d min (%s).', $order->get_id(), $retries, self::MAX_RETRIES, intdiv(self::RETRY_DELAY * $retries, MINUTE_IN_SECONDS), $reason));
    }

    private function fail(\WC_Order $order, string $message): void
    {
        $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_ERROR);
        $order->save();
        $order->add_order_note(__('Tassi: shipment not created: ', 'tassi-woocommerce') . $message);
        Plugin::instance()->log('error', sprintf('Order %d: %s', $order->get_id(), $message));
    }

    private static function retryHint(): string
    {
        return __('Fix it, then use the "Tassi: create or retry the shipment" action.', 'tassi-woocommerce');
    }

    public static function tassiShippingItem(\WC_Order $order): ?\WC_Order_Item_Shipping
    {
        foreach ($order->get_shipping_methods() as $item) {
            if ($item->get_method_id() === TassiShippingMethod::ID) {
                return $item;
            }
        }

        return null;
    }
}
