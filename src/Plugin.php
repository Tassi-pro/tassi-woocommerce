<?php

declare(strict_types=1);

namespace Tassi\WooCommerce;

use Tassi\WooCommerce\Admin\OrderMetaBox;
use Tassi\WooCommerce\Admin\SettingsPage;
use Tassi\WooCommerce\Api\ClientInterface;
use Tassi\WooCommerce\Api\TassiPhpClient;
use Tassi\WooCommerce\Order\PackageSync;
use Tassi\WooCommerce\Order\ShipmentCanceller;
use Tassi\WooCommerce\Order\ShipmentCreator;
use Tassi\WooCommerce\Product\ProductData;
use Tassi\WooCommerce\Product\ProductFields;
use Tassi\WooCommerce\Shipping\RateQuoter;
use Tassi\WooCommerce\Webhook\WebhookController;
use Tassi\WooCommerce\Shipping\TassiShippingMethod;

/**
 * Point d'entrée du plugin : branche les hooks et fabrique les services.
 */
final class Plugin
{
    /** Délai maximal pour POST /rates : le paiement ne doit pas attendre. */
    private const RATES_TIMEOUT = 5;

    private static ?self $instance = null;
    private bool $booted = false;
    private ?Settings $settings = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        add_action('init', [$this, 'loadTextDomain']);

        // Étape 2 : réglages
        (new SettingsPage($this->settings()))->register();

        // Étape 4 : méthode de livraison
        add_filter('woocommerce_shipping_methods', static function (array $methods): array {
            $methods[TassiShippingMethod::ID] = TassiShippingMethod::class;

            return $methods;
        });

        // Étape 5 : code SH et pays d'origine sur les produits.
        // WooCommerce 11.3+ a ses propres champs « Customs » : on n'ajoute rien en double.
        if (!ProductData::hasNativeCustoms()) {
            (new ProductFields())->register();
        }

        // Étape 6 : création et confirmation de l'expédition à la validation de la commande
        (new ShipmentCreator())->register();
        // Étape 7 : étiquette et suivi dans la commande
        (new OrderMetaBox())->register();

        // Étape 8 : webhooks (mise à jour du statut des colis)
        (new WebhookController())->register();

        // Étape 9 : tâche de secours (relecture horaire des colis non livrés) et annulation
        (new PackageSync())->register();
        (new ShipmentCanceller())->register();
    }

    public function loadTextDomain(): void
    {
        load_plugin_textdomain('tassi-woocommerce', false, dirname(plugin_basename(TASSI_WC_FILE)) . '/languages');
    }

    public function settings(): Settings
    {
        return $this->settings ??= new Settings();
    }

    /** Nouveau client à chaque appel : les réglages peuvent avoir changé entre-temps. */
    public function client(?int $timeout = null): ClientInterface
    {
        $settings = $this->settings();

        return new TassiPhpClient(
            (string) $settings->apiKey(),
            $settings->environment(),
            (float) ($timeout ?? $settings->timeout()),
            $this->userAgentSuffix(),
        );
    }

    public function rateQuoter(): RateQuoter
    {
        $settings = $this->settings();

        return new RateQuoter(
            $this->client(min(self::RATES_TIMEOUT, $settings->timeout())),
            (int) $settings->pickupPointId(),
            $settings->environment() . '|' . substr(hash('sha256', (string) $settings->apiKey()), 0, 12),
        );
    }

    /** Ajouté au User-Agent de tassi-php : « tassi-php/0.1.0 PHP/8.3 tassi-woocommerce/0.1.0 WordPress/… ». */
    public function userAgentSuffix(): string
    {
        $wc = defined('WC_VERSION') ? constant('WC_VERSION') : '?';

        return sprintf('tassi-woocommerce/%s WordPress/%s WooCommerce/%s', TASSI_WC_VERSION, get_bloginfo('version'), $wc);
    }

    /**
     * Avertissement écrit au plus une fois par jour pour un même problème et les mêmes produits :
     * le paiement recalcule la livraison à chaque champ modifié, le journal ne doit pas se répéter.
     *
     * @param list<string> $subjects Produits ou destinations concernés.
     * @param callable(string): string $message Reçoit la liste des sujets, séparés par des virgules.
     */
    public function logOnce(string $problem, array $subjects, callable $message, string $level = 'warning'): void
    {
        sort($subjects);
        $key = 'tassi_logged_' . md5($problem . '|' . implode('|', $subjects));
        if (get_transient($key) !== false) {
            return;
        }
        set_transient($key, 1, DAY_IN_SECONDS);
        $this->log($level, $message(implode(', ', $subjects)));
    }

    /** Journal visible dans WooCommerce › État › Journaux (source « tassi »). */
    public function log(string $level, string $message): void
    {
        wc_get_logger()->log($level, $message, ['source' => 'tassi']);
    }
}
