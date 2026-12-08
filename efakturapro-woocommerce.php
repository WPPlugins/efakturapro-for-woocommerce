<?php
/**
 * Plugin Name: eFakturaPRO for WooCommerce
 * Plugin URI: https://efakturapro.sk/api/
 * Description: Automatically sends WooCommerce orders to eFakturaPRO to issue invoices and proformas with QR Pay by square, PDF, and Peppol e-invoicing readiness.
 * Version: 0.1.13
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: APP development s.r.o.
 * Author URI: https://efakturapro.sk/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: efakturapro-for-woocommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

define('EFP_WC_MVP_PLUGIN_FILE', __FILE__);
define('EFP_WC_MVP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('EFP_WC_MVP_VERSION', '0.1.13');

add_action('plugins_loaded', 'efp_wc_mvp_boot', 20);

function efp_wc_mvp_boot()
{
    require_once EFP_WC_MVP_PLUGIN_DIR . 'includes/class-efakturapro-woocommerce-api-client.php';
    require_once EFP_WC_MVP_PLUGIN_DIR . 'includes/class-efakturapro-woocommerce-mapper.php';
    require_once EFP_WC_MVP_PLUGIN_DIR . 'includes/class-efakturapro-woocommerce-plugin.php';

    if (class_exists('EFP_WC_MVP_Plugin')) {
        EFP_WC_MVP_Plugin::boot();
    }
}
