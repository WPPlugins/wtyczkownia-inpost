<?php
/**
 * Plugin Name:          Wtyczkownia - Shipping for InPost
 * Plugin URI:           https://wtyczkownia.pl/wtyczki/inpost-woocommerce/
 * Description:          InPost shipping for WooCommerce: parcel locker (Paczkomat) picker and InPost courier. Works with block and classic cart & checkout. Official InPost Geowidget (with token) or built-in map (no token needed).
 * Version:              1.0.0
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Wtyczkownia
 * Author URI:           https://wtyczkownia.pl/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          wtyczkownia-inpost
 * Domain Path:          /languages
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package Wtyczkownia\InPost
 */

defined( 'ABSPATH' ) || exit;

define( 'WTYCZKOWNIA_INPOST_VERSION', '1.0.0' );
define( 'WTYCZKOWNIA_INPOST_FILE', __FILE__ );
define( 'WTYCZKOWNIA_INPOST_DIR', plugin_dir_path( __FILE__ ) );
define( 'WTYCZKOWNIA_INPOST_URL', plugin_dir_url( __FILE__ ) );

require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-plugin.php';

// Declare compatibility with HPOS and the Cart & Checkout blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( \Wtyczkownia\InPost\Plugin::class, 'instance' ), 20 );
