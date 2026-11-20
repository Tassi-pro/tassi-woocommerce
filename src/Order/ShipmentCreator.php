<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

use Tassi\WooCommerce\Api\Exception\ApiException;
use Tassi\WooCommerce\Api\Exception\AuthenticationException;
use Tassi\WooCommerce\Api\Exception\BusinessRuleException;
use Tassi\WooCommerce\Api\Exception\TransportException;
use Tassi\WooCommerce\Plugin;
use Tassi\WooCommerce\Shipping\TassiShippingMethod;

/**
 * Étape 6 : quand une commande livrée par Tassi passe « En cours » (payée),
 * crée l'expédition chez Tassi puis confirme l'option choisie par le client.
 *
 * Le travail se fait en arrière-plan (Action Scheduler) pour ne jamais ralentir le paiement.
 * Chaque appel porte une Idempotency-Key dérivée de la commande : un nouvel essai
 * ne crée jamais une deuxième expédition et ne bloque jamais l'argent deux fois.
 */
final class ShipmentCreator
{
    public const HOOK = 'tassi_wc_create_shipment';
    public const GROUP = 'tassi';
    public const ORDER_ACTION = 'tassi_create_shipment';
    private const MAX_RETRIES = 3;
    private const RETRY_DELAY = 5 * MINUTE_IN_SECONDS;

    public function register(): void
    {
        add_action('woocommerce_order_status_processing', [$this, 'onOrderPaid'], 10, 1);
        add_action('woocommerce_order_status_completed', [$this, 'onOrderPaid'], 10, 1);
        add_action(self::HOOK, [$this, 'run'], 10, 1);
        add_filter('woocommerce_order_actions', [$this, 'addOrderAction'], 10, 2);
        add_action('woocommerce_order_action_' . self::ORDER_ACTION, [$this, 'onManualAction']);
        add_filter('woocommerce_hidden_order_itemmeta', [$this, 'hideItemMeta']);
    }

    /**
     * Les métadonnées techniques du tarif (_tassi_option_type…) ne s'affichent pas dans la commande.
     *
     * @param array<int,string> $keys
     * @return array<int,string>
     */
    public function hideItemMeta(array $keys): array
    {
        return array_merge($keys, ['_tassi_option_type', '_tassi_quoted_price', '_tassi_international', '_tassi_fallback']);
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
            return; // Déjà traitée, ou en attente d'une action du marchand.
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
            $actions[self::ORDER_ACTION] = __('Tassi : créer ou relancer l\'expédition', 'tassi-woocommerce');
        }

