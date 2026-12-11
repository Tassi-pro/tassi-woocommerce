<?php
/**
 * Plugin Name:       Tassi for WooCommerce
 * Plugin URI:        https://github.com/Tassi-pro/tassi-woocommerce
 * Description:       Shipping rates, shipments, labels and tracking with the Tassi logistics API.
 * Version:           0.1.2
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

define('TASSI_WC_VERSION', '0.1.2');
define('TASSI_WC_FILE', __FILE__);
define('TASSI_WC_DIR', plugin_dir_path(__FILE__));

// HPOS compatible: orders are only read and written through the WC_Order API.
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', TASSI_WC_FILE, true);
    }
});

// Deactivation: stop the scheduled sync.
register_deactivation_hook(__FILE__, static function (): void {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('tassi_wc_sync_packages', [], 'tassi');
    }
});

add_action('plugins_loaded', static function (): void {
    if (!class_exists('WooCommerce')) {
        return; // "Requires Plugins" already prevents activation without WooCommerce.
    }

    $autoload = TASSI_WC_DIR . 'vendor/autoload.php';
    if (!is_readable($autoload)) {
        add_action('admin_notices', static function (): void {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('Tassi for WooCommerce: dependencies missing. Run "composer install" in the plugin folder.', 'tassi-woocommerce')
                . '</p></div>';
        });
        return;
    }
    require_once $autoload;
    // Release builds: dependencies prefixed by Strauss (bin/build.sh).
    if (is_readable(TASSI_WC_DIR . 'vendor-prefixed/autoload.php')) {
        require_once TASSI_WC_DIR . 'vendor-prefixed/autoload.php';
    }

    \Tassi\WooCommerce\Plugin::instance()->boot();
});
