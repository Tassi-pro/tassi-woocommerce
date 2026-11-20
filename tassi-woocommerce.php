<?php
/**
 * Plugin Name:       Tassi pour WooCommerce
 * Plugin URI:        https://github.com/Tassi-pro/tassi-woocommerce
 * Description:       Frais de port, expéditions, étiquettes et suivi avec l'API logistique Tassi.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            Tassi
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       tassi-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 8.0
 */

defined('ABSPATH') || exit;

define('TASSI_WC_VERSION', '0.1.0');
define('TASSI_WC_FILE', __FILE__);
define('TASSI_WC_DIR', plugin_dir_path(__FILE__));

// Compatibilité HPOS : les commandes ne se lisent/écrivent que via l'API WC_Order.
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', TASSI_WC_FILE, true);
    }
});

// Désactivation : on arrête la tâche planifiée de synchronisation.
register_deactivation_hook(__FILE__, static function (): void {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('tassi_wc_sync_packages', [], 'tassi');
    }
});

add_action('plugins_loaded', static function (): void {
    if (!class_exists('WooCommerce')) {
        return; // "Requires Plugins" empêche déjà l'activation sans WooCommerce.
    }

    $autoload = TASSI_WC_DIR . 'vendor/autoload.php';
    if (!is_readable($autoload)) {
        add_action('admin_notices', static function (): void {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('Tassi pour WooCommerce : dépendances manquantes. Lancez « composer install » dans le dossier du plugin.', 'tassi-woocommerce')
                . '</p></div>';
        });
        return;
    }
    require_once $autoload;

    \Tassi\WooCommerce\Plugin::instance()->boot();
});
