<?php
/**
 * Plugin Name:       Kadeworks EU Invoices with Peppol for WooCommerce
 * Plugin URI:        https://peppolkit.com/woocommerce/
 * Description:       Turns every paid order into an EU-compliant invoice (PDF + Peppol UBL), with VIES-checked reverse charge, credit notes on refunds and sending over the Peppol network.
 * Version:           0.3.1
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.2
 * Author:            Kadeworks
 * Author URI:        https://kadeworks.nl
 * License:           GPL-2.0-or-later
 * Text Domain:       peppolkit
 */

defined( 'ABSPATH' ) || exit;

define( 'PEPPOLKIT_VERSION', '0.3.1' );
define( 'PEPPOLKIT_FILE', __FILE__ );
if ( ! defined( 'PEPPOLKIT_API_URL' ) ) {
	define( 'PEPPOLKIT_API_URL', 'https://app.peppolkit.com/api/v1' );
}

require_once __DIR__ . '/includes/class-api.php';
require_once __DIR__ . '/includes/class-mapper.php';
require_once __DIR__ . '/includes/class-compat.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-orders.php';
require_once __DIR__ . '/includes/class-mail.php';

// Compatible with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'PeppolKit needs WooCommerce.', 'peppolkit' ) . '</p></div>';
				}
			);
			return;
		}
		PeppolKit_Admin::init();
		PeppolKit_Compat::init();
		PeppolKit_Orders::init();
		PeppolKit_Mail::init();
	}
);