        return $actions;
    }

    /** Le marchand relance après avoir corrigé la commande : nouvelle tentative, donc nouvelle clé. */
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
            return; // Commande annulée entre-temps : ne rien créer chez Tassi.
        }
        if (!$settings->isConfigured()) {
            $this->fail($order, OrderMeta::STATUS_ERROR, __('le plugin n\'est pas configuré (clé API ou point de collecte manquant).', 'tassi-woocommerce'));

            return;
        }

        $optionType = (string) $shippingItem->get_meta('_tassi_option_type');
        $international = $shippingItem->get_meta('_tassi_international') === 'yes'
            || strtoupper($order->get_shipping_country()) !== $settings->originCountry();
        $attempt = max(1, (int) $order->get_meta(OrderMeta::ATTEMPT));
        $site = home_url();
        $client = $plugin->client();

        try {
            // 1. Création (rien n'est facturé à ce stade).
            $shipmentId = (int) $order->get_meta(OrderMeta::SHIPMENT_ID);
            $routeId = (int) $order->get_meta(OrderMeta::ROUTE_ID);

            if ($shipmentId === 0 || $routeId === 0) {
                $problems = [];
                $payload = ShipmentPayload::fromOrder($order, (int) $settings->pickupPointId(), $settings->originCountry(), $international, $problems);
                if ($payload === null) {
                    $this->fail($order, OrderMeta::STATUS_ERROR, implode(' ', $problems));

                    return;
                }

                $result = ShipmentPayload::create($client, $payload, ShipmentPayload::idempotencyKey($site, $order->get_id(), 'create', $attempt), $international);
                $created = $result['response'];
                if ($result['geocoding_fallback']) {
                    $order->add_order_note(sprintf(
                        /* translators: 1: adresse saisie, 2: ville */
                        __('Tassi n\'a pas localisé l\'adresse « %1$s » : expédition créée avec la ville (%2$s), l\'adresse saisie est transmise au transporteur comme point de repère.', 'tassi-woocommerce'),
                        (string) ($payload['customer']['address'] ?? ''),
                        (string) ($payload['customer']['city'] ?? ''),
                    ));
                }
                $shipmentId = (int) ($created['shipment']['id'] ?? 0);
                $order->update_meta_data(OrderMeta::SHIPMENT_ID, (string) $shipmentId);
                $order->update_meta_data(OrderMeta::TRACKING_NUMBER, (string) ($created['shipment']['tracking_number'] ?? ''));
                $order->update_meta_data(OrderMeta::OPTION_TYPE, $optionType);

                $option = ShipmentPayload::findOption($created, $optionType);
                if ($option === null) {
                    $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_NEEDS_ACTION);
                    $order->save();
                    $order->add_order_note(sprintf(
                        /* translators: 1: numéro d'expédition, 2: option */
                        __('Tassi : expédition %1$d créée, mais l\'option « %2$s » payée par le client n\'est plus proposée. Rien n\'a été confirmé : choisissez une autre option dans le dashboard Tassi.', 'tassi-woocommerce'),
                        $shipmentId,
                        $optionType,
                    ));

                    return;
                }
                $routeId = $option['route_id'];
                $order->update_meta_data(OrderMeta::ROUTE_ID, (string) $routeId);
                $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_CREATED);
                $order->save();
            }

            // 2. Un tarif de secours n'a pas été calculé par Tassi : le marchand valide le vrai prix.
            if ($shippingItem->get_meta('_tassi_fallback') === 'yes' && $order->get_meta(OrderMeta::ATTEMPT) === '') {
                $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_NEEDS_ACTION);
                $order->save();
                $order->add_order_note(__('Tassi : le client a payé le tarif de secours (Tassi ne répondait pas au paiement). Expédition créée mais non confirmée : vérifiez le prix, puis utilisez l\'action « Tassi : créer ou relancer l\'expédition ».', 'tassi-woocommerce'));

                return;
            }

            // 3. Confirmation : les fonds sont bloqués sur le wallet.
            $client->confirmShipment($routeId, ShipmentPayload::idempotencyKey($site, $order->get_id(), 'confirm', $attempt));
            $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_CONFIRMED);
            $order->save();
            $order->add_order_note(sprintf(
                /* translators: 1: option, 2: prix, 3: numéro de suivi */
                __('Tassi : expédition confirmée (option %1$s, %2$s €). Numéro de suivi : %3$s.', 'tassi-woocommerce'),
                $optionType,
                wc_format_localized_price((string) $shippingItem->get_meta('_tassi_quoted_price')),
                (string) $order->get_meta(OrderMeta::TRACKING_NUMBER),
            ));
        } catch (TransportException $e) {
            $this->retryLater($order, $e->getMessage());
        } catch (ApiException $e) {
            if ($e->status >= 500) {
                $this->retryLater($order, $e->getMessage());

                return;
            }
            $message = match (true) {
                $e instanceof AuthenticationException => __('clé API refusée (401). Vérifiez la clé dans les réglages Tassi.', 'tassi-woocommerce'),
                $e instanceof BusinessRuleException => sprintf(__('refusé par Tassi (422) : %s.', 'tassi-woocommerce'), $e->describe()),
                default => sprintf(__('erreur %1$d : %2$s.', 'tassi-woocommerce'), $e->status, $e->describe()),
            };
            $this->fail($order, OrderMeta::STATUS_ERROR, $message . ' ' . __('Corrigez puis utilisez l\'action « Tassi : créer ou relancer l\'expédition ».', 'tassi-woocommerce'));
        }
    }

    private function enqueue(\WC_Order $order, bool $force = false): void
    {
        $args = ['order_id' => $order->get_id()];
        if (!$force && as_has_scheduled_action(self::HOOK, $args, self::GROUP)) {
            return;
        }
        if ($order->get_meta(OrderMeta::STATUS) === '') {
            $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_PENDING);
            $order->save();
        }
        as_enqueue_async_action(self::HOOK, $args, self::GROUP);
    }

    private function retryLater(\WC_Order $order, string $reason): void
    {
        $retries = (int) $order->get_meta(OrderMeta::RETRIES) + 1;
        $order->update_meta_data(OrderMeta::RETRIES, (string) $retries);

        if ($retries > self::MAX_RETRIES) {
            $this->fail($order, OrderMeta::STATUS_ERROR, sprintf(__('Tassi ne répond pas (%s). Réessayez plus tard avec l\'action « Tassi : créer ou relancer l\'expédition ».', 'tassi-woocommerce'), $reason));

            return;
        }
        $order->save();
        // Même tentative = même clé d'idempotence : si le premier appel avait réussi, Tassi rejoue sa réponse.
        as_schedule_single_action(time() + self::RETRY_DELAY * $retries, self::HOOK, ['order_id' => $order->get_id()], self::GROUP);
        Plugin::instance()->log('warning', sprintf('Commande %d : nouvel essai %d/%d dans %d min (%s).', $order->get_id(), $retries, self::MAX_RETRIES, $retries * 5, $reason));
    }

    private function fail(\WC_Order $order, string $status, string $message): void
    {
        $order->update_meta_data(OrderMeta::STATUS, $status);
        $order->save();
        $order->add_order_note(__('Tassi : expédition non créée : ', 'tassi-woocommerce') . $message);
        Plugin::instance()->log('error', sprintf('Commande %d : %s', $order->get_id(), $message));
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
