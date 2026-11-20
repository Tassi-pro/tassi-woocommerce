<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Order;

/**
 * Applique un statut de colis à une commande. Utilisé par les webhooks et par la tâche de secours.
 * Le statut vient des transporteurs : la boutique le lit, ne l'écrit jamais chez Tassi.
 */
final class PackageStatusUpdater
{
    /** Livraison réussie : la commande « En cours » passe à « Terminée ». */
    public const DELIVERED = ['delivered', 'confirm_delivered'];
    /** Fins anormales : le marchand doit agir. */
    public const PROBLEMS = ['route_rejected', 'cancelled', 'returned', 'exception', 'delivery_attempted'];
    /** Plus rien ne bougera : la tâche de secours arrête de relire ces colis. */
    public const FINAL = ['delivered', 'confirm_delivered', 'route_rejected', 'cancelled', 'returned'];

    /**
     * @return bool true si la commande a été modifiée.
     */
    public static function apply(\WC_Order $order, string $status, string $updatedAt, string $location = ''): bool
    {
        if ($status === '') {
            return false;
        }
        $knownStatus = (string) $order->get_meta(OrderMeta::PACKAGE_STATUS);
        $knownUpdatedAt = (string) $order->get_meta(OrderMeta::PACKAGE_UPDATED_AT);

        if (!self::isNewer($updatedAt, $knownUpdatedAt) || ($status === $knownStatus && $updatedAt === $knownUpdatedAt)) {
            return false; // Information plus ancienne ou déjà connue (l'ordre des webhooks n'est pas garanti).
        }

        $order->update_meta_data(OrderMeta::PACKAGE_STATUS, $status);
        if ($updatedAt !== '') {
            $order->update_meta_data(OrderMeta::PACKAGE_UPDATED_AT, $updatedAt);
        }
        delete_transient('tassi_tracking_' . (int) $order->get_meta(OrderMeta::SHIPMENT_ID));

        if ($status === $knownStatus) {
            $order->save(); // Même statut, date plus récente : rien à signaler au marchand.

            return true;
        }

        $note = sprintf(
            /* translators: 1: statut, 2: lieu */
            __('Tassi : colis « %1$s »%2$s.', 'tassi-woocommerce'),
            Tracking::statusLabel($status),
            $location !== '' ? ' (' . $location . ')' : '',
        );

        if (in_array($status, self::DELIVERED, true) && $order->has_status('processing')) {
            $order->update_status('completed', $note . ' ' . __('Commande terminée.', 'tassi-woocommerce'));

            return true;
        }
        if (in_array($status, self::PROBLEMS, true)) {
            $note .= ' ' . __('Une action du marchand peut être nécessaire.', 'tassi-woocommerce');
        }
        $order->save();
        $order->add_order_note($note);

        return true;
    }

    /** Une date vide côté reçu est acceptée ; une date plus ancienne que la connue est refusée. Dates ISO 8601. */
    public static function isNewer(string $received, string $known): bool
    {
        if ($received === '' || $known === '') {
            return true;
        }
        $r = strtotime($received);
        $k = strtotime($known);

        return $r === false || $k === false ? strcmp($received, $known) >= 0 : $r >= $k;
    }
}
